<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/booking_lifecycle_stepper.php';
require_once __DIR__ . '/../includes/classes/TravelEligibility.php';
require_once __DIR__ . '/../includes/classes/ArrivalPolicy.php';
require_once __DIR__ . '/../includes/classes/ActiveJobPolicy.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteTravelService.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteAccountabilityService.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteSettlementService.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteReviewService.php';
require_once __DIR__ . '/../includes/specific_review_panel.php';
require_once __DIR__ . '/../includes/classes/PaymentAcknowledgmentService.php';
require_once __DIR__ . '/../includes/phase5d_maintenance.php';
require_once __DIR__ . '/../includes/booking_lifecycle_fingerprint.php';
requireLogin(ROLE_WORKER);
require_once __DIR__ . '/../includes/booking_cancellation_view.php';
require_once __DIR__ . '/../includes/payment_acknowledgment_view.php';
$user   = getCurrentUser();
$pdo    = getDB();
$phase5dActions = phase5dPendingActions($pdo, (int)$user['id'], 'worker');
$wp     = getCurrentWorkerProfile();
require_once __DIR__ . '/../includes/worker_onboarding.php';
$onboarding = workerOnboardingSummary($pdo,$user,$wp);

require_once __DIR__ . '/../includes/worker_pending_requests.php';
$pendingBookings = getWorkerPendingRequests($pdo, (int)$user['id']);
$quoteScopeSql = BookingPricing::serviceScopeSql('b', 'c');
$quotePreviewStmt = $pdo->prepare("SELECT b.id, b.scheduled_at, {$quoteScopeSql} AS service_name, u.name AS customer_name
    FROM bookings b LEFT JOIN categories c ON c.id=b.category_id JOIN users u ON u.id=b.customer_id
    WHERE b.worker_id=? AND b.booking_model='specific_quote' AND b.status='quotation_pending'
    ORDER BY b.created_at DESC, b.id DESC LIMIT 4");
$quotePreviewStmt->execute([(int)$user['id']]);
$pendingQuotePreview = $quotePreviewStmt->fetchAll();
$pendingQuoteCountStmt = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE worker_id=? AND booking_model='specific_quote' AND status='quotation_pending'");
$pendingQuoteCountStmt->execute([(int)$user['id']]);
$pendingQuoteCount = (int)$pendingQuoteCountStmt->fetchColumn();

// Appointments scheduled for today and later, kept separate for quick scanning.
$totalSql = BookingPricing::displayTotalSql('b');
$stmt = $pdo->prepare("
    SELECT b.*, " . BookingPricing::serviceScopeSql('b', 'c') . " AS cat_name, c.icon AS cat_icon,
           {$totalSql} AS display_total, q.estimated_duration_minutes,
           EXISTS(SELECT 1 FROM booking_quotations bq WHERE bq.booking_id = b.id) AS has_quotations,
           u.name AS customer_name, u.phone AS customer_phone
    FROM bookings b
    LEFT JOIN categories c ON b.category_id = c.id
    LEFT JOIN booking_quotations q ON q.id = b.accepted_quotation_id
    JOIN users u ON b.customer_id = u.id
    WHERE b.worker_id = ? AND b.status IN ('accepted','arrived','in_progress','reschedule_requested')
      AND b.scheduled_at >= CURDATE() AND b.scheduled_at < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
    ORDER BY b.scheduled_at ASC
");
$stmt->execute([$user['id']]);
$todayBookings = $stmt->fetchAll();

$stmt = $pdo->prepare("
    SELECT b.*, " . BookingPricing::serviceScopeSql('b', 'c') . " AS cat_name, c.icon AS cat_icon,
           {$totalSql} AS display_total, q.estimated_duration_minutes,
           EXISTS(SELECT 1 FROM booking_quotations bq WHERE bq.booking_id = b.id) AS has_quotations,
           u.name AS customer_name, u.phone AS customer_phone
    FROM bookings b
    LEFT JOIN categories c ON b.category_id = c.id
    LEFT JOIN booking_quotations q ON q.id = b.accepted_quotation_id
    JOIN users u ON b.customer_id = u.id
    WHERE b.worker_id = ? AND b.status IN ('accepted','arrived','reschedule_requested')
      AND b.scheduled_at >= DATE_ADD(CURDATE(), INTERVAL 1 DAY)
    ORDER BY b.scheduled_at ASC LIMIT 8
");
$stmt->execute([$user['id']]);
$upcomingBookings = $stmt->fetchAll();

// Explicit selection stays bound across reloads; otherwise prefer lifecycle occupancy.
$activeSessions = ActiveJobPolicy::sessions($pdo, (int)$user['id']);
$selectedBookingId = max(0, (int)($_GET['booking_id'] ?? 0));
$selectionClause = $selectedBookingId > 0 ? ' AND b.id=?' : '';
$activePredicate = ActiveJobPolicy::sql('b', $pdo);
$stmt = $pdo->prepare("
    SELECT b.*, " . BookingPricing::serviceScopeSql('b', 'c') . " AS cat_name, c.icon AS cat_icon,
           {$totalSql} AS display_total, q.estimated_duration_minutes,
           EXISTS(SELECT 1 FROM booking_quotations bq WHERE bq.booking_id = b.id) AS has_quotations,
           u.name AS customer_name, u.phone AS customer_phone
    FROM bookings b
    LEFT JOIN categories c ON b.category_id = c.id
    LEFT JOIN booking_quotations q ON q.id = b.accepted_quotation_id
    JOIN users u ON b.customer_id = u.id
    WHERE b.worker_id = ? AND b.status IN ('accepted','arrived','in_progress','reschedule_requested')
      $selectionClause
    ORDER BY CASE WHEN $activePredicate THEN 0 WHEN b.booking_model='legacy_hourly' AND b.status='accepted' THEN 1 WHEN b.status='accepted' THEN 2 WHEN b.status='in_progress' THEN 3 ELSE 4 END, b.scheduled_at ASC, b.id ASC
    LIMIT 1
");
$stmt->execute($selectedBookingId > 0 ? [$user['id'], $selectedBookingId] : [$user['id']]);
$activeJob = $stmt->fetch();
$activeJobIsSpecificQuote = $activeJob && ($activeJob['booking_model'] ?? 'legacy_hourly') === 'specific_quote';
$selectedJobUpdate = null;
$selectedJobPayment = null;
if (!$activeJob && $selectedBookingId > 0) {
    $updateStmt = $pdo->prepare("
        SELECT b.*, " . BookingPricing::serviceScopeSql('b', 'c') . " AS cat_name, u.name AS customer_name
        FROM bookings b
        LEFT JOIN categories c ON b.category_id = c.id
        JOIN users u ON b.customer_id = u.id
        WHERE b.id=? AND b.worker_id=?
    ");
    $updateStmt->execute([$selectedBookingId, $user['id']]);
    $selectedJobUpdate = $updateStmt->fetch() ?: null;
    if ($selectedJobUpdate && $selectedJobUpdate['status'] === 'completed') {
        $selectedJobPayment = PaymentAcknowledgmentService::getForBooking($pdo, (int)$selectedJobUpdate['id']);
    }
}
$activeCancellation = $activeJob ? BookingCancellation::activeCase($pdo, $activeJob) : null;
$arrivalRequest = null;
if ($activeJob) {
    $arrivalStmt = $pdo->prepare('SELECT id,status,resolution_reason FROM booking_arrival_requests WHERE booking_id=? ORDER BY id DESC LIMIT 1');
    $arrivalStmt->execute([(int)$activeJob['id']]);
    $arrivalRequest = $arrivalStmt->fetch() ?: null;
}
$arrivalRequestState = $arrivalRequest ? $arrivalRequest['id'] . ':' . $arrivalRequest['status'] : '';
$canRequestArrivalRecovery = $activeJob && ArrivalPolicy::canRequestRecovery($pdo, $activeJob);
$arrivalPending = ($arrivalRequest['status'] ?? '') === 'pending';
$activeJobStatusLabel = $activeJob ? ucwords(str_replace('_', ' ', $activeJob['status'])) : 'Active Job';
if ($arrivalPending && ($canRequestArrivalRecovery || ($activeJob['status'] ?? '') === 'accepted')) {
    $activeJobStatusLabel = 'Awaiting customer confirmation';
} elseif ($canRequestArrivalRecovery) {
    $activeJobStatusLabel = 'Arrival unconfirmed';
}
$canStartWork = $activeJob && !$activeJobIsSpecificQuote && $activeJob['status'] === 'arrived' && count($activeSessions) === 1 && ArrivalPolicy::confirmed($pdo, $activeJob);
$travelEligibility = ($activeJob && !$activeJobIsSpecificQuote) ? ActiveJobPolicy::travelEligibility($pdo, $activeJob) : ['can_start'=>false,'reason'=>''];
if (!$activeJobIsSpecificQuote && (!$user['is_verified'] || empty($user['email_verified_at']))) $travelEligibility = ['can_start'=>false,'reason'=>'Worker approval and email verification are required before travel.'];
$specificTravelEnabled = $activeJob && $activeJobIsSpecificQuote && SpecificQuoteTravelService::enabled($pdo);
$activeTravelAuth = $specificTravelEnabled ? SpecificQuoteTravelService::latestForBooking($pdo, (int)$activeJob['id']) : null;
$activeReadinessExpired = $activeTravelAuth !== null && TravelDelayPolicy::readinessExpired($activeTravelAuth, time());
$specificTravelElig = $specificTravelEnabled ? ActiveJobPolicy::travelEligibility($pdo, $activeJob) : ['can_start'=>false,'reason'=>''];
if ($specificTravelEnabled && (!$user['is_verified'] || empty($user['email_verified_at']))) $specificTravelElig = ['can_start'=>false,'reason'=>'Worker approval and email verification are required before travel.'];
$activeTravelBookingId = $activeJob && !$activeCancellation && (
    (!$activeJobIsSpecificQuote && ActiveJobPolicy::canTrack($activeJob, $activeSessions))
    || ($specificTravelEnabled && SpecificQuoteTravelService::isDeparted($activeJob) && count($activeSessions) === 1 && (int)$activeSessions[0]['id'] === (int)$activeJob['id'])
)
    ? (int)$activeJob['id']
    : 0;
$workerArrivalRadiusMeters = ($activeJob && $activeJobIsSpecificQuote)
    ? ArrivalPolicy::specificQuoteRadiusMeters()
    : (float)SHARED_GEOFENCE_RADIUS_METERS;
$hasWorkerTravelCoords = $activeTravelBookingId > 0
    && $activeJob
    && isset($activeJob['lat'], $activeJob['lng'])
    && $activeJob['lat'] !== null && $activeJob['lng'] !== null;

// Stats
$statsStmt = $pdo->prepare("SELECT COUNT(*) AS total
    FROM bookings WHERE worker_id=? AND status='completed'");
$statsStmt->execute([$user['id']]);
$stats = $statsStmt->fetch();
$reviewStmt = $pdo->prepare('SELECT COUNT(*) AS total, AVG(rating) AS average FROM reviews WHERE worker_id=? AND ' . SpecificQuoteReviewService::publishedWorkerReviewSql($pdo));
$reviewStmt->execute([$user['id']]);
$ratingStats = $reviewStmt->fetch();
$activeLifecycleSettlement = $activeJobIsSpecificQuote
    ? SpecificQuoteSettlementService::latestForBooking($pdo, (int)$activeJob['id'])
    : null;
$activeLifecyclePayment = $activeJob
    ? PaymentAcknowledgmentService::getForBooking($pdo, (int)$activeJob['id'])
    : null;
$initialTravelCanStart = $activeJobIsSpecificQuote
    ? ($specificTravelEnabled
        && $specificTravelElig['can_start']
        && (bool)$user['is_verified']
        && !empty($user['email_verified_at'])
        && $activeTravelAuth !== null
        && ($activeTravelAuth['status'] ?? '') === 'confirmed'
        && !$activeReadinessExpired)
    : (bool)$travelEligibility['can_start'];
$initialLifecycleFingerprint = $activeJob ? bookingLifecycleFingerprint([
    'status' => $activeJob['status'] ?? null,
    'travel_auth_status' => $activeTravelAuth['status'] ?? null,
    'travel_started_at' => $activeJob['travel_started_at'] ?? null,
    'started_at' => $activeJob['started_at'] ?? null,
    'completed_at' => $activeJob['completed_at'] ?? null,
    'customer_arrival_confirmed_at' => $activeTravelAuth['customer_arrival_confirmed_at'] ?? null,
    'worker_arrival_confirmed_at' => $activeTravelAuth['worker_arrival_confirmed_at'] ?? null,
    'worker_arrival_method' => $activeTravelAuth['worker_arrival_method'] ?? null,
    'arrival_method' => $activeJobIsSpecificQuote ? ($activeJob['arrival_method'] ?? null) : null,
    'arrived_at' => $activeJobIsSpecificQuote ? ($activeJob['arrival_verified_at'] ?? null) : null,
    'mutual_arrival_verified_at' => $activeTravelAuth['arrival_verified_at'] ?? null,
    'customer_safety_acknowledged_at' => $activeTravelAuth['customer_safety_acknowledged_at'] ?? null,
    'worker_safety_acknowledged_at' => $activeTravelAuth['worker_safety_acknowledged_at'] ?? null,
    'safety_verified_at' => $activeTravelAuth['safety_verified_at'] ?? null,
    'work_started_at' => $activeTravelAuth['work_started_at'] ?? null,
    'completion_status' => $activeTravelAuth['completion_status'] ?? 'none',
    'worker_completion_submitted_at' => $activeTravelAuth['worker_completion_submitted_at'] ?? null,
    'customer_completion_confirmed_at' => $activeTravelAuth['customer_completion_confirmed_at'] ?? null,
    'customer_completion_disputed_at' => $activeTravelAuth['customer_completion_disputed_at'] ?? null,
    'completion_verified_at' => $activeTravelAuth['completion_verified_at'] ?? null,
    'settlement_status' => $activeLifecycleSettlement['status'] ?? null,
    'settlement_id' => $activeLifecycleSettlement['id'] ?? null,
    'payment_ack_status' => $activeLifecyclePayment['status'] ?? null,
    'payment_ack_version' => $activeLifecyclePayment['version'] ?? null,
    'cancellation_hold' => (bool)$activeCancellation,
    'review_count' => (int)($ratingStats['total'] ?? 0),
    'updated_at' => $activeJob['updated_at'] ?? null,
]) : null;

$paymentInstalled = PaymentAcknowledgmentService::installed($pdo);
$paymentSummary = PaymentAcknowledgmentService::getWorkerEarningsSummary($pdo, (int)$user['id']);
$pendingCashActionCount = (int)$paymentSummary['pending_count']
    + (int)$paymentSummary['not_received_count']
    + (int)$paymentSummary['unrecorded_completed_count']
    + (int)$paymentSummary['disputed_count'];
$pendingPaymentJobs = PaymentAcknowledgmentService::getWorkerPendingAcknowledgments($pdo, (int)$user['id'], 5);
$recentEarningsHistory = PaymentAcknowledgmentService::getWorkerEarningsHistory($pdo, (int)$user['id'], 5, 0, PaymentAcknowledgmentService::STATUS_CONFIRMED)['rows'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_availability') {
    verifyCsrf();
    $availableValue = (string)($_POST['available'] ?? '');
    if (!in_array($availableValue, ['0', '1'], true)) {
        http_response_code(400);
        exit('Invalid availability value.');
    }
    $newAvail = (int)$availableValue;
    $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || (isset($_POST['ajax']) && $_POST['ajax'] === '1');
    if ($newAvail === 1 && ($msg = workerOnlineEligibilityNotice($pdo, $user, $wp)) !== null) {

        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $msg]);
            exit;
        }
        flash('error', $msg);
        redirect('/worker/dashboard.php');
    }
    $pdo->prepare('UPDATE worker_profiles SET is_available=? WHERE user_id=?')->execute([$newAvail, $user['id']]);
    $msg = $newAvail ? 'You are now Online — ready to receive bookings!' : 'You are now Offline.';
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'is_available' => $newAvail, 'message' => $msg]);
        exit;
    }
    flash('success', $msg);
    redirect('/worker/dashboard.php');
}

$pageTitle = 'Worker Dashboard';
include __DIR__ . '/../includes/header.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/role_dashboards.css?v=<?= filemtime(__DIR__ . '/../assets/css/role_dashboards.css') ?>">
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/worker_phase3a.css?v=<?= filemtime(__DIR__ . '/../assets/css/worker_phase3a.css') ?>">
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/worker_phase3b.css?v=<?= filemtime(__DIR__ . '/../assets/css/worker_phase3b.css') ?>">

<div class="page-header worker-page-header">
  <div>
    <h1>Good day, <?= e(explode(' ', trim((string)$user['name']))[0]) ?><?php if ($onboarding['ready']): ?> <span class="badge badge-success">Setup complete</span><?php endif; ?></h1>
    <p>Your next actions, incoming requests, and schedule at a glance.</p>
  </div>
  <div class="worker-avail-controls">
    <span id="availStatusText" class="worker-avail-badge <?= $wp['is_available'] ? 'is-online' : 'is-offline' ?>">
      <span class="status-dot"></span>
      <span id="availLabel"><?= $wp['is_available'] ? 'Online & Available' : 'Offline' ?></span>
    </span>
    <form method="POST" action="<?= BASE_URL ?>/worker/dashboard.php" id="toggleAvailabilityForm">
      <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
      <input type="hidden" name="action" value="toggle_availability">
      <input type="hidden" name="available" id="availInputVal" value="<?= $wp['is_available'] ? 0 : 1 ?>">
      <button type="submit" id="btnToggleAvail" class="btn btn-sm <?= $wp['is_available'] ? 'btn-danger' : 'btn-primary' ?>">
        <?= $wp['is_available'] ? 'Go Offline' : 'Go Online' ?>
      </button>
    </form>
  </div>
</div>

<nav class="role-dashboard-jumps" aria-label="Worker dashboard sections">
  <?php if ($activeJob): ?><a href="#activeJobHandoffSection"><small>Current booking</small><strong>#<?= (int)$activeJob['id'] ?></strong><span>Manage job →</span></a><?php endif; ?>
  <a href="#<?= $pendingQuoteCount ? 'worker-quote-preview' : 'incoming-requests' ?>"><small>Incoming Requests</small><strong><?= count($pendingBookings) + $pendingQuoteCount ?> pending</strong><span>Review requests →</span></a>
  <a href="#schedule-title"><small>Today's Schedule</small><strong><?= count($todayBookings) ?> jobs</strong><span>Open schedule →</span></a>
  <?php if ($paymentInstalled): ?><a href="#pending-cash-acknowledgments"><small>Cash Actions</small><strong><?= $pendingCashActionCount ?> pending</strong><span>Review cash →</span></a><?php endif; ?>
  <?php if (!$onboarding['ready']): ?><a href="#workerOnboarding"><small>Account setup</small><strong>Continue setup</strong><span>Review steps →</span></a><?php endif; ?>
</nav>

<?php $successFlash = getFlash('success'); if ($successFlash): ?><div class="alert alert-success" role="status"><?= e($successFlash) ?></div><?php endif; ?>
<?php if ($phase5dActions): ?>
<section class="card worker-pending-actions-card" role="region" aria-label="Pending historical booking actions">
  <h2>Pending actions across your bookings</h2>
  <ul class="worker-pending-actions-list">
    <?php foreach ($phase5dActions as $pending): ?>
      <li class="worker-pending-actions-item"><a href="<?= BASE_URL ?>/worker/dashboard.php?booking_id=<?= (int)$pending['booking_id'] ?>">Booking #<?= (int)$pending['booking_id'] ?>: <?= e($pending['kind'] === 'review' ? 'Submit your review' : 'View unacknowledged ' . $pending['kind']) ?></a>
        <?php if ($pending['late'] && in_array($pending['kind'], ['completion','cash'], true)): ?>
          <form method="POST" action="<?= BASE_URL ?>/api/booking.php">
            <input type="hidden" name="action" value="escalate_pending_ack"><input type="hidden" name="id" value="<?= (int)$pending['booking_id'] ?>">
            <input type="hidden" name="ack_kind" value="<?= e($pending['kind']) ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
            <input type="hidden" name="redirect_to" value="/worker/dashboard.php?booking_id=<?= (int)$pending['booking_id'] ?>">
            <button type="submit" class="btn btn-outline-danger btn-sm">Request administrator review</button>
          </form>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>
<?php $errorFlash = getFlash('error'); if ($errorFlash): ?><div class="alert alert-danger" role="alert"><?= e($errorFlash) ?></div><?php endif; ?>

<script>
window.FIXITPRO_CSRF_TOKEN = '<?= csrf() ?>';
window.FIXITPRO_BASE_URL = '<?= BASE_URL ?>';
window.FIXITPRO_SERVER_NOW_MS = <?= (int)floor(microtime(true) * 1000) ?>;
</script>

<!-- Native HTML5 Audio Chime with base64 2-tone bell chime -->
<audio id="dispatchChimeAudio" preload="auto">
  <source src="data:audio/wav;base64,UklGRnoGAABXQVZFZm10IBAAAAABAAEAQB8AAEAfAAABAAgAZGF0YVYGAACBhYqFb210eYmSkpucnp6fnqGjpKWmpqeqqqurq6ytrq2urq2tra6trq2tra2tra2traysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKys" type="audio/wav">
</audio>

<div id="dispatchStatus" class="alert alert-warning alert-persistent" role="status" hidden></div><!-- Incoming Job Modal: stored booking deadline -->
<style>
#incomingJobModal:not(.active) { visibility:hidden; }
#incomingJobModal .dispatch-modal-card { width:min(1100px, 96vw); max-width:1100px; max-height:92vh; display:flex; flex-direction:column; }
#dispatchComparison { overflow:auto; min-height:0; padding:1.25rem; background:var(--bg-secondary); color:var(--text-primary); }
.dispatch-comparison-notice { display:flex; align-items:center; gap:0.5rem; padding:0.625rem 0.875rem; margin-bottom:1rem; background:var(--bg-card); border:1px solid var(--border); border-radius:var(--radius-md); font-size:0.875rem; color:var(--text-secondary); }
#dispatchComparisonSlot #incoming-requests { background:transparent; border:none; padding:0; margin:0; box-shadow:none; }
#dispatchComparisonSlot #incoming-requests > .flex-between { display:none; }
#dispatchDetail { overflow:auto; min-height:0; }

#dispatchComparisonSlot .offer-comparison-grid { display:grid; grid-template-columns:minmax(0,1fr); gap:1rem; }
#dispatchComparisonSlot .booking-card { min-width:0; overflow-wrap:anywhere; display:grid; grid-template-areas:"details" "deadline" "actions"; grid-template-rows:auto auto auto; gap:1rem; align-items:start; }
#dispatchComparisonSlot .booking-header { grid-area:details; margin:0; }
#dispatchComparisonSlot .offer-deadline { grid-area:deadline; }
#dispatchComparisonSlot .booking-actions, #incomingJobModal .booking-actions { grid-area:actions; display:flex !important; flex-direction:column !important; align-items:stretch !important; justify-content:flex-start !important; gap:0.5rem !important; width:100% !important; align-self:start !important; }
#dispatchComparisonSlot .offer-metadata { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:.15rem 1rem; }
#dispatchComparisonSlot .offer-description { grid-column:1 / -1; }
#dispatchComparisonSlot .booking-actions > .btn, #dispatchComparisonSlot .booking-actions > button, #dispatchComparisonSlot .booking-actions > a, #incomingJobModal .booking-actions > .btn, #incomingJobModal .booking-actions > button, #incomingJobModal .booking-actions > a { width:100% !important; min-height:44px !important; height:auto !important; flex:0 0 auto !important; box-sizing:border-box !important; margin:0 !important; display:inline-flex !important; align-items:center !important; justify-content:center !important; text-align:center !important; white-space:normal !important; padding:0.625rem 1rem !important; font-size:0.875rem !important; line-height:1.25 !important; }
#dispatchComparisonSlot .booking-actions-secondary, #incomingJobModal .booking-actions-secondary { display:grid !important; grid-template-columns:1fr 1fr !important; gap:0.5rem !important; width:100% !important; flex:0 0 auto !important; }
#dispatchComparisonSlot .booking-header { align-items:flex-start; gap:.75rem; }
#dispatchComparisonSlot .booking-header > div { min-width:0; flex:1 1 auto; }
#dispatchComparisonSlot .booking-meta { margin-top:.35rem; }
#incomingJobModal [hidden] { display:none !important; }
@media (min-width:900px) { #dispatchComparisonSlot .booking-card { grid-template-columns:minmax(0,1fr) 260px; grid-template-rows:auto 1fr; grid-template-areas:"details actions" "deadline actions"; column-gap:1.5rem; align-items:start; } }
@media (max-width:768px) { .booking-offer-card .booking-meta-row { grid-template-columns:minmax(0,1fr); } #dispatchComparisonSlot .booking-header { flex-direction:column; } #dispatchComparisonSlot .booking-header > div { width:100%; } }
@media (max-width:480px) { #incomingJobModal .dispatch-modal-card { width:calc(100vw - 1rem); max-height:94vh; } #dispatchComparison { padding:.75rem; } #incomingJobModal .booking-offer-card { padding:.875rem; } #dispatchComparisonSlot .booking-actions-secondary, #incomingJobModal .booking-actions-secondary { grid-template-columns:1fr !important; } }
</style>
<div id="incomingJobModal" class="dispatch-modal-overlay" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="dispatchModalTitle">
  <div class="dispatch-modal-card">
    <div class="dispatch-modal-header" style="flex-wrap:wrap;gap:.5rem;">
      <span class="dispatch-badge" id="dispatchModalTitle">
        <span class="dispatch-pulse-dot"></span>
        Incoming Requests
      </span>
      <button type="button" id="btnDispatchClose" class="btn btn-ghost btn-sm" aria-label="Close request popup">Close</button><div class="dispatch-timer-box" id="dispatchDetailTimer" hidden>
        <span class="dispatch-timer-val" id="modalTimerVal">—</span>
        <span class="dispatch-timer-lbl">Remaining</span>
      </div>
    </div>
    
    <p id="dispatchModalStatus" role="status" style="padding:0 1.5rem;color:var(--text-secondary)"></p>
    <div id="dispatchComparison"><div class="dispatch-comparison-notice"><?= svgIcon('alert', 16, 'icon-sm') ?> <span>Compare incoming requests before choosing. Each request has its own response deadline.</span></div><div id="dispatchComparisonSlot"></div></div>
    <div id="dispatchDetail" hidden><button type="button" id="btnDispatchBack" class="btn btn-ghost btn-sm" style="margin:1rem 1.5rem 0">Back to requests</button>
    <div class="dispatch-modal-body">
      <div class="dispatch-service-row">
        <div class="dispatch-service-icon" id="modalServiceIcon">
          <?= svgIcon('wrench', 28) ?>
        </div>
        <div class="dispatch-service-info">
          <h3 id="modalServiceName">Plumbing Service</h3>
          <p>Requested by <strong id="modalClientName" style="color:var(--text-primary);">Client</strong></p>
        </div>
      </div>

      <div class="dispatch-details-grid">
        <div class="dispatch-detail-item">
          <span class="dispatch-detail-lbl">Service Time</span>
          <span class="dispatch-detail-val" id="modalScheduledTime">Immediate Request</span>
        </div>
        <div class="dispatch-detail-item">
          <span class="dispatch-detail-lbl">Estimated Fee</span>
          <span class="dispatch-detail-val dispatch-fee-highlight" id="modalEstimatedFee">₱350.00</span>
        </div>
        <div class="dispatch-detail-item">
          <span class="dispatch-detail-lbl">Estimated duration</span>
          <span class="dispatch-detail-val" id="modalDuration">Not available</span>
        </div>
        <div class="dispatch-detail-item">
          <span class="dispatch-detail-lbl">Approximate distance</span>
          <span class="dispatch-detail-val" id="modalDistance">Not available</span>
        </div>
        <div class="dispatch-detail-item full-width">
          <span class="dispatch-detail-lbl">Request submitted</span>
          <span class="dispatch-detail-val" id="modalSubmitted">Not available</span>
        </div>
        <div class="dispatch-detail-item full-width">
          <span class="dispatch-detail-lbl">Location (Street / Barangay)</span>
          <span class="dispatch-detail-val" id="modalAddress">
            <?= svgIcon('pin', 16) ?> <span id="modalAddressText">Bacolod City</span>
          </span>
        </div>
        <div class="dispatch-detail-item full-width" id="modalNotesRow" style="display:none;">
          <span class="dispatch-detail-lbl">Customer Notes</span>
          <span class="dispatch-detail-val" id="modalNotes" style="font-size:0.85rem;color:var(--text-secondary);font-weight:400;"></span>
        </div>
      </div>
    </div>

    <div class="dispatch-modal-actions">
      <button type="button" id="btnDispatchAccept" class="btn-dispatch-accept">
        <?= svgIcon('checkmark', 18) ?> Accept Job
      </button>
      <button type="button" id="btnDispatchDecline" class="btn-dispatch-decline">
        Decline
      </button>
    </div>
    </div>
  </div>
</div>

<?php if ($selectedBookingId > 0 && !$activeJob): ?>
<p class="alert alert-info alert-persistent" role="status">This selected booking has ended. Its review and settlement records remain available below. Location sharing from this page is stopped. <a href="<?= BASE_URL ?>/worker/dashboard.php">Open the current job dashboard</a>.</p>
<?php elseif (count($activeSessions) > 1): ?>
<p class="alert alert-warning alert-persistent" role="status">Conflicting active jobs need review. Location sharing is paused; contact support before starting another job.</p>
<?php endif; ?>
<?php if ($selectedJobUpdate && in_array($selectedJobUpdate['status'], ['reschedule_requested', 'completed'], true)): ?>
<section class="card mb-3" aria-labelledby="selected-job-update">
  <h2 id="selected-job-update">Booking #<?= (int)$selectedJobUpdate['id'] ?> · <?= $selectedJobUpdate['status'] === 'completed' ? 'Work complete' : 'Waiting for customer response' ?></h2>
  <?php if ($selectedJobUpdate['status'] === 'reschedule_requested'): ?>
    <p>Original time: <?= e(date('M d, g:i A', strtotime($selectedJobUpdate['scheduled_at']))) ?>.
    Proposed time: <?= e(date('M d, g:i A', strtotime($selectedJobUpdate['proposed_time']))) ?> (Philippine time).</p>
    <p>The customer needs to accept the proposed time before you can proceed. Check the booking before starting travel.</p>
    <?php if (!empty($selectedJobUpdate['proposal_expires_at'])): ?>
      <p>Proposal expires <?= e(date('M d, g:i A', strtotime($selectedJobUpdate['proposal_expires_at']))) ?> (Philippine time).</p>
    <?php endif; ?>
  <?php else: ?>
    <p>Work is recorded as complete. <?= ($selectedJobUpdate['booking_model'] ?? 'legacy_hourly') === 'specific_quote' ? 'Review the mutually approved cash settlement and report actual cash received below.' : 'Cash payment is arranged directly with the customer; record the actual cash received below so the customer can acknowledge it.' ?></p>
    <?php if ($paymentInstalled && ($selectedJobUpdate['booking_model'] ?? 'legacy_hourly') !== 'specific_quote'): ?>
      <div style="display:flex;align-items:center;justify-content:space-between;gap:.75rem;flex-wrap:wrap;padding:.75rem 0;border-top:1px solid var(--border);margin-top:.5rem;">
        <div style="display:flex;align-items:center;gap:.5rem;flex-wrap:wrap;">
          <?= paymentStatusBadge($selectedJobPayment['status'] ?? null) ?>
          <?php if ($selectedJobPayment && $selectedJobPayment['reported_amount'] !== null): ?>
            <strong class="payment-money">
              <?= $selectedJobPayment['status'] === 'confirmed' ? 'Confirmed cash: ' : 'Reported cash: ' ?>₱<?= number_format((float)($selectedJobPayment['status'] === 'confirmed' ? $selectedJobPayment['confirmed_amount'] : $selectedJobPayment['reported_amount']), 2) ?>
            </strong>
          <?php endif; ?>
        </div>
        <div style="display:flex;align-items:center;gap:.5rem;flex-wrap:wrap;">
          <?php
            $btnText = !$selectedJobPayment
              ? 'Record Cash Payment'
              : (in_array($selectedJobPayment['status'], ['confirmed', 'disputed'], true) ? 'View Cash Record' : 'Update Cash Payment');
            renderWorkerPaymentModal($pdo, $selectedJobUpdate, $selectedJobPayment, '/worker/dashboard.php?booking_id=' . (int)$selectedJobUpdate['id'] . '#selected-job-update', $btnText, 'btn btn-sm btn-primary');
          ?>
          <a href="<?= BASE_URL ?>/worker/reports.php#completed-jobs" class="btn btn-sm btn-ghost">View completed jobs</a>
        </div>
      </div>
    <?php else: ?>
      <a href="<?= BASE_URL ?>/worker/reports.php#completed-jobs">View completed jobs</a>
    <?php endif; ?>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php
$renderWorkerSettlementPanel = static function (array $job) use ($pdo): void {
  if (!SpecificQuoteTravelService::enabled($pdo) || !SpecificQuoteSettlementService::schemaReady($pdo)
      || ($job['booking_model'] ?? 'legacy_hourly') !== 'specific_quote'
      || !in_array(($job['status'] ?? ''), ['completed','in_progress','cancelled'], true)
      || empty($job['accepted_quotation_id'])) {
    return;
  }
  $wSettlement = SpecificQuoteSettlementService::latestForBooking($pdo, (int)$job['id']);
  $wPayment = PaymentAcknowledgmentService::installed($pdo) ? PaymentAcknowledgmentService::getForBooking($pdo, (int)$job['id']) : null;
  $jid = (int)$job['id'];
  $quoteStmt = $pdo->prepare('SELECT total_amount FROM booking_quotations WHERE id=? AND booking_id=?');
  $quoteStmt->execute([(int)$job['accepted_quotation_id'], $jid]);
  $quoteTotal = $quoteStmt->fetchColumn();
  $wAcceptedQuoteTotal = is_numeric($quoteTotal) ? number_format((float)$quoteTotal, 2, '.', '') : null;
?>
  <div class="card worker-settlement-panel specific-settlement-panel">
    <strong>Cash Settlement &amp; Payment (Booking #<?= $jid ?>)</strong>
    <?php if (!$wSettlement || $wSettlement['status'] === 'rejected'): ?>
      <?php if ($wAcceptedQuoteTotal !== null): ?>
        <form class="settlement-proposal-form" data-settlement-form data-quote-total="<?= e($wAcceptedQuoteTotal) ?>" data-full-note="Full agreed quotation" method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.65rem;">
          <input type="hidden" name="action" value="propose_settlement"><input type="hidden" name="id" value="<?= $jid ?>">
          <input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="redirect_to" value="/worker/dashboard.php?booking_id=<?= $jid ?>">
          <label style="display:grid;gap:.3rem;font-size:.82rem;">Settlement type
            <select class="form-control" name="settlement_type"><option value="full">Full agreed quotation</option><option value="partial">Partial completion</option><option value="disputed_adjustment">Disputed work adjustment</option><option value="withdrawal_adjustment">Withdrawal adjustment</option></select>
          </label>
          <label class="specific-settlement-total" style="display:grid;gap:.3rem;font-size:.82rem;">Proposed cash amount (PHP)
            <input type="number" step="0.01" min="0" class="form-control settlement-proposal-amount" name="settlement_amount" value="<?= e($wAcceptedQuoteTotal) ?>" readonly required aria-describedby="settlement-amount-help-<?= $jid ?>">
            <small id="settlement-amount-help-<?= $jid ?>" class="settlement-form-helper" data-settlement-amount-help>Automatically matched to your accepted quotation total.</small>
          </label>
          <label style="display:grid;gap:.3rem;font-size:.82rem;">Adjustment notes
            <input type="text" class="form-control" name="reason" minlength="5" maxlength="1000" aria-describedby="settlement-notes-help-<?= $jid ?>">
            <small id="settlement-notes-help-<?= $jid ?>" class="settlement-form-helper" data-settlement-notes-help>Optional for the full agreed quotation. If left blank, “Full agreed quotation” will be recorded.</small>
          </label>
          <button type="submit" class="btn btn-primary btn-sm">Propose Cash Settlement</button>
        </form>
      <?php else: ?>
        <p class="alert alert-warning" role="status" style="margin:0;">The accepted quotation total is unavailable, so a settlement proposal cannot be prepared.</p>
      <?php endif; ?>
    <?php elseif ($wSettlement['status'] === 'proposed' && $wSettlement['proposed_by_role'] === 'customer'): ?>
      <div>Customer proposed ₱<?= number_format((float)$wSettlement['proposed_settlement_amount'], 2) ?> (<?= e($wSettlement['adjustment_notes']) ?>)</div>
      <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:flex;gap:.4rem;">
        <input type="hidden" name="action" value="approve_settlement"><input type="hidden" name="id" value="<?= $jid ?>">
        <input type="hidden" name="settlement_id" value="<?= (int)$wSettlement['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="redirect_to" value="/worker/dashboard.php?booking_id=<?= $jid ?>">
        <button type="submit" class="btn btn-primary btn-sm">Approve Cash Settlement</button>
      </form>
    <?php elseif (in_array($wSettlement['status'], ['approved','admin_resolved'], true)): ?>
      <?php $automaticSettlement = str_starts_with((string)$wSettlement['adjustment_notes'], 'Automatically established'); ?>
      <div><?= $automaticSettlement ? 'Final payable amount established automatically' : 'Approved settlement' ?>: ₱<?= number_format((float)$wSettlement['approved_settlement_amount'], 2) ?></div>
      <?php if ((float)$wSettlement['approved_settlement_amount'] <= 0): ?>
        <div role="status">Zero-amount settlement approved: no cash is payable and no payment acknowledgment is required.</div>
      <?php elseif ($wPayment && ($wPayment['status'] ?? '') === 'disputed'): ?>
        <div class="alert alert-warning" role="status" style="margin:0;">Cash payment is under discrepancy review and cannot be modified.</div>
      <?php elseif (!$wPayment || in_array(($wPayment['status'] ?? ''), ['not_received','pending_customer'], true)): ?>
        <form method="POST" action="<?= BASE_URL ?>/api/payment_acknowledgment.php" style="display:flex;gap:.4rem;align-items:end;flex-wrap:wrap;">
          <input type="hidden" name="action" value="record_cash"><input type="hidden" name="booking_id" value="<?= $jid ?>">
          <input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="redirect_to" value="/worker/dashboard.php?booking_id=<?= $jid ?>">
          <input type="number" step="0.01" min="0.01" class="form-control" name="reported_amount" value="<?= e((string)$wSettlement['approved_settlement_amount']) ?>" required style="width:8rem;">
          <button type="submit" class="btn btn-secondary btn-sm">Record Cash Received</button>
        </form>
      <?php elseif ($wPayment && ($wPayment['status'] ?? '') === 'confirmed'): ?>
        <div role="status">Cash payment mutually acknowledged: ₱<?= number_format((float)$wPayment['confirmed_amount'], 2) ?>.</div>
      <?php endif; ?>
    <?php else: ?>
      <div>Settlement status: <?= e($wSettlement['status']) ?></div>
    <?php endif; ?>
  </div>
<?php }; ?>
<?php if ($selectedJobUpdate) { renderBookingCancellation($pdo, $selectedJobUpdate, 'worker', (int)$user['id']); $renderWorkerSettlementPanel($selectedJobUpdate); renderSpecificQuoteReviewPanel($pdo, $selectedJobUpdate, 'worker', (int)$user['id'], '/worker/dashboard.php?booking_id=' . (int)$selectedJobUpdate['id']); } ?>

<!-- Active Job Handoff Section (Simplified View) -->
<div id="activeJobHandoffSection" class="active-job-handoff-card<?= $activeJobIsSpecificQuote ? ' specific-quote-workflow-card' : '' ?>" style="<?= $activeJob ? 'display:block;' : 'display:none;' ?>">
  <?php if ($activeJob && $activeJobIsSpecificQuote):
    $wActivePay = (($activeJob['status'] ?? '') === 'completed' && $paymentInstalled)
      ? PaymentAcknowledgmentService::getForBooking($pdo, (int)$activeJob['id'])
      : null;
    $wPayStatus = (string)($wActivePay['status'] ?? '');
  ?>
  <?= renderBookingLifecycleStepper($activeJob, ROLE_WORKER, [
    'readiness_requested' => !empty($activeTravelAuth['readiness_requested_at']) && empty($activeTravelAuth['readiness_confirmed_at']),
    'safety_confirmed' => !empty($activeTravelAuth['safety_verified_at']),
    'viewer_safety_confirmed' => !empty($activeTravelAuth['worker_safety_acknowledged_at']),
    'completion_reported' => ($activeTravelAuth['completion_status'] ?? '') === 'submitted',
    'completion_disputed' => ($activeTravelAuth['completion_status'] ?? '') === 'disputed',
    'viewer_cash_confirmed' => in_array($wPayStatus, [PaymentAcknowledgmentService::STATUS_PENDING_CUSTOMER, PaymentAcknowledgmentService::STATUS_CONFIRMED], true),
    'both_cash_confirmed' => $wPayStatus === PaymentAcknowledgmentService::STATUS_CONFIRMED,
    'cash_disputed' => $wPayStatus === PaymentAcknowledgmentService::STATUS_DISPUTED,
    'review_url' => BASE_URL . '/worker/dashboard.php?booking_id=' . (int)$activeJob['id'],
  ]) ?>
  <?php endif; ?>
  <div class="active-job-header">
    <div>
      <div class="active-job-status-pill">
        <?= svgIcon('wrench', 16) ?> <span id="activeJobStatusText" aria-live="polite" aria-atomic="true"><?= e($activeJobStatusLabel) ?></span>
      </div>
      <h2 style="margin:0.5rem 0 0.2rem;font-size:1.25rem;font-weight:700;color:var(--text-primary);">
        <span id="activeJobServiceName"><?= $activeJob ? e($activeJob['cat_name']) : 'Service' ?></span> · <span id="activeJobCustomerName"><?= $activeJob ? e($activeJob['customer_name']) : 'Customer' ?></span>
      </h2>
      <?php if ($activeJob): ?><small id="selectedJobIdentity">Booking #<?= (int)$activeJob['id'] ?> · <?= $activeSessions && (int)$activeSessions[0]['id'] === (int)$activeJob['id'] ? 'Active job' : 'Selected appointment' ?></small><?php endif; ?>
      <div style="font-size:0.875rem;color:var(--text-secondary);display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-top:0.35rem;">
        <span id="activeJobScheduledAt"><?= $activeJob ? date('D, M j · g:i A', strtotime($activeJob['scheduled_at'])) : '' ?></span>
        <span id="activeJobEstimate"><?php if ($activeJob && $activeJobIsSpecificQuote): ?>Agreed quotation: ₱<?= number_format((float)($activeJob['display_total'] ?? 0), 2) ?><?= !empty($activeJob['estimated_duration_minutes']) ? ' · ' . (int)$activeJob['estimated_duration_minutes'] . ' min' : '' ?><?php elseif ($activeJob && $activeJob['estimated_duration_hours'] !== null): ?>Estimated work: <?= (int)$activeJob['estimated_duration_hours'] ?> hours · Est. ₱<?= number_format((float)$activeJob['estimated_labor_cost'], 2) ?><?php endif; ?></span>
        <a href="<?= $activeJob && !empty($activeJob['customer_phone']) ? 'tel:' . e((string)$activeJob['customer_phone']) : '#' ?>" id="activeJobPhoneLink" style="<?= $activeJob && !empty($activeJob['customer_phone']) ? '' : 'display:none;' ?>;color:var(--color-primary);font-weight:600;text-decoration:none;font-variant-numeric:tabular-nums;" title="Call <?= $activeJob && !empty($activeJob['customer_phone']) ? e((string)$activeJob['customer_phone']) : '' ?>">
          <span id="activeJobPhoneText"><?= $activeJob && !empty($activeJob['customer_phone']) ? e((string)$activeJob['customer_phone']) : '' ?></span>
        </a>
      </div>
    </div>
  </div>

  <!-- Service Destination Address -->
  <div class="active-job-location-box">
    <div style="display:flex;align-items:flex-start;gap:0.75rem;min-width:0;flex:1 1 280px;">
      <div style="color:var(--color-primary);margin-top:2px;flex-shrink:0;"><?= svgIcon('pin', 22) ?></div>
      <div>
        <div style="font-size:0.75rem;text-transform:uppercase;font-weight:700;color:var(--text-muted);letter-spacing:0.04em;">Service Destination Address</div>
        <div id="activeJobAddress" style="font-size:1rem;font-weight:600;color:var(--text-primary);margin-top:2px;word-break:break-word;">
          <?= $activeJob ? e($activeJob['address']) : 'Bacolod City' ?>
        </div>
      </div>
    </div>
  </div>

  <div class="active-job-gps-row">
    <p id="workerGpsStatus" role="status" class="active-job-gps-text"></p>
    <button id="workerGpsRetry" type="button" class="btn btn-outline btn-sm" hidden>Retry location access</button>
    <?php if ($activeTravelBookingId): ?><small style="display:block;color:var(--text-secondary);font-size:0.8125rem;margin-top:0.375rem;">Use the in-app route map below during travel so your live GPS stays active for the customer.</small><?php endif; ?>
  </div>

  <?php if ($hasWorkerTravelCoords): ?>
  <style>
    .worker-travel-map-shell {
      position: relative;
      border: 1px solid var(--border);
      border-radius: var(--radius-lg, 16px);
      overflow: hidden;
      background: var(--bg-secondary);
      margin-bottom: 1rem;
    }
    #workerTravelMap {
      width: 100%;
      height: 300px;
      z-index: 1;
    }
    .worker-map-hud-stack {
      position: absolute;
      top: 0.75rem;
      left: 0.75rem;
      z-index: 500;
      display: flex;
      flex-direction: column;
      align-items: flex-start;
      gap: 0.4rem;
      max-width: calc(100% - 10.5rem);
      pointer-events: none;
    }
    .worker-geofence-badge,
    .worker-route-eta-badge {
      display: inline-flex;
      align-items: center;
      gap: 0.4rem;
      padding: 0.35rem 0.75rem;
      border-radius: 9999px;
      background: var(--bg-card);
      border: 1px solid var(--border);
      color: var(--text-primary);
      font-size: 0.75rem;
      font-weight: 600;
      font-variant-numeric: tabular-nums;
      box-shadow: var(--shadow-sm);
      max-width: 100%;
      pointer-events: auto;
    }
    .worker-geofence-badge.outside { border-color: #EA580C; }
    .worker-geofence-badge.inside { border-color: #059669; color: #059669; }
    [data-theme="dark"] .worker-geofence-badge.inside { color: #34D399; }
    .worker-geofence-badge .geofence-dot {
      width: 8px;
      height: 8px;
      border-radius: 50%;
      flex-shrink: 0;
      background: #EA580C;
    }
    .worker-geofence-badge.inside .geofence-dot { background: #059669; }
    .worker-route-eta-badge[hidden] { display: none; }
    .worker-map-controls {
      position: absolute;
      top: 0.75rem;
      right: 0.75rem;
      z-index: 500;
      display: flex;
      align-items: center;
      gap: 0.4rem;
    }
    .worker-map-recenter-btn {
      min-width: 44px;
      height: 44px;
      border-radius: 9999px;
      border: 1px solid var(--border);
      background: var(--bg-card);
      color: var(--text-primary);
      box-shadow: var(--shadow-md);
      display: inline-flex;
      align-items: center;
      justify-content: center;
      cursor: pointer;
    }
    .worker-map-expand-btn {
      display: none;
      min-height: 44px;
      padding: 0 0.9rem;
      border-radius: 9999px;
      border: 1px solid var(--border);
      background: var(--bg-card);
      color: var(--text-primary);
      box-shadow: var(--shadow-md);
      font-size: 0.8rem;
      font-weight: 600;
      cursor: pointer;
      align-items: center;
    }
    .worker-travel-dest-pin {
      position: relative;
      width: 18px;
      height: 18px;
      border-radius: 50%;
      border: 3px solid #FFFFFF;
      background: #EA580C;
      box-shadow: 0 2px 6px rgba(15, 23, 42, 0.28);
    }
    .worker-travel-self-pin {
      position: relative;
      width: 18px;
      height: 18px;
      border-radius: 50%;
      border: 3px solid #FFFFFF;
      background: #0284C7;
      box-shadow: 0 2px 6px rgba(15, 23, 42, 0.28);
    }
    .worker-travel-self-pin::after {
      content: '';
      position: absolute;
      inset: -5px;
      border-radius: 50%;
      border: 2px solid #0284C7;
      animation: workerSelfPulse 1.6s cubic-bezier(0.22, 1, 0.36, 1) infinite;
      pointer-events: none;
    }
    @keyframes workerSelfPulse {
      0% { transform: scale(0.95); opacity: 0.75; }
      75%, 100% { transform: scale(1.65); opacity: 0; }
    }
    @media (prefers-reduced-motion: reduce) {
      .worker-travel-self-pin::after { animation: none !important; }
    }
    @media (max-width: 768px) {
      #workerTravelMap { height: clamp(210px, 32vh, 280px); }
      .worker-travel-map-shell.is-map-expanded #workerTravelMap { height: 62vh; }
      .worker-map-expand-btn { display: inline-flex; }
    }
  </style>
  <div class="worker-travel-map-shell" id="workerTravelMapShell">
    <div id="workerTravelMap" class="skeleton" aria-label="In-app travel route map"></div>
    <div class="worker-map-hud-stack">
      <div class="worker-geofence-badge outside" id="workerGeofenceBadge" role="status" aria-live="polite">
        <span class="geofence-dot" aria-hidden="true"></span>
        <span id="workerGeofenceText"><?= (int)round($workerArrivalRadiusMeters) ?>m GPS arrival zone</span>
      </div>
      <div class="worker-route-eta-badge" id="workerRouteEtaBadge" hidden>
        <span id="workerRouteEtaText"></span>
      </div>
    </div>
    <div class="worker-map-controls">
      <button type="button" class="worker-map-expand-btn" id="expandWorkerTravelMap" aria-expanded="false">Expand Map</button>
      <button type="button" class="worker-map-recenter-btn" id="recenterWorkerTravelMap" aria-label="Recenter route map" title="Recenter map">
        <?= svgIcon('target', 18) ?>
      </button>
    </div>
  </div>
  <?php endif; ?>

  <?php
    $openWorkerIncidents = SpecificQuoteAccountabilityService::schemaReady($pdo)
      ? SpecificQuoteAccountabilityService::listOpenForUser($pdo, (int)$user['id'])
      : [];
    if ($openWorkerIncidents):
  ?>
  <div class="card" style="padding:1rem;margin-bottom:1rem;" role="region" aria-label="Accountability incidents requiring explanation">
    <strong>Accountability Incidents Requiring Explanation</strong>
    <?php foreach ($openWorkerIncidents as $owi): ?>
      <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.4rem;margin-top:.6rem;">
        <input type="hidden" name="action" value="dispute_incident">
        <input type="hidden" name="id" value="<?= (int)$owi['booking_id'] ?>">
        <input type="hidden" name="incident_id" value="<?= (int)$owi['id'] ?>">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="redirect_to" value="/worker/dashboard.php">
        <label style="font-size:.85rem;">Booking #<?= (int)$owi['booking_id'] ?> (<?= e($owi['incident_type']) ?>): <?= e($owi['reason']) ?>
          <input type="text" class="form-control" name="reason" minlength="5" maxlength="1000" required placeholder="Submit your explanation or justification">
        </label>
        <button type="submit" class="btn btn-secondary btn-sm">Submit Justification / Dispute</button>
      </form>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if ($activeJob && !$activeJobIsSpecificQuote && $activeJob['status'] === 'accepted' && empty($activeJob['travel_started_at'])): ?>
  <div class="pre-travel-check-card" role="region" aria-label="Pre-travel customer readiness recommendation">
    <div class="pre-travel-check-icon" aria-hidden="true">
      <?= svgIcon('phone', 18) ?>
    </div>
    <div class="pre-travel-check-body">
      <strong class="pre-travel-check-title">
        Confirm customer readiness before heading out
      </strong>
      <p class="pre-travel-check-desc">
        Calling or chatting with <?= e($activeJob['customer_name']) ?> first ensures someone is at the address, preventing wasted fuel and travel time.
      </p>
      <div class="pre-travel-check-actions">
        <?php if (!empty($activeJob['customer_phone'])): ?>
          <a href="tel:<?= e((string)$activeJob['customer_phone']) ?>" class="btn btn-sm btn-outline pre-travel-action-btn">
            <?= svgIcon('phone', 14) ?> Call <?= e((string)$activeJob['customer_phone']) ?>
          </a>
        <?php endif; ?>
        <a href="<?= BASE_URL ?>/chat.php?booking_id=<?= (int)$activeJob['id'] ?>" class="btn btn-sm btn-ghost pre-travel-action-btn">
          <?= svgIcon('message', 14) ?> Send Message
        </a>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <?php if ($activeJob && $activeJobIsSpecificQuote):
    $wStep = match ((string)($activeJob['status'] ?? '')) {
      'accepted' => 2,
      'arrived' => 3,
      'in_progress' => 4,
      'completed' => 5,
      default => 0,
    };
    if ($wStep > 0):
  ?>
  <div class="lifecycle-stepper" aria-label="Job progress" style="margin-bottom:.85rem;">
    <?php foreach ([1=>'1. Quotation', 2=>'2. Travel & Arrival', 3=>'3. Safety Check', 4=>'4. Work & Completion', 5=>'5. Cash & Review'] as $sNum => $sLabel):
      $sCls = $sNum < $wStep ? 'is-done' : ($sNum === $wStep ? 'is-current' : '');
    ?>
      <div class="lifecycle-step <?= $sCls ?>"><span class="lifecycle-step-num"><?= $sNum < $wStep ? '✓' : $sNum ?></span><span><?= e($sLabel) ?></span></div>
    <?php endforeach ?>
  </div>
  <?php endif; endif; ?>

  <!-- Quick Action Buttons -->
  <div class="active-job-quick-actions">
    <a href="<?= BASE_URL ?>/chat.php<?= $activeJob ? '?booking_id=' . (int)$activeJob['id'] : '' ?>" id="btnActiveJobChat" class="btn btn-outline active-job-action-btn">
      <?= svgIcon('message', 16) ?> Start Chat
    </a>
    
    <?php if ($activeJob && $activeJobIsSpecificQuote): ?>
      <?php $workerQuotesEnabled = BookingPricing::specificQuoteEnabled($pdo); ?>
      <?php if ($workerQuotesEnabled || !empty($activeJob['has_quotations']) || $activeJob['accepted_quotation_id'] !== null): ?>
        <a href="<?= BASE_URL ?>/quotation_requests.php?id=<?= (int)$activeJob['id'] ?>" class="btn btn-primary active-job-action-btn role-worker-quote-action">
          <?= !empty($activeJob['travel_started_at']) ? 'View Accepted Quotation' : ($workerQuotesEnabled ? 'Manage / Revise Quotation' : 'View Quotation (Read-only)') ?>
        </a>
      <?php endif; ?>
      <?php if (($activeJob['status'] ?? '') === 'accepted' && empty($activeJob['travel_started_at']) && strtotime($activeJob['scheduled_at']) > time()): ?>
        <button type="button" onclick="rescheduleBooking(<?= (int)$activeJob['id'] ?>, '<?= csrf() ?>', '<?= e($activeJob['cancellation_policy_version'] ?? '') ?>')" class="btn btn-warning active-job-action-btn btn-booking-reschedule">
          <?= svgIcon('calendar', 16) ?> Propose another time
        </button>
      <?php elseif (($activeJob['status'] ?? '') === 'reschedule_requested'): ?>
        <div class="active-job-flow-area">
          <div class="alert alert-warning" role="status" style="margin:0;">
            <?php if (($activeJob['reschedule_requested_by'] ?? '') === 'customer'): ?>
              <strong>Customer proposed a replacement appointment.</strong>
              Proposed: <strong><?= e(date('M d, Y · g:i A', strtotime($activeJob['proposed_time']))) ?></strong> (Asia/Manila).
              Your current confirmed time and agreed price remain effective until you accept.
              <?php if (!empty($activeJob['proposal_expires_at'])): ?>
                <span>Respond by <?= e(date('M d, Y g:i A', strtotime($activeJob['proposal_expires_at']))) ?>.</span>
              <?php endif; ?>
            <?php else: ?>
              <strong>Your schedule proposal is awaiting the customer.</strong>
              Proposed: <strong><?= e(date('M d, Y · g:i A', strtotime($activeJob['proposed_time']))) ?></strong> (Asia/Manila).
              The original appointment and agreed pricing remain effective until accepted.
              <?php if (!empty($activeJob['proposal_expires_at'])): ?>
                <span>Proposal expires <?= e(date('M d, Y g:i A', strtotime($activeJob['proposal_expires_at']))) ?>.</span>
              <?php endif; ?>
            <?php endif; ?>
          </div>
          <?php if (($activeJob['reschedule_requested_by'] ?? '') === 'customer'): ?>
            <div style="display:flex;gap:.5rem;flex-wrap:wrap;margin-top:.65rem">
              <?php foreach (['accept_reschedule' => 'Accept replacement (recheck availability)', 'reject_reschedule' => 'Reject proposal'] as $scheduleAction => $scheduleLabel): ?>
                <form method="POST" action="<?= e(BASE_URL) ?>/api/booking.php">
                  <input type="hidden" name="action" value="<?= e($scheduleAction) ?>">
                  <input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>">
                  <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                  <input type="hidden" name="redirect_to" value="/worker/dashboard.php?booking_id=<?= (int)$activeJob['id'] ?>">
                  <button type="submit" class="btn <?= $scheduleAction === 'accept_reschedule' ? 'btn-primary' : 'btn-ghost' ?> btn-sm"><?= e($scheduleLabel) ?></button>
                </form>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>
      <?php endif; ?>
      <?php if (($activeJob['status'] ?? '') === 'arrived'): ?>
        <?php if (SpecificQuoteTravelService::safetySchemaReady($pdo) && $activeTravelAuth): ?>
          <div class="alert alert-success specific-status-callout" role="status">Both parties verified arrival. Your arrival and the customer's independent confirmation are recorded. Live travel tracking has ended.</div>
          <div class="specific-verification-grid" aria-label="On-site safety acknowledgment status">
            <div class="specific-verification-item">
              <span>Customer safety</span>
              <strong class="specific-verification-badge <?= !empty($activeTravelAuth['customer_safety_acknowledged_at']) ? 'is-confirmed' : 'is-pending' ?>"><?= !empty($activeTravelAuth['customer_safety_acknowledged_at']) ? 'Acknowledged' : 'Pending' ?></strong>
            </div>
            <div class="specific-verification-item">
              <span>Worker safety</span>
              <strong class="specific-verification-badge <?= !empty($activeTravelAuth['worker_safety_acknowledged_at']) ? 'is-confirmed' : 'is-pending' ?>"><?= !empty($activeTravelAuth['worker_safety_acknowledged_at']) ? 'Acknowledged' : 'Pending' ?></strong>
            </div>
          </div>
          <?php if (empty($activeTravelAuth['worker_safety_acknowledged_at'])): ?>
            <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="margin:.5rem 0;">
              <input type="hidden" name="action" value="acknowledge_worker_safety">
              <input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>">
              <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
              <input type="hidden" name="redirect_to" value="/worker/dashboard.php?booking_id=<?= (int)$activeJob['id'] ?>">
              <p style="font-size:.82rem;margin:0 0 .4rem;">Confirm that the work area appears safe to begin. This does not waive any safety rights or future complaints.</p>
              <button type="submit" class="btn btn-primary btn-sm">Acknowledge On-Site Safety</button>
            </form>
          <?php elseif (empty($activeTravelAuth['safety_verified_at'])): ?>
            <p role="status" style="font-size:.85rem;">Your safety acknowledgment is recorded. Waiting for the customer's independent safety acknowledgment.</p>
          <?php else: ?>
            <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="margin:.5rem 0;">
              <input type="hidden" name="action" value="start">
              <input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>">
              <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
              <input type="hidden" name="redirect_to" value="/worker/dashboard.php?booking_id=<?= (int)$activeJob['id'] ?>">
              <button type="submit" class="btn btn-primary btn-sm">Start Work</button>
            </form>
          <?php endif; ?>
        <?php else: ?>
          <p class="alert alert-success" role="status">Both parties verified arrival. Live travel tracking has ended. Work starts only after the Phase 4C mutual safety acknowledgment is available.</p>
        <?php endif; ?>
        <details class="specific-action-details"><summary class="btn btn-outline-danger btn-sm">Emergency / Safety Withdrawal</summary>
          <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;margin-top:.5rem;">
            <input type="hidden" name="action" value="emergency_withdraw"><input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>">
            <input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="redirect_to" value="/worker/dashboard.php?booking_id=<?= (int)$activeJob['id'] ?>">
            <label>Emergency / safety reason<textarea class="form-control" name="reason" minlength="10" maxlength="1000" required></textarea></label>
            <button type="submit" class="btn btn-danger btn-sm">Confirm Emergency Withdrawal</button>
          </form>
        </details>
      <?php elseif (($activeJob['status'] ?? '') === 'in_progress'): ?>
        <?php if (SpecificQuoteTravelService::completionSchemaReady($pdo) && $activeTravelAuth && !empty($activeJob['accepted_quotation_id'])): ?>
        <?php
require_once __DIR__.'/../includes/work_day_view.php';
if (!empty($activeJob['accepted_quotation_id'])) showWorkDays(BookingWorkDays::rows($pdo,(int)$activeJob['id'],(int)$activeJob['accepted_quotation_id']),'Project progress',$activeJob['status']==='cancelled');
?>
  <?php $agreedServices = SpecificQuoteTravelService::agreedServices($pdo, (int)$activeJob['id'], (int)$activeJob['accepted_quotation_id']); ?>
          <?php $pendingDays=BookingWorkDays::pending($pdo,$activeJob); ?>
          <?php if (count($pendingDays)>1): ?>
            <form method="post" action="<?= BASE_URL ?>/api/booking.php">
              <input type="hidden" name="action" value="finish_work_day">
              <input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>">
              <input type="hidden" name="day_id" value="<?= (int)$pendingDays[0]['id'] ?>">
              <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
              <label>Today's progress<textarea class="form-control" name="progress_notes" required maxlength="1000"></textarea></label>
              <p>Next visit · <?= e(date('M j, g:i A',strtotime($pendingDays[1]['scheduled_at']))) ?></p>
              <button class="btn btn-primary">Finish workday</button>
            </form>
          <?php elseif (($activeTravelAuth['completion_status'] ?? 'none') === 'none'): ?>
            <form class="worker-itemized-completion-form specific-completion-report" method="POST" action="<?= BASE_URL ?>/api/booking.php" enctype="multipart/form-data" style="display:grid;gap:.6rem;margin:.5rem 0;">
              <input type="hidden" name="action" value="submit_completion_report">
              <input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>">
              <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
              <input type="hidden" name="redirect_to" value="/worker/dashboard.php?booking_id=<?= (int)$activeJob['id'] ?>">
              <?php if (SpecificQuoteTravelService::partialQuantitySchemaReady($pdo)): ?>
                <input type="hidden" name="completion_details_version" value="1">
              <?php endif; ?>
              <strong>Itemized Completion Report (Agreed Services)</strong>
              <?php foreach ($agreedServices as $svc): $sid = (int)$svc['service_id']; ?>
                <div class="completion-service-card">
                  <div><strong><?= e($svc['service_name_snapshot']) ?></strong> (<?= e(formatServiceQuantityLabel($svc['approved_quantity'], (string)$svc['quantity_unit'])) ?>)</div>
                  <label style="font-size:.82rem;">Status
                    <select class="form-control" name="service_outcomes[<?= $sid ?>][status]" required>
                      <option value="completed">Completed</option>
                      <?php if (SpecificQuoteTravelService::partialQuantitySchemaReady($pdo)): ?>
                        <option value="partially_completed">Partially completed</option>
                      <?php endif; ?>
                      <option value="not_completed">Not completed</option>
                    </select>
                  </label>
                  <?php if (SpecificQuoteTravelService::partialQuantitySchemaReady($pdo) && $svc['pricing_method'] === 'unit_based'): ?>
                    <label style="font-size:.82rem;">Actual quantity completed (only required for partial completion)
                      <input type="number" step="0.001" min="0" max="<?= e((string)$svc['approved_quantity']) ?>" class="form-control" name="service_outcomes[<?= $sid ?>][completed_quantity]" inputmode="decimal">
                    </label>
                  <?php elseif (SpecificQuoteTravelService::partialQuantitySchemaReady($pdo) && $svc['pricing_method'] === 'fixed'): ?>
                    <label style="font-size:.82rem;">Completed scope (only required for partial completion)
                      <textarea class="form-control" name="service_outcomes[<?= $sid ?>][completed_scope]" rows="3" maxlength="1000"></textarea>
                    </label>
                    <label style="font-size:.82rem;">Incomplete scope (only required for partial completion)
                      <textarea class="form-control" name="service_outcomes[<?= $sid ?>][incomplete_scope]" rows="3" maxlength="1000"></textarea>
                    </label>
                    <label style="font-size:.82rem;">Explicit fixed labor amount proposed for the completed scope (PHP)
                      <input type="number" step="0.01" min="0" max="<?= e((string)$svc['agreed_labor_amount']) ?>" class="form-control" name="service_outcomes[<?= $sid ?>][fixed_labor_adjustment]" inputmode="decimal">
                    </label>
                  <?php endif; ?>
                  <label style="font-size:.82rem;">Notes / Reason (required if not completed, min 5 chars)
                    <input type="text" class="form-control" name="service_outcomes[<?= $sid ?>][reason]" maxlength="1000" placeholder="Reason if incomplete or optional service note">
                  </label>
                </div>
              <?php endforeach; ?>
              <label style="font-size:.82rem;">Overall completion notes<textarea class="form-control" name="completion_notes" rows="3" maxlength="2000"></textarea></label>
              <label class="completion-proof-upload">Completion proof photo <span>Required · JPG, PNG, or WebP</span>
                <input type="file" class="form-control specific-completion-proof-input" name="proof_image" accept="image/jpeg,image/png,image/webp" capture="environment" required>
              </label>
              <div class="specific-completion-proof-preview" hidden aria-live="polite">
                <img src="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 1 1'/%3E" alt="Preview of completion proof photo" class="specific-completion-proof-image">
                <p class="specific-completion-proof-name"></p>
              </div>
              <button type="submit" class="btn btn-primary btn-sm">Submit Itemized Completion Report</button>
            </form>
            <?php if (BookingPricing::specificQuoteEnabled($pdo)): ?>
              <div style="margin:.4rem 0;">
                <a href="<?= BASE_URL ?>/quotation_requests.php?id=<?= (int)$activeJob['id'] ?>#on-site-variation" class="btn btn-outline btn-sm">Propose On-Site Variation</a>
              </div>
            <?php endif; ?>
          <?php elseif ($activeTravelAuth['completion_status'] === 'submitted'): ?>
            <div class="alert alert-info" role="status">Itemized completion report submitted. Waiting for the customer's independent confirmation.</div>
          <?php elseif ($activeTravelAuth['completion_status'] === 'disputed'): ?>
            <div class="alert alert-warning" role="status">Customer disputed completion: <?= e((string)$activeTravelAuth['customer_completion_dispute_reason']) ?></div>
          <?php endif; ?>
        <?php else: ?>
          <div class="alert alert-info" role="status">Work is in progress on the agreed quotation services.</div>
        <?php endif; ?>
        <details class="specific-action-details"><summary class="btn btn-outline-danger btn-sm">Emergency / Safety Withdrawal</summary>
          <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;margin-top:.5rem;">
            <input type="hidden" name="action" value="emergency_withdraw"><input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>">
            <input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="redirect_to" value="/worker/dashboard.php?booking_id=<?= (int)$activeJob['id'] ?>">
            <label>Emergency / safety reason<textarea class="form-control" name="reason" minlength="10" maxlength="1000" required></textarea></label>
            <button type="submit" class="btn btn-danger btn-sm">Confirm Emergency Withdrawal</button>
          </form>
        </details>
      <?php endif; ?>
      <?php if ($activeJob) $renderWorkerSettlementPanel($activeJob); ?>
      <?php if ($specificTravelEnabled && SpecificQuoteAccountabilityService::schemaReady($pdo)): ?>
        <?php
          $workerIncidents = SpecificQuoteAccountabilityService::listForBooking($pdo, (int)$activeJob['id']);
          $wGracePassed = !empty($activeJob['scheduled_at']) && time() >= strtotime((string)$activeJob['scheduled_at']) + 900;
        ?>
        <?php if (in_array(($activeJob['status'] ?? ''), ['accepted','arrived'], true) && $wGracePassed && (!empty($activeJob['travel_started_at']) || ($activeTravelAuth && !empty($activeTravelAuth['worker_arrival_confirmed_at'])))): ?>
          <details class="specific-action-details" style="margin-top:.5rem;">
            <summary class="btn btn-outline-danger btn-sm">Report Customer No-Show</summary>
            <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;margin-top:.5rem;">
              <input type="hidden" name="action" value="report_no_show"><input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>">
              <input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="redirect_to" value="/worker/dashboard.php?booking_id=<?= (int)$activeJob['id'] ?>">
              <label>Customer no-show details (min 10 chars)<textarea class="form-control" name="reason" minlength="10" maxlength="1000" required rows="3"></textarea></label>
              <button type="submit" class="btn btn-danger btn-sm">Submit Customer No-Show Report</button>
            </form>
          </details>
        <?php endif; ?>
        <?php foreach ($workerIncidents as $wi): if ((int)$wi['user_id'] === (int)$user['id'] && $wi['status'] === 'reported'): ?>
          <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.4rem;margin-top:.5rem;">
            <input type="hidden" name="action" value="dispute_incident"><input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>"><input type="hidden" name="incident_id" value="<?= (int)$wi['id'] ?>">
            <input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="redirect_to" value="/worker/dashboard.php?booking_id=<?= (int)$activeJob['id'] ?>">
            <label>Submit explanation/dispute for <?= e($wi['incident_type']) ?><input type="text" class="form-control" name="reason" minlength="5" maxlength="1000" required></label>
            <button type="submit" class="btn btn-secondary btn-sm">Submit Justification / Dispute</button>
          </form>
        <?php endif; endforeach; ?>
      <?php endif; ?>
      <?php if ($specificTravelEnabled && ($activeJob['status'] ?? '') === 'accepted'): ?>
        <div class="active-job-flow-area specific-travel-flow">
          <?php if (!empty($activeJob['travel_started_at'])): ?>
            <div class="alert alert-success" role="status" style="margin:0 0 .5rem;">
              Authorized departure recorded. Live travel tracking is active.
            </div>
            <?php if ($activeTravelAuth): ?>
              <?php
                $customerArrivalConfirmed = !empty($activeTravelAuth['customer_arrival_confirmed_at']);
                $workerArrivalConfirmed = !empty($activeTravelAuth['worker_arrival_confirmed_at']);
                $workerArrivalMethod = (string)($activeTravelAuth['worker_arrival_method'] ?? '');
                $arrivalEvidenceLabel = !$workerArrivalConfirmed
                  ? 'Awaiting worker confirmation'
                  : ($workerArrivalMethod === 'gps' ? 'GPS verified' : 'Manual confirmation');
              ?>
              <div class="specific-verification-grid" aria-label="Arrival confirmation status">
                <div class="specific-verification-item">
                  <span>Customer arrival</span>
                  <strong class="specific-verification-badge <?= $customerArrivalConfirmed ? 'is-confirmed' : 'is-pending' ?>"><?= $customerArrivalConfirmed ? 'Confirmed' : 'Awaiting' ?></strong>
                </div>
                <div class="specific-verification-item">
                  <span>Worker arrival</span>
                  <strong class="specific-verification-badge <?= $workerArrivalConfirmed ? 'is-confirmed' : 'is-pending' ?>"><?= $workerArrivalConfirmed ? 'Confirmed' : 'Awaiting' ?></strong>
                </div>
                <div class="specific-verification-item">
                  <span>Arrival evidence</span>
                  <strong class="specific-verification-badge <?= $workerArrivalConfirmed ? 'is-confirmed' : 'is-pending' ?>"><?= e($arrivalEvidenceLabel) ?></strong>
                </div>
              </div>
            <?php endif; ?>
            <?php if ($activeTravelAuth && $activeTravelAuth['status'] === 'departed'): ?>
              <?php if (empty($activeTravelAuth['worker_arrival_confirmed_at'])): ?>
                <div id="customerArrivalConfirmationNotice" class="alert alert-info customer-preconfirmed-notice" role="status" style="margin:0 0 .5rem;" <?= empty($activeTravelAuth['customer_arrival_confirmed_at']) ? 'hidden' : '' ?>>
                  The customer has confirmed you are on-site. Confirm Arrival to complete your independent confirmation; fresh GPS telemetry will attach automatically when available.
                </div>
                    <form class="worker-gps-arrival-confirmation" method="POST" action="<?= BASE_URL ?>/api/booking.php" style="margin:0 0 .5rem;">
                  <input type="hidden" name="action" value="confirm_worker_arrival"><input type="hidden" name="arrival_method" value="gps">
                  <input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                  <input type="hidden" name="redirect_to" value="/worker/dashboard.php?booking_id=<?= (int)$activeJob['id'] ?>">
                  <button type="submit" class="btn btn-primary btn-sm"><?= empty($activeTravelAuth['customer_arrival_confirmed_at']) ? 'Confirm arrival with recent GPS' : 'Confirm Arrival' ?></button>
                </form>
                <div id="workerGpsArrivalFeedback" class="alert alert-danger" role="alert" hidden style="margin:0 0 .5rem;"></div>
                <?php if (empty($activeTravelAuth['customer_arrival_confirmed_at'])): ?>
                <details class="specific-action-details" data-manual-arrival-fallback style="margin-bottom:.5rem;"><summary class="btn btn-outline btn-sm">GPS unavailable? Request mutual manual arrival</summary>
                  <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;margin-top:.5rem;">
                    <input type="hidden" name="action" value="confirm_worker_arrival"><input type="hidden" name="arrival_method" value="manual">
                    <input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                    <input type="hidden" name="redirect_to" value="/worker/dashboard.php?booking_id=<?= (int)$activeJob['id'] ?>">
                    <label>Why manual arrival is needed<textarea class="form-control" name="reason" minlength="10" maxlength="1000" required></textarea></label>
                    <label>What failed with GPS<textarea class="form-control" name="gps_failure_details" minlength="5" maxlength="2000" required></textarea></label>
                    <button type="submit" class="btn btn-secondary btn-sm">Record manual arrival request</button>
                  </form>
                </details>
                <?php endif; ?>
              <?php else: ?>
                <p role="status" style="font-size:.82rem;">Your <?= e((string)$activeTravelAuth['worker_arrival_method']) ?> arrival confirmation is recorded. Waiting for the registered customer to confirm physical arrival.</p>
              <?php endif; ?>
              <?php if (empty($activeTravelAuth['worker_arrival_confirmed_at'])): ?>
                <p role="status" style="font-size:.82rem;margin:0 0 .5rem;">Original agreed travel estimate: <?= (int)$activeTravelAuth['estimated_travel_minutes'] ?> minutes. <?= !empty($activeTravelAuth['reported_expected_arrival_at']) ? 'Latest reported arrival: ' . e((string)$activeTravelAuth['reported_expected_arrival_at']) . '.' : 'Report a new estimate if travel is delayed.' ?></p>
                <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:flex;gap:.5rem;align-items:end;flex-wrap:wrap;margin-bottom:.5rem;">
                  <input type="hidden" name="action" value="report_travel_eta">
                  <input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>">
                  <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                  <input type="hidden" name="redirect_to" value="/worker/dashboard.php?booking_id=<?= (int)$activeJob['id'] ?>">
                  <label style="font-size:.82rem;">Updated minutes remaining<input type="number" class="form-control" name="remaining_minutes" min="1" max="240" required style="width:7rem;"></label>
                  <button type="submit" class="btn btn-secondary btn-sm">Update arrival estimate</button>
                </form>
              <?php endif; ?>
            <?php endif; ?>
            <details class="specific-action-details">
              <summary class="btn btn-outline-danger btn-sm">Emergency / Safety Withdrawal</summary>
              <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;margin-top:.5rem;">
                <input type="hidden" name="action" value="emergency_withdraw">
                <input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>">
                <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                <input type="hidden" name="redirect_to" value="/worker/dashboard.php?booking_id=<?= (int)$activeJob['id'] ?>">
                <label>Emergency / safety reason (min 10 chars)<textarea class="form-control" name="reason" required minlength="10" maxlength="1000" rows="3"></textarea></label>
                <button type="submit" class="btn btn-danger btn-sm">Confirm Emergency Withdrawal</button>
              </form>
            </details>
          <?php else: ?>
            <?php if (!$specificTravelElig['can_start']): ?>
              <p class="active-job-notice" role="status" style="margin:0 0 .5rem;"><?= e($specificTravelElig['reason']) ?></p>
            <?php elseif ($activeTravelAuth && $activeTravelAuth['status'] === 'requested'): ?>
              <p role="status" style="margin:0 0 .5rem;font-size:.875rem;color:var(--text-secondary);">
                Readiness requested (ETA ~<?= (int)$activeTravelAuth['estimated_travel_minutes'] ?> min). Awaiting customer confirmation before departure.
              </p>
              <details style="margin-bottom:.5rem;">
                <summary class="btn btn-ghost btn-sm">Withdraw Readiness Request</summary>
                <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;margin-top:.5rem;">
                  <input type="hidden" name="action" value="withdraw_travel_readiness">
                  <input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>">
                  <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                  <input type="hidden" name="redirect_to" value="/worker/dashboard.php?booking_id=<?= (int)$activeJob['id'] ?>">
                  <input type="text" class="form-control" name="reason" required minlength="5" maxlength="500" placeholder="Reason for withdrawing readiness">
                  <button type="submit" class="btn btn-secondary btn-sm">Withdraw Readiness</button>
                </form>
              </details>
            <?php elseif ($activeTravelAuth && $activeTravelAuth['status'] === 'confirmed' && !$activeReadinessExpired): ?>
              <p role="status" style="margin:0 0 .5rem;font-size:.875rem;color:var(--color-secondary);font-weight:600;">
                Customer confirmed readiness (ETA ~<?= (int)$activeTravelAuth['estimated_travel_minutes'] ?> min).
              </p>
              <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="margin-bottom:.5rem;">
                <input type="hidden" name="action" value="start_travel">
                <input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>">
                <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                <input type="hidden" name="redirect_to" value="/worker/dashboard.php?booking_id=<?= (int)$activeJob['id'] ?>">
                <button type="submit" class="btn btn-primary active-job-action-btn"><?= svgIcon('map', 16) ?> Start Travel (Depart)</button>
              </form>
              <details style="margin-bottom:.5rem;">
                <summary class="btn btn-ghost btn-sm">Withdraw Readiness</summary>
                <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;margin-top:.5rem;">
                  <input type="hidden" name="action" value="withdraw_travel_readiness">
                  <input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>">
                  <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                  <input type="hidden" name="redirect_to" value="/worker/dashboard.php?booking_id=<?= (int)$activeJob['id'] ?>">
                  <input type="text" class="form-control" name="reason" required minlength="5" maxlength="500" placeholder="Reason for withdrawing readiness">
                  <button type="submit" class="btn btn-secondary btn-sm">Withdraw Readiness</button>
                </form>
              </details>
            <?php else: ?>
              <?php if ($activeReadinessExpired): ?>
                <p role="status" style="margin:0 0 .5rem;font-size:.82rem;color:var(--color-warning);">Customer readiness has expired. Request a fresh confirmation before departing.</p>
              <?php elseif ($activeTravelAuth && in_array($activeTravelAuth['status'], ['invalidated','withdrawn'], true)): ?>
                <p role="status" style="margin:0 0 .5rem;font-size:.82rem;color:var(--color-warning);">
                  Previous readiness <?= e($activeTravelAuth['status']) ?>. Request fresh customer readiness before departing.
                </p>
              <?php endif; ?>
              <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:flex;gap:.5rem;flex-wrap:wrap;align-items:end;margin-bottom:.5rem;">
                <input type="hidden" name="action" value="request_travel_readiness">
                <input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>">
                <input type="hidden" name="travel_request_key" value="<?= e(bin2hex(random_bytes(16))) ?>">
                <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                <input type="hidden" name="redirect_to" value="/worker/dashboard.php?booking_id=<?= (int)$activeJob['id'] ?>">
                <label style="font-size:.82rem;">Est. travel (min)<input type="number" class="form-control" name="estimated_travel_minutes" min="1" max="240" value="30" required style="width:6.5rem;"></label>
                <button type="submit" class="btn btn-primary btn-sm">Request Customer Readiness</button>
              </form>
            <?php endif; ?>
            <details>
              <summary class="btn btn-outline-danger btn-sm">Cancel Booking (Pre-departure)</summary>
              <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;margin-top:.5rem;">
                <input type="hidden" name="action" value="cancel">
                <input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>">
                <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                <input type="hidden" name="redirect_to" value="/worker/dashboard.php?booking_id=<?= (int)$activeJob['id'] ?>">
                <label>Cancellation reason<textarea class="form-control" name="reason" required minlength="5" maxlength="1000" rows="3"></textarea></label>
                <button type="submit" class="btn btn-danger btn-sm">Confirm Pre-Departure Cancel</button>
              </form>
            </details>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    <?php elseif ($activeJob && !$activeCancellation): ?>
      <?php if ($activeJob['status'] === 'accepted' && empty($activeJob['travel_started_at'])): ?>
      <form id="travelStartForm" method="POST" action="<?= BASE_URL ?>/api/booking.php" data-travel-eligible="<?= $travelEligibility['can_start'] ? '1' : '0' ?>" class="active-job-primary-form">
        <input type="hidden" name="action" value="start_travel"><input type="hidden" name="id" value="<?= $activeJob['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <button id="btnStartTravel" type="submit" class="btn btn-primary active-job-action-btn" <?= !$travelEligibility['can_start'] ? 'disabled' : '' ?> aria-describedby="travelEligibilityMessage">
          <?= svgIcon('map', 16) ?> Continue Travel
        </button>
      </form>
      <button type="button" onclick="rescheduleBooking(<?= (int)$activeJob['id'] ?>, '<?= csrf() ?>', '<?= e($activeJob['cancellation_policy_version'] ?? '') ?>')" class="btn btn-warning active-job-action-btn btn-booking-reschedule">
        <?= svgIcon('calendar', 16) ?> Propose another time
      </button>
      <?php elseif ($activeJob['status'] === 'reschedule_requested'): ?>
      <div class="active-job-flow-area">
        <div class="alert alert-warning" role="status" style="margin:0;">
          <?php if (($activeJob['reschedule_requested_by'] ?? 'worker') === 'customer'): ?>
            <strong>Customer proposed a replacement appointment.</strong> Proposed: <strong><?= date('M d, Y · g:i A', strtotime($activeJob['proposed_time'])) ?></strong> (Asia/Manila). Your current confirmed time and agreed price remain effective until you accept.
          <?php else: ?>
            <strong>Your reschedule proposal is awaiting the customer.</strong> Proposed: <strong><?= date('M d, Y · g:i A', strtotime($activeJob['proposed_time'])) ?></strong> (Asia/Manila). The original appointment and agreed pricing remain effective until accepted.
          <?php endif; ?>
        </div>
        <?php if (($activeJob['reschedule_requested_by'] ?? 'worker') === 'customer'): ?>
          <div style="display:flex;gap:.5rem;flex-wrap:wrap;margin-top:.65rem">
            <form method="POST" action="<?= e(BASE_URL) ?>/api/booking.php">
              <input type="hidden" name="action" value="accept_reschedule"><input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
              <button type="submit" class="btn btn-primary btn-sm">Accept replacement (recheck availability)</button>
            </form>
            <form method="POST" action="<?= e(BASE_URL) ?>/api/booking.php">
              <input type="hidden" name="action" value="reject_reschedule"><input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
              <button type="submit" class="btn btn-ghost btn-sm">Reject proposal</button>
            </form>
          </div>
        <?php endif; ?>
      </div>
      <?php elseif (($activeJob['status'] === 'accepted' && !empty($activeJob['travel_started_at'])) || $canRequestArrivalRecovery): ?>
      <div class="active-job-flow-area">
      <?php if (!$canRequestArrivalRecovery): ?>
      <form id="arrivalGpsForm" method="POST" action="<?= BASE_URL ?>/api/booking.php" data-travel-session="<?= (int)$activeJob['travel_started_at_ms'] ?>" style="display:block">
        <input type="hidden" name="action" value="mark_arrived"><input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <button type="submit" class="btn btn-primary active-job-action-btn" <?= !$activeTravelBookingId ? 'disabled' : '' ?>>
          <?= svgIcon('checkmark', 16) ?> I've Arrived
        </button>
      </form>
      <p id="arrivalFeedback" role="status" style="color:var(--text-secondary);font-size:.875rem;margin:.5rem 0">GPS will verify arrival at the confirmed destination. If unavailable, request manual confirmation below.</p>
      <?php elseif (!$arrivalPending): ?>
        <p role="status">Arrival evidence is missing. Ask the customer to confirm arrival before starting work.</p>
      <?php endif; ?>
      <?php if ($arrivalPending): ?>
        <p id="arrivalPending" role="status">Waiting for the customer to confirm you are at the service address. Ask them to open the arrival request on their dashboard. You can’t start work until arrival is confirmed.</p>
      <?php elseif (empty($activeJob['proposed_time'])): ?>
        <?php if (($arrivalRequest['status'] ?? '') === 'rejected'): ?><p role="status">Arrival was not confirmed. Contact the customer or submit a new request. <?= e($arrivalRequest['resolution_reason'] ?? '') ?></p><?php endif; ?>
        <details id="manualArrivalDetails"><summary>Ask the customer to confirm arrival</summary>
        <p>Use this when you are at the service address but GPS cannot verify arrival.</p>
        <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;margin-top:.5rem">
          <input type="hidden" name="action" value="request_manual_arrival"><input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
          <label>Why confirmation is needed<textarea class="form-control" name="reason" required minlength="10" maxlength="2000" rows="3"></textarea></label>
          <label>GPS or destination problem<textarea class="form-control" name="gps_failure_details" required minlength="5" maxlength="2000" rows="3"></textarea></label>
          <button class="btn btn-secondary btn-sm" type="submit" data-confirm="Send an arrival request to the customer? Work stays blocked until arrival is confirmed.">Send confirmation request</button>
        </form></details>
      <?php else: ?><p>Resolve the rescheduling proposal before confirming arrival.</p><?php endif; ?>
      </div>
      <?php elseif ($activeJob['status'] === 'arrived'): ?>
      <form method="POST" action="<?= BASE_URL ?>/api/booking.php" class="active-job-primary-form">
        <input type="hidden" name="action" value="start"><input type="hidden" name="id" value="<?= $activeJob['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <button type="submit" class="btn btn-primary active-job-action-btn" data-confirm="Start service now?" <?= !$canStartWork ? 'disabled' : '' ?>>
          <?= svgIcon('wrench', 16) ?> Start Work
        </button>
      </form>
      <?php elseif ($activeJob['status'] === 'in_progress'): ?>
      <div id="completionArea" class="active-job-flow-area">
        <button type="button" id="photoUploadBox" aria-controls="proofInput" onclick="document.getElementById('proofInput').click()" style="display:block;width:100%;font:inherit;color:inherit;cursor:pointer;border:2px dashed var(--border);border-radius:var(--radius-md);padding:1.5rem;text-align:center;transition:background-color .2s,border-color .2s;background:var(--bg-secondary)">
          <div style="font-size:.875rem;font-weight:600;color:var(--text-primary);margin-bottom:.25rem">Upload Photo of Finished Work</div>
          <div style="font-size:.75rem;color:var(--text-muted)">Tap to take or select photo proof before completing</div>
        </button>
        <div id="photoPreview" style="display:none;margin-top:.75rem">
          <div style="position:relative;border-radius:var(--radius-md);overflow:hidden;border:1px solid var(--border)">
            <img id="photoPreviewImg" src="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 1 1'/%3E" style="width:100%;height:180px;object-fit:cover;" alt="Proof Preview">
            <button type="button" onclick="removePhoto()" aria-label="Remove photo proof" style="position:absolute;top:.5rem;right:.5rem;background:rgba(0,0,0,.75);border:none;border-radius:50%;width:44px;height:44px;color:#fff;display:flex;align-items:center;justify-content:center;cursor:pointer;font-size:1.1rem;">✕</button>
          </div>
          <p id="photoFileName" style="font-size:.875rem;overflow-wrap:anywhere;margin-top:.5rem;color:var(--text-secondary);"></p>
        </div>
        <input type="file" id="proofInput" name="proof_image" accept="image/jpeg,image/png,image/webp" capture="environment" style="display:none" form="completeForm" onchange="handlePhotoSelection(this)">
        <form method="POST" action="<?= BASE_URL ?>/api/booking.php" id="completeForm" style="display:none;margin-top:.75rem" enctype="multipart/form-data">
          <input type="hidden" name="action" value="complete"><input type="hidden" name="id" value="<?= $activeJob['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
          <button type="submit" class="btn btn-secondary active-job-action-btn" style="width:100%" data-confirm="Mark the work complete? Discuss any additional time and compensation directly with the customer."><?= svgIcon('checkmark', 16) ?> Complete Job</button>
        </form>
      </div>
      <?php endif; ?>

      <?php if ($activeJob['status'] === 'accepted' && !BookingCancellation::isGoverned($activeJob)): ?>
      <button type="button" onclick="cancelAcceptedBooking(<?= (int)$activeJob['id'] ?>, '<?= csrf() ?>')" class="btn btn-outline-danger active-job-action-btn btn-cancel-booking">
        <?= svgIcon('x-mark', 14) ?> Cancel Booking
      </button>
      <?php endif; ?>
    <?php endif; ?>
  </div>

  <?php if ($activeJob && !$activeJobIsSpecificQuote && $activeJob['status'] === 'accepted' && empty($activeJob['travel_started_at'])): ?>
  <div id="travelEligibilityMessage" class="active-job-notice" role="status">
    <?= svgIcon('calendar', 14) ?> <span><?= e($travelEligibility['reason']) ?></span>
  </div>
  <?php elseif ($activeJob && $activeJob['status'] === 'arrived'): ?>
  <div class="active-job-notice" role="status">
    <?= svgIcon('checkmark', 14) ?> <span><?= $canStartWork ? 'Arrival confirmed by ' . (($activeJob['arrival_method'] ?? '') === 'gps' ? 'GPS.' : 'manual confirmation.') : 'Finish your other active job before starting this one.' ?></span>
  </div>
  <?php endif; ?>
</div>

<?php if ($activeJob && !$activeJobIsSpecificQuote) renderBookingCancellation($pdo, $activeJob, 'worker', (int)$user['id'], $activeCancellation); ?>

<!-- Idle Dashboard Widgets (hidden while an active job is underway) -->
<div id="workerRequestListHome" class="role-worker-requests <?= ($pendingBookings || $pendingQuoteCount) ? '' : 'is-empty' ?> <?= (!$pendingBookings && $pendingQuoteCount) ? 'has-quote-only' : '' ?>">
  <?php if ($pendingQuoteCount): ?>
  <section class="card worker-quote-preview" id="worker-quote-preview" aria-labelledby="workerQuotePreviewTitle">
    <div class="flex-between"><div><h2 id="workerQuotePreviewTitle">Quotation requests <span class="badge badge-warning"><?= $pendingQuoteCount ?></span></h2><p>Review the requested scope before publishing a fixed or unit-based itemized offer.</p></div><a href="<?= BASE_URL ?>/quotation_requests.php" class="btn btn-outline btn-sm">All requests</a></div>
    <div class="worker-quote-preview-list">
      <?php foreach ($pendingQuotePreview as $quoteRequest): ?>
      <article class="worker-quote-preview-row">
        <div><strong>#<?= (int)$quoteRequest['id'] ?> · <?= e($quoteRequest['service_name']) ?></strong><span><?= e($quoteRequest['customer_name']) ?> · <?= e(date('M j, Y · g:i A', strtotime($quoteRequest['scheduled_at']))) ?></span></div>
        <a href="<?= BASE_URL ?>/quotation_requests.php?id=<?= (int)$quoteRequest['id'] ?>" class="btn btn-primary btn-sm">Send quote</a>
      </article>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>
  <div id="workerRequestList" tabindex="-1"><?= renderWorkerRequestList($pendingBookings) ?></div>
</div>
<?php if (!$onboarding['ready']) include __DIR__.'/../includes/worker_setup_panel.php'; ?>
<!-- KPI Cards -->
<details open class="role-dashboard-details role-worker-performance">
  <summary>Performance snapshot <span>Historical outcomes</span></summary>
<div class="kpi-grid">
  <div class="kpi-card">
    <div class="kpi-info">
      <span class="kpi-label">Jobs Completed</span>
      <span class="kpi-value"><?= (int)$stats['total'] ?></span>
    </div>
    <div class="kpi-icon green"><?= svgIcon('checkmark', 28, 'icon-md') ?></div>
  </div>
  <div class="kpi-card">
    <div class="kpi-info">
      <span class="kpi-label">Average Rating</span>
      <span class="kpi-value" style="display:inline-flex;align-items:center;gap:4px;">
        <?= ((int)$ratingStats['total'] > 0) ? number_format((float)$ratingStats['average'], 1) . ' ' . svgIcon('star', 18) : 'New Pro' ?>
      </span>
    </div>
    <div class="kpi-icon purple"><?= svgIcon('star', 28, 'icon-md') ?></div>
  </div>
  <?php if ($paymentInstalled): ?>
  <div class="kpi-card">
    <div class="kpi-info">
      <span class="kpi-label">Total Mutually Acknowledged Cash Earnings</span>
      <span class="kpi-value payment-money">₱<?= number_format($paymentSummary['confirmed_total'], 2) ?></span>
      <span class="kpi-change up">
        <?= (int)$paymentSummary['confirmed_count'] ?> customer-confirmed <?= (int)$paymentSummary['confirmed_count'] === 1 ? 'payment' : 'payments' ?>
      </span>
    </div>
    <div class="kpi-icon green"><?= svgIcon('money', 24, 'icon-md') ?></div>
  </div>
  <?php endif; ?>
</div>
</details>

<div id="idleDashboardWidgets" class="<?= $activeJob ? 'is-hidden' : '' ?>">
<?php if (empty($user['is_verified'])): ?><div class="worker-quick-nav" aria-label="Account setup"><a href="<?= BASE_URL ?>/worker/profile.php#identity-verification" class="worker-quick-link"><?= svgIcon('shield', 14) ?> <span>Continue identity verification</span></a></div><?php endif; ?>

<div id="pendingRequestNotice" class="alert alert-warning alert-persistent" role="status" <?= !$pendingBookings ? 'hidden' : '' ?>>
  <span id="pendingRequestNoticeCount"><?= count($pendingBookings) ?></span> booking requests waiting for your response.
  <a href="#incoming-requests" style="font-weight:700;text-decoration:underline">Review requests</a>
</div>

</div><!-- /#idleDashboardWidgets; appointments remain available during an active job -->
<section class="card mb-3" aria-labelledby="schedule-title">
  <div class="flex-between mb-2">
    <h2 id="schedule-title">Schedule</h2>
    <a href="<?= BASE_URL ?>/worker/calendar.php" class="btn btn-ghost btn-sm">Open schedule</a>
  </div>
  <?php if (!$todayBookings && !$upcomingBookings): ?>
  <p style="margin:0;color:var(--text-muted)">No confirmed appointments scheduled yet.</p>
  <?php else: ?>
  <?php if ($todayBookings): ?>
  <div class="flex-between mb-2">
    <h3 id="today-title">Today <span class="badge badge-neutral"><?= count($todayBookings) ?></span></h3>
  </div>
  <div class="worker-job-list">
    <?php foreach ($todayBookings as $appointment): ?>
    <div class="worker-job-item">
      <div>
        <div class="worker-job-time-service"><span class="worker-job-time"><?= date('g:i A', strtotime($appointment['scheduled_at'])) ?></span><span class="worker-job-dot">·</span><span class="worker-job-service"><?= e($appointment['cat_name']) ?></span></div>
        <div class="worker-job-customer-addr"><span class="worker-job-customer"><?= e($appointment['customer_name']) ?></span><span class="worker-job-dot">·</span><span class="worker-job-addr"><?= e($appointment['address']) ?></span></div>
        <?php if (!empty($appointment['customer_phone'])): ?><a href="tel:<?= e($appointment['customer_phone']) ?>" class="worker-job-phone" style="font-variant-numeric:tabular-nums;" title="Call <?= e($appointment['customer_phone']) ?>"><span><?= e($appointment['customer_phone']) ?></span></a><?php endif; ?>
      </div>
      <div class="worker-job-actions">
        <span data-status="<?= e($appointment['status']) ?>"><?= e(ucwords(str_replace('_', ' ', $appointment['status']))) ?></span>
        <?php if (($appointment['booking_model'] ?? 'legacy_hourly') === 'specific_quote'): ?>
          <?php if (BookingPricing::specificQuoteEnabled($pdo) || !empty($appointment['has_quotations']) || $appointment['accepted_quotation_id'] !== null): ?>
            <a href="<?= BASE_URL ?>/quotation_requests.php?id=<?= (int)$appointment['id'] ?>" class="btn btn-primary btn-sm"><?= BookingPricing::specificQuoteEnabled($pdo) ? 'Manage quotation' : 'View quotation' ?></a>
          <?php endif; ?>
        <?php else: ?>
          <a href="<?= BASE_URL ?>/worker/dashboard.php?booking_id=<?= (int)$appointment['id'] ?>#activeJobHandoffSection" class="btn btn-ghost btn-sm">Manage job</a>
          <?php if ($appointment['status'] === 'accepted'): ?>
          <button type="button" onclick="rescheduleBooking(<?= (int)$appointment['id'] ?>, '<?= csrf() ?>', '<?= e($appointment['cancellation_policy_version'] ?? '') ?>')" class="btn btn-ghost btn-sm">Reschedule</button>
          <?php endif; ?>
          <button type="button" onclick="fileComplaint(<?= (int)$appointment['id'] ?>, '<?= e(addslashes($appointment['cat_name'])) ?>', <?= (($appointment['booking_model'] ?? 'legacy_hourly') === 'specific_quote') ? 'true' : 'false' ?>)" class="btn btn-ghost btn-sm btn-dispute" title="Report Dispute / Customer Issue">
            <?= svgIcon('alert', 12) ?> Dispute
          </button>
        <?php endif; ?>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
  <?php if ($upcomingBookings): ?>
  <div class="flex-between mb-2">
    <h3 id="upcoming-title">Upcoming <span class="badge badge-neutral"><?= count($upcomingBookings) ?></span></h3>
  </div>
  <div class="worker-job-list">
    <?php foreach ($upcomingBookings as $job): ?>
    <div id="booking-<?= (int)$job['id'] ?>" class="worker-job-item">
      <div>
        <div class="worker-job-time-service"><span class="worker-job-time"><?= date('D, M j · g:i A', strtotime($job['scheduled_at'])) ?></span><span class="worker-job-dot">·</span><span class="worker-job-service"><?= e($job['cat_name']) ?></span></div>
        <div class="worker-job-customer-addr"><span class="worker-job-customer"><?= e($job['customer_name']) ?></span><span class="worker-job-dot">·</span><span class="worker-job-addr"><?= e($job['address']) ?></span></div>
      </div>
      <div class="worker-job-actions">
        <span data-status="<?= e($job['status']) ?>"><?= e(ucwords(str_replace('_', ' ', $job['status']))) ?></span>
        <a href="<?= BASE_URL ?>/chat.php?booking_id=<?= (int)$job['id'] ?>" class="btn btn-ghost btn-sm">Message</a>
        <?php if (($job['booking_model'] ?? 'legacy_hourly') === 'specific_quote'): ?>
          <?php if (BookingPricing::specificQuoteEnabled($pdo) || !empty($job['has_quotations']) || $job['accepted_quotation_id'] !== null): ?>
            <a href="<?= BASE_URL ?>/quotation_requests.php?id=<?= (int)$job['id'] ?>" class="btn btn-primary btn-sm"><?= BookingPricing::specificQuoteEnabled($pdo) ? 'Manage quotation' : 'View quotation' ?></a>
          <?php endif; ?>
        <?php else: ?>
          <a href="<?= BASE_URL ?>/worker/dashboard.php?booking_id=<?= (int)$job['id'] ?>#activeJobHandoffSection" class="btn btn-ghost btn-sm">Manage job</a>
          <?php if ($job['status'] === 'accepted'): ?>
          <button type="button" onclick="rescheduleBooking(<?= (int)$job['id'] ?>, '<?= csrf() ?>', '<?= e($job['cancellation_policy_version'] ?? '') ?>')" class="btn btn-ghost btn-sm">Reschedule</button>
          <?php endif; ?>
          <button type="button" onclick="fileComplaint(<?= (int)$job['id'] ?>, '<?= e(addslashes($job['cat_name'])) ?>', <?= (($job['booking_model'] ?? 'legacy_hourly') === 'specific_quote') ? 'true' : 'false' ?>)" class="btn btn-ghost btn-sm btn-dispute" title="Report Dispute / Customer Issue">
            <?= svgIcon('alert', 12) ?> Dispute
          </button>
        <?php endif; ?>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</section>

<?php if ($paymentInstalled): ?>
<section class="card mb-3" id="pending-cash-acknowledgments" aria-labelledby="pending-cash-title">
  <div class="flex-between mb-2" style="gap:.75rem;flex-wrap:wrap;">
    <h2 id="pending-cash-title" class="worker-section-title" style="margin:0;">
      Pending Cash Acknowledgments <span class="badge badge-neutral"><?= $pendingCashActionCount ?></span>
    </h2>
    <a href="<?= BASE_URL ?>/worker/reports.php#completed-jobs" class="btn btn-ghost btn-sm">All completed jobs</a>
  </div>
  <?php if ($pendingCashActionCount === 0): ?>
    <p style="margin:0;color:var(--text-muted)">All completed jobs have customer-confirmed cash acknowledgments.</p>
  <?php else: ?>
    <?php if ($pendingCashActionCount > count($pendingPaymentJobs)): ?>
      <p style="margin:0 0 .75rem;color:var(--text-muted)">Showing the 5 most recent of <?= $pendingCashActionCount ?> pending cash actions.</p>
    <?php endif; ?>
    <div>
      <?php foreach ($pendingPaymentJobs as $pj):
        $pjBooking = [
          'id' => (int)$pj['booking_id'],
          'status' => 'completed',
          'service_name' => $pj['service_name'],
          'customer_name' => $pj['customer_name'],
          'estimated_labor_cost' => $pj['estimated_labor_cost'],
        ];
        $pjPayment = $pj['payment_id'] ? [
          'id' => $pj['payment_id'],
          'status' => $pj['payment_status'],
          'reported_amount' => $pj['reported_amount'],
          'confirmed_amount' => null,
          'worker_note' => $pj['worker_note'],
          'version' => $pj['version'],
          'worker_submitted_at' => $pj['worker_submitted_at'],
          'customer_responded_at' => null,
          'complaint_id' => $pj['complaint_id'],
          'complaint_status' => $pj['complaint_status'],
        ] : null;
        $pjLabel = !$pjPayment
          ? 'Record Cash Payment'
          : ($pj['payment_status'] === 'disputed' ? 'View Disputed Record' : ($pj['payment_status'] === 'pending_customer' ? 'Update Cash Payment' : 'Record Cash Payment'));
        $pjBtnClass = $pjPayment ? 'btn btn-sm btn-outline' : 'btn btn-sm btn-primary';
      ?>
      <div class="worker-payment-list-item" id="pending-payment-booking-<?= (int)$pj['booking_id'] ?>">
        <div>
          <strong>Booking #<?= (int)$pj['booking_id'] ?> · <?= e($pj['service_name']) ?></strong>
          <div style="font-size:.875rem;color:var(--text-secondary);">
            <?= e($pj['customer_name']) ?> · Completed <?= e(date('M j, Y', strtotime((string)($pj['completed_at'] ?? $pj['updated_at'])))) ?>
          </div>
          <div class="worker-payment-item-amounts">
            <?php if ($pj['reported_amount'] !== null): ?>
              Reported cash: <strong class="payment-money" style="color:var(--text-primary);">₱<?= number_format((float)$pj['reported_amount'], 2) ?></strong>
            <?php elseif ($pj['payment_status'] === 'not_received'): ?>
              Marked as cash payment not yet received
            <?php else: ?>
              No cash report recorded yet
            <?php endif; ?>
            <?php if ($pj['estimated_labor_cost'] !== null): ?>
              · <span class="payment-money">Est. ₱<?= number_format((float)$pj['estimated_labor_cost'], 2) ?></span>
            <?php endif; ?>
          </div>
        </div>
        <div class="worker-payment-list-actions">
          <?= paymentStatusBadge($pj['payment_status'] ?? null) ?>
          <?php renderWorkerPaymentModal($pdo, $pjBooking, $pjPayment, '/worker/dashboard.php#pending-cash-acknowledgments', $pjLabel, $pjBtnClass); ?>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<details class="role-dashboard-details role-worker-earnings" data-motion-disclosure>
  <summary>Recent cash earnings <span><?= count($recentEarningsHistory) ?> confirmed <?= count($recentEarningsHistory) === 1 ? 'record' : 'records' ?></span></summary>
<div class="motion-disclosure-shell">
<section class="card mb-3" id="recent-cash-earnings" aria-labelledby="recent-earnings-title">
  <div class="flex-between mb-2" style="gap:.75rem;flex-wrap:wrap;">
    <h2 id="recent-earnings-title" class="worker-section-title" style="margin:0;">Recent Cash Earnings History</h2>
    <a href="<?= BASE_URL ?>/worker/reports.php#earnings-history" class="btn btn-ghost btn-sm">Complete earnings history</a>
  </div>
  <?php if (!$recentEarningsHistory): ?>
    <p style="margin:0;color:var(--text-muted)">No mutually acknowledged cash earnings yet. Earnings appear here only after the customer confirms your reported cash amount.</p>
  <?php else: ?>
    <div>
      <?php foreach ($recentEarningsHistory as $eh): ?>
      <div class="worker-payment-list-item">
        <div>
          <strong>Booking #<?= (int)$eh['booking_id'] ?> · <?= e($eh['service_name']) ?></strong>
          <div style="font-size:.875rem;color:var(--text-secondary);">
            <?= e($eh['customer_name']) ?> · Confirmed <?= e(date('M j, Y g:i A', strtotime((string)$eh['customer_responded_at']))) ?>
          </div>
        </div>
        <div class="worker-payment-list-actions">
          <?= paymentStatusBadge($eh['status']) ?>
          <strong class="payment-money" style="font-size:1rem;color:var(--text-primary);">₱<?= number_format((float)$eh['confirmed_amount'], 2) ?></strong>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>
</div>
</details>
<?php endif; ?>

<?php if ($hasWorkerTravelCoords): ?>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.css">
<script src="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.js"></script>
<script src="<?= BASE_URL ?>/assets/js/map_controller.js?v=<?= filemtime(__DIR__ . '/../assets/js/map_controller.js') ?>"></script>
<?php endif; ?>
<script src="<?= BASE_URL ?>/assets/js/worker_location.js?v=<?= filemtime(__DIR__ . '/../assets/js/worker_location.js') ?>"></script>
<script src="<?= BASE_URL ?>/assets/js/settlement_form.js?v=<?= filemtime(__DIR__ . '/../assets/js/settlement_form.js') ?>"></script>
<script>
// Immutable page identity: reloading an ended booking never silently selects another job.
const selectedJobId = <?= $activeJob ? (int)$activeJob['id'] : 0 ?>;
if (selectedJobId > 0) {
  const boundUrl = new URL(window.location.href);
  boundUrl.searchParams.set('booking_id', String(selectedJobId));
  history.replaceState(null, '', boundUrl);
}
let updateWorkerTravelMap = null;
<?php if ($hasWorkerTravelCoords): ?>
(() => {
  if (typeof L === 'undefined' || !document.getElementById('workerTravelMap')) return;
  const destLat = <?= (float)$activeJob['lat'] ?>;
  const destLng = <?= (float)$activeJob['lng'] ?>;
  const arrivalRadiusM = <?= json_encode((float)$workerArrivalRadiusMeters) ?>;
  const radiusLabel = Math.round(arrivalRadiusM) + 'm';
  const isCoarsePointer = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
  const wMap = L.map('workerTravelMap', {
    zoomControl: false,
    scrollWheelZoom: false,
    dragging: !isCoarsePointer,
    touchZoom: !isCoarsePointer
  }).setView([destLat, destLng], 16);
  L.control.zoom({ position: 'bottomright' }).addTo(wMap);

  if (window.FixItMap && typeof window.FixItMap.attachTileLayer === 'function') {
    window.FixItMap.attachTileLayer(wMap, 'workerTravelMap', null);
  } else {
    const tiles = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      attribution: '&copy; OpenStreetMap contributors',
      maxZoom: 19
    }).addTo(wMap);
    tiles.on('load', () => document.getElementById('workerTravelMap')?.classList.remove('skeleton'));
  }

  L.marker([destLat, destLng], {
    icon: L.divIcon({
      html: '<div class="worker-travel-dest-pin" aria-hidden="true"></div>',
      className: '',
      iconSize: [18, 18],
      iconAnchor: [9, 9]
    })
  }).addTo(wMap).bindPopup('<strong>Service Destination</strong>');

  const geofenceCircle = L.circle([destLat, destLng], {
    radius: arrivalRadiusM,
    color: '#EA580C',
    weight: 2,
    opacity: 0.9,
    dashArray: '6 5',
    fillColor: '#EA580C',
    fillOpacity: 0.10,
    interactive: false
  }).addTo(wMap);
  geofenceCircle.bindTooltip(radiusLabel + ' GPS arrival zone', { direction: 'top' });

  let selfMarker = null;
  let routeLine = null;
  let lastRouteLat = null;
  let lastRouteLng = null;
  let lastRouteAt = 0;
  let routeInFlight = null;
  let firstFit = false;

  function haversineMeters(lat1, lng1, lat2, lng2) {
    const dLat = (lat2 - lat1) * Math.PI / 180;
    const dLng = (lng2 - lng1) * Math.PI / 180;
    const a = Math.sin(dLat / 2) ** 2
      + Math.cos(lat1 * Math.PI / 180) * Math.cos(lat2 * Math.PI / 180) * Math.sin(dLng / 2) ** 2;
    return 6371000 * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(Math.max(0, 1 - a)));
  }

  function formatMeters(m) {
    return m < 1000 ? Math.round(m) + ' m' : (m / 1000).toFixed(1) + ' km';
  }

  function fitWorkerTravelView() {
    let bounds = geofenceCircle.getBounds();
    if (selfMarker) bounds = bounds.extend(selfMarker.getLatLng());
    if (routeLine) bounds = bounds.extend(routeLine.getBounds());
    wMap.fitBounds(bounds, { paddingTopLeft: [32, 84], paddingBottomRight: [32, 32], maxZoom: 18, animate: false });
  }

  const expandBtn = document.getElementById('expandWorkerTravelMap');
  const mapShell = document.getElementById('workerTravelMapShell');
  expandBtn?.addEventListener('click', () => {
    const expanded = mapShell?.classList.toggle('is-map-expanded');
    expandBtn.setAttribute('aria-expanded', String(Boolean(expanded)));
    expandBtn.textContent = expanded ? 'Collapse Map' : 'Expand Map';
    if (expanded) {
      wMap.dragging?.enable();
      wMap.touchZoom?.enable();
    } else if (isCoarsePointer) {
      wMap.dragging?.disable();
      wMap.touchZoom?.disable();
    }
    setTimeout(() => { wMap.invalidateSize(); fitWorkerTravelView(); }, 120);
  });
  document.getElementById('recenterWorkerTravelMap')?.addEventListener('click', fitWorkerTravelView);
  setTimeout(() => wMap.invalidateSize(), 60);
  window.addEventListener('resize', () => { wMap.invalidateSize(); fitWorkerTravelView(); });

  function drawRoute(coords, isFallback) {
    if (!routeLine) {
      routeLine = L.polyline(coords, {
        color: '#EA580C',
        weight: isFallback ? 3 : 4,
        opacity: isFallback ? 0.75 : 0.9,
        dashArray: isFallback ? '8 8' : null,
        interactive: false
      }).addTo(wMap);
    } else {
      routeLine.setLatLngs(coords);
      routeLine.setStyle({
        weight: isFallback ? 3 : 4,
        opacity: isFallback ? 0.75 : 0.9,
        dashArray: isFallback ? '8 8' : null
      });
    }
  }

  async function refreshRoadRoute(wLat, wLng) {
    const nowMs = Date.now();
    const movedSinceRoute = (lastRouteLat === null || lastRouteLng === null)
      ? Infinity
      : haversineMeters(lastRouteLat, lastRouteLng, wLat, wLng);
    if (movedSinceRoute < 35 && (nowMs - lastRouteAt) < 15000) return;

    lastRouteLat = wLat;
    lastRouteLng = wLng;
    lastRouteAt = nowMs;

    routeInFlight?.abort();
    const ac = new AbortController();
    routeInFlight = ac;
    const timer = setTimeout(() => ac.abort(), 4000);
    const etaBadge = document.getElementById('workerRouteEtaBadge');
    const etaText = document.getElementById('workerRouteEtaText');

    try {
      const url = `https://router.project-osrm.org/route/v1/driving/${encodeURIComponent(wLng)},${encodeURIComponent(wLat)};${encodeURIComponent(destLng)},${encodeURIComponent(destLat)}?overview=full&geometries=geojson`;
      const res = await fetch(url, { signal: ac.signal });
      if (!res.ok) throw new Error('Route HTTP ' + res.status);
      const data = await res.json();
      const route = data?.routes?.[0];
      const pts = route?.geometry?.coordinates;
      if (!Array.isArray(pts) || pts.length < 2) throw new Error('No route geometry');
      drawRoute(pts.map(([lng, lat]) => [lat, lng]), false);
      if (etaBadge && etaText && Number.isFinite(route.distance)) {
        const mins = Math.max(1, Math.round((route.duration || 0) / 60));
        etaText.textContent = formatMeters(route.distance) + ' road route · ~' + mins + ' min';
        etaBadge.hidden = false;
      }
      if (!firstFit) {
        firstFit = true;
        requestAnimationFrame(fitWorkerTravelView);
      }
    } catch {
      drawRoute([[wLat, wLng], [destLat, destLng]], true);
      if (etaBadge) etaBadge.hidden = true;
    } finally {
      clearTimeout(timer);
      if (routeInFlight === ac) routeInFlight = null;
    }
  }

  updateWorkerTravelMap = function (fix) {
    if (!fix || !Number.isFinite(fix.lat) || !Number.isFinite(fix.lng)) return;
    if (!selfMarker) {
      selfMarker = L.marker([fix.lat, fix.lng], {
        icon: L.divIcon({
          html: '<div class="worker-travel-self-pin" aria-hidden="true"></div>',
          className: '',
          iconSize: [18, 18],
          iconAnchor: [9, 9]
        })
      }).addTo(wMap).bindPopup('Your live GPS location');
    } else if (window.FixItMap && typeof window.FixItMap.animateMarkerTo === 'function' && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      window.FixItMap.animateMarkerTo(selfMarker, fix.lat, fix.lng, 600);
    } else {
      selfMarker.setLatLng([fix.lat, fix.lng]);
    }

    const distM = haversineMeters(fix.lat, fix.lng, destLat, destLng);
    const inside = distM <= arrivalRadiusM;
    geofenceCircle.setStyle(inside ? {
      color: '#059669',
      weight: 2.5,
      opacity: 0.95,
      dashArray: null,
      fillColor: '#059669',
      fillOpacity: 0.16
    } : {
      color: '#EA580C',
      weight: 2,
      opacity: 0.9,
      dashArray: '6 5',
      fillColor: '#EA580C',
      fillOpacity: 0.10
    });

    const badge = document.getElementById('workerGeofenceBadge');
    const text = document.getElementById('workerGeofenceText');
    if (badge && text) {
      badge.classList.toggle('inside', inside);
      badge.classList.toggle('outside', !inside);
      text.textContent = inside
        ? Math.round(distM) + ' m · Inside ' + radiusLabel + ' zone (Ready to confirm arrival)'
        : formatMeters(distM) + ' · Outside ' + radiusLabel + ' zone';
    }

    refreshRoadRoute(fix.lat, fix.lng);
    if (!firstFit) {
      firstFit = true;
      requestAnimationFrame(fitWorkerTravelView);
    }
  };
})();
<?php endif; ?>
window.FixItWorkerGPS = FixItWorkerLocation.start({
  workerId: <?= (int)$user['id'] ?>,
  bookingId: <?= $activeTravelBookingId ?>,
  travelSessionMs: <?= $activeTravelBookingId ? (int)$activeJob['travel_started_at_ms'] : 0 ?>,
  enabled: <?= json_encode($activeTravelBookingId > 0) ?>,
  disabledMessage: <?= json_encode($activeCancellation ? 'Location sharing is paused during cancellation review.' : ($canRequestArrivalRecovery ? 'Travel location sharing is off while arrival is unconfirmed.' : ($activeJob && in_array($activeJob['status'], ['arrived','in_progress'], true) ? 'Travel location sharing has ended.' : 'Location sharing starts only after authorized travel.'))) ?>,
  intervalMs: 4000,
  endpoint: <?= json_encode(BASE_URL . '/api/geofence.php') ?>,
  statusEndpoint: <?= json_encode(BASE_URL . '/api/booking_status.php') ?>,
  csrf: <?= json_encode(csrf()) ?>,
  maxAccuracy: <?= MAX_ARRIVAL_ACCURACY_METERS ?>,
  maxAgeMs: 60000,
  retryElement: document.getElementById('workerGpsRetry'),
  statusElement: document.getElementById('workerGpsStatus'),
  onFix: updateWorkerTravelMap
});
const workerGpsArrivalForm = document.querySelector('.worker-gps-arrival-confirmation');
const workerGpsArrivalFeedback = document.getElementById('workerGpsArrivalFeedback');
let customerArrivalConfirmedAt = <?= json_encode($activeTravelAuth['customer_arrival_confirmed_at'] ?? null) ?>;
workerGpsArrivalForm?.addEventListener('submit', async event => {
  event.preventDefault();
  const button = workerGpsArrivalForm.querySelector('button[type="submit"]');
  if (!button || button.disabled) return;
  const idleLabel = button.textContent;
  button.disabled = true;
  button.textContent = 'Getting fresh GPS…';
  workerGpsArrivalForm.setAttribute('aria-busy', 'true');
  if (workerGpsArrivalFeedback) workerGpsArrivalFeedback.hidden = true;
  try {
    const refreshArrivalGps = window.FixItWorkerGPS?.refreshForArrival;
    if (typeof refreshArrivalGps !== 'function') {
      throw new Error('Fresh GPS is unavailable. Retry location access or use manual arrival confirmation.');
    }
    await refreshArrivalGps();
    button.textContent = 'Recording arrival…';
    HTMLFormElement.prototype.submit.call(workerGpsArrivalForm);
  } catch (error) {
    if (Boolean(customerArrivalConfirmedAt)) {
      if (workerGpsArrivalFeedback) {
        workerGpsArrivalFeedback.className = 'alert alert-info';
        workerGpsArrivalFeedback.setAttribute('role', 'status');
        workerGpsArrivalFeedback.textContent = 'GPS telemetry is unavailable. Recording your independent arrival confirmation without coordinates, based on the customer’s prior confirmation.';
        workerGpsArrivalFeedback.hidden = false;
      }
      button.textContent = 'Recording arrival…';
      HTMLFormElement.prototype.submit.call(workerGpsArrivalForm);
      return;
    }
    if (workerGpsArrivalFeedback) {
      workerGpsArrivalFeedback.textContent = error instanceof Error ? error.message : 'Could not refresh GPS. Retry location access or use manual arrival confirmation.';
      workerGpsArrivalFeedback.hidden = false;
    }
    button.disabled = false;
    button.textContent = idleLabel;
    workerGpsArrivalForm.removeAttribute('aria-busy');
  }
});
const activeJobId = <?= $activeJob ? (int)$activeJob['id'] : 0 ?>;
if (activeJobId > 0) {
  let bookingStatusFailures = 0;
  let bookingStatusTimer = null;
  let bookingStatusController = null, bookingStatusInFlight = false, bookingStatusStopped = false, bookingStatusGeneration = 0;
  const bookingStatusIntervalMs = <?= $activeTravelBookingId > 0 ? 10000 : 30000 ?>;
  const bookingRefreshStatus = document.getElementById('bookingRefreshStatus');
  const initialLifecycleFingerprint = <?= json_encode($initialLifecycleFingerprint) ?>;
  const customerArrivalConfirmationNotice = document.getElementById('customerArrivalConfirmationNotice');
  async function refreshActiveBookingStatus() {
    if (bookingStatusStopped || bookingStatusInFlight || document.hidden || navigator.onLine === false) return;
    clearTimeout(bookingStatusTimer);
    bookingStatusInFlight = true;
    const generation = bookingStatusGeneration;
    const request = new AbortController(); bookingStatusController = request;
    const timeout = setTimeout(() => request.abort(), 12000);
    try {
      const response = await fetch('<?= BASE_URL ?>/api/booking_status.php?id=' + activeJobId, { cache: 'no-store', signal:request.signal });
      if (response.status === 401 || response.status === 403) {
        bookingStatusStopped = true;
        window.FixItWorkerGPS?.stop('Booking authorization ended. Refresh this selected booking and sign in if needed.');
        return;
      }
      const result = await response.json();
      if (bookingStatusStopped || generation !== bookingStatusGeneration) return;
      if (!response.ok || !result.success) throw new Error(result.error || 'Booking status refresh failed.');
      if (typeof result.lifecycle_fingerprint !== 'string') throw new Error('Booking lifecycle refresh returned an invalid state.');
      bookingStatusFailures = 0;
      if (result.customer_arrival_confirmed_at !== customerArrivalConfirmedAt) {
        customerArrivalConfirmedAt = result.customer_arrival_confirmed_at;
        if (customerArrivalConfirmationNotice) customerArrivalConfirmationNotice.hidden = !customerArrivalConfirmedAt;
        if (customerArrivalConfirmedAt) {
          const arrivalButton = workerGpsArrivalForm?.querySelector('button[type="submit"]');
          if (arrivalButton) arrivalButton.textContent = 'Confirm Arrival';
          const manualFallback = document.querySelector('[data-manual-arrival-fallback]');
          if (manualFallback) manualFallback.hidden = true;
        }
      }
      if (<?= $activeTravelBookingId ?> > 0 && (!result.tracking_eligible || result.travel_started_at_ms !== <?= $activeTravelBookingId ? (int)$activeJob['travel_started_at_ms'] : 0 ?>)) {
        window.FixItWorkerGPS?.stop('This travel session ended. Open another booking explicitly to start its location sharing.');
      }
      if (Boolean(result.cancellation_hold) !== <?= $activeCancellation ? 'true' : 'false' ?>) { window.location.reload(); return; }
      if (result.lifecycle_fingerprint !== initialLifecycleFingerprint) {
        window.location.reload(); return;
      }
      if (result.arrival_request_state !== <?= json_encode($arrivalRequestState) ?>) { window.location.reload(); return; }
      if (typeof result.travel_can_start === 'boolean' && result.travel_can_start !== <?= json_encode($initialTravelCanStart) ?>) {
        window.location.reload(); return;
      }
      if (result.status && result.status !== <?= json_encode($activeJob['status'] ?? '') ?>) {
        window.location.reload();
        return;
      }
      if (bookingRefreshStatus) bookingRefreshStatus.textContent = '';
    } catch (error) {
      if (bookingStatusStopped || generation !== bookingStatusGeneration) return;
      bookingStatusFailures = Math.min(bookingStatusFailures + 1, 6);
      if (bookingRefreshStatus) {
        bookingRefreshStatus.textContent = 'Could not refresh booking status; retrying automatically. Updates may be delayed.';
      }
    } finally {
      clearTimeout(timeout); bookingStatusInFlight = false; bookingStatusController = null;
      if (!bookingStatusStopped && generation === bookingStatusGeneration && !document.hidden && navigator.onLine !== false) {
        bookingStatusTimer = setTimeout(refreshActiveBookingStatus, Math.min(bookingStatusIntervalMs * (2 ** bookingStatusFailures), 60000));
      }
    }
  }
  bookingStatusTimer = setTimeout(refreshActiveBookingStatus, bookingStatusIntervalMs);
  window.addEventListener('pagehide', () => {
    bookingStatusStopped = true; bookingStatusGeneration++; bookingStatusController?.abort();
    if (bookingStatusTimer !== null) clearTimeout(bookingStatusTimer);
  }, { once: true });
  function resumeBookingStatus() {
    if (bookingStatusStopped) return;
    bookingStatusGeneration++; clearTimeout(bookingStatusTimer); bookingStatusController?.abort();
    bookingStatusFailures = 0;
    if (!document.hidden && navigator.onLine !== false) bookingStatusTimer = setTimeout(refreshActiveBookingStatus, 0);
  }
  document.addEventListener('visibilitychange', resumeBookingStatus);
  window.addEventListener('online', resumeBookingStatus);
  window.addEventListener('offline', resumeBookingStatus);
}

// Reschedule Booking
async function rescheduleBooking(id, csrf, version) {
    const agreement = await confirmWorkerCancellationPolicy(version);
    if (!agreement) return;
    const minDate = '<?= date('Y-m-d') ?>';
    const maxDate = '<?= (defined('BOOKING_MAX_HORIZON_DAYS') && (int)BOOKING_MAX_HORIZON_DAYS > 0) ? date('Y-m-d', strtotime('+' . (int)BOOKING_MAX_HORIZON_DAYS . ' days')) : '' ?>';
    const { value: datetime } = await SwalDark.fire({
        title: 'Propose Reschedule',
        html: `
            <div style="margin-bottom:12px;text-align:left;font-size:0.875rem;color:var(--text-secondary);">
                Select a 30-minute start time to propose to the customer. The booking's original selected work duration will be preserved:
            </div>
            <div style="display:flex;flex-direction:column;gap:10px;text-align:left;">
                <div>
                    <label style="font-size:0.75rem;font-weight:600;text-transform:uppercase;color:var(--text-muted);display:block;margin-bottom:4px;">Date</label>
                    <input type="date" id="resched-date" class="form-control" min="${minDate}"${maxDate ? ` max="${maxDate}"` : ''} value="${minDate}">
                </div>
                <div>
                    <label style="font-size:0.75rem;font-weight:600;text-transform:uppercase;color:var(--text-muted);display:block;margin-bottom:4px;">Standard Start Time</label>
                    <select id="resched-slot" class="form-control">
                        <option value="08:00">08:00 AM</option>
                        <option value="10:00">10:00 AM</option>
                        <option value="13:00">01:00 PM</option>
                        <option value="15:00">03:00 PM</option>
                        <option value="17:00">05:00 PM</option>
                    </select>
                </div>
            </div>
        `,
        focusConfirm: false,
        showCancelButton: true,
        confirmButtonText: 'Propose New Time',
        confirmButtonColor: '#F59E0B',
        preConfirm: () => {
            const date = document.getElementById('resched-date').value;
            const slot = document.getElementById('resched-slot').value;
            if (!date || !slot) {
                Swal.showValidationMessage('Please select both a date and a time slot');
                return false;
            }
            return date + ' ' + slot + ':00';
        }
    });

    if (datetime) {
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = '<?= BASE_URL ?>/api/booking.php';
        form.innerHTML = `<input type="hidden" name="action" value="reschedule"><input type="hidden" name="id" value="${id}"><input type="hidden" name="csrf_token" value="${csrf}"><input type="hidden" name="time" value="${datetime}">`;
        appendWorkerPolicyAgreement(form, agreement);
        document.body.appendChild(form);
        form.submit();
    }
}

// Accept Booking
async function acceptBooking(id, csrf, version) {
    const agreement = await confirmWorkerCancellationPolicy(version);
    if (!agreement) return;
    const result = typeof Swal === 'undefined' || typeof SwalDark === 'undefined' ? {isConfirmed: window.confirm('Accept this scheduled booking?')} : await SwalDark.fire({
        title: 'Accept Booking?',
        text: 'Are you sure you want to commit to this scheduled service time?',
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: 'Yes, Accept',
        confirmButtonColor: '#10B981'
    });

    if (result.isConfirmed) {
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = '<?= BASE_URL ?>/api/booking.php';
        form.innerHTML = `<input type="hidden" name="action" value="accept"><input type="hidden" name="id" value="${id}"><input type="hidden" name="csrf_token" value="${csrf}">`;
        appendWorkerPolicyAgreement(form, agreement);
        document.body.appendChild(form);
        form.submit();
    }
}

// Decline Booking
async function declineBooking(id, csrf, customerName) {
    const { value: reason } = await SwalDark.fire({
        title: 'Decline Booking',
        html: `Please provide a reason for declining <b>${customerName}</b>'s request. This will be sent to the customer.`,
        input: 'textarea',
        inputPlaceholder: 'e.g. Schedule conflict, out of coverage area...',
        inputAttributes: {
            'aria-label': 'Reason for declining'
        },
        showCancelButton: true,
        confirmButtonText: 'Decline Job',
        confirmButtonColor: '#EF4444',
        preConfirm: (text) => {
            if (!text || !text.trim()) {
                Swal.showValidationMessage('A reason is required to decline a booking');
            }
            return text ? text.trim() : '';
        }
    });

    if (reason) {
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = '<?= BASE_URL ?>/api/booking.php';
        form.innerHTML = `<input type="hidden" name="action" value="decline"><input type="hidden" name="id" value="${id}"><input type="hidden" name="csrf_token" value="${csrf}"><input type="hidden" name="reason" value="${reason.replace(/"/g, '&quot;')}">`;
        document.body.appendChild(form);
        form.submit();
    }
}

async function cancelAcceptedBooking(id, csrf) {
    const result = await SwalDark.fire({
        title: 'Cancel accepted booking?',
        text: 'The customer will be notified and prompted to rebook. This cannot be undone.',
        input: 'textarea',
        inputLabel: 'Reason for cancellation',
        inputPlaceholder: 'Explain why you need to cancel this booking',
        inputAttributes: { 'aria-label': 'Reason for cancellation' },
        showCancelButton: true,
        confirmButtonText: 'Cancel Booking',
        confirmButtonColor: '#EF4444',
        preConfirm: (value) => {
            if (!value || !value.trim()) {
                Swal.showValidationMessage('A reason is required to cancel this booking');
                return false;
            }
            return value.trim();
        }
    });

    if (result.isConfirmed && result.value) {
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = '<?= BASE_URL ?>/api/booking.php';
        for (const [name, value] of Object.entries({
            action: 'cancel',
            id: String(id),
            csrf_token: csrf,
            reason: result.value
        })) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;
            form.appendChild(input);
        }
        document.body.appendChild(form);
        form.submit();
    }
}

// Photo upload handling (real)
function handlePhotoSelection(input) {
  if (input.files && input.files[0]) {
    const reader = new FileReader();
    reader.onload = function(e) {
      document.getElementById('photoPreviewImg').src = e.target.result;
      document.getElementById('photoFileName').textContent = input.files[0].name;
      document.getElementById('photoUploadBox').style.display = 'none';
      document.getElementById('photoPreview').style.display = 'block';
      document.getElementById('completeForm').style.display = 'block';
    }
    reader.readAsDataURL(input.files[0]);
  }
}

function removePhoto() {
  document.getElementById('proofInput').value = '';
  document.getElementById('photoPreviewImg').src = "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 1 1'/%3E";
  document.getElementById('photoUploadBox').style.display = 'block';
  document.getElementById('photoPreview').style.display = 'none';
  document.getElementById('completeForm').style.display = 'none';
}

// (Live notifications are now handled globally in includes/header.php)

document.getElementById('toggleAvailabilityForm')?.addEventListener('submit', async function(e) {
  e.preventDefault();
  const form = this;
  const btn = document.getElementById('btnToggleAvail');
  const inputVal = document.getElementById('availInputVal');
  const label = document.getElementById('availLabel');
  const dot = form.closest('div')?.querySelector('.status-dot');
  
  if (btn) {
    btn.disabled = true;
    btn.textContent = 'Updating...';
  }

  const formData = new FormData(form);
  formData.append('ajax', '1');

  try {
    const res = await fetch(form.action, {
      method: 'POST',
      body: formData,
      headers: { 'X-Requested-With': 'XMLHttpRequest' }
    });
    const data = await res.json();
    if (data.success) {
      const isOnline = Boolean(data.is_available);
      inputVal.value = isOnline ? '0' : '1';
      btn.textContent = isOnline ? 'Go Offline' : 'Go Online';
      btn.className = 'btn btn-sm ' + (isOnline ? 'btn-danger' : 'btn-primary');
      if (label) label.textContent = isOnline ? 'Online & Available' : 'Offline';
      if (dot) dot.style.background = isOnline ? 'var(--color-secondary)' : 'var(--text-muted)';
      SwalToast.fire({ icon: 'success', title: data.message });
    } else {
      SwalToast.fire({ icon: 'error', title: data.message || 'Could not update availability' });
      btn.textContent = inputVal.value === '0' ? 'Go Offline' : 'Go Online';
    }
  } catch (err) {
    form.submit();
  } finally {
    if (btn) btn.disabled = false;
  }
});
</script>
<script src="<?= BASE_URL ?>/assets/js/disclosure_motion.js?v=<?= filemtime(__DIR__ . '/../assets/js/disclosure_motion.js') ?>"></script>
<script>window.FixItDisclosureMotion.enhanceDetails(document);</script>
<script src="<?= BASE_URL ?>/assets/js/worker_dashboard.js?v=<?= filemtime(__DIR__ . '/../assets/js/worker_dashboard.js') ?>"></script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
