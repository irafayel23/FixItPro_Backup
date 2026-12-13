<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/customer_profile.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteReviewService.php';
requireLogin(ROLE_CUSTOMER);
// Specific-service discovery is staged separately from legacy category booking links.
$user = getCurrentUser();
$pdo  = getDB();
$customerProfile = loadCustomerProfileAddress($pdo, (int)$user['id']);
$savedDiscoveryLocation = serviceCoordinatesValid($customerProfile['default_lat'] ?? null, $customerProfile['default_lng'] ?? null)
    && isWithinBacolodBoundary($customerProfile['default_lat'], $customerProfile['default_lng'])
    ? ['lat' => (float)$customerProfile['default_lat'], 'lng' => (float)$customerProfile['default_lng']]
    : null;

// Fetch categories
$categories = $pdo->query('SELECT * FROM categories WHERE is_active=1')->fetchAll();
$dashboardCategoryIcon = static function ($icon, $name, $size) {
    $input = $icon ?: $name;
    $markup = getCategoryIconSvg($input, $size, '', $name);
    return $markup !== $input && str_starts_with($markup, '<svg') ? $markup : svgIcon('wrench', $size);
};

$scopeSql = BookingPricing::serviceScopeSql('b', 'c');
$totalSql = BookingPricing::displayTotalSql('b');
// Active booking (accepted/arrived)
$stmt = $pdo->prepare("
    SELECT b.*, {$scopeSql} AS cat_name, c.icon AS cat_icon,
           {$totalSql} AS display_total,
           EXISTS(SELECT 1 FROM booking_quotations bq WHERE bq.booking_id = b.id) AS has_quotations,
           q.estimated_duration_minutes,
           u.name AS worker_name, u.phone AS worker_phone,
           COALESCE((SELECT ROUND(AVG(r.rating), 2) FROM reviews r WHERE r.worker_id = u.id AND " . SpecificQuoteReviewService::publishedWorkerReviewSql($pdo, 'r') . "), wp.avg_rating, 0.00) AS avg_rating
    FROM bookings b
    LEFT JOIN categories c ON b.category_id = c.id
    LEFT JOIN booking_quotations q ON q.id = b.accepted_quotation_id
    JOIN users u ON b.worker_id = u.id
    JOIN worker_profiles wp ON wp.user_id = u.id
    WHERE b.customer_id = ? AND b.status IN ('accepted','arrived','in_progress')
    ORDER BY b.updated_at DESC LIMIT 1
");
$stmt->execute([$user['id']]);
$activeBooking = $stmt->fetch();

// Surface requests even when a different booking occupies the active banner.
$stmt = $pdo->prepare("
    SELECT b.id, u.name AS worker_name, {$scopeSql} AS service_name
    FROM bookings b
    JOIN users u ON u.id = b.worker_id
    LEFT JOIN categories c ON c.id = b.category_id
    WHERE b.customer_id = ? AND b.proposed_time IS NULL AND u.is_active = 1
      AND (b.status = 'arrived' OR (b.status = 'accepted'
           AND b.travel_started_at IS NOT NULL AND b.travel_started_at_ms > 0))
      AND EXISTS (
          SELECT 1 FROM booking_arrival_requests ar
          WHERE ar.booking_id = b.id AND ar.worker_id = b.worker_id AND ar.status = 'pending'
      )
    ORDER BY b.updated_at DESC, b.id DESC
");
$stmt->execute([$user['id']]);
$pendingArrivals = $stmt->fetchAll();

// Recent bookings
$stmt = $pdo->prepare("
    SELECT b.*, {$scopeSql} AS cat_name, c.icon AS cat_icon, u.name AS worker_name,
           {$totalSql} AS display_total,
           EXISTS(SELECT 1 FROM booking_quotations bq WHERE bq.booking_id = b.id) AS has_quotations,
           (SELECT COUNT(*) FROM reviews r WHERE r.booking_id = b.id" . (SpecificQuoteReviewService::schemaReady($pdo) ? " AND r.reviewer_role = 'customer'" : '') . ") AS is_reviewed
    FROM bookings b
    LEFT JOIN categories c ON b.category_id = c.id
    JOIN users u ON b.worker_id = u.id
    WHERE b.customer_id = ? AND b.status <> 'cancelled'
    ORDER BY b.created_at DESC LIMIT 5
");
$stmt->execute([$user['id']]);
$recentBookings = $stmt->fetchAll();

require_once __DIR__ . '/../includes/phase5d_maintenance.php';
$pendingActions = phase5dPendingActions($pdo, (int)$user['id'], 'customer');
$pendingQuoteQuery = $pdo->prepare("SELECT b.id, u.name AS worker_name, q.total_amount FROM bookings b JOIN booking_quotations q ON q.booking_id=b.id JOIN users u ON u.id=b.worker_id WHERE b.customer_id=? AND b.status IN ('quotation_pending','accepted') AND q.status='offered' AND q.expires_at>NOW() ORDER BY q.created_at DESC LIMIT 1");
$pendingQuoteQuery->execute([(int)$user['id']]);
$pendingQuote = $pendingQuoteQuery->fetch();
require_once __DIR__ . '/../includes/classes/WorkerSpecificServiceManagement.php';
$svcManager = new WorkerSpecificServiceManagement($pdo);
$specificCutover = BookingPricing::specificQuoteEnabled($pdo);
$catOpenServices = [];
foreach ($pdo->query("SELECT id, category_id, service_code, qualification_class, authorization_validation_status FROM service_catalog WHERE is_active=1 AND available_for_new_bookings=1")->fetchAll() as $svcRow) {
    $cid = (int)$svcRow['category_id'];
    if (!isset($catOpenServices[$cid])) $catOpenServices[$cid] = 0;
    if (!WorkerSpecificServiceManagement::isServiceRestrictedForRollout($pdo, $svcRow)) {
        $catOpenServices[$cid]++;
    }
}
$catWorkerSets = [];
if ($specificCutover && $svcManager->ready()) {
    $candRows = $pdo->query("SELECT DISTINCT ws.worker_id, ws.service_id, s.category_id, wp.service_lat, wp.service_lng
        FROM worker_specific_services ws
        JOIN service_catalog s ON s.id = ws.service_id
        JOIN worker_profiles wp ON wp.id = ws.worker_id
        JOIN users u ON u.id = wp.user_id
        WHERE ws.approval_status='approved' AND ws.is_active=1 AND s.is_active=1 AND s.available_for_new_bookings=1
          AND u.role='worker' AND u.is_active=1 AND u.is_verified=1 AND u.email_verified_at IS NOT NULL")->fetchAll();
    foreach ($candRows as $cr) {
        if (!isWithinBacolodBoundary($cr['service_lat'], $cr['service_lng'])) continue;
        if ($svcManager->eligibility((int)$cr['worker_id'], (int)$cr['service_id'], true)['eligible']) {
            $catWorkerSets[(int)$cr['category_id']][(int)$cr['worker_id']] = true;
        }
    }
}
$categoryAvailabilityLabels = [];
foreach ($categories as $cat) {
    $cid = (int)$cat['id'];
    if (($catOpenServices[$cid] ?? 0) === 0) {
        $categoryAvailabilityLabels[$cid] = 'Limited availability';
    } elseif ($specificCutover) {
        $wCount = count($catWorkerSets[$cid] ?? []);
        $categoryAvailabilityLabels[$cid] = $wCount > 0 ? ($wCount . ' available') : '0 active';
    }
}
$pageTitle = 'Home';
$extraHead = '<link rel="stylesheet" href="' . BASE_URL . '/assets/css/role_dashboards.css?v=' . filemtime(__DIR__ . '/../assets/css/role_dashboards.css') . '">'
    . '<link rel="stylesheet" href="' . BASE_URL . '/assets/css/customer_phase2a.css?v=' . filemtime(__DIR__ . '/../assets/css/customer_phase2a.css') . '">';
include __DIR__ . '/../includes/header.php';
?>

<?php $specificCutover = BookingPricing::specificQuoteEnabled($pdo); ?>
<div class="page-header phase2a-home-heading">
  <div>
    <h1>Welcome back, <?= e(explode(' ', $user['name'])[0]) ?></h1>
    <p>Your home services, one step at a time.</p>
  </div>
  <a class="btn btn-primary" href="<?= BASE_URL ?>/customer/<?= $specificCutover ? 'discover.php' : 'book.php' ?>"><?= svgIcon('plus', 16) ?> Book a Service</a>
</div>

<?php if (!empty($customerProfile['storage_ready']) && empty($customerProfile['complete'])): ?>
<div class="alert alert-warning" role="status" style="margin-bottom:1rem;">
  <strong>Finish your customer profile before booking.</strong> Add your Bacolod barangay and confirm your default address pin.
  <a href="<?= BASE_URL ?>/customer/profile.php?setup=1">Complete My Profile</a>
</div>
<?php endif; ?>

<?php if ($pendingArrivals): ?>
<section class="customer-arrival-alert" aria-labelledby="pendingArrivalHeading">
  <h2 id="pendingArrivalHeading"><?= svgIcon('alert', 20) ?> Arrival confirmation requested</h2>
  <p style="margin:0;color:var(--text-secondary);font-size:0.9rem;">Review the request and confirm only if your worker is at the service address.</p>
  <?php foreach ($pendingArrivals as $arrival): ?>
  <div class="customer-arrival-item">
    <p style="margin:0;font-size:0.9rem;color:var(--text-primary);font-weight:500;">
      Booking #<?= (int)$arrival['id'] ?> · <strong><?= e($arrival['service_name']) ?></strong> · <?= e($arrival['worker_name']) ?>
    </p>
    <a class="btn btn-primary btn-sm" href="<?= BASE_URL ?>/customer/tracking.php?id=<?= (int)$arrival['id'] ?>">Review arrival request</a>
  </div>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<div class="customer-home-grid"><div class="customer-home-main">
<?php if ($pendingQuote): ?>
<section class="card home-next-action" aria-labelledby="home-next-action">
  <div class="home-action-top"><span class="home-action-eyebrow">Needs your review</span><span class="badge badge-warning">Quotation pending</span></div>
  <div class="home-quote-main"><div><h2 id="home-next-action">Review your quotation</h2><p><?= e($pendingQuote['worker_name']) ?> · Booking #<?= (int)$pendingQuote['id'] ?></p></div>
    <div class="home-quote-actions"><a class="btn btn-ghost" href="<?= BASE_URL ?>/chat.php?booking_id=<?= (int)$pendingQuote['id'] ?>">Message</a><a class="btn btn-primary" href="<?= BASE_URL ?>/quotation_requests.php?id=<?= (int)$pendingQuote['id'] ?>">Review quote</a></div></div>
  <p class="home-quote-note">Your worker sent an itemized quotation of <strong>₱<?= BookingPricing::formatQuoteAmount($pendingQuote['total_amount']) ?></strong>. Review and accept it to confirm the visit.</p>
</section>
<?php endif; ?>
<?php if ($pendingActions): ?>
<section class="card home-pending-actions" aria-label="Pending booking decisions">
  <h2>Ready for your response</h2>
  <?php foreach ($pendingActions as $pending): ?>
  <a class="home-action-row" href="<?= BASE_URL ?>/customer/tracking.php?id=<?= (int)$pending['booking_id'] ?>">
    <span><?= e(match ($pending['kind']) { 'completion' => 'Review completion', 'cash' => 'Review cash acknowledgment', default => 'Write your review' }) ?></span>
    <span>Booking #<?= (int)$pending['booking_id'] ?> <?= svgIcon('chevron-right', 16) ?></span>
  </a>
  <?php endforeach; ?>
</section>
<?php endif; ?>
<!-- Active Booking Banner -->
<?php if ($activeBooking): ?>
<div class="customer-active-card">
  <div class="customer-active-header">
    <div style="display:flex;align-items:center;gap:8px;">
      <span class="badge badge-success" style="display:inline-flex;align-items:center;gap:4px;font-size:0.75rem;padding:3px 8px;font-weight:600;">
        <?= svgIcon('tools', 13) ?> Active Booking
      </span>
      <span style="font-size:0.8rem;color:var(--text-muted);font-weight:600;">#<?= (int)$activeBooking['id'] ?></span>
    </div>
    <span data-status="<?= $activeBooking['status'] ?>" aria-live="polite" aria-atomic="true"><?= ucwords(str_replace('_', ' ', $activeBooking['status'])) ?></span>
  </div>

  <div class="customer-active-body">
    <div class="customer-active-info">
      <div class="customer-active-icon-box">
        <?= $dashboardCategoryIcon($activeBooking['cat_icon'] ?? null, $activeBooking['cat_name'], 28) ?>
      </div>
      <div>
        <h3 style="margin:0 0 0.25rem;font-size:1.15rem;color:var(--text-primary);"><?= e($activeBooking['cat_name']) ?></h3>
        <p style="font-size:0.875rem;margin:0;color:var(--text-secondary);">
          Worker: <a href="<?= BASE_URL ?>/customer/worker_profile.php?id=<?= (int)$activeBooking['worker_id'] ?>" data-worker-profile-id="<?= (int)$activeBooking['worker_id'] ?>" data-category-id="<?= (int)$activeBooking['category_id'] ?>" style="font-weight:600; text-decoration:none; color:var(--text-primary);" onmouseover="this.style.textDecoration='underline'" onmouseout="this.style.textDecoration='none'"><?= e($activeBooking['worker_name']) ?></a>
        </p>
        <?php if (($activeBooking['booking_model'] ?? 'legacy_hourly') === 'specific_quote'): ?>
        <p style="font-size:0.825rem;margin:0.25rem 0 0;color:var(--text-muted);">
          Agreed quotation: ₱<?= BookingPricing::formatQuoteAmount(($activeBooking['display_total'] ?? 0)) ?><?= !empty($activeBooking['estimated_duration_minutes']) ? ' · ' . (int)$activeBooking['estimated_duration_minutes'] . ' min' : '' ?>
        </p>
        <?php endif; ?>
      </div>
    </div>
    <div class="customer-active-actions">
      <?php if (($activeBooking['booking_model'] ?? 'legacy_hourly') === 'specific_quote'): ?>
        <?php if ($specificCutover && ($activeBooking['status'] ?? '') === 'accepted'): ?>
        <a href="<?= BASE_URL ?>/customer/tracking.php?id=<?= (int)$activeBooking['id'] ?>" class="btn btn-primary btn-sm" style="display:inline-flex;align-items:center;gap:6px;">
          <?= svgIcon('map', 15) ?> Travel &amp; Readiness
        </a>
        <?php endif; ?>
        <a href="<?= BASE_URL ?>/quotation_requests.php?id=<?= (int)$activeBooking['id'] ?>" class="btn <?= ($specificCutover && ($activeBooking['status'] ?? '') === 'accepted') ? 'btn-ghost' : 'btn-primary' ?> btn-sm" style="display:inline-flex;align-items:center;gap:6px;<?= ($specificCutover && ($activeBooking['status'] ?? '') === 'accepted') ? 'border:1px solid var(--border);' : '' ?>">
          <?= $specificCutover ? 'View Quotation' : 'View Quotation (Read-only)' ?>
        </a>
      <?php else: ?>
      <a href="<?= BASE_URL ?>/customer/tracking.php?id=<?= $activeBooking['id'] ?>" class="btn btn-primary btn-sm" style="display:inline-flex;align-items:center;gap:6px;">
        <?= svgIcon('map', 15) ?> Track Worker
      </a>
      <?php endif; ?>
      <a href="<?= BASE_URL ?>/chat.php?booking_id=<?= $activeBooking['id'] ?>" class="btn btn-ghost btn-sm" style="display:inline-flex;align-items:center;gap:6px;border:1px solid var(--border);">
        <?= svgIcon('message', 15) ?> Message
      </a>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- Service Categories (Compact Horizontal Strip) -->
<section class="home-categories" aria-label="Service categories"><div class="home-section-heading"><h2>What needs doing?</h2><span>Choose a category to compare qualified pros</span></div>
  <div class="home-category-grid">
    <?php foreach ($categories as $cat): ?>
    <a href="<?= BASE_URL ?>/customer/<?= $specificCutover ? 'discover.php' : 'book.php' ?>?category=<?= $cat['id'] ?>" class="home-category">
      <span class="home-category-symbol"><?= $dashboardCategoryIcon($cat['icon'] ?? null, $cat['name'], 19) ?></span>
      <span><?= e($cat['name']) ?></span><?php if (!empty($categoryAvailabilityLabels[(int)$cat['id']])): ?><small><?= e($categoryAvailabilityLabels[(int)$cat['id']]) ?></small><?php endif; ?>
    </a>
    <?php endforeach; ?>
  </div>
</section>

</div><aside class="customer-home-recent">
<!-- Recent Bookings -->
<div class="card">
  <div class="flex-between mb-3">
    <div>
      <h3 style="margin:0;font-size:1.15rem;">Recent Bookings</h3>
      <p style="margin:0.25rem 0 0;color:var(--text-muted);font-size:0.85rem;">Track your recent repair and maintenance appointments.</p>
    </div>
    <a href="<?= BASE_URL ?>/customer/history.php" class="btn btn-ghost btn-sm" style="border:1px solid var(--border);">View All</a>
  </div>
  <?php if (empty($recentBookings)): ?>
  <div class="empty-state">
    <div class="empty-state-icon"><?= svgIcon('clipboard', 36) ?></div>
    <h3 class="empty-state-title">No bookings yet</h3>
    <p class="empty-state-text">Your recent service requests will appear here once booked.</p>
    <a href="<?= BASE_URL ?>/customer/<?= $specificCutover ? 'discover.php' : 'book.php' ?>" class="btn btn-primary btn-sm">Book a Service</a>
  </div>
  <?php else: ?>
  <div class="recent-bookings-list">
    <?php foreach ($recentBookings as $b): ?>
    <div class="recent-booking-row">
      <div style="display:flex;align-items:center;gap:0.85rem;min-width:0;">
        <div class="recent-booking-icon-box">
          <?= $dashboardCategoryIcon($b['cat_icon'] ?? null, $b['cat_name'], 20) ?>
        </div>
        <div style="min-width:0;">
          <div style="font-size:0.9rem;font-weight:600;color:var(--text-primary);"><?= e($b['cat_name']) ?></div>
          <div style="font-size:0.78rem;color:var(--text-muted);margin-top:2px;">
            <a href="<?= BASE_URL ?>/customer/worker_profile.php?id=<?= (int)$b['worker_id'] ?>" data-worker-profile-id="<?= (int)$b['worker_id'] ?>" data-category-id="<?= (int)$b['category_id'] ?>" style="text-decoration:none; color:inherit;" onmouseover="this.style.textDecoration='underline'" onmouseout="this.style.textDecoration='none'"><?= e($b['worker_name']) ?></a> · <?= date('M d, Y', strtotime($b['scheduled_at'])) ?>
          </div>
        </div>
      </div>
      <div style="display:flex;align-items:center;gap:0.6rem;flex-wrap:wrap;justify-content:flex-end;">
        <span data-status="<?= $b['status'] ?>"><?= ucwords(str_replace('_', ' ', $b['status'])) ?></span>
        <?php if (($b['booking_model'] ?? 'legacy_hourly') === 'specific_quote'): ?>
          <?php if (($b['booking_model'] ?? '') === 'specific_quote'): ?>
            <a href="<?= BASE_URL ?>/quotation_requests.php?id=<?= (int)$b['id'] ?>" class="btn btn-ghost btn-sm" style="font-size:0.75rem;padding:3px 8px;border:1px solid var(--border);"><?= $specificCutover ? 'View' : 'View (Read-only)' ?></a>
          <?php endif; ?>
        <?php elseif ($b['status'] === 'completed'): ?>
          <?php if (empty($b['is_reviewed'])): ?>
            <a href="<?= BASE_URL ?>/customer/reviews.php?booking_id=<?= (int)$b['id'] ?>" class="btn btn-primary btn-sm" style="font-size:0.78rem;padding:4px 10px;display:inline-flex;align-items:center;gap:4px;">
              <?= svgIcon('star', 12) ?> Rate
            </a>
          <?php else: ?>
            <span class="badge badge-success" style="font-size:0.72rem;padding:2px 6px;">Reviewed</span>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

</aside></div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
