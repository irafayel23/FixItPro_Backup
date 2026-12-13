<?php
require_once __DIR__ . '/BookingPricing.php';
/**
 * FixItPro — Shared Appointment & Scheduling Validator
 *
 * Enforces unified scheduling policies across:
 * 1. Booking creation
 * 2. Worker acceptance
 * 3. Reschedule proposals
 * 4. Customer acceptance of proposals
 * 5. Available-slot generation
 */

class AppointmentValidator {
    /** Start-time granularity only; each Worker's hours and full duration are validated separately. */
    public const STANDARD_SLOTS = [
        '00:00', '00:30', '01:00', '01:30', '02:00', '02:30', '03:00', '03:30',
        '04:00', '04:30', '05:00', '05:30', '06:00', '06:30', '07:00', '07:30',
        '08:00', '08:30', '09:00', '09:30', '10:00', '10:30', '11:00', '11:30',
        '12:00', '12:30', '13:00', '13:30', '14:00', '14:30', '15:00', '15:30',
        '16:00', '16:30', '17:00', '17:30', '18:00', '18:30', '19:00', '19:30',
        '20:00', '20:30', '21:00', '21:30', '22:00', '22:30', '23:00', '23:30'
    ];

    private PDO $pdo;
    private Closure $clock;
    private ?array $slotData = null;

    public function __construct(PDO $pdo, ?callable $clock = null) {
        $this->pdo = $pdo;
        $this->clock = $clock === null ? static fn(): int => time() : Closure::fromCallable($clock);
    }

    /** Offers are opt-in and must never run against a pre-migration schema. */
    public static function multipleOffersEnabled(PDO $pdo): bool {
        if (getenv('FIXITPRO_MULTIPLE_BOOKING_OFFERS') !== '1') return false;
        // In-memory SQLite fixtures model the enabled policy without MariaDB's ENUM.
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') return true;
        static $verified;
        $verified ??= new WeakMap();
        if (isset($verified[$pdo])) return true;
        $column = $pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND COLUMN_NAME='status'")->fetchColumn();
        if (!is_string($column) || !str_contains($column, "'unavailable_conflict'")) {
            throw new RuntimeException('Multiple booking offers are unavailable until the required database migration is applied.');
        }
        $verified[$pdo] = true;
        return true;
    }

    /** Schema-aware scheduling guard across legacy and specific-quote reservations. */
    public static function schedulingGuardEnabled(PDO $pdo): bool {
        return self::multipleOffersEnabled($pdo)
            || BookingPricing::specificQuoteEnabled($pdo)
            || BookingPricing::quotationSchemaReady($pdo);
    }

    public static function scheduleExceptionsEnabled(PDO $pdo): bool {
        static $verified;
        $verified ??= new WeakMap();
        if (isset($verified[$pdo])) return true;
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $query = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name='worker_schedule_exceptions'");
            $query->execute();
        } else {
            $query = $pdo->prepare("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='worker_schedule_exceptions'");
            $query->execute();
        }
        if (!$query->fetchColumn()) return false;
        $verified[$pdo] = true;
        return true;
    }

    public static function schedulingPreferencesEnabled(PDO $pdo): bool {
        static $checked;
        $checked ??= new WeakMap();
        if (isset($checked[$pdo])) return $checked[$pdo];
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $query = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name='booking_scheduling_preferences'");
        } else {
            $query = $pdo->prepare("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_scheduling_preferences'");
        }
        $query->execute();
        $checked[$pdo] = (bool)$query->fetchColumn();
        return $checked[$pdo];
    }

    public static function isPendingRequestExpired(array $booking, ?int $now = null): bool {
        $deadline = self::pendingSlaDeadline($booking);
        return $deadline === null || ($now ?? time()) >= $deadline;
    }

    /** Stored DATETIME values use the application's Asia/Manila timezone. */
    public static function pendingRequestDeadline(array $booking): ?int {
        return self::pendingSlaDeadline($booking);
    }

    public static function isPendingSlaExpired(array $booking, ?int $now = null): bool {
        $deadline = self::pendingSlaDeadline($booking);
        return $deadline !== null && ($now ?? time()) >= $deadline;
    }

    public static function pendingSlaDeadline(array $booking): ?int {
        $timezone = new DateTimeZone('Asia/Manila');
        $createdText = substr(trim((string)($booking['created_at'] ?? '')), 0, 19);
        $scheduledText = substr(trim((string)($booking['scheduled_at'] ?? '')), 0, 19);
        $created = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $createdText, $timezone);
        $createdErrors = DateTimeImmutable::getLastErrors();
        $scheduled = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $scheduledText, $timezone);
        $scheduledErrors = DateTimeImmutable::getLastErrors();

        if (!$created || ($createdErrors !== false && ($createdErrors['warning_count'] || $createdErrors['error_count']))
            || $created->format('Y-m-d H:i:s') !== $createdText
            || !$scheduled || ($scheduledErrors !== false && ($scheduledErrors['warning_count'] || $scheduledErrors['error_count']))
            || $scheduled->format('Y-m-d H:i:s') !== $scheduledText) {
            return null;
        }

        $createdAt = $created->getTimestamp();
        $scheduledAt = $scheduled->getTimestamp();
        $sameDay = $created->format('Y-m-d') === $scheduled->format('Y-m-d');
        $leadSeconds = $scheduledAt - $createdAt;
        if ($leadSeconds <= 2 * 60 * 60) {
            $deadline = min($createdAt + (30 * 60), $scheduledAt);
        } elseif ($sameDay) {
            $deadline = min($createdAt + (2 * 60 * 60), $scheduledAt - (60 * 60));
        } else {
            $deadline = min($createdAt + (12 * 60 * 60), $scheduledAt);
        }

        if (!empty($booking['pending_expires_at'])) {
            $storedText = substr(trim((string)$booking['pending_expires_at']), 0, 19);
            $storedDeadline = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $storedText, $timezone);
            $storedErrors = DateTimeImmutable::getLastErrors();
            if (!$storedDeadline || ($storedErrors !== false && ($storedErrors['warning_count'] || $storedErrors['error_count']))
                || $storedDeadline->format('Y-m-d H:i:s') !== $storedText) {
                return null;
            }
            $deadline = min($deadline, $storedDeadline->getTimestamp());
        }

        return $deadline;
    }

    public static function isBookableByAvailability(bool $isAvailable, ?bool $acceptsAdvanceBooking): bool {
        return $isAvailable || ($acceptsAdvanceBooking ?? true);
    }

    /**
     * Haversine distance calculator in kilometers.
     */
    public static function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float {
        $earthRadiusKm = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return $earthRadiusKm * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /**
     * Retrieve worker user and profile data ensuring user ID and profile ID distinction.
     */
    private const WORKER_CONTEXT_SQL = "
            SELECT u.id AS user_id, u.name, u.role, u.is_active, u.is_verified, u.email_verified_at,
                   wp.id AS profile_id, wp.hourly_rate, wp.minimum_billable_hours, wp.is_available, wp.accepts_advance_booking,
                   wp.service_radius_km, wp.service_lat, wp.service_lng, wp.lat AS profile_lat, wp.lng AS profile_lng
            FROM users u
            JOIN worker_profiles wp ON wp.user_id = u.id
            WHERE u.role = 'worker'
    ";

    public function getWorkerContext(int $workerUserId): ?array {
        $stmt = $this->pdo->prepare(self::WORKER_CONTEXT_SQL . ' AND u.id = ?');
        $stmt->execute([$workerUserId]);
        $worker = $stmt->fetch();
        return $worker ?: null;
    }

    private const ACTIVE_BOOKING_SQL = "
        SELECT bookings.worker_id, bookings.id, {workday_start} AS scheduled_at, bookings.status, bookings.created_at,
               bookings.updated_at, bookings.pending_expires_at, bookings.estimated_duration_hours,
               bookings.travel_buffer_minutes, {workday_minutes} AS estimated_duration_minutes
        FROM bookings
        {workday_join} LEFT JOIN booking_quotations q ON q.id = bookings.accepted_quotation_id
        WHERE bookings.status IN ('pending', 'accepted', 'arrived', 'in_progress', 'reschedule_requested', 'overdue')
          AND {workday_start} BETWEEN ? AND ?
    ";

    /** Request-local data for standard slot previews. Booking writes always use live validation. */
    public function forSlotPreview(array $categoryByWorker, array $dates): self {
        $preview = clone $this;
        $dates = array_values(array_unique($dates));
        $preview->slotData = $data = ['workers'=>[], 'dates'=>array_fill_keys($dates, true),
            'categories'=>$categoryByWorker, 'blackouts'=>[], 'exceptions'=>[], 'schedules'=>[], 'services'=>[], 'bookings'=>[]];
        if (!$categoryByWorker || !$dates) return $preview;
        $marks = static fn(array $ids): string => implode(',', array_fill(0, count($ids), '?'));
        $weekdays = array_values(array_unique(array_map(static fn(string $date): int => (int)date('w', strtotime($date)), $dates)));
        foreach (array_chunk(array_keys($categoryByWorker), 250) as $ids) {
            $stmt = $this->pdo->prepare(self::WORKER_CONTEXT_SQL . ' AND u.id IN (' . $marks($ids) . ')');
            $stmt->execute($ids);
            $profiles = $categories = [];
            foreach ($stmt->fetchAll() as $worker) {
                $uid = (int)$worker['user_id'];
                $pid = (int)$worker['profile_id'];
                $data['workers'][$uid] = $worker;
                $profiles[] = $pid;
                if ($categoryByWorker[$uid] !== null) $categories[] = $categoryByWorker[$uid];
            }
            if (!$profiles) continue;
            $in = $marks($profiles);
            $stmt = $this->pdo->prepare("SELECT worker_id, unavailable_date FROM worker_unavailable_dates WHERE worker_id IN ($in) AND unavailable_date IN (" . $marks($dates) . ')');
            $stmt->execute(array_merge($profiles, $dates));
            foreach ($stmt->fetchAll() as $row) $data['blackouts'][$row['worker_id']][$row['unavailable_date']] = true;
            if (self::scheduleExceptionsEnabled($this->pdo)) {
                $firstDate = min($dates);
                $lastDate = max($dates);
                $stmt = $this->pdo->prepare("SELECT worker_id, unavailable_from, unavailable_until
                    FROM worker_schedule_exceptions
                    WHERE worker_id IN ($in) AND unavailable_from < ? AND unavailable_until > ?");
                $stmt->execute(array_merge($profiles, [$lastDate . ' 23:59:59', $firstDate . ' 00:00:00']));
                foreach ($stmt->fetchAll() as $row) $data['exceptions'][$row['worker_id']][] = $row;
            }
            $stmt = $this->pdo->prepare("SELECT worker_id, weekday, is_working, start_time, end_time
                FROM worker_schedule WHERE worker_id IN ($in) AND weekday IN (" . $marks($weekdays) . ')');
            $stmt->execute(array_merge($profiles, $weekdays));
            foreach ($stmt->fetchAll() as $row) $data['schedules'][$row['worker_id']][$row['weekday']] = $row;
            if ($categories) {
                $categories = array_values(array_unique($categories));
                $stmt = $this->pdo->prepare("SELECT ws.worker_id, ws.category_id FROM worker_services ws JOIN categories c ON c.id = ws.category_id AND c.is_active = 1 WHERE ws.worker_id IN ($in) AND ws.category_id IN (" . $marks($categories) . ')');
                $stmt->execute(array_merge($profiles, $categories));
                foreach ($stmt->fetchAll() as $row) $data['services'][$row['worker_id']][$row['category_id']] = true;
            }
            foreach ($dates as $date) {
                $first = strtotime($date . ' 00:00:00');
                $last = strtotime($date . ' 23:59:59');
                $stmt = $this->pdo->prepare(BookingWorkDays::intervals($this->pdo,self::ACTIVE_BOOKING_SQL,'bookings') . ' AND bookings.worker_id IN (' . $marks($ids) . ')');
                $stmt->execute(array_merge([date('Y-m-d H:i:s', $first - 86400), date('Y-m-d H:i:s', $last + 86400)], $ids));
                foreach ($stmt->fetchAll() as $row) $data['bookings'][$date][$row['worker_id']][] = $row;
            }
        }
        $preview->slotData = $data;
        return $preview;
    }

    /**
     * Check if a proposed appointment time has a valid standard start time.
     */
    public static function isStandardSlot(string $timeStr): bool {
        return preg_match('/^(?:[01][0-9]|2[0-3]):(?:00|30)(?::00)?$/D', $timeStr) === 1;
    }

    /** Broad preferred-time range from configured working periods, before a Worker is chosen. */
    public static function preferredStartTimes(PDO $pdo): array {
        $range = $pdo->query('SELECT MIN(start_time) AS first_start, MAX(end_time) AS last_end FROM worker_schedule WHERE is_working=1')->fetch(PDO::FETCH_ASSOC);
        if (!$range || !$range['first_start'] || !$range['last_end']) return self::STANDARD_SLOTS;
        $first = substr($range['first_start'], 0, 5);
        $last = min('22:00', substr($range['last_end'], 0, 5));
        return array_values(array_filter(self::STANDARD_SLOTS, static fn(string $time): bool => $time >= $first && $time < $last));
    }

    public function suggestAppointments(
        int $workerUserId,
        int $durationMinutes,
        string $mode,
        ?string $preferredDate = null,
        ?string $preferredPeriod = null,
        ?string $requestedAt = null
    ): array {
        if (!in_array($mode, ['specific', 'preferred_period', 'next_available','urgent'], true)) {
            throw new InvalidArgumentException('Choose a supported scheduling preference.');
        }
        if ($durationMinutes < 1 || $durationMinutes > 480) {
            throw new InvalidArgumentException('Appointment duration must be between 1 and 480 minutes.');
        }

        $dateValue = static function (?string $value, string $label): ?string {
            if ($value === null || $value === '') return null;
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Asia/Manila'));
            $errors = DateTimeImmutable::getLastErrors();
            if (!$date || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))
                || $date->format('Y-m-d') !== $value) {
                throw new InvalidArgumentException("Enter a valid $label.");
            }
            return $value;
        };
        $preferredDate = $dateValue($preferredDate, 'preferred date');
        if ($mode === 'preferred_period' && ($preferredDate === null
            || !in_array($preferredPeriod, ['morning', 'afternoon', 'anytime','evening'], true))) {
            throw new InvalidArgumentException('Choose a preferred date and time of day.');
        }
        $requestedTime = null;
        if ($mode === 'specific') {
            $requested = is_string($requestedAt) ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $requestedAt, new DateTimeZone('Asia/Manila')) : false;
            if (!$requested || $requested->format('Y-m-d H:i:s') !== $requestedAt
                || !self::isStandardSlot($requested->format('H:i:s')) || $requested->format('s') !== '00') {
                throw new InvalidArgumentException('Choose a valid date and standard appointment time.');
            }
            $preferredDate = $requested->format('Y-m-d');
            $requestedTime = $requested->format('H:i:s');
        }

        $worker = $this->getWorkerContext($workerUserId);
        if (!$worker) throw new DomainException('Worker profile not found.');
        $urgent = $mode === 'urgent';
        if ($urgent) $preferredDate = null;
        $startDate = $preferredDate ?? date('Y-m-d', ($this->clock)());
        $latestDate = $startDate;
        $dateQueries = [
            'SELECT MAX(unavailable_date) FROM worker_unavailable_dates WHERE worker_id=?',
            "SELECT MAX(DATE(scheduled_at)) FROM bookings WHERE worker_id=? AND status IN ('pending','accepted','arrived','in_progress','reschedule_requested','overdue')",
        ];
        if (self::scheduleExceptionsEnabled($this->pdo)) {
            $dateQueries[] = 'SELECT MAX(DATE(unavailable_until)) FROM worker_schedule_exceptions WHERE worker_id=?';
        }
        foreach ($urgent ? [] : $dateQueries as $sql) {
            $query = $this->pdo->prepare($sql);
            $query->execute([(int)$worker['profile_id']]);
            $value = $query->fetchColumn();
            if (is_string($value) && $value > $latestDate) $latestDate = $value;
        }
        $lastDate = $urgent ? $startDate : date('Y-m-d', strtotime($latestDate . ' +7 days'));
        $preferred = [];
        $alternatives = [];
        $weekStart = $startDate;
        while ($weekStart <= $lastDate) {
            $dates = [];
            for ($offset = 0; $offset < 7; $offset++) {
                $date = date('Y-m-d', strtotime($weekStart . " +$offset days"));
                if ($date > $lastDate) break;
                $dates[] = $date;
            }
            $preview = $this->forSlotPreview([$workerUserId => null], $dates);
            $enoughSuggestions = false;
            foreach ($dates as $date) {
                foreach (self::STANDARD_SLOTS as $time) {
                    $at = $date . ' ' . $time . ':00';
                    $isRequestedTime = $mode === 'specific' && $date === $preferredDate && $time . ':00' === $requestedTime;
                    $periodMatches = $mode !== 'preferred_period'
                        || $preferredPeriod === 'anytime'
                        || ($preferredPeriod === 'morning' && $time < '12:00')
                        || ($preferredPeriod === 'afternoon' && $time >= '12:00' && $time < '18:00')
                        || ($preferredPeriod === 'evening' && $time >= '18:00');
                    $matchesPreference = $urgent || $mode === 'next_available'
                        || ($mode === 'specific' && $isRequestedTime)
                        || ($mode === 'preferred_period' && $date === $preferredDate && $periodMatches);
                    $validation = $preview->validateAppointment($workerUserId, $at, [
                        'for_slot_view' => true,
                        'duration_minutes' => $durationMinutes,
                    ]);
                    if (!$validation['valid']) continue;
                    $suggestion = ['scheduled_at' => $at];
                    if ($matchesPreference && !$preferred) {
                        $preferred[] = $suggestion;
                    } elseif (count($alternatives) < 3) {
                        $alternatives[] = $suggestion;
                    }
                    if (count($preferred) >= 1 && count($alternatives) >= 3) {
                        $enoughSuggestions = true;
                        break 2;
                    }
                }
            }
            if ($enoughSuggestions) break;
            $weekStart = date('Y-m-d', strtotime($weekStart . ' +7 days'));
        }

        return [
            'preferred' => $preferred,
            'alternatives' => $alternatives,
            'preferred_unavailable' => $mode !== 'next_available' && !$preferred,
            'through_date' => $lastDate,
        ];
    }

    /**
     * Comprehensive validation of an appointment interval.
     *
     * @param int $workerUserId  users.id of the worker
     * @param string $scheduledAt 'YYYY-MM-DD HH:MM:SS'
     * @param array $options [
     *     'exclude_booking_id' => int|null,
     *     'customer_id'        => int|null,
     *     'category_id'        => int|null,
     *     'lat'                => float|null,
     *     'lng'                => float|null,
     *     'is_reschedule'      => bool,
     *     'for_slot_view'      => bool,
     * ]
     * @return array ['valid' => bool, 'reason' => string]
     */
    public function validateAppointment(int $workerUserId, string $scheduledAt, array $options = []): array {
        $accepting = ($options['context'] ?? 'creation') === 'acceptance';
        try {
            if (array_key_exists('duration_minutes', $options)) {
                $durationMinutes = validatedInteger($options['duration_minutes'], 'Estimated duration', 1, 480);
            } else {
                $durationHours = array_key_exists('estimated_duration_hours', $options)
                    ? BookingPricing::estimatedDuration($options['estimated_duration_hours']) : 2;
                $durationMinutes = $durationHours * 60;
            }
        } catch (InvalidArgumentException $exception) {
            return ['valid'=>false, 'reason'=>$exception->getMessage()];
        }
        $scheduledTs = strtotime($scheduledAt);
        if (!$scheduledTs) {
            return ['valid' => false, 'reason' => 'Invalid date and time selected.'];
        }

        $dateStr = date('Y-m-d', $scheduledTs);
        $timeStr = date('H:i', $scheduledTs);
        $now = ($this->clock)();
        $todayStr = date('Y-m-d', $now);
        if ($accepting && $scheduledTs <= $now && empty($options['allow_in_progress_variation'])) {
            return ['valid'=>false, 'reason'=>'The scheduled appointment has already started.'];
        }

        // 1. Standard Start Time
        if (!self::isStandardSlot($timeStr)) {
            return ['valid' => false, 'reason' => 'Appointments must begin on a 30-minute boundary.'];
        }

        // 2. Horizon checks
        if ($dateStr < $todayStr) {
            return ['valid' => false, 'reason' => 'Cannot schedule appointments in the past.'];
        }
        $maxHorizonDays = defined('BOOKING_MAX_HORIZON_DAYS') ? (int)BOOKING_MAX_HORIZON_DAYS : 0;
        if ($maxHorizonDays > 0) {
            $maxDateStr = date('Y-m-d', strtotime("+{$maxHorizonDays} days", $now));
            if ($dateStr > $maxDateStr) {
                return ['valid' => false, 'reason' => "Bookings can only be scheduled up to {$maxHorizonDays} days in advance."];
            }
        }

        // 3. Worker Eligibility & Profile
        $categoryId = $options['category_id'] ?? null;
        $usePreview = !empty($options['for_slot_view']) && !$accepting
            && empty($options['customer_id']) && empty($options['exclude_booking_id'])
            && isset($this->slotData['dates'][$dateStr])
            && array_key_exists($workerUserId, $this->slotData['categories'])
            && $categoryId === $this->slotData['categories'][$workerUserId];
        $worker = $usePreview ? ($this->slotData['workers'][$workerUserId] ?? null) : $this->getWorkerContext($workerUserId);
        if (!$worker) {
            return ['valid' => false, 'reason' => 'Worker profile not found.'];
        }
        if (!$worker['is_active'] || !$worker['is_verified'] || empty($worker['email_verified_at'])) {
            return ['valid' => false, 'reason' => 'The selected worker is not verified or currently active.'];
        }

        $isOnline = (bool)$worker['is_available'];
        $acceptsAdvance = (bool)($worker['accepts_advance_booking'] ?? 1);
        $profileId = (int)$worker['profile_id'];

        // 4. Offline & Advance Booking Policy
        if (!self::isBookableByAvailability($isOnline, $worker['accepts_advance_booking'] !== null ? $acceptsAdvance : null)) {
            return ['valid' => false, 'reason' => 'Worker is offline and not accepting advance bookings.'];
        }
        if (!$accepting && !$isOnline && $dateStr === $todayStr) {
            return ['valid' => false, 'reason' => 'Worker is offline today. Please choose a future date for advance booking.'];
        }

        // 5. Lead Time
        $leadHours = defined('BOOKING_MIN_LEAD_HOURS') ? BOOKING_MIN_LEAD_HOURS : 1;
        $minLeadSeconds = $leadHours * 3600;
        if (!$accepting && $isOnline && $scheduledTs < ($now + $minLeadSeconds)) {
            return ['valid' => false, 'reason' => "Appointments must be scheduled at least {$leadHours} hour(s) in advance."];
        }
        if (!$accepting && !$isOnline && $scheduledTs < strtotime('tomorrow', strtotime($todayStr))) {
            return ['valid' => false, 'reason' => 'Advance booking must be scheduled for tomorrow or later because the worker is offline.'];
        }

        // 6. Blackout Dates
        if ($usePreview) {
            $blackout = isset($this->slotData['blackouts'][$profileId][$dateStr]);
        } else {
            $blackoutStmt = $this->pdo->prepare('SELECT 1 FROM worker_unavailable_dates WHERE worker_id = ? AND unavailable_date = ? LIMIT 1');
            $blackoutStmt->execute([$profileId, $dateStr]);
            $blackout = $blackoutStmt->fetchColumn();
        }
        if ($blackout) {
            return ['valid' => false, 'reason' => 'Worker marked this date unavailable.'];
        }
        if (self::scheduleExceptionsEnabled($this->pdo)) {
            $appointmentEnd = $scheduledTs + ($durationMinutes * 60);
            if ($usePreview) {
                $exceptions = $this->slotData['exceptions'][$profileId] ?? [];
                foreach ($exceptions as $exception) {
                    if ($scheduledAt < (string)$exception['unavailable_until']
                        && date('Y-m-d H:i:s', $appointmentEnd) > (string)$exception['unavailable_from']) {
                        return ['valid'=>false, 'reason'=>'Worker is unavailable during part of this appointment.'];
                    }
                }
            } else {
                $exceptionStmt = $this->pdo->prepare('SELECT 1 FROM worker_schedule_exceptions
                    WHERE worker_id=? AND unavailable_from < ? AND unavailable_until > ? LIMIT 1');
                $exceptionStmt->execute([$profileId, date('Y-m-d H:i:s', $appointmentEnd), $scheduledAt]);
                if ($exceptionStmt->fetchColumn()) {
                    return ['valid'=>false, 'reason'=>'Worker is unavailable during part of this appointment.'];
                }
            }
        }

        // 7. Weekly Working Hours Boundary
        $weekday = (int)date('w', $scheduledTs);
        if ($usePreview) {
            $scheduleRow = $this->slotData['schedules'][$profileId][$weekday] ?? null;
        } else {
            $schedStmt = $this->pdo->prepare('SELECT is_working, start_time, end_time FROM worker_schedule WHERE worker_id = ? AND weekday = ? LIMIT 1');
            $schedStmt->execute([$profileId, $weekday]);
            $scheduleRow = $schedStmt->fetch();
        }

        // "Missing weekly hours mean closed"
        if (!$scheduleRow || !(bool)$scheduleRow['is_working']) {
            return ['valid' => false, 'reason' => 'Worker is not scheduled to work on this day.'];
        }

        $appointmentEndTs = $scheduledTs + ($durationMinutes * 60);

        $shiftStart = substr((string)$scheduleRow['start_time'], 0, 5);
        $shiftEnd   = min('22:00', substr((string)$scheduleRow['end_time'], 0, 5));
        $slotStart  = date('H:i', $scheduledTs);
        $slotEnd    = date('H:i', $appointmentEndTs);

        // "The entire interval must fit the worker’s working hours"
        if ($slotStart < $shiftStart || $appointmentEndTs > strtotime($dateStr . ' ' . $shiftEnd . ':00')) {
            return ['valid' => false, 'reason' => "Appointment interval ({$slotStart} - {$slotEnd}) falls outside the worker’s working hours ({$shiftStart} - {$shiftEnd})."];
        }

        // 8. Offered Service Category
        if ($categoryId !== null) {
            if ($usePreview) {
                $offersCategory = isset($this->slotData['services'][$profileId][$categoryId]);
            } else {
                $catStmt = $this->pdo->prepare('
                    SELECT c.name FROM worker_services ws
                    JOIN categories c ON c.id = ws.category_id
                    WHERE ws.worker_id = ? AND ws.category_id = ? AND c.is_active = 1
                    LIMIT 1
                ');
                $catStmt->execute([$profileId, (int)$categoryId]);
                $offersCategory = $catStmt->fetchColumn();
            }
            if (!$offersCategory) {
                return ['valid' => false, 'reason' => 'The selected worker does not offer this service category.'];
            }
        }

        // 9. Citywide coverage; worker distance is not an eligibility restriction.
        $lat = $options['lat'] ?? null;
        $lng = $options['lng'] ?? null;
        if (($lat === null) !== ($lng === null)) {
            return ['valid'=>false, 'reason'=>'The service location must include both latitude and longitude.'];
        }
        if ($lat !== null && !isWithinBacolodBoundary($lat, $lng)) {
            return ['valid'=>false, 'reason'=>'The requested booking location is outside the Bacolod City service boundary or has invalid coordinates.'];
        }

        // 10. Interval Overlap & Buffer Conflicts with Active Bookings
        $excludeBookingId = (int)($options['exclude_booking_id'] ?? 0);
        $requestedBufferMinutes = array_key_exists('travel_buffer_minutes', $options) && $options['travel_buffer_minutes'] !== null
            ? max(0, (int)$options['travel_buffer_minutes'])
            : BookingPricing::travelBufferMinutes();

        // Query active bookings for worker within +/- 24 hours of scheduled date
        $windowStart = date('Y-m-d H:i:s', $scheduledTs - 86400);
        $windowEnd   = date('Y-m-d H:i:s', $scheduledTs + 86400);

        if ($usePreview) {
            $activeBookings = $this->slotData['bookings'][$dateStr][$workerUserId] ?? [];
        } else {
            $sql = BookingWorkDays::intervals($this->pdo,self::ACTIVE_BOOKING_SQL,'bookings') . ' AND bookings.worker_id = ?';
            $params = [$windowStart, $windowEnd, $workerUserId];
            if ($excludeBookingId > 0) {
                $sql .= " AND bookings.id <> ?";
                $params[] = $excludeBookingId;
            }
            if (!empty($options['for_update']) && (self::schedulingGuardEnabled($this->pdo) || !empty($options['lock_active']))
                && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') $sql .= ' FOR UPDATE';

            $bStmt = $this->pdo->prepare($sql);
            $bStmt->execute($params);
            $activeBookings = $bStmt->fetchAll();
        }

        foreach ($activeBookings as $b) {
            if ($usePreview && ($b['scheduled_at'] < $windowStart || $b['scheduled_at'] > $windowEnd)) continue;
            // "Expired unanswered requests do not block available slots"
            if ($b['status'] === 'pending' && (self::multipleOffersEnabled($this->pdo) || self::isPendingRequestExpired($b, $now))) {
                continue;
            }

            $bStartTs = strtotime($b['scheduled_at']);
            $bEndTs   = $bStartTs + (BookingPricing::reservationMinutes($b) * 60);
            $bBufferSec = max($requestedBufferMinutes, BookingPricing::travelBufferMinutes($b)) * 60;

            // Two intervals overlap if max(start1, start2) < min(end1 + buffer, end2 + buffer)
            $overlap = ($scheduledTs < ($bEndTs + $bBufferSec)) && ($bStartTs < ($appointmentEndTs + $bBufferSec));
            if ($overlap) {
                return [
                    'valid' => false,
                    'reason' => 'Worker has a conflicting appointment or buffer interval booked at this time.'
                ];
            }
        }

        // 11. Prevent duplicate active requests to this same worker.
        $customerId = (int)($options['customer_id'] ?? 0);
        if ($customerId > 0) {
            $offersEnabled = self::multipleOffersEnabled($this->pdo);
            $guardEnabled = self::schedulingGuardEnabled($this->pdo);
            $statuses = $offersEnabled ? "'pending'" : "'pending', 'accepted'";
            $custSql = "
                SELECT bookings.id, bookings.worker_id, {workday_start} AS scheduled_at, bookings.status, bookings.created_at,
                       bookings.pending_expires_at, bookings.estimated_duration_hours, {workday_minutes} AS estimated_duration_minutes
                FROM bookings
                {workday_join} LEFT JOIN booking_quotations q ON q.id = bookings.accepted_quotation_id
                WHERE bookings.customer_id = ? AND bookings.worker_id = ?
                  AND bookings.status IN ($statuses)
                  AND {workday_start} BETWEEN ? AND ?
            ";
            $custParams = [$customerId, $workerUserId, $windowStart, $windowEnd];
            if ($excludeBookingId > 0) {
                $custSql .= " AND bookings.id <> ?";
                $custParams[] = $excludeBookingId;
            }
            if (!empty($options['for_update']) && $guardEnabled
                && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') $custSql .= ' FOR UPDATE';
            $custStmt = $this->pdo->prepare(BookingWorkDays::intervals($this->pdo,$custSql,'bookings'));
            $custStmt->execute($custParams);
            foreach ($custStmt->fetchAll() as $cb) {
                if ($cb['status'] === 'pending' && self::isPendingRequestExpired($cb, $now)) continue;
                $cbStartTs = strtotime($cb['scheduled_at']);
                $cbEndTs   = $cbStartTs + (BookingPricing::reservationMinutes($cb) * 60);
                $cbBufferSec = max($requestedBufferMinutes, BookingPricing::travelBufferMinutes($cb)) * 60;
                if (($scheduledTs < ($cbEndTs + $cbBufferSec)) && ($cbStartTs < ($appointmentEndTs + $cbBufferSec))) {
                    return [
                        'valid' => false,
                        'reason' => $offersEnabled ? 'You already have an active request with this worker around that time.' : 'You already have an active appointment booked with this worker around that time.'
                    ];
                }
            }
        }

        return ['valid' => true, 'reason' => ''];
    }
}
