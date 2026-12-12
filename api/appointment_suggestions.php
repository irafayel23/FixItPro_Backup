<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/AppointmentValidator.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
requireLogin(ROLE_CUSTOMER);

try {
    $workerValue = $_POST['worker_id'] ?? null;
    $durationValue = $_POST['duration_minutes'] ?? 120;
    $workerId = is_string($workerValue) || is_int($workerValue)
        ? filter_var($workerValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
    $duration = is_string($durationValue) || is_int($durationValue)
        ? filter_var($durationValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 480]]) : false;
    $mode = $_POST['scheduling_mode'] ?? null;
    if (!$workerId || !$duration || !is_string($mode)) {
        throw new InvalidArgumentException('Choose a worker and a valid scheduling preference.');
    }
    $days = BookingWorkDays::parse($_POST['work_days'] ?? null);
    if ($days) {
        $validator = new AppointmentValidator(getDB());
        $errors = [];
        foreach ($days as $day) {
            $result = $validator->validateAppointment($workerId, $day['scheduled_at'], [
                'context'=>'request', 'duration_minutes'=>$day['duration_minutes']
            ]);
            if (!$result['valid']) $errors[] = substr($day['scheduled_at'],0,10).' — '.$result['reason'];
        }
        echo json_encode(['success'=>!$errors, 'error'=>implode(' ', $errors)]);
        exit;
    }
    $preferredDate = $_POST['preferred_date'] ?? null;
    $preferredPeriod = $_POST['preferred_period'] ?? null;
    $requestedAt = $_POST['preferred_at'] ?? null;
    foreach (['preferred_date' => $preferredDate, 'preferred_period' => $preferredPeriod, 'preferred_at' => $requestedAt] as $name => $value) {
        if ($value !== null && !is_string($value)) throw new InvalidArgumentException("Invalid {$name} value.");
    }

    $result = (new AppointmentValidator(getDB()))->suggestAppointments(
        (int)$workerId,
        (int)$duration,
        $mode,
        $preferredDate,
        $preferredPeriod,
        $requestedAt
    );
    $format = static function (array $items, string $kind): array {
        return array_map(static function (array $item) use ($kind): array {
            $timestamp = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $item['scheduled_at'], new DateTimeZone('Asia/Manila'));
            return [
                'scheduled_at' => $item['scheduled_at'],
                'label' => ($timestamp ?: new DateTimeImmutable($item['scheduled_at'], new DateTimeZone('Asia/Manila')))->format('D, M j · g:i A') . ' (Asia/Manila)',
                'kind' => $kind,
            ];
        }, $items);
    };
    echo json_encode([
        'success' => true,
        'preferred' => $format($result['preferred'], 'preferred'),
        'alternatives' => $format($result['alternatives'], 'alternative'),
        'preferred_unavailable' => $result['preferred_unavailable'],
    ], JSON_UNESCAPED_SLASHES);
} catch (InvalidArgumentException | DomainException $exception) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    error_log('Appointment suggestions failed: ' . $exception->getMessage());
    http_response_code(503);
    echo json_encode(['success' => false, 'error' => 'Appointment suggestions are temporarily unavailable. Please try again.']);
}
