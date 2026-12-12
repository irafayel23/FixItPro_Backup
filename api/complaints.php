<?php
/**
 * FixItPro — Complaints & Dispute Resolution API
 * Handles filing dispute reports (Ghosting, Scam, Other) and respondent replies.
 * POST /api/complaints.php
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/upload_helper.php';
require_once __DIR__ . '/../includes/classes/BookingService.php';

header('Content-Type: application/json');

requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed.']);
    exit;
}

verifyCsrf();

$pdo = getDB();
$currentUser = getCurrentUser();
$userId = (int)$currentUser['id'];
$action = $_POST['action'] ?? 'file';
if (!in_array($action, ['file', 'reply'], true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Unknown complaint action.']);
    exit;
}
foreach (['complaint_id', 'reply', 'booking_id', 'complaint_type', 'subject', 'description'] as $field) {
    if (isset($_POST[$field]) && !is_string($_POST[$field])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid complaint field.']);
        exit;
    }
}

// ── 1. Action: Reply to an existing complaint ─────────────────
if ($action === 'reply') {
    $complaintId = (int)($_POST['complaint_id'] ?? 0);
    $replyText   = trim($_POST['reply'] ?? '');

    if (!$complaintId || strlen($replyText) < 5) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Please provide a valid response (minimum 5 characters).']);
        exit;
    }

    $stmt = $pdo->prepare('SELECT id, complainant_id, against_id, booking_id, complaint_type FROM complaints WHERE id = ?');
    $stmt->execute([$complaintId]);
    $complaint = $stmt->fetch();

    if (!$complaint) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Dispute case not found.']);
        exit;
    }

    if (strlen($replyText) > 2000) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Replies cannot exceed 2,000 characters.']);
        exit;
    }

    $isComplainant = ($userId === (int)$complaint['complainant_id']);
    $isRespondent  = ($userId === (int)$complaint['against_id']);

    if (!$isComplainant && !$isRespondent) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'You are not authorized to respond to this dispute.']);
        exit;
    }

    if ($complaint['complaint_type'] === 'worker_no_show' && (!$isRespondent || ($currentUser['role'] ?? '') !== ROLE_WORKER)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Only the accused worker may submit a reply to this complaint.']);
        exit;
    }

    try {
        $pdo->beginTransaction();
        $lockStmt = $pdo->prepare('SELECT status, customer_reply, respondent_reply FROM complaints WHERE id=? FOR UPDATE');
        $lockStmt->execute([$complaintId]);
        $lockedComplaint = $lockStmt->fetch(PDO::FETCH_ASSOC);

        if (!$lockedComplaint || !in_array($lockedComplaint['status'], ['open', 'under_review'], true)) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['success' => false, 'error' => 'This complaint is no longer accepting replies.']);
            exit;
        }

        if ($isRespondent) {
            if ($lockedComplaint['respondent_reply'] !== null) {
                $pdo->rollBack();
                http_response_code(409);
                echo json_encode(['success' => false, 'error' => 'A reply has already been submitted for this complaint.']);
                exit;
            }
            $updateStmt = $pdo->prepare('UPDATE complaints SET respondent_reply=?, respondent_replied_at=NOW() WHERE id=? AND respondent_reply IS NULL');
            $updateStmt->execute([$replyText, $complaintId]);
        } else {
            if ($lockedComplaint['customer_reply'] !== null) {
                $pdo->rollBack();
                http_response_code(409);
                echo json_encode(['success' => false, 'error' => 'A statement has already been submitted for this complaint.']);
                exit;
            }
            $updateStmt = $pdo->prepare('UPDATE complaints SET customer_reply=?, customer_replied_at=NOW() WHERE id=? AND customer_reply IS NULL');
            $updateStmt->execute([$replyText, $complaintId]);
        }

        if ($updateStmt->rowCount() !== 1) {
            throw new RuntimeException('The complaint statement was already submitted.');
        }

        // Notify active administrators that a new complaint statement was submitted
        $adminIds = $pdo->query("SELECT id FROM users WHERE role='admin' AND is_active=1")->fetchAll(PDO::FETCH_COLUMN);
        if ($adminIds) {
            $actorLabel = $isRespondent ? 'Respondent' : 'Complainant';
            $notifyAdmin = $pdo->prepare("INSERT INTO notifications(user_id,title,message,type,dedupe_key) VALUES (?,?,?,'complaint',?) ON DUPLICATE KEY UPDATE id=id");
            foreach ($adminIds as $aid) {
                $notifyAdmin->execute([
                    (int)$aid,
                    "New statement on Complaint #{$complaintId}",
                    "{$actorLabel} submitted a statement on Complaint #{$complaintId} (Booking #{$complaint['booking_id']}).",
                    "complaint:{$complaintId}:reply:" . ($isRespondent ? 'resp' : 'comp') . ":{$aid}",
                ]);
            }
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception instanceof RuntimeException) {
            http_response_code(409);
            echo json_encode(['success' => false, 'error' => $exception->getMessage()]);
            exit;
        }
        throw $exception;
    }

    echo json_encode([
        'success' => true,
        'message' => 'Your statement was submitted and recorded on the dispute case file.'
    ]);
    exit;
}

// ── 2. Action: File a new complaint ───────────────────────────
$bookingId       = (int)($_POST['booking_id'] ?? 0);
$complaintType   = trim($_POST['complaint_type'] ?? 'other');
$subject         = trim($_POST['subject'] ?? '');
$description     = trim($_POST['description'] ?? '');

$allowedTypes = ['ghosting', 'scam', 'other', 'worker_no_show'];
if ($complaintType === 'cash_discrepancy') {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Please report cash amount discrepancies directly from the cash payment acknowledgment prompt.']);
    exit;
}
if (!in_array($complaintType, $allowedTypes, true)) {
    $complaintType = 'other';
}

if (!$bookingId || strlen($subject) < 3 || strlen($description) < 10) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Please provide a valid subject (at least 3 characters) and detailed description (at least 10 characters).']);
    exit;
}

// Check daily rate limit: max 3 complaints filed per user per day
$dailyStmt = $pdo->prepare('SELECT COUNT(*) FROM complaints WHERE complainant_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)');
$dailyStmt->execute([$userId]);
if ((int)$dailyStmt->fetchColumn() >= 3) {
    http_response_code(429);
    echo json_encode(['success' => false, 'error' => 'Daily dispute limit reached. You can submit up to 3 dispute reports per 24 hours.']);
    exit;
}

// Verify booking details
$stmt = $pdo->prepare('
    SELECT b.id, b.customer_id, b.worker_id, b.booking_model, b.status, b.scheduled_at, b.address, b.lat, b.lng,
           b.arrival_method, b.arrival_verified_at, b.arrival_lat, b.arrival_lng,
           b.arrival_accuracy_m, b.arrival_distance_m, b.travel_started_at, b.travel_started_at_ms
    FROM bookings b 
    WHERE b.id = ?
');
$stmt->execute([$bookingId]);
$booking = $stmt->fetch();

if (!$booking) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Booking not found.']);
    exit;
}

$isCustomer = ($userId === (int)$booking['customer_id']);
$isWorker   = ($userId === (int)$booking['worker_id']);

if (!$isCustomer && !$isWorker) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'You are not authorized to file a dispute for this booking.']);
    exit;
}

if (($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote') {
    if (!in_array($complaintType, ['other', 'scam'], true)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Specific-service bookings accept general service concerns or evidence-backed scam reports here. No-show, safety, completion and settlement matters use their dedicated workflows.']);
        exit;
    }
}

$againstId = $isCustomer ? (int)$booking['worker_id'] : (int)$booking['customer_id'];

// Unique general dispute per booking per complainant (cash discrepancies use separate scope)
$dupStmt = $pdo->prepare("SELECT id FROM complaints WHERE booking_id = ? AND complainant_id = ? AND dispute_scope = 'general'");
$dupStmt->execute([$bookingId, $userId]);
if ($dupStmt->fetch()) {
    http_response_code(409);
    echo json_encode(['success' => false, 'error' => 'A dispute has already been filed for this booking.']);
    exit;
}

if ($complaintType === 'worker_no_show') {
    if (!$isCustomer) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Only the customer can report a worker no-show.']);
        exit;
    }
    if ($booking['status'] !== 'accepted') {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Worker no-show reports require an accepted booking with no recorded arrival.']);
        exit;
    }
    $scheduledTs = strtotime((string)$booking['scheduled_at']);
    $deadlineStmt = $pdo->prepare('SELECT ? <= DATE_SUB(NOW(), INTERVAL 30 MINUTE)');
    $deadlineStmt->execute([$booking['scheduled_at']]);
    if (!$scheduledTs || !(bool)$deadlineStmt->fetchColumn()) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Worker no-show reports can be filed 30 minutes after the scheduled time.']);
        exit;
    }
    $arrivalStmt = $pdo->prepare("
        SELECT COUNT(*) FROM booking_arrival_requests
        WHERE booking_id=? AND status IN ('pending','approved')
    ");
    $arrivalStmt->execute([$bookingId]);
    if ((int)$arrivalStmt->fetchColumn() > 0
        || !empty($booking['arrival_method'])
        || !empty($booking['arrival_verified_at'])) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'An arrival record or pending manual-arrival request prevents filing a worker no-show report.']);
        exit;
    }
    if (BookingService::hasRecentLocationNearBooking($pdo, $booking)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Recent worker location activity near the booking address prevents filing a worker no-show report.']);
        exit;
    }

    try {
        $bookingService = new BookingService($pdo, $userId, 'customer');
        $complaintId = $bookingService->fileWorkerNoShowComplaint($bookingId, $subject, $description);
    } catch (PDOException $exception) {
        error_log('Worker no-show complaint was rejected: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'The worker no-show report could not be saved. Please retry.']);
        exit;
    } catch (Exception $exception) {
        http_response_code(409);
        echo json_encode(['success' => false, 'error' => $exception->getMessage()]);
        exit;
    }
    echo json_encode([
        'success' => true,
        'complaint_id' => $complaintId,
        'message' => 'Your worker no-show allegation was submitted for administrator review. The booking was cancelled; this does not mean the allegation has been upheld.',
    ]);
    exit;
}

// ── Ghosting Rules ───────────────────────────────────────────
$geofenceVerified = 0;
$geofenceDistM    = null;

if ($complaintType === 'ghosting') {
    if (!$isWorker) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error'   => 'Ghosting (customer no-show) reports are filed by service providers when an arrival is verified within the geofence but the client cannot be reached. For unfulfilled appointments or worker absence, please choose "other".'
        ]);
        exit;
    }

    $scheduledTs = strtotime($booking['scheduled_at']);
    // Ghosting reports allowed only after scheduled_at + 20 minutes
    if (time() < ($scheduledTs + 1200)) {
        http_response_code(422);
        $minsLeft = ceil((($scheduledTs + 1200) - time()) / 60);
        echo json_encode(['success' => false, 'error' => "Ghosting reports can only be filed 20 minutes after the scheduled start time ($minsLeft minute(s) remaining)."]);
        exit;
    }

    // Only a recorded GPS arrival can qualify as arrival evidence; manual arrival is not GPS-verified.
    $sharedRadiusMeters = defined('SHARED_GEOFENCE_RADIUS_METERS') ? (float)SHARED_GEOFENCE_RADIUS_METERS : 200.0;
    $maxAccuracy = defined('MAX_ARRIVAL_ACCURACY_METERS') ? (float)MAX_ARRIVAL_ACCURACY_METERS : 50.0;
    $arrivalTime = !empty($booking['arrival_verified_at']) ? strtotime($booking['arrival_verified_at']) : 0;
    // This appointment-relative check qualifies GPS evidence for a no-show complaint; it does not gate arrival recording.
    $arrivalWindowValid = $arrivalTime >= $scheduledTs - 3 * 3600 && $arrivalTime <= $scheduledTs + 30 * 60;
    if ($booking['status'] === 'arrived'
        && $booking['arrival_method'] === 'gps'
        && $arrivalTime > 0
        && $arrivalWindowValid
        && $booking['lat'] !== null
        && $booking['lng'] !== null
        && $booking['arrival_lat'] !== null
        && $booking['arrival_lng'] !== null
        && $booking['arrival_accuracy_m'] !== null
        && (float)$booking['arrival_accuracy_m'] > 0
        && (float)$booking['arrival_accuracy_m'] <= $maxAccuracy) {
        $geofenceDistM = $booking['arrival_distance_m'] !== null
            ? round((float)$booking['arrival_distance_m'], 2)
            : round(haversineDistance(
                (float)$booking['lat'],
                (float)$booking['lng'],
                (float)$booking['arrival_lat'],
                (float)$booking['arrival_lng']
            ) * 1000, 2);
        if ($geofenceDistM <= $sharedRadiusMeters) {
            $geofenceVerified = 1;
        }
    }

    if (!$geofenceVerified) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error'   => "Ghosting reports require worker arrival within the {$sharedRadiusMeters}m geofence. Your arrival was not recorded within the geofence. Please choose 'other' (Service Issue)."
        ]);
        exit;
    }
}

// ── Scam Rules ───────────────────────────────────────────────
$evidenceFilePath = null;
if ($complaintType === 'scam') {
    if (strlen($description) < 20) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Scam and fraud allegations require a detailed description of at least 20 characters explaining the incident.']);
        exit;
    }

    if (empty($_FILES['evidence']) || $_FILES['evidence']['error'] !== UPLOAD_ERR_OK) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Scam reports require supporting documentation or photographic evidence to be uploaded.']);
        exit;
    }

    try {
        $evidenceFilePath = handleSecureUpload($_FILES['evidence'], 'complaints', ['image/jpeg', 'image/png', 'image/webp', 'application/pdf']);
    } catch (Throwable $e) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Evidence upload error: ' . $e->getMessage()]);
        exit;
    }
} elseif (!empty($_FILES['evidence']) && $_FILES['evidence']['error'] === UPLOAD_ERR_OK) {
// Optional evidence is still required to upload successfully when supplied.
try {
    $evidenceFilePath = handleSecureUpload($_FILES['evidence'], 'complaints', ['image/jpeg', 'image/png', 'image/webp', 'application/pdf']);
} catch (Throwable $e) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'The evidence file could not be accepted. Please use a supported image or PDF.']);
    exit;
}
}

// Filing records an allegation only. It does not cancel or otherwise change the booking.
$pdo->beginTransaction();
try {
$insertStmt = $pdo->prepare('
    INSERT INTO complaints (
        booking_id, complainant_id, against_id, subject, complaint_type, dispute_scope,
        description, evidence_file, arrival_geofence_verified, geofence_distance_m, status
    ) VALUES (?, ?, ?, ?, ?, "general", ?, ?, ?, ?, "open")
');
$insertStmt->execute([
    $bookingId,
    $userId,
    $againstId,
    $subject,
    $complaintType,
    $description,
    $evidenceFilePath,
    $geofenceVerified,
    $geofenceDistM
]);
$complaintId = (int)$pdo->lastInsertId();

$notifStmt = $pdo->prepare('INSERT INTO notifications (user_id, type, title, message) VALUES (?, "complaint", ?, ?)');
$notifStmt->execute([
    $againstId,
    'Dispute Report Filed on Booking #' . $bookingId,
    'A dispute report (' . ucfirst($complaintType) . ') has been submitted for administrator review. Filing the report does not decide its outcome or change the booking status.'
]);

$adminIds = $pdo->query("SELECT id FROM users WHERE role = 'admin' AND is_active = 1")->fetchAll(PDO::FETCH_COLUMN);
if ($adminIds) {
    $adminTitle = 'New Dispute Filed · Complaint #' . $complaintId;
    $adminLink = BASE_URL . '/admin/complaints.php?tab=complaints&edit=' . $complaintId;
    $adminBody = 'A ' . str_replace('_', ' ', $complaintType) . ' complaint was filed for Booking #' . $bookingId . '. Review at ' . $adminLink;
    foreach ($adminIds as $adminId) {
        try {
            $pdo->prepare(
                'INSERT INTO notifications (user_id, type, title, message, dedupe_key)
                 VALUES (?, "complaint", ?, ?, ?)
                 ON DUPLICATE KEY UPDATE id = id'
            )->execute([
                (int)$adminId,
                $adminTitle,
                $adminBody,
                "complaint:{$complaintId}:filed:admin:" . (int)$adminId,
            ]);
        } catch (Throwable $notifErr) {
            try {
                $pdo->prepare('INSERT INTO notifications (user_id, type, title, message) VALUES (?, "complaint", ?, ?)')
                    ->execute([(int)$adminId, $adminTitle, $adminBody]);
            } catch (Throwable $ignored) {}
        }
    }
}

$adminIds = $pdo->query("SELECT id FROM users WHERE role = 'admin' AND is_active = 1")->fetchAll(PDO::FETCH_COLUMN);
if ($adminIds) {
    $adminTitle = 'New Dispute Filed · Complaint #' . $complaintId;
    $adminLink = BASE_URL . '/admin/complaints.php?tab=complaints&edit=' . $complaintId;
    $adminBody = 'A ' . str_replace('_', ' ', $complaintType) . ' complaint was filed for Booking #' . $bookingId . '. Review at ' . $adminLink;
    foreach ($adminIds as $adminId) {
        try {
            $pdo->prepare(
                'INSERT INTO notifications (user_id, type, title, message, dedupe_key)
                 VALUES (?, "complaint", ?, ?, ?)
                 ON DUPLICATE KEY UPDATE id = id'
            )->execute([
                (int)$adminId,
                $adminTitle,
                $adminBody,
                "complaint:{$complaintId}:filed:admin:" . (int)$adminId,
            ]);
        } catch (Throwable $notifErr) {
            try {
                $pdo->prepare('INSERT INTO notifications (user_id, type, title, message) VALUES (?, "complaint", ?, ?)')
                    ->execute([(int)$adminId, $adminTitle, $adminBody]);
            } catch (Throwable $ignored) {}
        }
    }
}
$pdo->commit();
} catch (Throwable $exception) {
if ($pdo->inTransaction()) {
    $pdo->rollBack();
}
if ($evidenceFilePath !== null) {
    $uploadPath = dirname(__DIR__) . DIRECTORY_SEPARATOR
        . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $evidenceFilePath);
    if (is_file($uploadPath)) {
        unlink($uploadPath);
    }
}
error_log('Complaint submission failed: ' . $exception->getMessage());
http_response_code(500);
echo json_encode(['success' => false, 'error' => 'The dispute report could not be saved. Please retry.']);
exit;
}

echo json_encode([
    'success'      => true,
    'complaint_id' => $complaintId,
    'message'      => 'Your dispute report has been filed. An administrator will examine the case and evidence.'
]);

function haversineDistance(float $lat1, float $lon1, float $lat2, float $lon2): float {
    $earthRadiusKm = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) * sin($dLat / 2) +
         cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
         sin($dLon / 2) * sin($dLon / 2);
    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
    return $earthRadiusKm * $c;
}
