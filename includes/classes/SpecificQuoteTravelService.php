<?php
declare(strict_types=1);

require_once __DIR__ . '/BookingPricing.php';
require_once __DIR__ . '/TravelEligibility.php';
require_once __DIR__ . '/ActiveJobPolicy.php';
require_once __DIR__ . '/BookingCancellation.php';
require_once __DIR__ . '/WorkerSpecificServiceManagement.php';
require_once __DIR__ . '/TravelDelayPolicy.php';
require_once __DIR__ . '/ArrivalPolicy.php';
require_once __DIR__ . '/../audit.php';

/**
 * Mutually authorized travel readiness, departure, pre-departure cancellation,
 * and post-departure emergency/safety withdrawal for specific_quote bookings.
 */
final class SpecificQuoteTravelService {
    private PDO $p;
    private Closure $nowMs;

    public function __construct(PDO $p, ?callable $nowMs = null) {
        $this->p = $p;
        $this->nowMs = $nowMs === null
            ? static fn(): int => (int)round(microtime(true) * 1000)
            : Closure::fromCallable($nowMs);
    }

    public static function schemaReady(PDO $p): bool {
        static $ready;
        $ready ??= new WeakMap();
        if (isset($ready[$p])) {
            return true;
        }
        if ($p->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $exists = (int)$p->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='booking_travel_authorizations'")->fetchColumn() === 1;
        } else {
            $exists = (int)$p->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_travel_authorizations'")->fetchColumn() === 1;
        }
        if ($exists) {
            $ready[$p] = true;
        }
        return $exists;
    }

    public static function enabled(PDO $p): bool {
        return BookingPricing::specificQuoteEnabled($p) && self::schemaReady($p);
    }

    public static function safetySchemaReady(PDO $p): bool {
        static $ready;
        $ready ??= new WeakMap();
        if (isset($ready[$p])) {
            return true;
        }
        $exists = (int)$p->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_travel_authorizations' AND COLUMN_NAME='safety_verified_at'")->fetchColumn() === 1;
        if ($exists) {
            $ready[$p] = true;
        }
        return $exists;
    }

    public static function completionSchemaReady(PDO $p): bool {
        static $ready;
        $ready ??= new WeakMap();
        if (isset($ready[$p])) {
            return true;
        }
        $exists = (int)$p->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_travel_authorizations' AND COLUMN_NAME='completion_verified_at'")->fetchColumn() === 1;
        if ($exists) {
            $ready[$p] = true;
        }
        return $exists;
    }

    public static function partialQuantitySchemaReady(PDO $p): bool {
        static $ready;
        $ready ??= new WeakMap();
        if (isset($ready[$p])) {
            return true;
        }
        $exists = (int)$p->query("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_requested_services'
              AND COLUMN_NAME IN ('completion_actual_quantity','completion_completed_scope','completion_incomplete_scope','completion_fixed_labor_adjustment')")->fetchColumn() === 4;
        if ($exists) {
            $ready[$p] = true;
        }
        return $exists;
    }

    public static function isDeparted(array $booking): bool {
        return ($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote'
            && ($booking['status'] ?? '') === 'accepted'
            && !empty($booking['travel_started_at'])
            && !empty($booking['travel_started_at_ms'])
            && empty($booking['proposed_time']);
    }

    public static function latestForBooking(PDO $p, int $bookingId): ?array {
        if ($bookingId <= 0 || !self::schemaReady($p)) {
            return null;
        }
        $q = $p->prepare('SELECT * FROM booking_travel_authorizations WHERE booking_id=? ORDER BY id DESC LIMIT 1');
        $q->execute([$bookingId]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function nowSeconds(): int {
        return (int)floor(($this->nowMs)() / 1000);
    }

    private function localTimestamp(int $seconds): string {
        return (new DateTimeImmutable('@' . $seconds))->setTimezone(new DateTimeZone('Asia/Manila'))->format('Y-m-d H:i:s');
    }

    private function atomic(callable $fn) {
        if (!self::enabled($this->p)) {
            throw new DomainException('Specific-service travel actions are unavailable outside the enabled test environment.', 403);
        }
        $owns = !$this->p->inTransaction();
        for ($attempt = 0; ; ++$attempt) {
            if ($owns) {
                $this->p->beginTransaction();
            } else {
                $this->p->exec('SAVEPOINT phase4a_travel');
            }
            try {
                // Reservation acceptance takes this same lock before any account or booking row.
                $name = 'booking-offer-scheduling';
                $this->p->prepare('INSERT INTO system_jobs (job_key) VALUES (?) ON DUPLICATE KEY UPDATE job_key=VALUES(job_key)')->execute([$name]);
                $lock = $this->p->prepare('SELECT job_key FROM system_jobs WHERE job_key=? FOR UPDATE');
                $lock->execute([$name]);
                if ($lock->fetchColumn() !== $name) throw new RuntimeException('Scheduling lock unavailable.');
                $res = $fn();
                if ($owns) {
                    $this->p->commit();
                } else {
                    $this->p->exec('RELEASE SAVEPOINT phase4a_travel');
                }
                return $res;
            } catch (Throwable $e) {
                if ($owns && $this->p->inTransaction()) {
                    $this->p->rollBack();
                } elseif (!$owns && $this->p->inTransaction()) {
                    $this->p->exec('ROLLBACK TO SAVEPOINT phase4a_travel');
                }
                // Retry only a transaction we own; all database side effects were rolled back.
                if ($owns && $e instanceof PDOException && in_array((int)($e->errorInfo[1] ?? 0), [1205, 1213], true) && $attempt < 2) {
                    usleep(20000 * ($attempt + 1));
                    continue;
                }
                throw $e;
            }
        }
    }

    private function actor(array $allowedRoles, bool $safetyExit = false): array {
        $role = (string)($_SESSION['user_role'] ?? '');
        if (!in_array($role, $allowedRoles, true)) {
            throw new DomainException('Unauthorized travel action.', 403);
        }
        $q = $this->p->prepare('SELECT * FROM users WHERE id=? AND role=? AND is_active=1' . ($safetyExit ? '' : ' AND email_verified_at IS NOT NULL') . ' FOR UPDATE');
        $q->execute([(int)($_SESSION['user_id'] ?? 0), $role]);
        $u = $q->fetch(PDO::FETCH_ASSOC);
        if (!$u) {
            throw new DomainException($safetyExit ? 'Active account required; contact an administrator for assisted withdrawal.' : 'Active verified account required.', 403);
        }
        return $u;
    }

    private function lockBooking(int $bid, string $role, int $uid): array {
        $lookup = $this->p->prepare('SELECT worker_id, customer_id, booking_model FROM bookings WHERE id=?');
        $lookup->execute([$bid]);
        $meta = $lookup->fetch(PDO::FETCH_ASSOC);
        if (!$meta || $meta['booking_model'] !== 'specific_quote' || ($role !== 'admin' && (int)$meta[$role . '_id'] !== $uid)) {
            throw new DomainException('Booking not found or access denied.', 403);
        }
        $wLock = $this->p->prepare('SELECT id FROM worker_profiles WHERE user_id=? FOR UPDATE');
        $wLock->execute([(int)$meta['worker_id']]);
        if (!$wLock->fetchColumn()) {
            throw new DomainException('Worker profile unavailable.', 409);
        }
        $bLock = $this->p->prepare('SELECT * FROM bookings WHERE id=? FOR UPDATE');
        $bLock->execute([$bid]);
        $b = $bLock->fetch(PDO::FETCH_ASSOC);
        if (!$b || $b['booking_model'] !== 'specific_quote' || ($role !== 'admin' && (int)$b[$role . '_id'] !== $uid)) {
            throw new DomainException('Booking not found or access denied.', 403);
        }
        return $b;
    }

    private function notify(int $recipientId, string $title, string $message, string $dedupeKey): bool {
        $q = $this->p->prepare("INSERT INTO notifications(user_id,title,message,type,dedupe_key) VALUES (?,?,?,'booking',?) ON DUPLICATE KEY UPDATE id=id");
        $q->execute([$recipientId, $title, $message, $dedupeKey]);
        return $q->rowCount() === 1;
    }

    private function history(array $b, int $actorId, string $actorRole, string $toStatus, string $reason): void {
        $this->p->prepare('INSERT INTO booking_status_history(booking_id,from_status,to_status,changed_by,actor_role,reason) VALUES (?,?,?,?,?,?)')
            ->execute([(int)$b['id'], (string)$b['status'], $toStatus, $actorId, $actorRole, $reason]);
    }

    private function matchesBookingAgreement(array $auth, array $b): bool {
        $zone = new DateTimeZone('Asia/Manila');
        $today = (new DateTimeImmutable('@' . (int)floor(($this->nowMs)() / 1000)))->setTimezone($zone)->format('Y-m-d');
        return (int)$auth['quotation_id'] === (int)($b['accepted_quotation_id'] ?? 0)
            && (string)$auth['schedule_snapshot'] === (string)$b['scheduled_at']
            && (string)$auth['address_snapshot'] === (string)$b['address']
            && (string)($auth['lat_snapshot'] ?? '') === (string)($b['lat'] ?? '')
            && (string)($auth['lng_snapshot'] ?? '') === (string)($b['lng'] ?? '')
            && substr((string)$auth['schedule_snapshot'], 0, 10) === $today;
    }

    private function assertAgreedScopeAndEligibility(array $b, bool $allowArrived = false): void {
        $allowedStatuses = $allowArrived ? ['accepted', 'arrived'] : ['accepted'];
        if (!in_array(($b['status'] ?? ''), $allowedStatuses, true) || empty($b['accepted_quotation_id']) || empty($b['reservation_confirmed_at'])) {
            throw new DomainException('Travel requires a confirmed specific-service booking with an accepted quotation.', 409);
        }
        $qStmt = $this->p->prepare("SELECT * FROM booking_quotations WHERE id=? AND booking_id=? FOR UPDATE");
        $qStmt->execute([(int)$b['accepted_quotation_id'], (int)$b['id']]);
        $quote = $qStmt->fetch(PDO::FETCH_ASSOC);
        if (!$quote || ($quote['status'] ?? '') !== 'accepted') {
            throw new DomainException('Accepted quotation is missing or no longer active.', 409);
        }

        if (!$allowArrived) {
            $nowSec = (int)floor(($this->nowMs)() / 1000);
            $elig = TravelEligibility::evaluate($b, $nowSec);
            if (!$elig['can_start']) {
                throw new DomainException($elig['reason'], 409);
            }
        }

        $wStmt = $this->p->prepare("SELECT u.is_active, u.is_verified, u.email_verified_at, wp.id AS profile_id FROM users u JOIN worker_profiles wp ON wp.user_id=u.id WHERE u.id=? AND u.role='worker' FOR UPDATE");
        $wStmt->execute([(int)$b['worker_id']]);
        $worker = $wStmt->fetch(PDO::FETCH_ASSOC);
        if (!$worker || !(bool)$worker['is_active'] || !(bool)$worker['is_verified'] || empty($worker['email_verified_at'])) {
            throw new DomainException('The assigned worker account must remain active, email-verified, and approved before travel.', 403);
        }

        $svcStmt = $this->p->prepare('SELECT service_id FROM booking_quotation_services WHERE quotation_id=? ORDER BY service_id FOR UPDATE');
        $svcStmt->execute([(int)$b['accepted_quotation_id']]);
        $serviceIds = array_map('intval', $svcStmt->fetchAll(PDO::FETCH_COLUMN));
        if (!$serviceIds) {
            throw new DomainException('Accepted quotation services are missing.', 409);
        }
        $manager = new WorkerSpecificServiceManagement($this->p);
        $schedDate = substr((string)$b['scheduled_at'], 0, 10);
        foreach ($serviceIds as $sid) {
            $nowElig = $manager->eligibility((int)$worker['profile_id'], $sid, true, null, true);
            $dateElig = $manager->eligibility((int)$worker['profile_id'], $sid, true, $schedDate, true);
            if (!$nowElig['eligible'] || !$dateElig['eligible']) {
                throw new DomainException('Worker eligibility or credentials for an agreed service are no longer valid.', 409);
            }
        }
    }

    public function invalidateActiveReadiness(int $bookingId, int $actorId, string $actorRole, string $reason): int {
        if (!self::schemaReady($this->p)) {
            return 0;
        }
        $q = $this->p->prepare("SELECT * FROM booking_travel_authorizations WHERE booking_id=? AND status IN ('requested','confirmed') ORDER BY id FOR UPDATE");
        $q->execute([$bookingId]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            return 0;
        }
        $bQ = $this->p->prepare('SELECT * FROM bookings WHERE id=?');
        $bQ->execute([$bookingId]);
        $b = $bQ->fetch(PDO::FETCH_ASSOC);
        $upd = $this->p->prepare("UPDATE booking_travel_authorizations SET status='invalidated', invalidated_at=NOW(), invalidated_by=?, invalidation_reason=? WHERE id=? AND status IN ('requested','confirmed')");
        $count = 0;
        foreach ($rows as $row) {
            $upd->execute([$actorId > 0 ? $actorId : null, mb_substr(trim($reason), 0, 255), (int)$row['id']]);
            if ($upd->rowCount() === 1) {
                ++$count;
                if ($b) {
                    $this->history($b, $actorId > 0 ? $actorId : (int)$b['worker_id'], $actorRole, (string)$b['status'], 'Travel readiness invalidated: ' . $reason);
                    $this->notify((int)$b['customer_id'], 'Travel Readiness Invalidated', "Booking #{$bookingId}: {$reason} A fresh readiness confirmation is required before departure.", "quote-travel-inv:{$row['id']}:customer");
                    $this->notify((int)$b['worker_id'], 'Travel Readiness Invalidated', "Booking #{$bookingId}: {$reason} Request fresh customer readiness before departing.", "quote-travel-inv:{$row['id']}:worker");
                }
            }
        }
        return $count;
    }

    public function requestReadiness(int $bookingId, mixed $estimatedTravelMinutes, string $requestKey): array {
        return $this->atomic(function () use ($bookingId, $estimatedTravelMinutes, $requestKey): array {
            $u = $this->actor(['worker']);
            $uid = (int)$u['id'];
            $eta = filter_var($estimatedTravelMinutes, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 240]]);
            if ($eta === false) {
                throw new InvalidArgumentException('Enter an estimated travel duration between 1 and 240 minutes.');
            }
            if (!preg_match('/\A[a-f0-9]{32}\z/D', $requestKey)) {
                throw new InvalidArgumentException('Invalid travel readiness request key.');
            }

            $b = $this->lockBooking($bookingId, 'worker', $uid);
            $replay = $this->p->prepare('SELECT * FROM booking_travel_authorizations WHERE booking_id=? AND request_key=? FOR UPDATE');
            $replay->execute([$bookingId, $requestKey]);
            $existingReplay = $replay->fetch(PDO::FETCH_ASSOC);
            $fingerprint = hash('sha256', json_encode([$bookingId, (int)($b['accepted_quotation_id'] ?? 0), $eta, (string)$b['scheduled_at'], (string)$b['address']], JSON_THROW_ON_ERROR));
            if ($existingReplay) {
                if (!hash_equals((string)$existingReplay['request_fingerprint'], $fingerprint)) {
                    throw new DomainException('This readiness receipt was already used for different details.', 409);
                }
                return $existingReplay;
            }

            ActiveJobPolicy::assertNoOther($this->p, $uid, $bookingId);
            $this->assertAgreedScopeAndEligibility($b);

            $activeQ = $this->p->prepare("SELECT * FROM booking_travel_authorizations WHERE booking_id=? AND status IN ('requested','confirmed') ORDER BY id DESC FOR UPDATE");
            $activeQ->execute([$bookingId]);
            foreach ($activeQ->fetchAll(PDO::FETCH_ASSOC) as $active) {
                if (TravelDelayPolicy::readinessExpired($active, $this->nowSeconds()) || !$this->matchesBookingAgreement($active, $b)) {
                    $reason = TravelDelayPolicy::readinessExpired($active, $this->nowSeconds())
                        ? 'Customer readiness expired before worker departure; renew confirmation.'
                        : 'Previous readiness no longer matches the confirmed schedule or agreement.';
                    $this->invalidateActiveReadiness($bookingId, $uid, 'worker', $reason);
                    break;
                }
                throw new DomainException('An active travel readiness request or confirmation already exists for this booking.', 409);
            }

            $this->p->prepare("
                INSERT INTO booking_travel_authorizations
                    (booking_id, quotation_id, worker_id, customer_id, status, estimated_travel_minutes, request_key, request_fingerprint, schedule_snapshot, address_snapshot, lat_snapshot, lng_snapshot, requested_at)
                VALUES (?,?,?,?,'requested',?,?,?,?,?,?,?,NOW())
            ")->execute([
                $bookingId,
                (int)$b['accepted_quotation_id'],
                $uid,
                (int)$b['customer_id'],
                $eta,
                $requestKey,
                $fingerprint,
                $b['scheduled_at'],
                $b['address'],
                $b['lat'],
                $b['lng'],
            ]);
            $authId = (int)$this->p->lastInsertId();
            $this->history($b, $uid, 'worker', 'accepted', "Worker requested customer readiness confirmation (ETA ~{$eta} min).");
            $recipientHint = !empty($b['recipient_name']) ? ' Confirm both your readiness and your authorized adult recipient (' . $b['recipient_name'] . ').' : '';
            $this->notify((int)$b['customer_id'], 'Confirm Worker Travel Readiness', "Booking #{$bookingId}: Your worker is ready to depart (estimated travel ~{$eta} min). Confirm readiness before departure.{$recipientHint}", "quote-travel-req:{$authId}:customer");

            $rowQ = $this->p->prepare('SELECT * FROM booking_travel_authorizations WHERE id=?');
            $rowQ->execute([$authId]);
            return $rowQ->fetch(PDO::FETCH_ASSOC);
        });
    }

    public function confirmReadiness(int $bookingId, int $authId, bool $recipientReady = false): array {
        $result = $this->atomic(function () use ($bookingId, $authId, $recipientReady): ?array {
            $u = $this->actor(['customer']);
            $uid = (int)$u['id'];
            $b = $this->lockBooking($bookingId, 'customer', $uid);

            $q = $this->p->prepare('SELECT * FROM booking_travel_authorizations WHERE id=? AND booking_id=? FOR UPDATE');
            $q->execute([$authId, $bookingId]);
            $auth = $q->fetch(PDO::FETCH_ASSOC);
            if (!$auth) {
                throw new DomainException('Travel readiness request not found.', 404);
            }
            if ($auth['status'] === 'confirmed') {
                if (TravelDelayPolicy::readinessExpired($auth, $this->nowSeconds())) {
                    $this->invalidateActiveReadiness($bookingId, $uid, 'customer', 'Customer readiness expired before worker departure; renew confirmation.');
                    return null;
                }
                if ($this->matchesBookingAgreement($auth, $b)) return $auth;
                $this->invalidateActiveReadiness($bookingId, $uid, 'customer', 'Confirmed schedule, address, or quotation changed before confirmation replay.');
                return null;
            }
            if ($auth['status'] !== 'requested') {
                throw new DomainException('Only a pending readiness request can be confirmed.', 409);
            }
            if (!$this->matchesBookingAgreement($auth, $b)) {
                $this->invalidateActiveReadiness($bookingId, $uid, 'customer', 'Confirmed schedule, address, or quotation changed before confirmation.');
                return null; // Commit invalidation before reporting the stale request.
            }
            if (!empty($b['recipient_name']) && !$recipientReady) {
                throw new DomainException('Confirm that the authorized adult recipient is ready at the service location.', 422);
            }

            $this->assertAgreedScopeAndEligibility($b);
            $this->p->prepare("UPDATE booking_travel_authorizations SET status='confirmed', confirmed_at=NOW(), confirmed_by=?, recipient_readiness_confirmed=? WHERE id=? AND status='requested'")
                ->execute([$uid, !empty($b['recipient_name']) ? 1 : 0, $authId]);
            $this->history($b, $uid, 'customer', 'accepted', 'Customer confirmed readiness for worker departure.');
            $this->notify((int)$b['worker_id'], 'Customer Confirmed Readiness', "Booking #{$bookingId}: Customer confirmed readiness. You may now start travel.", "quote-travel-conf:{$authId}:worker");

            $q->execute([$authId, $bookingId]);
            return $q->fetch(PDO::FETCH_ASSOC);
        });
        if ($result === null) throw new DomainException('This readiness request is outdated or expired. Ask the worker for a new request.', 409);
        return $result;
    }

    public function withdrawReadiness(int $bookingId, string $reason): void {
        $this->atomic(function () use ($bookingId, $reason): void {
            $u = $this->actor(['customer', 'worker']);
            $uid = (int)$u['id'];
            $role = (string)$u['role'];
            $reason = trim($reason);
            if ($reason === '' || mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
                throw new InvalidArgumentException('Provide a brief reason (5–500 characters) to withdraw readiness.');
            }
            $b = $this->lockBooking($bookingId, $role, $uid);
            if (!empty($b['travel_started_at'])) {
                throw new DomainException('Readiness cannot be withdrawn after departure. Use emergency/safety withdrawal if needed.', 409);
            }
            $q = $this->p->prepare("SELECT * FROM booking_travel_authorizations WHERE booking_id=? AND status IN ('requested','confirmed') ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $q->execute([$bookingId]);
            $auth = $q->fetch(PDO::FETCH_ASSOC);
            if (!$auth) {
                throw new DomainException('No active travel readiness request or authorization to withdraw.', 409);
            }
            $this->p->prepare("UPDATE booking_travel_authorizations SET status='withdrawn', withdrawn_at=NOW(), withdrawn_by=?, withdrawal_reason=? WHERE id=?")
                ->execute([$uid, $reason, (int)$auth['id']]);
            $this->history($b, $uid, $role, (string)$b['status'], 'Travel readiness withdrawn: ' . $reason);
            $counterparty = $role === 'worker' ? (int)$b['customer_id'] : (int)$b['worker_id'];
            $this->notify($counterparty, 'Travel Readiness Withdrawn', "Booking #{$bookingId}: Travel readiness was withdrawn ({$reason}). Fresh readiness is required before departure.", "quote-travel-withdrawn:{$auth['id']}:{$counterparty}");
        });
    }

    public function depart(int $bookingId): string {
        $result = $this->atomic(function () use ($bookingId): ?string {
            $u = $this->actor(['worker']);
            $uid = (int)$u['id'];
            $b = $this->lockBooking($bookingId, 'worker', $uid);
            if (!empty($b['travel_started_at'])) {
                throw new DomainException('Departure has already been recorded for this booking.', 409);
            }
            ActiveJobPolicy::assertNoOther($this->p, $uid, $bookingId);
            BookingCancellation::assertNotHeld($this->p, $b);

            $q = $this->p->prepare("SELECT * FROM booking_travel_authorizations WHERE booking_id=? AND status IN ('requested','confirmed') ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $q->execute([$bookingId]);
            $auth = $q->fetch(PDO::FETCH_ASSOC);
            if (!$auth) {
                throw new DomainException('Customer readiness confirmation is required before departing.', 409);
            }
            if (!$this->matchesBookingAgreement($auth, $b)) {
                $this->invalidateActiveReadiness($bookingId, $uid, 'worker', 'Readiness authorization expired or no longer matches the confirmed schedule/agreement.');
                return null; // Commit invalidation before rejecting departure.
            }
            if (TravelDelayPolicy::readinessExpired($auth, $this->nowSeconds())) {
                $this->invalidateActiveReadiness($bookingId, $uid, 'worker', 'Customer readiness expired before worker departure; renew confirmation.');
                return null;
            }
            if ($auth['status'] !== 'confirmed') {
                throw new DomainException('Customer readiness confirmation is required before departing.', 409);
            }

            $this->assertAgreedScopeAndEligibility($b);
            $nowMs = ($this->nowMs)();
            $upd = $this->p->prepare("UPDATE bookings SET travel_started_at=NOW(), travel_started_at_ms=?, updated_at=NOW() WHERE id=? AND status='accepted' AND travel_started_at IS NULL");
            $upd->execute([$nowMs, $bookingId]);
            if ($upd->rowCount() !== 1) {
                throw new DomainException('Booking state changed; refresh and retry departure.', 409);
            }
            $this->p->prepare("UPDATE booking_travel_authorizations SET status='departed', departed_at=NOW(), departed_at_ms=? WHERE id=? AND status='confirmed'")
                ->execute([$nowMs, (int)$auth['id']]);
            if (BookingWorkDays::ready($this->p)) {
                $this->p->prepare("UPDATE booking_work_days SET travel_id=? WHERE booking_id=? AND quotation_id=? AND scheduled_at=? AND completed_at IS NULL")
                    ->execute([$auth['id'],$bookingId,$b['accepted_quotation_id'],$b['scheduled_at']]);
            }
            $this->history($b, $uid, 'worker', 'accepted', 'Worker departed after customer readiness authorization.');
            $this->notify((int)$b['customer_id'], 'Worker Has Departed', "Booking #{$bookingId}: Your worker has departed for your service location (ETA ~{$auth['estimated_travel_minutes']} min).", "quote-travel-departed:{$auth['id']}:customer");
            return 'accepted';
        });
        if ($result === null) throw new DomainException('Previous readiness authorization is no longer valid or expired. Request fresh customer readiness before departing.', 409);
        return $result;
    }

    public function cancelBeforeDeparture(int $bookingId, string $reason = ''): string {
        return $this->atomic(function () use ($bookingId, $reason): string {
            $u = $this->actor(['customer', 'worker', 'admin']);
            $uid = (int)$u['id'];
            $role = (string)$u['role'];
            $b = $this->lockBooking($bookingId, $role, $uid);
            if (($b['status'] ?? '') === 'quotation_pending') {
                if (!in_array($role, ['customer', 'admin'], true)) {
                    throw new DomainException('Workers must decline a pending request instead of cancelling it.', 403);
                }
                if (!empty($b['accepted_quotation_id']) || !empty($b['reservation_confirmed_at'])
                    || !empty($b['travel_started_at']) || !empty($b['travel_started_at_ms'])) {
                    throw new DomainException('This request already has a confirmed reservation and cannot be cancelled as pending.', 409);
                }
                $reason = trim($reason);
                if ($role === 'admin' && mb_strlen($reason) < 10) {
                    throw new InvalidArgumentException('Administrator cancellation requires a rationale of at least 10 characters.');
                }
                if (mb_strlen($reason) > 1000) {
                    throw new InvalidArgumentException('Cancellation reason cannot exceed 1000 characters.');
                }
                if ($role === 'admin') {
                    $reason = 'Administrator cancelled the pending request: ' . $reason;
                } elseif ($reason === '') {
                    $reason = 'Customer withdrew the request before accepting a quotation.';
                } else {
                    $reason = 'Customer withdrew the request before accepting a quotation: ' . $reason;
                }
                $quotes = $this->p->prepare("SELECT id FROM booking_quotations WHERE booking_id=? AND status='offered' ORDER BY version FOR UPDATE");
                $quotes->execute([$bookingId]);
                $withdraw = $this->p->prepare("UPDATE booking_quotations SET status='withdrawn',decided_at=NOW(),decision_reason=? WHERE id=? AND status='offered'");
                foreach ($quotes->fetchAll(PDO::FETCH_COLUMN) as $quoteId) {
                    $withdraw->execute([mb_substr($reason, 0, 1000), (int)$quoteId]);
                }
                $upd = $this->p->prepare("UPDATE bookings SET status='cancelled',cancelled_by=?,updated_at=NOW()
                    WHERE id=? AND status='quotation_pending' AND accepted_quotation_id IS NULL
                      AND reservation_confirmed_at IS NULL AND travel_started_at IS NULL AND travel_started_at_ms IS NULL");
                $upd->execute([$role, $bookingId]);
                if ($upd->rowCount() !== 1) {
                    throw new DomainException('Request state changed; refresh and try again.', 409);
                }
                $this->history($b, $uid, $role, 'cancelled', $reason);
                if ($role === 'admin') {
                    recordAdminAudit($this->p, $uid, 'booking.cancelled', 'booking', $bookingId, $reason,
                        ['status' => 'quotation_pending'], ['status' => 'cancelled']);
                }
                $recipients = $role === 'admin'
                    ? [(int)$b['customer_id'], (int)$b['worker_id']]
                    : [(int)$b['worker_id']];
                foreach ($recipients as $recipientId) {
                    $this->notify($recipientId, 'Quotation Request Cancelled', "Booking #{$bookingId}: {$reason}", "quote-pre-cancel:{$bookingId}:{$recipientId}");
                }
                return 'cancelled';
            }
            if (($b['status'] ?? '') !== 'accepted') {
                throw new DomainException('Only confirmed bookings can be cancelled here.', 409);
            }
            if (!empty($b['travel_started_at']) || !empty($b['travel_started_at_ms'])) {
                throw new DomainException('Ordinary cancellation is unavailable after departure. Use emergency or safety withdrawal if needed.', 409);
            }
            $reason = trim($reason);
            if ($role === 'admin' && (mb_strlen($reason) < 10 || mb_strlen($reason) > 1000)) {
                throw new InvalidArgumentException('Administrator cancellation requires a rationale of 10–1000 characters.');
            }
            $nowSec = $this->nowSeconds();
            if (!class_exists('SpecificQuoteAccountabilityService', false)) {
                require_once __DIR__ . '/SpecificQuoteAccountabilityService.php';
            }
            $isLate = SpecificQuoteAccountabilityService::isLateCancellation($b, $nowSec);
            if ($isLate) {
                if ($reason === '' || mb_strlen($reason) < 5 || mb_strlen($reason) > 1000) {
                    throw new InvalidArgumentException('Late cancellations (<2 hours before appointment) require a reason (5–1000 characters).');
                }
            } elseif ($reason === '') {
                $reason = 'Early cancellation prior to departure.';
            } elseif (mb_strlen($reason) > 1000) {
                throw new InvalidArgumentException('Cancellation reason cannot exceed 1000 characters.');
            }
            $this->p->prepare("UPDATE booking_travel_authorizations SET status='withdrawn', withdrawn_at=NOW(), withdrawn_by=?, withdrawal_reason=? WHERE booking_id=? AND status IN ('requested','confirmed')")
                ->execute([$uid, 'Booking cancelled before departure: ' . mb_substr($reason, 0, 450), $bookingId]);
            $this->p->prepare("UPDATE booking_quotations SET status='withdrawn', decided_at=NOW(), decision_reason=? WHERE booking_id=? AND status='offered'")
                ->execute(['Booking cancelled before departure: ' . mb_substr($reason, 0, 450), $bookingId]);
            $upd = $this->p->prepare("UPDATE bookings SET status='cancelled', cancelled_by=?, updated_at=NOW() WHERE id=? AND status='accepted' AND travel_started_at IS NULL AND travel_started_at_ms IS NULL");
            $upd->execute([$role, $bookingId]);
            if ($upd->rowCount() !== 1) {
                throw new DomainException('Booking could not be cancelled; refresh and check status.', 409);
            }
            $this->history($b, $uid, $role, 'cancelled', ($isLate ? 'Late pre-departure cancellation: ' : 'Early pre-departure cancellation: ') . $reason);
            if ($role === 'admin') {
                recordAdminAudit($this->p, $uid, 'booking.cancelled', 'booking', $bookingId, $reason,
                    ['status' => 'accepted'], ['status' => 'cancelled']);
            }
            $counterparty = $role === 'worker' ? (int)$b['customer_id'] : (int)$b['worker_id'];
            $this->notify($counterparty, 'Booking Cancelled Before Departure', "Booking #{$bookingId} was cancelled before departure: {$reason}", "quote-pre-cancel:{$bookingId}:{$counterparty}");
            if ($isLate) {
                SpecificQuoteAccountabilityService::recordLateCancellation($this->p, $b, $uid, $role, $reason, $nowSec);
            }
            return 'cancelled';
        });
    }

    public function reportEta(int $bookingId, mixed $remainingMinutes): array {
        return $this->atomic(function () use ($bookingId, $remainingMinutes): array {
            $u = $this->actor(['worker']);
            if (!(bool)$u['is_verified']) {
                throw new DomainException('The assigned worker must remain approved to update travel ETA.', 403);
            }
            $uid = (int)$u['id'];
            $minutes = filter_var($remainingMinutes, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 240]]);
            if ($minutes === false) throw new InvalidArgumentException('Enter the remaining travel time in minutes (1–240).');
            $b = $this->lockBooking($bookingId, 'worker', $uid);
            if (!self::isDeparted($b)) throw new DomainException('ETA updates require an active authorized travel session.', 409);
            $q = $this->p->prepare("SELECT * FROM booking_travel_authorizations WHERE booking_id=? AND status='departed' ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $q->execute([$bookingId]);
            $auth = $q->fetch(PDO::FETCH_ASSOC);
            if (!$auth) throw new DomainException('Departed travel authorization is unavailable.', 409);
            if (!empty($auth['worker_arrival_confirmed_at'])) {
                throw new DomainException('ETA updates are closed once worker arrival is recorded.', 409);
            }
            $now = $this->nowSeconds();
            $expected = $this->localTimestamp($now + $minutes * 60);
            if ($auth['reported_expected_arrival_at'] === $expected) return $auth;
            $this->p->prepare('UPDATE booking_travel_authorizations SET reported_expected_arrival_at=?,eta_updated_at=? WHERE id=? AND status=\'departed\'')
                ->execute([$expected, $this->localTimestamp($now), (int)$auth['id']]);
            $original = TravelDelayPolicy::originalArrivalSeconds($auth);
            if ($original !== null && $now + $minutes * 60 >= $original + TravelDelayPolicy::delayNotificationMinutes() * 60
                && $auth['delay_notified_at'] === null) {
                $this->p->prepare('UPDATE booking_travel_authorizations SET delay_notified_at=? WHERE id=?')
                    ->execute([$this->localTimestamp($now), (int)$auth['id']]);
                $this->notify((int)$b['customer_id'], 'Worker Travel Delay', "Booking #{$bookingId}: Your worker reports an updated arrival estimate of {$expected}. Your original agreed ETA remains the basis for remedies.", "quote-travel-delay:{$auth['id']}:customer");
                $this->history($b, $uid, 'worker', 'accepted', 'Worker reported a substantial travel delay; updated arrival estimate ' . $expected . '.');
            }
            $q->execute([$bookingId]);
            return $q->fetch(PDO::FETCH_ASSOC);
        });
    }

    public function chooseDelayRemedy(int $bookingId, string $choice, string $reason = ''): string {
        if (!in_array($choice, ['continue_waiting', 'request_reschedule', 'cancel'], true)) {
            throw new InvalidArgumentException('Invalid delay remedy.');
        }
        return $this->atomic(function () use ($bookingId, $choice, $reason): string {
            $u = $this->actor(['customer'], true);
            $uid = (int)$u['id'];
            $b = $this->lockBooking($bookingId, 'customer', $uid);
            $auth = $this->departedAuthorization($bookingId, $b);
            if (!empty($auth['worker_arrival_confirmed_at'])) {
                throw new DomainException('Overdue travel remedies are closed once the worker has recorded arrival.', 409);
            }
            if (!TravelDelayPolicy::remedyAvailable($auth, $this->nowSeconds())) {
                throw new DomainException('Customer delay remedies become available 30 minutes after the original agreed ETA.', 409);
            }
            $reason = trim($reason);
            if ($choice === 'cancel') {
                if (mb_strlen($reason) < 5 || mb_strlen($reason) > 1000) throw new InvalidArgumentException('Provide a cancellation reason (5–1000 characters).');
                return $this->withdrawDepartedLocked($b, $uid, 'customer', $reason, true);
            }
            if ($choice === 'request_reschedule' && (mb_strlen($reason) < 5 || mb_strlen($reason) > 1000)) {
                throw new InvalidArgumentException('Provide a brief rescheduling reason (5–1000 characters).');
            }
            $title = $choice === 'continue_waiting' ? 'Customer Continues Waiting' : 'Customer Requests Rescheduling';
            $message = $choice === 'continue_waiting'
                ? "Booking #{$bookingId}: The customer chose to continue waiting after the original ETA passed."
                : "Booking #{$bookingId}: The customer requests a mutually agreed new appointment because arrival is overdue. Reason: {$reason}";
            if ($this->notify((int)$b['worker_id'], $title, $message, "quote-delay-remedy:{$bookingId}:{$choice}:worker")) {
                $this->history($b, $uid, 'customer', 'accepted', $title . ($reason !== '' ? ': ' . $reason : '.'));
            }
            return $choice;
        });
    }

    private function departedAuthorization(int $bookingId, array $b): array {
        if (!self::isDeparted($b)) throw new DomainException('Delay remedies require an active departed booking.', 409);
        $q = $this->p->prepare("SELECT * FROM booking_travel_authorizations WHERE booking_id=? AND status='departed' ORDER BY id DESC LIMIT 1 FOR UPDATE");
        $q->execute([$bookingId]);
        $auth = $q->fetch(PDO::FETCH_ASSOC);
        if (!$auth) throw new DomainException('Departed travel authorization is unavailable.', 409);
        return $auth;
    }

    private function arrivalAuthorization(int $bookingId, array $b): array {
        if (($b['status'] ?? '') === 'arrived') {
            $q = $this->p->prepare('SELECT * FROM booking_travel_authorizations WHERE booking_id=? AND arrival_verified_at IS NOT NULL ORDER BY id DESC LIMIT 1 FOR UPDATE');
            $q->execute([$bookingId]);
            $verified = $q->fetch(PDO::FETCH_ASSOC);
            if ($verified) return $verified;
        }
        $auth = $this->departedAuthorization($bookingId, $b);
        if (empty($b['reservation_confirmed_at']) || empty($b['accepted_quotation_id'])
            || (int)$auth['quotation_id'] !== (int)$b['accepted_quotation_id']
            || (int)$auth['worker_id'] !== (int)$b['worker_id']
            || (int)$auth['customer_id'] !== (int)$b['customer_id']
            || (int)$auth['departed_at_ms'] !== (int)$b['travel_started_at_ms']
            || (string)$auth['schedule_snapshot'] !== (string)$b['scheduled_at']
            || (string)$auth['address_snapshot'] !== (string)$b['address']
            || (string)($auth['lat_snapshot'] ?? '') !== (string)($b['lat'] ?? '')
            || (string)($auth['lng_snapshot'] ?? '') !== (string)($b['lng'] ?? '')) {
            throw new DomainException('The accepted travel agreement or reservation changed; arrival cannot be confirmed.', 409);
        }
        $q = $this->p->prepare('SELECT status FROM booking_quotations WHERE id=? AND booking_id=? FOR UPDATE');
        $q->execute([(int)$auth['quotation_id'], $bookingId]);
        if ($q->fetchColumn() !== 'accepted') throw new DomainException('The accepted quotation is no longer active.', 409);
        BookingCancellation::assertNotHeld($this->p, $b);
        ActiveJobPolicy::assertNoOther($this->p, (int)$b['worker_id'], $bookingId);
        return $auth;
    }

    private function verifyMutualArrival(array $b, array $auth, int $actorId, string $actorRole): string {
        if ($auth['arrival_verified_at'] !== null) return 'arrived';
        if ($auth['worker_arrival_confirmed_at'] === null || $auth['customer_arrival_confirmed_at'] === null) return 'accepted';
        $method = (string)$auth['worker_arrival_method'];
        $this->p->prepare('UPDATE booking_travel_authorizations SET arrival_verified_at=NOW() WHERE id=? AND status=\'departed\' AND arrival_verified_at IS NULL')
            ->execute([(int)$auth['id']]);
        $q = $this->p->prepare("UPDATE bookings SET status='arrived',arrival_method=?,arrival_verified_at=NOW(),arrival_lat=?,arrival_lng=?,arrival_accuracy_m=?,arrival_distance_m=?,updated_at=NOW() WHERE id=? AND status='accepted' AND travel_started_at_ms=?");
        $q->execute([$method, $auth['worker_fix_lat'], $auth['worker_fix_lng'], $auth['worker_fix_accuracy_m'], $auth['worker_fix_distance_m'], (int)$b['id'], (int)$auth['departed_at_ms']]);
        if ($q->rowCount() !== 1) throw new DomainException('Booking changed during mutual arrival confirmation.', 409);
        $this->history($b, $actorId, $actorRole, 'arrived', 'Both independent arrival confirmations recorded; worker method: ' . $method . '. Work remains blocked until Phase 4C safety acknowledgment.');
        foreach ([(int)$b['customer_id'], (int)$b['worker_id']] as $recipient) {
            $this->notify($recipient, 'Mutual Arrival Verified', "Booking #{$b['id']}: Both parties confirmed arrival ({$method}). Live travel tracking ended. Work cannot start until the mutual safety step is available.", "quote-arrival-verified:{$auth['id']}:{$recipient}");
        }
        return 'arrived';
    }

    public function confirmWorkerArrival(int $bookingId, string $method, string $reason = '', string $gpsFailure = ''): string {
        if (!in_array($method, ['gps', 'manual'], true)) throw new InvalidArgumentException('Choose GPS or manual arrival confirmation.');
        return $this->atomic(function () use ($bookingId, $method, $reason, $gpsFailure): string {
            $u = $this->actor(['worker']);
            if (!(bool)$u['is_verified']) throw new DomainException('Worker approval is required to confirm arrival.', 403);
            $uid = (int)$u['id'];
            $b = $this->lockBooking($bookingId, 'worker', $uid);
            $auth = $this->arrivalAuthorization($bookingId, $b);
            if ($auth['worker_arrival_confirmed_at'] !== null) return $auth['arrival_verified_at'] === null ? 'accepted' : 'arrived';
            $customerPreconfirmed = $auth['customer_arrival_confirmed_at'] !== null;
            if ($customerPreconfirmed) $method = 'gps';
            $evidence = null;
            $q = $this->p->prepare('SELECT worker_id,booking_id,lat,lng,accuracy_m,fix_timestamp_ms,UNIX_TIMESTAMP(updated_at) AS received_at_seconds FROM worker_locations WHERE worker_id=? FOR UPDATE');
            $q->execute([$uid]);
            $fix = $q->fetch(PDO::FETCH_ASSOC) ?: null;
            $gpsFailureReason = null;
            try {
                $evidence = ArrivalPolicy::gpsEvidence($b, $fix, ($this->nowMs)(), ArrivalPolicy::specificQuoteRadiusMeters());
            } catch (DomainException $gpsError) {
                if (!$customerPreconfirmed && $method === 'gps') throw $gpsError;
                $gpsFailureReason = $gpsError->getMessage();
            }
            if ($customerPreconfirmed && $evidence === null) {
                $method = 'manual';
                $reason = 'Customer-preconfirmed direct worker arrival; worker independently confirmed physical arrival.';
                $gpsFailure = 'GPS evidence was unavailable or invalid at confirmation: ' . ($gpsFailureReason ?? 'No usable GPS fix was available.');
            }
            if ($method === 'manual') {
                if ($evidence !== null) throw new DomainException('A valid destination GPS fix is available; use GPS arrival confirmation.', 409);
                $reason = trim($reason); $gpsFailure = trim($gpsFailure);
                if (mb_strlen($reason) < 10 || mb_strlen($reason) > 1000 || mb_strlen($gpsFailure) < 5 || mb_strlen($gpsFailure) > 2000) {
                    throw new InvalidArgumentException('Describe the manual arrival (10–1000 characters) and GPS failure (5–2000 characters).');
                }
            }
            $q = $this->p->prepare('UPDATE booking_travel_authorizations SET worker_arrival_confirmed_at=NOW(),worker_arrival_method=?,worker_arrival_reason=?,worker_gps_failure=?,worker_fix_lat=?,worker_fix_lng=?,worker_fix_accuracy_m=?,worker_fix_distance_m=?,worker_fix_timestamp_ms=? WHERE id=? AND status=\'departed\' AND worker_arrival_confirmed_at IS NULL');
            $q->execute([$method, $method === 'manual' ? $reason : null, $method === 'manual' ? $gpsFailure : null,
                $evidence['lat'] ?? null, $evidence['lng'] ?? null, $evidence['accuracy'] ?? null, $evidence['distance'] ?? null,
                $method === 'gps' ? (int)$fix['fix_timestamp_ms'] : null, (int)$auth['id']]);
            if ($q->rowCount() !== 1) throw new DomainException('Worker arrival confirmation changed; refresh.', 409);
            $historyReason = ($customerPreconfirmed ? 'Customer-preconfirmed direct worker arrival; ' : 'Worker independently confirmed arrival by ')
                . ($customerPreconfirmed ? 'worker confirmed by ' . $method : $method)
                . ($method === 'manual' ? ': ' . $reason . ' GPS failure: ' . $gpsFailure : '.');
            $this->history($b, $uid, 'worker', 'accepted', $historyReason);
            $q = $this->p->prepare('SELECT * FROM booking_travel_authorizations WHERE id=? FOR UPDATE');
            $q->execute([(int)$auth['id']]);
            $updated = $q->fetch(PDO::FETCH_ASSOC);
            if ($updated['customer_arrival_confirmed_at'] === null) {
                $this->notify((int)$b['customer_id'], 'Confirm Worker Arrival', "Booking #{$bookingId}: The worker reported arrival by {$method}. Confirm only after checking that the worker is physically at the destination, including with your recipient if applicable.", "quote-arrival-worker:{$auth['id']}:customer");
            }
            return $this->verifyMutualArrival($b, $updated, $uid, 'worker');
        });
    }

    public function confirmCustomerArrival(int $bookingId, bool $recipientChecked = false): string {
        return $this->atomic(function () use ($bookingId, $recipientChecked): string {
            $u = $this->actor(['customer']);
            $uid = (int)$u['id'];
            $b = $this->lockBooking($bookingId, 'customer', $uid);
            $auth = $this->arrivalAuthorization($bookingId, $b);
            if ($auth['customer_arrival_confirmed_at'] !== null) return $auth['arrival_verified_at'] === null ? 'accepted' : 'arrived';
            if (!empty($b['recipient_name']) && !$recipientChecked) {
                throw new DomainException('Check with your authorized recipient before confirming arrival.', 409);
            }
            $q = $this->p->prepare("UPDATE booking_travel_authorizations SET customer_arrival_confirmed_at=NOW() WHERE id=? AND status='departed' AND customer_arrival_confirmed_at IS NULL");
            $q->execute([(int)$auth['id']]);
            if ($q->rowCount() !== 1) throw new DomainException('Customer arrival confirmation changed; refresh.', 409);
            $this->history($b, $uid, 'customer', 'accepted', 'Registered customer independently confirmed physical arrival' . (!empty($b['recipient_name']) ? ' after checking with the authorized recipient.' : '.'));
            $q = $this->p->prepare('SELECT * FROM booking_travel_authorizations WHERE id=? FOR UPDATE');
            $q->execute([(int)$auth['id']]);
            $updated = $q->fetch(PDO::FETCH_ASSOC);
            if ($updated['worker_arrival_confirmed_at'] === null) {
                $this->notify((int)$b['worker_id'], 'Customer Confirmed Arrival', "Booking #{$bookingId}: The customer confirmed that you are physically at the service destination. Your independent arrival confirmation is still required.", "quote-arrival-customer:{$auth['id']}:worker");
            }
            return $this->verifyMutualArrival($b, $updated, $uid, 'customer');
        });
    }

    private function arrivedAuthorization(int $bookingId, array $b): array {
        if (!self::safetySchemaReady($this->p)) {
            throw new DomainException('Mutual safety acknowledgment is unavailable on this schema.', 409);
        }
        if (($b['status'] ?? '') !== 'arrived' || empty($b['arrival_verified_at']) || empty($b['travel_started_at']) || empty($b['travel_started_at_ms'])) {
            throw new DomainException('Verified mutual arrival is required before safety acknowledgment or starting work.', 409);
        }
        $q = $this->p->prepare("SELECT * FROM booking_travel_authorizations WHERE booking_id=? AND status='departed' AND arrival_verified_at IS NOT NULL ORDER BY id DESC LIMIT 1 FOR UPDATE");
        $q->execute([$bookingId]);
        $auth = $q->fetch(PDO::FETCH_ASSOC);
        if (!$auth) {
            throw new DomainException('Verified mutual arrival authorization is unavailable.', 409);
        }
        if (empty($b['reservation_confirmed_at']) || empty($b['accepted_quotation_id']) || !$this->matchesBookingAgreement($auth, $b)) {
            throw new DomainException('The accepted travel agreement or reservation changed; safety acknowledgment cannot proceed.', 409);
        }
        $q = $this->p->prepare('SELECT status FROM booking_quotations WHERE id=? AND booking_id=? FOR UPDATE');
        $q->execute([(int)$auth['quotation_id'], $bookingId]);
        if ($q->fetchColumn() !== 'accepted') {
            throw new DomainException('The accepted quotation is no longer active.', 409);
        }
        BookingCancellation::assertNotHeld($this->p, $b);
        ActiveJobPolicy::assertNoOther($this->p, (int)$b['worker_id'], $bookingId);
        return $auth;
    }

    private function verifyMutualSafety(array $b, array $auth, int $actorId, string $actorRole): array {
        if ($auth['safety_verified_at'] !== null) {
            return $auth;
        }
        if ($auth['customer_safety_acknowledged_at'] === null || $auth['worker_safety_acknowledged_at'] === null) {
            return $auth;
        }
        $this->p->prepare("UPDATE booking_travel_authorizations SET safety_verified_at=NOW() WHERE id=? AND status='departed' AND safety_verified_at IS NULL")
            ->execute([(int)$auth['id']]);
        $this->history($b, $actorId, $actorRole, 'arrived', 'Both customer and worker independently acknowledged on-site safety readiness.');
        foreach ([(int)$b['customer_id'], (int)$b['worker_id']] as $recipient) {
            $this->notify($recipient, 'Mutual Safety Acknowledged', "Booking #{$b['id']}: Both parties acknowledged on-site safety readiness. The worker can now start work.", "quote-safety-verified:{$auth['id']}:{$recipient}");
        }
        $q = $this->p->prepare('SELECT * FROM booking_travel_authorizations WHERE id=? FOR UPDATE');
        $q->execute([(int)$auth['id']]);
        return $q->fetch(PDO::FETCH_ASSOC);
    }

    public function acknowledgeCustomerSafety(int $bookingId, bool $recipientChecked = false): array {
        return $this->atomic(function () use ($bookingId, $recipientChecked): array {
            $u = $this->actor(['customer']);
            $uid = (int)$u['id'];
            $b = $this->lockBooking($bookingId, 'customer', $uid);
            $auth = $this->arrivedAuthorization($bookingId, $b);
            if ($auth['customer_safety_acknowledged_at'] !== null) {
                return $this->verifyMutualSafety($b, $auth, $uid, 'customer');
            }
            if (!empty($b['recipient_name']) && !$recipientChecked) {
                throw new DomainException('Check with your authorized recipient before acknowledging on-site safety.', 409);
            }
            $q = $this->p->prepare("UPDATE booking_travel_authorizations SET customer_safety_acknowledged_at=NOW(), customer_safety_recipient_checked=? WHERE id=? AND status='departed' AND customer_safety_acknowledged_at IS NULL");
            $q->execute([$recipientChecked ? 1 : 0, (int)$auth['id']]);
            if ($q->rowCount() !== 1) {
                throw new DomainException('Customer safety acknowledgment changed; refresh.', 409);
            }
            $this->history($b, $uid, 'customer', 'arrived', 'Registered customer acknowledged on-site safety readiness' . (!empty($b['recipient_name']) ? ' after checking with the authorized recipient.' : '.'));
            $q = $this->p->prepare('SELECT * FROM booking_travel_authorizations WHERE id=? FOR UPDATE');
            $q->execute([(int)$auth['id']]);
            $updated = $q->fetch(PDO::FETCH_ASSOC);
            if ($updated['worker_safety_acknowledged_at'] === null) {
                $this->notify((int)$b['worker_id'], 'Customer Safety Acknowledged', "Booking #{$bookingId}: The customer acknowledged on-site safety readiness. Your independent safety acknowledgment is still required before starting work.", "quote-safety-customer:{$auth['id']}:worker");
            }
            return $this->verifyMutualSafety($b, $updated, $uid, 'customer');
        });
    }

    public function acknowledgeWorkerSafety(int $bookingId): array {
        return $this->atomic(function () use ($bookingId): array {
            $u = $this->actor(['worker']);
            if (!(bool)$u['is_verified']) {
                throw new DomainException('Worker approval is required to acknowledge safety.', 403);
            }
            $uid = (int)$u['id'];
            $b = $this->lockBooking($bookingId, 'worker', $uid);
            $auth = $this->arrivedAuthorization($bookingId, $b);
            if ($auth['worker_safety_acknowledged_at'] !== null) {
                return $this->verifyMutualSafety($b, $auth, $uid, 'worker');
            }
            $this->assertAgreedScopeAndEligibility($b, true);
            $q = $this->p->prepare("UPDATE booking_travel_authorizations SET worker_safety_acknowledged_at=NOW() WHERE id=? AND status='departed' AND worker_safety_acknowledged_at IS NULL");
            $q->execute([(int)$auth['id']]);
            if ($q->rowCount() !== 1) {
                throw new DomainException('Worker safety acknowledgment changed; refresh.', 409);
            }
            $this->history($b, $uid, 'worker', 'arrived', 'Assigned worker acknowledged on-site safety readiness.');
            $q = $this->p->prepare('SELECT * FROM booking_travel_authorizations WHERE id=? FOR UPDATE');
            $q->execute([(int)$auth['id']]);
            $updated = $q->fetch(PDO::FETCH_ASSOC);
            if ($updated['customer_safety_acknowledged_at'] === null) {
                $this->notify((int)$b['customer_id'], 'Worker Safety Acknowledged', "Booking #{$bookingId}: The worker acknowledged on-site safety readiness. Your independent safety acknowledgment is required before work can begin.", "quote-safety-worker:{$auth['id']}:customer");
            }
            return $this->verifyMutualSafety($b, $updated, $uid, 'worker');
        });
    }

    public function startWork(int $bookingId): string {
        return $this->atomic(function () use ($bookingId): string {
            $u = $this->actor(['worker']);
            if (!(bool)$u['is_verified']) {
                throw new DomainException('Worker approval is required to start work.', 403);
            }
            $uid = (int)$u['id'];
            $b = $this->lockBooking($bookingId, 'worker', $uid);
            if (($b['status'] ?? '') === 'in_progress') {
                return 'in_progress';
            }
            $auth = $this->arrivedAuthorization($bookingId, $b);
            if (empty($auth['customer_safety_acknowledged_at']) || empty($auth['worker_safety_acknowledged_at']) || empty($auth['safety_verified_at'])) {
                throw new DomainException('Both customer and worker must acknowledge on-site safety before starting work.', 409);
            }
            $this->assertAgreedScopeAndEligibility($b, true);

            $qAuth = $this->p->prepare("UPDATE booking_travel_authorizations SET work_started_at=NOW() WHERE id=? AND status='departed' AND work_started_at IS NULL");
            $qAuth->execute([(int)$auth['id']]);
            $qBook = $this->p->prepare("UPDATE bookings SET status='in_progress', started_at=COALESCE(started_at, NOW()), updated_at=NOW() WHERE id=? AND status='arrived'");
            $qBook->execute([$bookingId]);
            if ($qBook->rowCount() !== 1) {
                throw new DomainException('Booking changed during work start.', 409);
            }
            // Initialize execution scope strictly from accepted quotation's agreed services (excludes staged/cancelled additions).
            $this->p->prepare("UPDATE booking_requested_services brs
                INNER JOIN booking_quotation_services bqs
                    ON bqs.booking_id = brs.booking_id AND bqs.service_id = brs.service_id AND bqs.quotation_id = ?
                SET brs.progress_status = 'in_progress'
                WHERE brs.booking_id = ? AND brs.progress_status IN ('requested','staged')")
                ->execute([(int)$b['accepted_quotation_id'], $bookingId]);

            $this->history($b, $uid, 'worker', 'in_progress', 'Mutual on-site safety acknowledged; work started on agreed quotation services.');
            $this->notify((int)$b['customer_id'], 'Service In Progress', "Booking #{$bookingId}: Both safety acknowledgments are complete and the worker has started the job.", "quote-work-started:{$auth['id']}:customer");
            return 'in_progress';
        });
    }

    public static function agreedServices(PDO $p, int $bookingId, int $quotationId): array {
        $completionFields = self::partialQuantitySchemaReady($p)
            ? 'brs.completion_actual_quantity,brs.completion_completed_scope,brs.completion_incomplete_scope,brs.completion_fixed_labor_adjustment'
            : 'NULL AS completion_actual_quantity,NULL AS completion_completed_scope,NULL AS completion_incomplete_scope,NULL AS completion_fixed_labor_adjustment';
        $q = $p->prepare("SELECT brs.service_id, brs.service_name_snapshot, bqs.quantity AS approved_quantity,
                bqs.quantity_unit, bqs.scope_note AS accepted_scope_note, brs.progress_status, brs.progress_notes, brs.completed_at,
                labor.pricing_method, labor.quantity AS labor_quantity, labor.unit_amount AS labor_unit_amount,
                labor.line_amount AS agreed_labor_amount,
                COALESCE((SELECT SUM(material.line_amount) FROM booking_quotation_items material
                    WHERE material.quotation_id=bqs.quotation_id AND material.service_id=brs.service_id AND material.item_type='material'),0) AS agreed_material_amount,
                {$completionFields}
            FROM booking_requested_services brs
            INNER JOIN booking_quotation_services bqs
                ON bqs.booking_id = brs.booking_id AND bqs.service_id = brs.service_id AND bqs.quotation_id = ?
            LEFT JOIN booking_quotation_items labor
                ON labor.quotation_id=bqs.quotation_id AND labor.service_id=brs.service_id AND labor.item_type='labor'
            WHERE brs.booking_id = ? AND brs.progress_status <> 'cancelled'
            ORDER BY brs.service_id ASC");
        $q->execute([$quotationId, $bookingId]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function completionQuantity(mixed $raw, string $unit): array {
        if (!is_string($raw) || !preg_match('/\A(?:0|[1-9]\d{0,6})(?:\.\d{1,3})?\z/D', trim($raw))) {
            throw new InvalidArgumentException('Enter a valid completed quantity with at most three decimal places.');
        }
        $value = trim($raw);
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $fraction = str_pad($fraction, 3, '0');
        if (in_array(mb_strtolower(trim($unit)), ['job', 'visit', 'point', 'fixture', 'item', 'unit'], true) && $fraction !== '000') {
            throw new InvalidArgumentException('Completed quantity for ' . $unit . ' must be a whole number.');
        }
        return [((int)$whole) . '.' . $fraction, ((int)$whole * 1000) + (int)$fraction];
    }

    private static function completionAmountCents(mixed $raw, string $label): int {
        if (!is_string($raw) || !preg_match('/\A\d{1,10}(?:\.\d{1,2})?\z/D', trim($raw))) {
            throw new InvalidArgumentException($label . ' must be a non-negative amount with at most two decimal places.');
        }
        [$whole, $fraction] = array_pad(explode('.', trim($raw), 2), 2, '0');
        return ((int)$whole * 100) + (int)str_pad($fraction, 2, '0');
    }

    private static function formatCompletionCents(int $cents): string {
        return intdiv($cents, 100) . '.' . str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function completionScope(mixed $raw, string $label): string {
        if (!is_string($raw)) {
            throw new InvalidArgumentException('Describe the ' . $label . ' for the fixed-price service.');
        }
        $value = trim($raw);
        if (mb_strlen($value) < 5 || mb_strlen($value) > 1000) {
            throw new InvalidArgumentException('Describe the ' . $label . ' in 5–1000 characters.');
        }
        return $value;
    }

    public function finishWorkDay(int $bookingId,int $dayId,string $notes): void {
        $this->atomic(function () use ($bookingId,$dayId,$notes) {
            $actor=$this->actor(['worker']);
            $uid=(int)$actor['id'];
            $b=$this->lockBooking($bookingId,'worker',$uid);
            BookingCancellation::assertNotHeld($this->p,$b);
            $days=BookingWorkDays::pending($this->p,$b);
            if (!$actor['is_verified'] || $b['status']!=='in_progress' || count($days)<2
                || (int)$days[0]['id']!==$dayId || $days[0]['scheduled_at']!==$b['scheduled_at'])
                throw new DomainException('Refresh the current workday before continuing.',409);
            $progress=trim($notes);
            if ($progress==='' || mb_strlen($progress)>1000) throw new DomainException('Enter up to 1,000 characters of progress.');
            $close=$this->p->prepare("UPDATE booking_travel_authorizations SET status='withdrawn',withdrawn_at=NOW(),
                withdrawn_by=?,withdrawal_reason='Workday finished' WHERE id=? AND booking_id=? AND status='departed'
                AND work_started_at IS NOT NULL AND completion_status='none'");
            $close->execute([$uid,$days[0]['travel_id'],$bookingId]);
            if ($close->rowCount()!==1) throw new DomainException('Start work before closing the day.',409);
            $this->p->prepare('UPDATE booking_work_days SET progress_notes=?,completed_at=NOW() WHERE id=?')
                ->execute([$progress,$dayId]);
            $next=$days[1]['scheduled_at'];
            $this->p->prepare("UPDATE bookings SET scheduled_at=?,status='accepted',started_at=NULL,
                travel_started_at=NULL,travel_started_at_ms=NULL,arrival_method=NULL,arrival_verified_at=NULL,
                arrival_lat=NULL,arrival_lng=NULL,arrival_accuracy_m=NULL,arrival_distance_m=NULL WHERE id=?")
                ->execute([$next,$bookingId]);
            $this->history($b,$uid,'worker','accepted',"Workday finished. Next visit: $next.");
            $this->notify((int)$b['customer_id'],'Workday completed',"Booking #{$bookingId}: Progress recorded. Next visit: $next.","workday:$dayId:complete");
        });
    }

    public function submitCompletionReport(int $bookingId, array $serviceOutcomes, string $notes = '', ?array $proofImageFile = null, bool $recordQuantityDetails = false): array {
        $proofPath = null;
        try {
            return $this->atomic(function () use ($bookingId, $serviceOutcomes, $notes, $proofImageFile, $recordQuantityDetails, &$proofPath): array {
                if (!self::completionSchemaReady($this->p)) {
                    throw new DomainException('Mutual completion is unavailable on this schema.', 409);
                }
                if ($recordQuantityDetails && !self::partialQuantitySchemaReady($this->p)) {
                    throw new DomainException('Partial-quantity completion is unavailable on this schema.', 409);
                }
                $u = $this->actor(['worker']);
                if (!(bool)$u['is_verified']) {
                    throw new DomainException('Worker approval is required to submit completion.', 403);
                }
                $uid = (int)$u['id'];
                $b = $this->lockBooking($bookingId, 'worker', $uid);
                BookingCancellation::assertNotHeld($this->p, $b);
                if (count(BookingWorkDays::pending($this->p,$b))>1)
                    throw new DomainException('Finish each workday before submitting the final project report.',409);
                if (($b['status'] ?? '') !== 'in_progress' || empty($b['started_at']) || empty($b['accepted_quotation_id'])) {
                    throw new DomainException('Work must be in progress before submitting a completion report.', 409);
                }
                $q = $this->p->prepare("SELECT * FROM booking_travel_authorizations WHERE booking_id=? AND status='departed' AND work_started_at IS NOT NULL ORDER BY id DESC LIMIT 1 FOR UPDATE");
                $q->execute([$bookingId]);
                $auth = $q->fetch(PDO::FETCH_ASSOC);
                if (!$auth) {
                    throw new DomainException('Active work authorization is unavailable.', 409);
                }
                if ($auth['completion_status'] === 'submitted') {
                    return $auth;
                }
                if ($auth['completion_status'] !== 'none') {
                    throw new DomainException('A completion decision has already been recorded for this booking.', 409);
                }
                if (!is_array($proofImageFile) || !isset($proofImageFile['error'])
                    || (int)$proofImageFile['error'] === UPLOAD_ERR_NO_FILE) {
                    throw new DomainException('A completion proof photo is required before submitting the itemized report.');
                }

                $agreed = self::agreedServices($this->p, $bookingId, (int)$b['accepted_quotation_id']);
                if (!$agreed) {
                    throw new DomainException('No agreed services found for this booking.', 409);
                }
                $agreedIds = array_map(fn($r) => (int)$r['service_id'], $agreed);
                foreach (array_keys($serviceOutcomes) as $sidKey) {
                    if (!in_array((int)$sidKey, $agreedIds, true)) {
                        throw new InvalidArgumentException('Completion report may only update agreed quotation services.');
                    }
                }

                $completedCount = 0;
                $incompleteCount = 0;
                $partialCount = 0;
                $updSvc = $this->p->prepare("UPDATE booking_requested_services
                    SET progress_status=?, progress_notes=?, completed_at=IF(?='completed', NOW(), NULL),
                        completion_actual_quantity=?, completion_completed_scope=?, completion_incomplete_scope=?,
                        completion_fixed_labor_adjustment=?
                    WHERE booking_id=? AND service_id=?");
                $serviceById = [];
                foreach ($agreed as $service) {
                    $serviceById[(int)$service['service_id']] = $service;
                }
                foreach ($agreedIds as $sid) {
                    $entry = $serviceOutcomes[$sid] ?? $serviceOutcomes[(string)$sid] ?? null;
                    if (!is_array($entry)) {
                        throw new InvalidArgumentException('Provide completion status for every agreed service.');
                    }
                    $status = (string)($entry['status'] ?? '');
                    if (!in_array($status, ['completed', 'not_completed', 'partially_completed'], true)) {
                        throw new InvalidArgumentException('Each agreed service must be marked completed, partially completed, or not completed.');
                    }
                    $svcNote = trim((string)($entry['reason'] ?? ''));
                    if ($status === 'not_completed' && (mb_strlen($svcNote) < 5 || mb_strlen($svcNote) > 1000)) {
                        throw new InvalidArgumentException('Provide a reason (5–1000 characters) for every incomplete service.');
                    }
                    if ($status === 'partially_completed' && !$recordQuantityDetails) {
                        throw new InvalidArgumentException('Partial completion requires the current quantity and scope fields.');
                    }

                    $service = $serviceById[$sid];
                    $storedStatus = $status === 'partially_completed' ? 'completed' : $status;
                    $actualQuantity = null;
                    $completedScope = null;
                    $incompleteScope = null;
                    $fixedAdjustment = null;
                    $pricingMethod = (string)($service['pricing_method'] ?? '');
                    if ($recordQuantityDetails && !in_array($pricingMethod, ['unit_based', 'fixed'], true)) {
                        throw new DomainException('The accepted quotation pricing method is unavailable for completion reporting.', 409);
                    }
                    if ($recordQuantityDetails && $pricingMethod === 'unit_based') {
                        $approved = self::completionQuantity((string)$service['approved_quantity'], (string)$service['quantity_unit']);
                        if ($status === 'partially_completed') {
                            [$actualQuantity, $actualMilli] = self::completionQuantity($entry['completed_quantity'] ?? null, (string)$service['quantity_unit']);
                            if ($actualMilli <= 0 || $actualMilli >= $approved[1]) {
                                throw new InvalidArgumentException('Partial unit-based completion must be above zero and below the approved quantity.');
                            }
                        } else {
                            $actualQuantity = $status === 'completed' ? $approved[0] : '0.000';
                        }
                    } elseif ($status === 'partially_completed') {
                        if ($pricingMethod !== 'fixed') {
                            throw new DomainException('The accepted quotation pricing method is unavailable for partial completion.', 409);
                        }
                        $completedScope = self::completionScope($entry['completed_scope'] ?? null, 'completed scope');
                        $incompleteScope = self::completionScope($entry['incomplete_scope'] ?? null, 'incomplete scope');
                        $fixedAdjustment = self::completionAmountCents($entry['fixed_labor_adjustment'] ?? null, 'Fixed labor adjustment');
                        $approvedLaborCents = self::completionAmountCents((string)$service['agreed_labor_amount'], 'Accepted fixed labor amount');
                        if ($fixedAdjustment > $approvedLaborCents) {
                            throw new InvalidArgumentException('Fixed labor adjustment cannot exceed the accepted fixed labor amount.');
                        }
                        $fixedAdjustment = self::formatCompletionCents($fixedAdjustment);
                    }

                    if ($status === 'completed') {
                        ++$completedCount;
                    } elseif ($status === 'not_completed') {
                        ++$incompleteCount;
                    } else {
                        ++$partialCount;
                    }
                    $updSvc->execute([
                        $storedStatus,
                        $svcNote !== '' ? mb_substr($svcNote, 0, 1000) : null,
                        $storedStatus,
                        $actualQuantity,
                        $completedScope,
                        $incompleteScope,
                        $fixedAdjustment,
                        $bookingId,
                        $sid,
                    ]);
                }

                $notes = trim($notes);
                if (!function_exists('handleSecureUpload')) {
                    require_once __DIR__ . '/../upload_helper.php';
                }
                $proofPath = handleSecureUpload($proofImageFile, 'proofs', ['image/jpeg', 'image/png', 'image/webp']);
                $updAuth = $this->p->prepare("UPDATE booking_travel_authorizations SET completion_status='submitted', worker_completion_submitted_at=NOW(), worker_completion_notes=?, worker_completion_evidence=? WHERE id=? AND completion_status='none'");
                $updAuth->execute([$notes !== '' ? mb_substr($notes, 0, 2000) : null, $proofPath, (int)$auth['id']]);
                if ($updAuth->rowCount() !== 1) {
                    throw new DomainException('Completion report state changed; refresh.', 409);
                }
                if ($proofPath !== null) {
                    $this->p->prepare('UPDATE bookings SET proof_image=?, updated_at=NOW() WHERE id=?')->execute([$proofPath, $bookingId]);
                }

                $this->history($b, $uid, 'worker', 'in_progress', "Worker submitted itemized completion report ({$completedCount} completed, {$partialCount} partially completed, {$incompleteCount} incomplete). Awaiting customer confirmation.");
                $this->notify((int)$b['customer_id'], 'Completion Report Submitted', "Booking #{$bookingId}: Your worker submitted the itemized completion report ({$completedCount} completed, {$partialCount} partially completed, {$incompleteCount} incomplete). Please review and confirm or report any issues.", "quote-completion-submitted:{$auth['id']}:customer");
                $q->execute([$bookingId]);
                return $q->fetch(PDO::FETCH_ASSOC);
            });
        } catch (Throwable $e) {
            if ($proofPath !== null && function_exists('deletePrivateUploadFile')) {
                deletePrivateUploadFile($proofPath);
            }
            throw $e;
        }
    }

    public function confirmCompletion(int $bookingId, bool $recipientChecked = false): string {
        return $this->atomic(function () use ($bookingId, $recipientChecked): string {
            if (!self::completionSchemaReady($this->p)) {
                throw new DomainException('Mutual completion is unavailable on this schema.', 409);
            }
            $u = $this->actor(['customer']);
            $uid = (int)$u['id'];
            $b = $this->lockBooking($bookingId, 'customer', $uid);
            if (($b['status'] ?? '') === 'completed') {
                require_once __DIR__ . '/SpecificQuoteSettlementService.php';
                (new SpecificQuoteSettlementService($this->p))->ensureFullCompletionSettlement($bookingId);
                return 'completed';
            }
            BookingCancellation::assertNotHeld($this->p, $b);
            if (($b['status'] ?? '') !== 'in_progress') {
                throw new DomainException('Job completion requires an active in-progress booking.', 409);
            }
            $q = $this->p->prepare("SELECT * FROM booking_travel_authorizations WHERE booking_id=? AND status='departed' AND work_started_at IS NOT NULL ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $q->execute([$bookingId]);
            $auth = $q->fetch(PDO::FETCH_ASSOC);
            if (!$auth || $auth['completion_status'] === 'none') {
                throw new DomainException('The worker must submit an itemized completion report first.', 409);
            }
            if ($auth['completion_status'] === 'disputed') {
                throw new DomainException('This completion report is disputed and requires review.', 409);
            }
            if ($auth['completion_status'] !== 'submitted') {
                throw new DomainException('Completion report is not awaiting confirmation.', 409);
            }
            if (!empty($b['recipient_name']) && !$recipientChecked) {
                throw new DomainException('Consult with your authorized recipient before confirming job completion.', 409);
            }
            $updAuth = $this->p->prepare("UPDATE booking_travel_authorizations SET completion_status='confirmed', customer_completion_confirmed_at=NOW(), customer_completion_recipient_checked=?, completion_verified_at=NOW() WHERE id=? AND completion_status='submitted'");
            $updAuth->execute([$recipientChecked ? 1 : 0, (int)$auth['id']]);
            if ($updAuth->rowCount() !== 1) {
                throw new DomainException('Completion confirmation changed; refresh.', 409);
            }
            $updBook = $this->p->prepare("UPDATE bookings SET status='completed', completed_at=NOW(), updated_at=NOW() WHERE id=? AND status='in_progress'");
            $updBook->execute([$bookingId]);
            if ($updBook->rowCount() !== 1) {
                throw new DomainException('Booking changed during completion confirmation.', 409);
            }
            if (BookingWorkDays::ready($this->p)) {
                $this->p->prepare('UPDATE booking_work_days SET completed_at=NOW(),progress_notes=? WHERE booking_id=? AND quotation_id=? AND travel_id=? AND completed_at IS NULL')
                    ->execute([mb_substr((string)$auth['worker_completion_notes'],0,1000),$bookingId,$b['accepted_quotation_id'],$auth['id']]);
            }
            require_once __DIR__ . '/SpecificQuoteSettlementService.php';
            (new SpecificQuoteSettlementService($this->p))->ensureFullCompletionSettlement($bookingId);
            $this->history($b, $uid, 'customer', 'completed', 'Registered customer confirmed itemized job completion' . (!empty($b['recipient_name']) ? ' after consulting authorized recipient.' : '.') . ' Conditional Settlement Policy evaluated for final payable amount.');
            $this->notify((int)$b['worker_id'], 'Job Completion Confirmed', "Booking #{$bookingId}: The customer confirmed your itemized completion report.", "quote-completion-confirmed:{$auth['id']}:worker");
            return 'completed';
        });
    }

    public function disputeCompletion(int $bookingId, string $reason): array {
        return $this->atomic(function () use ($bookingId, $reason): array {
            if (!self::completionSchemaReady($this->p)) {
                throw new DomainException('Mutual completion is unavailable on this schema.', 409);
            }
            $u = $this->actor(['customer']);
            $uid = (int)$u['id'];
            $reason = trim($reason);
            if (mb_strlen($reason) < 10 || mb_strlen($reason) > 1000) {
                throw new InvalidArgumentException('Provide a dispute or defect reason (10–1000 characters).');
            }
            $b = $this->lockBooking($bookingId, 'customer', $uid);
            BookingCancellation::assertNotHeld($this->p, $b);
            if (($b['status'] ?? '') !== 'in_progress') {
                throw new DomainException('Completion disputes require an active in-progress booking.', 409);
            }
            $q = $this->p->prepare("SELECT * FROM booking_travel_authorizations WHERE booking_id=? AND status='departed' AND work_started_at IS NOT NULL ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $q->execute([$bookingId]);
            $auth = $q->fetch(PDO::FETCH_ASSOC);
            if (!$auth || $auth['completion_status'] === 'none') {
                throw new DomainException('The worker must submit an itemized completion report first.', 409);
            }
            if ($auth['completion_status'] === 'disputed') {
                return $auth;
            }
            if ($auth['completion_status'] !== 'submitted') {
                throw new DomainException('Completion report can no longer be disputed here.', 409);
            }
            $updAuth = $this->p->prepare("UPDATE booking_travel_authorizations SET completion_status='disputed', customer_completion_disputed_at=NOW(), customer_completion_dispute_reason=? WHERE id=? AND completion_status='submitted'");
            $updAuth->execute([$reason, (int)$auth['id']]);
            if ($updAuth->rowCount() !== 1) {
                throw new DomainException('Completion dispute state changed; refresh.', 409);
            }
            $this->p->prepare('UPDATE bookings SET requires_admin_review=1, updated_at=NOW() WHERE id=? AND status=\'in_progress\'')->execute([$bookingId]);
            $this->history($b, $uid, 'customer', 'in_progress', 'Customer disputed completion / reported defective work: ' . $reason);
            $this->notify((int)$b['worker_id'], 'Completion Disputed', "Booking #{$bookingId}: The customer disputed completion or reported defective work: {$reason}", "quote-completion-disputed:{$auth['id']}:worker");
            $admins = $this->p->query("SELECT id FROM users WHERE role='admin' AND is_active=1")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($admins as $adminId) {
                $this->notify((int)$adminId, 'Specific-Quote Completion Disputed', "Booking #{$bookingId}: Customer disputed completion: {$reason}", "quote-completion-disputed:{$bookingId}:admin:{$adminId}");
            }
            $q->execute([$bookingId]);
            return $q->fetch(PDO::FETCH_ASSOC);
        });
    }

    public function resolveCompletionDispute(int $bookingId, string $reason): void {
        $this->atomic(function () use ($bookingId, $reason): void {
            if (!self::completionSchemaReady($this->p)) {
                throw new DomainException('Completion dispute review is unavailable on this schema.', 409);
            }
            $u = $this->actor(['admin']);
            $adminId = (int)$u['id'];
            $reason = trim($reason);
            if (mb_strlen($reason) < 10 || mb_strlen($reason) > 1000) {
                throw new InvalidArgumentException('Provide an administrator review rationale of 10–1000 characters.');
            }
            $b = $this->lockBooking($bookingId, 'admin', $adminId);
            if (($b['status'] ?? '') !== 'in_progress' || empty($b['requires_admin_review'])) {
                throw new DomainException('This booking has no open administrator completion review.', 409);
            }
            $q = $this->p->prepare("SELECT * FROM booking_travel_authorizations
                WHERE booking_id=? AND status='departed' AND work_started_at IS NOT NULL
                ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $q->execute([$bookingId]);
            $auth = $q->fetch(PDO::FETCH_ASSOC);
            if (!$auth || ($auth['completion_status'] ?? '') !== 'disputed') {
                throw new DomainException('This booking has no disputed completion report to review.', 409);
            }
            $upd = $this->p->prepare("UPDATE bookings SET requires_admin_review=0,updated_at=NOW()
                WHERE id=? AND status='in_progress' AND requires_admin_review=1");
            $upd->execute([$bookingId]);
            if ($upd->rowCount() !== 1) {
                throw new DomainException('Completion review state changed; refresh and try again.', 409);
            }
            recordAdminAudit($this->p, $adminId, 'booking.completion_dispute_reviewed', 'booking', $bookingId, $reason,
                ['requires_admin_review' => 1, 'completion_status' => 'disputed'],
                ['requires_admin_review' => 0, 'completion_status' => 'disputed']);
            foreach ([(int)$b['customer_id'], (int)$b['worker_id']] as $recipientId) {
                $this->notify($recipientId, 'Completion Dispute Reviewed',
                    "Booking #{$bookingId}: An administrator reviewed the completion dispute. The original disputed report remains on record.",
                    "quote-completion-review:{$bookingId}:{$recipientId}");
            }
        });
    }

    private function withdrawDepartedLocked(array $b, int $uid, string $role, string $reason, bool $delayRemedy): string {
            $bookingId = (int)$b['id'];
            $prefix = $delayRemedy ? 'Penalty-free overdue arrival cancellation' : 'Emergency/safety withdrawal';
            $notice = $delayRemedy ? 'Overdue Arrival Cancellation' : 'Emergency / Safety Withdrawal';
            if (!in_array(($b['status'] ?? ''), ['accepted','arrived','in_progress'], true) || empty($b['travel_started_at'])) {
                throw new DomainException('Post-departure withdrawal requires an active travel, arrived, or in-progress booking.', 409);
            }
            $this->p->prepare("UPDATE booking_travel_authorizations SET status='withdrawn', withdrawn_at=NOW(), withdrawn_by=?, withdrawal_reason=? WHERE booking_id=? AND status IN ('requested','confirmed','departed')")
                ->execute([$uid, $prefix . ': ' . mb_substr($reason, 0, 450), $bookingId]);
            $this->p->prepare("UPDATE booking_quotations SET status='withdrawn', decided_at=NOW(), decision_reason=? WHERE booking_id=? AND status='offered'")
                ->execute([$prefix . ': ' . mb_substr($reason, 0, 450), $bookingId]);
            $upd = $this->p->prepare("UPDATE bookings SET status='cancelled', cancelled_by=?, updated_at=NOW() WHERE id=? AND status IN ('accepted','arrived','in_progress') AND travel_started_at IS NOT NULL");
            $upd->execute([$role, $bookingId]);
            if ($upd->rowCount() !== 1) {
                throw new DomainException('Booking state changed; refresh and retry.', 409);
            }
            $this->history($b, $uid, $role, 'cancelled', $prefix . ': ' . $reason);
            $recipients = $role === 'admin' ? [(int)$b['customer_id'], (int)$b['worker_id']] : [$role === 'worker' ? (int)$b['customer_id'] : (int)$b['worker_id']];
            foreach ($recipients as $recipient) {
                $this->notify($recipient, $notice, "Booking #{$bookingId}: {$prefix}: {$reason}", "quote-" . ($delayRemedy ? 'delay-cancel' : 'emergency') . ":{$bookingId}:{$recipient}");
            }
            $admins = $this->p->query("SELECT id FROM users WHERE role='admin' AND is_active=1")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($admins as $adminId) {
                $this->notify((int)$adminId, $notice, "Booking #{$bookingId} ({$role}): {$prefix}: {$reason}", "quote-" . ($delayRemedy ? 'delay-cancel' : 'emergency') . ":{$bookingId}:admin:{$adminId}");
            }
            return 'cancelled';
    }

    public function emergencyWithdraw(int $bookingId, string $reason): string {
        return $this->atomic(function () use ($bookingId, $reason): string {
            $u = $this->actor(['customer', 'worker', 'admin'], true);
            $uid = (int)$u['id'];
            $role = (string)$u['role'];
            $reason = trim($reason);
            if (mb_strlen($reason) < 10 || mb_strlen($reason) > 1000) {
                throw new InvalidArgumentException('Provide an emergency/safety withdrawal reason of at least 10 characters.');
            }
            $b = $this->lockBooking($bookingId, $role, $uid);
            return $this->withdrawDepartedLocked($b, $uid, $role, $reason, false);
        });
    }
}
