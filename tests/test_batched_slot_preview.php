<?php
// In-memory synthetic fixtures; never loads application database configuration.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__.'/../includes/classes/AppointmentValidator.php';
require_once __DIR__.'/../includes/notification_workflows.php';
date_default_timezone_set('Asia/Manila');
define('BASE_URL', '/Skilledworkers2');

class SlotPreviewTestPDO extends PDO {
    public int $queries = 0;
    public function prepare(string $query, array $options = []): PDOStatement|false {
        $this->queries++;
        return parent::prepare($query, $options);
    }
}
$pdo = new SlotPreviewTestPDO('sqlite::memory:', null, null, [
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$pdo->exec("
    CREATE TABLE users(id INTEGER, name, role, is_active, is_verified, email_verified_at);
    CREATE TABLE worker_profiles(id INTEGER, user_id INTEGER, hourly_rate, minimum_billable_hours, is_available,
        accepts_advance_booking, service_radius_km, service_lat, service_lng, lat, lng);
    CREATE TABLE worker_unavailable_dates(worker_id INTEGER, unavailable_date TEXT);
    CREATE TABLE worker_schedule(worker_id INTEGER, weekday INTEGER, is_working, start_time, end_time);
    CREATE TABLE categories(id INTEGER, name, is_active);
    CREATE TABLE worker_services(worker_id INTEGER, category_id INTEGER);
    CREATE TABLE bookings(id INTEGER, worker_id INTEGER, scheduled_at TEXT, status, created_at, updated_at,
        pending_expires_at, estimated_duration_hours, travel_buffer_minutes, accepted_quotation_id);
    CREATE TABLE booking_quotations(id INTEGER, estimated_duration_minutes INTEGER);
    INSERT INTO categories VALUES (1,'Plumbing',1),(2,'Inactive service',0);
");
$categories = [];
for ($id = 1; $id <= 500; $id++) {
    $profile = $id + 1000;
    $online = $id === 2 ? 0 : 1;
    $verified = $id === 3 ? 0 : 1;
    $category = $id === 5 ? 2 : 1;
    $pdo->exec("INSERT INTO users VALUES ($id,'Worker','worker',1,$verified,'2026-11-01');
        INSERT INTO worker_profiles VALUES ($profile,$id,100,1,$online,1,10,10.6765,122.9509,NULL,NULL);
        INSERT INTO worker_services VALUES ($profile,$category);");
    if ($id !== 6) {
        $end = $id === 7 ? '11:00:00' : '20:00:00';
        $pdo->exec("INSERT INTO worker_schedule VALUES ($profile,1,1,'08:00:00','$end'),($profile,2,1,'08:00:00','$end');");
    }
    $categories[$id] = $category;
}
$pdo->exec("
    INSERT INTO worker_unavailable_dates VALUES (1004,'2026-11-03');
    INSERT INTO bookings VALUES
        (1,8,'2026-11-03 08:00:00','accepted','2026-11-01',NULL,NULL,2,NULL,NULL),
        (2,9,'2026-11-03 08:00:00','pending','2026-11-01 20:00:00',NULL,'2026-11-02 05:00:00',2,NULL,NULL),
        (3,10,'2026-11-03 08:00:00','pending','2026-11-02 05:30:00',NULL,'2026-11-02 09:00:00',2,NULL,NULL);
");
$validator = new AppointmentValidator($pdo, fn() => strtotime('2026-11-02 06:00:00'));
$dates = ['2026-11-02', '2026-11-03'];
$check = static function(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
foreach ([10,100,500] as $count) {
    $group = array_slice($categories, 0, $count, true);
    $before = $pdo->queries;
    $run = static function(AppointmentValidator $source) use ($dates, $group): array {
        $results = [];
        foreach ($group as $id => $category) foreach ($dates as $date) {
            foreach (AppointmentValidator::STANDARD_SLOTS as $slot) {
                $results[$id][$date][$slot] = $source->validateAppointment($id, "$date $slot:00", [
                    'category_id'=>$category, 'for_slot_view'=>true, 'estimated_duration_hours'=>2,
                ]);
            }
        }
        return $results;
    };
    $expected = $run($validator);
    $oldQueries = $pdo->queries - $before;
    $before = $pdo->queries;
    $preview = $validator->forSlotPreview($group, $dates);
    $check($run($preview) === $expected, 'Batched decisions or reasons differ from live validation.');
    $newQueries = $pdo->queries - $before;
    $check($newQueries <= $oldQueries * .2, 'Batched query reduction was below 80%.');
    $check(!$expected[4][$dates[1]]['08:00']['valid'] && !$expected[8][$dates[1]]['08:00']['valid']
        && $expected[9][$dates[1]]['08:00']['valid'] && !$expected[10][$dates[1]]['08:00']['valid'],
        'Confirmed and live pending bookings block slots; expired pending bookings do not.');
    echo "$count workers, ten slot checks each: $oldQueries -> $newQueries SQL statements\n";
}
$pdo->exec("UPDATE users SET is_verified=0 WHERE id=1");
$check(!$preview->validateAppointment(1, '2026-11-03 08:00:00', ['category_id'=>1])['valid'],
    'A booking write must recheck current approval.');
$notice = ['dedupe_key'=>'booking:21:manual_arrival_requested:2', 'type'=>'booking'];
$check(notificationDestination($notice, 'customer') === BASE_URL.'/customer/tracking.php?booking_id=21', 'Customer arrival notice missed Tracking.');
$check(notificationDestination($notice, 'worker') === BASE_URL.'/worker/dashboard.php?booking_id=21#booking-21', 'Worker routing changed.');
foreach (['accepted', 'travel_started'] as $event) {
    $notice = ['dedupe_key'=>"booking:21:$event:2", 'type'=>'booking'];
    $check(notificationDestination($notice, 'customer') === BASE_URL.'/customer/tracking.php?booking_id=21', 'Customer acceptance/travel notification missed Tracking.');
    $check(notificationDestination($notice, 'worker') === BASE_URL.'/worker/dashboard.php?booking_id=21#booking-21', 'Worker acceptance/travel routing changed.');
}
$notice = ['dedupe_key'=>'booking:21:payment_confirmed:2', 'type'=>'booking'];
$check(notificationDestination($notice, 'customer') === BASE_URL.'/customer/tracking.php?booking_id=21', 'Customer payment notification missed Tracking.');
$notice = ['dedupe_key'=>'quote-safety-worker:44:customer', 'message'=>'Booking #21: Worker safety acknowledged.'];
$check(notificationDestination($notice, 'customer') === BASE_URL.'/customer/tracking.php?booking_id=21', 'Customer safety notification missed Tracking.');
$notice = ['dedupe_key'=>'5b-settle-prop:17:2', 'message'=>'Booking #21: A cash settlement was proposed.'];
$check(notificationDestination($notice, 'customer') === BASE_URL.'/customer/tracking.php?booking_id=21', 'Customer settlement notification missed Tracking.');
$notice = ['dedupe_key'=>'quote-request:21:offered', 'message'=>'Quotation offered for Booking #21.'];
$check(notificationDestination($notice, 'customer') === BASE_URL.'/quotation_requests.php?booking_id=21', 'Customer quotation notification missed Quotation Details.');
$specificSuggestions = $validator->suggestAppointments(8, 120, 'specific', null, null, '2026-11-02 10:00:00');
$check(($specificSuggestions['preferred'][0]['scheduled_at'] ?? null) === '2026-11-02 10:00:00'
    && $specificSuggestions['preferred_unavailable'] === false, 'An available exact request must be presented as preferred.');
$periodSuggestions = $validator->suggestAppointments(8, 120, 'preferred_period', '2026-11-03', 'afternoon');
$periodAt = $periodSuggestions['preferred'][0]['scheduled_at'] ?? '';
$check(str_starts_with($periodAt, '2026-11-03 ') && (int)substr($periodAt, 11, 2) >= 12,
    'Preferred-period suggestions must match the requested date and time of day.');
$evening = $validator->suggestAppointments(8,120,'preferred_period','2026-11-03','evening');
$check($evening['preferred'][0]['scheduled_at']==='2026-11-03 18:00:00','Evening starts at 6 PM.');
$late = new AppointmentValidator($pdo, fn()=>strtotime('2026-11-02 17:00:00'));
$urgent = $late->suggestAppointments(8,120,'urgent');
$check(array_column($urgent['preferred'],'scheduled_at')===['2026-11-02 18:00:00'] && !$urgent['alternatives'],'Urgent must fit today with one hour notice.');
$offline = $validator->suggestAppointments(2,120,'urgent');
$check(!$offline['preferred'] && !$offline['alternatives'],'Offline workers cannot take urgent appointments.');
$pdo->exec("UPDATE worker_schedule SET end_time='23:00:00' WHERE worker_id=1008");
$check($validator->validateAppointment(8,'2026-11-03 20:00:00',['duration_minutes'=>120])['valid'], 'A visit ending at 10 PM must fit.');
$check(!$validator->validateAppointment(8,'2026-11-03 20:30:00',['duration_minutes'=>120])['valid'], 'A visit extending past 10 PM must be blocked.');
$nextSuggestions = $validator->suggestAppointments(8, 120, 'next_available');
$nextAt = $nextSuggestions['preferred'][0]['scheduled_at'] ?? '';
$check($nextAt !== '' && count($nextSuggestions['preferred']) === 1 && count($nextSuggestions['alternatives']) <= 3,
    'Next-available results must distinguish one preferred slot from up to three alternatives.');
$check($nextAt !== '' && $validator->validateAppointment(8, $nextAt, ['duration_minutes'=>120])['valid'],
    'Next-available suggestions must pass appointment validation.');
echo "PASS: specific, preferred-period, and next-available suggestions.\n";
echo "PASS: identical slot decisions, fresh write checks, and arrival routing.\n";
