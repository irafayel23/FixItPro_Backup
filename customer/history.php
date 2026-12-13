<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin(ROLE_CUSTOMER);
require_once __DIR__.'/../includes/work_day_view.php';
require_once __DIR__ . '/../includes/classes/AppointmentValidator.php';
require_once __DIR__ . '/../includes/booking_cancellation_view.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteAccountabilityService.php';
require_once __DIR__ . '/../includes/payment_acknowledgment_view.php';
require_once __DIR__ . '/../includes/phase5d_maintenance.php';
$user = getCurrentUser();
$pdo  = getDB();
$phase5dActions = phase5dPendingActions($pdo, (int)$user['id'], 'customer');

$page  = max(1, (int)($_GET['page'] ?? 1));
$limit = ITEMS_PER_PAGE;
$offset = ($page - 1) * $limit;

$total = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE customer_id=?");
$total->execute([$user['id']]);
$totalCount = (int)$total->fetchColumn();
$totalPages = ceil($totalCount / $limit);

$scopeSql = BookingPricing::serviceScopeSql('b', 'c');
$totalSql = BookingPricing::displayTotalSql('b');
$stmt = $pdo->prepare("
    SELECT b.*, {$scopeSql} AS cat_name, c.icon AS cat_icon,
           {$totalSql} AS display_total,
           EXISTS(SELECT 1 FROM booking_quotations bq WHERE bq.booking_id = b.id) AS has_quotations,
           q.estimated_duration_minutes,
           u.name AS worker_name, u.phone AS worker_phone,
           u.is_active AS worker_is_active, u.is_verified AS worker_is_verified,
           wp.is_available AS worker_is_available, wp.accepts_advance_booking AS worker_accepts_advance
    FROM bookings b
    LEFT JOIN categories c ON b.category_id = c.id
    LEFT JOIN booking_quotations q ON q.id = b.accepted_quotation_id
    JOIN users u ON b.worker_id = u.id
    LEFT JOIN worker_profiles wp ON wp.user_id = u.id
    WHERE b.customer_id = ?
    ORDER BY b.created_at DESC
    LIMIT ? OFFSET ?
");
$stmt->execute([$user['id'], $limit, $offset]);
$bookings = $stmt->fetchAll();

// Pre-fetch reviewed booking IDs in bulk — avoids N+1 query in the loop below
$reviewedBookingIds = [];
$bookingActivity = [];
if ($bookings) {
    $bIds = array_column($bookings, 'id');
    $ph   = implode(',', array_fill(0, count($bIds), '?'));
    require_once __DIR__ . '/../includes/classes/SpecificQuoteReviewService.php';
    $rvSql = "SELECT booking_id FROM reviews WHERE booking_id IN ($ph)" . (SpecificQuoteReviewService::schemaReady($pdo) ? " AND reviewer_role = 'customer'" : '');
    $rvStmt = $pdo->prepare($rvSql);
    $rvStmt->execute($bIds);
    $reviewedBookingIds = $rvStmt->fetchAll(PDO::FETCH_COLUMN);
    $activityStmt = $pdo->prepare("SELECT booking_id,from_status,to_status,actor_role,reason,created_at FROM booking_status_history WHERE booking_id IN ($ph) ORDER BY created_at DESC");
    $activityStmt->execute($bIds);
    foreach ($activityStmt->fetchAll() as $event) {
      $bookingActivity[$event['booking_id']][] = $event;
    }

    $compStmt = $pdo->prepare("SELECT id, booking_id, complainant_id, against_id, subject, complaint_type, dispute_scope, description, status, admin_notes, updated_at, customer_reply, customer_replied_at, respondent_reply FROM complaints WHERE booking_id IN ($ph) ORDER BY id DESC");
    $compStmt->execute($bIds);
    $bookingComplaints = [];
    foreach ($compStmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $bookingComplaints[$c['booking_id']][] = $c;
    }
    $bookingPayments = PaymentAcknowledgmentService::getForBookings($pdo, $bIds);
} else {
    $bookingComplaints = [];
    $bookingPayments = [];
}

$activeOfferedQuotes = [];
if (BookingPricing::specificQuoteEnabled($pdo) && BookingPricing::quotationSchemaReady($pdo)) {
    $cmpStmt = $pdo->prepare("
        SELECT q.id AS quotation_id, q.booking_id, q.total_amount, q.proposed_scheduled_at, q.expires_at,
               u.name AS worker_name, {$scopeSql} AS service_scope,
               COALESCE(wp.avg_rating, 0) AS avg_rating,
               COALESCE((SELECT SUM(qi.line_amount) FROM booking_quotation_items qi WHERE qi.quotation_id = q.id AND qi.item_type = 'labor'), 0) AS labor_subtotal,
               COALESCE((SELECT SUM(qi.line_amount) FROM booking_quotation_items qi WHERE qi.quotation_id = q.id AND qi.item_type = 'material'), 0) AS materials_subtotal
        FROM booking_quotations q
        JOIN bookings b ON b.id = q.booking_id
        LEFT JOIN categories c ON b.category_id = c.id
        JOIN users u ON u.id = b.worker_id
        LEFT JOIN worker_profiles wp ON wp.user_id = u.id
        WHERE b.customer_id = ?
          AND b.booking_model = 'specific_quote'
          AND b.status = 'quotation_pending'
          AND q.status = 'offered'
          AND q.expires_at > NOW()
        ORDER BY q.total_amount ASC, q.expires_at ASC
    ");
    $cmpStmt->execute([(int)$user['id']]);
    $activeOfferedQuotes = $cmpStmt->fetchAll(PDO::FETCH_ASSOC);
}
$lowestOfferedAmount = $activeOfferedQuotes ? min(array_map(static fn($r) => (float)$r['total_amount'], $activeOfferedQuotes)) : null;

$pageTitle = 'Bookings';
$extraHead = '<link rel="stylesheet" href="' . e(BASE_URL) . '/assets/css/customer_phase2b.css?v=1">';
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
  <div>
    <h1>Bookings</h1>
    <p>All your past and current service appointments in Bacolod City.</p>
  </div>
  <div class="history-header-actions">
    <span class="badge badge-neutral" style="font-size:0.8rem;padding:4px 10px;font-weight:600;">
      <?= (int)$totalCount ?> <?= (int)$totalCount === 1 ? 'booking' : 'bookings' ?>
    </span>
    <a href="<?= BASE_URL ?>/customer/<?= BookingPricing::specificQuoteEnabled($pdo) ? 'discover.php' : 'book.php' ?>" class="btn btn-primary" style="display:inline-flex;align-items:center;gap:6px;">
      <?= svgIcon('plus', 16) ?> Book Again
    </a>
  </div>
</div>

<?php if ($bookings): ?>
<div class="customer-booking-filters" role="group" aria-label="Filter visible bookings">
  <button type="button" class="btn btn-sm is-active" data-booking-filter="all" aria-pressed="true">All (<?= count($bookings) ?>)</button>
  <button type="button" class="btn btn-sm" data-booking-filter="action" aria-pressed="false">Active &amp; pending</button>
  <button type="button" class="btn btn-sm" data-booking-filter="closed" aria-pressed="false">Cancelled &amp; declined</button>
</div>
<p id="customerBookingFilterEmpty" class="customer-booking-filter-empty" hidden>No bookings in this filter on this page.</p>
<?php endif; ?>

<?php $flash = getFlash('success'); if ($flash): ?>
<div class="alert alert-success"><?= e($flash) ?></div>
<?php endif; ?>
<?php $errFlash = getFlash('error'); if ($errFlash): ?>
<div class="alert alert-danger" role="alert" aria-live="polite"><?= e($errFlash) ?></div>
<?php endif; ?>
<?php if ($phase5dActions): ?>
<section class="card" role="region" aria-label="Pending booking actions" style="padding:1rem;margin-bottom:1rem;">
  <h2 style="font-size:1rem;margin:0 0 .5rem;">Actions across your bookings</h2>
  <ul style="margin:0;padding-left:1.3rem;">
    <?php foreach ($phase5dActions as $pending): ?>
      <?php $actionLabel = match ($pending['kind']) {
        'completion' => 'Confirm or dispute completion',
        'cash' => 'Confirm or dispute cash payment',
        default => 'Submit your review',
      }; ?>
      <li><a href="<?= BASE_URL ?>/customer/tracking.php?id=<?= (int)$pending['booking_id'] ?>">Booking #<?= (int)$pending['booking_id'] ?>: <?= e($actionLabel) ?></a>
        <?php if ($pending['late'] && in_array($pending['kind'], ['completion','cash'], true)): ?>
          <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:inline-block;margin-left:.5rem;">
            <input type="hidden" name="action" value="escalate_pending_ack">
            <input type="hidden" name="id" value="<?= (int)$pending['booking_id'] ?>">
            <input type="hidden" name="ack_kind" value="<?= e($pending['kind']) ?>">
            <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
            <input type="hidden" name="redirect_to" value="/customer/history.php">
            <button type="submit" class="btn btn-outline-danger btn-sm">Request administrator review</button>
          </form>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>

<?php
  $openCustomerIncidents = SpecificQuoteAccountabilityService::schemaReady($pdo)
    ? SpecificQuoteAccountabilityService::listOpenForUser($pdo, (int)$user['id'])
    : [];
  if ($openCustomerIncidents):
?>
<div class="card" style="padding:1rem;margin-bottom:1rem;" role="region" aria-label="Accountability incidents requiring explanation">
  <strong>Accountability Incidents Requiring Explanation</strong>
  <?php foreach ($openCustomerIncidents as $oci): ?>
    <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.4rem;margin-top:.6rem;">
      <input type="hidden" name="action" value="dispute_incident">
      <input type="hidden" name="id" value="<?= (int)$oci['booking_id'] ?>">
      <input type="hidden" name="incident_id" value="<?= (int)$oci['id'] ?>">
      <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
      <input type="hidden" name="redirect_to" value="/customer/history.php">
      <label style="font-size:.85rem;">Booking #<?= (int)$oci['booking_id'] ?> (<?= e($oci['incident_type']) ?>): <?= e($oci['reason']) ?>
        <input type="text" class="form-control" name="reason" minlength="5" maxlength="1000" required placeholder="Submit your explanation or justification">
      </label>
      <button type="submit" class="btn btn-secondary btn-sm">Submit Justification / Dispute</button>
    </form>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if (count($activeOfferedQuotes) >= 2): ?>
<section class="card" style="padding:1rem;margin-bottom:1.25rem;" aria-label="Compare active quotations">
  <div style="display:flex;justify-content:space-between;align-items:center;gap:.5rem;flex-wrap:wrap;margin-bottom:.75rem;">
    <div>
      <h2 style="margin:0;font-size:1.05rem;">Compare Active Quotes (<?= count($activeOfferedQuotes) ?>)</h2>
      <p style="margin:.2rem 0 0;font-size:.84rem;color:var(--text-secondary);">Compare itemized labor, materials, totals, and proposed schedules before accepting one offer.</p>
    </div>
  </div>
  <div class="table-wrapper" style="overflow-x:auto;">
    <table class="data-table" style="width:100%;font-variant-numeric:tabular-nums;">
      <thead>
        <tr>
          <th>Worker</th>
          <th>Service Scope</th>
          <th>Labor</th>
          <th>Materials</th>
          <th>Total Quote</th>
          <th>Proposed Schedule</th>
          <th>Action</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($activeOfferedQuotes as $oq): $isLowest = $lowestOfferedAmount !== null && abs((float)$oq['total_amount'] - $lowestOfferedAmount) < 0.01; ?>
        <tr>
          <td><strong><?= e($oq['worker_name']) ?></strong><?php if ((float)$oq['avg_rating'] > 0): ?><div style="font-size:.75rem;color:var(--text-muted);">★ <?= number_format((float)$oq['avg_rating'], 1) ?></div><?php endif; ?></td>
          <td><?= e($oq['service_scope']) ?> <span style="font-size:.75rem;color:var(--text-muted);">(#<?= (int)$oq['booking_id'] ?>)</span></td>
          <td>₱<?= number_format((float)$oq['labor_subtotal'], 2) ?></td>
          <td>₱<?= number_format((float)$oq['materials_subtotal'], 2) ?></td>
          <td><strong>₱<?= BookingPricing::formatQuoteAmount($oq['total_amount']) ?></strong><?php if ($isLowest): ?><div><span class="badge badge-success" style="font-size:.68rem;">Lowest total</span></div><?php endif; ?></td>
          <td>
            <?php $offerDays=BookingWorkDays::rows($pdo,(int)$oq['booking_id'],(int)$oq['quotation_id']); ?>
            <?= e(date('M j, Y · g:i A', strtotime($oq['proposed_scheduled_at']))) ?>
            <?php if ($offerDays): ?><div><?= count($offerDays) ?> workdays · <?= round(array_sum(array_column($offerDays,'duration_minutes'))/60,2) ?> hours</div><?php endif ?>
          </td>
          <td><a class="btn btn-primary btn-sm" href="<?= BASE_URL ?>/quotation_requests.php?id=<?= (int)$oq['booking_id'] ?>#quotation-<?= (int)$oq['quotation_id'] ?>">Review &amp; Accept</a></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endif; ?>

<?php if (empty($bookings)): ?>
<div class="empty-state card">
  <div class="empty-state-icon"><?= svgIcon('clipboard', 36) ?></div>
  <h2 class="empty-state-title">No bookings yet</h2>
  <p class="empty-state-text">Book your first skilled worker today!</p>
  <a href="<?= BASE_URL ?>/customer/<?= BookingPricing::specificQuoteEnabled($pdo) ? 'discover.php' : 'book.php' ?>" class="btn btn-primary">Book a Service</a>
</div>
<?php else: ?>
<div class="table-wrapper history-table-wrapper">
  <table class="table-adaptive-cards history-data-table">
    <thead>
      <tr>
        <th>#</th>
        <th>Service</th>
        <th>Worker</th>
        <th>Scheduled</th>
        <th>Status</th>
        <th>Estimated price</th>
        <th>Actions</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($bookings as $b): ?>
      <tr id="booking-<?= (int)$b['id'] ?>" data-booking-status="<?= e((string)$b['status']) ?>">
        <td data-label="Booking ID" class="history-id-cell">
          <span class="history-id-badge">#<?= (int)$b['id'] ?></span>
        </td>
        <td data-label="Service">
          <div class="history-service-cell">
            <span class="recent-booking-icon-box" style="width:34px;height:34px;border-radius:var(--radius-sm);display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;">
              <?= getCategoryIconSvg($b['cat_icon'] ?? $b['cat_name'], 18) ?>
            </span>
            <div class="history-service-meta">
              <span class="history-row-id">#<?= (int)$b['id'] ?></span>
              <span class="history-service-name"><?= e($b['cat_name']) ?></span>
              <?php if (($b['booking_model'] ?? 'legacy_hourly') === 'specific_quote' && !empty($b['estimated_duration_minutes'])): ?>
                <span class="history-duration-pill"><?= (int)$b['estimated_duration_minutes'] ?> min</span>
              <?php elseif ($b['estimated_duration_hours'] !== null): ?>
                <span class="history-duration-pill"><?= (int)$b['estimated_duration_hours'] ?> hr<?= (int)$b['estimated_duration_hours'] > 1 ? 's' : '' ?></span>
              <?php endif; ?>
            </div>
          </div>
        </td>
        <td data-label="Worker">
          <a href="<?= BASE_URL ?>/customer/worker_profile.php?id=<?= (int)$b['worker_id'] ?>" class="history-worker-link">
            <?= e($b['worker_name']) ?>
          </a>
        </td>
        <td data-label="Scheduled">
          <div class="history-schedule">
            <div style="font-size:0.875rem;font-weight:600;color:var(--text-primary);"><?= date('M d, Y', strtotime($b['scheduled_at'])) ?></div>
            <div style="font-size:0.78rem;color:var(--text-muted);margin-top:2px;"><?= date('g:i A', strtotime($b['scheduled_at'])) ?></div>
            <?php if ($b['booking_model']==='specific_quote'):
                $projectDays=BookingWorkDays::rows($pdo,(int)$b['id'],$b['accepted_quotation_id']===null?null:(int)$b['accepted_quotation_id']);
                if ($projectDays): ?>
                  <details><summary><?= count($projectDays) ?> workdays · <?= count(array_filter(array_column($projectDays,'completed_at'))) ?> completed</summary>
                    <?php showWorkDays($projectDays,'Project schedule',$b['status']==='cancelled'); ?>
                  </details>
            <?php endif; endif; ?>
          </div>
        </td>
        <td data-label="Status">
          <div class="history-status-wrap">
            <div>
              <span data-status="<?= $b['status'] ?>">
              <?= e(match ($b['status']) {
                'pending' => 'Waiting for worker response',
                'quotation_pending' => 'Awaiting quotation / acceptance',
                'reschedule_requested' => 'New time proposed',
                'accepted' => empty($b['travel_started_at']) ? 'Appointment confirmed' : 'Worker travelling',
                'arrived' => 'Worker arrived',
                'in_progress' => 'Work in progress',
                'completed' => 'Work complete',
                'overdue' => 'Appointment needs follow-up',
                'unavailable_conflict' => 'Unavailable — Schedule Conflict',
                default => ucwords(str_replace('_', ' ', $b['status'])),
              }) ?>
              </span>
            </div>
            <?php if ($b['status'] === 'accepted'): ?>
              <small style="display:block;color:var(--text-muted);font-size:0.75rem;margin-top:2px;">
                <?= empty($b['travel_started_at']) ? 'Worker confirmed. Travel has not started.' : 'Worker has started travelling.' ?>
              </small>
            <?php endif; ?>
            <?php if ($b['status'] === 'pending'): ?>
              <small style="display:block;color:var(--text-secondary);font-size:0.75rem;margin-top:2px;">
                <?= !empty($b['is_advance_booking']) ? 'Advance request. ' : '' ?>Check here for the worker’s response before preparing for the appointment.
              </small>
            <?php endif; ?>
            <?php if ($b['status'] === 'unavailable_conflict'): ?>
              <small style="display:block;color:var(--text-secondary);margin-top:2px;">The schedule is no longer available. <a href="<?= BASE_URL ?>/customer/<?= BookingPricing::specificQuoteEnabled($pdo) ? 'discover.php' : 'book.php' ?>">Choose another worker or time</a>.</small>
            <?php endif; ?>
            <?php foreach ($bookingComplaints[$b['id']] ?? [] as $c):
              $cBadgeCls = match ((string)$c['status']) {
                'resolved', 'not_upheld', 'dismissed' => 'badge-success',
                'under_review' => 'badge-warning',
                default => 'badge-danger',
              };
            ?>
              <div class="history-dispute-box">
                <div style="font-weight:700;color:var(--text-primary);display:flex;align-items:center;justify-content:space-between;gap:4px;">
                  <span>Dispute #<?= (int)$c['id'] ?>: <?= e(ucwords(str_replace('_', ' ', (string)$c['complaint_type']))) ?></span>
                  <span class="badge <?= $cBadgeCls ?>" style="font-size:0.68rem;"><?= e(ucwords(str_replace('_',' ',(string)$c['status']))) ?></span>
                </div>
                <div style="color:var(--text-secondary);margin:3px 0;font-size:0.78rem;"><?= e($c['subject']) ?></div>
                <?php if (!empty($c['admin_notes'])): ?>
                  <div style="color:var(--text-primary);font-size:0.75rem;background:var(--bg-secondary);border-left:3px solid var(--color-info);padding:5px 8px;border-radius:6px;margin-top:5px;">
                    <strong>Administrator Decision:</strong> <?= e($c['admin_notes']) ?>
                  </div>
                <?php endif; ?>
                <?php if (!empty($c['customer_reply'])): ?>
                  <div style="color:var(--color-primary-text);font-size:0.75rem;background:var(--bg-secondary);padding:4px 6px;border-radius:6px;margin-top:4px;">
                    <strong>Your Statement:</strong> <?= e($c['customer_reply']) ?>
                  </div>
                <?php elseif ($c['against_id'] == $user['id'] && in_array($c['status'], ['open','under_review'], true)): ?>
                  <form method="POST" action="<?= BASE_URL ?>/api/complaints.php" data-complaint-reply class="no-loader" style="margin-top:6px;display:grid;gap:4px;">
                    <div data-reply-error class="alert alert-danger" role="alert" hidden style="margin:.25rem 0;font-size:.75rem;padding:.45rem;"></div>
                    <div style="display:flex;gap:4px;">
                      <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                      <input type="hidden" name="action" value="reply">
                      <input type="hidden" name="complaint_id" value="<?= (int)$c['id'] ?>">
                      <input type="text" name="reply" aria-label="Your complaint reply" placeholder="Your reply/statement..." minlength="5" maxlength="2000" required style="flex:1;font-size:0.75rem;min-height:44px;padding:3px 6px;border-radius:4px;border:1px solid var(--border);background:var(--bg-secondary);color:var(--text-primary);">
                      <button type="submit" class="btn btn-primary btn-sm" style="font-size:0.75rem;min-height:44px;padding:2px 8px;">Reply</button>
                    </div>
                  </form>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          </div>
        </td>
        <td data-label="Estimated price" class="history-price-td">
          <div class="history-price-summary">
            <?php if (($b['booking_model'] ?? 'legacy_hourly') === 'specific_quote'): ?>
              <?php if ($b['status'] === 'quotation_pending' && (float)($b['display_total'] ?? 0) <= 0): ?>
                <div class="history-receipt-amount">Pending</div>
                <div class="history-receipt-label">Fixed quotation · <a href="<?= BASE_URL ?>/quotation_requests.php?id=<?= (int)$b['id'] ?>">View details</a></div>
              <?php else: ?>
                <div class="history-receipt-amount">₱<?= BookingPricing::formatQuoteAmount(($b['display_total'] ?? 0)) ?></div>
                <div class="history-receipt-label">Fixed quotation · <a href="<?= BASE_URL ?>/quotation_requests.php?id=<?= (int)$b['id'] ?>">View details</a></div>
              <?php endif; ?>
            <?php elseif ($b['estimated_labor_cost'] !== null): ?>
              <div class="history-receipt-amount">Est. ₱<?= number_format((float)$b['estimated_labor_cost'], 2) ?></div>
              <div class="history-receipt-label">Estimate · Direct cash</div>
            <?php else: ?>
              <span style="color:var(--text-muted);font-size:0.85rem;">Estimate unavailable</span>
            <?php endif; ?>
          </div>
          <?php if ($b['status'] === 'completed' && ($b['booking_model'] ?? 'legacy_hourly') === 'legacy_hourly'): ?>
            <div class="history-price-payment">
              <?php renderCustomerPaymentSection($pdo, $b, $bookingPayments[$b['id']] ?? null, '/customer/history.php?page=' . $page . '#booking-' . (int)$b['id']); ?>
            </div>
          <?php endif; ?>
        </td>
        <td data-label="Actions">
          <div class="history-actions-wrap">
            <div class="history-action-bar">
              <?php if (!empty($bookingActivity[$b['id']])): ?>
                <details class="history-activity-details">
                  <summary><?= svgIcon('clock', 12) ?> Activity (<?= count($bookingActivity[$b['id']]) ?>)</summary>
                  <ol>
                    <?php foreach (array_reverse($bookingActivity[$b['id']]) as $event): ?>
                    <li>
                      <strong><?= e(ucwords(str_replace('_', ' ', $event['to_status']))) ?></strong>
                      <span><?= e(date('M d, Y g:i A', strtotime($event['created_at']))) ?> · <?= e(ucfirst($event['actor_role'])) ?></span>
                      <?php
                      $activityReason = $event['reason'];
                      if (BookingCancellation::isGoverned($b) && $event['actor_role'] === 'admin') {
                          $activityReason = match ($event['to_status']) {
                              'cancelled' => 'An administrator cancelled this booking.',
                              'ended_early' => 'An administrator recorded that work ended early.',
                              default => $activityReason,
                          };
                      }
                      ?>
                      <?php if ($activityReason): ?><span><?= e($activityReason) ?></span><?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                  </ol>
                </details>
              <?php endif; ?>

              <?php if (($b['booking_model'] ?? 'legacy_hourly') === 'specific_quote'): ?>
                <?php if (BookingPricing::specificQuoteEnabled($pdo) && in_array(($b['status'] ?? ''), ['accepted','arrived','in_progress'], true)): ?>
                  <a href="<?= BASE_URL ?>/customer/tracking.php?id=<?= (int)$b['id'] ?>" class="btn btn-sm btn-primary history-action-btn">
                    <?= svgIcon('map', 14) ?> Travel &amp; Track
                  </a>
                <?php elseif (BookingPricing::specificQuoteEnabled($pdo) && SpecificQuoteReviewService::schemaReady($pdo) && SpecificQuoteReviewService::eligibilityForBooking($pdo, (int)$b['id'])['eligible']): ?>
                  <?php $custRevState = SpecificQuoteReviewService::visibleForParticipant($pdo, (int)$b['id'], 'customer', (int)$user['id']); ?>
                  <a href="<?= BASE_URL ?>/customer/tracking.php?id=<?= (int)$b['id'] ?>" class="btn btn-sm <?= ($custRevState['can_submit'] || $custRevState['can_edit']) ? 'btn-primary' : 'btn-ghost' ?> history-action-btn">
                    <?= svgIcon('star', 14) ?> <?= $custRevState['can_submit'] ? 'Rate &amp; Review' : ($custRevState['can_edit'] ? 'Edit Pending Review' : 'View Reviews') ?>
                  </a>
                <?php endif; ?>
                <a href="<?= BASE_URL ?>/quotation_requests.php?id=<?= (int)$b['id'] ?>" class="btn btn-sm <?= (BookingPricing::specificQuoteEnabled($pdo) && ($b['status'] ?? '') === 'accepted') ? 'btn-ghost' : 'btn-primary' ?> history-action-btn">
                  <?= BookingPricing::specificQuoteEnabled($pdo) ? 'View Quotation' : 'View Quotation (Read-only)' ?>
                </a>
                <?php if (in_array((string)$b['status'], ['completed', 'cancelled', 'declined', 'ended_early'], true)): ?>
                <button type="button" onclick="fileComplaint(<?= (int)$b['id'] ?>, '<?= e(addslashes($b['cat_name'])) ?>', true)" class="btn btn-sm btn-ghost history-action-btn history-report-btn" title="Report an issue or file a dispute">
                  <?= svgIcon('alert', 14) ?> Report
                </button>
                <?php endif; ?>
              <?php elseif ($b['status'] === 'completed'): ?>
                <?php if (!empty($b['proof_image'])): ?>
                <button type="button" onclick="viewImage('<?= e(BASE_URL . '/api/serve_document.php?type=proof&id=' . (int)$b['id']) ?>', 'Photo Proof - Job #<?= (int)$b['id'] ?>')" class="btn btn-sm btn-ghost history-action-btn history-proof-btn" aria-label="View Photo Proof of Completion" data-tooltip="View Proof">
                  <?= svgIcon('camera', 14) ?> Proof
                </button>
                <?php endif; ?>
                <?php if (!in_array($b['id'], $reviewedBookingIds)): ?>
                <a href="<?= BASE_URL ?>/customer/reviews.php?booking_id=<?= $b['id'] ?>" class="btn btn-sm btn-primary history-action-btn">
                  <?= svgIcon('star', 14) ?> Rate & Review
                </a>
                <?php else: ?>
                <span class="badge badge-success">Reviewed</span>
                <?php endif; ?>
                <button type="button" onclick="fileComplaint(<?= $b['id'] ?>, '<?= e(addslashes($b['cat_name'])) ?>', <?= (($b['booking_model'] ?? 'legacy_hourly') === 'specific_quote') ? 'true' : 'false' ?>)" class="btn btn-sm btn-ghost history-action-btn history-report-btn" title="Report an issue or file a dispute">
                  <?= svgIcon('alert', 14) ?> Report
                </button>
              <?php endif; ?>

              <?php if (($b['booking_model'] ?? 'legacy_hourly') === 'legacy_hourly'): ?>
              <?php if ($b['status'] === 'pending' && !BookingCancellation::isGoverned($b)): ?>
              <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:inline;">
                <input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= $b['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                <button type="submit" class="btn btn-sm btn-danger" data-confirm-danger="This will cancel your service request for <?= e($b['cat_name']) ?> and notify the worker that you are no longer proceeding. This cannot be undone." data-confirm-word="CANCEL">Cancel</button>
              </form>
              <?php elseif (in_array($b['status'], ['accepted', 'arrived', 'in_progress'], true)): ?>
                <a href="<?= BASE_URL ?>/customer/tracking.php?id=<?= $b['id'] ?>" class="btn btn-sm btn-primary history-action-btn">
                  <?= svgIcon('map', 14) ?> Track &amp; Status
                </a>
                <?php if ($b['status'] === 'accepted' && !BookingCancellation::isGoverned($b)): ?>
                <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:contents;">
                  <input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= $b['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                  <button type="submit" class="btn btn-sm btn-danger history-action-btn" data-confirm-danger="This will cancel an accepted booking for <?= e($b['cat_name']) ?> and could disrupt the worker's schedule. This cannot be undone." data-confirm-word="CANCEL">Cancel</button>
                </form>
                <?php endif; ?>
                <?php if ($b['status'] === 'accepted'): ?>
                <button type="button" onclick="fileComplaint(<?= $b['id'] ?>, '<?= e(addslashes($b['cat_name'])) ?>', <?= (($b['booking_model'] ?? 'legacy_hourly') === 'specific_quote') ? 'true' : 'false' ?>)" class="btn btn-sm btn-ghost history-action-btn history-report-btn" title="Report an issue or file a dispute">
                  <?= svgIcon('alert', 14) ?> Report
                </button>
                <?php endif; ?>
              <?php elseif (in_array($b['status'], ['cancelled', 'declined', 'ended_early'], true)): ?>
                <button type="button" onclick="fileComplaint(<?= $b['id'] ?>, '<?= e(addslashes($b['cat_name'])) ?>', <?= (($b['booking_model'] ?? 'legacy_hourly') === 'specific_quote') ? 'true' : 'false' ?>)" class="btn btn-sm btn-ghost history-action-btn history-report-btn" title="Report an issue or file a dispute">
                  <?= svgIcon('alert', 14) ?> Report
                </button>
              <?php endif; ?>
              <?php endif; ?>
              <?php if (in_array((string)$b['status'], ['completed', 'cancelled', 'declined', 'expired', 'ended_early'], true)):
                $useSpecificRebook = BookingPricing::specificQuoteEnabled($pdo);
                $workerBookable = ((int)($b['worker_is_active'] ?? 0) === 1)
                    && ((int)($b['worker_is_verified'] ?? 0) === 1)
                    && (((int)($b['worker_is_available'] ?? 0) === 1) || ((int)($b['worker_accepts_advance'] ?? 0) === 1));
                $rebookBase = BASE_URL . ($useSpecificRebook ? '/customer/discover.php' : '/customer/book.php');
                $rebookParams = [];
                if ($workerBookable && (int)$b['worker_id'] > 0) {
                    $rebookParams['worker_id'] = (int)$b['worker_id'];
                }
                if ((int)($b['category_id'] ?? 0) > 0) {
                    $rebookParams['category'] = (int)$b['category_id'];
                }
                $rebookUrl = $rebookBase . ($rebookParams ? '?' . http_build_query($rebookParams) : '');
              ?>
                <a href="<?= e($rebookUrl) ?>" class="btn btn-sm btn-outline history-action-btn" title="<?= $workerBookable ? 'Book ' . e($b['worker_name']) . ' again' : 'Find available workers in this category' ?>">
                  <?= svgIcon('plus', 14) ?> Book Again
                </a>
              <?php endif; ?>
            </div>

            <?php if (($b['booking_model'] ?? 'legacy_hourly') === 'legacy_hourly' && $b['status'] === 'accepted' && empty($b['travel_started_at'])): ?>
              <div class="history-inline-note">GPS tracking starts when the worker begins travel.</div>
            <?php endif; ?>

            <?php if ($b['status'] === 'reschedule_requested'): ?>
            <div class="history-proposal-box" style="width:100%;">
              <small style="color:var(--text-secondary);display:block;margin-bottom:4px;">
                <?php if (($b['reschedule_requested_by'] ?? 'worker') === 'customer'): ?>
                  You proposed the replacement time below. The worker must accept it before the appointment changes.
                <?php else: ?>
                  The worker suggested the time below. Accept to recheck availability and confirm it.
                <?php endif; ?>
                Your original appointment and agreed pricing remain effective until the replacement is accepted.
              </small>
              <?php if (!empty($b['proposal_expires_at'])): ?>
              <small style="color:var(--text-muted);display:block;margin-bottom:4px;">Respond by <?= e(date('M d, Y g:i A', strtotime($b['proposal_expires_at']))) ?> (Asia/Manila)</small>
              <?php endif; ?>
              <div style="font-size:0.78rem;font-weight:600;color:var(--color-warning);margin-bottom:6px;">Proposed: <?= date('M d, Y g:i A', strtotime($b['proposed_time'])) ?></div>
              <?php if (($b['reschedule_requested_by'] ?? 'worker') === 'customer'): ?>
                <small style="color:var(--text-secondary)">Waiting for the worker to respond.</small>
              <?php else: ?>
              <div style="display:flex;gap:6px;flex-wrap:wrap;">
                <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:inline;">
                  <input type="hidden" name="action" value="accept_reschedule"><input type="hidden" name="id" value="<?= $b['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                  <button type="submit" class="btn btn-sm btn-secondary" style="display:inline-flex;align-items:center;gap:4px;" title="Availability is rechecked when you accept.">
                    <?= svgIcon('checkmark', 14) ?> Accept (recheck availability)
                  </button>
                </form>
                <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:inline;">
                  <input type="hidden" name="action" value="reject_reschedule"><input type="hidden" name="id" value="<?= $b['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                  <button type="submit" class="btn btn-sm btn-danger" style="display:inline-flex;align-items:center;gap:4px;" data-confirm-danger="Reject the proposed time? The original request will remain on record." data-confirm-word="REJECT">
                    <?= svgIcon('x-mark', 14) ?> Reject proposal
                  </button>
                </form>
              </div>
              <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if ($b['status'] === 'accepted' && empty($b['travel_started_at']) && strtotime($b['scheduled_at']) > time()): ?>
              <details class="history-proposal-box" style="width:100%;margin-top:.65rem">
                <summary>Propose another appointment time</summary>
                <p style="font-size:.8rem;color:var(--text-secondary);margin:.5rem 0">The other party must accept. Your current confirmed appointment and agreed price remain unchanged until then. Booking has no advance-date cap.</p>
                <form method="POST" action="<?= e(BASE_URL) ?>/api/booking.php" style="display:flex;gap:.5rem;flex-wrap:wrap;align-items:end">
                  <input type="hidden" name="action" value="reschedule">
                  <input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
                  <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                  <label style="font-size:.8rem">Date
                    <input class="form-control" type="date" name="date" min="<?= e(date('Y-m-d')) ?>" required>
                  </label>
                  <label style="font-size:.8rem">Start time
                    <select class="form-control" name="slot" required>
                      <option value="">Choose a time</option>
                      <?php foreach (AppointmentValidator::preferredStartTimes($pdo) as $time): ?>
                        <option value="<?= e($time) ?>"><?= e(date('g:i A', strtotime($time))) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </label>
                  <button type="submit" class="btn btn-sm btn-secondary">Send proposal</button>
                </form>
              </details>
            <?php endif; ?>
            <?php if (($b['booking_model'] ?? 'legacy_hourly') === 'legacy_hourly') { renderBookingCancellation($pdo, $b, 'customer', (int)$user['id']); } ?>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>

<!-- Pagination -->
<?php if ($totalPages > 1): ?>
<nav class="history-pagination" aria-label="Booking history pages">
  <?php for ($i = 1; $i <= $totalPages; $i++): ?>
  <a href="?page=<?= $i ?>" class="btn btn-sm <?= $i===$page ? 'btn-primary' : 'btn-ghost' ?>" <?= $i === $page ? 'aria-current="page"' : '' ?> aria-label="Page <?= $i ?>" style="<?= $i===$page ? '' : 'border:1px solid var(--border);' ?>"><?= $i ?></a>
  <?php endfor; ?>
</nav>
<?php endif; ?>
<?php endif; ?>

<script src="<?= e(BASE_URL) ?>/assets/js/customer_phase2b.js?v=1" defer></script>
<?php include __DIR__ . '/../includes/footer.php'; ?>
