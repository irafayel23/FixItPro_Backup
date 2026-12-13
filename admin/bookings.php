<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/booking_errors.php';
require_once __DIR__ . '/../includes/booking_cancellation_view.php';
require_once __DIR__ . '/../includes/payment_acknowledgment_view.php';
require_once __DIR__ . '/../includes/classes/AppointmentValidator.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteTravelService.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteReviewService.php';
require_once __DIR__ . '/../includes/work_day_view.php';
requireLogin(ROLE_ADMIN);
$pdo = getDB();
$cancellationInstalled = BookingCancellation::installed($pdo);
$completionSchemaInstalled = SpecificQuoteTravelService::completionSchemaReady($pdo);
$completionSelect = $completionSchemaInstalled
    ? ', completion_auth.completion_status AS completion_status,
       completion_auth.customer_completion_dispute_reason AS completion_dispute_reason,
       completion_auth.worker_completion_evidence AS completion_evidence'
    : ', NULL AS completion_status, NULL AS completion_dispute_reason, NULL AS completion_evidence';
$completionJoin = $completionSchemaInstalled
    ? " LEFT JOIN booking_travel_authorizations completion_auth
        ON completion_auth.id=(SELECT id FROM booking_travel_authorizations
            WHERE booking_id=b.id ORDER BY id DESC LIMIT 1)"
    : '';
$reviewPriority = $completionSchemaInstalled
    ? "CASE WHEN b.requires_admin_review=1 OR completion_auth.completion_status='disputed' THEN 0 ELSE 1 END, "
    : 'CASE WHEN b.requires_admin_review=1 THEN 0 ELSE 1 END, ';
$policyAcknowledgmentsInstalled = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_policy_acknowledgments'")->fetchColumn() === 1;

$statusFilter = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';
$allowedPaymentFilters = ['', 'confirmed', 'pending_customer', 'not_received', 'disputed', 'unrecorded'];
$paymentFilter = (is_string($_GET['payment_status'] ?? null) && in_array($_GET['payment_status'], $allowedPaymentFilters, true)) ? $_GET['payment_status'] : '';
$paymentInstalled = PaymentAcknowledgmentService::installed($pdo);
$paymentSummary = PaymentAcknowledgmentService::getAdminPaymentSummary($pdo);
$search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$page = max(1,(int)($_GET['page']??1));
$limit = min(10, ITEMS_PER_PAGE); $offset = ($page-1)*$limit;

// Old bookmarked or stale forms must not process billing approvals.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'confirm_overtime_price') {
    verifyCsrf();
    http_response_code(410);
    exit('Overtime billing approval is no longer available.');
}

$where = '1=1'; $params = [];
$selectedBooking = filter_var($_GET['booking_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
if ($selectedBooking) {
    $where .= ' AND b.id=?';
    $params[] = $selectedBooking;
}
if ($statusFilter) {
    $where .= ' AND b.status=?';
    $params[] = $statusFilter;
}
if ($paymentInstalled && $paymentFilter !== '') {
    if ($paymentFilter === 'unrecorded') {
        $where .= " AND b.status = 'completed' AND pa.id IS NULL";
    } else {
        $where .= ' AND pa.status=?';
        $params[] = $paymentFilter;
    }
}
if ($search) {
    $where .= ' AND (cu.name LIKE ? OR wu.name LIKE ? OR CAST(b.id AS CHAR) = ?)';
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = $search;
}

$paymentJoin = $paymentInstalled
    ? ' LEFT JOIN booking_payment_acknowledgments pa ON pa.booking_id=b.id LEFT JOIN complaints pc ON pc.id=pa.complaint_id '
    : ' ';
$paymentSelect = $paymentInstalled
    ? ', pa.id AS payment_id, pa.status AS payment_status, pa.reported_amount, pa.confirmed_amount, pa.worker_note AS payment_note, pa.version AS payment_version, pa.worker_submitted_at, pa.customer_responded_at, pa.complaint_id AS payment_complaint_id, pc.status AS payment_complaint_status'
    : '';
$cancellationSelect = $cancellationInstalled
    ? ', (SELECT cc.id FROM booking_cancellation_cases cc WHERE cc.active_booking_id = b.id LIMIT 1) AS active_cancellation_case_id'
    : ', NULL AS active_cancellation_case_id';

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM bookings b JOIN users cu ON b.customer_id=cu.id JOIN users wu ON b.worker_id=wu.id{$paymentJoin}WHERE $where");
$countStmt->execute($params);
$totalCount = (int)$countStmt->fetchColumn();
$totalPages = ceil($totalCount/$limit);

$stmt = $pdo->prepare("
    SELECT b.*, " . BookingPricing::serviceScopeSql('b', 'c') . " AS service, c.icon,
           " . BookingPricing::displayTotalSql('b') . " AS display_total,
           EXISTS(SELECT 1 FROM booking_quotations bq WHERE bq.booking_id = b.id) AS has_quotations,
           q.estimated_duration_minutes,
           cu.name AS customer, wu.name AS worker, b.hourly_rate_snapshot AS hourly_rate,
           (SELECT c2.id FROM complaints c2 WHERE c2.booking_id=b.id ORDER BY FIELD(c2.status,'open','under_review','upheld','resolved','not_upheld','dismissed'), c2.id DESC LIMIT 1) AS linked_complaint_id{$completionSelect}{$paymentSelect}{$cancellationSelect}
    FROM bookings b
    LEFT JOIN categories c ON b.category_id=c.id
    LEFT JOIN booking_quotations q ON q.id=b.accepted_quotation_id
    JOIN users cu ON b.customer_id=cu.id
    JOIN users wu ON b.worker_id=wu.id
    LEFT JOIN worker_profiles wp ON wp.user_id=b.worker_id{$completionJoin}{$paymentJoin}WHERE $where ORDER BY {$reviewPriority}b.created_at DESC LIMIT $limit OFFSET $offset
");
$stmt->execute($params);
$bookings = $stmt->fetchAll();

$completionOutcomesByBooking = [];
if ($completionSchemaInstalled && $bookings) {
    $reviewBookingIds = [];
    foreach ($bookings as $bookingRow) {
        if (($bookingRow['completion_status'] ?? '') === 'disputed' || !empty($bookingRow['requires_admin_review'])) {
            $reviewBookingIds[] = (int)$bookingRow['id'];
        }
    }
    if ($reviewBookingIds) {
        $marks = implode(',', array_fill(0, count($reviewBookingIds), '?'));
        $quantityOutcomeFields = SpecificQuoteTravelService::partialQuantitySchemaReady($pdo)
            ? 'rs.completion_actual_quantity,rs.completion_completed_scope,rs.completion_incomplete_scope,rs.completion_fixed_labor_adjustment'
            : 'NULL AS completion_actual_quantity,NULL AS completion_completed_scope,NULL AS completion_incomplete_scope,NULL AS completion_fixed_labor_adjustment';
        $outcomeStmt = $pdo->prepare("SELECT rs.booking_id,rs.service_name_snapshot,rs.progress_status,rs.progress_notes,
                rs.quantity AS requested_quantity,rs.quantity_unit AS requested_unit,
                qs.quantity AS approved_quantity,qs.quantity_unit AS approved_unit,{$quantityOutcomeFields}
            FROM booking_requested_services rs
            JOIN bookings outcome_booking ON outcome_booking.id=rs.booking_id
            LEFT JOIN booking_quotation_services qs ON qs.booking_id=rs.booking_id
                AND qs.quotation_id=outcome_booking.accepted_quotation_id AND qs.service_id=rs.service_id
            WHERE rs.booking_id IN ($marks) AND rs.progress_status NOT IN ('cancelled','staged')
            ORDER BY rs.booking_id,rs.service_id");
        $outcomeStmt->execute($reviewBookingIds);
        foreach ($outcomeStmt->fetchAll(PDO::FETCH_ASSOC) as $outcome) {
            $completionOutcomesByBooking[(int)$outcome['booking_id']][] = $outcome;
        }
    }
}

$policyCustomerReceipts = [];
$policyWorkerReceipts = [];
if ($bookings && $policyAcknowledgmentsInstalled) {
    $policyBookingIds = array_map(static fn($row) => (int)$row['id'], $bookings);
    $policyWorkerIds = array_values(array_unique(array_map(static fn($row) => (int)$row['worker_id'], $bookings)));
    $bookingMarks = implode(',', array_fill(0, count($policyBookingIds), '?'));
    $workerMarks = implode(',', array_fill(0, count($policyWorkerIds), '?'));
    $receiptStmt = $pdo->prepare("SELECT booking_id,user_id,actor_role,policy_version,accepted_at
        FROM booking_policy_acknowledgments
        WHERE (actor_role='customer' AND booking_id IN ($bookingMarks))
           OR (actor_role='worker' AND user_id IN ($workerMarks))");
    $receiptStmt->execute(array_merge($policyBookingIds, $policyWorkerIds));
    foreach ($receiptStmt->fetchAll(PDO::FETCH_ASSOC) as $receipt) {
        if ($receipt['actor_role'] === 'customer') {
            $policyCustomerReceipts[(int)$receipt['booking_id']][(string)$receipt['policy_version']] = (string)$receipt['accepted_at'];
        } else {
            $policyWorkerReceipts[(int)$receipt['user_id']][(string)$receipt['policy_version']] = (string)$receipt['accepted_at'];
        }
    }
}
$formatPolicyReceipt = static function (?string $value): string {
    if ($value === null || $value === '') return 'Not recorded';
    return (new DateTimeImmutable($value, new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('Asia/Manila'))->format('M j, Y g:i A') . ' Asia/Manila';
};

$bookingHistoryById = [];
$projectDays = [];
$publishedReviews = [];
if ($bookings) {
    $bookingIds = array_map(static fn($row) => (int)$row['id'], $bookings);
    $marks = implode(',', array_fill(0, count($bookingIds), '?'));
    if (BookingWorkDays::ready($pdo)) {
        $daysQuery = $pdo->prepare("SELECT d.* FROM booking_work_days d
            JOIN bookings b ON b.id=d.booking_id AND d.quotation_id <=> b.accepted_quotation_id
            WHERE d.booking_id IN ($marks) ORDER BY d.scheduled_at");
        $daysQuery->execute($bookingIds);
        foreach ($daysQuery as $day) {
            $projectDays[$day['booking_id']][] = $day;
        }
    }
    if (SpecificQuoteReviewService::schemaReady($pdo)) {
        $reviewQuery = $pdo->prepare("SELECT booking_id, reviewer_role, rating, comment FROM reviews
            WHERE booking_id IN ($marks) AND is_published=1 AND is_hidden=0 ORDER BY reviewer_role");
        $reviewQuery->execute($bookingIds);
        foreach ($reviewQuery as $review) {
            $publishedReviews[$review['booking_id']][] = $review;
        }
    }
    $historyStmt = $pdo->prepare("SELECT booking_id, from_status, to_status, actor_role, reason, created_at
        FROM booking_status_history WHERE booking_id IN ($marks) ORDER BY id ASC");
    $historyStmt->execute($bookingIds);
    foreach ($historyStmt->fetchAll(PDO::FETCH_ASSOC) as $history) {
        $bookingHistoryById[(int)$history['booking_id']][] = $history;
    }
}

$schedulePreferencesByBooking = [];
if ($bookings && AppointmentValidator::schedulingPreferencesEnabled($pdo)) {
    $bookingIds = array_map(static fn($row) => (int)$row['id'], $bookings);
    $marks = implode(',', array_fill(0, count($bookingIds), '?'));
    $scheduleStmt = $pdo->prepare("SELECT * FROM booking_scheduling_preferences WHERE booking_id IN ($marks)");
    $scheduleStmt->execute($bookingIds);
    foreach ($scheduleStmt->fetchAll(PDO::FETCH_ASSOC) as $preference) {
        $schedulePreferencesByBooking[(int)$preference['booking_id']] = $preference;
    }
}

$paymentEventsByBooking = [];
if ($paymentInstalled && $bookings) {
    $bIds = array_map(static fn($row) => (int)$row['id'], $bookings);
    $ph = implode(',', array_fill(0, count($bIds), '?'));
    $evStmt = $pdo->prepare("SELECT booking_id, actor_role, event_type, new_status, new_amount, record_version, note, created_at FROM booking_payment_events WHERE booking_id IN ($ph) ORDER BY id DESC");
    $evStmt->execute($bIds);
    foreach ($evStmt->fetchAll(PDO::FETCH_ASSOC) as $ev) {
        $paymentEventsByBooking[(int)$ev['booking_id']][] = $ev;
    }
}

$pageTitle = 'Bookings';
include __DIR__ . '/../includes/header.php';
?>

<?php require_once __DIR__.'/../includes/classes/QuotationRequestService.php';if(QuotationRequestService::enabled($pdo)): ?><p><a class="btn btn-ghost btn-sm" style="border:1px solid var(--border);" href="<?= e(BASE_URL) ?>/quotation_requests.php">Specific-service requests and quotations</a></p><?php endif ?>
<div class="page-header">
  <div><h1>Booking Monitor</h1><p>Track platform bookings, cash payment acknowledgments, and active disputes.</p></div>
</div>

<?php $errorFlash = getFlash('error'); if ($errorFlash): ?><div class="alert alert-danger alert-persistent" role="alert"><?= e($errorFlash) ?></div><?php endif; ?>
<?php $successFlash = getFlash('success'); if ($successFlash): ?><div class="alert alert-success" role="status"><?= e($successFlash) ?></div><?php endif; ?>

<?php if ($paymentInstalled): ?>
<div class="admin-payment-summary-strip" aria-label="Worker cash payment acknowledgment summary">
  <a href="?payment_status=confirmed&status=completed" class="admin-payment-stat" style="text-decoration:none;<?= $paymentFilter==='confirmed' ? 'border-color:var(--color-primary);' : '' ?>">
    <span class="admin-payment-stat-label">Mutually Acknowledged Cash</span>
    <span class="admin-payment-stat-value">₱<?= number_format($paymentSummary['confirmed_total'], 2) ?></span>
    <span class="admin-payment-stat-sub"><?= (int)$paymentSummary['confirmed_count'] ?> confirmed cash payments (paid directly to workers)</span>
  </a>
  <a href="?payment_status=pending_customer&status=completed" class="admin-payment-stat" style="text-decoration:none;<?= $paymentFilter==='pending_customer' ? 'border-color:var(--color-primary);' : '' ?>">
    <span class="admin-payment-stat-label">Pending Customer Ack</span>
    <span class="admin-payment-stat-value">₱<?= number_format($paymentSummary['pending_total'], 2) ?></span>
    <span class="admin-payment-stat-sub"><?= (int)$paymentSummary['pending_count'] ?> reported, awaiting customer response</span>
  </a>
  <a href="?payment_status=not_received&status=completed" class="admin-payment-stat" style="text-decoration:none;<?= $paymentFilter==='not_received' ? 'border-color:var(--color-primary);' : '' ?>">
    <span class="admin-payment-stat-label">Marked Not Received</span>
    <span class="admin-payment-stat-value"><?= (int)$paymentSummary['not_received_count'] ?></span>
    <span class="admin-payment-stat-sub">completed jobs without cash collected yet</span>
  </a>
  <a href="?payment_status=disputed&status=completed" class="admin-payment-stat" style="text-decoration:none;<?= $paymentFilter==='disputed' ? 'border-color:var(--color-primary);' : '' ?>">
    <span class="admin-payment-stat-label">Disputed Cash Records</span>
    <span class="admin-payment-stat-value"><?= (int)$paymentSummary['disputed_count'] ?></span>
    <span class="admin-payment-stat-sub">reviewed via existing Complaints queue</span>
  </a>
</div>
<?php endif; ?>

<!-- Status Pills -->
<div class="admin-status-filterbar" aria-label="Booking status filters">
  <?php foreach (['','pending','quotation_pending','accepted','reschedule_requested','arrived','in_progress','overdue','completed','cancelled','expired','declined','ended_early','unavailable_conflict'] as $s): ?>
  <a href="?<?= e(http_build_query(['status' => $s, 'payment_status' => $paymentFilter, 'q' => $search])) ?>" class="btn btn-sm <?= $statusFilter===$s?'btn-primary':'btn-ghost' ?>">
    <?= $s ? ucwords(str_replace('_', ' ', $s)) : 'All' ?>
  </a>
  <?php endforeach; ?>
</div>
<div class="admin-booking-searchbar"><form method="GET" class="admin-filterbar">
    <input type="hidden" name="status" value="<?= e($statusFilter) ?>">
    <?php if ($paymentInstalled): ?>
    <label class="sr-only" for="admin-booking-payment-status">Filter by cash payment status</label>
    <select id="admin-booking-payment-status" name="payment_status" class="form-control" style="max-width:205px">
      <option value="" <?= $paymentFilter===''?'selected':'' ?>>All payment states</option>
      <option value="confirmed" <?= $paymentFilter==='confirmed'?'selected':'' ?>>Mutually Acknowledged</option>
      <option value="pending_customer" <?= $paymentFilter==='pending_customer'?'selected':'' ?>>Awaiting Customer</option>
      <option value="not_received" <?= $paymentFilter==='not_received'?'selected':'' ?>>Not Yet Received</option>
      <option value="disputed" <?= $paymentFilter==='disputed'?'selected':'' ?>>Disputed</option>
      <option value="unrecorded" <?= $paymentFilter==='unrecorded'?'selected':'' ?>>Not Recorded (Completed)</option>
    </select>
    <?php endif; ?>
    <label class="sr-only" for="admin-booking-search">Search customer or worker</label>
    <input id="admin-booking-search" type="text" name="q" class="form-control" style="max-width:220px" placeholder="Search customer/worker…" value="<?= e($search) ?>">
    <button type="submit" class="btn btn-primary btn-sm">Go</button>
  </form>
</div>

<div class="table-wrapper admin-booking-table">
  <div class="table-header">
    <h3>Bookings <span class="badge badge-neutral"><?= $totalCount ?></span></h3>
  </div>
  <table>
    <thead>
      <tr>
        <th>#</th>
        <th>Service</th>
        <th>Participants</th>
        <th>Scheduled</th>
        <th>Status</th>
        <th>Terms &amp; cash</th>
        <th>Actions</th>
      </tr>
    </thead>
    <tbody>
      <?php if (empty($bookings)): ?>
      <tr>
        <td colspan="7" style="text-align:center;padding:2rem;color:var(--text-muted)">No bookings found matching criteria.</td>
      </tr>
      <?php endif; ?>
      <?php foreach ($bookings as $b): 
        $rawDuration = null;
        if ($b['started_at'] && $b['completed_at']) {
            $rawDuration = round((strtotime($b['completed_at']) - strtotime($b['started_at'])) / 3600, 2);
        }
      ?>
      <tr id="booking-<?= (int)$b['id'] ?>">
        <td style="color:var(--text-muted);font-size:.875rem;font-variant-numeric:tabular-nums">#<?= $b['id'] ?></td>
        <td><span style="display:inline-flex;align-items:center;gap:6px;"><?= getCategoryIconSvg($b['icon'] ?? $b['service'], 16) ?> <?= e($b['service']) ?></span></td>
        <td class="admin-booking-participants"><div><small>Customer</small> <a href="<?= BASE_URL ?>/admin/users.php?q=<?= urlencode((string)$b['customer']) ?>"><?= e($b['customer']) ?></a></div><div><small>Worker</small> <a href="<?= BASE_URL ?>/admin/users.php?q=<?= urlencode((string)$b['worker']) ?>"><?= e($b['worker']) ?></a></div></td>
        <td style="font-size:0.875rem"><?= date('M d, Y g:i A', strtotime($b['scheduled_at'])) ?></td>
        <td>
          <span data-status="<?= $b['status'] ?>"><?= ucwords(str_replace('_', ' ', $b['status'])) ?></span>
          <?php if (!empty($b['requires_admin_review']) || ($b['completion_status'] ?? '') === 'disputed'): ?>
            <div><span class="badge badge-warning" title="A disputed completion or booking scope requires administrator review"><?= ($b['completion_status'] ?? '') === 'disputed' ? 'Completion dispute' : 'Scope review required' ?></span></div>
          <?php endif; ?>

        </td>
        <td class="admin-booking-terms" style="font-size:0.875rem"><div>
          <?php if (($b['booking_model'] ?? 'legacy_hourly') === 'specific_quote'): ?>
            <?php if (!empty($b['estimated_duration_minutes'])): ?><small>Quoted: <?= (int)$b['estimated_duration_minutes'] ?> min</small><br><?php endif; ?>
            <small class="badge badge-neutral" style="font-size:0.65rem;">Specific Quote</small>
          <?php else: ?>
            <?php if ($b['estimated_duration_hours'] !== null): ?><small>Estimated: <?= (int)$b['estimated_duration_hours'] ?> hrs</small><br><?php endif; ?>
            <?php if ($b['actual_duration_hours'] !== null): ?><small>Actual: <?= number_format((float)$b['actual_duration_hours'], 2) ?> hrs</small><br><?php endif; ?>
          <?php endif; ?>
        </div><div class="payment-money">
          <?php if (($b['booking_model'] ?? 'legacy_hourly') === 'specific_quote'): ?>
            <?php if ((float)($b['display_total'] ?? 0) > 0): ?>
              <?= $b['accepted_quotation_id'] !== null ? 'Agreed ' : 'Quoted ' ?>₱<?= BookingPricing::formatQuoteAmount($b['display_total']) ?>
            <?php else: ?>
              —
            <?php endif; ?>
          <?php else: ?>
            <?= $b['estimated_labor_cost'] !== null ? 'Est. ₱' . number_format((float)$b['estimated_labor_cost'], 2) : '—' ?>
          <?php endif; ?>
        </div><div class="admin-booking-cash">
          <?php if (!$paymentInstalled || $b['status'] !== 'completed'): ?>
            <span style="color:var(--text-muted);">—</span>
          <?php else: ?>
            <div style="display:flex;flex-direction:column;gap:.25rem;align-items:flex-start;">
              <?= paymentStatusBadge($b['payment_status'] ?? null) ?>
              <?php if (!empty($b['payment_id'])): ?>
                <?php if ($b['payment_status'] === 'confirmed' && $b['confirmed_amount'] !== null): ?>
                  <strong class="payment-money">Confirmed: ₱<?= number_format((float)$b['confirmed_amount'], 2) ?></strong>
                  <span style="color:var(--text-muted);">Customer confirmed <?= e(date('M d, g:i A', strtotime((string)$b['customer_responded_at']))) ?></span>
                <?php elseif ($b['reported_amount'] !== null): ?>
                  <strong class="payment-money">Reported: ₱<?= number_format((float)$b['reported_amount'], 2) ?></strong>
                  <span style="color:var(--text-muted);">Worker submitted <?= e(date('M d, g:i A', strtotime((string)$b['worker_submitted_at']))) ?> (v<?= (int)$b['payment_version'] ?>)</span>
                <?php else: ?>
                  <span style="color:var(--text-muted);">Marked unpaid <?= e(date('M d, g:i A', strtotime((string)$b['worker_submitted_at']))) ?></span>
                <?php endif; ?>
                <?php if (!empty($b['payment_note'])): ?>
                  <span style="color:var(--text-secondary);" title="<?= e((string)$b['payment_note']) ?>">Note: <?= e(mb_strimwidth((string)$b['payment_note'], 0, 50, '…')) ?></span>
                <?php endif; ?>
                <?php if ($b['payment_status'] === 'disputed' && !empty($b['payment_complaint_id'])): ?>
                  <a href="<?= BASE_URL ?>/admin/complaints.php?tab=complaints&amp;edit=<?= (int)$b['payment_complaint_id'] ?>" style="font-weight:600;">
                    Dispute #<?= (int)$b['payment_complaint_id'] ?> (<?= e(ucwords(str_replace('_', ' ', (string)($b['payment_complaint_status'] ?? 'open')))) ?>)
                  </a>
                <?php endif; ?>
                <?php $bEvents = $paymentEventsByBooking[(int)$b['id']] ?? []; if (count($bEvents) > 1): ?>
                  <details style="margin-top:2px;">
                    <summary style="cursor:pointer;color:var(--text-muted);">Audit trail (<?= count($bEvents) ?>)</summary>
                    <ul style="margin:4px 0 0 14px;padding:0;">
                      <?php foreach ($bEvents as $ev): ?>
                        <li>v<?= (int)$ev['record_version'] ?> · <?= e(str_replace('_', ' ', (string)$ev['event_type'])) ?><?= $ev['new_amount'] !== null ? ' · ₱' . number_format((float)$ev['new_amount'], 2) : '' ?></li>
                      <?php endforeach; ?>
                    </ul>
                  </details>
                <?php endif; ?>
              <?php else: ?>
                <span style="color:var(--text-muted);">Awaiting worker record</span>
              <?php endif; ?>
            </div>
          <?php endif; ?>
        </div></td>
        <?php
          $returnQuery = http_build_query(array_filter([
            'status' => $statusFilter,
            'payment_status' => $paymentFilter,
            'q' => $search,
            'page' => $page > 1 ? $page : null,
          ], static fn($val) => $val !== null && $val !== ''));
          $bookingsReturnTo = '/admin/bookings.php' . ($returnQuery !== '' ? '?' . $returnQuery : '');
          $activeCaseId = (int)($b['active_cancellation_case_id'] ?? 0);
          $isOverdueAccepted = $b['status'] === 'accepted'
              && !BookingCancellation::afterTravel($b)
              && strtotime((string)$b['scheduled_at']) <= time() - 7200;
        ?>
        <td>
          <details class="admin-booking-detail" <?= $selectedBooking?'open':'' ?>><summary>Details</summary>
            <dl>
              <dt>Booking</dt><dd>#<?= (int)$b['id'] ?> · <?= e(ucwords(str_replace('_',' ',(string)$b['status']))) ?></dd>
              <dt>Address</dt><dd><?= e((string)($b['address'] ?? 'Not recorded')) ?></dd>
              <dt>Services</dt><dd><?= e((string)$b['service']) ?></dd>
              <?php if (!empty($projectDays[$b['id']])): ?>
              <dt>Project visits</dt>
              <dd><?php showWorkDays($projectDays[$b['id']], $b['accepted_quotation_id'] ? 'Agreed schedule' : 'Requested schedule', in_array($b['status'], ['cancelled','ended_early'], true)); ?></dd>
              <?php else: ?>
              <dt>Scheduled</dt><dd><?= e(date('M j, Y g:i A', strtotime((string)$b['scheduled_at']))) ?></dd>
              <?php endif; ?>
              <?php if (!empty($b['completion_status'])): ?>
              <dt>Work confirmation</dt><dd><?= e(ucfirst(str_replace('_', ' ', $b['completion_status']))) ?></dd>
              <?php endif; ?>
              <?php foreach ($publishedReviews[$b['id']] ?? [] as $evaluation): ?>
              <dt><?= e(ucfirst($evaluation['reviewer_role'])) ?> evaluation</dt>
              <dd><?= (int)$evaluation['rating'] ?>/5 <?= e((string)$evaluation['comment']) ?></dd>
              <?php endforeach; ?>
              <?php if ($b['status'] === 'reschedule_requested' && !empty($b['proposed_time'])): ?>
              <?php $proposalInitiator = (string)($b['reschedule_requested_by'] ?? 'worker'); ?>
              <dt>Replacement appointment</dt>
              <dd><?= e(date('M j, Y g:i A', strtotime((string)$b['proposed_time']))) ?> · Proposed by <?= e(ucfirst($proposalInitiator)) ?>; awaiting the other party</dd>
              <?php endif; ?>
              <?php if (!empty($schedulePreferencesByBooking[(int)$b['id']])): $schedulePreference = $schedulePreferencesByBooking[(int)$b['id']]; ?>
              <dt>Customer schedule preference</dt>
              <dd>
                <?php if (!empty($projectDays[$b['id']])): ?>
                  Multi-day project
                <?php elseif ($schedulePreference['scheduling_mode'] === 'urgent'): ?>
                  Urgent (same day)
                <?php elseif ($schedulePreference['scheduling_mode'] === 'specific'): ?>
                  Specific: <?= e((string)($schedulePreference['requested_at'] ?? 'Not recorded')) ?>
                <?php elseif ($schedulePreference['scheduling_mode'] === 'preferred_period'): ?>
                  Preferred: <?= e((string)($schedulePreference['preferred_date'] ?? 'Not set')) ?> · <?= e(ucfirst((string)($schedulePreference['preferred_period'] ?? 'anytime'))) ?>
                <?php else: ?>
                  Next available
                <?php endif; ?>
                · Selected: <?= e((string)$schedulePreference['selected_suggestion_at']) ?>
              </dd>
              <?php endif; ?>
              <?php foreach (['travel_started_at'=>'Travel started','arrival_verified_at'=>'Arrival verified','started_at'=>'Work started','completed_at'=>'Completed','cancelled_at'=>'Cancelled'] as $field=>$label): if (!empty($b[$field])): ?>
              <dt><?= e($label) ?></dt><dd><?= e(date('M j, Y g:i A', strtotime((string)$b[$field]))) ?></dd>
              <?php endif; endforeach; ?>
              <?php if (!empty($b['cancellation_reason'])): ?><dt>Cancellation reason</dt><dd><?= e($b['cancellation_reason']) ?></dd><?php endif; ?>
              <dt>Cancellation policy</dt>
              <dd>
                <?php if (!empty($b['cancellation_policy_version'])): $policyVersion = (string)$b['cancellation_policy_version']; ?>
                  <a href="<?= e(BASE_URL) ?>/terms.php?policy_version=<?= rawurlencode($policyVersion) ?>" target="_blank" rel="noopener">Version <?= e($policyVersion) ?> (full policy)</a><br>
                  <?php if ($policyAcknowledgmentsInstalled): ?>
                    Customer agreement: <?= e($formatPolicyReceipt($policyCustomerReceipts[(int)$b['id']][$policyVersion] ?? null)) ?><br>
                    Worker policy acknowledgment: <?= e($formatPolicyReceipt($policyWorkerReceipts[(int)$b['worker_id']][$policyVersion] ?? null)) ?>
                  <?php else: ?>
                    Acknowledgment records are unavailable in this database.
                  <?php endif; ?>
                <?php else: ?>
                  No cancellation policy version is recorded for this booking.
                <?php endif; ?>
              </dd>
              <?php if (($b['completion_status'] ?? '') === 'disputed' || !empty($b['requires_admin_review'])): ?>
              <dt>Completion review</dt>
              <dd>
                <?php if (($b['completion_status'] ?? '') === 'disputed'): ?>
                  <p><strong>Customer dispute:</strong> <?= e((string)($b['completion_dispute_reason'] ?? 'No reason recorded.')) ?></p>
                  <?php if (!empty($b['completion_evidence'])): ?>
                  <figure style="margin:.5rem 0;display:grid;gap:.4rem;justify-items:start;">
                    <img src="<?= e(BASE_URL) ?>/api/serve_document.php?type=proof&amp;id=<?= (int)$b['id'] ?>" alt="Worker completion proof photo for booking #<?= (int)$b['id'] ?>" loading="lazy" style="display:block;width:min(100%,28rem);max-height:20rem;object-fit:contain;object-position:left center;border:1px solid var(--border);border-radius:8px;background:var(--bg-secondary);">
                    <figcaption><a href="<?= e(BASE_URL) ?>/api/serve_document.php?type=proof&amp;id=<?= (int)$b['id'] ?>" target="_blank" rel="noopener">Open proof photo</a></figcaption>
                  </figure>
                  <?php endif; ?>
                  <?php $completionOutcomes = $completionOutcomesByBooking[(int)$b['id']] ?? []; ?>
                  <?php if ($completionOutcomes): ?>
                  <strong>Itemized outcomes</strong>
                  <ul style="margin:.35rem 0;padding-left:1.25rem;">
                    <?php foreach ($completionOutcomes as $outcome): ?>
                    <li style="margin-bottom:.4rem;">
                      <strong><?= e((string)$outcome['service_name_snapshot']) ?></strong> —
                      <?= e(match ((string)$outcome['progress_status']) {
                          'completed' => 'Completed',
                          'not_completed' => 'Not completed',
                          'in_progress' => 'In progress',
                          default => ucwords(str_replace('_', ' ', (string)$outcome['progress_status'])),
                      }) ?>
                      <?php if (!empty($outcome['progress_notes'])): ?><div>Worker note: <?= e((string)$outcome['progress_notes']) ?></div><?php endif; ?>
                      <?php if ($outcome['completion_actual_quantity'] !== null): ?>
                      <div>Reported quantity: <?= e((string)$outcome['completion_actual_quantity']) ?> <?= e((string)($outcome['approved_unit'] ?? $outcome['requested_unit'])) ?> of <?= e((string)($outcome['approved_quantity'] ?? $outcome['requested_quantity'])) ?>.</div>
                      <?php endif; ?>
                      <?php if (!empty($outcome['completion_completed_scope'])): ?><div>Completed scope: <?= e((string)$outcome['completion_completed_scope']) ?></div><?php endif; ?>
                      <?php if (!empty($outcome['completion_incomplete_scope'])): ?><div>Incomplete scope: <?= e((string)$outcome['completion_incomplete_scope']) ?></div><?php endif; ?>
                      <?php if ($outcome['completion_fixed_labor_adjustment'] !== null): ?><div>Worker-proposed fixed labor settlement: ₱<?= number_format((float)$outcome['completion_fixed_labor_adjustment'], 2) ?></div><?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                  </ul>
                  <?php else: ?>
                  <p>No itemized service outcomes were recorded.</p>
                  <?php endif; ?>
                  <?php if (!empty($b['requires_admin_review'])): ?>
                  <form method="POST" action="<?= e(BASE_URL) ?>/api/booking.php" style="display:grid;gap:.5rem;margin-top:.75rem;max-width:28rem;">
                    <input type="hidden" name="action" value="resolve_completion_dispute">
                    <input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
                    <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                    <input type="hidden" name="redirect_to" value="<?= e($bookingsReturnTo) ?>">
                    <label>Administrator review rationale<textarea class="form-control" name="resolution_reason" minlength="10" maxlength="1000" required rows="3"></textarea></label>
                    <button type="submit" class="btn btn-primary btn-sm">Record completion review</button>
                  </form>
                  <?php else: ?>
                  <p>Administrator review was recorded; the customer dispute remains on record.</p>
                  <?php endif; ?>
                <?php else: ?>
                  <p>This booking is flagged for administrator scope review; no disputed completion report is recorded.</p>
                <?php endif; ?>
              </dd>
              <?php endif; ?>
              <?php if (!empty($bookingHistoryById[(int)$b['id']])): ?>
              <dt>Booking history</dt>
              <dd><ol style="margin:.25rem 0 0;padding-left:1.25rem">
                <?php foreach ($bookingHistoryById[(int)$b['id']] as $history): ?>
                <li style="margin-bottom:.35rem;overflow-wrap:anywhere">
                  <strong><?= e(ucwords(str_replace('_', ' ', (string)$history['from_status']))) ?> → <?= e(ucwords(str_replace('_', ' ', (string)$history['to_status']))) ?></strong>
                  · <?= e(ucfirst((string)$history['actor_role'])) ?> · <?= e(date('M j, Y g:i A', strtotime((string)$history['created_at']))) ?>
                  <?php if ((string)$history['reason'] !== ''): ?><div><?= e((string)$history['reason']) ?></div><?php endif; ?>
                </li>
                <?php endforeach; ?>
              </ol></dd>
              <?php endif; ?>
              <?php if (!empty($b['active_cancellation_case_id'])): ?><dt>Cancellation case</dt><dd><a href="<?= BASE_URL ?>/admin/complaints.php?tab=cancellations&amp;case=<?= (int)$b['active_cancellation_case_id'] ?>">Review case #<?= (int)$b['active_cancellation_case_id'] ?></a></dd><?php endif; ?>
              <?php if ($paymentInstalled && $b['status']==='completed'): ?><dt>Cash record</dt><dd><?= e(ucwords(str_replace('_',' ',(string)($b['payment_status'] ?? 'not recorded')))) ?></dd><?php endif; ?>
            </dl>
          </details>
          <?php
            $linkedComplaintId = (int)($b['payment_complaint_id'] ?? $b['linked_complaint_id'] ?? 0);
            $isNonTerminal = in_array((string)$b['status'], ['pending', 'quotation_pending', 'accepted', 'arrived', 'in_progress'], true);
            $hasActionRendered = false;
          ?>
          <div style="display:flex;flex-direction:column;align-items:flex-start;gap:.4rem;">
          <?php if ($linkedComplaintId > 0): $hasActionRendered = true; ?>
            <a href="<?= BASE_URL ?>/admin/complaints.php?tab=complaints&amp;edit=<?= $linkedComplaintId ?>" class="btn btn-outline btn-sm">View Complaint #<?= $linkedComplaintId ?></a>
          <?php endif; ?>
          <?php if (($b['booking_model'] ?? 'legacy_hourly') === 'specific_quote'): $hasActionRendered = true; ?>
            <a href="<?= e(BASE_URL) ?>/quotation_requests.php?id=<?= (int)$b['id'] ?>" class="btn btn-ghost btn-sm"><?= BookingPricing::specificQuoteEnabled($pdo) ? 'View quotation' : 'View quotation (Read-only)' ?></a>
            <?php if (in_array($b['status'], ['accepted', 'arrived', 'in_progress'], true) && !empty($b['travel_started_at'])): ?>
              <details style="margin-top:.25rem;">
                <summary class="btn btn-outline-danger btn-sm">Assisted safety withdrawal</summary>
                <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;margin-top:.5rem;min-width:min(18rem,80vw);">
                  <input type="hidden" name="action" value="emergency_withdraw">
                  <input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
                  <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                  <input type="hidden" name="redirect_to" value="/admin/bookings.php?q=<?= (int)$b['id'] ?>">
                  <label>Reason and participant contact details<textarea class="form-control" name="reason" required minlength="10" maxlength="1000" rows="3"></textarea></label>
                  <button type="submit" class="btn btn-danger btn-sm" data-confirm="Record assisted safety withdrawal for Booking #<?= (int)$b['id'] ?>?">Record assisted withdrawal</button>
                </form>
              </details>
            <?php elseif ($isNonTerminal): ?>
              <?php renderAdminCancelBookingDialog($b, 'Admin Cancel Booking', $bookingsReturnTo, 'adminBookingsCancelModal'); ?>
            <?php endif; ?>
          <?php elseif ($activeCaseId > 0): $hasActionRendered = true; ?>
            <a href="<?= BASE_URL ?>/admin/complaints.php?tab=cancellations&amp;case=<?= $activeCaseId ?>" class="btn btn-ghost btn-sm">Review case #<?= $activeCaseId ?></a>
          <?php elseif ($b['status'] === 'overdue' || $isOverdueAccepted): $hasActionRendered = true; ?>
            <?php renderAdminCancelBookingDialog($b, $b['status'] === 'overdue' ? 'Close booking' : 'Cancel booking', $bookingsReturnTo, 'adminBookingsCancelModal'); ?>
          <?php elseif ($isNonTerminal): $hasActionRendered = true; ?>
            <?php renderAdminCancelBookingDialog($b, 'Admin Cancel Booking', $bookingsReturnTo, 'adminBookingsCancelModal'); ?>
          <?php endif; ?>
          <?php if (!$hasActionRendered): ?>
            <span style="color:var(--text-muted);font-size:0.875rem">—</span>
          <?php endif; ?>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php if ($totalPages > 1): ?>
<div style="display:flex;gap:.5rem;justify-content:center;margin-top:1.5rem">
  <?php for ($i=1;$i<=$totalPages;$i++): ?>
  <a href="?<?= e(http_build_query(['page' => $i, 'status' => $statusFilter, 'payment_status' => $paymentFilter, 'q' => $search])) ?>"
     class="btn btn-sm <?= $i===$page?'btn-primary':'btn-ghost' ?>"><?= $i ?></a>
  <?php endfor; ?>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
