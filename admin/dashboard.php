<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/booking_maintenance.php';
require_once __DIR__ . '/../includes/booking_cancellation_view.php';
require_once __DIR__ . '/../includes/admin_queue_counts.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteReviewService.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteAccountabilityService.php';
requireLogin(ROLE_ADMIN);
$user = getCurrentUser();
$pdo  = getDB();

$stats = $pdo->query("
    SELECT
      (SELECT COUNT(*) FROM users WHERE role='customer' AND is_active=1) AS active_customers,
      (SELECT COUNT(*) FROM users WHERE role='worker' AND is_active=1)   AS active_workers,
      (SELECT COUNT(*) FROM users WHERE is_active=1 AND role IN ('customer','worker')) AS active_users,
      (SELECT COUNT(*) FROM bookings)                    AS total_bookings,
      (SELECT COUNT(*) FROM bookings WHERE status='completed') AS completed,
      (SELECT COUNT(*) FROM bookings WHERE status IN ('pending','quotation_pending')) AS pending,
      (SELECT COUNT(*) FROM bookings WHERE status IN ('arrived','in_progress')) AS active_jobs
")->fetch();

$queueCounts = getAdminQueueCounts($pdo);
$pendingVerifications = $queueCounts['pending_verifications_workers'];
$openComplaints = $queueCounts['complaints'];
$pendingSpecificApps = $queueCounts['service_apps'];
$pendingIdentity = $queueCounts['identity'];
$pendingCredentials = $queueCounts['credentials'];
$pendingPortfolio = $queueCounts['portfolio'];
$pendingReviewReports = $queueCounts['review_reports'];
$pendingAccountDeletions = $queueCounts['account_deletions'];
$accountabilityPending = $queueCounts['accountability_pending'];
$settlementsPending = $queueCounts['settlements_pending'];
$accountabilityActionable = $accountabilityPending + $settlementsPending;
$totalTrackedQueue = $queueCounts['total_review_queue'];

$needsAttention = findBookingsNeedingAttention($pdo);
$attentionMeta = [];
if ($needsAttention) {
    $attentionIds = array_map(static fn(array $row): int => (int)$row['id'], $needsAttention);
    $placeholders = implode(',', array_fill(0, count($attentionIds), '?'));
    $hasCancellationSchema = BookingCancellation::installed($pdo);
    $caseSelect = $hasCancellationSchema
        ? ', (SELECT cc.id FROM booking_cancellation_cases cc WHERE cc.active_booking_id = b.id LIMIT 1) AS active_case_id'
        : ', NULL AS active_case_id';
    $metaStmt = $pdo->prepare("
        SELECT b.id, b.status, b.travel_started_at, b.travel_started_at_ms, b.arrival_verified_at, b.cancellation_policy_version{$caseSelect}
        FROM bookings b
        WHERE b.id IN ($placeholders)
    ");
    $metaStmt->execute($attentionIds);
    foreach ($metaStmt->fetchAll(PDO::FETCH_ASSOC) as $metaRow) {
        $attentionMeta[(int)$metaRow['id']] = $metaRow;
    }
}


    // Six complete calendar-month buckets, including the current month.
$trend = $pdo->query("
    SELECT DATE_FORMAT(created_at,'%Y-%m') AS mo, COUNT(*) AS cnt
        FROM bookings
        WHERE created_at >= DATE_SUB(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 5 MONTH)
      AND created_at < DATE_ADD(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 1 MONTH)
    GROUP BY mo ORDER BY mo
")->fetchAll();
$trendByMonth = array_column($trend, 'cnt', 'mo');
$trendLabels = [];
$trendCounts = [];
for ($monthOffset = 5; $monthOffset >= 0; $monthOffset--) {
  $month = date('Y-m', strtotime('-' . $monthOffset . ' months', strtotime(date('Y-m-01'))));
  $trendLabels[] = date('M Y', strtotime($month . '-01'));
  $trendCounts[] = (int)($trendByMonth[$month] ?? 0);
}

// Top workers (active, verified, with at least 1 completed job, ordered by performance)
$topWorkers = $pdo->query("
    SELECT 
        u.id,
        u.name,
        job_stats.total_jobs,
        COALESCE(rev_stats.avg_rating, 0) AS avg_rating
    FROM users u
    JOIN worker_profiles wp ON wp.user_id = u.id
    JOIN (
        SELECT 
            worker_id,
            COUNT(*) AS total_jobs
        FROM bookings
        WHERE status = 'completed'
        GROUP BY worker_id
    ) job_stats ON job_stats.worker_id = u.id
    LEFT JOIN (
        SELECT 
            worker_id,
            ROUND(AVG(rating), 2) AS avg_rating
        FROM reviews
        WHERE " . SpecificQuoteReviewService::publishedWorkerReviewSql($pdo) . "
        GROUP BY worker_id
    ) rev_stats ON rev_stats.worker_id = u.id
    WHERE u.role = 'worker' AND u.is_active = 1 AND u.is_verified = 1 AND job_stats.total_jobs > 0
    ORDER BY avg_rating DESC, job_stats.total_jobs DESC, u.id ASC
    LIMIT 5
")->fetchAll();

// Popular services (legacy categories + accepted specific-quote catalog services)
$popularServices = $pdo->query("
    SELECT svc.name, MAX(svc.icon) AS icon, COUNT(*) AS cnt
    FROM (
        SELECT c.name, c.icon
        FROM bookings b
        JOIN categories c ON b.category_id = c.id
        WHERE b.status = 'completed' AND b.booking_model = 'legacy_hourly'
        UNION ALL
        SELECT bqs.service_name_snapshot AS name, sc_cat.icon AS icon
        FROM bookings b
        JOIN booking_quotation_services bqs ON bqs.quotation_id = b.accepted_quotation_id
        LEFT JOIN service_catalog sc ON sc.id = bqs.service_id
        LEFT JOIN categories sc_cat ON sc_cat.id = sc.category_id
        WHERE b.status = 'completed' AND b.booking_model = 'specific_quote'
    ) svc
    GROUP BY svc.name
    ORDER BY cnt DESC, svc.name ASC
    LIMIT 6
")->fetchAll();

// Recent bookings
$scopeSql = BookingPricing::serviceScopeSql('b', 'c');
$recentBookings = $pdo->query("
    SELECT b.id, b.status, b.created_at,
           cu.name AS customer, wu.name AS worker, {$scopeSql} AS service, c.icon
    FROM bookings b
    JOIN users cu ON b.customer_id=cu.id
    JOIN users wu ON b.worker_id=wu.id
    LEFT JOIN categories c ON b.category_id=c.id
    ORDER BY b.created_at DESC LIMIT 8
")->fetchAll();
$recentAdminActions = $pdo->query("
  SELECT a.action, a.target_type, a.target_id, a.reason, a.created_at, u.name AS admin_name
  FROM admin_audit_log a
  JOIN users u ON u.id=a.admin_id
  ORDER BY a.created_at DESC LIMIT 6
")->fetchAll();

$pageTitle = 'Admin Dashboard';
$shellModule = BASE_URL . '/assets/js/shell_pages/admin_dashboard.js?v=' . filemtime(__DIR__ . '/../assets/js/shell_pages/admin_dashboard.js');
include __DIR__ . '/../includes/header.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/role_dashboards.css?v=<?= filemtime(__DIR__ . '/../assets/css/role_dashboards.css') ?>">

<div class="page-header role-admin-heading">
  <div><h1>Overview</h1><p>Review decisions and monitor active bookings.</p></div>
  <span style="font-size:0.875rem;color:var(--text-muted)">Last updated: <?= date('M d, Y g:i A') ?></span>
</div>

<nav class="role-dashboard-jumps" aria-label="Administrator dashboard sections">
  <a href="#needs-attention-title">Booking exceptions <span class="tabular-nums"><?= count($needsAttention) ?></span></a>
  <a href="<?= BASE_URL ?>/admin/verifications.php?status=pending">Worker verification <span class="tabular-nums"><?= (int)$pendingIdentity + (int)$pendingCredentials ?></span></a>
  <a href="<?= BASE_URL ?>/admin/complaints.php?status=unresolved">Complaints <span class="tabular-nums"><?= (int)$openComplaints ?></span></a>
  <a href="<?= BASE_URL ?>/admin/accountability.php">Accountability <span class="tabular-nums"><?= (int)$accountabilityActionable ?></span></a>
  <a href="#admin-recent-bookings">Recent bookings</a>
</nav>

<?php $errorFlash = getFlash('error'); if ($errorFlash): ?><div class="alert alert-danger alert-persistent" role="alert"><?= e($errorFlash) ?></div><?php endif; ?>
<?php $successFlash = getFlash('success'); if ($successFlash): ?><div class="alert alert-success" role="status"><?= e($successFlash) ?></div><?php endif; ?>

<section class="card admin-review-workspace" aria-labelledby="admin-review-title">
  <div class="flex-between mb-2"><h2 id="admin-review-title">Priority action queue</h2><span class="badge badge-neutral tabular-nums"><?= (int)$totalTrackedQueue ?> tracked items</span></div>
  <div class="admin-review-links">
    <a href="<?= BASE_URL ?>/admin/verifications.php?type=verification&amp;status=pending"><?= svgIcon('shield', 18) ?> Identity verification <strong class="tabular-nums"><?= (int)$pendingIdentity ?></strong></a>
    <a href="<?= BASE_URL ?>/admin/verifications.php?type=certification&amp;status=pending"><?= svgIcon('document', 18) ?> Credentials <strong class="tabular-nums"><?= (int)$pendingCredentials ?></strong></a>
    <a href="<?= BASE_URL ?>/admin/verifications.php?specific_services=1"><?= svgIcon('checkmark', 18) ?> Service qualifications <strong class="tabular-nums"><?= (int)$pendingSpecificApps ?></strong></a>
    <a href="<?= BASE_URL ?>/admin/complaints.php?status=unresolved"><?= svgIcon('siren', 18) ?> Complaints <strong class="tabular-nums"><?= (int)$openComplaints ?></strong></a>
    <a href="<?= BASE_URL ?>/admin/accountability.php"><?= svgIcon('alert', 18) ?> Accountability review <strong class="tabular-nums"><?= (int)$accountabilityActionable ?></strong></a>
    <a href="<?= BASE_URL ?>/admin/reports.php?type=cancellation&amp;attention=1"><?= svgIcon('alert', 18) ?> Cancellation decisions <strong class="tabular-nums"><?= (int)$queueCounts['cancellations_pending'] ?></strong></a>
    <a href="<?= BASE_URL ?>/admin/reports.php?type=completion&amp;attention=1"><?= svgIcon('clipboard', 18) ?> Completion disputes <strong class="tabular-nums"><?= (int)$queueCounts['completion_pending'] ?></strong></a>
    <a href="<?= BASE_URL ?>/admin/account_deletion_requests.php"><?= svgIcon('users', 18) ?> Account requests <strong class="tabular-nums"><?= (int)$pendingAccountDeletions ?></strong></a>
    <a href="<?= BASE_URL ?>/admin/complaints.php?tab=reports"><?= svgIcon('star', 18) ?> Review moderation <strong class="tabular-nums"><?= (int)$pendingReviewReports ?></strong></a>
    <a href="<?= BASE_URL ?>/admin/portfolio.php?status=pending"><?= svgIcon('image', 18) ?> Portfolio moderation <strong class="tabular-nums"><?= (int)$pendingPortfolio ?></strong></a>
  </div>
</section>
<!-- Supported operational summaries -->
<div class="kpi-grid" style="grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 1rem; margin-bottom: 1.5rem;">

  <!-- 1. Completed services -->
  <a class="kpi-card" href="<?= BASE_URL ?>/admin/bookings.php?status=completed" style="text-decoration:none;color:inherit">
    <div class="kpi-info">
      <span class="kpi-label">Completed Services</span>
      <span class="kpi-value"><?= number_format($stats['completed']) ?></span>
    </div>
    <div class="kpi-icon yellow"><?= svgIcon('checkmark', 28) ?></div>
  </a>

  <!-- 2. Total Bookings (with active/pending sub-badge) -->
  <a class="kpi-card" href="<?= BASE_URL ?>/admin/bookings.php" style="text-decoration:none;color:inherit">
    <div class="kpi-info">
      <span class="kpi-label">Total Bookings</span>
      <span class="kpi-value"><?= number_format($stats['total_bookings']) ?></span>
      <span class="kpi-change" style="color:var(--text-muted);font-weight:600;">
        <?= $stats['active_jobs'] ?> active · <?= $stats['pending'] ?> pending
      </span>
    </div>
    <div class="kpi-icon blue"><?= svgIcon('clipboard', 28) ?></div>
  </a>

  <!-- 3. Workers awaiting verification -->
  <div class="kpi-card" style="<?= $pendingVerifications > 0 ? 'border:1px solid rgba(239,68,68,0.4);background:rgba(239,68,68,0.03);' : '' ?>">
    <div class="kpi-info">
      <span class="kpi-label <?= $pendingVerifications > 0 ? 'admin-status-danger' : '' ?>" style="<?= $pendingVerifications > 0 ? 'font-weight:700;' : '' ?>">Pending Worker Verifications</span>
      <span class="kpi-value <?= $pendingVerifications > 0 ? 'admin-status-danger' : '' ?>"><?= number_format($pendingVerifications) ?></span>
      <span class="kpi-change">Open identity or credential submissions</span>
    </div>
    <div class="kpi-icon <?= $pendingVerifications > 0 ? 'purple' : 'blue' ?>"><?= svgIcon('siren', 28) ?></div>
  </div>

  <!-- 4. Active Workers / Users -->
  <a class="kpi-card" href="<?= BASE_URL ?>/admin/users.php?status=active" style="text-decoration:none;color:inherit">
    <div class="kpi-info">
      <span class="kpi-label">Active Workers</span>
      <span class="kpi-value"><?= number_format($stats['active_workers']) ?></span>
      <span class="kpi-change" style="color:var(--text-muted);font-weight:600;">
        <?= $stats['active_workers'] ?> Workers · <?= $stats['active_customers'] ?> Customers
      </span>
    </div>
    <div class="kpi-icon green"><?= svgIcon('users', 28) ?></div>
  </a>

</div>

<section class="card mb-3 role-admin-attention" aria-labelledby="needs-attention-title">
  <div class="flex-between mb-2">
    <h2 id="needs-attention-title" style="font-size:1.25rem;margin:0">Booking exceptions <span class="badge <?= $needsAttention ? 'badge-danger' : 'badge-neutral' ?>"><?= count($needsAttention) ?></span></h2>
    <a href="<?= BASE_URL ?>/admin/bookings.php" class="btn btn-ghost btn-sm">Booking oversight</a>
  </div>
  <?php if (!$needsAttention): ?>
    <p style="margin:0;color:var(--text-muted)">No stalled arrivals or long-running jobs need attention.</p>
  <?php else: ?>
    <div class="table-wrapper">
      <table>
        <thead><tr><th>Booking</th><th>Reason</th><th>Service</th><th>Customer</th><th>Worker</th><th>Scheduled</th><th>Action</th></tr></thead>
        <tbody>
          <?php foreach ($needsAttention as $booking): ?>
          <tr>
            <td><a href="<?= BASE_URL ?>/admin/bookings.php?q=<?= (int)$booking['id'] ?>">#<?= (int)$booking['id'] ?></a></td>
            <td><?php
              $reasonMap = [
                'accepted_no_arrival'     => 'Accepted · no arrival recorded · over 2 hours late',
                'pending_arrival_requests' => 'Manual arrival request pending · over 2 hours unresolved',
                'stalled_arrived_bookings' => 'Arrival verified · service not started · over 2 hours',
                'in_progress_over_8h'     => 'In progress · over 8 hours',
              ];
              $reasons = [];
              foreach ($reasonMap as $key => $label) {
                  if ((int)$booking[$key] > 0) $reasons[] = $label;
              }
              echo e(implode(' / ', $reasons));
            ?></td>
            <td><?= e($booking['service_name']) ?></td>
            <td><?= e($booking['customer_name']) ?></td>
            <td><?= e($booking['worker_name']) ?></td>
            <td><?= e(date('M d, Y g:i A', strtotime($booking['scheduled_at']))) ?></td>
            <td>
              <?php if ($booking['pending_arrival_requests'] || $booking['stalled_arrived_bookings']): ?>
              <a href="<?= BASE_URL ?>/admin/bookings.php?q=<?= (int)$booking['id'] ?>" class="btn btn-ghost btn-sm">Review booking</a>
              <small style="display:block">Contact the <?= $booking['pending_arrival_requests'] ? 'customer to review the arrival request' : 'worker to check why service has not started' ?>.</small>
              <?php elseif ($booking['status'] === 'accepted'): ?>
                <?php
                  $bMeta = $attentionMeta[(int)$booking['id']] ?? $booking;
                  $activeCaseId = (int)($bMeta['active_case_id'] ?? 0);
                  $afterTravel = BookingCancellation::afterTravel($bMeta);
                ?>
                <?php if ($activeCaseId > 0): ?>
                  <a href="<?= BASE_URL ?>/admin/complaints.php?tab=cancellations&amp;case=<?= $activeCaseId ?>" class="btn btn-ghost btn-sm">Review case #<?= $activeCaseId ?></a>
                <?php elseif ($afterTravel): ?>
                  <a href="<?= BASE_URL ?>/admin/bookings.php?q=<?= (int)$booking['id'] ?>" class="btn btn-ghost btn-sm">Review booking</a>
                  <small style="display:block">Travel already started; resolve via participant cancellation case or booking history.</small>
                <?php else: ?>
                  <?php renderAdminCancelBookingDialog($booking, 'Cancel booking', '/admin/dashboard.php', 'adminDashCancelModal'); ?>
                <?php endif; ?>
              <?php else: ?>
              <form method="POST" action="<?= BASE_URL ?>/api/booking.php" enctype="multipart/form-data" style="display:grid;gap:.35rem;min-width:150px">
                <input type="hidden" name="action" value="complete">
                <input type="hidden" name="id" value="<?= (int)$booking['id'] ?>">
                <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                <input type="file" name="proof_image" accept="image/jpeg,image/png,image/webp" required aria-label="Completed work photo for booking #<?= (int)$booking['id'] ?>">
                <button type="submit" class="btn btn-sm btn-primary">Complete with proof</button>
              </form>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<!-- Charts Row -->
<details class="role-dashboard-details role-admin-trends" id="adminTrends">
  <summary>Booking trends and service mix <span>Six-month activity</span></summary>
<div class="admin-charts-row">
  <div class="chart-card">
    <h3>Bookings by Month · <?= e($trendLabels[0]) ?> to <?= e($trendLabels[count($trendLabels)-1]) ?></h3>
    <div class="chart-wrap">
      <canvas id="trendChart" aria-label="Monthly bookings trend chart"></canvas>
      <p class="chart-fallback" data-chart-fallback hidden role="status">
        Chart preview is unavailable right now. Monthly booking counts and recent activity remain available below.
      </p>
    </div>
  </div>
  <div class="chart-card">
    <h3>Completed Services · All Time</h3>
    <div class="chart-wrap">
      <canvas id="serviceChart" aria-label="Completed services breakdown chart"></canvas>
      <p class="chart-fallback" data-chart-fallback hidden role="status">
        Chart preview is unavailable right now. Completed service totals remain available in the dashboard cards.
      </p>
    </div>
  </div>
</div>
</details>

<!-- Top Workers + Recent Bookings -->
<div class="admin-summary-row">
  <div class="card admin-top-workers">
    <h3 style="margin-bottom:1rem;display:flex;align-items:center;gap:6px;"><?= svgIcon('trophy', 20) ?> Top Workers</h3>
    <div class="admin-top-workers-list" style="display:flex;flex-direction:column;gap:.875rem">
      <?php if (empty($topWorkers)): ?>
      <p style="font-size:0.875rem;color:var(--text-muted);margin:0.5rem 0;">No completed jobs recorded yet.</p>
      <?php else: ?>
      <?php foreach ($topWorkers as $i => $w): ?>
      <div style="display:flex;align-items:center;gap:.875rem">
        <div style="width:26px;height:26px;border-radius:50%;background:var(--color-primary);display:flex;align-items:center;justify-content:center;font-size:.75rem;font-weight:700;color:#fff"><?= $i+1 ?></div>
        <div style="flex:1">
          <div style="font-size:.875rem;font-weight:600"><?= e($w['name']) ?></div>
          <div style="font-size:.75rem;color:var(--text-muted)"><?= number_format($w['total_jobs']) ?> completed jobs</div>
        </div>
        <div style="font-size:0.875rem;color:var(--color-warning);font-weight:600;display:inline-flex;align-items:center;gap:2px;"><?= svgIcon('star', 14) ?> <?= number_format($w['avg_rating'],1) ?></div>
      </div>
      <?php endforeach; ?>
      <?php endif; ?>
    </div>
    <a href="<?= BASE_URL ?>/admin/users.php?role=worker" class="btn btn-ghost btn-sm btn-full mt-3">View All Workers</a>
  </div>

  <div class="table-wrapper" id="admin-recent-bookings">
    <div class="table-header">
      <h3>Recent Bookings</h3>
      <a href="<?= BASE_URL ?>/admin/bookings.php" class="btn btn-ghost btn-sm">View All</a>
    </div>
    <table>
      <thead><tr><th>#</th><th>Service</th><th>Customer</th><th>Worker</th><th>Status</th><th>Date</th></tr></thead>
      <tbody>
        <?php foreach ($recentBookings as $b): ?>
        <tr>
          <td style="color:var(--text-muted);font-size:.875rem;font-variant-numeric:tabular-nums">#<?= $b['id'] ?></td>
          <td><span style="display:inline-flex;align-items:center;gap:4px;"><?= getCategoryIconSvg($b['icon'] ?? $b['service'], 16) ?> <?= e($b['service']) ?></span></td>
          <td style="font-size:.875rem"><?= e($b['customer']) ?></td>
          <td style="font-size:.875rem"><?= e($b['worker']) ?></td>
          <td><span data-status="<?= $b['status'] ?>"><?= ucwords(str_replace('_', ' ', $b['status'])) ?></span></td>
          <td style="font-size:0.875rem;color:var(--text-muted)"><?= date('M d', strtotime($b['created_at'])) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php if (count($recentBookings) > 3): ?>
      <button type="button" class="btn btn-ghost btn-sm admin-recent-expand" id="adminRecentExpand" aria-expanded="false">
        Show <?= count($recentBookings) - 3 ?> more bookings
      </button>
    <?php endif; ?>
  </div>
</div>

<details class="role-dashboard-details role-admin-audit">
  <summary>System audit log <span><?= count($recentAdminActions) ?> recent events</span></summary>
<div class="table-wrapper">
  <div class="table-header">
    <h3 style="display:flex;align-items:center;gap:.4rem;">
      <?= svgIcon('shield', 18) ?> System Audit Log
    </h3>
    <span style="font-size:0.875rem;color:var(--text-muted)">Latest recorded operational events</span>
  </div>
  <?php if (!$recentAdminActions): ?>
  <p style="padding:1.5rem;color:var(--text-muted);text-align:center;">No audit events recorded yet.</p>
  <?php else: ?>
  <table>
    <thead><tr><th>Event</th><th>Target Entity</th><th>Administrator</th><th>Operational Summary / Notes</th><th>Timestamp</th></tr></thead>
    <tbody>
      <?php foreach ($recentAdminActions as $action): 
        $details = getAuditActionDetails($action['action']);
      ?>
      <tr>
        <td>
          <span class="badge <?= $details['badge'] ?>" style="font-size:.75rem;font-weight:600;">
            <?= e($details['label']) ?>
          </span>
        </td>
        <td>
          <strong><?= e(ucfirst($action['target_type'])) ?></strong>
          <span style="color:var(--text-muted);font-size:.875rem;font-variant-numeric:tabular-nums">#<?= (int)$action['target_id'] ?></span>
        </td>
        <td style="font-size:.875rem;"><?= e($action['admin_name']) ?></td>
        <td style="font-size:0.875rem;color:var(--text-secondary);max-width:320px;line-height:1.4;">
          <?= e(formatAuditReason($action['reason'])) ?>
        </td>
        <td style="font-size:0.875rem;color:var(--text-muted);white-space:nowrap;"><?= e(date('M d, Y H:i', strtotime($action['created_at']))) ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
</details>

<script type="application/json" id="adminChartData"><?= json_encode(["trendLabels" => $trendLabels, "trendCounts" => $trendCounts, "serviceLabels" => array_map(static fn($s) => $s["name"], $popularServices), "serviceCounts" => array_column($popularServices, "cnt")], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
