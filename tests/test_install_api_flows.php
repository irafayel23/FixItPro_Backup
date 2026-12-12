<?php
ob_start();
require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/db.php';

$pdo = getDB();
$suffix = bin2hex(random_bytes(6));
$customerId = 0;
$workerId = 0;
$otherWorkerId = 0;
$otherCustomerId = 0;
$adminId = 0;
$workerProfileId = 0;
$otherWorkerProfileId = 0;
$bookingId = 0;
$pendingBookingId = 0;
$noShowBookingId = 0;
$approvedArrivalBookingId = 0;
$pendingArrivalBookingId = 0;
$recentLocationBookingId = 0;
$travelTrackingBookingId = 0;
$earlyArrivalBookingId = 0;
$lateArrivalBookingId = 0;
$manualLateArrivalBookingId = 0;
$manualEarlyAdminArrivalBookingId = 0;
$noShowComplaintId = 0;
$arrivedBookingId = 0;
$server = null;
$serverLogPath = tempnam(sys_get_temp_dir(), 'fixitpro-test-http-');
$serverLog = fopen($serverLogPath, 'w+');
$sessionId = bin2hex(random_bytes(16));

function requestTestApi(string $url, ?string $sessionId, string $method, array $headers, ?string $body = null): array {
    $curl = curl_init($url);
    $responseHeaders = [];
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$responseHeaders): int {
            $parts = explode(':', $header, 2);
            if (count($parts) === 2) {
                $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return strlen($header);
        },
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_TIMEOUT => 10,
    ]);
    if ($sessionId !== null) {
        curl_setopt($curl, CURLOPT_COOKIE, 'PHPSESSID=' . $sessionId);
    }
    $response = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    if ($response === false) {
        throw new RuntimeException('Test HTTP request failed: ' . $error);
    }
    return ['status' => $status, 'body' => $response, 'headers' => $responseHeaders];
}

try {
    $customerEmail = 'install-customer-' . $suffix . '@example.test';
    $workerEmail = 'install-worker-' . $suffix . '@example.test';
    $userInsert = $pdo->prepare("
        INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at)
        VALUES (?, ?, ?, ?, 1, 1, NOW())
    ");
    $userInsert->execute(['Installer Flow Customer', $customerEmail, password_hash('SyntheticPass123!', PASSWORD_DEFAULT), 'customer']);
    $customerId = (int)$pdo->lastInsertId();
    $userInsert->execute(['Installer Flow Worker', $workerEmail, password_hash('SyntheticPass123!', PASSWORD_DEFAULT), 'worker']);
    $workerId = (int)$pdo->lastInsertId();
    $userInsert->execute(['Installer Flow Other Worker', 'install-other-worker-' . $suffix . '@example.test', password_hash('SyntheticPass123!', PASSWORD_DEFAULT), 'worker']);
    $otherWorkerId = (int)$pdo->lastInsertId();
    $userInsert->execute(['Installer Flow Other Customer', 'install-other-customer-' . $suffix . '@example.test', 'disabled-fixture-password', 'customer']);
    $otherCustomerId = (int)$pdo->lastInsertId();
    $userInsert->execute(['Installer Flow Admin', 'install-admin-' . $suffix . '@example.test', password_hash('SyntheticPass123!', PASSWORD_DEFAULT), 'admin']);
    $adminId = (int)$pdo->lastInsertId();

    $pdo->prepare("
        INSERT INTO worker_profiles (user_id, hourly_rate, service_lat, service_lng)
        VALUES (?, 350.00, 10.67650000, 122.95090000)
    ")->execute([$workerId]);
    $workerProfileId = (int)$pdo->lastInsertId();
    $pdo->prepare("
        INSERT INTO worker_profiles (user_id, hourly_rate, service_lat, service_lng)
        VALUES (?, 350.00, 10.67650000, 122.95090000)
    ")->execute([$otherWorkerId]);
    $otherWorkerProfileId = (int)$pdo->lastInsertId();
    $availabilityInitialStmt = $pdo->prepare('SELECT availability_note FROM worker_profiles WHERE id=?');
    $availabilityInitialStmt->execute([$workerProfileId]);
    if ($availabilityInitialStmt->fetch(PDO::FETCH_ASSOC)['availability_note'] !== null) {
        throw new RuntimeException('Fresh worker profile availability_note should be empty.');
    }
    $pdo->prepare("UPDATE worker_profiles SET bio='Synthetic public biography' WHERE id=?")->execute([$workerProfileId]);
    $categoryId = (int)$pdo->query("SELECT id FROM categories WHERE is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
    if ($customerId <= 0 || $workerId <= 0 || $workerProfileId <= 0 || $categoryId <= 0) {
        throw new RuntimeException('Could not create synthetic installer-flow participants.');
    }

    $pdo->prepare("
        INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, address, status)
        VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR), 'Synthetic installer test address', 'accepted')
    ")->execute([$customerId, $workerId, $categoryId]);
    $bookingId = (int)$pdo->lastInsertId();
    $pdo->prepare("
        INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, address, status)
        VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 2 DAY), 'Synthetic pending cancellation address', 'pending')
    ")->execute([$customerId, $workerId, $categoryId]);
    $pendingBookingId = (int)$pdo->lastInsertId();
    $pdo->prepare("
        INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, address, status)
        VALUES (?, ?, ?, DATE_SUB(NOW(), INTERVAL 31 MINUTE), 'Synthetic no-show address', 'accepted')
    ")->execute([$customerId, $workerId, $categoryId]);
    $noShowBookingId = (int)$pdo->lastInsertId();
    $pdo->prepare("
        INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, address, status)
        VALUES (?, ?, ?, DATE_SUB(NOW(), INTERVAL 31 MINUTE), 'Synthetic approved-arrival address', 'accepted')
    ")->execute([$customerId, $workerId, $categoryId]);
    $approvedArrivalBookingId = (int)$pdo->lastInsertId();
    $pdo->prepare("
        INSERT INTO booking_arrival_requests (
            booking_id, worker_id, reason, gps_failure_details, status,
            resolved_by, resolved_actor_role, resolution_reason, resolved_at
        ) VALUES (?, ?, 'Synthetic request', 'Synthetic GPS failure', 'approved', ?, 'customer', 'Synthetic approval', NOW())
    ")->execute([$approvedArrivalBookingId, $workerId, $customerId]);
    $pdo->prepare("
        INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, address, status)
        VALUES (?, ?, ?, DATE_SUB(NOW(), INTERVAL 31 MINUTE), 'Synthetic pending-arrival address', 'accepted')
    ")->execute([$customerId, $workerId, $categoryId]);
    $pendingArrivalBookingId = (int)$pdo->lastInsertId();
    $pdo->prepare("
        INSERT INTO booking_arrival_requests (booking_id, worker_id, reason, gps_failure_details, status)
        VALUES (?, ?, 'Synthetic pending arrival', 'Synthetic GPS unavailable', 'pending')
    ")->execute([$pendingArrivalBookingId, $workerId]);
    $pdo->prepare("
        INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, address, lat, lng, status)
        VALUES (?, ?, ?, DATE_SUB(NOW(), INTERVAL 31 MINUTE), 'Synthetic recent-location address', 10.67650000, 122.95090000, 'accepted')
    ")->execute([$customerId, $workerId, $categoryId]);
    $recentLocationBookingId = (int)$pdo->lastInsertId();
    $travelSessionMs = (int)floor(microtime(true) * 1000);
    $pdo->prepare("
        INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, address, lat, lng, destination_confirmed, status, travel_started_at, travel_started_at_ms)
        VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR), 'Synthetic tracking address', 10.67650000, 122.95090000, 1, 'accepted', NOW(), ?)
    ")->execute([$customerId, $otherWorkerId, $categoryId, $travelSessionMs]);
    $travelTrackingBookingId = (int)$pdo->lastInsertId();
    foreach ([
        ['scheduled_at' => 'DATE_ADD(NOW(), INTERVAL 5 HOUR)', 'name' => 'early'],
        ['scheduled_at' => 'DATE_SUB(NOW(), INTERVAL 2 HOUR)', 'name' => 'late'],
        ['scheduled_at' => 'DATE_SUB(NOW(), INTERVAL 2 HOUR)', 'name' => 'manual_late'],
        ['scheduled_at' => 'DATE_ADD(NOW(), INTERVAL 5 HOUR)', 'name' => 'manual_early_admin'],
    ] as $arrivalFixture) {
        $arrivalInsert = $pdo->prepare("
            INSERT INTO bookings (
                customer_id, worker_id, category_id, scheduled_at, address, status, lat, lng, destination_confirmed
            ) VALUES (?, ?, ?, {$arrivalFixture['scheduled_at']}, 'Synthetic arrival test address', 'accepted', 10.6765, 122.9509, 1)
        ");
        $arrivalInsert->execute([$customerId, $workerId, $categoryId]);
        if ($arrivalFixture['name'] === 'early') {
            $earlyArrivalBookingId = (int)$pdo->lastInsertId();
        } elseif ($arrivalFixture['name'] === 'late') {
            $lateArrivalBookingId = (int)$pdo->lastInsertId();
        } elseif ($arrivalFixture['name'] === 'manual_late') {
            $manualLateArrivalBookingId = (int)$pdo->lastInsertId();
        } else {
            $manualEarlyAdminArrivalBookingId = (int)$pdo->lastInsertId();
        }
    }

    session_id($sessionId);
    session_start();
    $_SESSION['user_id'] = $customerId;
    $_SESSION['user_role'] = 'customer';
    $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
    $csrfToken = $_SESSION['csrf_token'];
    session_write_close();

    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
    if ($socket === false) {
        throw new RuntimeException('Could not reserve a local test-server port.');
    }
    $socketName = stream_socket_get_name($socket, false);
    fclose($socket);
    $port = (int)substr(strrchr((string)$socketName, ':'), 1);
    $root = dirname(__DIR__);
    $server = proc_open(
        [
            PHP_BINARY,
            '-d',
            'auto_prepend_file=' . __DIR__ . DIRECTORY_SEPARATOR . 'test_http_guard.php',
            '-S',
            '127.0.0.1:' . $port,
            '-t',
            $root,
        ],
        [0 => ['pipe', 'r'], 1 => $serverLog, 2 => $serverLog],
        $pipes,
        $root
    );
    if (!is_resource($server)) {
        throw new RuntimeException('Could not start the isolated local test server.');
    }
    fclose($pipes[0]);

    $serverReady = false;
    for ($attempt = 0; $attempt < 40; $attempt++) {
        $probe = @fsockopen('127.0.0.1', $port, $probeErrno, $probeError, 0.1);
        if ($probe) {
            fclose($probe);
            $serverReady = true;
            break;
        }
        usleep(100000);
    }
    if (!$serverReady) {
        throw new RuntimeException('Isolated local test server did not start.');
    }

    $baseUrl = 'http://127.0.0.1:' . $port;
    $unauthenticatedArrival = requestTestApi(
        $baseUrl . '/api/booking.php',
        null,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'action' => 'mark_arrived',
            'id' => $earlyArrivalBookingId,
            'csrf_token' => $csrfToken,
        ])
    );
    if ($unauthenticatedArrival['status'] !== 401) {
        throw new RuntimeException('An unauthenticated request was not blocked from recording arrival.');
    }
    echo "PASS: Unauthenticated requests cannot record arrival.\n";

    session_id($sessionId);
    session_start();
    $_SESSION['user_id'] = $otherWorkerId;
    $_SESSION['user_role'] = 'worker';
    $_SESSION['csrf_token'] = $csrfToken;
    session_write_close();
    $unauthorizedEarlyArrival = requestTestApi(
        $baseUrl . '/api/booking.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'action' => 'mark_arrived',
            'id' => $earlyArrivalBookingId,
            'csrf_token' => $csrfToken,
        ])
    );
    $arrivalStateStmt = $pdo->prepare('SELECT status FROM bookings WHERE id=?');
    $arrivalStateStmt->execute([$earlyArrivalBookingId]);
    if ($unauthorizedEarlyArrival['status'] !== 302 || $arrivalStateStmt->fetchColumn() !== 'accepted') {
        throw new RuntimeException('An unassigned worker changed the early-arrival booking.');
    }
    echo "PASS: An unassigned worker cannot mark arrival.\n";

    $staleLocationUpdate = requestTestApi(
        $baseUrl . '/api/geofence.php',
        $sessionId,
        'POST',
        ['Content-Type: application/json', 'Accept: application/json'],
        json_encode([
            'booking_id' => $travelTrackingBookingId,
            'travel_started_at_ms' => $travelSessionMs,
            'lat' => 10.6765,
            'lng' => 122.9509,
            'accuracy' => 10,
            'timestamp' => (int)floor(microtime(true) * 1000) - 120000,
            'csrf_token' => $csrfToken,
        ], JSON_THROW_ON_ERROR)
    );
    if ($staleLocationUpdate['status'] !== 422) {
        throw new RuntimeException('A stale GPS fix was accepted.');
    }

    $invalidLocationUpdate = requestTestApi(
        $baseUrl . '/api/geofence.php',
        $sessionId,
        'POST',
        ['Content-Type: application/json', 'Accept: application/json'],
        json_encode([
            'booking_id' => $travelTrackingBookingId,
            'travel_started_at_ms' => $travelSessionMs,
            'lat' => 10.6765,
            'lng' => 122.9509,
            'accuracy' => 500,
            'timestamp' => (int)floor(microtime(true) * 1000),
            'csrf_token' => $csrfToken,
        ], JSON_THROW_ON_ERROR)
    );
    if ($invalidLocationUpdate['status'] !== 422) {
        throw new RuntimeException('An inaccurate GPS fix was accepted.');
    }
    $arrivalStateStmt->execute([$travelTrackingBookingId]);
    if ($arrivalStateStmt->fetchColumn() !== 'accepted') {
        throw new RuntimeException('An invalid GPS fix changed the booking arrival state.');
    }
    echo "PASS: GPS freshness and accuracy validation still reject invalid fixes.\n";


    $locationFixMs = (int)floor(microtime(true) * 1000);
    $withoutSession = requestTestApi($baseUrl . '/api/geofence.php', $sessionId, 'POST',
        ['Content-Type: application/json', 'Accept: application/json'],
        json_encode(['booking_id'=>$travelTrackingBookingId, 'lat'=>10.6765, 'lng'=>122.9509,
            'accuracy'=>10, 'timestamp'=>$locationFixMs, 'csrf_token'=>$csrfToken], JSON_THROW_ON_ERROR));
    if ($withoutSession['status'] !== 422) {
        throw new RuntimeException('A booking GPS fix was not rejected without a travel session timestamp.');
    }
    echo "PASS: Booking GPS fixes require the travel session timestamp.\n";
    $locationUpdate = requestTestApi(
        $baseUrl . '/api/geofence.php',
        $sessionId,
        'POST',
        ['Content-Type: application/json', 'Accept: application/json'],
        json_encode([
            'booking_id' => $travelTrackingBookingId,
            'travel_started_at_ms' => $travelSessionMs,
            'lat' => 10.6765,
            'lng' => 122.9509,
            'accuracy' => 10,
            'timestamp' => $locationFixMs,
            'csrf_token' => $csrfToken,
        ], JSON_THROW_ON_ERROR)
    );
    $locationUpdateData = json_decode($locationUpdate['body'], true, 512, JSON_THROW_ON_ERROR);
    $trackingStateStmt = $pdo->prepare('SELECT status, arrival_method, arrival_verified_at FROM bookings WHERE id=?');
    $trackingStateStmt->execute([$travelTrackingBookingId]);
    $trackingBookingState = $trackingStateStmt->fetch(PDO::FETCH_ASSOC);
    if ($locationUpdate['status'] !== 200
        || empty($locationUpdateData['success'])
        || empty($locationUpdateData['location_updated'])
        || $trackingBookingState['status'] !== 'accepted'
        || $trackingBookingState['arrival_method'] !== null) {
        throw new RuntimeException('A GPS tracking update changed booking arrival state instead of only saving location.');
    }
    $access = ['guest'=>[null,401,401,401]];
    foreach ([
        'customer'=>[$customerId,'customer',200,200,200],
        'assigned worker'=>[$otherWorkerId,'worker',403,200,200],
        'unassigned worker'=>[$workerId,'worker',403,403,403],
        'other customer'=>[$otherCustomerId,'customer',403,403,403],
        'administrator'=>[$adminId,'admin',403,200,200],
    ] as $actor=>[$uid,$role,$gps,$status,$image]) {
        $sid = bin2hex(random_bytes(16));
        session_id($sid); session_start();
        $_SESSION = ['user_id'=>$uid, 'user_role'=>$role, 'csrf_token'=>$csrfToken];
        session_write_close();
        $access[$actor] = [$sid,$gps,$status,$image];
    }
    $proof = basename(realpath(__DIR__.'/..')) === DB_NAME && is_file(__DIR__.'/../synthetic-proof.png')
        ? ((glob(__DIR__.'/../assets/uploads/proofs/*.png') ?: [])[0] ?? null) : null;
    if ($proof !== null) {
        $relative = 'assets/uploads/proofs/' . basename($proof);
        $pdo->prepare('UPDATE bookings SET proof_image=?,job_photo=? WHERE id=?')
            ->execute([$relative,$relative,$travelTrackingBookingId]);
    }
    foreach ($access as $actor=>[$sid,$gpsCode,$statusCode,$imageCode]) {
        $r = requestTestApi($baseUrl.'/api/geofence.php?booking_id='.$travelTrackingBookingId,$sid,'GET',['Accept: application/json']);
        $gps = json_decode($r['body'], true, 512, JSON_THROW_ON_ERROR);
        if ($r['status'] !== $gpsCode || ($gpsCode === 200 ? ($gps['state'] ?? '') !== 'live' : isset($gps['lat']) || isset($gps['lng']))) {
            throw new RuntimeException('Incorrect GPS disclosure for ' . $actor);
        }
        $r = requestTestApi($baseUrl.'/api/booking_status.php?id='.$travelTrackingBookingId,$sid,'GET',['Accept: application/json']);
        if ($r['status'] !== $statusCode || preg_match('/"(lat|lng|arrival_lat|arrival_lng)"\s*:/', $r['body'])) {
            throw new RuntimeException('Incorrect booking status disclosure for ' . $actor);
        }
        if ($proof !== null) foreach (['proof','job'] as $type) {
            $r = requestTestApi($baseUrl.'/api/serve_document.php?type='.$type.'&id='.$travelTrackingBookingId,$sid,'GET',['Accept: application/json']);
            if ($r['status'] !== $imageCode || ($imageCode === 200 && ($r['body'] !== file_get_contents($proof)
                || !str_contains($r['headers']['cache-control'] ?? '', 'no-store')))) {
                throw new RuntimeException('Incorrect private image access for ' . $actor);
            }
        }
    }
    echo "PASS: Guest, customer, worker and administrator role matrix protects GPS and booking status.\n";
    echo $proof === null ? "SKIP: Image byte checks require the staged proof suite fixture.\n"
        : "PASS: Staged job and proof images honor access and private caching.\n";

    foreach ([
        ['booking.php','customer',['action'=>'cancel','id'=>[$bookingId]],400],
        ['booking.php','customer',['action'=>'cancel','id'=>$bookingId,'csrf_token'=>'invalid'],403],
        ['job_action.php','assigned worker',['action'=>'decline','id'=>[$pendingBookingId]],400],
        ['job_action.php','assigned worker',['action'=>'decline','id'=>$pendingBookingId,'csrf_token'=>'invalid'],403],
        ['complaints.php','customer',['subject'=>['invalid']],400],
        ['complaints.php','customer',['action'=>'invalid'],400],
    ] as [$endpoint,$actor,$payload,$code]) {
        $r = requestTestApi($baseUrl.'/api/'.$endpoint,$access[$actor][0],'POST',
            ['Content-Type: application/x-www-form-urlencoded'],http_build_query($payload + ['csrf_token'=>$csrfToken]));
        if ($r['status'] !== $code) throw new RuntimeException('Malformed request was not rejected by ' . $endpoint);
    }
    echo "PASS: Malformed booking inputs and invalid CSRF tokens are rejected.\n";
    $privateLookup = requestTestApi($baseUrl.'/api/dss.php?view=cards', $access['customer'][0], 'POST',
        ['Content-Type: application/x-www-form-urlencoded'], 'lat=10.6765&lng=122.9509');
    $dssData = json_decode($privateLookup['body'], true, 512, JSON_THROW_ON_ERROR);
    if ($privateLookup['status'] !== 200 || abs(($dssData['lat'] ?? 0) - 10.6765) > 0.000001
        || !str_contains($privateLookup['headers']['cache-control'] ?? '', 'no-store')) {
        throw new RuntimeException('Discovery did not accept private coordinates in a no-store request body.');
    }
    $geocode = requestTestApi($baseUrl.'/api/reverse_geocode.php', $access['customer'][0], 'POST',
        ['Content-Type: application/x-www-form-urlencoded'], 'lat=0&lng=0');
    if ($geocode['status'] !== 403) throw new RuntimeException('Reverse geocode POST omitted CSRF and was accepted.');
    echo "PASS: Discovery accepts coordinates in the request body and geocoding POST requires CSRF.\n";

    $workerArrivalResponse = requestTestApi(
        $baseUrl . '/api/booking.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'action' => 'mark_arrived',
            'id' => $travelTrackingBookingId,
            'csrf_token' => $csrfToken,
        ])
    );
    $trackingStateStmt->execute([$travelTrackingBookingId]);
    $trackingBookingState = $trackingStateStmt->fetch(PDO::FETCH_ASSOC);
    if ($workerArrivalResponse['status'] !== 302
        || $trackingBookingState['status'] !== 'arrived'
        || $trackingBookingState['arrival_method'] !== 'gps'
        || empty($trackingBookingState['arrival_verified_at'])) {
        throw new RuntimeException('Explicit worker arrival report failed or did not record its GPS method and timestamp.');
    }
    $r = requestTestApi($baseUrl.'/api/geofence.php?booking_id='.$travelTrackingBookingId,$access['customer'][0],'GET',['Accept: application/json']);
    $ended = json_decode($r['body'], true, 512, JSON_THROW_ON_ERROR);
    if (($ended['state'] ?? '') !== 'tracking_ended' || isset($ended['lat']) || isset($ended['lng'])) {
        throw new RuntimeException('Live GPS disclosure did not stop on verified arrival.');
    }
    $actualArrivalStmt = $pdo->prepare('SELECT ABS(TIMESTAMPDIFF(SECOND, arrival_verified_at, NOW())) <= 5 FROM bookings WHERE id=?');
    $actualArrivalStmt->execute([$travelTrackingBookingId]);
    if (!(bool)$actualArrivalStmt->fetchColumn()) {
        throw new RuntimeException('Arrival timestamp does not reflect the actual server arrival time.');
    }
    $duplicateNearArrival = requestTestApi(
        $baseUrl . '/api/booking.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['action' => 'mark_arrived', 'id' => $travelTrackingBookingId, 'csrf_token' => $csrfToken])
    );
    $arrivalHistoryCount = $pdo->prepare("SELECT COUNT(*) FROM booking_status_history WHERE booking_id=? AND to_status='arrived'");
    $arrivalHistoryCount->execute([$travelTrackingBookingId]);
    if ($duplicateNearArrival['status'] !== 302 || (int)$arrivalHistoryCount->fetchColumn() !== 1) {
        throw new RuntimeException('Repeated arrival submission created an additional status transition.');
    }
    echo "PASS: GPS updates only save location; GPS-verified arrival stores actual server time and duplicate requests do not create transitions.\n";

    session_id($sessionId);
    session_start();
    $_SESSION['user_id'] = $workerId;
    $_SESSION['user_role'] = 'worker';
    $_SESSION['csrf_token'] = $csrfToken;
    session_write_close();
    $ineligibleArrivalResponse = requestTestApi(
        $baseUrl . '/api/booking.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['action' => 'mark_arrived', 'id' => $pendingBookingId, 'csrf_token' => $csrfToken])
    );
    $bookingStatusStmt = $pdo->prepare('SELECT status FROM bookings WHERE id=?');
    $bookingStatusStmt->execute([$pendingBookingId]);
    if ($ineligibleArrivalResponse['status'] !== 302 || $bookingStatusStmt->fetchColumn() !== 'pending') {
        throw new RuntimeException('An ineligible pending booking was allowed to record arrival.');
    }
    echo "PASS: Ineligible booking status still blocks arrival.\n";
    $pdo->prepare('UPDATE users SET is_active=0 WHERE id=?')->execute([$workerId]);
    $inactiveArrivalResponse = requestTestApi(
        $baseUrl . '/api/booking.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['action' => 'mark_arrived', 'id' => $earlyArrivalBookingId, 'csrf_token' => $csrfToken])
    );
    $arrivalStateStmt->execute([$earlyArrivalBookingId]);
    $inactiveBookingState = $arrivalStateStmt->fetchColumn();
    $pdo->prepare('UPDATE users SET is_active=1 WHERE id=?')->execute([$workerId]);
    if ($inactiveArrivalResponse['status'] !== 401 || $inactiveBookingState !== 'accepted') {
        throw new RuntimeException('A deactivated worker was allowed to record arrival.');
    }
    session_id($sessionId);
    session_start();
    $_SESSION['user_id'] = $workerId;
    $_SESSION['user_role'] = 'worker';
    $_SESSION['csrf_token'] = $csrfToken;
    session_write_close();
    echo "PASS: Deactivated workers cannot record arrival.\n";
    // Each fixture represents an already authorized travel session. Activate one
    // at a time so timing and evidence are tested independently of active-job occupancy.
    $beginTravelFixture = static function (int $id) use ($pdo, $workerId): int {
        $sessionMs = (int)floor(microtime(true) * 1000);
        $pdo->prepare("UPDATE bookings SET travel_started_at=NOW(),travel_started_at_ms=?
            WHERE id=? AND worker_id=? AND status='accepted'")->execute([$sessionMs, $id, $workerId]);
        return $sessionMs;
    };
    $releaseTravelFixture = $pdo->prepare("UPDATE bookings SET status='completed',completed_at=NOW()
        WHERE id=? AND worker_id=? AND status IN ('accepted','arrived','in_progress')");
    foreach ([
        ['id' => $lateArrivalBookingId, 'label' => 'more than 30 minutes late'],
        ['id' => $earlyArrivalBookingId, 'label' => 'more than 3 hours early'],
    ] as $arrivalCase) {
        $arrivalTravelMs = $beginTravelFixture($arrivalCase['id']);
        $fix = requestTestApi($baseUrl . '/api/geofence.php', $sessionId, 'POST',
            ['Content-Type: application/json', 'Accept: application/json'],
            json_encode(['booking_id'=>$arrivalCase['id'], 'travel_started_at_ms'=>$arrivalTravelMs,
                'lat'=>10.6765, 'lng'=>122.9509, 'accuracy'=>10,
                'timestamp'=>(int)floor(microtime(true)*1000), 'csrf_token'=>$csrfToken], JSON_THROW_ON_ERROR));
        if ($fix['status'] !== 200) throw new RuntimeException('Authorized arrival test GPS fix was rejected.');

        $arrivalResponse = requestTestApi(
            $baseUrl . '/api/booking.php',
            $sessionId,
            'POST',
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['action' => 'mark_arrived', 'id' => $arrivalCase['id'], 'csrf_token' => $csrfToken])
        );
        $arrivalStateStmt->execute([$arrivalCase['id']]);
        if ($arrivalResponse['status'] !== 302 || $arrivalStateStmt->fetchColumn() !== 'arrived') {
            throw new RuntimeException('Arrival ' . $arrivalCase['label'] . ' was not accepted.');
        }
        $actualArrivalStmt->execute([$arrivalCase['id']]);
        if (!(bool)$actualArrivalStmt->fetchColumn()) {
            throw new RuntimeException('Arrival ' . $arrivalCase['label'] . ' did not record actual server time.');
        }
        echo 'PASS: Worker arrival ' . $arrivalCase['label'] . " is accepted and timestamped by the server.\n";
        if ($arrivalCase['id'] === $lateArrivalBookingId) $releaseTravelFixture->execute([$lateArrivalBookingId, $workerId]);
    }

    $startBeforeArrivalResponse = requestTestApi(
        $baseUrl . '/api/booking.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['action' => 'start', 'id' => $bookingId, 'csrf_token' => $csrfToken])
    );
    $bookingStatusStmt->execute([$bookingId]);
    if ($startBeforeArrivalResponse['status'] !== 302 || $bookingStatusStmt->fetchColumn() !== 'accepted') {
        throw new RuntimeException('An accepted booking without arrival confirmation was allowed to start service.');
    }
    $pendingStartResponse = requestTestApi(
        $baseUrl . '/api/booking.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['action' => 'start', 'id' => $pendingBookingId, 'csrf_token' => $csrfToken])
    );
    $bookingStatusStmt->execute([$pendingBookingId]);
    if ($pendingStartResponse['status'] !== 302 || $bookingStatusStmt->fetchColumn() !== 'pending') {
        throw new RuntimeException('A pending booking was allowed to start service.');
    }

    $earlyStartResponse = requestTestApi(
        $baseUrl . '/api/booking.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['action' => 'start', 'id' => $earlyArrivalBookingId, 'csrf_token' => $csrfToken])
    );
    $startStateStmt = $pdo->prepare('SELECT status, started_at FROM bookings WHERE id=?');
    $startStateStmt->execute([$earlyArrivalBookingId]);
    $earlyStartState = $startStateStmt->fetch(PDO::FETCH_ASSOC);
    if ($earlyStartResponse['status'] !== 302 || $earlyStartState['status'] !== 'in_progress' || empty($earlyStartState['started_at'])) {
        throw new RuntimeException('An arrived booking scheduled hours ahead could not start service.');
    }
    $actualStartStmt = $pdo->prepare('SELECT ABS(TIMESTAMPDIFF(SECOND, started_at, NOW())) <= 5 FROM bookings WHERE id=?');
    $actualStartStmt->execute([$earlyArrivalBookingId]);
    if (!(bool)$actualStartStmt->fetchColumn()) {
        throw new RuntimeException('Service start did not use the actual server timestamp.');
    }
    $startHistoryCountStmt = $pdo->prepare("SELECT COUNT(*) FROM booking_status_history WHERE booking_id=? AND to_status='in_progress'");
    $startHistoryCountStmt->execute([$earlyArrivalBookingId]);
    $startHistoryCountBeforeDuplicate = (int)$startHistoryCountStmt->fetchColumn();
    $duplicateStartResponse = requestTestApi(
        $baseUrl . '/api/booking.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['action' => 'start', 'id' => $earlyArrivalBookingId, 'csrf_token' => $csrfToken])
    );
    $startStateStmt->execute([$earlyArrivalBookingId]);
    $earlyStartAfterDuplicate = $startStateStmt->fetch(PDO::FETCH_ASSOC);
    $startHistoryCountStmt->execute([$earlyArrivalBookingId]);
    if ($duplicateStartResponse['status'] !== 302
        || $earlyStartAfterDuplicate['started_at'] !== $earlyStartState['started_at']
        || (int)$startHistoryCountStmt->fetchColumn() !== $startHistoryCountBeforeDuplicate) {
        throw new RuntimeException('A repeated start reset started_at or created a duplicate status transition.');
    }
    echo "PASS: An arrived booking scheduled hours ahead starts at server time; pre-arrival/pending starts and duplicate transitions are blocked.\n";

    session_id($sessionId);
    session_start();
    $_SESSION['user_id'] = $otherWorkerId;
    $_SESSION['user_role'] = 'worker';
    $_SESSION['csrf_token'] = $csrfToken;
    session_write_close();
    $unauthorizedStartResponse = requestTestApi(
        $baseUrl . '/api/booking.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['action' => 'start', 'id' => $earlyArrivalBookingId, 'csrf_token' => $csrfToken])
    );
    $startStateStmt->execute([$earlyArrivalBookingId]);
    if ($unauthorizedStartResponse['status'] !== 302 || $startStateStmt->fetch(PDO::FETCH_ASSOC)['status'] !== 'in_progress') {
        throw new RuntimeException('An unassigned worker changed a started booking.');
    }
    session_id($sessionId);
    session_start();
    $_SESSION['user_id'] = $workerId;
    $_SESSION['user_role'] = 'worker';
    $_SESSION['csrf_token'] = $csrfToken;
    session_write_close();
    echo "PASS: An unassigned worker cannot start service on another worker's booking.\n";

    $releaseTravelFixture->execute([$earlyArrivalBookingId, $workerId]);
    $beginTravelFixture($manualLateArrivalBookingId);
    $manualRequestResponse = requestTestApi(
        $baseUrl . '/api/booking.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'action' => 'request_manual_arrival',
            'id' => $manualLateArrivalBookingId,
            'reason' => 'Worker has arrived but GPS is unavailable.',
            'gps_failure_details' => 'The device could not obtain a location fix.',
            'csrf_token' => $csrfToken,
        ])
    );
    $pendingManualStmt = $pdo->prepare("SELECT id, status FROM booking_arrival_requests WHERE booking_id=? AND status='pending'");
    $pendingManualStmt->execute([$manualLateArrivalBookingId]);
    $manualRequest = $pendingManualStmt->fetch(PDO::FETCH_ASSOC);
    $arrivalStateStmt->execute([$manualLateArrivalBookingId]);
    if ($manualRequestResponse['status'] !== 302 || !$manualRequest
        || $arrivalStateStmt->fetchColumn() !== 'accepted') {
        throw new RuntimeException('Late manual arrival request was rejected or prematurely changed booking state.');
    }
    echo "PASS: Late manual-arrival request remains pending and does not mark the booking arrived by itself.\n";

    session_id($sessionId);
    session_start();
    $_SESSION['user_id'] = $customerId;
    $_SESSION['user_role'] = 'customer';
    $_SESSION['csrf_token'] = $csrfToken;
    session_write_close();
    $manualApprovalResponse = requestTestApi(
        $baseUrl . '/api/booking.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'action' => 'approve_manual_arrival',
            'id' => $manualLateArrivalBookingId,
            'request_id' => $manualRequest['id'],
            'csrf_token' => $csrfToken,
        ])
    );
    $arrivalStateStmt->execute([$manualLateArrivalBookingId]);
    if ($manualApprovalResponse['status'] !== 302 || $arrivalStateStmt->fetchColumn() !== 'arrived') {
        throw new RuntimeException('Customer approval of a late manual-arrival request did not mark the booking arrived.');
    }
    $actualArrivalStmt->execute([$manualLateArrivalBookingId]);
    if (!(bool)$actualArrivalStmt->fetchColumn()) {
        throw new RuntimeException('Customer-approved arrival did not record actual server time.');
    }
    $duplicateManualApproval = requestTestApi(
        $baseUrl . '/api/booking.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'action' => 'approve_manual_arrival',
            'id' => $manualLateArrivalBookingId,
            'request_id' => $manualRequest['id'],
            'csrf_token' => $csrfToken,
        ])
    );
    $arrivalHistoryCount->execute([$manualLateArrivalBookingId]);
    if ($duplicateManualApproval['status'] !== 302 || (int)$arrivalHistoryCount->fetchColumn() !== 1) {
        throw new RuntimeException('Repeated manual-arrival approval created a duplicate transition.');
    }
    echo "PASS: Late manual arrival requires customer approval, stores actual server time, and cannot be approved twice.\n";

    session_id($sessionId);
    session_start();
    $_SESSION['user_id'] = $workerId;
    $_SESSION['user_role'] = 'worker';
    $_SESSION['csrf_token'] = $csrfToken;
    session_write_close();
    $startAfterManualApproval = requestTestApi(
        $baseUrl . '/api/booking.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'action' => 'start',
            'id' => $manualLateArrivalBookingId,
            'csrf_token' => $csrfToken,
        ])
    );
    $startStateStmt->execute([$manualLateArrivalBookingId]);
    $manualApprovalStartState = $startStateStmt->fetch(PDO::FETCH_ASSOC);
    if ($startAfterManualApproval['status'] !== 302
        || $manualApprovalStartState['status'] !== 'in_progress'
        || empty($manualApprovalStartState['started_at'])) {
        throw new RuntimeException('The assigned worker could not start service after customer-approved manual arrival.');
    }
    echo "PASS: Customer-approved manual arrival qualifies for an explicit start-service transition.\n";

    $releaseTravelFixture->execute([$manualLateArrivalBookingId, $workerId]);
    $beginTravelFixture($manualEarlyAdminArrivalBookingId);
    $adminManualRequestResponse = requestTestApi(
        $baseUrl . '/api/booking.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'action' => 'request_manual_arrival',
            'id' => $manualEarlyAdminArrivalBookingId,
            'reason' => 'Worker has arrived but GPS is unavailable.',
            'gps_failure_details' => 'The device could not obtain a location fix.',
            'csrf_token' => $csrfToken,
        ])
    );
    $pendingManualStmt->execute([$manualEarlyAdminArrivalBookingId]);
    $adminManualRequest = $pendingManualStmt->fetch(PDO::FETCH_ASSOC);
    if ($adminManualRequestResponse['status'] !== 302 || !$adminManualRequest) {
        throw new RuntimeException('Early manual-arrival request for administrator review was rejected.');
    }
    session_id($sessionId);
    session_start();
    $_SESSION['user_id'] = $adminId;
    $_SESSION['user_role'] = 'admin';
    $_SESSION['csrf_token'] = $csrfToken;
    session_write_close();
    $adminManualApproval = requestTestApi(
        $baseUrl . '/api/booking.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'action' => 'approve_manual_arrival',
            'id' => $manualEarlyAdminArrivalBookingId,
            'request_id' => $adminManualRequest['id'],
            'resolution_reason' => 'Customer could not respond to the arrival request.',
            'independent_evidence' => 'Administrator reviewed independent service evidence.',
            'csrf_token' => $csrfToken,
        ])
    );
    $arrivalStateStmt->execute([$manualEarlyAdminArrivalBookingId]);
    if ($adminManualApproval['status'] !== 302 || $arrivalStateStmt->fetchColumn() !== 'accepted') {
        throw new RuntimeException('Administrator must not confirm a manual-arrival request.');
    }
    echo "PASS: Administrator cannot confirm manual arrival.\n";
    $releaseTravelFixture->execute([$manualEarlyAdminArrivalBookingId, $workerId]);

    session_id($sessionId);
    session_start();
    $_SESSION['user_id'] = $customerId;
    $_SESSION['user_role'] = 'customer';
    $_SESSION['csrf_token'] = $csrfToken;
    session_write_close();
    $guestCheck = requestTestApi($baseUrl . '/admin/dashboard.php', null, 'GET', ['Accept: text/html']);
    if ($guestCheck['status'] !== 302 || !str_contains($guestCheck['headers']['location'] ?? '', 'login.php')) {
        throw new RuntimeException('Guest access to the admin dashboard was not redirected to login.');
    }

    $customerCheck = requestTestApi($baseUrl . '/admin/dashboard.php', $sessionId, 'GET', ['Accept: text/html']);
    if ($customerCheck['status'] !== 302
        || !str_contains($customerCheck['headers']['location'] ?? '', 'customer/dashboard.php')) {
        throw new RuntimeException('Customer access to the admin dashboard was not denied.');
    }
    echo "PASS: Guest and customer requests cannot open the admin dashboard page.\n";

    $customerProfile = requestTestApi(
        $baseUrl . '/customer/profile.php',
        $sessionId,
        'GET',
        ['Accept: text/html']
    );
    $customerDeletionPost = requestTestApi(
        $baseUrl . '/customer/profile.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'action' => 'request_account_deletion',
            'csrf_token' => $csrfToken,
        ])
    );
    $customerDeletionStmt = $pdo->prepare("
        SELECT id FROM account_deletion_requests
        WHERE user_id=? AND status='pending'
        ORDER BY id DESC LIMIT 1
    ");
    $customerDeletionStmt->execute([$customerId]);
    $customerDeletionId = (int)$customerDeletionStmt->fetchColumn();
    if ($customerProfile['status'] !== 200
        || !str_contains($customerProfile['body'], 'value="request_account_deletion"')
        || stripos($customerProfile['body'], 'Request account deletion') === false
        || $customerDeletionPost['status'] !== 302
        || $customerDeletionId <= 0) {
        throw new RuntimeException('Customer profile did not render or submit the account deletion request.');
    }
    $adminDeletionNotice = $pdo->prepare("
        SELECT COUNT(*) FROM notifications
        WHERE user_id=? AND dedupe_key=?
    ");
    $adminDeletionNotice->execute([
        $adminId,
        'account-deletion-request:' . $customerDeletionId . ':admin:' . $adminId,
    ]);
    if ((int)$adminDeletionNotice->fetchColumn() !== 1) {
        throw new RuntimeException('Customer deletion request did not notify the administrator.');
    }
    echo "PASS: Customer profile request button submits with CSRF and creates an admin notification.\n";

    session_id($sessionId);
    session_start();
    $_SESSION['user_id'] = $workerId;
    $_SESSION['user_role'] = 'worker';
    $_SESSION['csrf_token'] = $csrfToken;
    session_write_close();

    $workerProfilePage = requestTestApi(
        $baseUrl . '/worker/profile.php',
        $sessionId,
        'GET',
        ['Accept: text/html']
    );
    $workerDeletionPost = requestTestApi(
        $baseUrl . '/worker/profile.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'action' => 'request_account_deletion',
            'csrf_token' => $csrfToken,
        ])
    );
    $workerDeletionStmt = $pdo->prepare("
        SELECT id FROM account_deletion_requests
        WHERE user_id=? AND status='pending'
        ORDER BY id DESC LIMIT 1
    ");
    $workerDeletionStmt->execute([$workerId]);
    $workerDeletionId = (int)$workerDeletionStmt->fetchColumn();
    if ($workerProfilePage['status'] !== 200
        || !str_contains($workerProfilePage['body'], 'value="request_account_deletion"')
        || stripos($workerProfilePage['body'], 'Request account deletion') === false
        || $workerDeletionPost['status'] !== 302
        || $workerDeletionId <= 0) {
        throw new RuntimeException('Worker profile did not render or submit the account deletion request.');
    }
    $adminDeletionNotice->execute([
        $adminId,
        'account-deletion-request:' . $workerDeletionId . ':admin:' . $adminId,
    ]);
    if ((int)$adminDeletionNotice->fetchColumn() !== 1) {
        throw new RuntimeException('Worker deletion request did not notify the administrator.');
    }
    echo "PASS: Worker profile request button submits with CSRF and creates an admin notification.\n";

    $calendarSave = requestTestApi(
        $baseUrl . '/worker/calendar.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'action' => 'save_schedule',
            'schedule_note' => 'Synthetic availability note: weekdays after 5 PM.',
            'csrf_token' => $csrfToken,
        ])
    );
    $profileFieldsStmt = $pdo->prepare('SELECT bio,availability_note FROM worker_profiles WHERE id=?');
    $profileFieldsStmt->execute([$workerProfileId]);
    $profileFields = $profileFieldsStmt->fetch(PDO::FETCH_ASSOC);
    $publicProfile = requestTestApi(
        $baseUrl . '/customer/worker_profile.php?id=' . $workerId,
        $sessionId,
        'GET',
        ['Accept: text/html']
    );
    if ($calendarSave['status'] !== 302
        || ($calendarSave['headers']['location'] ?? '') !== BASE_URL . '/worker/calendar.php'
        || $profileFields['bio'] !== 'Synthetic public biography'
        || $profileFields['availability_note'] !== 'Synthetic availability note: weekdays after 5 PM.'
        || !str_contains($publicProfile['body'], 'Synthetic public biography')
        || !str_contains($publicProfile['body'], 'Synthetic availability note: weekdays after 5 PM.')) {
        throw new RuntimeException('Schedule note regression failed: calendar HTTP ' . $calendarSave['status']
            . ', profile HTTP ' . $publicProfile['status']
            . ', bio=' . var_export($profileFields['bio'], true)
            . ', note=' . var_export($profileFields['availability_note'], true)
            . ', profile bio rendered=' . (str_contains($publicProfile['body'], 'Synthetic public biography') ? 'yes' : 'no')
            . ', note rendered=' . (str_contains($publicProfile['body'], 'Synthetic availability note: weekdays after 5 PM.') ? 'yes' : 'no'));
    }
    echo "PASS: Fresh availability_note is empty; Calendar saves it separately and the public profile shows it without overwriting bio.\n";

    $pendingCancel = requestTestApi(
        $baseUrl . '/api/booking.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'action' => 'cancel',
            'id' => $pendingBookingId,
            'csrf_token' => $csrfToken,
            'reason' => 'Pending worker cancellation must be refused.',
        ])
    );
    $pendingStatus = $pdo->prepare('SELECT status, cancelled_by FROM bookings WHERE id = ?');
    $pendingStatus->execute([$pendingBookingId]);
    $pending = $pendingStatus->fetch(PDO::FETCH_ASSOC);
    if ($pendingCancel['status'] !== 302 || $pending['status'] !== 'pending' || $pending['cancelled_by'] !== null) {
        throw new RuntimeException('Worker cancellation of a pending booking was not refused.');
    }
    echo "PASS: Worker cancellation of a pending booking is refused.\n";

    $missingCsrf = requestTestApi(
        $baseUrl . '/api/booking.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'action' => 'cancel',
            'id' => $bookingId,
            'reason' => 'A missing CSRF token must be rejected.',
        ])
    );
    $bookingStatusStmt = $pdo->prepare('SELECT status FROM bookings WHERE id=?');
    $bookingStatusStmt->execute([$bookingId]);
    if ($missingCsrf['status'] !== 403 || $bookingStatusStmt->fetchColumn() !== 'accepted') {
        throw new RuntimeException('Worker cancellation without a CSRF token was not refused.');
    }
    echo "PASS: Worker cancellation without CSRF is refused.\n";

    session_id($sessionId);
    session_start();
    $_SESSION['user_id'] = $otherWorkerId;
    $_SESSION['user_role'] = 'worker';
    session_write_close();
    $foreignCancel = requestTestApi(
        $baseUrl . '/api/booking.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'action' => 'cancel',
            'id' => $bookingId,
            'csrf_token' => $csrfToken,
            'reason' => 'A different worker must not cancel this booking.',
        ])
    );
    $bookingStatusStmt->execute([$bookingId]);
    if ($foreignCancel['status'] !== 302 || $bookingStatusStmt->fetchColumn() !== 'accepted') {
        throw new RuntimeException('Another worker was able to cancel a booking they do not own.');
    }
    echo "PASS: Another worker cannot cancel someone else’s booking.\n";

    $pdo->prepare('UPDATE bookings SET scheduled_at=DATE_ADD(NOW(), INTERVAL 1 HOUR) WHERE id=?')->execute([$bookingId]);

    session_id($sessionId);
    session_start();
    $_SESSION['user_id'] = $customerId;
    $_SESSION['user_role'] = 'customer';
    session_write_close();

    $chatSend = requestTestApi(
        $baseUrl . '/api/chat.php?action=send&booking_id=' . $bookingId,
        $sessionId,
        'POST',
        ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrfToken],
        json_encode(['message'=>'Synthetic installer chat message','request_id'=>bin2hex(random_bytes(16)),'csrf_token'=>$csrfToken], JSON_THROW_ON_ERROR)
    );
    $chatSendData = json_decode($chatSend['body'], true, 512, JSON_THROW_ON_ERROR);
    if ($chatSend['status'] !== 200 || empty($chatSendData['success'])) {
        throw new RuntimeException('Chat send handler did not accept the synthetic message.');
    }

    $chatFetch = requestTestApi(
        $baseUrl . '/api/chat.php?action=fetch&booking_id=' . $bookingId,
        $sessionId,
        'GET',
        ['Accept: application/json']
    );
    $chatFetchData = json_decode($chatFetch['body'], true, 512, JSON_THROW_ON_ERROR);
    if ($chatFetch['status'] !== 200 || ($chatFetchData['messages'][0]['message'] ?? '') !== 'Synthetic installer chat message') {
        throw new RuntimeException('Chat fetch handler did not return the synthetic message.');
    }
    echo "PASS: Chat send and fetch handlers ran against the installed schema.\n";

    $complaintBody = http_build_query([
        'csrf_token' => $csrfToken,
        'booking_id' => $bookingId,
        'complaint_type' => 'other',
        'subject' => 'Synthetic installer complaint',
        'description' => 'Synthetic complaint flow test for the isolated installer database.',
    ]);
    $complaint = requestTestApi(
        $baseUrl . '/api/complaints.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        $complaintBody
    );
    $complaintData = json_decode($complaint['body'], true, 512, JSON_THROW_ON_ERROR);
    if ($complaint['status'] !== 200 || empty($complaintData['success'])) {
        throw new RuntimeException('Complaint submission handler did not accept the synthetic complaint.');
    }

    $complaintStmt = $pdo->prepare('SELECT status FROM complaints WHERE id = ? AND booking_id = ?');
    $complaintStmt->execute([(int)$complaintData['complaint_id'], $bookingId]);
    if ($complaintStmt->fetchColumn() !== 'open') {
        throw new RuntimeException('Complaint was not persisted with its initial open status.');
    }
    $notificationStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM notifications WHERE user_id = ? AND title = ?'
    );
    $notificationStmt->execute([$workerId, 'Dispute Report Filed on Booking #' . $bookingId]);
    if ((int)$notificationStmt->fetchColumn() !== 1) {
        throw new RuntimeException('Complaint notification was not persisted for the respondent.');
    }
    $bookingStatusStmt = $pdo->prepare('SELECT status FROM bookings WHERE id = ?');
    $bookingStatusStmt->execute([$bookingId]);
    if ($bookingStatusStmt->fetchColumn() !== 'accepted') {
        throw new RuntimeException('Complaint filing unexpectedly changed the booking status.');
    }
    echo "PASS: Complaint flow persisted an open allegation and notification without changing booking status.\n";

    $approvedArrivalAttempt = requestTestApi(
        $baseUrl . '/api/complaints.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query([
            'csrf_token' => $csrfToken,
            'booking_id' => $approvedArrivalBookingId,
            'complaint_type' => 'worker_no_show',
            'subject' => 'Worker did not arrive',
            'description' => 'Synthetic attempt against an approved arrival record.',
        ])
    );
    $approvedArrivalData = json_decode($approvedArrivalAttempt['body'], true, 512, JSON_THROW_ON_ERROR);
    $approvedStatus = $pdo->prepare('SELECT status FROM bookings WHERE id=?');
    $approvedStatus->execute([$approvedArrivalBookingId]);
    if ($approvedArrivalAttempt['status'] !== 422 || $approvedStatus->fetchColumn() !== 'accepted') {
        throw new RuntimeException('Approved arrival evidence did not block a worker no-show complaint.');
    }

    $pendingArrivalAttempt = requestTestApi(
        $baseUrl . '/api/complaints.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query([
            'csrf_token' => $csrfToken,
            'booking_id' => $pendingArrivalBookingId,
            'complaint_type' => 'worker_no_show',
            'subject' => 'Worker did not arrive',
            'description' => 'Synthetic report should wait for the pending arrival request.',
        ])
    );
    $pendingArrivalStatus = $pdo->prepare('SELECT status FROM bookings WHERE id=?');
    $pendingArrivalStatus->execute([$pendingArrivalBookingId]);
    if ($pendingArrivalAttempt['status'] !== 422 || $pendingArrivalStatus->fetchColumn() !== 'accepted') {
        throw new RuntimeException('A pending manual-arrival request did not block worker no-show filing.');
    }
    echo "PASS: Pending manual-arrival request blocks a worker no-show complaint.\n";

    $fixtureFixMs = $beginTravelFixture($recentLocationBookingId);
    $pdo->prepare("
        INSERT INTO worker_locations (worker_id,booking_id,lat,lng,accuracy_m,fix_timestamp_ms,updated_at)
        VALUES (?,?,?,?,10,?,NOW())
        ON DUPLICATE KEY UPDATE booking_id=VALUES(booking_id),lat=VALUES(lat),lng=VALUES(lng),accuracy_m=VALUES(accuracy_m),
            fix_timestamp_ms=VALUES(fix_timestamp_ms),updated_at=NOW()
    ")->execute([$workerId, $recentLocationBookingId, 10.67650000, 122.95090000, $fixtureFixMs]);
    $recentLocationAttempt = requestTestApi(
        $baseUrl . '/api/complaints.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query([
            'csrf_token' => $csrfToken,
            'booking_id' => $recentLocationBookingId,
            'complaint_type' => 'worker_no_show',
            'subject' => 'Worker did not arrive',
            'description' => 'Synthetic report should be blocked by recent nearby GPS activity.',
        ])
    );
    $recentLocationStatus = $pdo->prepare('SELECT status FROM bookings WHERE id=?');
    $recentLocationStatus->execute([$recentLocationBookingId]);
    if ($recentLocationAttempt['status'] !== 422 || $recentLocationStatus->fetchColumn() !== 'accepted') {
        throw new RuntimeException('Recent worker location near the booking did not block worker no-show filing.');
    }
    echo "PASS: Accurate booking-specific worker location within 100 m and the last 15 minutes blocks worker no-show filing.\n";
    $releaseTravelFixture->execute([$recentLocationBookingId, $workerId]);
    $pdo->prepare('DELETE FROM worker_locations WHERE worker_id=?')->execute([$workerId]);

    $noShowDescription = 'Worker did not arrive and did not contact me.';
    $noShowResponse = requestTestApi(
        $baseUrl . '/api/complaints.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query([
            'csrf_token' => $csrfToken,
            'booking_id' => $noShowBookingId,
            'complaint_type' => 'worker_no_show',
            'subject' => 'Worker did not arrive',
            'description' => $noShowDescription,
        ])
    );
    $noShowData = json_decode($noShowResponse['body'], true, 512, JSON_THROW_ON_ERROR);
    if ($noShowResponse['status'] !== 200 || empty($noShowData['success'])) {
        throw new RuntimeException('Eligible worker no-show complaint was not accepted: ' . ($noShowData['error'] ?? 'unknown error'));
    }
    $noShowComplaintId = (int)$noShowData['complaint_id'];
    $noShowState = $pdo->prepare('SELECT status, cancelled_by FROM bookings WHERE id=?');
    $noShowState->execute([$noShowBookingId]);
    $noShowBooking = $noShowState->fetch(PDO::FETCH_ASSOC);
    $noShowComplaintStmt = $pdo->prepare('SELECT complaint_type, status FROM complaints WHERE id=? AND booking_id=?');
    $noShowComplaintStmt->execute([$noShowComplaintId, $noShowBookingId]);
    $noShowComplaint = $noShowComplaintStmt->fetch(PDO::FETCH_ASSOC);
    $noShowHistoryStmt = $pdo->prepare('SELECT actor_role, reason FROM booking_status_history WHERE booking_id=? AND to_status=?');
    $noShowHistoryStmt->execute([$noShowBookingId, 'cancelled']);
    $noShowHistory = $noShowHistoryStmt->fetch(PDO::FETCH_ASSOC);
    if ($noShowBooking['status'] !== 'cancelled' || $noShowBooking['cancelled_by'] !== 'customer'
        || $noShowComplaint['complaint_type'] !== 'worker_no_show' || $noShowComplaint['status'] !== 'open'
        || $noShowHistory['actor_role'] !== 'customer' || !str_contains($noShowHistory['reason'], $noShowDescription)) {
        throw new RuntimeException('Worker no-show report did not atomically preserve allegation, cancellation, and reason.');
    }
    $noShowRebookNotification = $pdo->prepare('SELECT message FROM notifications WHERE user_id=? AND title=?');
    $noShowRebookNotification->execute([$customerId, 'Booking Cancelled After No-Show Report']);
    $noShowRebookMessage = (string)$noShowRebookNotification->fetchColumn();
    $expectedRebookTarget = BASE_URL . '/customer/book.php?category=' . $categoryId;
    if (!str_contains($noShowRebookMessage, $expectedRebookTarget)
        || !str_contains($noShowRebookMessage, 'allegation, not an upheld outcome')) {
        throw new RuntimeException('No-show customer notification lacks the rebook target or allegation clarification.');
    }
    $workerNoShowNotification = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=? AND title=?');
    $workerNoShowNotification->execute([$workerId, 'Worker No-Show Complaint Filed']);
    if ((int)$workerNoShowNotification->fetchColumn() !== 1) {
        throw new RuntimeException('The accused worker was not notified of the no-show complaint.');
    }
    $duplicateNoShow = requestTestApi(
        $baseUrl . '/api/complaints.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query([
            'csrf_token' => $csrfToken,
            'booking_id' => $noShowBookingId,
            'complaint_type' => 'worker_no_show',
            'subject' => 'Duplicate report attempt',
            'description' => 'This second report should be rejected.',
        ])
    );
    if ($duplicateNoShow['status'] !== 409) {
        throw new RuntimeException('Duplicate worker no-show complaint was not rejected.');
    }
    echo "PASS: Worker no-show requires no approved arrival, cancels with reason, allows one allegation, and includes rebook target {$expectedRebookTarget}.\n";

    session_id($sessionId);
    session_start();
    $_SESSION['user_id'] = $workerId;
    $_SESSION['user_role'] = 'worker';
    $_SESSION['csrf_token'] = $csrfToken;
    session_write_close();
    $workerReplyText = 'I was at the customer address but could not reach them; please review my arrival timeline.';
    $workerReply = requestTestApi(
        $baseUrl . '/api/complaints.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query([
            'csrf_token' => $csrfToken,
            'action' => 'reply',
            'complaint_id' => $noShowComplaintId,
            'reply' => $workerReplyText,
        ])
    );
    $workerReplyData = json_decode($workerReply['body'], true, 512, JSON_THROW_ON_ERROR);
    $workerReplyDuplicate = requestTestApi(
        $baseUrl . '/api/complaints.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query([
            'csrf_token' => $csrfToken,
            'action' => 'reply',
            'complaint_id' => $noShowComplaintId,
            'reply' => 'This overwrite must be rejected.',
        ])
    );
    $savedReplyStmt = $pdo->prepare('SELECT respondent_reply FROM complaints WHERE id=?');
    $savedReplyStmt->execute([$noShowComplaintId]);
    if ($workerReply['status'] !== 200 || empty($workerReplyData['success'])
        || $workerReplyDuplicate['status'] !== 409
        || $savedReplyStmt->fetchColumn() !== $workerReplyText) {
        throw new RuntimeException('Accused worker reply was not accepted exactly once.');
    }
    $workerReportPage = requestTestApi($baseUrl . '/worker/reports.php', $sessionId, 'GET', ['Accept: text/html']);
    if (!str_contains($workerReportPage['body'], $workerReplyText)) {
        throw new RuntimeException('Worker reports page did not show the submitted statement.');
    }
    session_id($sessionId);
    session_start();
    $_SESSION['user_id'] = $adminId;
    $_SESSION['user_role'] = 'admin';
    session_write_close();
    $adminComplaintView = requestTestApi(
        $baseUrl . '/admin/complaints.php?tab=complaints&edit=' . $noShowComplaintId,
        $sessionId,
        'GET',
        ['Accept: text/html']
    );
    if ($adminComplaintView['status'] !== 200 || !str_contains($adminComplaintView['body'], 'Respondent Statement:')
        || !str_contains($adminComplaintView['body'], $workerReplyText)) {
        throw new RuntimeException('Admin complaint view did not display the worker reply before adjudication.');
    }
    echo "PASS: Accused worker receives a complaint notification, can submit one reply, and admin sees it before deciding.\n";

    session_id($sessionId);
    session_start();
    $_SESSION['user_id'] = $adminId;
    $_SESSION['user_role'] = 'admin';
    session_write_close();
    $upholdResponse = requestTestApi(
        $baseUrl . '/admin/complaints.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'csrf_token' => $csrfToken,
            'action' => 'update_status',
            'complaint_id' => $noShowComplaintId,
            'status' => 'upheld',
            'admin_notes' => 'Synthetic test adjudication; report upheld.',
        ])
    );
    if ($upholdResponse['status'] !== 302) {
        throw new RuntimeException('Admin could not adjudicate the worker no-show complaint.');
    }
    $restrictionStmt = $pdo->prepare('SELECT booking_restricted_until FROM users WHERE id=?');
    $restrictionStmt->execute([$workerId]);
    if ($restrictionStmt->fetchColumn() !== null) {
        throw new RuntimeException('Upheld worker no-show complaint automatically restricted the worker.');
    }
    $upheldCountStmt = $pdo->prepare("
        SELECT COUNT(*) FROM complaints
        WHERE against_id=? AND complaint_type='worker_no_show' AND status='upheld'
    ");
    $upheldCountStmt->execute([$workerId]);
    if ((int)$upheldCountStmt->fetchColumn() !== 1) {
        throw new RuntimeException('Upheld worker no-show was not available to the worker no-show report count.');
    }
    echo "PASS: Upheld worker no-show counts as a worker record and creates no automatic restriction.\n";

    session_id($sessionId);
    session_start();
    $_SESSION['user_id'] = $workerId;
    $_SESSION['user_role'] = 'worker';
    $_SESSION['csrf_token'] = $csrfToken;
    session_write_close();

    $pdo->prepare('UPDATE users SET is_verified = 0, email_verified_at = NULL WHERE id = ?')->execute([$workerId]);
    $unverifiedCancel = requestTestApi(
        $baseUrl . '/api/booking.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'action' => 'cancel',
            'id' => $bookingId,
            'csrf_token' => $csrfToken,
            'reason' => 'This unverified cancellation must be blocked.',
        ])
    );
    $bookingStatusStmt->execute([$bookingId]);
    if ($unverifiedCancel['status'] !== 403 || $bookingStatusStmt->fetchColumn() !== 'accepted') {
        throw new RuntimeException('Unverified worker was allowed to cancel an accepted booking.');
    }
    $pdo->prepare('UPDATE users SET is_verified = 1, email_verified_at = NOW() WHERE id = ?')->execute([$workerId]);

    // Revocation invalidates the old login. Resume as a freshly verified worker.
    $sessionId = bin2hex(random_bytes(16));
    session_id($sessionId);
    session_start();
    $_SESSION = ['user_id' => $workerId, 'user_role' => 'worker', 'csrf_token' => $csrfToken];
    session_write_close();

    $missingReason = requestTestApi(
        $baseUrl . '/api/booking.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['action' => 'cancel', 'id' => $bookingId, 'csrf_token' => $csrfToken])
    );
    $bookingStatusStmt->execute([$bookingId]);
    if ($bookingStatusStmt->fetchColumn() !== 'accepted') {
        throw new RuntimeException('Worker cancellation without a reason changed the booking.');
    }

    $cancelReason = 'A <img src=x onerror=alert(1)> family emergency prevents me from attending.';
    $workerCancel = requestTestApi(
        $baseUrl . '/api/booking.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'action' => 'cancel',
            'id' => $bookingId,
            'csrf_token' => $csrfToken,
            'reason' => $cancelReason,
        ])
    );
    $cancelledStmt = $pdo->prepare('SELECT status, cancelled_by FROM bookings WHERE id = ?');
    $cancelledStmt->execute([$bookingId]);
    $cancelled = $cancelledStmt->fetch(PDO::FETCH_ASSOC);
    $historyStmt = $pdo->prepare('SELECT actor_role, reason FROM booking_status_history WHERE booking_id = ? AND to_status = ?');
    $historyStmt->execute([$bookingId, 'cancelled']);
    $history = $historyStmt->fetch(PDO::FETCH_ASSOC);
    if ($workerCancel['status'] !== 302 || $cancelled['status'] !== 'cancelled' || $cancelled['cancelled_by'] !== 'worker'
        || $history['actor_role'] !== 'worker'
        || !str_contains($history['reason'], 'Late cancellation (within 2 hours of scheduled time)')
        || !str_contains($history['reason'], $cancelReason)) {
        throw new RuntimeException('Worker cancellation did not atomically store the late-cancel flag, actor, and reason history.');
    }
    $rebookNotification = $pdo->prepare('SELECT message FROM notifications WHERE user_id = ? AND title = ?');
    $rebookNotification->execute([$customerId, 'Booking Cancelled']);
    $cancelNotificationMessage = (string)$rebookNotification->fetchColumn();
    if (!str_contains($cancelNotificationMessage, 'rebook with another available worker')
        || !str_contains($cancelNotificationMessage, 'late cancellation within two hours')
        || !str_contains($cancelNotificationMessage, $cancelReason)
        || !str_contains($cancelNotificationMessage, $expectedRebookTarget)) {
        throw new RuntimeException('Worker cancellation did not mention the late-cancel flag and prompt the customer to rebook.');
    }
    $historyView = requestTestApi($baseUrl . '/customer/history.php',$access['customer'][0],'GET',['Accept: text/html']);
    $encodedReason = htmlspecialchars($cancelReason, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if ($historyView['status'] !== 200 || !str_contains($historyView['body'], $encodedReason)
        || str_contains($historyView['body'], $cancelReason)) {
        throw new RuntimeException('Cancellation reason was not escaped in rendered Booking History.');
    }
    $escapedReason = htmlspecialchars($history['reason'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if (str_contains($escapedReason, '<img') || !str_contains($escapedReason, '&lt;img')) {
        throw new RuntimeException('Cancellation reason did not HTML-escape in booking history.');
    }
    echo "PASS: Late cancellation is flagged in history and notification; reason is escaped in customer views; rebook target {$expectedRebookTarget}.\n";
    $workerCancelledCount = $pdo->prepare("
        SELECT COUNT(*) FROM bookings
        WHERE worker_id = ? AND status = 'cancelled' AND cancelled_by = 'worker'
    ");
    $workerCancelledCount->execute([$workerId]);
    if ((int)$workerCancelledCount->fetchColumn() !== 1) {
        throw new RuntimeException('Worker-caused cancellation was not available to the worker report metric.');
    }
    echo "PASS: Worker cancellation requires a reason, records actor/history, and prompts customer to rebook.\n";

    $pdo->prepare("
        INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, address, status)
        VALUES (?, ?, ?, NOW(), 'Synthetic arrived booking address', 'arrived')
    ")->execute([$customerId, $workerId, $categoryId]);
    $arrivedBookingId = (int)$pdo->lastInsertId();
    $arrivedCancel = requestTestApi(
        $baseUrl . '/api/booking.php',
        $sessionId,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'action' => 'cancel',
            'id' => $arrivedBookingId,
            'csrf_token' => $csrfToken,
            'reason' => 'Attempt to cancel after arrival.',
        ])
    );
    $arrivedStatus = $pdo->prepare('SELECT status, cancelled_by FROM bookings WHERE id = ?');
    $arrivedStatus->execute([$arrivedBookingId]);
    $arrived = $arrivedStatus->fetch(PDO::FETCH_ASSOC);
    if ($arrivedCancel['status'] !== 302 || $arrived['status'] !== 'arrived' || $arrived['cancelled_by'] !== null) {
        throw new RuntimeException('Worker cancellation was not rejected after arrival.');
    }
    echo "PASS: Server rejects worker cancellation after arrival.\n";
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    if (is_resource($serverLog)) {
        fclose($serverLog);
    }
    if ($bookingId > 0) {
        $bookingIds = array_values(array_filter([$bookingId, $pendingBookingId, $noShowBookingId, $approvedArrivalBookingId, $pendingArrivalBookingId, $recentLocationBookingId, $travelTrackingBookingId, $earlyArrivalBookingId, $lateArrivalBookingId, $manualLateArrivalBookingId, $manualEarlyAdminArrivalBookingId]));
        $placeholders = implode(',', array_fill(0, count($bookingIds), '?'));
        $pdo->prepare("DELETE FROM complaints WHERE booking_id IN ($placeholders)")->execute($bookingIds);
        $pdo->prepare("DELETE FROM messages WHERE booking_id IN ($placeholders)")->execute($bookingIds);
        $pdo->prepare("DELETE FROM booking_arrival_requests WHERE booking_id IN ($placeholders)")->execute($bookingIds);
        $pdo->prepare("DELETE FROM booking_status_history WHERE booking_id IN ($placeholders)")->execute($bookingIds);
        $pdo->prepare("DELETE FROM worker_locations WHERE worker_id IN (?, ?)")->execute([$workerId, $otherWorkerId]);
        $pdo->prepare('DELETE FROM notifications WHERE user_id IN (?, ?)')->execute([$customerId, $workerId]);
        $pdo->prepare("DELETE FROM bookings WHERE id IN ($placeholders)")->execute($bookingIds);
    }
    if ($arrivedBookingId > 0) {
        $pdo->prepare('DELETE FROM bookings WHERE id = ?')->execute([$arrivedBookingId]);
    }
    if ($workerProfileId > 0) {
        $pdo->prepare('DELETE FROM worker_profiles WHERE id = ?')->execute([$workerProfileId]);
    }
    if ($otherWorkerProfileId > 0) {
        $pdo->prepare('DELETE FROM worker_profiles WHERE id = ?')->execute([$otherWorkerProfileId]);
    }
    if ($adminId > 0) {
        $pdo->prepare('DELETE FROM admin_audit_log WHERE admin_id=?')->execute([$adminId]);
        $pdo->prepare('DELETE FROM notifications WHERE user_id=?')->execute([$adminId]);
    }
    foreach ([$customerId, $workerId, $otherWorkerId, $adminId, $otherCustomerId] as $userId) {
        if ($userId > 0) {
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
        }
    }
    if (function_exists('session_status') && session_status() === PHP_SESSION_NONE) {
        session_id($sessionId);
        if (@session_start()) {
            $_SESSION = [];
            session_destroy();
        }
    }
    if (is_string($serverLogPath) && is_file($serverLogPath)) {
        unlink($serverLogPath);
    }
}
ob_end_flush();
