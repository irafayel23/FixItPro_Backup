<?php
require_once __DIR__.'/../booking_model.php';
require_once __DIR__ . '/BookingStateMachine.php';
require_once __DIR__ . '/../customer_profile.php';
require_once __DIR__ . '/../upload_helper.php';
require_once __DIR__ . '/AppointmentValidator.php';
require_once __DIR__ . '/TravelEligibility.php';
require_once __DIR__ . '/ArrivalPolicy.php';
require_once __DIR__ . '/ActiveJobPolicy.php';
require_once __DIR__ . '/BookingCancellation.php';
require_once __DIR__ . '/BookingCancellationActions.php';
require_once __DIR__ . '/ScopeReviewService.php';

class BookingService {
    use BookingCancellationActions;

    private function rejectRetiredBookingForActor(int $bookingId, string $actorRole, string $operation, string $authorizationError): void {
        if ($this->role !== $actorRole) {
            throw new DomainException($authorizationError, 403);
        }
        $stmt = $this->pdo->prepare('SELECT * FROM bookings WHERE id=?');
        $stmt->execute([$bookingId]);
        $booking = $stmt->fetch(PDO::FETCH_ASSOC);
        $ownerColumn = $actorRole === ROLE_CUSTOMER ? 'customer_id' : 'worker_id';
        if (!$booking || (int)$booking[$ownerColumn] !== $this->userId) {
            throw new DomainException($authorizationError, 403);
        }
        assertLegacyBookingModel($booking);
        $this->assertLegacyLifecycleRetired($booking, $operation);
        throw new LogicException('The legacy lifecycle retirement guard did not reject the booking.');
    }

    private function assertLegacyLifecycleRetired(array $booking, string $operation): void {
        if (($booking['booking_model'] ?? 'legacy_hourly') === 'legacy_hourly') {
            throw new DomainException('Legacy hourly booking ' . $operation . ' is retired. Historical records remain available for review.', 410);
        }
    }

    public const STATUS_PENDING              = 'pending';
    public const STATUS_ACCEPTED             = 'accepted';
    public const STATUS_ARRIVED              = 'arrived';
    public const STATUS_IN_PROGRESS          = 'in_progress';
    public const STATUS_COMPLETED            = 'completed';
    public const STATUS_CANCELLED            = 'cancelled';
    public const STATUS_EXPIRED              = 'expired';
    public const STATUS_RESCHEDULE_REQUESTED = 'reschedule_requested';
    public const STATUS_DECLINED             = 'declined';
    public const STATUS_UNAVAILABLE_CONFLICT = 'unavailable_conflict';
    public const STATUS_ENDED_EARLY = 'ended_early';
    public const STATUS_OVERDUE              = 'overdue';

    public const MIN_DESCRIPTION_WORDS = 5;

    public const STANDARD_SLOTS = AppointmentValidator::STANDARD_SLOTS;

    public const ALLOWED_TRANSITIONS = BookingStateMachine::TRANSITIONS;

    private PDO $pdo;
    private int $userId;
    private string $role;

    public function __construct(PDO $pdo, int $userId, string $role) {
        $this->pdo = $pdo;
        $this->userId = $userId;
        $this->role = $role;
    }

    public static function canTransition(string $from, string $to): bool {
        return BookingStateMachine::canTransition($from, $to);
    }

    /**
     * Counts words using Unicode-aware matching consistent with JavaScript.
     * Matches sequences of letters and numbers with optional internal hyphens or apostrophes.
     * Excludes punctuation-only input.
     */
    public static function countWords(string $text): int {
        if (trim($text) === '') {
            return 0;
        }
        preg_match_all('/[\p{L}\p{N}]+(?:[\'’\-][\p{L}\p{N}]+)*/u', $text, $matches);
        return isset($matches[0]) ? count($matches[0]) : 0;
    }

    private function notify(int $userId, string $title, string $message, string $type, string $dedupeKey, bool $outbox = false): void {
        // A later proposal/rejection is a distinct event on the same booking.
        if (preg_match('/^booking:(\d+):(?:reschedule_|proposal_expired)/', $dedupeKey, $event)) {
            $history = $this->pdo->prepare('SELECT id FROM booking_status_history WHERE booking_id=? ORDER BY id DESC LIMIT 1');
            $history->execute([(int)$event[1]]);
            $dedupeKey .= ':event:' . (int)$history->fetchColumn();
        }
        if ($outbox) {
            BookingCancellation::enqueue($this->pdo, $userId, $title, $message, $type, $dedupeKey);
            return;
        }
        $stmt = $this->pdo->prepare("INSERT INTO notifications (user_id, title, message, type, dedupe_key) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE id=id");
        $stmt->execute([$userId, $title, $message, $type, $dedupeKey]);
    }

    private function atomically(callable $operation) {
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $result = $operation();
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
            return $result;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function sharedSchedulingGuardEnabled(): bool {
        return AppointmentValidator::schedulingGuardEnabled($this->pdo);
    }

    /** Transaction-owned lock survives nested service calls until the caller commits. */
    private function lockSchedulingRow(): void {
        if (!$this->sharedSchedulingGuardEnabled()) return;
        if (!$this->pdo->inTransaction()) throw new LogicException('Scheduling lock requires a transaction.');
        $name = 'booking-offer-scheduling';
        // The upsert takes an exclusive lock immediately, avoiding concurrent
        // shared-to-exclusive lock upgrades when the guard row already exists.
        $insert = $this->pdo->prepare('INSERT INTO system_jobs (job_key) VALUES (?) ON DUPLICATE KEY UPDATE job_key=VALUES(job_key)');
        $insert->execute([$name]);
        $lock = $this->pdo->prepare('SELECT job_key FROM system_jobs WHERE job_key=? FOR UPDATE');
        $lock->execute([$name]);
        if ($lock->fetchColumn() !== $name) throw new RuntimeException('Scheduling lock unavailable.');
    }

    /** Serialize reservation decisions across both workers and customers. */
    private function scheduleSynchronized(callable $operation) {
        return $this->atomically(function () use ($operation) {
            $this->lockSchedulingRow();
            return $operation();
        });
    }

    private function scheduleAtomically(callable $operation) {
        if (!$this->sharedSchedulingGuardEnabled()) return $this->atomically($operation);
        $callerOwnsTransaction = $this->pdo->inTransaction();
        for ($attempt = 0; ; ++$attempt) {
            try {
                return $this->scheduleSynchronized($operation);
            } catch (PDOException $exception) {
                $code = (int)($exception->errorInfo[1] ?? 0);
                // Only retry a fully rolled-back service-owned transaction. The
                // caller must decide how to retry a transaction it owns.
                if ($callerOwnsTransaction || !in_array($code, [1205, 1213], true) || $attempt >= 2) throw $exception;
                usleep(10000 * ($attempt + 1));
            }
        }
    }

    private function updateStatus(int $bookingId, string $status, ?string $currentStatus = null, ?string $reason = null): void {
        if ($currentStatus !== null && !self::canTransition($currentStatus, $status)) {
            $isAdmin = ($this->role === 'admin' || (defined('ROLE_ADMIN') && $this->role === ROLE_ADMIN));
            if (!$isAdmin) {
                throw new Exception("Invalid status transition from '$currentStatus' to '$status'.");
            }
        }
        $sql = 'UPDATE bookings SET status=?, updated_at=NOW() WHERE id=?';
        $params = [$status, $bookingId];
        if ($currentStatus !== null) {
            $sql .= ' AND status=?';
            $params[] = $currentStatus;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        if ($stmt->rowCount() !== 1) {
            throw new Exception('This booking was already updated. Refresh the page and review its current status.');
        }
        $history = $this->pdo->prepare('INSERT INTO booking_status_history (booking_id,from_status,to_status,changed_by,actor_role,reason) VALUES (?,?,?,?,?,?)');
        $changedBy = $this->userId > 0 ? $this->userId : null;
        $history->execute([$bookingId, $currentStatus, $status, $changedBy, $this->role, $reason]);
    }

    /** Called inside the reservation transaction while the scheduling lock is held. */
    private function closeConflictingOffers(array $confirmed): void {
        $start = strtotime((string)$confirmed['scheduled_at']);
        if ($start === false) throw new LogicException('Confirmed appointment has no valid start.');
        $end = $start + (BookingPricing::reservationMinutes($confirmed) * 60);
        $confirmedBuffer = BookingPricing::travelBufferMinutes($confirmed);
        if (AppointmentValidator::multipleOffersEnabled($this->pdo)) {
            $query = $this->pdo->prepare("SELECT id,customer_id,worker_id,scheduled_at,estimated_duration_hours,travel_buffer_minutes,
                status,created_at,pending_expires_at,cancellation_policy_version FROM bookings
                WHERE status='pending' AND id<>? AND worker_id=? ORDER BY id FOR UPDATE");
            $query->execute([(int)$confirmed['id'], (int)$confirmed['worker_id']]);
            foreach ($query->fetchAll() as $offer) {
                if (AppointmentValidator::isPendingRequestExpired($offer)) continue;
                $offerStart = strtotime((string)$offer['scheduled_at']);
                if ($offerStart === false) throw new LogicException('Pending offer has no valid start.');
                $offerEnd = $offerStart + (BookingPricing::reservationMinutes($offer) * 60);
                $buffer = max($confirmedBuffer, BookingPricing::travelBufferMinutes($offer)) * 60;
                if (!($start < $offerEnd + $buffer && $offerStart < $end + $buffer)) continue;
                $id = (int)$offer['id'];
                $this->updateStatus($id, self::STATUS_UNAVAILABLE_CONFLICT, self::STATUS_PENDING, 'Automatically closed because a confirmed appointment conflicts.');
                $outbox = !empty($offer['cancellation_policy_version']);
                $customerMessage = 'The worker is no longer available at this time. Choose another worker or time.';
                $workerMessage = 'This request conflicts with another confirmed appointment on your schedule.';
                $this->notify((int)$offer['customer_id'], 'Request unavailable', $customerMessage, 'booking', "booking:$id:offer_conflict:customer", $outbox);
                $this->notify((int)$offer['worker_id'], 'Request unavailable', $workerMessage, 'booking', "booking:$id:offer_conflict:worker", $outbox);
            }
        }
        $qpQuery = $this->pdo->prepare("SELECT b.id, b.customer_id, b.worker_id, b.scheduled_at, b.estimated_duration_hours, b.travel_buffer_minutes, q.proposed_scheduled_at, q.estimated_duration_minutes
            FROM bookings b
            LEFT JOIN booking_quotations q ON q.booking_id = b.id AND q.status = 'offered'
            WHERE b.status = 'quotation_pending' AND b.booking_model = 'specific_quote' AND b.id <> ? AND b.worker_id = ?
            ORDER BY b.id FOR UPDATE");
        $qpQuery->execute([(int)$confirmed['id'], (int)$confirmed['worker_id']]);
        foreach ($qpQuery->fetchAll() as $qp) {
            $qpAt = (string)($qp['proposed_scheduled_at'] ?: $qp['scheduled_at']);
            $qpStart = strtotime($qpAt);
            if ($qpStart === false) continue;
            $qpEnd = $qpStart + (BookingPricing::reservationMinutes($qp) * 60);
            $buffer = max($confirmedBuffer, BookingPricing::travelBufferMinutes($qp)) * 60;
            if (!($start < $qpEnd + $buffer && $qpStart < $end + $buffer)) continue;
            $qpId = (int)$qp['id'];
            $this->notify((int)$qp['customer_id'], 'Schedule conflict notice', "Request #{$qpId} now conflicts with another confirmed appointment near {$qpAt}. The worker may submit a revised quotation.", 'booking', "booking:{$qpId}:quote_conflict:customer:" . (int)$confirmed['id'], false);
            $this->notify((int)$qp['worker_id'], 'Schedule conflict notice', "Request #{$qpId} now conflicts with another confirmed appointment on your schedule near {$qpAt}. You may submit a revised quotation.", 'booking', "booking:{$qpId}:quote_conflict:worker:" . (int)$confirmed['id'], false);
        }
    }

    /**
     * Inspect and generate available time slots for a worker on a specific date.
     */
    public function getAvailableSlots(int $workerId, string $date, mixed $estimatedDuration = 2, ?int $categoryId = null): array {
        $estimatedDuration = BookingPricing::estimatedDuration($estimatedDuration);
        $timestamp = strtotime($date);
        if (!$timestamp) {
            throw new InvalidArgumentException("Invalid date format.");
        }
        $todayStr = date('Y-m-d');
        if ($date < $todayStr) {
            throw new InvalidArgumentException("Cannot view slots for past dates.");
        }
        $maxHorizonDays = defined('BOOKING_MAX_HORIZON_DAYS') ? (int)BOOKING_MAX_HORIZON_DAYS : 0;
        if ($maxHorizonDays > 0) {
            $maxDate = date('Y-m-d', strtotime("+{$maxHorizonDays} days"));
            if ($date > $maxDate) {
                throw new InvalidArgumentException("Bookings can only be scheduled up to {$maxHorizonDays} days in advance.");
            }
        }

        $validator = new AppointmentValidator($this->pdo);
        $worker = $validator->getWorkerContext($workerId);
        if (!$worker) {
            throw new Exception("Worker not found or inactive.");
        }
        if ($categoryId !== null) {
            require_once __DIR__ . '/../worker_profile_workflows.php';
            require_once __DIR__ . '/WorkerCategoryEligibilityService.php';
            if (workerEligibilitySchemaReady($this->pdo)) {
                $eval = (new WorkerCategoryEligibilityService($this->pdo))->evaluateCategoryEligibility((int)$worker['profile_id'], $categoryId, $date);
                if (!$eval['eligible']) throw new InvalidArgumentException('This worker is not eligible for the selected service on this date.');
            }
        }
        $rateSql = 'SELECT ws.category_id,ws.hourly_rate FROM worker_services ws JOIN categories c ON c.id=ws.category_id AND c.is_active=1 WHERE ws.worker_id=? AND ws.hourly_rate>0';
        if (function_exists('workerEligibilitySchemaReady') && workerEligibilitySchemaReady($this->pdo)) $rateSql .= " AND ws.status='eligible'";
        if ($categoryId !== null) $rateSql .= ' AND ws.category_id=?';
        $rateStmt = $this->pdo->prepare($rateSql . ' ORDER BY ws.category_id');
        $rateStmt->execute($categoryId !== null ? [(int)$worker['profile_id'],$categoryId] : [(int)$worker['profile_id']]);
        $serviceRates = $rateStmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($serviceRates) !== 1) throw new InvalidArgumentException('Choose one eligible service to see its estimate.');
        $serviceRate = (float)$serviceRates[0]['hourly_rate'];

        $isOnline = (bool)$worker['is_available'];
        $acceptsAdvance = (bool)($worker['accepts_advance_booking'] ?? 1);

        // Share the read-only availability inputs across the five start times.
        // Booking creation and acceptance still revalidate live under their locks.
        $validator = $validator->forSlotPreview([$workerId => null], [$date]);
        $slots = [];

        foreach (AppointmentValidator::STANDARD_SLOTS as $slotTime) {
            $slotDateTimeStr = $date . ' ' . $slotTime . ':00';
            $slotTimestamp = strtotime($slotDateTimeStr);
            $label = date('h:i A', $slotTimestamp);

            $validation = $validator->validateAppointment($workerId, $slotDateTimeStr, [
                'for_slot_view' => true,
                'estimated_duration_hours' => $estimatedDuration,
            ]);

            if ($validation['valid']) {
                $slots[] = [
                    'time'      => $slotTime,
                    'label'     => $label,
                    'datetime'  => $slotDateTimeStr,
                    'available' => true,
                    'status'    => 'available',
                    'reason'    => '',
                ];
            } else {
                $reason = $validation['reason'];
                $status = 'unavailable';

                if (stripos($reason, 'past') !== false || stripos($reason, 'in advance') !== false || stripos($reason, 'tomorrow') !== false) {
                    $status = 'past';
                } elseif (stripos($reason, 'conflicting') !== false || stripos($reason, 'booked') !== false) {
                    $status = 'booked';
                }

                $slots[] = [
                    'time'      => $slotTime,
                    'label'     => $label,
                    'datetime'  => $slotDateTimeStr,
                    'available' => false,
                    'status'    => $status,
                    'reason'    => $reason,
                ];
            }
        }

        $availableCount = count(array_filter($slots, fn($s) => $s['available']));

        return [
            'worker_id'               => $workerId,
            'worker_name'             => $worker['name'],
            'is_available'            => $isOnline,
            'is_online'               => $isOnline,
            'accepts_advance_booking' => $acceptsAdvance,
            'hourly_rate'             => $serviceRate,
            'minimum_billable_hours'  => (float)$worker['minimum_billable_hours'],
            'estimated_duration_hours' => $estimatedDuration,
            'estimated_labor_cost' => BookingPricing::laborCost($serviceRate, $estimatedDuration, (float)$worker['minimum_billable_hours']),
            'date'                    => $date,
            'slots'                   => $slots,
            'available_count'         => $availableCount,
            'total_slots'             => count($slots),
        ];
    }

    /** Retired retry entry point retained as a fail-closed public service boundary. */
    public function createBookingOnce(int $customerId, string $key, string $fingerprint, callable $create): array {
        throw new DomainException('Legacy category-only hourly booking creation is retired. Use specific-service discovery and quotation requests.', 403);
    }

    /** Retired category-only booking entry point retained for fail-closed compatibility. */
    public function createBooking(
        int $customerId,
        int $workerId,
        int $categoryId,
        string $scheduledAt,
        string $description,
        string $address,
        ?float $lat,
        ?float $lng,
        ?array $photoFile = null,
        bool $isAdvanceBooking = false,
        mixed $estimatedDuration = 2,
        bool $destinationConfirmed = false,
        ?string $requestKey = null,
        ?string $requestFingerprint = null,
        array $policyAgreement = []
    ): array {
        throw new DomainException('Legacy category-only hourly booking creation is retired. Use specific-service discovery and quotation requests.', 403);
    }

    /** Server-owned clock; overridden only by deterministic test subclasses. */
    protected function acceptanceNow(): int { return time(); }

    public function accept(array $booking, array $policyAgreement = []): string {
        if ($this->role !== ROLE_WORKER || (int)($booking['worker_id'] ?? 0) !== $this->userId) {
            throw new DomainException('You are not authorized to accept this booking.', 403);
        }
        $this->rejectRetiredBookingForActor((int)($booking['id'] ?? 0), ROLE_WORKER, 'acceptance', 'You are not authorized to accept this booking.');
        throw new LogicException('The retired legacy acceptance guard did not reject the booking.');
    }

    public function decline(array $booking, string $reason): string {
        if (($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote') {
            throw new DomainException('Specific-service quotation bookings must be declined through quotation_requests.php.');
        }
        $this->rejectRetiredBookingForActor((int)($booking['id'] ?? 0), ROLE_WORKER, 'decline', 'Only the assigned worker may decline a booking.');
        throw new LogicException('The retired legacy decline guard did not reject the booking.');
    }

    public function cancel(array $booking, string $reason = '', string $requestKey = ''): string {
        return $this->atomically(function () use ($booking, $reason, $requestKey): string {
        $currentBooking = $this->lockBookingForUpdate((int)$booking['id']);
        if (!$currentBooking) {
            throw new Exception('Booking no longer exists or its worker profile is unavailable.');
        }
        if (!self::canTransition($currentBooking['status'], self::STATUS_CANCELLED)) {
            throw new Exception("This booking cannot be cancelled at its current status.");
        }
        if (BookingCancellation::isGoverned($currentBooking)) {
            return $this->applyCancellation($currentBooking, 'cancel_now', ['reason'=>$reason, 'case_request_key'=>$requestKey]);
        }
        $allowedStatuses = ['pending', 'accepted', 'reschedule_requested'];
        $isAdmin = ($this->role === ROLE_ADMIN || $this->role === 'admin');
        $isWorker = ($this->role === ROLE_WORKER || $this->role === 'worker');
        if ($isWorker && $currentBooking['status'] !== 'accepted') {
            throw new Exception('Workers may cancel an accepted booking only before arrival.');
        }
        if (!$isAdmin && !$isWorker && !in_array($currentBooking['status'], $allowedStatuses, true)) {
            throw new Exception("This booking cannot be cancelled at its current status.");
        }
        $reason = trim($reason);
        if (($isWorker || $isAdmin) && in_array($currentBooking['status'], ['accepted', 'overdue'], true) && $reason === '') {
            throw new Exception('A reason is required to cancel an accepted booking.');
        }
        $isLateWorkerCancellation = false;
        if ($isWorker) {
            $lateCheck = $this->pdo->prepare('SELECT ? <= DATE_ADD(NOW(), INTERVAL 2 HOUR)');
            $lateCheck->execute([$currentBooking['scheduled_at']]);
            $isLateWorkerCancellation = (bool)$lateCheck->fetchColumn();
        }
        $historyReason = ($isWorker || $isAdmin) && $reason !== '' ? $reason : null;
        if ($isLateWorkerCancellation) {
            $historyReason = 'Late cancellation (within 2 hours of scheduled time). Reason: ' . $reason;
        }
        
        $newStatus = 'cancelled';
        $cancelledBy = $isAdmin ? 'admin' : ($isWorker ? 'worker' : ($this->role === ROLE_CUSTOMER ? 'customer' : 'system'));
        $stmt = $this->pdo->prepare('UPDATE bookings SET cancelled_by=?, proposed_time=NULL, proposal_expires_at=NULL, reschedule_requested_by=NULL, pending_expires_at=NULL, travel_started_at=NULL, travel_started_at_ms=NULL, updated_at=NOW() WHERE id=?');
        $stmt->execute([$cancelledBy, (int)$currentBooking['id']]);
        $this->updateStatus((int)$currentBooking['id'], $newStatus, $currentBooking['status'], $historyReason);
        $this->pdo->prepare("UPDATE booking_arrival_requests SET status='rejected', resolved_by=?, resolved_actor_role=?, resolution_reason='Booking cancelled before manual arrival could be confirmed.', resolved_at=NOW() WHERE booking_id=? AND status='pending'")
            ->execute([$this->userId, $this->role, (int)$currentBooking['id']]);
        $actor = $isAdmin ? 'An administrator' : ($this->role === 'customer' ? 'The customer' : 'The worker');
        if ($isWorker) {
            $categoryStmt = $this->pdo->prepare('SELECT category_id FROM bookings WHERE id=?');
            $categoryStmt->execute([(int)$currentBooking['id']]);
            $categoryId = (int)$categoryStmt->fetchColumn();
            $rebookPage = BookingPricing::specificQuoteEnabled($this->pdo) ? 'discover.php' : 'book.php';
            $rebookUrl = defined('BASE_URL')
                ? BASE_URL . '/customer/' . $rebookPage . '?category=' . $categoryId
                : '/customer/' . $rebookPage . '?category=' . $categoryId;
            $lateLabel = $isLateWorkerCancellation ? ' This was a late cancellation within two hours of the scheduled time.' : '';
            $message = 'The worker cancelled this booking.' . $lateLabel
                . ' Reason: ' . $reason
                . ' You can rebook with another available worker. Rebook with another worker: ' . $rebookUrl;
        } else {
            $message = $actor . ' cancelled this booking. Contact support if you believe this was done in error.';
        }
        $recipients = $isAdmin ? [$currentBooking['customer_id'], $currentBooking['worker_id']] : [($this->role === 'customer') ? $currentBooking['worker_id'] : $currentBooking['customer_id']];
        foreach (array_unique($recipients) as $recipientId) {
            $this->notify((int)$recipientId, 'Booking Cancelled', $message, 'booking', 'booking:' . $currentBooking['id'] . ':cancelled:' . $recipientId);
        }
        return $newStatus;
        });
    }

    public function fileWorkerNoShowComplaint(int $bookingId, string $subject, string $description): int {
        return $this->atomically(function () use ($bookingId, $subject, $description): int {
            if ($this->role !== ROLE_CUSTOMER) {
                throw new Exception('Only the customer can file a worker no-show complaint.');
            }

            $booking = $this->lockBookingForUpdate($bookingId);
            if (!$booking || (int)$booking['customer_id'] !== $this->userId) {
                throw new Exception('Booking not found or you are not authorized to report it.');
            }
            if ($booking['status'] !== self::STATUS_ACCEPTED) {
                throw new Exception('Worker no-show complaints are only available for accepted bookings with no recorded arrival.');
            }

            $case = BookingCancellation::activeCase($this->pdo, $booking, true);
            $arrivalStmt = $this->pdo->prepare("
                SELECT COUNT(*) FROM booking_arrival_requests
                WHERE booking_id=? AND status='approved'
            ");
            $arrivalStmt->execute([$bookingId]);
            if ((int)$arrivalStmt->fetchColumn() > 0) {
                throw new Exception('A recorded arrival prevents filing a worker no-show complaint.');
            }
            if (!empty($booking['arrival_method']) || !empty($booking['arrival_verified_at'])) {
                throw new Exception('A recorded arrival prevents filing a worker no-show complaint.');
            }

            $pendingArrivalStmt = $this->pdo->prepare("
                SELECT COUNT(*) FROM booking_arrival_requests
                WHERE booking_id=? AND status='pending'
            ");
            $pendingArrivalStmt->execute([$bookingId]);
            if ((int)$pendingArrivalStmt->fetchColumn() > 0) {
                throw new Exception('A pending manual-arrival request prevents filing a worker no-show complaint until it is reviewed.');
            }
            if (self::hasRecentLocationNearBooking($this->pdo, $booking)) {
                throw new Exception('Recent worker location activity near the booking address prevents filing a worker no-show complaint.');
            }

            $scheduledAt = strtotime((string)$booking['scheduled_at']);
            $deadlineStmt = $this->pdo->prepare('SELECT ? <= DATE_SUB(NOW(), INTERVAL 30 MINUTE)');
            $deadlineStmt->execute([$booking['scheduled_at']]);
            if (!$scheduledAt || !(bool)$deadlineStmt->fetchColumn()) {
                throw new Exception('Worker no-show complaints are available 30 minutes after the scheduled time.');
            }

            $existingStmt = $this->pdo->prepare("
                SELECT id FROM complaints
                WHERE booking_id=? AND complaint_type='worker_no_show'
                LIMIT 1
            ");
            $existingStmt->execute([$bookingId]);
            if ($existingStmt->fetchColumn()) {
                throw new Exception('A worker no-show complaint has already been filed for this booking.');
            }

            $reason = trim($subject) . ': ' . trim($description);
            $insert = $this->pdo->prepare("
                INSERT INTO complaints (
                    booking_id, complainant_id, against_id, subject, complaint_type,
                    description, status
                ) VALUES (?, ?, ?, ?, 'worker_no_show', ?, 'open')
            ");
            $insert->execute([
                $bookingId,
                $this->userId,
                (int)$booking['worker_id'],
                trim($subject),
                trim($description),
            ]);
            $complaintId = (int)$this->pdo->lastInsertId();
            if ($case) {
                $this->pdo->prepare("UPDATE booking_cancellation_cases SET state='resolved',resolution='superseded',complaint_id=?,closed_at=UTC_TIMESTAMP(3) WHERE id=?")
                    ->execute([$complaintId,$case['id']]);
                $key = substr(hash('sha256', 'no-show:' . $complaintId), 0, 32);
                $event = BookingCancellation::event($this->pdo, (int)$case['id'], $bookingId, $this->userId,
                    'customer', 'superseded', $key, hash('sha256', $key), 'cancelled', 'Superseded by the existing worker no-show complaint.');
                BookingCancellation::notifyEvent($this->pdo, $booking, (int)$case['id'], $event,
                    'Cancellation review closed because the qualifying worker no-show report cancelled this booking.', false);
            }

            $update = $this->pdo->prepare("
                UPDATE bookings
                SET status='cancelled', cancelled_by='customer',
                    proposed_time=NULL, proposal_expires_at=NULL, reschedule_requested_by=NULL,
                    pending_expires_at=NULL, travel_started_at=NULL,
                    travel_started_at_ms=NULL, updated_at=NOW()
                WHERE id=? AND status='accepted'
            ");
            $update->execute([$bookingId]);
            if ($update->rowCount() !== 1) {
                throw new Exception('This booking was already updated. Refresh and check its current status.');
            }
            $this->recordStatusHistory(
                $bookingId,
                self::STATUS_ACCEPTED,
                self::STATUS_CANCELLED,
                'Customer filed a worker no-show complaint. ' . $reason
            );
            $this->pdo->prepare("
                UPDATE booking_arrival_requests
                SET status='rejected', resolved_by=?, resolved_actor_role='customer',
                    resolution_reason='Booking cancelled after worker no-show complaint.',
                    resolved_at=NOW()
                WHERE booking_id=? AND status='pending'
            ")->execute([$this->userId, $bookingId]);

            $categoryStmt = $this->pdo->prepare('SELECT category_id FROM bookings WHERE id=?');
            $categoryStmt->execute([$bookingId]);
            $categoryId = (int)$categoryStmt->fetchColumn();
            $rebookPage = BookingPricing::specificQuoteEnabled($this->pdo) ? 'discover.php' : 'book.php';
            $rebookUrl = defined('BASE_URL')
                ? BASE_URL . '/customer/' . $rebookPage . '?category=' . $categoryId
                : '/customer/' . $rebookPage . '?category=' . $categoryId;
            $this->notify(
                $this->userId,
                'Booking Cancelled After No-Show Report',
                'Your worker no-show report was filed for administrator review and the booking was cancelled. Filing is an allegation, not an upheld outcome. Rebook with another worker: ' . $rebookUrl,
                'booking',
                'booking:' . $bookingId . ':worker_no_show_rebook:' . $this->userId,
                BookingCancellation::isGoverned($booking)
            );
            $this->notify(
                (int)$booking['worker_id'],
                'Worker No-Show Complaint Filed',
                'The customer filed a worker no-show complaint for booking #' . $bookingId . '. The complaint is open for administrator review; no outcome has been decided.',
                'complaint',
                'booking:' . $bookingId . ':worker_no_show_filed:' . (int)$booking['worker_id'],
                BookingCancellation::isGoverned($booking)
            );
            return $complaintId;
        });
    }

    public static function hasRecentLocationNearBooking(PDO $pdo, array $booking): bool {
        if ($booking['lat'] === null || $booking['lng'] === null || empty($booking['travel_started_at_ms'])) {
            return false;
        }

        $stmt = $pdo->prepare("
            SELECT lat,lng,accuracy_m,fix_timestamp_ms
            FROM worker_locations
            WHERE worker_id=? AND booking_id=? AND fix_timestamp_ms>=? AND updated_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
            FOR UPDATE
        ");
        $stmt->execute([(int)$booking['worker_id'], (int)$booking['id'], (int)$booking['travel_started_at_ms']]);
        $location = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$location || $location['accuracy_m'] === null
            || (float)$location['accuracy_m'] <= 0
            || (float)$location['accuracy_m'] > (defined('MAX_ARRIVAL_ACCURACY_METERS') ? MAX_ARRIVAL_ACCURACY_METERS : 50.0)
            || $location['fix_timestamp_ms'] === null) {
            return false;
        }

        $nowMs = (int)floor(microtime(true) * 1000);
        $fixTimestampMs = (int)$location['fix_timestamp_ms'];
        if ($fixTimestampMs < $nowMs - 15 * 60 * 1000 || $fixTimestampMs > $nowMs) {
            return false;
        }

        $earthRadiusMeters = 6371000.0;
        $lat1 = deg2rad((float)$booking['lat']);
        $lat2 = deg2rad((float)$location['lat']);
        $latDelta = $lat2 - $lat1;
        $lngDelta = deg2rad((float)$location['lng'] - (float)$booking['lng']);
        $a = sin($latDelta / 2) ** 2
            + cos($lat1) * cos($lat2) * sin($lngDelta / 2) ** 2;
        $distanceMeters = $earthRadiusMeters * 2 * atan2(sqrt($a), sqrt(1 - $a));
        $arrivalRadiusMeters = defined('SHARED_GEOFENCE_RADIUS_METERS') ? (float)SHARED_GEOFENCE_RADIUS_METERS : 100.0;

        return $distanceMeters <= $arrivalRadiusMeters;
    }

    public function reschedule(array $booking, string $proposedTime, array $agreement = []): string {
        return $this->scheduleAtomically(function () use ($booking, $proposedTime, $agreement): string {
            // 1. Worker lock FOR UPDATE
            $wLock = $this->pdo->prepare('SELECT id FROM worker_profiles WHERE user_id = ? FOR UPDATE');
            $wLock->execute([(int)$booking['worker_id']]);

            // 2. Booking lock FOR UPDATE
            $bLock = $this->pdo->prepare('SELECT * FROM bookings WHERE id = ? FOR UPDATE');
            $bLock->execute([(int)$booking['id']]);
            $currentBooking = $bLock->fetch();
            if (!$currentBooking || !in_array($this->role, ['customer', 'worker'], true)
                || (int)$currentBooking[$this->role . '_id'] !== $this->userId) {
                throw new DomainException('Booking not found or access denied.', 403);
            }
            $this->assertLegacyLifecycleRetired($currentBooking, 'rescheduling');
            if (!$currentBooking || $currentBooking['status'] !== 'accepted') {
                throw new Exception("Only accepted bookings can be rescheduled.");
            }

            if (!empty($currentBooking['travel_started_at']) || !empty($currentBooking['travel_started_at_ms'])) {
                throw new Exception("Cannot reschedule a booking after travel has already started.");
            }

            if (BookingCancellation::activeCase($this->pdo, $currentBooking)) {
                throw new Exception("Cannot reschedule while a cancellation request is pending review.");
            }

            if (strtotime($currentBooking['scheduled_at']) <= time()) {
                throw new Exception("The original appointment time has passed; no reschedule proposal can be opened.");
            }

            $isSpecific = ($currentBooking['booking_model'] ?? 'legacy_hourly') === 'specific_quote';
            $durationOptions = ['estimated_duration_hours' => (int)BookingPricing::reservationHours($currentBooking)];
            if ($isSpecific) {
                $quote = $this->pdo->prepare("SELECT estimated_duration_minutes FROM booking_quotations WHERE id=? AND booking_id=? AND status='accepted' FOR UPDATE");
                $quote->execute([(int)$currentBooking['accepted_quotation_id'], (int)$currentBooking['id']]);
                $minutes = (int)$quote->fetchColumn();
                if ($minutes < 1 || empty($currentBooking['reservation_confirmed_at'])) {
                    throw new DomainException('An accepted quotation and confirmed reservation are required to reschedule.');
                }
                $workDay = BookingWorkDays::replacement($this->pdo,$currentBooking,$proposedTime);
                $durationOptions = ['duration_minutes' => (int)($workDay['duration_minutes'] ?? $minutes)];
                $this->assertSpecificServicesEligibleForDate($currentBooking, substr($proposedTime, 0, 10));
            }

            $validator = new AppointmentValidator($this->pdo);
            $res = $validator->validateAppointment((int)$currentBooking['worker_id'], $proposedTime, array_merge([
                'for_update' => true,
                'exclude_booking_id' => (int)$currentBooking['id'],
            ], $durationOptions, [
                'customer_id' => (int)$currentBooking['customer_id'],
                'category_id' => !empty($currentBooking['category_id']) ? (int)$currentBooking['category_id'] : null,
                'lat' => $currentBooking['lat'] !== null ? (float)$currentBooking['lat'] : null,
                'lng' => $currentBooking['lng'] !== null ? (float)$currentBooking['lng'] : null,
                'is_reschedule' => true,
            ]));
            if (!$res['valid']) {
                throw new Exception("Cannot propose this time: " . $res['reason']);
            }

            $maxProposalSec = (defined('BOOKING_PROPOSAL_EXPIRY_HOURS') ? BOOKING_PROPOSAL_EXPIRY_HOURS : 24) * 3600;
            $proposalExpiryTs = min(time() + $maxProposalSec, strtotime($currentBooking['scheduled_at']));
            if ($proposalExpiryTs <= time()) {
                throw new Exception("The original appointment time has passed; no reschedule proposal can be opened.");
            }
            $proposalExpiresAt = date('Y-m-d H:i:s', $proposalExpiryTs);

            $version = $currentBooking['cancellation_policy_version'] ?? null;
            if ($version !== null && $this->role === 'worker') {
                if ($this->role !== 'worker' || (int)$currentBooking['worker_id'] !== $this->userId) {
                    throw new DomainException(BookingCancellation::NO_ACCESS, 403);
                }
                $capture = !BookingCancellation::workerAcknowledged($this->pdo, $this->userId, $version);
                if ($capture) BookingCancellation::validateAgreement($agreement, $version);
                $this->pdo->prepare('UPDATE bookings SET proposed_policy_agreed_at=IF(?,UTC_TIMESTAMP(3),NULL) WHERE id=?')
                    ->execute([$capture ? 1 : 0, $currentBooking['id']]);
            }

            // The original slot remains reserved. The proposal is tentative until accepted.
            $stmt = $this->pdo->prepare("UPDATE bookings SET proposed_time=?, proposal_expires_at=?, reschedule_requested_by=?, updated_at=NOW() WHERE id=? AND status='accepted'");
            $stmt->execute([$proposedTime, $proposalExpiresAt, $this->role, $currentBooking['id']]);
            if ($stmt->rowCount() !== 1) throw new DomainException('Booking changed while the reschedule proposal was being opened.', 409);

            $newStatus = 'reschedule_requested';
            $this->updateStatus($currentBooking['id'], $newStatus, $currentBooking['status'], ucfirst($this->role) . ' proposed ' . date('Y-m-d H:i:s', strtotime($proposedTime)));
            $recipient = $this->role === 'worker' ? (int)$currentBooking['customer_id'] : (int)$currentBooking['worker_id'];
            $this->notify(
                $recipient,
                'Reschedule Requested',
                'The ' . $this->role . ' proposed a tentative time: ' . date('M d, g:i A', strtotime($proposedTime)) . '. Availability will be checked again when you respond. Your original appointment and agreed pricing remain effective until then.',
                'booking',
                'booking:' . $currentBooking['id'] . ':reschedule_requested:' . $recipient,
                $version !== null
            );
            return $newStatus;
        });
    }

    private function assertSpecificServicesEligibleForDate(array $booking, string $date): void {
        require_once __DIR__ . '/WorkerSpecificServiceManagement.php';
        $serviceQuery = $this->pdo->prepare('SELECT service_id FROM booking_quotation_services WHERE quotation_id=? ORDER BY service_id');
        $serviceQuery->execute([(int)$booking['accepted_quotation_id']]);
        $serviceIds = array_map('intval', $serviceQuery->fetchAll(PDO::FETCH_COLUMN));
        if (!$serviceIds) {
            $serviceQuery = $this->pdo->prepare('SELECT service_id FROM booking_requested_services WHERE booking_id=? AND progress_status NOT IN (\'cancelled\') ORDER BY service_id');
            $serviceQuery->execute([(int)$booking['id']]);
            $serviceIds = array_map('intval', $serviceQuery->fetchAll(PDO::FETCH_COLUMN));
        }
        $profile = $this->pdo->prepare('SELECT id FROM worker_profiles WHERE user_id=?');
        $profile->execute([(int)$booking['worker_id']]);
        $profileId = (int)$profile->fetchColumn();
        $manager = new WorkerSpecificServiceManagement($this->pdo);
        foreach ($serviceIds as $serviceId) {
            if (!$manager->eligibility($profileId, $serviceId, true, $date, true)['eligible']) {
                throw new DomainException('The worker is not eligible for every accepted service on the proposed date.');
            }
        }
    }

    public function acceptReschedule(array $booking): string {
        return $this->scheduleAtomically(function () use ($booking): string {
            // 1. Worker lock FOR UPDATE
            $wLock = $this->pdo->prepare('SELECT id FROM worker_profiles WHERE user_id = ? FOR UPDATE');
            $wLock->execute([(int)$booking['worker_id']]);

            // 2. Booking lock FOR UPDATE
            $bLock = $this->pdo->prepare('SELECT * FROM bookings WHERE id = ? FOR UPDATE');
            $bLock->execute([(int)$booking['id']]);
            $currentBooking = $bLock->fetch();
            if (!$currentBooking || !in_array($this->role, ['customer', 'worker'], true)
                || (int)$currentBooking[$this->role . '_id'] !== $this->userId) {
                throw new DomainException('Booking not found or access denied.', 403);
            }
            $this->assertLegacyLifecycleRetired($currentBooking, 'reschedule response');
            if ($currentBooking['status'] !== 'reschedule_requested') {
                throw new Exception("No reschedule request to accept.");
            }
            $requester = (string)($currentBooking['reschedule_requested_by'] ?? 'worker');
            if ($requester === $this->role) throw new DomainException('The party who proposed the new time cannot accept it.', 403);
            if (empty($currentBooking['proposed_time'])) {
                throw new Exception("No proposed time found for this booking.");
            }

            // The proposal may not outlive the original appointment.
            $proposalUpdatedTs = strtotime($currentBooking['updated_at']);
            $originalTs = strtotime($currentBooking['scheduled_at']);
            $maxProposalSec = (defined('BOOKING_PROPOSAL_EXPIRY_HOURS') ? BOOKING_PROPOSAL_EXPIRY_HOURS : 24) * 3600;
            $proposalExpiry = !empty($currentBooking['proposal_expires_at'])
                ? strtotime($currentBooking['proposal_expires_at'])
                : min($proposalUpdatedTs + $maxProposalSec, $originalTs);

            $now = $this->acceptanceNow();
            if ($now >= $proposalExpiry) {
                $expiredStatus = $originalTs <= $now ? self::STATUS_OVERDUE : self::STATUS_ACCEPTED;
                $stmt = $this->pdo->prepare("UPDATE bookings SET proposed_time=NULL, proposal_expires_at=NULL, reschedule_requested_by=NULL, pending_expires_at=NULL, travel_started_at=NULL, travel_started_at_ms=NULL, updated_at=NOW() WHERE id=?");
                $stmt->execute([$currentBooking['id']]);
                $this->updateStatus($currentBooking['id'], $expiredStatus, self::STATUS_RESCHEDULE_REQUESTED, 'Reschedule proposal expired; original appointment retained.');
                $message = $expiredStatus === self::STATUS_OVERDUE
                    ? 'The proposal expired at or after the original appointment time. The booking remains on record for explicit follow-up.'
                    : 'The proposal expired. Your original appointment remains reserved and confirmed.';
                $this->notify((int)$currentBooking['customer_id'], 'Reschedule Proposal Expired', $message, 'booking', 'booking:' . $currentBooking['id'] . ':proposal_expired:' . $currentBooking['customer_id'], BookingCancellation::isGoverned($currentBooking));
                $this->notify((int)$currentBooking['worker_id'], 'Reschedule Proposal Expired', $message, 'booking', 'booking:' . $currentBooking['id'] . ':proposal_expired:' . $currentBooking['worker_id'], BookingCancellation::isGoverned($currentBooking));
                return 'proposal_expired';
            }

            $isSpecific = ($currentBooking['booking_model'] ?? 'legacy_hourly') === 'specific_quote';
            $durationOptions = ['estimated_duration_hours' => (int)BookingPricing::reservationHours($currentBooking)];
            if ($isSpecific) {
                $quote = $this->pdo->prepare("SELECT estimated_duration_minutes FROM booking_quotations WHERE id=? AND booking_id=? AND status='accepted' FOR UPDATE");
                $quote->execute([(int)$currentBooking['accepted_quotation_id'], (int)$currentBooking['id']]);
                $minutes = (int)$quote->fetchColumn();
                if ($minutes < 1 || empty($currentBooking['reservation_confirmed_at'])) {
                    throw new DomainException('An accepted quotation and confirmed reservation are required to reschedule.');
                }
                $workDay = BookingWorkDays::replacement($this->pdo,$currentBooking,$currentBooking['proposed_time']);
                $minutes = (int)($workDay['duration_minutes'] ?? $minutes);
                $durationOptions = ['duration_minutes' => $minutes];
                $this->assertSpecificServicesEligibleForDate($currentBooking, substr((string)$currentBooking['proposed_time'], 0, 10));
                $currentBooking['estimated_duration_minutes'] = $minutes;
            }

            $validator = new AppointmentValidator($this->pdo, static fn(): int => $now);
            $res = $validator->validateAppointment((int)$currentBooking['worker_id'], $currentBooking['proposed_time'], array_merge([
                'for_update' => true,
                'context' => 'acceptance',
                'exclude_booking_id' => (int)$currentBooking['id'],
            ], $durationOptions, [
                'customer_id'        => (int)$currentBooking['customer_id'],
                'category_id'        => !empty($currentBooking['category_id']) ? (int)$currentBooking['category_id'] : null,
                'lat'                => $currentBooking['lat'] !== null ? (float)$currentBooking['lat'] : null,
                'lng'                => $currentBooking['lng'] !== null ? (float)$currentBooking['lng'] : null,
            ]));
            if (!$res['valid']) {
                throw new Exception("The proposed time slot is no longer available (" . $res['reason'] . "). The existing booking has not been changed.");
            }
            if (strtotime($currentBooking['proposed_time']) <= $this->acceptanceNow()) {
                throw new DomainException('The scheduled appointment has already started.');
            }

            $version = $currentBooking['cancellation_policy_version'] ?? null;
            $workerId = (int)$currentBooking['worker_id'];
            if ($version !== null && !BookingCancellation::workerAcknowledged($this->pdo, $workerId, $version)) {
                if (empty($currentBooking['proposed_policy_agreed_at'])) throw new DomainException(BookingCancellation::AGREEMENT_REQUIRED, 422);
                $policy = BookingCancellation::policy($this->pdo, $version);
                if (!$policy) throw new RuntimeException('Booking policy is unavailable.');
                BookingCancellation::acknowledge($this->pdo, $policy, $workerId, 'worker', (int)$currentBooking['id'], $currentBooking['proposed_policy_agreed_at']);
            }
            $newStatus = 'accepted';
            if (!empty($workDay)) {
                $this->pdo->prepare("UPDATE booking_work_days SET scheduled_at=? WHERE id=? AND completed_at IS NULL")
                    ->execute([$currentBooking['proposed_time'],$workDay['id']]);
            }
            $stmt = $this->pdo->prepare("UPDATE bookings SET scheduled_at=proposed_time, proposed_time=NULL, proposal_expires_at=NULL, reschedule_requested_by=NULL, pending_expires_at=NULL, travel_started_at=NULL, travel_started_at_ms=NULL, arrival_method=NULL, arrival_verified_at=NULL, arrival_lat=NULL, arrival_lng=NULL, arrival_accuracy_m=NULL, arrival_distance_m=NULL, updated_at=NOW() WHERE id=? AND status='reschedule_requested'");
            $stmt->execute([$currentBooking['id']]);
            if ($stmt->rowCount() !== 1) throw new DomainException('Booking changed while the replacement appointment was being reserved.', 409);

            $this->updateStatus($currentBooking['id'], $newStatus, $currentBooking['status'], ucfirst($this->role) . ' accepted reschedule proposal to ' . $currentBooking['proposed_time']);
            $currentBooking['scheduled_at'] = $currentBooking['proposed_time'];
            $this->closeConflictingOffers($currentBooking);
            if ($isSpecific) {
                require_once __DIR__ . '/SpecificQuoteTravelService.php';
                (new SpecificQuoteTravelService($this->pdo))->invalidateActiveReadiness(
                    (int)$currentBooking['id'],
                    $this->userId,
                    $this->role,
                    'Mutually accepted rescheduling changed the agreed appointment time.'
                );
            }
            $proposerId = $requester === 'worker' ? (int)$currentBooking['worker_id'] : (int)$currentBooking['customer_id'];
            $this->notify($proposerId, 'Reschedule Accepted', 'The other party accepted the proposed time. The appointment is now reserved at the replacement time; the agreed pricing remains unchanged.', 'booking', 'booking:' . $currentBooking['id'] . ':reschedule_accepted:' . $proposerId, BookingCancellation::isGoverned($currentBooking));
            return $newStatus;
        });
    }

    public function rejectReschedule(array $booking): string {
        return $this->scheduleAtomically(function () use ($booking): string {
            $wLock = $this->pdo->prepare('SELECT id FROM worker_profiles WHERE user_id = ? FOR UPDATE');
            $wLock->execute([(int)$booking['worker_id']]);
            $bLock = $this->pdo->prepare('SELECT * FROM bookings WHERE id = ? FOR UPDATE');
            $bLock->execute([(int)$booking['id']]);
            $currentBooking = $bLock->fetch();
            if (!$currentBooking || !in_array($this->role, ['customer', 'worker'], true)
                || (int)$currentBooking[$this->role . '_id'] !== $this->userId) {
                throw new DomainException('Booking not found or access denied.', 403);
            }
            $this->assertLegacyLifecycleRetired($currentBooking, 'reschedule response');
            if ($currentBooking['status'] !== 'reschedule_requested') {
                throw new Exception("No reschedule request to reject.");
            }
            $requester = (string)($currentBooking['reschedule_requested_by'] ?? 'worker');
            if ($requester === $this->role) throw new DomainException('The party who proposed the new time cannot reject their own proposal.', 403);

            $newStatus = strtotime($currentBooking['scheduled_at']) <= time()
                ? self::STATUS_OVERDUE
                : self::STATUS_ACCEPTED;
            $stmt = $this->pdo->prepare("UPDATE bookings SET proposed_time=NULL, proposal_expires_at=NULL, reschedule_requested_by=NULL, pending_expires_at=NULL, travel_started_at=NULL, travel_started_at_ms=NULL, updated_at=NOW() WHERE id=? AND status='reschedule_requested'");
            $stmt->execute([$currentBooking['id']]);
            if ($stmt->rowCount() !== 1) throw new DomainException('Booking changed while rejecting the proposal.', 409);
            $rejectingRole = ucfirst($this->role);
            $reason = $newStatus === self::STATUS_OVERDUE
                ? $rejectingRole . ' rejected proposal after original appointment time; booking retained for explicit review.'
                : $rejectingRole . ' rejected proposed time; original appointment retained.';
            $this->updateStatus($currentBooking['id'], $newStatus, $currentBooking['status'], $reason);
            $notice = $newStatus === self::STATUS_OVERDUE
                ? 'The proposal was rejected after the original appointment time. The booking remains on record for explicit follow-up.'
                : $rejectingRole . ' rejected the proposed time. The original appointment remains reserved and confirmed; another proposal may be made.';
            $this->notify((int)$currentBooking['worker_id'], 'Reschedule Rejected', $notice, 'booking', 'booking:' . $currentBooking['id'] . ':reschedule_rejected:' . $currentBooking['worker_id'], BookingCancellation::isGoverned($currentBooking));
            $this->notify((int)$currentBooking['customer_id'], 'Reschedule Rejected', $notice, 'booking', 'booking:' . $currentBooking['id'] . ':reschedule_rejected_customer:' . $currentBooking['customer_id'], BookingCancellation::isGoverned($currentBooking));
            return $newStatus;
        });
    }

    private function lockBookingForUpdate(int $bookingId, bool $allowSpecificQuote = false): ?array {
        $workerLookup = $this->pdo->prepare('SELECT worker_id FROM bookings WHERE id=?');
        $workerLookup->execute([$bookingId]);
        $workerId = (int)$workerLookup->fetchColumn();
        if ($workerId <= 0) {
            return null;
        }
        $workerLock = $this->pdo->prepare('SELECT id FROM worker_profiles WHERE user_id=? FOR UPDATE');
        $workerLock->execute([$workerId]);
        if (!$workerLock->fetchColumn()) {
            return null;
        }
        $bookingLock = $this->pdo->prepare('SELECT * FROM bookings WHERE id=? FOR UPDATE');
        $bookingLock->execute([$bookingId]);
        $locked=$bookingLock->fetch() ?: null;
        if($locked && !$allowSpecificQuote)assertLegacyBookingModel($locked);
        return $locked;
    }

    /** Expire only overdue offered versions; accepted quotations and booking states are untouched. */
    public function expireStaleQuotations(): int {
        if (!BookingPricing::quotationSchemaReady($this->pdo)) return 0;

        $query = $this->pdo->query("SELECT q.id, q.booking_id FROM booking_quotations q
            JOIN bookings b ON b.id=q.booking_id
            WHERE b.booking_model='specific_quote' AND q.status='offered' AND q.expires_at<=NOW()
            ORDER BY q.booking_id, q.id");
        $expired = 0;
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $candidate) {
            $changed = $this->atomically(function () use ($candidate): bool {
                // Acceptance and offer actions lock the booking before its quotation.
                $booking = $this->lockBookingForUpdate((int)$candidate['booking_id'], true);
                if (!$booking || ($booking['booking_model'] ?? '') !== 'specific_quote') return false;
                $quote = $this->pdo->prepare('SELECT id, status, expires_at FROM booking_quotations WHERE id=? AND booking_id=? FOR UPDATE');
                $quote->execute([(int)$candidate['id'], (int)$booking['id']]);
                $current = $quote->fetch(PDO::FETCH_ASSOC);
                if (!$current || $current['status'] !== 'offered') return false;
                $update = $this->pdo->prepare("UPDATE booking_quotations SET status='expired', decided_at=NOW(), decision_reason='Offer deadline passed.' WHERE id=? AND booking_id=? AND status='offered' AND expires_at<=NOW()");
                $update->execute([(int)$current['id'], (int)$booking['id']]);
                return $update->rowCount() === 1;
            });
            $expired += $changed ? 1 : 0;
        }
        return $expired;
    }

    /** Automated expiry of pending requests, reschedule proposals, and offered quotations. */
    public function expireStaleBookings(): array {
        $expiredPending = 0;
        $expiredProposals = 0;
        $maxProposalHours = defined('BOOKING_PROPOSAL_EXPIRY_HOURS') ? BOOKING_PROPOSAL_EXPIRY_HOURS : 24;

        $pendingQuery = $this->pdo->prepare("
            SELECT id FROM bookings
            WHERE status='pending'
              AND (
                created_at <= DATE_SUB(NOW(), INTERVAL 30 MINUTE)
                OR scheduled_at <= DATE_ADD(NOW(), INTERVAL 2 HOUR)
                OR (pending_expires_at IS NOT NULL AND NOW() >= pending_expires_at)
              )
        ");
        $pendingQuery->execute();
        $expiryMachine = new BookingStateMachine($this->pdo, 0, 'system');
        foreach ($pendingQuery->fetchAll(PDO::FETCH_COLUMN) as $bookingId) {
            try {
                $expiryMachine->transition((int)$bookingId, 'expire_pending');
                ++$expiredPending;
            } catch (BookingStateMachineException $exception) {
                if ($exception->httpStatus !== 409) {
                    throw $exception;
                }
            }
        }

        $proposalQuery = $this->pdo->prepare("
            SELECT id FROM bookings
            WHERE status='reschedule_requested'
              AND (
                (proposal_expires_at IS NOT NULL AND NOW() >= proposal_expires_at)
                OR (proposal_expires_at IS NULL AND (NOW() >= DATE_ADD(updated_at, INTERVAL ? HOUR) OR NOW() >= scheduled_at))
              )
        ");
        $proposalQuery->execute([$maxProposalHours]);
        foreach ($proposalQuery->fetchAll(PDO::FETCH_COLUMN) as $bookingId) {
            $expired = $this->atomically(function () use ($bookingId, $maxProposalHours) {
                $booking = $this->lockBookingForUpdate((int)$bookingId, true);
                if (!$booking || $booking['status'] !== self::STATUS_RESCHEDULE_REQUESTED) {
                    return false;
                }
                $fallbackDeadline = min(
                    strtotime($booking['updated_at']) + $maxProposalHours * 3600,
                    strtotime($booking['scheduled_at'])
                );
                $deadline = !empty($booking['proposal_expires_at'])
                    ? strtotime($booking['proposal_expires_at'])
                    : $fallbackDeadline;
                if (time() < $deadline) {
                    return false;
                }

                $newStatus = strtotime($booking['scheduled_at']) <= time()
                    ? self::STATUS_OVERDUE
                    : self::STATUS_ACCEPTED;
                $stmt = $this->pdo->prepare('UPDATE bookings SET proposed_time=NULL, proposal_expires_at=NULL, reschedule_requested_by=NULL, pending_expires_at=NULL, travel_started_at=NULL, travel_started_at_ms=NULL, updated_at=NOW() WHERE id=?');
                $stmt->execute([(int)$booking['id']]);
                $reason = $newStatus === self::STATUS_OVERDUE
                    ? 'Reschedule deadline reached at the original appointment time; booking retained for explicit follow-up.'
                    : 'Reschedule proposal expired; original appointment retained.';
                $this->updateStatus((int)$booking['id'], $newStatus, self::STATUS_RESCHEDULE_REQUESTED, $reason);
                $notice = $newStatus === self::STATUS_OVERDUE
                    ? 'The proposal expired at or after the original appointment time. The booking remains on record for explicit follow-up.'
                    : 'The proposal expired. The original appointment remains reserved and confirmed.';
                foreach ([(int)$booking['customer_id'], (int)$booking['worker_id']] as $recipientId) {
                    $this->notify($recipientId, 'Reschedule Proposal Expired', $notice, 'booking', "booking:{$booking['id']}:proposal_expired:{$recipientId}", BookingCancellation::isGoverned($booking));
                }
                return true;
            });
            $expiredProposals += $expired ? 1 : 0;
        }

        $expiredQuotations = $this->expireStaleQuotations();
        return [
            'expired_pending'   => $expiredPending,
            'expired_proposals' => $expiredProposals,
            'expired_quotations' => $expiredQuotations,
            'total'             => $expiredPending + $expiredProposals + $expiredQuotations,
        ];
    }

    public function expirePendingRequest(int $bookingId): string {
        if ($this->userId !== 0 || $this->role !== 'system') {
            throw new DomainException('Only the system can expire an unanswered booking request.', 403);
        }

        return $this->atomically(function () use ($bookingId): string {
            $booking = $this->lockBookingForUpdate($bookingId);
            if (!$booking || $booking['status'] !== self::STATUS_PENDING) {
                throw new BookingStateMachineException('Booking is no longer pending.', 409, $booking['status'] ?? null);
            }
            if (!AppointmentValidator::isPendingSlaExpired($booking)) {
                throw new BookingStateMachineException('The booking response window has not expired.', 409, self::STATUS_PENDING);
            }

            $clearPendingState = $this->pdo->prepare("
                UPDATE bookings
                SET cancelled_by='system', proposed_time=NULL, proposal_expires_at=NULL,
                    reschedule_requested_by=NULL, pending_expires_at=NULL,
                    travel_started_at=NULL, travel_started_at_ms=NULL, updated_at=NOW()
                WHERE id=? AND status='pending'
            ");
            $clearPendingState->execute([$bookingId]);
            if ($clearPendingState->rowCount() !== 1) {
                throw new BookingStateMachineException('Booking changed before it could expire.', 409);
            }
            $expiryStatus = BookingStateMachine::expiryStatus($this->pdo);
            $this->updateStatus(
                $bookingId,
                $expiryStatus,
                self::STATUS_PENDING,
                'Booking request expired under the unanswered-response SLA.'
            );
            $this->notify(
                (int)$booking['customer_id'],
                'Worker did not respond in time',
                "Your booking request expired because the worker did not respond within the response window. Use this notice's rebooking link to choose another eligible worker; the category is prefilled.",
                'booking',
                "booking-sla:{$bookingId}:customer"
            );
            $this->notify(
                (int)$booking['worker_id'],
                'Unanswered booking request expired',
                'A booking request was closed because no response was recorded before its response window ended. This does not create a no-show finding.',
                'booking',
                "booking-sla:{$bookingId}:worker"
            );

            return $expiryStatus;
        });
    }

    public function warnUpcomingScheduleOverruns(): int {
        $quoteJoin = BookingPricing::quotationSchemaReady($this->pdo)
            ? ' LEFT JOIN booking_quotations q ON q.id=b.accepted_quotation_id '
            : ' ';
        $durationSelect = BookingPricing::quotationSchemaReady($this->pdo)
            ? 'q.estimated_duration_minutes'
            : 'NULL AS estimated_duration_minutes';
        $currentQuery = $this->pdo->prepare("
            SELECT b.id,b.worker_id,b.scheduled_at,b.started_at,b.estimated_duration_hours,b.travel_buffer_minutes,
                   {$durationSelect}
            FROM bookings b{$quoteJoin}
            WHERE b.status='in_progress'
            ORDER BY b.worker_id,b.scheduled_at,b.id
        ");
        $currentQuery->execute();
        $upcomingQuery = $this->pdo->prepare("
            SELECT b.id,b.scheduled_at,b.estimated_duration_hours,b.travel_buffer_minutes,{$durationSelect}
            FROM bookings b{$quoteJoin}
            WHERE b.worker_id=? AND b.id<>? AND b.status IN ('accepted','reschedule_requested')
              AND b.scheduled_at>? AND b.scheduled_at<=?
            ORDER BY b.scheduled_at,b.id
        ");
        $warnings = 0;
        $now = time();
        foreach ($currentQuery->fetchAll(PDO::FETCH_ASSOC) as $current) {
            $startedAt = strtotime((string)($current['started_at'] ?: $current['scheduled_at']));
            if ($startedAt === false) continue;
            $expectedFinish = $startedAt + BookingPricing::reservationMinutes($current) * 60;
            $bufferSeconds = BookingPricing::travelBufferMinutes($current) * 60;
            $latestSafeStart = $expectedFinish + $bufferSeconds;
            if ($latestSafeStart <= $now) $latestSafeStart = $now + 60;
            $upcomingQuery->execute([
                (int)$current['worker_id'],
                (int)$current['id'],
                date('Y-m-d H:i:s', $now),
                date('Y-m-d H:i:s', $latestSafeStart),
            ]);
            foreach ($upcomingQuery->fetchAll(PDO::FETCH_ASSOC) as $upcoming) {
                $nextBuffer = BookingPricing::travelBufferMinutes($upcoming) * 60;
                if (strtotime((string)$upcoming['scheduled_at']) < $expectedFinish + max($bufferSeconds, $nextBuffer)) {
                    $bookingId = (int)$current['id'];
                    $nextId = (int)$upcoming['id'];
                    $time = date('M j, Y g:i A', strtotime((string)$upcoming['scheduled_at']));
                    $this->notify(
                        (int)$current['worker_id'],
                        'Upcoming Appointment May Be Affected',
                        "Booking #{$bookingId} is still in progress and may affect your next appointment #{$nextId} at {$time} (Asia/Manila). Contact the customer and use the mutual rescheduling workflow if needed; no appointment or agreement has been changed.",
                        'booking',
                        "schedule-overrun-warning:{$bookingId}:{$nextId}"
                    );
                    ++$warnings;
                }
            }
        }
        return $warnings;
    }

    protected function travelNowMilliseconds(): int { return (int)round(microtime(true) * 1000); }

    public function startTravel(int $bookingId): string {
        $this->rejectRetiredBookingForActor($bookingId, ROLE_WORKER, 'travel', 'Only the assigned worker may start travel.');
        throw new LogicException('The retired legacy travel guard did not reject the booking.');
    }

    protected function arrivalNowMilliseconds(): int {
        return (int)floor(microtime(true) * 1000);
    }

    public function arrived(array $booking): string {
        if (($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote') {
            throw new DomainException('Specific-service quotation bookings cannot enter legacy arrival before Phase 4/5.');
        }
        $this->rejectRetiredBookingForActor((int)($booking['id'] ?? 0), ROLE_WORKER, 'arrival confirmation', 'Only the assigned worker may report arrival.');
        throw new LogicException('The retired legacy arrival guard did not reject the booking.');
    }

    public function requestManualArrival(int $bookingId, string $reason, string $gpsFailureDetails): string {
        $this->rejectRetiredBookingForActor($bookingId, ROLE_WORKER, 'manual arrival request', 'Only the assigned worker may request manual arrival confirmation.');
        throw new LogicException('The retired legacy manual-arrival guard did not reject the booking.');
    }

    public function resolveManualArrival(int $bookingId, int $requestId, bool $approve, string $resolutionReason = ''): string {
        $this->rejectRetiredBookingForActor($bookingId, ROLE_CUSTOMER, 'manual arrival resolution', 'Only the booking customer may resolve this request.');
        throw new LogicException('The retired legacy arrival-resolution guard did not reject the booking.');
    }

    private function recordStatusHistory(int $bookingId, string $from, string $to, string $reason): void {
        $stmt = $this->pdo->prepare('INSERT INTO booking_status_history (booking_id,from_status,to_status,changed_by,actor_role,reason) VALUES (?,?,?,?,?,?)');
        $stmt->execute([$bookingId, $from, $to, $this->userId, $this->role, $reason]);
    }

    private function closePendingArrivalRequests(int $bookingId, string $reason): void {
        $stmt = $this->pdo->prepare("UPDATE booking_arrival_requests SET status='rejected', resolved_by=?, resolved_actor_role=?, resolution_reason=?, resolved_at=NOW() WHERE booking_id=? AND status='pending'");
        $stmt->execute([$this->userId, $this->role, $reason, $bookingId]);
    }

    public function start(array $booking): string {
        if (($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote') {
            throw new DomainException('Specific-service quotation bookings cannot enter legacy job execution before Phase 4/5.');
        }
        $this->rejectRetiredBookingForActor((int)($booking['id'] ?? 0), ROLE_WORKER, 'work start', 'Only the assigned worker may start work.');
        throw new LogicException('The retired legacy work-start guard did not reject the booking.');
    }

    public function complete(array $booking, ?array $proofImageFile = null): string {
        if ($this->role !== 'worker' && $this->role !== 'admin' && $this->role !== ROLE_ADMIN) {
            throw new Exception('Only the assigned worker or an administrator may complete this booking.');
        }

        $bookingId = (int)($booking['id'] ?? 0);
        if ($bookingId <= 0) {
            throw new Exception('Booking not found.');
        }

        $proofPath = null;
        try {
            return $this->atomically(function () use ($bookingId, $proofImageFile, &$proofPath): string {
            $currentBooking = $this->lockBookingForUpdate($bookingId);
            if (!$currentBooking) {
                throw new Exception('Booking not found.');
            }
            if ($this->role === 'worker') $this->assertLegacyLifecycleRetired($currentBooking, 'worker completion');
            if ($this->role === 'worker' && (int)$currentBooking['worker_id'] !== $this->userId) {
                throw new Exception('This is not your booking.');
            }
            BookingCancellation::assertNotHeld($this->pdo, $currentBooking);
            if ($currentBooking['status'] !== self::STATUS_IN_PROGRESS) {
                throw new Exception('Cannot complete booking. The job must be in progress before it can be marked as completed.');
            }

            $workerAccount = $this->pdo->prepare("SELECT is_active, is_verified, email_verified_at FROM users WHERE id=? AND role='worker'");
            $workerAccount->execute([(int)$currentBooking['worker_id']]);
            $worker = $workerAccount->fetch();
            if (!$worker || !(bool)$worker['is_active']) {
                throw new Exception('The assigned worker account is inactive.');
            }
            if ($this->role === 'worker' && (empty($worker['is_verified']) || empty($worker['email_verified_at']))) {
                throw new Exception('The worker account must be verified before completing bookings.');
            }

            $timeStmt = $this->pdo->prepare('SELECT started_at, NOW() AS server_now, TIMESTAMPDIFF(SECOND, started_at, NOW()) AS elapsed_seconds FROM bookings WHERE id=?');
            $timeStmt->execute([$bookingId]);
            $timeRow = $timeStmt->fetch();
            $startedAt = $timeRow['started_at'] ?? null;
            if (!$startedAt || strtotime((string)$startedAt) === false) {
                throw new Exception('A valid service start timestamp is required before completing this booking.');
            }
            if (strtotime((string)$timeRow['server_now']) === false || (int)$timeRow['elapsed_seconds'] < 0) {
                throw new Exception('The booking cannot be completed before the service start time.');
            }

            if (!$proofImageFile || !isset($proofImageFile['error']) || $proofImageFile['error'] === UPLOAD_ERR_NO_FILE) {
                throw new Exception('A photo of the completed work is required to mark this job as done. Please upload a proof image.');
            }
            $proofPath = handleSecureUpload($proofImageFile, 'proofs', ['image/jpeg', 'image/png', 'image/webp']);

            $stmt = $this->pdo->prepare('UPDATE bookings SET completed_at=NOW(), proof_image=? WHERE id=? AND status=? AND started_at IS NOT NULL AND started_at<=NOW()');
            $stmt->execute([$proofPath, $bookingId, self::STATUS_IN_PROGRESS]);
            if ($stmt->rowCount() !== 1) {
                throw new Exception('This booking was already updated or its start time is invalid. Refresh and review its current status.');
            }

            $stmt = $this->pdo->prepare('SELECT started_at, completed_at, TIMESTAMPDIFF(SECOND, started_at, completed_at) AS elapsed_seconds FROM bookings WHERE id=?');
            $stmt->execute([$bookingId]);
            $timeRow = $stmt->fetch();
            $started = strtotime((string)($timeRow['started_at'] ?? ''));
            $completed = strtotime((string)($timeRow['completed_at'] ?? ''));
            $elapsedSeconds = (int)($timeRow['elapsed_seconds'] ?? -1);
            if ($started === false || $completed === false || $elapsedSeconds < 0 || $completed < $started) {
                throw new Exception('Invalid completion timestamps; completion must not precede the actual service start.');
            }

            // Record elapsed work only. Cash arrangements are between participants;
            // historical financial fields and the booking estimate remain unchanged.
            $stmt = $this->pdo->prepare('UPDATE bookings SET actual_duration_hours=? WHERE id=? AND status=?');
            $stmt->execute([$elapsedSeconds / 3600, $bookingId, self::STATUS_IN_PROGRESS]);
            $wpUpdate = $this->pdo->prepare('UPDATE worker_profiles SET total_jobs = COALESCE(total_jobs, 0) + 1 WHERE user_id = ?');
            $wpUpdate->execute([(int)$currentBooking['worker_id']]);
            if ($wpUpdate->rowCount() !== 1) throw new RuntimeException('Completed jobs could not be recorded.');

            $this->updateStatus($bookingId, self::STATUS_COMPLETED, $currentBooking['status']);

            $this->notify((int)$currentBooking['customer_id'], 'Job Completed', 'Your job is complete. Review the completed booking and leave feedback for your worker in Booking History.', 'review', 'booking:' . $bookingId . ':completed:' . $currentBooking['customer_id'], BookingCancellation::isGoverned($currentBooking));
                return self::STATUS_COMPLETED;
            });
        } catch (Throwable $exception) {
            if ($proofPath && is_file(__DIR__ . '/../../' . $proofPath)) {
                unlink(__DIR__ . '/../../' . $proofPath);
            }
            throw $exception;
        }
    }
}
