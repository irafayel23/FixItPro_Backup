<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/booking_lifecycle_stepper.php';
requireLogin(ROLE_CUSTOMER);
require_once __DIR__ . '/../includes/payment_acknowledgment_view.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteTravelService.php';
require_once __DIR__ . '/../includes/classes/ArrivalPolicy.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteAccountabilityService.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteSettlementService.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteReviewService.php';
require_once __DIR__ . '/../includes/classes/BookingCancellation.php';
require_once __DIR__ . '/../includes/phase5d_maintenance.php';
require_once __DIR__ . '/../includes/specific_review_panel.php';
require_once __DIR__ . '/../includes/booking_lifecycle_fingerprint.php';
$user = getCurrentUser();
$pdo  = getDB();

$bookingId = (int)($_GET['booking_id'] ?? $_GET['id'] ?? 0);
$scopeSql = BookingPricing::serviceScopeSql('b', 'c');
$trackingFields = BookingCancellation::trackingFields($pdo);
$stmt = $pdo->prepare("
    SELECT b.*, {$trackingFields}, {$scopeSql} AS cat_name, c.icon AS cat_icon,
           u.name AS worker_name, u.phone AS worker_phone, u.avatar AS worker_avatar,
           u.is_active AS worker_active,
           COALESCE(
               (SELECT ROUND(AVG(r.rating), 2) FROM reviews r WHERE r.worker_id = u.id AND " . SpecificQuoteReviewService::publishedWorkerReviewSql($pdo, 'r') . "),
               wp.avg_rating,
               0.00
           ) AS avg_rating,
           (SELECT COUNT(*) FROM reviews r WHERE r.worker_id = u.id AND " . SpecificQuoteReviewService::publishedWorkerReviewSql($pdo, 'r') . ") AS review_count,
           b.hourly_rate_snapshot AS hourly_rate,
           EXISTS(SELECT 1 FROM booking_status_history bh
               WHERE bh.booking_id=b.id AND bh.to_status='cancelled'
                 AND bh.reason LIKE '%unanswered-response SLA%') AS sla_expired
    FROM bookings b
    LEFT JOIN categories c ON b.category_id = c.id
    JOIN users u ON b.worker_id = u.id
    JOIN worker_profiles wp ON wp.user_id = u.id
    WHERE b.id = ? AND b.customer_id = ?
");
$stmt->execute([$bookingId, $user['id']]);
$booking = $stmt->fetch();
$displayStatus = (string)($booking['status'] ?? '');
if ($displayStatus === 'cancelled' && !empty($booking['sla_expired'])) $displayStatus = 'expired';
$displayStatusLabel = ucwords(str_replace('_', ' ', $displayStatus));
$rebookingUrl = null;
if ($booking && $displayStatus === 'expired') {
    if (($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote') {
        $requestedServicesStmt = $pdo->prepare('SELECT DISTINCT service_id FROM booking_requested_services WHERE booking_id=? ORDER BY service_id');
        $requestedServicesStmt->execute([$bookingId]);
        $requestedServiceIds = array_map('intval', $requestedServicesStmt->fetchAll(PDO::FETCH_COLUMN));
        $rebookingUrl = BASE_URL . '/customer/discover.php';
        if ($requestedServiceIds) {
            $rebookingUrl .= '?' . http_build_query(['services' => implode(',', $requestedServiceIds)]);
        }
    } else {
        $rebookingUrl = BASE_URL . '/customer/book.php';
        if (!empty($booking['category_id'])) {
            $rebookingUrl .= '?' . http_build_query(['category' => (int)$booking['category_id']]);
        }
    }
}

$trackingEligible = false;
$manualArrivalRequest = null;
$arrivalRequestState = '';
$completedPayment = null;
$specificTravelEnabled = $booking && ($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote' && SpecificQuoteTravelService::enabled($pdo);
$arrivalRadiusMeters = ($booking && ($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote')
  ? ArrivalPolicy::specificQuoteRadiusMeters()
  : (float)SHARED_GEOFENCE_RADIUS_METERS;
$specificTravelAuth = $specificTravelEnabled ? SpecificQuoteTravelService::latestForBooking($pdo, $bookingId) : null;
$initialSettlement = $booking && ($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote'
  ? SpecificQuoteSettlementService::latestForBooking($pdo, $bookingId)
  : null;
$initialPaymentAcknowledgment = $booking ? PaymentAcknowledgmentService::getForBooking($pdo, $bookingId) : null;
$initialLifecycleFingerprint = bookingLifecycleFingerprint([
  'status' => $booking['status'] ?? null,
  'travel_auth_status' => $specificTravelAuth['status'] ?? null,
  'travel_started_at' => $booking['travel_started_at'] ?? null,
  'started_at' => $booking['started_at'] ?? null,
  'completed_at' => $booking['completed_at'] ?? null,
  'customer_arrival_confirmed_at' => $specificTravelAuth['customer_arrival_confirmed_at'] ?? null,
  'worker_arrival_confirmed_at' => $specificTravelAuth['worker_arrival_confirmed_at'] ?? null,
  'worker_arrival_method' => $specificTravelAuth['worker_arrival_method'] ?? null,
  'arrival_method' => ($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote' ? ($booking['arrival_method'] ?? null) : null,
  'arrived_at' => ($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote' ? ($booking['arrival_verified_at'] ?? null) : null,
  'mutual_arrival_verified_at' => $specificTravelAuth['arrival_verified_at'] ?? null,
  'customer_safety_acknowledged_at' => $specificTravelAuth['customer_safety_acknowledged_at'] ?? null,
  'worker_safety_acknowledged_at' => $specificTravelAuth['worker_safety_acknowledged_at'] ?? null,
  'safety_verified_at' => $specificTravelAuth['safety_verified_at'] ?? null,
  'work_started_at' => $specificTravelAuth['work_started_at'] ?? null,
  'completion_status' => $specificTravelAuth['completion_status'] ?? 'none',
  'worker_completion_submitted_at' => $specificTravelAuth['worker_completion_submitted_at'] ?? null,
  'customer_completion_confirmed_at' => $specificTravelAuth['customer_completion_confirmed_at'] ?? null,
  'customer_completion_disputed_at' => $specificTravelAuth['customer_completion_disputed_at'] ?? null,
  'completion_verified_at' => $specificTravelAuth['completion_verified_at'] ?? null,
  'settlement_status' => $initialSettlement['status'] ?? null,
  'settlement_id' => $initialSettlement['id'] ?? null,
  'payment_ack_status' => $initialPaymentAcknowledgment['status'] ?? null,
  'payment_ack_version' => $initialPaymentAcknowledgment['version'] ?? null,
  'cancellation_hold' => (bool)($booking['cancellation_hold'] ?? false),
  'review_count' => (int)($booking['review_count'] ?? 0),
  'updated_at' => $booking['updated_at'] ?? null,
]);
$readinessExpired = $specificTravelAuth !== null && TravelDelayPolicy::readinessExpired($specificTravelAuth, time());
$originalArrivalSeconds = $specificTravelAuth !== null ? TravelDelayPolicy::originalArrivalSeconds($specificTravelAuth) : null;
$delayRemedyAvailable = $specificTravelEnabled && SpecificQuoteTravelService::isDeparted($booking)
  && $specificTravelAuth !== null && TravelDelayPolicy::remedyAvailable($specificTravelAuth, time());
if ($specificTravelEnabled && SpecificQuoteTravelService::isDeparted($booking) && (bool)$booking['worker_active']) {
  $trackingEligible = true;
}
if ($booking && ($booking['booking_model'] ?? 'legacy_hourly') === 'legacy_hourly') {
  if ($booking['status'] === 'completed') {
    $completedPayment = PaymentAcknowledgmentService::getForBooking($pdo, $bookingId);
  }
  $arrivalStateStmt = $pdo->prepare('SELECT id,status FROM booking_arrival_requests WHERE booking_id=? ORDER BY id DESC LIMIT 1');
  $arrivalStateStmt->execute([$bookingId]);
  $arrivalState = $arrivalStateStmt->fetch();
  $arrivalRequestState = $arrivalState ? $arrivalState['id'] . ':' . $arrivalState['status'] : '';
  $trackingEligible = $booking['status'] === 'accepted'
    && !empty($booking['travel_started_at'])
    && !empty($booking['travel_started_at_ms'])
    && empty($booking['proposed_time'])
    && (bool)$booking['worker_active'];
  if ($trackingEligible || ($booking['status'] === 'arrived' && empty($booking['proposed_time']) && (bool)$booking['worker_active'])) {
    $requestStmt = $pdo->prepare("SELECT id, reason, gps_failure_details, requested_at FROM booking_arrival_requests WHERE booking_id=? AND status='pending' ORDER BY requested_at DESC LIMIT 1");
    $requestStmt->execute([$bookingId]);
    $manualArrivalRequest = $requestStmt->fetch() ?: null;
  }
}

$pageTitle = 'Track Worker';
$extraHead = '<link rel="stylesheet" href="' . e(BASE_URL) . '/assets/css/customer_phase2b.css?v=1">';
$trackingModal = ($_GET['modal'] ?? '') === '1';
header('Cache-Control: no-store, private');
include __DIR__ . '/../includes/header.php';
?>

<?php if ($booking && ($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote' && !$trackingEligible): ?>
<p id="lifecycleRefreshStatus" class="alert alert-info" role="status" aria-live="polite" hidden style="max-width:760px;margin:.75rem auto;"></p>
<?php endif; ?>
<?php
require_once __DIR__.'/../includes/work_day_view.php';
if (!empty($booking['accepted_quotation_id'])) showWorkDays(BookingWorkDays::rows($pdo,(int)$booking['id'],(int)$booking['accepted_quotation_id']),'Project progress',$booking['status']==='cancelled');
?>
<div class="page-header tracking-page-header">
  <div>
    <h1><?= svgIcon('map', 28) ?> Track Worker</h1>
    <p><?= $booking && $trackingEligible ? 'Booking-specific travel tracking for Booking #' . $bookingId : 'Booking location status' ?></p>
  </div>
  <?php if ($booking): ?>
  <span id="booking-status-badge" class="booking-status-badge" data-status="<?= e($displayStatus) ?>" aria-live="polite" aria-atomic="true"><?= e($displayStatusLabel) ?></span>
  <?php endif; ?>
  <?php if ($rebookingUrl): ?>
  <a href="<?= e($rebookingUrl) ?>" class="btn btn-primary btn-sm">Rebook these services</a>
  <?php endif; ?>
</div>

<?php if ($manualArrivalRequest): ?>
<div class="card" style="margin:0 auto 1rem;max-width:900px;padding:1rem">
  <h3>Manual arrival confirmation requested</h3>
  <p><strong>Worker's reason:</strong> <?= e($manualArrivalRequest['reason']) ?></p>
  <p><strong>GPS failure details:</strong> <?= e($manualArrivalRequest['gps_failure_details']) ?></p>
  <p>Confirm only if the worker is physically at your service address. Your confirmation records arrival without GPS and lets the worker proceed to Start Work. If they have not arrived, choose Do not confirm.</p>
  <?php foreach (['approve_manual_arrival' => 'Confirm arrival', 'reject_manual_arrival' => 'Do not confirm'] as $action => $label): ?>
  <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:inline-block;margin:.25rem">
    <input type="hidden" name="action" value="<?= e($action) ?>">
    <input type="hidden" name="id" value="<?= (int)$bookingId ?>">
    <input type="hidden" name="request_id" value="<?= (int)$manualArrivalRequest['id'] ?>">
    <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
    <input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$bookingId ?>">
    <button type="submit" class="btn <?= $action === 'approve_manual_arrival' ? 'btn-secondary' : 'btn-ghost' ?>" data-confirm="<?= $action === 'approve_manual_arrival' ? 'Confirm the worker is physically at your service address?' : 'Decline this request? The worker will be notified.' ?>"><?= e($label) ?></button>
  </form>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($specificTravelEnabled && SpecificQuoteTravelService::isDeparted($booking)): ?>
<div class="card specific-travel-card" style="max-width:900px;margin:0 auto 1rem;padding:1rem;" <?= !$delayRemedyAvailable ? 'data-delay-remedy-pending="1"' : '' ?>>
  <div class="specific-travel-card__header" style="display:flex;justify-content:space-between;align-items:center;gap:.75rem;flex-wrap:wrap;">
    <div>
      <strong><?= $trackingEligible ? 'Specific-Service Travel Active' : 'Specific-Service Travel Unavailable' ?></strong>
      <span style="font-size:.875rem;color:var(--text-secondary);"> · Worker departure was recorded<?= $specificTravelAuth ? ' (ETA ~' . (int)$specificTravelAuth['estimated_travel_minutes'] . ' min)' : '' ?>. Emergency withdrawal remains available.</span>
      <?php if ($originalArrivalSeconds !== null): ?>
        <p style="font-size:.82rem;margin:.4rem 0 0;">Original agreed arrival: <?= e(date('M d, g:i A', $originalArrivalSeconds)) ?>. <span id="specificReportedEta"><?= !empty($specificTravelAuth['reported_expected_arrival_at']) ? 'Latest worker-reported arrival: ' . e(date('M d, g:i A', strtotime((string)$specificTravelAuth['reported_expected_arrival_at']))) . '.' : 'No updated worker estimate reported.' ?></span></p>
      <?php endif; ?>
    </div>
    <details class="specific-action-details">
      <summary class="btn btn-outline-danger btn-sm">Emergency / Safety Withdrawal</summary>
      <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;margin-top:.5rem;min-width:260px;">
        <input type="hidden" name="action" value="emergency_withdraw">
        <input type="hidden" name="id" value="<?= (int)$booking['id'] ?>">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$booking['id'] ?>">
        <label>Emergency / safety reason (min 10 chars)<textarea class="form-control" name="reason" required minlength="10" maxlength="1000" rows="3"></textarea></label>
        <button type="submit" class="btn btn-secondary btn-sm">Confirm Emergency Withdrawal</button>
      </form>
    </details>
  </div>
  <?php if ($specificTravelAuth): ?>
    <?php
      $customerArrivalConfirmed = !empty($specificTravelAuth['customer_arrival_confirmed_at']);
      $workerArrivalConfirmed = !empty($specificTravelAuth['worker_arrival_confirmed_at']);
      $workerArrivalMethod = (string)($specificTravelAuth['worker_arrival_method'] ?? '');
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
  <div style="margin:.75rem 0;">
    <?php if ($specificTravelAuth && empty($specificTravelAuth['customer_arrival_confirmed_at'])): ?>
      <form class="specific-arrival-confirmation-form" method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;">
        <input type="hidden" name="action" value="confirm_customer_arrival"><input type="hidden" name="id" value="<?= (int)$bookingId ?>">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$bookingId ?>">
        <p style="margin:0;">Confirm only after checking that the worker is physically at the agreed destination. Your confirmation is independent of the worker's GPS or manual report.</p>
        <?php if (!empty($booking['recipient_name'])): ?>
          <label><input type="checkbox" name="recipient_checked" value="1" required> I checked with the authorized recipient (<?= e($booking['recipient_name']) ?>) that the worker arrived.</label>
        <?php endif; ?>
        <?php if ($specificTravelAuth['worker_arrival_method'] === 'manual'): ?>
          <p style="margin:0;">Worker requested manual confirmation: <?= e((string)$specificTravelAuth['worker_arrival_reason']) ?>. GPS issue: <?= e((string)$specificTravelAuth['worker_gps_failure']) ?>.</p>
        <?php endif; ?>
        <button type="submit" class="btn btn-secondary btn-sm">Independently confirm physical arrival</button>
      </form>
    <?php else: ?>
      <p role="status">Your arrival confirmation is recorded. Waiting for the worker's independent confirmation.</p>
    <?php endif; ?>
  </div>
  <?php if ($delayRemedyAvailable): ?>
    <div id="delayRemedyActions" style="margin-top:.75rem;display:grid;gap:.5rem;">
      <strong>Arrival is over 30 minutes past the original agreed ETA. Choose what works for you:</strong>
      <form method="POST" action="<?= BASE_URL ?>/api/booking.php">
        <input type="hidden" name="action" value="choose_delay_remedy"><input type="hidden" name="delay_choice" value="continue_waiting"><input type="hidden" name="id" value="<?= (int)$bookingId ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$bookingId ?>">
        <button type="submit" class="btn btn-secondary btn-sm">Continue waiting</button>
      </form>
      <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.4rem;">
        <input type="hidden" name="action" value="choose_delay_remedy"><input type="hidden" name="delay_choice" value="request_reschedule"><input type="hidden" name="id" value="<?= (int)$bookingId ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$bookingId ?>">
        <label>Reason for requesting a mutually agreed new appointment<textarea class="form-control" name="reason" minlength="5" maxlength="1000" required></textarea></label>
        <button type="submit" class="btn btn-secondary btn-sm">Request rescheduling</button>
      </form>
      <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.4rem;">
        <input type="hidden" name="action" value="choose_delay_remedy"><input type="hidden" name="delay_choice" value="cancel"><input type="hidden" name="id" value="<?= (int)$bookingId ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$bookingId ?>">
        <label>Reason for penalty-free cancellation<textarea class="form-control" name="reason" minlength="5" maxlength="1000" required></textarea></label>
        <button type="submit" class="btn btn-danger btn-sm">Cancel without penalty</button>
      </form>
    </div>
  <?php endif; ?>
  <?php if ($specificTravelEnabled && SpecificQuoteAccountabilityService::schemaReady($pdo) && $specificTravelAuth && !empty($specificTravelAuth['worker_arrival_confirmed_at'])): ?>
    <details class="specific-action-details" style="margin-top:.75rem;">
      <summary class="btn btn-outline-danger btn-sm">Report False Arrival</summary>
      <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;margin-top:.5rem;">
        <input type="hidden" name="action" value="report_false_arrival"><input type="hidden" name="id" value="<?= (int)$booking['id'] ?>">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$booking['id'] ?>">
        <?php if (!empty($booking['recipient_name'])): ?>
          <label><input type="checkbox" name="recipient_consulted" value="1" required> I consulted with <?= e($booking['recipient_name']) ?> before reporting false arrival.</label>
        <?php endif; ?>
        <label>False-arrival details (min 10 chars)<textarea class="form-control" name="reason" minlength="10" maxlength="1000" required rows="3"></textarea></label>
        <button type="submit" class="btn btn-danger btn-sm">Submit False-Arrival Dispute</button>
      </form>
    </details>
  <?php endif; ?>
</div>
<?php if (!$delayRemedyAvailable && empty($specificTravelAuth['worker_arrival_confirmed_at']) && $originalArrivalSeconds !== null): ?>
<script>setTimeout(() => location.reload(), <?= min(2147483647, max(1000, ($originalArrivalSeconds + TravelDelayPolicy::customerRemedyMinutes() * 60 - time()) * 1000 + 1000)) ?>);</script>
<?php endif; ?>
<?php endif; ?>

<?php if (!$booking): ?>
<div class="card" style="text-align:center;padding:4rem 2rem;margin-top:2rem;">
  <div style="font-size:4rem;margin-bottom:1rem;color:var(--color-primary);"><?= svgIcon('pin', 64) ?></div>
  <h2 style="margin-bottom:0.5rem"><?= $bookingId > 0 ? 'Booking unavailable' : 'No Active Bookings' ?></h2>
  <p style="color:var(--text-muted);margin-bottom:1.5rem"><?= $bookingId > 0 ? 'This booking could not be opened. Check Booking History for bookings available to your account.' : "You don't have any active bookings to track right now." ?></p>
  <a href="<?= BASE_URL ?>/customer/<?= BookingPricing::specificQuoteEnabled($pdo) ? 'discover.php' : 'book.php' ?>" class="btn btn-primary">Book a Service</a>
</div>
<?php elseif (($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote' && ($booking['status'] ?? '') === 'arrived'): ?>
<div style="max-width:760px;margin:1.25rem auto 0;">
  <?= renderBookingLifecycleStepper($booking, ROLE_CUSTOMER, [
    'safety_confirmed' => !empty($specificTravelAuth['safety_verified_at']),
    'viewer_safety_confirmed' => !empty($specificTravelAuth['customer_safety_acknowledged_at']),
  ]) ?>
</div>
<div class="card specific-quote-lifecycle-card specific-quote-lifecycle-card--arrival" style="max-width:760px;margin:.75rem auto 2rem;padding:1.5rem;">
  <h2>Mutual Arrival Verified</h2>
  <p>Both independent confirmations were recorded. Live travel tracking has ended.</p>
  <?php if ($specificTravelAuth): ?>
    <div class="specific-verification-grid" aria-label="On-site safety acknowledgment status">
      <div class="specific-verification-item">
        <span>Customer safety</span>
        <strong class="specific-verification-badge <?= !empty($specificTravelAuth['customer_safety_acknowledged_at']) ? 'is-confirmed' : 'is-pending' ?>"><?= !empty($specificTravelAuth['customer_safety_acknowledged_at']) ? 'Acknowledged' : 'Pending' ?></strong>
      </div>
      <div class="specific-verification-item">
        <span>Worker safety</span>
        <strong class="specific-verification-badge <?= !empty($specificTravelAuth['worker_safety_acknowledged_at']) ? 'is-confirmed' : 'is-pending' ?>"><?= !empty($specificTravelAuth['worker_safety_acknowledged_at']) ? 'Acknowledged' : 'Pending' ?></strong>
      </div>
    </div>
  <?php endif; ?>
  <?php if ($specificTravelEnabled && $specificTravelAuth && SpecificQuoteTravelService::safetySchemaReady($pdo)): ?>
    <?php if (empty($specificTravelAuth['customer_safety_acknowledged_at'])): ?>
      <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.6rem;margin-bottom:1rem;">
        <input type="hidden" name="action" value="acknowledge_customer_safety">
        <input type="hidden" name="id" value="<?= (int)$bookingId ?>">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$bookingId ?>">
        <p style="margin:0;">Confirm that the service area is safe for work to begin. This safety check does not waive your rights or prevent future complaints.</p>
        <?php if (!empty($booking['recipient_name'])): ?>
          <label><input type="checkbox" name="recipient_checked" value="1" required> I checked with the authorized recipient (<strong><?= e($booking['recipient_name']) ?></strong>) that the service area is safe.</label>
        <?php endif; ?>
        <button type="submit" class="btn btn-primary btn-sm">Acknowledge On-Site Safety</button>
      </form>
    <?php elseif (empty($specificTravelAuth['safety_verified_at'])): ?>
      <p role="status" style="margin-bottom:1rem;">Your safety acknowledgment is recorded. Waiting for the worker's independent safety acknowledgment.</p>
    <?php else: ?>
      <div class="alert alert-success" role="status" style="margin-bottom:1rem;">
        Both parties acknowledged on-site safety. Waiting for the worker to start work.
      </div>
    <?php endif; ?>
  <?php else: ?>
    <p>Work remains unavailable until mutual safety acknowledgment is enabled.</p>
  <?php endif; ?>
  <details class="specific-action-details" style="margin-bottom:1rem;"><summary class="btn btn-outline-danger btn-sm">Report Unsafe Conditions / Emergency Withdrawal</summary>
    <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;margin-top:.5rem;">
      <input type="hidden" name="action" value="emergency_withdraw"><input type="hidden" name="id" value="<?= (int)$bookingId ?>">
      <input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$bookingId ?>">
      <label>Unsafe condition / emergency reason<textarea class="form-control" name="reason" minlength="10" maxlength="1000" required></textarea></label>
      <button type="submit" class="btn btn-secondary btn-sm">Confirm Emergency Withdrawal</button>
    </form>
  </details>
  <a class="btn btn-secondary btn-sm" href="<?= BASE_URL ?>/quotation_requests.php?id=<?= (int)$bookingId ?>">View accepted quotation</a>
</div>
<?php elseif (($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote' && !$trackingEligible): ?>
<?php
  $trStatus = $displayStatus !== '' ? $displayStatus : 'accepted';
  $trPayment = ($trStatus === 'completed' && PaymentAcknowledgmentService::installed($pdo))
    ? PaymentAcknowledgmentService::getForBooking($pdo, (int)$booking['id'])
    : null;
  $trPayStatus = (string)($trPayment['status'] ?? '');
  $trCashConfirmed = $trPayStatus === PaymentAcknowledgmentService::STATUS_CONFIRMED;
?>
<div style="max-width:760px;margin:1.25rem auto 0;">
  <?= renderBookingLifecycleStepper($booking, ROLE_CUSTOMER, [
    'readiness_requested' => !empty($specificTravelAuth['readiness_requested_at']) && empty($specificTravelAuth['readiness_confirmed_at']),
    'safety_confirmed' => !empty($specificTravelAuth['safety_verified_at']),
    'viewer_safety_confirmed' => !empty($specificTravelAuth['customer_safety_acknowledged_at']),
    'completion_reported' => ($specificTravelAuth['completion_status'] ?? '') === 'submitted',
    'completion_disputed' => ($specificTravelAuth['completion_status'] ?? '') === 'disputed',
    'viewer_cash_confirmed' => $trCashConfirmed,
    'both_cash_confirmed' => $trCashConfirmed,
    'cash_disputed' => $trPayStatus === PaymentAcknowledgmentService::STATUS_DISPUTED,
    'review_url' => BASE_URL . '/customer/reviews.php?booking_id=' . (int)$booking['id'],
  ]) ?>
</div>
<div class="card specific-quote-lifecycle-card" style="max-width:760px;margin:.75rem auto 2rem;padding:1.5rem;">
  <?php
    $trackingCardTitle = match ($trStatus) {
      'quotation_pending' => 'Quotation &amp; Acceptance Pending',
      'accepted' => 'Specific-Service Travel Readiness',
      'in_progress' => 'Service Execution &amp; Completion',
      'completed' => 'Service Completed — Settlement &amp; Review',
      'cancelled' => 'Booking Cancelled',
      'declined' => 'Quotation Request Declined',
      'expired' => 'Quotation Request Expired',
      default => 'Specific-Service Booking Status',
    };
  ?>
  <h2 style="margin-top:0;"><?= $trackingCardTitle ?></h2>
  <p style="color:var(--text-secondary);margin-bottom:1rem;">
    Agreed schedule: <strong><?= e(date('M d, Y · g:i A', strtotime((string)$booking['scheduled_at']))) ?></strong> · <?= e($booking['address']) ?>
  </p>
  <?php if ($specificTravelEnabled && ($booking['status'] ?? '') === 'accepted'): ?>
    <?php if ($specificTravelAuth && $specificTravelAuth['status'] === 'requested'): ?>
      <div class="alert alert-info" role="status" style="margin-bottom:1rem;">
        Your worker requested readiness confirmation to depart (estimated travel: <strong>~<?= (int)$specificTravelAuth['estimated_travel_minutes'] ?> min</strong>).
      </div>
      <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.75rem;margin-bottom:1rem;">
        <input type="hidden" name="action" value="confirm_travel_readiness">
        <input type="hidden" name="id" value="<?= (int)$booking['id'] ?>">
        <input type="hidden" name="auth_id" value="<?= (int)$specificTravelAuth['id'] ?>">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$booking['id'] ?>">
        <?php if (!empty($booking['recipient_name'])): ?>
          <label style="display:flex;align-items:center;gap:.5rem;">
            <input type="checkbox" name="recipient_ready" value="1" required>
            <span>I confirm that the authorized adult recipient (<strong><?= e($booking['recipient_name']) ?></strong>) is ready at the service location.</span>
          </label>
        <?php endif; ?>
        <button type="submit" class="btn btn-secondary">Confirm Worker Readiness for Departure</button>
      </form>
      <details class="specific-action-details" style="margin-bottom:1rem;">
        <summary class="btn btn-ghost btn-sm">Withdraw / Not Ready Yet</summary>
        <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;margin-top:.5rem;">
          <input type="hidden" name="action" value="withdraw_travel_readiness">
          <input type="hidden" name="id" value="<?= (int)$booking['id'] ?>">
          <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
          <input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$booking['id'] ?>">
          <input type="text" class="form-control" name="reason" required minlength="5" maxlength="500" placeholder="Reason you are not ready yet">
          <button type="submit" class="btn btn-secondary btn-sm">Withdraw Readiness</button>
        </form>
      </details>
    <?php elseif ($specificTravelAuth && $specificTravelAuth['status'] === 'confirmed' && !$readinessExpired): ?>
      <div class="alert alert-success" role="status" style="margin-bottom:1rem;">
        Readiness confirmed (ETA ~<?= (int)$specificTravelAuth['estimated_travel_minutes'] ?> min). Waiting for the worker to depart.
      </div>
      <details style="margin-bottom:1rem;">
        <summary class="btn btn-ghost btn-sm">Withdraw Readiness</summary>
        <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;margin-top:.5rem;">
          <input type="hidden" name="action" value="withdraw_travel_readiness">
          <input type="hidden" name="id" value="<?= (int)$booking['id'] ?>">
          <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
          <input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$booking['id'] ?>">
          <input type="text" class="form-control" name="reason" required minlength="5" maxlength="500" placeholder="Reason for withdrawing readiness">
          <button type="submit" class="btn btn-secondary btn-sm">Withdraw Readiness</button>
        </form>
      </details>
    <?php else: ?>
      <p style="color:var(--text-muted);margin-bottom:1rem;">
        <?php if ($readinessExpired): ?>
          Customer readiness expired before departure. Waiting for the worker to request fresh confirmation.
        <?php elseif ($specificTravelAuth && in_array($specificTravelAuth['status'], ['invalidated','withdrawn'], true)): ?>
          Previous travel readiness was <?= e($specificTravelAuth['status']) ?>. Waiting for a fresh readiness request on the appointment day.
        <?php else: ?>
          Waiting for the worker to request readiness confirmation on your scheduled appointment day.
        <?php endif; ?>
      </p>
    <?php endif; ?>
    <details style="margin-bottom:1rem;">
      <summary class="btn btn-outline-danger btn-sm">Cancel Booking (Pre-departure)</summary>
      <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;margin-top:.5rem;">
        <input type="hidden" name="action" value="cancel">
        <input type="hidden" name="id" value="<?= (int)$booking['id'] ?>">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$booking['id'] ?>">
        <label>Cancellation reason<textarea class="form-control" name="reason" required minlength="5" maxlength="1000" rows="3"></textarea></label>
        <button type="submit" class="btn btn-secondary btn-sm">Confirm Pre-Departure Cancel</button>
      </form>
    </details>
  <?php elseif (($booking['status'] ?? '') === 'arrived' && $specificTravelAuth && SpecificQuoteTravelService::safetySchemaReady($pdo)): ?>
    <div class="alert alert-success" role="status" style="margin-bottom:1rem;">
      Mutual arrival verified. Live travel tracking has ended.
    </div>
    <?php if (empty($specificTravelAuth['customer_safety_acknowledged_at'])): ?>
      <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.6rem;margin-bottom:1rem;">
        <input type="hidden" name="action" value="acknowledge_customer_safety">
        <input type="hidden" name="id" value="<?= (int)$booking['id'] ?>">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$booking['id'] ?>">
        <p style="margin:0;">Confirm that the service area is safe for work to begin. This safety check does not waive your rights or prevent future complaints.</p>
        <?php if (!empty($booking['recipient_name'])): ?>
          <label><input type="checkbox" name="recipient_checked" value="1" required> I checked with the authorized recipient (<strong><?= e($booking['recipient_name']) ?></strong>) that the service area is safe.</label>
        <?php endif; ?>
        <button type="submit" class="btn btn-primary btn-sm">Acknowledge On-Site Safety</button>
      </form>
    <?php elseif (empty($specificTravelAuth['safety_verified_at'])): ?>
      <p role="status" style="margin-bottom:1rem;">Your safety acknowledgment is recorded. Waiting for the worker's independent safety acknowledgment.</p>
    <?php else: ?>
      <div class="alert alert-success" role="status" style="margin-bottom:1rem;">
        Both parties acknowledged on-site safety. Waiting for the worker to start work.
      </div>
    <?php endif; ?>
    <details style="margin-bottom:1rem;">
      <summary class="btn btn-outline-danger btn-sm">Report Unsafe Conditions / Emergency Withdrawal</summary>
      <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;margin-top:.5rem;">
        <input type="hidden" name="action" value="emergency_withdraw">
        <input type="hidden" name="id" value="<?= (int)$booking['id'] ?>">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$booking['id'] ?>">
        <label>Unsafe condition / emergency reason (min 10 chars)<textarea class="form-control" name="reason" required minlength="10" maxlength="1000" rows="3"></textarea></label>
        <button type="submit" class="btn btn-secondary btn-sm">Confirm Emergency Withdrawal</button>
      </form>
    </details>
  <?php elseif (($booking['status'] ?? '') === 'in_progress'): ?>
    <?php if ($specificTravelEnabled && $specificTravelAuth && SpecificQuoteTravelService::completionSchemaReady($pdo) && !empty($booking['accepted_quotation_id'])): ?>
      <?php $agreedServices = SpecificQuoteTravelService::agreedServices($pdo, (int)$booking['id'], (int)$booking['accepted_quotation_id']); ?>
      <?php if (($specificTravelAuth['completion_status'] ?? 'none') === 'none'): ?>
        <div class="alert alert-info" role="status" style="margin-bottom:1rem;">
          Service is in progress on your agreed quotation services.
        </div>
      <?php elseif ($specificTravelAuth['completion_status'] === 'submitted'): ?>
        <div class="alert alert-info" role="status" style="margin-bottom:1rem;">
          Your worker submitted an itemized completion report. Review the performed services below and confirm or report any defect.
        </div>
        <div class="completion-report-review-list" style="display:grid;gap:.5rem;margin-bottom:1rem;">
          <?php foreach ($agreedServices as $svc): ?>
            <article class="completion-service-card">
              <strong><?= e($svc['service_name_snapshot']) ?></strong>:
              <?php
                $unitPartial = $svc['progress_status'] === 'completed'
                    && $svc['completion_actual_quantity'] !== null
                    && formatServiceQuantityLabel($svc['completion_actual_quantity']) !== formatServiceQuantityLabel($svc['approved_quantity']);
                $fixedPartial = $svc['progress_status'] === 'completed'
                    && is_string($svc['completion_incomplete_scope'])
                    && trim($svc['completion_incomplete_scope']) !== '';
              ?>
              <span><?= $svc['progress_status'] !== 'completed' ? 'Not completed' : (($unitPartial || $fixedPartial) ? 'Partially completed' : 'Completed') ?></span>
              <?php if ($unitPartial): ?>
                <div style="font-size:.82rem;color:var(--text-secondary);">
                  Completed <?= e(formatServiceQuantityLabel($svc['completion_actual_quantity'])) ?> of <?= e(formatServiceQuantityLabel($svc['approved_quantity'], (string)$svc['quantity_unit'])) ?>.
                </div>
              <?php endif; ?>
              <?php if ($fixedPartial): ?>
                <div style="font-size:.82rem;color:var(--text-secondary);">Completed scope: <?= e((string)$svc['completion_completed_scope']) ?></div>
                <div style="font-size:.82rem;color:var(--text-secondary);">Incomplete scope: <?= e((string)$svc['completion_incomplete_scope']) ?></div>
                <div style="font-size:.82rem;color:var(--text-secondary);">Worker-proposed fixed labor amount for settlement: PHP <?= number_format((float)$svc['completion_fixed_labor_adjustment'], 2) ?>, subject to mutual approval.</div>
              <?php endif; ?>
              <?php if (!empty($svc['progress_notes'])): ?>
                <div style="font-size:.82rem;color:var(--text-secondary);">Note: <?= e((string)$svc['progress_notes']) ?></div>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
          <?php if (!empty($specificTravelAuth['worker_completion_notes'])): ?>
            <div style="font-size:.85rem;">Worker notes: <?= e((string)$specificTravelAuth['worker_completion_notes']) ?></div>
          <?php endif; ?>
          <?php if (!empty($booking['proof_image'])): ?>
            <figure class="completion-proof-evidence" style="margin:0;display:grid;gap:.45rem;justify-items:start;">
              <img src="<?= BASE_URL ?>/api/serve_document.php?type=proof&amp;id=<?= (int)$booking['id'] ?>" alt="Worker's completion proof photo" loading="lazy" style="display:block;width:min(100%,32rem);max-height:24rem;object-fit:contain;object-position:left center;border:1px solid var(--border);border-radius:8px;background:var(--surface);">
              <figcaption><a href="<?= BASE_URL ?>/api/serve_document.php?type=proof&amp;id=<?= (int)$booking['id'] ?>" target="_blank" rel="noopener" class="btn btn-ghost btn-sm">Open Completion Evidence Full Size</a></figcaption>
            </figure>
          <?php endif; ?>
        </div>
        <form class="completion-review-form" method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.6rem;margin-bottom:1rem;">
          <input type="hidden" name="action" value="confirm_completion">
          <input type="hidden" name="id" value="<?= (int)$booking['id'] ?>">
          <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
          <input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$booking['id'] ?>">
          <?php if (!empty($booking['recipient_name'])): ?>
            <label><input type="checkbox" name="recipient_checked" value="1" required> I consulted with the authorized recipient (<strong><?= e($booking['recipient_name']) ?></strong>) regarding the completed work.</label>
          <?php endif; ?>
          <button type="submit" class="btn btn-secondary btn-sm">Confirm Itemized Job Completion</button>
        </form>
        <details class="specific-action-details" style="margin-bottom:1rem;">
          <summary class="btn btn-outline-danger btn-sm">Dispute Completion / Report Defective Work</summary>
          <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;margin-top:.5rem;">
            <input type="hidden" name="action" value="dispute_completion">
            <input type="hidden" name="id" value="<?= (int)$booking['id'] ?>">
            <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
            <input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$booking['id'] ?>">
            <label>Describe the defect or dispute (min 10 chars)<textarea class="form-control" name="reason" required minlength="10" maxlength="1000" rows="3"></textarea></label>
            <button type="submit" class="btn btn-danger btn-sm">Submit Completion Dispute</button>
          </form>
        </details>
      <?php elseif ($specificTravelAuth['completion_status'] === 'disputed'): ?>
        <div class="alert alert-warning" role="status" style="margin-bottom:1rem;">
          Completion disputed: <?= e((string)$specificTravelAuth['customer_completion_dispute_reason']) ?>. An administrator has been notified.
        </div>
      <?php endif; ?>
    <?php else: ?>
      <div class="alert alert-info" role="status" style="margin-bottom:1rem;">
        Service is in progress on your agreed quotation services.
      </div>
    <?php endif; ?>
    <details class="specific-action-details" style="margin-bottom:1rem;">
      <summary class="btn btn-outline-danger btn-sm">Emergency / Safety Withdrawal</summary>
      <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;margin-top:.5rem;">
        <input type="hidden" name="action" value="emergency_withdraw">
        <input type="hidden" name="id" value="<?= (int)$booking['id'] ?>">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$booking['id'] ?>">
        <label>Emergency / safety reason (min 10 chars)<textarea class="form-control" name="reason" required minlength="10" maxlength="1000" rows="3"></textarea></label>
        <button type="submit" class="btn btn-secondary btn-sm">Confirm Emergency Withdrawal</button>
      </form>
    </details>
  <?php elseif (($booking['status'] ?? '') === 'completed'): ?>
    <div class="alert alert-success" role="status" style="margin-bottom:1rem;">
      Mutual job completion confirmed.
    </div>
  <?php elseif (($booking['status'] ?? '') === 'quotation_pending'): ?>
    <p style="color:var(--text-secondary);margin-bottom:1.25rem;">
      This request is waiting for quotation publication and acceptance. Travel tracking becomes available after you accept a quotation and the worker departs on your appointment day.
    </p>
  <?php elseif (in_array(($booking['status'] ?? ''), ['cancelled','declined','expired'], true)): ?>
    <p style="color:var(--text-muted);margin-bottom:1.25rem;">
      This booking is <?= e(str_replace('_', ' ', $displayStatus)) ?> and live travel tracking is no longer active.
    </p>
  <?php else: ?>
    <p style="color:var(--text-muted);margin-bottom:1.25rem;">
      Live travel tracking is not active for this booking right now.
    </p>
  <?php endif; ?>
  <?php if ($specificTravelEnabled && SpecificQuoteSettlementService::schemaReady($pdo) && in_array(($booking['status'] ?? ''), ['completed','in_progress','cancelled'], true) && !empty($booking['accepted_quotation_id'])): ?>
    <?php
      $custSettlement = SpecificQuoteSettlementService::latestForBooking($pdo, (int)$booking['id']);
      $custPayment = PaymentAcknowledgmentService::installed($pdo) ? PaymentAcknowledgmentService::getForBooking($pdo, (int)$booking['id']) : null;
      $custQuoteStmt = $pdo->prepare('SELECT total_amount FROM booking_quotations WHERE id=? AND booking_id=?');
      $custQuoteStmt->execute([(int)$booking['accepted_quotation_id'], (int)$booking['id']]);
      $custQuoteTotal = $custQuoteStmt->fetchColumn();
      $custAcceptedQuoteTotal = is_numeric($custQuoteTotal) ? number_format((float)$custQuoteTotal, 2, '.', '') : null;
    ?>
    <section class="specific-settlement-panel">
      <strong>Cash Settlement &amp; Payment Acknowledgment</strong>
      <?php if (!$custSettlement || $custSettlement['status'] === 'rejected'): ?>
        <?php if ($custAcceptedQuoteTotal !== null): ?>
          <form class="settlement-proposal-form" data-settlement-form data-quote-total="<?= e($custAcceptedQuoteTotal) ?>" data-full-note="Full agreed quotation" method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.65rem;">
            <input type="hidden" name="action" value="propose_settlement"><input type="hidden" name="id" value="<?= (int)$booking['id'] ?>">
            <input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$booking['id'] ?>">
            <label style="font-size:.82rem;">Settlement type<select class="form-control" name="settlement_type"><option value="full">Full agreed quotation</option><option value="partial">Partial completion</option><option value="disputed_adjustment">Disputed work adjustment</option><option value="withdrawal_adjustment">Withdrawal adjustment</option></select></label>
            <label class="specific-settlement-total" style="display:grid;gap:.3rem;font-size:.82rem;">Proposed cash amount (PHP)
              <input type="number" step="0.01" min="0" class="form-control settlement-proposal-amount" name="settlement_amount" value="<?= e($custAcceptedQuoteTotal) ?>" readonly required aria-describedby="settlement-amount-help-<?= (int)$booking['id'] ?>">
              <small id="settlement-amount-help-<?= (int)$booking['id'] ?>" class="settlement-form-helper" data-settlement-amount-help>Automatically matched to your accepted quotation total.</small>
            </label>
            <label style="display:grid;gap:.3rem;font-size:.82rem;">Adjustment notes
              <input type="text" class="form-control" name="reason" minlength="5" maxlength="1000" aria-describedby="settlement-notes-help-<?= (int)$booking['id'] ?>">
              <small id="settlement-notes-help-<?= (int)$booking['id'] ?>" class="settlement-form-helper" data-settlement-notes-help>Optional for the full agreed quotation. If left blank, “Full agreed quotation” will be recorded.</small>
            </label>
            <button type="submit" class="btn btn-primary btn-sm">Propose Cash Settlement</button>
          </form>
        <?php else: ?>
          <p class="alert alert-warning" role="status" style="margin:0;">The accepted quotation total is unavailable, so a settlement proposal cannot be prepared.</p>
        <?php endif; ?>
      <?php elseif ($custSettlement['status'] === 'proposed'): ?>
        <div>Proposed <?= e($custSettlement['settlement_type']) ?> settlement: <strong>₱<?= number_format((float)$custSettlement['proposed_settlement_amount'], 2) ?></strong> (<?= e($custSettlement['adjustment_notes']) ?>)</div>
        <?php
          $settlementBreakdown = json_decode((string)($custSettlement['itemized_breakdown_json'] ?? '[]'), true);
          if (is_array($settlementBreakdown) && $settlementBreakdown !== []):
        ?>
          <div class="settlement-breakdown-list" style="display:grid;gap:.4rem;margin:.5rem 0;">
            <?php foreach ($settlementBreakdown as $line): if (!is_array($line)) continue; ?>
              <article class="settlement-breakdown-line">
                <strong><?= e((string)($line['name'] ?? 'Agreed service')) ?></strong>
                <?php if (isset($line['labor_amount'], $line['material_amount'])): ?>
                  <div style="font-size:.82rem;">Labor: PHP <?= number_format((float)$line['labor_amount'], 2) ?> · Authorized materials: PHP <?= number_format((float)$line['material_amount'], 2) ?></div>
                  <?php if (is_array($line['materials'] ?? null)): foreach ($line['materials'] as $material): if (!is_array($material)) continue; ?>
                      <div style="font-size:.8rem;color:var(--text-secondary);"><?= e((string)($material['description'] ?? 'Material')) ?> — <?= e(formatServiceQuantityLabel($material['quantity'] ?? '', (string)($material['unit'] ?? ''))) ?>, PHP <?= number_format((float)($material['line_amount'] ?? 0), 2) ?></div>
                  <?php endforeach; endif; ?>
                <?php endif; ?>
                <div style="font-size:.82rem;">Service total: PHP <?= number_format((float)($line['settled_amount'] ?? 0), 2) ?></div>
              </article>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
        <?php if ($custSettlement['proposed_by_role'] === 'worker'): ?>
          <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:flex;gap:.5rem;flex-wrap:wrap;">
            <input type="hidden" name="action" value="approve_settlement"><input type="hidden" name="id" value="<?= (int)$booking['id'] ?>">
            <input type="hidden" name="settlement_id" value="<?= (int)$custSettlement['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
            <input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$booking['id'] ?>">
            <button type="submit" class="btn btn-primary btn-sm">Approve Cash Settlement</button>
          </form>
          <details class="specific-action-details"><summary class="btn btn-outline-danger btn-sm">Dispute Settlement</summary>
            <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.4rem;margin-top:.4rem;">
              <input type="hidden" name="action" value="dispute_settlement"><input type="hidden" name="id" value="<?= (int)$booking['id'] ?>">
              <input type="hidden" name="settlement_id" value="<?= (int)$custSettlement['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
              <input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$booking['id'] ?>">
              <input type="text" class="form-control" name="reason" minlength="10" maxlength="1000" required placeholder="Dispute reason">
              <button type="submit" class="btn btn-danger btn-sm">Submit Settlement Dispute</button>
            </form>
          </details>
        <?php else: ?>
          <p role="status" style="margin:0;">Waiting for the worker to approve your settlement proposal.</p>
        <?php endif; ?>
      <?php elseif (in_array($custSettlement['status'], ['approved','admin_resolved'], true)): ?>
        <?php $automaticSettlement = str_starts_with((string)$custSettlement['adjustment_notes'], 'Automatically established'); ?>
        <div class="alert alert-success" role="status" style="margin:0;">
          <?= $automaticSettlement ? 'Final payable amount established automatically' : 'Approved cash settlement' ?>:
          <strong>₱<?= number_format((float)$custSettlement['approved_settlement_amount'], 2) ?></strong>
          (<?= e($custSettlement['status']) ?>).
        </div>
        <?php if ((float)$custSettlement['approved_settlement_amount'] <= 0): ?>
          <div role="status">Zero-amount settlement approved: no cash is payable and no payment acknowledgment is required.</div>
        <?php elseif ($custPayment && ($custPayment['status'] ?? '') === 'disputed'): ?>
          <div class="alert alert-warning" role="status" style="margin:0;">Cash payment is under discrepancy review and cannot be modified.</div>
        <?php else: ?>
          <?php if (!$custPayment || ($custPayment['status'] ?? '') !== 'confirmed'): ?>
            <form method="POST" action="<?= BASE_URL ?>/api/payment_acknowledgment.php" style="display:flex;gap:.5rem;flex-wrap:wrap;align-items:end;">
              <input type="hidden" name="action" value="customer_record_paid"><input type="hidden" name="booking_id" value="<?= (int)$booking['id'] ?>">
              <input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$booking['id'] ?>">
              <label style="font-size:.82rem;">Cash paid (PHP)<input type="number" step="0.01" min="0.01" class="form-control" name="paid_amount" value="<?= e((string)$custSettlement['approved_settlement_amount']) ?>" required style="width:8rem;"></label>
              <button type="submit" class="btn btn-secondary btn-sm">Record Cash Paid</button>
            </form>
          <?php endif; ?>
          <?php if ($custPayment && ($custPayment['status'] ?? '') === 'pending_customer'): ?>
            <form method="POST" action="<?= BASE_URL ?>/api/payment_acknowledgment.php" style="display:flex;gap:.5rem;flex-wrap:wrap;">
              <input type="hidden" name="action" value="confirm_payment"><input type="hidden" name="booking_id" value="<?= (int)$booking['id'] ?>">
              <input type="hidden" name="expected_version" value="<?= (int)$custPayment['version'] ?>"><input type="hidden" name="expected_amount" value="<?= e((string)$custPayment['reported_amount']) ?>">
              <input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$booking['id'] ?>">
              <button type="submit" class="btn btn-secondary btn-sm">Confirm Worker Received ₱<?= number_format((float)$custPayment['reported_amount'], 2) ?></button>
            </form>
          <?php elseif ($custPayment && ($custPayment['status'] ?? '') === 'confirmed'): ?>
            <div role="status">Cash payment mutually acknowledged: ₱<?= number_format((float)$custPayment['confirmed_amount'], 2) ?>.</div>
          <?php endif; ?>
        <?php endif; ?>
      <?php elseif ($custSettlement['status'] === 'disputed'): ?>
        <div class="alert alert-warning" role="status" style="margin:0;">Settlement disputed: <?= e((string)$custSettlement['dispute_reason']) ?>. Awaiting administrator review.</div>
      <?php endif; ?>
    </section>
  <?php endif; ?>
  <?php renderSpecificQuoteReviewPanel($pdo, $booking, 'customer', (int)$user['id'], '/customer/tracking.php?id=' . (int)$booking['id']); ?>
  <?php foreach (phase5dPendingActions($pdo, (int)$user['id'], 'customer') as $pending): ?>
    <?php if ((int)$pending['booking_id'] === (int)$booking['id'] && $pending['late'] && in_array($pending['kind'], ['completion','cash'], true)): ?>
      <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="margin:.5rem 0;">
        <input type="hidden" name="action" value="escalate_pending_ack"><input type="hidden" name="id" value="<?= (int)$booking['id'] ?>">
        <input type="hidden" name="ack_kind" value="<?= e($pending['kind']) ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$booking['id'] ?>">
        <button type="submit" class="btn btn-outline-danger btn-sm">Request administrator review of unacknowledged <?= e($pending['kind']) ?></button>
      </form>
    <?php endif; ?>
  <?php endforeach; ?>
  <div style="display:flex;gap:.75rem;flex-wrap:wrap;">
    <a href="<?= BASE_URL ?>/quotation_requests.php?id=<?= (int)$booking['id'] ?>" class="btn btn-primary btn-sm">View Quotation Request</a>
    <a href="<?= BASE_URL ?>/customer/history.php" class="btn btn-ghost btn-sm">Back to Booking History</a>
  </div>
  <?php if ($specificTravelEnabled && SpecificQuoteAccountabilityService::schemaReady($pdo)): ?>
    <?php
      $custIncidents = SpecificQuoteAccountabilityService::listForBooking($pdo, (int)$booking['id']);
      $gracePassed = !empty($booking['scheduled_at']) && time() >= strtotime((string)$booking['scheduled_at']) + 900;
    ?>
    <?php if (($booking['status'] ?? '') === 'accepted' && $gracePassed && (!$specificTravelAuth || empty($specificTravelAuth['worker_arrival_confirmed_at']))): ?>
      <details style="margin-top:.75rem;">
        <summary class="btn btn-outline-danger btn-sm">Report Worker No-Show</summary>
        <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;margin-top:.5rem;">
          <input type="hidden" name="action" value="report_no_show"><input type="hidden" name="id" value="<?= (int)$booking['id'] ?>">
          <input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$booking['id'] ?>">
          <label>No-show details (min 10 chars)<textarea class="form-control" name="reason" minlength="10" maxlength="1000" required rows="3"></textarea></label>
          <button type="submit" class="btn btn-danger btn-sm">Submit Worker No-Show Report</button>
        </form>
      </details>
    <?php endif; ?>
    <?php if (in_array(($booking['status'] ?? ''), ['accepted','arrived'], true) && $specificTravelAuth && !empty($specificTravelAuth['worker_arrival_confirmed_at'])): ?>
      <details style="margin-top:.75rem;">
        <summary class="btn btn-outline-danger btn-sm">Report False Arrival</summary>
        <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;margin-top:.5rem;">
          <input type="hidden" name="action" value="report_false_arrival"><input type="hidden" name="id" value="<?= (int)$booking['id'] ?>">
          <input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$booking['id'] ?>">
          <?php if (!empty($booking['recipient_name'])): ?>
            <label><input type="checkbox" name="recipient_consulted" value="1" required> I consulted with <?= e($booking['recipient_name']) ?> before reporting false arrival.</label>
          <?php endif; ?>
          <label>False-arrival details (min 10 chars)<textarea class="form-control" name="reason" minlength="10" maxlength="1000" required rows="3"></textarea></label>
          <button type="submit" class="btn btn-danger btn-sm">Submit False-Arrival Dispute</button>
        </form>
      </details>
    <?php endif; ?>
    <?php foreach ($custIncidents as $ci): if ((int)$ci['user_id'] === (int)$user['id'] && $ci['status'] === 'reported'): ?>
      <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.4rem;margin-top:.75rem;">
        <input type="hidden" name="action" value="dispute_incident"><input type="hidden" name="id" value="<?= (int)$booking['id'] ?>"><input type="hidden" name="incident_id" value="<?= (int)$ci['id'] ?>">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$booking['id'] ?>">
        <label>Submit explanation/dispute for <?= e($ci['incident_type']) ?><input type="text" class="form-control" name="reason" minlength="5" maxlength="1000" required></label>
        <button type="submit" class="btn btn-secondary btn-sm">Submit Justification / Dispute</button>
      </form>
    <?php endif; endforeach; ?>
  <?php endif; ?>
</div>
<?php elseif (!$trackingEligible): ?>
<div class="card" style="max-width:720px;margin:2rem auto;padding:2rem;text-align:center">
  <h2 id="trackingStatusHeading"><?= $booking['status'] === 'pending'
      ? 'Waiting for Worker Confirmation'
      : ($booking['status'] === 'accepted'
          ? 'Waiting for the worker to start travel.'
          : ($booking['status'] === 'arrived'
              ? (($booking['arrival_method'] ?? null) === 'manual' ? 'Arrival Recorded Manually' : 'Worker Has Arrived')
              : ($booking['status'] === 'in_progress' ? 'Service in Progress' : ($booking['status'] === 'completed'
                  ? 'Work complete'
                  : ($booking['status'] === 'reschedule_requested' ? 'New time proposed' : 'Live Tracking Ended'))))) ?></h2>
  <?php
    $progressMilestones = [
      'accepted' => ['label' => 'Worker Confirmed', 'step' => 1],
      'arrived' => ['label' => 'Arrived', 'step' => 2],
      'in_progress' => ['label' => 'In Progress', 'step' => 3],
      'completed' => ['label' => 'Completed', 'step' => 4],
    ];
    $progressStep = $progressMilestones[$booking['status']]['step'] ?? 0;
    $progressFillWidths = [
      1 => '0px',
      2 => 'calc(33.333% - 13.333px)',
      3 => 'calc(66.667% - 26.667px)',
      4 => 'calc(100% - 40px)',
    ];
  ?>
  <?php if ($progressStep > 0): ?>
  <style>
    .tracking-progress {
      display:flex;align-items:flex-start;justify-content:space-between;position:relative;
      margin:1.75rem .25rem 1.5rem;
    }
    .tracking-progress-track,.tracking-progress-fill {
      position:absolute;top:14px;left:20px;height:3px;
    }
    .tracking-progress-track {right:20px;background:var(--border)}
    .tracking-progress-fill {z-index:1;background:var(--color-primary);transition:width .35s ease}
    .tracking-progress-step {
      position:relative;z-index:2;display:flex;flex:1;flex-direction:column;align-items:center;
      gap:.4rem;text-align:center;min-width:0;
    }
    .tracking-progress-circle {
      display:flex;align-items:center;justify-content:center;width:30px;height:30px;flex-shrink:0;
      border:2px solid var(--border);border-radius:50%;background:var(--bg-card);
      color:var(--text-muted);font-size:.78rem;font-weight:700;
    }
    .tracking-progress-step.is-done .tracking-progress-circle {
      border-color:#10B981;background:#10B981;color:#fff;
    }
    .tracking-progress-step.is-current .tracking-progress-circle {
      border-color:var(--color-primary);background:var(--color-primary);color:#fff;
      box-shadow:0 0 0 5px rgba(234,88,12,.18);
    }
    .tracking-progress-label {font-size:.875rem;font-weight:600;color:var(--text-muted);overflow-wrap:anywhere}
    .tracking-progress-step.is-done .tracking-progress-label {color:var(--text-primary)}
    .tracking-progress-step.is-current .tracking-progress-label {color:var(--color-primary);font-weight:700}
    @media(max-width:520px) {
      .tracking-progress-label {font-size:.875rem}
      .tracking-progress {margin-left:-.25rem;margin-right:-.25rem}
    }
  </style>
  <div class="tracking-progress" id="trackingProgress" role="list" aria-label="Booking progress">
    <div class="tracking-progress-track" aria-hidden="true"></div>
    <div class="tracking-progress-fill" id="trackingProgressFill"
         style="width:<?= $progressFillWidths[$progressStep] ?>" aria-hidden="true"></div>
    <?php foreach ($progressMilestones as $statusKey => $milestone): ?>
    <div class="tracking-progress-step <?= $progressStep > $milestone['step'] ? 'is-done' : ($progressStep === $milestone['step'] ? 'is-current' : '') ?>"
         data-progress-step="<?= $milestone['step'] ?>" role="listitem" <?= $progressStep === $milestone['step'] ? 'aria-current="step"' : '' ?>>
      <span class="tracking-progress-circle"><?= $progressStep > $milestone['step'] ? '✓' : $milestone['step'] ?></span>
      <span class="tracking-progress-label"><?= e($milestone['label']) ?></span>
    </div>
    <?php endforeach; ?>
  </div>
  <p id="progressRefreshStatus" role="status" aria-live="polite" style="font-size:.8rem;color:var(--text-muted);min-height:1.2em"></p>
  <?php endif; ?>
  <p id="trackingStatusDescription" style="color:var(--text-muted)">
    <?= $displayStatus === 'expired'
        ? 'This booking expired because the worker did not respond in time. Rebook these services to send a new request.'
        : ($booking['status'] === 'pending'
            ? 'Wait for the worker to respond. Check Booking History for acceptance, a different time, a decline or expiry.'
            : ($booking['status'] === 'accepted'
                ? 'The worker must explicitly select Start Travelling before precise location is shared. Live tracking ends at arrival or when the booking otherwise leaves the accepted travel state.'
                : ($booking['status'] === 'arrived'
                    ? ((($booking['arrival_method'] ?? null) === 'manual')
                        ? 'Arrival was recorded manually and was not GPS-verified. Live tracking has ended.'
                        : 'The worker has arrived. Live tracking has ended.')
                    : ($booking['status'] === 'in_progress'
                        ? 'The worker has started the service.'
                        : ($booking['status'] === 'completed'
                            ? 'Review the reported cash payment below or check Booking History for proof, review, or dispute options.'
                            : ($booking['status'] === 'reschedule_requested'
                                ? 'Open Booking History to compare the original and proposed times and respond. Live location is not shared while the proposal is unresolved.'
                                : 'Check Booking History for the current booking status and available actions.')))))) ?>
  </p>
  <?php if ($booking['status'] === 'completed' && PaymentAcknowledgmentService::installed($pdo)): ?>
    <div style="max-width:520px;margin:1rem auto 1.25rem;text-align:left;">
      <?php renderCustomerPaymentSection($pdo, $booking, $completedPayment, '/customer/tracking.php?id=' . (int)$bookingId); ?>
    </div>
  <?php endif; ?>
  <p id="waitingStatus" role="status" aria-live="polite"></p>
  <?php if ($booking['status'] === 'accepted'): ?>
    <button id="waitingStatusRetry" type="button" class="btn btn-ghost">Refresh booking status</button>
  <?php endif; ?>
  <a href="<?= BASE_URL ?>/customer/history.php" class="btn btn-primary">Back to Booking History</a>
</div>
<?php if ($booking['status'] === 'accepted'): ?>
<script>
let waitingStatusTimer = null;
let waitingStatusFailures = 0;
let waitingStatusController = null;
let waitingStatusStopped = false;
const initialTravelSession = <?= json_encode($booking['travel_started_at_ms'] === null ? null : (int)$booking['travel_started_at_ms']) ?>;
const waitingStatusMessage = document.getElementById('waitingStatus');
const waitingStatusRetry = document.getElementById('waitingStatusRetry');
const waitingStatusPoll = async () => {
  clearTimeout(waitingStatusTimer);
  if (waitingStatusStopped || waitingStatusController || document.hidden) return;
  const controller = new AbortController();
  waitingStatusController = controller;
  waitingStatusRetry.disabled = true;
  const timeoutId = setTimeout(() => controller.abort(), 12000);
  try {
    const response = await fetch('<?= BASE_URL ?>/api/booking_status.php?id=<?= (int)$bookingId ?>', {
      cache: 'no-store',
      signal: controller.signal
    });
    if (waitingStatusStopped || document.hidden) return;
    if (response.status === 401 || response.status === 403) {
      waitingStatusStopped = true;
      waitingStatusMessage.textContent = 'Tracking access is unavailable. Sign in again or check Booking History.';
      return;
    }
    const status = await response.json();
    if (waitingStatusStopped || document.hidden) return;
    if (!response.ok || !status.success) throw new Error(status.error || 'Status update failed.');
    waitingStatusFailures = 0;
    waitingStatusMessage.textContent = '';
    if (status.status !== 'accepted' || status.travel_started_at_ms !== initialTravelSession) {
      location.reload();
      return;
    }
  } catch (error) {
    if (!waitingStatusStopped && !document.hidden) {
      waitingStatusFailures++;
      waitingStatusMessage.textContent = 'Booking updates are temporarily unavailable. Retrying automatically. You can also refresh the status.';
    }
  } finally {
    clearTimeout(timeoutId);
    if (waitingStatusController === controller) waitingStatusController = null;
    waitingStatusRetry.disabled = waitingStatusStopped;
    if (!waitingStatusStopped && !document.hidden) {
      waitingStatusTimer = setTimeout(waitingStatusPoll, Math.min(10000 * (2 ** waitingStatusFailures), 60000));
    }
  }
};
waitingStatusTimer = setTimeout(waitingStatusPoll, 10000);
waitingStatusRetry.addEventListener('click', () => { waitingStatusFailures = 0; waitingStatusPoll(); });
document.addEventListener('visibilitychange', () => {
  clearTimeout(waitingStatusTimer);
  if (document.hidden) waitingStatusController?.abort();
  else waitingStatusPoll();
});
window.addEventListener('pagehide', () => {
  waitingStatusStopped = true;
  clearTimeout(waitingStatusTimer);
  if (waitingStatusController) waitingStatusController.abort();
}, { once: true });
</script>
<?php elseif (in_array($booking['status'], ['arrived', 'in_progress'], true)): ?>
<script>
let progressPollTimer = null;
let progressPollInFlight = false;
let progressPollFailures = 0;
let progressPollingStopped = false;
let progressPollController = null;
const progressBookingId = <?= (int)$bookingId ?>;
const progressSteps = { accepted: 1, arrived: 2, in_progress: 3, completed: 4 };
let displayedProgressStatus = <?= json_encode($booking['status']) ?>;

function renderBookingProgress(status) {
  const step = progressSteps[status];
  if (!step) return;
  const progress = document.getElementById('trackingProgress');
  const fill = document.getElementById('trackingProgressFill');
  if (!progress || !fill) return;
  fill.style.width = ({
    1: '0px',
    2: 'calc(33.333% - 13.333px)',
    3: 'calc(66.667% - 26.667px)',
    4: 'calc(100% - 40px)',
  })[step];
  progress.querySelectorAll('[data-progress-step]').forEach((item) => {
    const itemStep = Number(item.dataset.progressStep);
    item.classList.toggle('is-done', step > itemStep);
    item.classList.toggle('is-current', step === itemStep);
    if (step === itemStep) item.setAttribute('aria-current', 'step');
    else item.removeAttribute('aria-current');
    const circle = item.querySelector('.tracking-progress-circle');
    if (circle) circle.textContent = step > itemStep ? '✓' : String(itemStep);
  });
  const heading = document.getElementById('trackingStatusHeading');
  const description = document.getElementById('trackingStatusDescription');
  const statusBadge = document.getElementById('booking-status-badge') || document.getElementById('bookingStatusBadge');
  const statusContent = {
    in_progress: ['Service in Progress', 'The worker has started the service.'],
    completed: ['Job Completed', 'The service has been completed.'],
  }[status];
  if (heading && statusContent) heading.textContent = statusContent[0];
  if (description && statusContent) description.textContent = statusContent[1];
  if (statusBadge) {
    statusBadge.dataset.status = status;
    statusBadge.textContent = status.replace(/_/g, ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());
  }
}

async function pollProgressStatus() {
  if (progressPollingStopped || progressPollInFlight || document.hidden) return;
  progressPollInFlight = true;
  progressPollController = new AbortController();
  const timeoutId = setTimeout(() => progressPollController?.abort(), 12000);
  try {
    const response = await fetch('<?= BASE_URL ?>/api/booking_status.php?id=' + progressBookingId, {
      cache: 'no-store',
      signal: progressPollController.signal
    });
    const result = await response.json();
    if (!response.ok || !result.success) throw new Error(result.error || 'Status update failed.');
    progressPollFailures = 0;
    if (displayedProgressStatus === 'arrived' && result.arrival_request_state !== <?= json_encode($arrivalRequestState) ?>) {
      location.reload();
      return;
    }
    if (progressSteps[result.status]) {
      renderBookingProgress(result.status);
      if (result.status !== displayedProgressStatus) {
        displayedProgressStatus = result.status;
        const statusNames = { accepted: 'Worker confirmed', arrived: 'Arrived', in_progress: 'In progress', completed: 'Completed' };
        const message = document.getElementById('progressRefreshStatus');
        if (message) message.textContent = 'Booking progress updated: ' + statusNames[result.status] + '.';
      }
      if (result.status !== 'arrived' && result.status !== 'in_progress' && result.status !== 'completed') {
        location.reload();
        return;
      }
      if (result.status === 'completed') {
        location.reload();
        return;
      }
    } else {
      location.reload();
      return;
    }
  } catch (error) {
    progressPollFailures++;
    const message = document.getElementById('progressRefreshStatus');
    if (message && progressPollFailures >= 3) message.textContent = 'Progress refresh is unavailable. It will retry automatically.';
  } finally {
    clearTimeout(timeoutId);
    progressPollController = null;
    progressPollInFlight = false;
    if (!progressPollingStopped && !document.hidden) {
      progressPollTimer = setTimeout(pollProgressStatus, Math.min(8000 * (2 ** progressPollFailures), 60000));
    }
  }
}

progressPollTimer = setTimeout(pollProgressStatus, 1000);
document.addEventListener('visibilitychange', () => {
  if (!document.hidden) {
    clearTimeout(progressPollTimer);
    pollProgressStatus();
  }
});
window.addEventListener('pagehide', () => {
  clearTimeout(progressPollTimer);
  if (progressPollController) progressPollController.abort();
}, { once: true });
</script>
<?php endif; ?>
<?php else: ?>

<style>
  .tracking-page-header { margin-bottom: 1rem; }
  .tracking-page-header h1 { display: flex; align-items: center; gap: .5rem; }
  .tracking-map-shell {
    position: relative;
    display: grid;
    grid-template-rows: clamp(340px, 52vh, 520px) auto;
    background: var(--bg-card);
    border: 1px solid var(--border);
    border-radius: var(--radius-lg);
    overflow: hidden;
  }
  #trackMap { width: 100%; height: 100%; z-index: 1; background: var(--bg-secondary); contain: layout; }
  #trackMap[hidden] { display: none; }
  .tracking-map-shell:has(> #trackMap[hidden]) { grid-template-rows: auto; }
  .tracking-map-shell:has(> #trackMap[hidden]) :is(.tracking-live-badge, .recenter-btn-float) { display: none; }

  /* Details stay in document flow so updates cannot clip or cover the map. */
  .tracking-bottom-sheet {
    position: relative;
    min-width: 0;
    background: var(--bg-card);
    border-top: 1px solid var(--border);
    padding: 1rem 1.25rem;
    z-index: 2;
  }

  .sheet-worker-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: .75rem;
    flex-wrap: wrap;
    padding-bottom: .75rem;
    border-bottom: 1px solid var(--border);
  }
  .sheet-worker-identity { display: flex; align-items: center; gap: .625rem; min-width: 0; flex: 1 1 240px; }
  .sheet-worker-identity > div:last-child { min-width: 0; }
  .sheet-worker-name { display: flex; align-items: baseline; flex-wrap: wrap; gap: .375rem; margin: 0; font-size: 1rem; font-weight: 700; overflow-wrap: anywhere; }
  .sheet-worker-meta { display: flex; flex-wrap: wrap; align-items: center; gap: .25rem .5rem; color: var(--text-secondary); font-size: .8125rem; margin-top: .25rem; }
  .sheet-worker-meta > span { min-width: 0; overflow-wrap: anywhere; }
  .sheet-worker-actions { display: flex; flex-wrap: wrap; gap: .5rem; }
  .sheet-worker-actions .btn { min-height: 44px; }
  .sheet-worker-rating { display: inline-flex; align-items: center; gap: .125rem; font-size: .75rem; font-weight: 600; }
  .sheet-worker-rating svg { color: var(--color-primary-hover); }

  /* ── Animated Stepper Milestone Bar ── */
  .milestone-stepper {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    position: relative;
    margin: 1rem 0;
  }
  .milestone-track {
    position: absolute;
    top: 14px;
    left: 12.5%;
    right: 12.5%;
    height: 3px;
    background: var(--border);
    z-index: 1;
  }
  .milestone-track-progress {
    position: absolute;
    top: 14px;
    left: 12.5%;
    height: 3px;
    background: var(--color-primary);
    z-index: 2;
    transition: width 0.4s ease;
  }
  .milestone-step {
    position: relative;
    z-index: 3;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 0.35rem;
    text-align: center;
    flex: 1;
    min-width: 0;
    padding-inline: .125rem;
  }
  .milestone-circle {
    width: 28px;
    height: 28px;
    border-radius: 50%;
    background: var(--bg-card);
    border: 2px solid var(--border);
    color: var(--text-muted);
    font-size: 0.75rem;
    font-weight: 700;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: background-color 0.3s ease, border-color 0.3s ease, color 0.3s ease;
  }
  .milestone-step.done .milestone-circle {
    background: #10B981;
    border-color: #10B981;
    color: #fff;
  }
  .milestone-step.active .milestone-circle {
    background: var(--color-primary);
    border-color: var(--color-primary);
    color: #fff;
  }
  .milestone-step .milestone-text {
    font-size: .8125rem;
    font-weight: 600;
    color: var(--text-muted);
    line-height: 1.4;
    overflow-wrap: anywhere;
  }
  .milestone-step.active .milestone-text {
    color: var(--color-primary);
    font-weight: 700;
  }
  .milestone-step.done .milestone-text {
    color: var(--text-primary);
  }
  .tracking-detail { display: grid; gap: .5rem; padding-top: .875rem; border-top: 1px solid var(--border); }
  .tracking-detail-label { color: var(--text-secondary); font-size: .8125rem; font-weight: 600; }
  .tracking-detail-values { display: flex; align-items: baseline; flex-wrap: wrap; gap: .375rem .625rem; font-variant-numeric: tabular-nums; }
  .tracking-detail-values > :is(small, #trackingState) { overflow-wrap: anywhere; }
  .tracking-detail-values small { font-size: .8125rem; line-height: 1.5; }
  .tracking-detail-values .btn { min-height: 44px; }
  #trackingState { color: var(--color-primary-hover); font-size: 1rem; font-weight: 700; line-height: 1.4; font-variant-numeric: tabular-nums; }
  [data-theme="dark"] #trackingState { color: var(--color-primary-light); }
  .tracking-destination { display: flex; align-items: flex-start; gap: .375rem; color: var(--text-secondary); font-size: .8125rem; overflow-wrap: anywhere; }
  .tracking-destination svg { flex: none; margin-top: .125rem; }
  .tracking-map-shell :is(button, a):focus-visible { outline: 2px solid var(--color-primary); outline-offset: 3px; }

  .tracking-worker-marker {
    position: relative;
    width: 18px;
    height: 18px;
    border: 3px solid #fff;
    border-radius: 50%;
    background: var(--color-info);
    color: var(--color-info);
    box-shadow: 0 2px 6px rgba(15, 23, 42, 0.28);
  }
  .tracking-worker-marker.stale {
    background: #F59E0B;
    color: #F59E0B;
  }
  .tracking-worker-marker::after {
    content: '';
    position: absolute;
    inset: -5px;
    border: 2px solid currentColor;
    border-radius: 50%;
    animation: tracking-marker-ring 1.6s cubic-bezier(0.22, 1, 0.36, 1) infinite;
    pointer-events: none;
  }
  @keyframes tracking-marker-ring {
    0% { transform: scale(0.95); opacity: 0.75; }
    75%, 100% { transform: scale(1.65); opacity: 0; }
  }
  @media (prefers-reduced-motion: reduce) {
    .tracking-worker-marker::after {
      animation: none !important;
    }
  }

  .tracking-live-badge {
    position: absolute;
    top: 1rem;
    left: 1rem;
    z-index: 500;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 12px;
    border-radius: 999px;
    font-size: 0.75rem;
    font-weight: 700;
    letter-spacing: 0.03em;
    font-variant-numeric: tabular-nums;
    background: var(--bg-card);
    border: 1px solid var(--border);
    box-shadow: var(--shadow-md);
    color: var(--text-muted);
    transition: color 0.3s ease, border-color 0.3s ease;
  }
  .tracking-live-badge.live {
    color: var(--text-primary);
    border-color: rgba(16,185,129,0.3);
  }
  .tracking-live-badge.live .pulse-dot { color: var(--color-secondary); }
  .tracking-live-badge.stale {
    color: var(--text-primary);
    border-color: rgba(245,158,11,0.3);
  }
  .tracking-live-badge .pulse-dot {
    position: relative;
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: currentColor;
  }
  .tracking-live-badge.live .pulse-dot::after {
    content: '';
    position: absolute;
    inset: -3px;
    border-radius: 50%;
    border: 2px solid currentColor;
    animation: fxPulseRing 1.6s cubic-bezier(0.22, 1, 0.36, 1) infinite;
  }

  .tracking-hud-stack {
    position: absolute;
    top: 1rem;
    left: 1rem;
    z-index: 500;
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 0.45rem;
    max-width: calc(100% - 11rem);
    pointer-events: none;
  }
  .tracking-hud-stack .tracking-live-badge {
    position: static;
    top: auto;
    left: auto;
    max-width: 100%;
    pointer-events: auto;
  }
  .tracking-geofence-badge {
    display: inline-flex;
    align-items: center;
    gap: 0.4rem;
    padding: 0.35rem 0.75rem;
    border-radius: 9999px;
    background: var(--bg-card);
    border: 1px solid #EA580C;
    color: var(--text-primary);
    font-size: 0.75rem;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    box-shadow: var(--shadow-sm);
    max-width: 100%;
    pointer-events: auto;
  }
  .tracking-geofence-badge[hidden] {
    display: none;
  }
  .tracking-geofence-badge .geofence-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    flex-shrink: 0;
    background: #EA580C;
  }
  .tracking-geofence-badge.inside {
    border-color: #059669;
    color: #059669;
  }
  [data-theme="dark"] .tracking-geofence-badge.inside {
    color: #34D399;
  }
  .tracking-geofence-badge.inside .geofence-dot {
    background: #059669;
  }

  .tracking-map-controls {
    position: absolute;
    top: 1rem;
    right: 1rem;
    z-index: 500;
    display: flex;
    align-items: center;
    gap: 0.45rem;
  }
  .recenter-btn-float {
    position: static;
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
    transition: background-color 0.2s ease, transform 0.16s ease;
  }
  .recenter-btn-float:hover {
    background: var(--bg-card-hover, var(--bg-secondary));
  }
  .track-expand-btn {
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
    display: none;
    align-items: center;
    gap: 0.35rem;
  }
  .milestone-track-progress {
    transition: width 320ms cubic-bezier(0.22, 1, 0.36, 1);
  }
  .fx-pin-pulse {
    position: relative;
    width: 18px;
    height: 18px;
    border-radius: 50%;
    border: 3px solid #FFFFFF;
    background: #EA580C;
    box-shadow: 0 2px 6px rgba(15, 23, 42, 0.28);
  }
  .fx-pin-pulse::after {
    content: '';
    position: absolute;
    inset: -5px;
    border-radius: 50%;
    border: 2px solid #EA580C;
    animation: fxPulseRing 1.6s cubic-bezier(0.22, 1, 0.36, 1) infinite;
    pointer-events: none;
  }
  @media (prefers-reduced-motion: reduce) {
    .fx-pin-pulse::after,
    .tracking-live-badge.live .pulse-dot::after {
      animation: none !important;
    }
    .milestone-track-progress {
      transition: none !important;
    }
  }

  @media (max-width: 768px) {
    .tracking-map-shell {
      grid-template-rows: clamp(230px, 36vh, 300px) auto;
    }
    .tracking-map-shell.is-map-expanded {
      grid-template-rows: 62vh auto;
    }
    .track-expand-btn {
      display: inline-flex;
    }
    .tracking-bottom-sheet {
      padding: .875rem;
    }
    .tracking-hud-stack { top: .75rem; left: .75rem; max-width: calc(100% - 10.5rem); }
    .tracking-live-badge { top: .75rem; left: .75rem; max-width: calc(100% - 10rem); letter-spacing: normal; }
    .tracking-map-controls { top: .75rem; right: .75rem; }
  }
</style>

<div class="tracking-map-shell" id="trackingMapShell">
  <div id="trackMap" class="skeleton"></div>

  <div class="tracking-hud-stack">
    <!-- Live status badge -->
    <div class="tracking-live-badge" id="liveBadge">
      <span class="pulse-dot"></span>
      <span id="liveBadgeText">Connecting…</span>
    </div>
    <div class="tracking-geofence-badge outside" id="geofenceBadge" role="status" aria-live="polite" <?= ($booking['lat'] === null || $booking['lng'] === null) ? 'hidden' : '' ?>>
      <span class="geofence-dot" aria-hidden="true"></span>
      <span id="geofenceBadgeText"><?= (int)round($arrivalRadiusMeters) ?>m GPS arrival zone</span>
    </div>
  </div>

  <!-- Floating map controls: Expand Map (mobile) + Recenter -->
  <div class="tracking-map-controls">
    <button class="track-expand-btn" id="expandTrackMap" type="button" aria-expanded="false">Expand Map</button>
    <button class="recenter-btn-float" id="recenterMap" type="button" aria-label="Recenter live map" title="Recenter on worker and address">
      <?= svgIcon('target', 20) ?>
    </button>
  </div>

  <section class="tracking-bottom-sheet" aria-labelledby="trackingWorkerName">

    <!-- Worker Profile & Quick Action Row -->
    <div class="sheet-worker-header">
      <div class="sheet-worker-identity">
        <div style="width:46px;height:46px;border-radius:50%;background:var(--color-primary-subtle, rgba(234,88,12,0.1));border:2px solid var(--color-primary);color:var(--color-primary);font-size:1.2rem;font-weight:700;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
          <?= strtoupper(substr($booking['worker_name'], 0, 1)) ?>
        </div>
        <div>
          <h2 class="sheet-worker-name" id="trackingWorkerName">
            <?= e($booking['worker_name']) ?>
            <span class="sheet-worker-rating worker-rating-text">
              <?php if ((int)$booking['review_count'] > 0): ?>
                <?= number_format((float)$booking['avg_rating'], 1) ?> <?= svgIcon('star', 12) ?>
              <?php else: ?>
                No reviews yet
              <?php endif; ?>
            </span>
          </h2>
          <div class="sheet-worker-meta">
            <span><?= getCategoryIconSvg($booking['cat_icon'] ?? $booking['cat_name'], 14) ?> <?= e($booking['cat_name']) ?></span>
            <span>•</span>
            <span style="color:var(--color-primary);font-weight:600;">Booking #<?= $bookingId ?></span>
          </div>
        </div>
      </div>

      <!-- Quick Action Buttons: Direct Call & In-App Chat -->
      <div class="sheet-worker-actions">
        <?php if (!empty($booking['worker_phone'])): ?>
        <a href="tel:<?= e($booking['worker_phone']) ?>" class="btn btn-ghost btn-sm" style="font-weight:600;font-variant-numeric:tabular-nums;" title="Call <?= e($booking['worker_phone']) ?>">
          <?= e($booking['worker_phone']) ?>
        </a>
        <?php endif; ?>
        <a href="<?= BASE_URL ?>/chat.php?booking_id=<?= $bookingId ?>" class="btn btn-primary btn-sm">
          <?= svgIcon('message', 15) ?> Chat
        </a>
      </div>
    </div>

    <!-- Stepper Milestone Bar -->
    <?php
      $milestones = [
        'accepted'    => ['label' => 'On the Way', 'step' => 1],
        'arrived'     => ['label' => 'Arrived',    'step' => 2],
        'in_progress' => ['label' => 'In Progress','step' => 3],
        'completed'   => ['label' => 'Completed',  'step' => 4],
      ];
      $currentKey = $booking['status'];
      $currentStep = $milestones[$currentKey]['step'] ?? 1;
      $progressPct = max(0, min(100, (($currentStep - 1) / 3) * 100));
    ?>
    <div class="milestone-stepper" role="progressbar" aria-label="Booking progress" aria-valuetext="<?= e($milestones[$currentKey]['label'] ?? 'On the Way') ?>" aria-valuenow="<?= $currentStep ?>" aria-valuemin="1" aria-valuemax="4">
      <div class="milestone-track"></div>
      <div class="milestone-track-progress" style="width: <?= $progressPct * .75 ?>%;"></div>

      <div class="milestone-step <?= $currentStep > 1 ? 'done' : ($currentStep === 1 ? 'active' : '') ?>">
        <div class="milestone-circle"><?= $currentStep > 1 ? svgIcon('checkmark', 14) : '1' ?></div>
        <span class="milestone-text">On the Way</span>
      </div>
      <div class="milestone-step <?= $currentStep > 2 ? 'done' : ($currentStep === 2 ? 'active' : '') ?>">
        <div class="milestone-circle"><?= $currentStep > 2 ? svgIcon('checkmark', 14) : '2' ?></div>
          <span class="milestone-text">Arrival reported</span>
      </div>
      <div class="milestone-step <?= $currentStep > 3 ? 'done' : ($currentStep === 3 ? 'active' : '') ?>">
        <div class="milestone-circle"><?= $currentStep > 3 ? svgIcon('checkmark', 14) : '3' ?></div>
        <span class="milestone-text">In Progress</span>
      </div>
      <div class="milestone-step <?= $currentStep === 4 ? 'done' : '' ?>">
        <div class="milestone-circle"><?= $currentStep === 4 ? svgIcon('checkmark', 14) : '4' ?></div>
        <span class="milestone-text">Completed</span>
      </div>
    </div>

    <!-- Travel distance / status detail -->
    <div class="tracking-detail">
      <div>
        <div class="tracking-detail-label">
          <?= $currentKey === 'accepted' ? 'Worker Travel Location' : 'Current Job Status' ?>
        </div>
        <div class="tracking-detail-values">
          <?php if ($currentKey === 'accepted'): ?>
            <span id="trackingState" role="status" aria-live="polite">Waiting for first location…</span>
            <span style="font-size:0.82rem;color:var(--text-secondary);font-weight:600;font-variant-numeric:tabular-nums;" id="distanceValue"><?= $booking['lat'] !== null && $booking['lng'] !== null ? 'Distance available when worker location arrives' : 'Destination coordinates unavailable' ?></span>
            <small id="trackingFreshness" role="status" style="flex-basis:100%;color:var(--text-secondary)">No fresh GPS update received yet.</small>
            <small id="trackingConnectionNote" role="status" style="flex-basis:100%;color:var(--text-secondary)">The worker must keep the booking page visible; background or locked-screen updates may be delayed.</small>
            <button id="customerTrackingRetry" type="button" class="btn btn-ghost btn-sm">Refresh location</button>
          <?php elseif ($currentKey === 'arrived'): ?>
            <span class="text-success" style="font-size:1.15rem;font-weight:700;display:flex;align-items:center;gap:6px;">
              <?= svgIcon('pin', 18) ?> <?= ($booking['arrival_method'] ?? '') === 'gps' ? 'Arrival GPS-verified' : 'Arrival manually confirmed · not GPS-verified' ?>
            </span>
          <?php elseif ($currentKey === 'in_progress'): ?>
            <span style="font-size:1.15rem;font-weight:700;color:var(--color-primary);display:flex;align-items:center;gap:6px;">
              <?= svgIcon('wrench', 18) ?> Service in progress
            </span>
          <?php else: ?>
            <span class="text-success" style="font-size:1.15rem;font-weight:700;">
              <?= svgIcon('checkmark', 18) ?> Job completed
            </span>
          <?php endif; ?>
        </div>
      </div>
      <div class="tracking-destination">
        <?= svgIcon('pin', 14) ?><span><?= e($booking['address']) ?></span>
      </div>
    </div>
  </section>
</div>

<link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.css">
<script src="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.js"></script>
<script src="<?= BASE_URL ?>/assets/js/map_controller.js?v=<?= filemtime(__DIR__ . '/../assets/js/map_controller.js') ?>"></script>
<script src="<?= BASE_URL ?>/assets/js/customer_tracking.js?v=<?= filemtime(__DIR__ . '/../assets/js/customer_tracking.js') ?>"></script>
<script>
const BOOKING_ID   = <?= $bookingId ?>;
const BOOKING_LAT  = <?= $booking['lat'] === null ? 'null' : (float)$booking['lat'] ?>;
const BOOKING_LNG  = <?= $booking['lng'] === null ? 'null' : (float)$booking['lng'] ?>;
const ARRIVAL_RADIUS_METERS = <?= json_encode((float)$arrivalRadiusMeters) ?>;

if (typeof L === 'undefined') {
  document.getElementById('trackMap').hidden = true;
  document.getElementById('trackingConnectionNote').textContent = 'The map could not load. Refresh to try again, or use Booking History for the latest status.';
  const retry = document.getElementById('customerTrackingRetry');
  retry.textContent = 'Reload tracking page';
  retry.addEventListener('click', () => location.reload());
} else {
const isCoarseTrackPointer = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
const map = L.map('trackMap', {
  zoomControl: false,
  scrollWheelZoom: false,
  dragging: !isCoarseTrackPointer,
  touchZoom: !isCoarseTrackPointer
});
L.control.zoom({ position: 'bottomright' }).addTo(map);

const expandTrackBtn = document.getElementById('expandTrackMap');
const trackShell = document.getElementById('trackingMapShell');
if (expandTrackBtn && trackShell) {
  expandTrackBtn.addEventListener('click', () => {
    const expanded = trackShell.classList.toggle('is-map-expanded');
    expandTrackBtn.setAttribute('aria-expanded', String(expanded));
    expandTrackBtn.textContent = expanded ? 'Collapse Map' : 'Expand Map';
    if (expanded) {
      map.dragging?.enable();
      map.touchZoom?.enable();
    } else if (isCoarseTrackPointer) {
      map.dragging?.disable();
      map.touchZoom?.disable();
    }
    setTimeout(() => { map.invalidateSize(); if (workerMarker) fitTrackingView(); }, 120);
  });
}

// Define map layer variables globally
let currentTileLayer = null;

function initMapTiles() {
    if (currentTileLayer) return;
    currentTileLayer = window.FixItMap
        ? window.FixItMap.attachTileLayer(map, 'trackMap', document.getElementById('trackAlertArea'))
        : L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors',
            maxZoom: 19
          }).addTo(map);
    if (currentTileLayer && !window.FixItMap) {
        currentTileLayer.on('load', () => {
            document.getElementById('trackMap')?.classList.remove('skeleton');
        });
    }
}

// Initial load (theme changes handled smoothly in CSS via [data-theme="dark"] filter)
initMapTiles();

const hasServiceCoordinates = Number.isFinite(BOOKING_LAT) && Number.isFinite(BOOKING_LNG);
const mapCenter = hasServiceCoordinates ? [BOOKING_LAT, BOOKING_LNG] : [10.6765, 122.9509];
map.setView(mapCenter, 14);

// Customer pin (#EA580C active destination with solid 2px pulse ring)
const customerIcon = L.divIcon({
  html: '<div class="fx-pin-pulse" aria-hidden="true"></div>',
  className: '', iconSize: [18, 18], iconAnchor: [9, 9]
});
if (hasServiceCoordinates) {
  L.marker([BOOKING_LAT, BOOKING_LNG], { icon: customerIcon }).addTo(map)
    .bindPopup('<strong><?= addslashes(svgIcon("pin", 14)) ?> Service Address</strong>');
}
const arrivalRadiusLabel = Math.round(ARRIVAL_RADIUS_METERS) + 'm';
let arrivalZoneCircle = null;
if (hasServiceCoordinates && Number.isFinite(ARRIVAL_RADIUS_METERS) && ARRIVAL_RADIUS_METERS > 0) {
  arrivalZoneCircle = L.circle([BOOKING_LAT, BOOKING_LNG], {
    radius: ARRIVAL_RADIUS_METERS,
    color: '#EA580C',
    weight: 2,
    opacity: 0.9,
    dashArray: '6 5',
    fillColor: '#EA580C',
    fillOpacity: 0.10,
    interactive: false
  }).addTo(map);
  arrivalZoneCircle.bindTooltip(arrivalRadiusLabel + ' GPS arrival zone', {
    direction: 'top',
    sticky: false
  });
}
function updateGeofenceVisual(distanceMeters) {
  const badge = document.getElementById('geofenceBadge');
  const text = document.getElementById('geofenceBadgeText');
  if (!hasServiceCoordinates) {
    if (badge) badge.hidden = true;
    return;
  }
  const inside = Number.isFinite(distanceMeters) && distanceMeters <= ARRIVAL_RADIUS_METERS;
  if (arrivalZoneCircle) {
    arrivalZoneCircle.setStyle(inside ? {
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
  }
  if (badge && text) {
    badge.hidden = false;
    badge.classList.toggle('inside', inside);
    badge.classList.toggle('outside', !inside);
    if (!Number.isFinite(distanceMeters)) {
      text.textContent = arrivalRadiusLabel + ' GPS arrival zone';
    } else if (inside) {
      text.textContent = Math.round(distanceMeters) + ' m · Inside ' + arrivalRadiusLabel + ' arrival zone';
    } else {
      text.textContent = formatDistance(distanceMeters / 1000) + ' · Outside ' + arrivalRadiusLabel + ' zone';
    }
  }
}
updateGeofenceVisual(null);

function makeWorkerIcon(state) {
  return L.divIcon({
    html: '<div class="tracking-worker-marker ' + (state === 'live' ? 'live' : 'stale') + '" aria-hidden="true"></div>',
    className: '',
    iconSize: [18, 18],
    iconAnchor: [9, 9]
  });
}
let workerMarker = null;
let firstWorkerFit = false;

setTimeout(() => map.invalidateSize(), 0);
window.addEventListener('resize', () => { map.invalidateSize(); if (workerMarker) requestAnimationFrame(fitTrackingView); });

// ── Recenter ──
const recenterMap = () => {
  fitTrackingView();
};
function fitTrackingView() {
  if (!workerMarker) return;
  const wp = workerMarker.getLatLng();
  const area = document.getElementById('trackMap').getBoundingClientRect();
  const sheet = document.querySelector('.tracking-bottom-sheet')?.getBoundingClientRect();
  const bottom = Math.min(Math.max(0,area.height-160),Math.max(80,sheet ? area.bottom-sheet.top+24 : 80));
  if (hasServiceCoordinates) {
    const bounds = arrivalZoneCircle
      ? arrivalZoneCircle.getBounds().extend([wp.lat, wp.lng])
      : L.latLngBounds([[BOOKING_LAT, BOOKING_LNG], [wp.lat, wp.lng]]);
    map.fitBounds(bounds, { paddingTopLeft:[36,88],paddingBottomRight:[36,bottom],maxZoom:18,animate:false });
  } else map.setView([wp.lat, wp.lng], 15);
}
document.getElementById('recenterMap').addEventListener('click', recenterMap);

// ── Utilities ──
function haversine(lat1, lng1, lat2, lng2) {
  const R = 6371, dLat = (lat2-lat1)*Math.PI/180, dLng = (lng2-lng1)*Math.PI/180;
  const a = Math.sin(dLat/2)**2 + Math.cos(lat1*Math.PI/180)*Math.cos(lat2*Math.PI/180)*Math.sin(dLng/2)**2;
  return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1-a));
}

function formatDistance(km) {
  if (km < 1) return Math.round(km * 1000) + ' m';
  return km.toFixed(1) + ' km';
}

// ── Smooth marker animation ──
let animFrame = null;
function smoothMoveMarker(marker, targetLat, targetLng, duration) {
  if (animFrame) cancelAnimationFrame(animFrame);
  const start = marker.getLatLng();
  const startTime = performance.now();
  duration = duration || 600;
  function step(now) {
    const t = Math.min((now - startTime) / duration, 1);
    const ease = t < 0.5 ? 2*t*t : -1+(4-2*t)*t; // easeInOutQuad
    const lat = start.lat + (targetLat - start.lat) * ease;
    const lng = start.lng + (targetLng - start.lng) * ease;
    marker.setLatLng([lat, lng]);
    if (t < 1) animFrame = requestAnimationFrame(step);
  }
  animFrame = requestAnimationFrame(step);
}

// ── Distance display ──
let lastKnownDistanceText = '';
function updateDistance(wLat, wLng) {
  const distVal = document.getElementById('distanceValue');
  if (!distVal) return;
  if (!hasServiceCoordinates) {
    distVal.textContent = 'Destination coordinates unavailable';
    return;
  }
  const dist = haversine(wLat, wLng, BOOKING_LAT, BOOKING_LNG);
  lastKnownDistanceText = formatDistance(dist) + ' straight-line';
  distVal.textContent = lastKnownDistanceText;
  updateGeofenceVisual(dist * 1000);
}

// One controller drives the existing map; no map reinitialization during polling.
const workerDisplayName = <?= json_encode((string)$booking['worker_name'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
function clearWorkerLocation() {
  if (animFrame) cancelAnimationFrame(animFrame);
  animFrame = null;
  if (workerMarker) map.removeLayer(workerMarker);
  workerMarker = null;
  lastKnownDistanceText = '';
  if (typeof updateGeofenceVisual === 'function') updateGeofenceVisual(null);
}
function setWorkerLocation(result) {
  if (!workerMarker) {
    workerMarker = L.marker([result.lat,result.lng], {icon:makeWorkerIcon('live')}).addTo(map);
    if (hasServiceCoordinates && !firstWorkerFit) {
      firstWorkerFit = true;
      requestAnimationFrame(fitTrackingView);
    }
  } else {
    workerMarker.setIcon(makeWorkerIcon('live'));
    const previous = workerMarker.getLatLng();
    if (previous.lat !== result.lat || previous.lng !== result.lng) {
      const movement = haversine(previous.lat,previous.lng,result.lat,result.lng)*1000;
      if (window.matchMedia('(prefers-reduced-motion: reduce)').matches || movement <= result.accuracy_m) {
        if (animFrame) cancelAnimationFrame(animFrame);
        animFrame = null;
        workerMarker.setLatLng([result.lat,result.lng]);
      } else if (window.FixItMap && typeof window.FixItMap.animateMarkerTo === 'function') {
        window.FixItMap.animateMarkerTo(workerMarker, result.lat, result.lng, 750);
      } else {
        smoothMoveMarker(workerMarker,result.lat,result.lng,750);
      }
    }
  }
  const popup = document.createElement('span');
  popup.textContent = workerDisplayName + ' · Authorized live location';
  workerMarker.bindPopup(popup);
  updateDistance(result.lat,result.lng);
}
function ageText(ms) {
  if (ms === null || !Number.isFinite(ms)) return '';
  const seconds = Math.max(0,Math.floor(ms/1000));
  return seconds < 5 ? 'just now' : seconds < 60 ? seconds+'s ago' : seconds < 3600 ? Math.floor(seconds/60)+'m ago' : Math.floor(seconds/3600)+'h ago';
}
function renderTrackingState(state,details) {
  const badge = document.getElementById('liveBadge');
  const badgeText = document.getElementById('liveBadgeText');
  const label = document.getElementById('trackingState');
  const freshness = document.getElementById('trackingFreshness');
  const connection = document.getElementById('trackingConnectionNote');
  const distance = document.getElementById('distanceValue');
  badge?.classList.remove('live','stale');
  if (state !== 'live' && state !== 'stale') {
    clearWorkerLocation();
    if (distance) distance.textContent = state === 'ended' ? 'Tracking ended' : 'Distance unavailable until a valid GPS update';
  }
  if (state === 'live') {
    badge?.classList.add('live');
    if (badgeText) badgeText.textContent = 'LIVE · '+ageText(details.age_ms);
    if (label) label.textContent = 'On the way · tracking live';
  } else if (state === 'stale') {
    badge?.classList.add('stale');
    const seenAge = ageText(details.age_ms);
    if (workerMarker) {
      workerMarker.setIcon(makeWorkerIcon('stale'));
      const stalePopup = document.createElement('span');
      stalePopup.textContent = workerDisplayName + ' · Last known location' + (seenAge ? ' (' + seenAge + ')' : '');
      workerMarker.bindPopup(stalePopup);
      if (distance) distance.textContent = lastKnownDistanceText ? lastKnownDistanceText + ' (last known)' : 'Last known location shown';
      if (badgeText) badgeText.textContent = 'Last seen · ' + (seenAge || 'paused');
      if (label) label.textContent = 'Last known location shown · waiting for fresh GPS update (worker may have switched tabs or lost signal).';
    } else {
      if (distance) distance.textContent = 'Waiting for a fresh GPS update.';
      if (badgeText) badgeText.textContent = 'Location outdated';
      if (label) label.textContent = 'The last GPS update is too old to show on the map. Wait for a fresh fix or message the worker for an update.';
    }
  } else {
    if (badgeText) badgeText.textContent = state === 'ended' ? 'Tracking ended' : state === 'waiting' ? 'Waiting for location…' : 'Location unavailable';
    if (label) label.textContent = details.message || 'Waiting for first location…';
  }
  if (freshness) freshness.textContent = details.updated_at
    ? 'Last successful update '+ageText(details.age_ms)+(Number.isFinite(details.accuracy_m)?' · Accuracy ±'+Math.round(details.accuracy_m)+' m':'')
    : 'No fresh GPS update received yet.';
  if (connection) connection.textContent = details.statusError
    ? 'Booking status refresh is delayed. Check your connection or open Booking History to see the current status.'
    : 'The worker must keep the booking page visible; background tabs or a locked screen may delay updates.';
}
window.FixItCustomerGPS = FixItCustomerTracking.start({
  bookingId: BOOKING_ID,
  travelSessionMs: <?= (int)$booking['travel_started_at_ms'] ?>,
  bookingStatus: <?= json_encode($booking['status']) ?>,
  requestState: <?= json_encode($arrivalRequestState) ?>,
  endpoint: <?= json_encode(BASE_URL . '/api/geofence.php') ?>,
  statusEndpoint: <?= json_encode(BASE_URL . '/api/booking_status.php') ?>,
  lifecycleFingerprint: <?= json_encode($initialLifecycleFingerprint) ?>,
  intervalMs: 3000,
  maxAccuracy: <?= MAX_ARRIVAL_ACCURACY_METERS ?>,
  retryElement: document.getElementById('customerTrackingRetry'),
  onLocation: setWorkerLocation,
  onState: renderTrackingState,
  onStatus: status => {
    const arrivalStateChanged = status.status === 'arrived'
      || status.worker_arrival_confirmed_at !== <?= json_encode($specificTravelAuth['worker_arrival_confirmed_at'] ?? null) ?>
      || status.customer_arrival_confirmed_at !== <?= json_encode($specificTravelAuth['customer_arrival_confirmed_at'] ?? null) ?>
      || status.arrival_method !== <?= json_encode($booking['arrival_method'] ?? null) ?>
      || status.arrived_at !== <?= json_encode($booking['arrival_verified_at'] ?? null) ?>
      || status.safety_verified_at !== <?= json_encode($specificTravelAuth['safety_verified_at'] ?? null) ?>;
    if (arrivalStateChanged) { location.reload(); return; }
    const eta = document.getElementById('specificReportedEta');
    if (eta && status.reported_expected_arrival_at) eta.textContent = 'Latest worker-reported arrival: ' + status.reported_expected_arrival_at + '.';
    if (status.delay_remedy_available && document.querySelector('[data-delay-remedy-pending]')) location.reload();
  },
  reload: () => location.reload()
});
window.addEventListener('pagehide',clearWorkerLocation,{once:true});
}
</script>
<?php endif; ?>
<script src="<?= BASE_URL ?>/assets/js/settlement_form.js?v=<?= filemtime(__DIR__ . '/../assets/js/settlement_form.js') ?>"></script>
<?php if ($booking && ($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote' && !$trackingEligible): ?>
<script>
(() => {
  const expectedFingerprint = <?= json_encode($initialLifecycleFingerprint) ?>;
  const statusMessage = document.getElementById('lifecycleRefreshStatus');
  let timer = null;
  let controller = null;
  let inFlight = false;
  let stopped = false;

  const schedulePoll = () => {
    if (!stopped) timer = setTimeout(pollLifecycle, 10000);
  };
  const isPaused = () => document.hidden
    || document.activeElement?.matches('input, textarea, select')
    || document.querySelector('dialog[open]') !== null;

  async function pollLifecycle() {
    if (stopped || inFlight) return;
    if (isPaused()) {
      schedulePoll();
      return;
    }

    inFlight = true;
    controller = new AbortController();
    const timeout = setTimeout(() => controller?.abort(), 8000);
    try {
      const response = await fetch(<?= json_encode(BASE_URL . '/api/booking_status.php?id=' . (int)$bookingId) ?>, {
        cache: 'no-store',
        signal: controller.signal
      });
      const result = await response.json();
      if (!response.ok || !result.success || typeof result.lifecycle_fingerprint !== 'string') {
        throw new Error(result.error || 'Booking status refresh failed.');
      }
      if (result.lifecycle_fingerprint !== expectedFingerprint) {
        if (isPaused()) {
          if (statusMessage) {
            statusMessage.textContent = 'Booking updates are ready. Finish editing or close the dialog to refresh.';
            statusMessage.hidden = false;
          }
          return;
        }
        window.location.reload();
        return;
      }
      if (statusMessage) statusMessage.hidden = true;
    } catch (error) {
      if (!stopped && statusMessage) {
        statusMessage.textContent = 'Counterparty updates could not be refreshed. Retrying automatically.';
        statusMessage.hidden = false;
      }
    } finally {
      clearTimeout(timeout);
      controller = null;
      inFlight = false;
      schedulePoll();
    }
  }

  timer = setTimeout(pollLifecycle, 10000);
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden && !stopped) {
      clearTimeout(timer);
      pollLifecycle();
    }
  });
  window.addEventListener('pagehide', () => {
    stopped = true;
    clearTimeout(timer);
    controller?.abort();
  }, { once: true });
})();
</script>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
