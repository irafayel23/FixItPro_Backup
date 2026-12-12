<?php
require_once __DIR__ . '/includes/book_helpers.php';

if (!$confirmedBooking) {
    redirect('/customer/discover.php');
}
if (($confirmedBooking['booking_model'] ?? '') === 'specific_quote') {
    redirect('/quotation_requests.php?id=' . (int)$confirmedBooking['id']);
}

$pageTitle = 'Book a Service';
$bookingDraft = $bookingDraft ?? [];
$bookingErrorField = $bookingErrorField ?? '';
$bookingOutcomeUnknown = $bookingOutcomeUnknown ?? false;
$draftHasPin = serviceCoordinatesValid($bookingDraft['lat'] ?? null, $bookingDraft['lng'] ?? null)
    && isWithinBacolodBoundary($bookingDraft['lat'], $bookingDraft['lng']);
$draftSchedule = explode(' ', $bookingDraft['scheduled_at'] ?? '', 2);
$draftDate = preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $draftSchedule[0]) ? $draftSchedule[0] : date('Y-m-d');
$draftSlot = substr($draftSchedule[1] ?? '', 0, 5);
$durationChoices = range(1, 8);
$draftDuration = $bookingDraft['duration_hours'] ?? '2';
if (!in_array($draftDuration, array_map('strval', $durationChoices), true)) $draftDuration = '2';
include __DIR__ . '/../includes/header.php';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/booking.css?v=<?= filemtime(__DIR__ . '/../assets/css/booking.css') ?>">
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/worker_profile_modal.css?v=<?= filemtime(__DIR__ . '/../assets/css/worker_profile_modal.css') ?>">

<?php if ($confirmedBooking): ?>
<div class="booking-page-container" style="padding-top:1.5rem;">
  <div class="booking-confirmed-card">
    <div class="confirmed-icon-circle">
      <?= svgIcon('checkmark', 36) ?>
    </div>
    <span class="badge badge-warning" style="font-size:0.8rem;padding:4px 10px;text-transform:uppercase;letter-spacing:0.5px;margin-bottom:0.75rem;display:inline-block;">
      <?= e(($confirmedBooking['status'] ?? 'pending') === 'pending' ? 'Pending worker response' : 'See current status in Booking History') ?>
    </span>
    <h1 style="font-size:1.75rem;margin-bottom:0.5rem;color:var(--text-primary);">Booking request received</h1>
    <p style="color:var(--text-muted);font-size:0.95rem;max-width:520px;margin:0 auto 1.5rem;">
      Your request for <strong><?= e($confirmedBooking['category_name'] ?: 'Home Repair') ?></strong> has been sent to <strong><?= e($confirmedBooking['worker_name']) ?></strong>.
    </p>

    <!-- Reference Code & Schedule Pill -->
    <div style="background:var(--bg-secondary);border:1px solid var(--border);border-radius:var(--radius-md);padding:0.85rem 1.25rem;display:inline-flex;align-items:center;gap:1.5rem;margin-bottom:2rem;flex-wrap:wrap;justify-content:center;">
      <div>
        <div style="font-size:0.72rem;color:var(--text-muted);text-transform:uppercase;font-weight:700;">Booking Reference</div>
        <div style="font-size:1.25rem;font-weight:700;color:var(--color-primary);font-family:monospace;">#FIX-<?= str_pad($confirmedBooking['id'], 5, '0', STR_PAD_LEFT) ?></div>
      </div>
      <div style="border-left:1px solid var(--border);padding-left:1.5rem;">
        <div style="font-size:0.72rem;color:var(--text-muted);text-transform:uppercase;font-weight:700;">Scheduled Appointment</div>
        <div style="font-size:0.95rem;font-weight:600;color:var(--text-primary);">
          <?= date('M d, Y \a\t g:i A', strtotime($confirmedBooking['scheduled_at'])) ?>
        </div>
      </div>
    </div>

    <!-- Booking Details Breakdown -->
    <div style="text-align:left;background:var(--bg-secondary);border:1px solid var(--border);border-radius:var(--radius-md);padding:1.5rem;margin-bottom:2rem;">
      <h3 style="font-size:1.05rem;margin-bottom:1rem;padding-bottom:0.5rem;border-bottom:1px solid var(--border);">Appointment Summary</h3>
      
      <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(200px, 1fr));gap:1rem;margin-bottom:1rem;">
        <div>
          <div style="font-size:0.75rem;color:var(--text-muted);text-transform:uppercase;font-weight:600;">Assigned Worker</div>
          <div style="font-weight:600;color:var(--text-primary);display:flex;align-items:center;gap:6px;margin-top:2px;">
            <?= e($confirmedBooking['worker_name']) ?>
            <?php if (!empty($confirmedBooking['worker_is_verified'])): ?>
              <span class="badge badge-success" style="font-size:0.65rem;padding:1px 5px;">Verified</span>
            <?php endif; ?>
          </div>
          <?php if (!empty($confirmedBooking['worker_phone'])): ?>
            <div style="font-size:0.8rem;color:var(--text-muted);">Phone: <?= e($confirmedBooking['worker_phone']) ?></div>
          <?php endif; ?>
        </div>

        <div>
          <div style="font-size:0.75rem;color:var(--text-muted);text-transform:uppercase;font-weight:600;">Service Category</div>
          <div style="font-weight:600;color:var(--text-primary);margin-top:2px;"><?= e($confirmedBooking['category_name'] ?: 'Home Repair') ?></div>
        </div>

        <div>
          <div style="font-size:0.75rem;color:var(--text-muted);text-transform:uppercase;font-weight:600;">Pricing &amp; Labor</div>
          <?php if ($confirmedBooking['estimated_duration_hours'] !== null): ?>
          <div>Agreed hourly rate: ₱<?= number_format((float)$confirmedBooking['hourly_rate_snapshot'], 2) ?> / hr</div>
          <div>Estimated duration: <?= (int)$confirmedBooking['estimated_duration_hours'] ?> hours</div>
          <div>Minimum billing: <?= (float)$confirmedBooking['minimum_billable_hours_snapshot'] ?> hours (₱<?= number_format((float)$confirmedBooking['hourly_rate_snapshot'] * (float)$confirmedBooking['minimum_billable_hours_snapshot'], 2) ?>)</div>
          <div class="tabular-nums" style="font-weight:700;color:var(--color-success);font-size:1.05rem;margin-top:2px;">Total Est: ₱<?= number_format((float)$confirmedBooking['estimated_labor_cost'], 2) ?></div>
          <?php else: ?><div>Historical booking — original estimate unavailable.</div><?php endif; ?>
          <div style="font-size:0.75rem;color:var(--text-muted);">Cash upon completion</div>
        </div>
      </div>

      <div style="margin-bottom:1rem;">
        <div style="font-size:0.75rem;color:var(--text-muted);text-transform:uppercase;font-weight:600;">Service Address</div>
        <div style="color:var(--text-primary);margin-top:2px;"><?= e($confirmedBooking['address']) ?></div>
      </div>

      <div style="margin-bottom:1rem;">
        <div style="font-size:0.75rem;color:var(--text-muted);text-transform:uppercase;font-weight:600;">Job Description / Notes</div>
        <div style="color:var(--text-secondary);margin-top:2px;white-space:pre-wrap;font-style:italic;background:var(--bg-card);padding:0.75rem;border-radius:var(--radius-sm);border:1px solid var(--border);"><?= e($confirmedBooking['notes'] ?? '') ?></div>
      </div>

      <?php if (!empty($confirmedBooking['job_photo'])): ?>
      <div>
        <div style="font-size:0.75rem;color:var(--text-muted);text-transform:uppercase;font-weight:600;margin-bottom:6px;">Attached Job Photo</div>
        <a href="<?= e(BASE_URL . '/api/serve_document.php?type=job&id=' . (int)$confirmedBooking['id']) ?>" target="_blank" rel="noopener" title="Click to view full photo">
          <img src="<?= e(BASE_URL . '/api/serve_document.php?type=job&id=' . (int)$confirmedBooking['id']) ?>" alt="Job photo" style="max-height:160px;border-radius:var(--radius-sm);border:1px solid var(--border);object-fit:cover;">
        </a>
      </div>
      <?php endif; ?>
    </div>

    <?php if (($confirmedBooking['status'] ?? 'pending') === 'pending'): ?>
    <!-- Next Steps Timeline -->
    <div class="next-steps-timeline">
      <div style="font-weight:700;font-size:0.95rem;color:var(--text-primary);margin-bottom:0.5rem;">What Happens Next:</div>
      <div class="timeline-item">
        <span class="timeline-step-num">1</span>
        <div>
          <strong style="color:var(--text-primary);">Request pending:</strong>
          <span style="color:var(--text-muted);font-size:0.85rem;"> The worker will review your request. Your appointment is not confirmed until they accept. You don’t need to pay now.</span>
        </div>
      </div>
      <div class="timeline-item">
        <span class="timeline-step-num">2</span>
        <div>
          <strong style="color:var(--text-primary);">Acceptance / Reschedule:</strong>
          <span style="color:var(--text-muted);font-size:0.85rem;"> The worker can accept, decline or suggest a different time. Check Booking History for a response or expiry.</span>
        </div>
      </div>
      <div class="timeline-item">
        <span class="timeline-step-num">3</span>
        <div>
          <strong style="color:var(--text-primary);">Onsite Service:</strong>
          <span style="color:var(--text-muted);font-size:0.85rem;"> If the worker accepts, follow the booking for travel and arrival updates.</span>
        </div>
      </div>
      <div class="timeline-item">
        <span class="timeline-step-num">4</span>
        <div>
          <strong style="color:var(--text-primary);">Cash Payment:</strong>
          <span style="color:var(--text-muted);font-size:0.85rem;"> Arrange payment directly with the worker in cash after the work is complete.</span>
        </div>
      </div>
    </div>

    <?php endif; ?>
    <!-- Action CTAs -->
    <div style="display:flex;justify-content:center;gap:1rem;flex-wrap:wrap;">
      <a href="<?= BASE_URL ?>/customer/history.php" class="btn btn-primary btn-lg" style="display:inline-flex;align-items:center;gap:8px;">
        <?= svgIcon('clipboard', 18) ?> View in My Bookings
      </a>
      <a href="<?= BASE_URL ?>/customer/<?= !empty($specificCutover) ? 'discover.php' : 'book.php' ?>" class="btn btn-ghost btn-lg">
        Book Another Service
      </a>
      <a href="<?= BASE_URL ?>/customer/dashboard.php" class="btn btn-ghost btn-lg">
        Go to Dashboard
      </a>
    </div>

  </div>
</div>
<?php elseif (!empty($legacyCutoverBlocked)): ?>
<div class="booking-page-container" style="padding-top:1.5rem;">
  <div class="card" style="max-width:640px;margin:0 auto;padding:2rem;">
    <div class="alert alert-danger alert-persistent" role="alert" style="margin-bottom:1.25rem;"><?= e($error) ?></div>
    <p style="color:var(--text-secondary);margin-bottom:1.25rem;">
      Select one or more specific services to compare qualified workers and send a fixed-price quotation request.
    </p>
    <div style="display:flex;gap:.75rem;flex-wrap:wrap;">
      <a href="<?= BASE_URL ?>/customer/discover.php" class="btn btn-primary">Go to Specific-Service Discovery</a>
      <a href="<?= BASE_URL ?>/quotation_requests.php" class="btn btn-secondary">My Quotation Requests</a>
    </div>
  </div>
</div>
<?php else: ?>
<div class="booking-page-container">
  
  <div class="page-header" style="margin-bottom:1.5rem;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:1rem;">
    <div>
      <h1 style="display:flex;align-items:center;gap:8px;">
        <?= svgIcon('clipboard', 28) ?> Book Home Service
      </h1>
      <p>Filter available workers by service and schedule, select your skilled professional, and confirm your booking.</p>
    </div>
    <div class="bacolod-service-tag" title="FixItPro exclusively serves Bacolod City, Negros Occidental">
      <?= svgIcon('pin', 12) ?> Bacolod City Service Zone
    </div>
  </div>

  <?php if ($error): ?>
  <div class="alert alert-danger alert-persistent mb-3" id="globalErrorAlert" role="alert" tabindex="-1" data-error-field="<?= e($bookingErrorField) ?>"><?= e($error) ?><?php if ($bookingOutcomeUnknown): ?> <a href="<?= BASE_URL ?>/customer/history.php">Open Booking History</a>.<?php elseif (!$preselectedWorker): ?> <a href="#filterCategory">Choose a service and worker</a>.<?php endif; ?></div>
  <?php endif; ?>
  <?php if ($profileStorageReady && !$profileComplete): ?>
  <div class="alert alert-warning" role="status" style="margin-bottom:1rem;">
    Complete your saved address and confirm its map pin in <a href="<?= BASE_URL ?>/customer/profile.php?setup=1">My Profile</a> before sending a booking request.
  </div>
  <?php endif; ?>

  <!-- ── 3-STEP GUIDED WIZARD PROGRESS ──────────────────────────── -->
  <div class="booking-stepper" role="navigation" aria-label="Booking Progress">
    <button type="button" class="step-indicator active" id="stepInd1" aria-label="Step 1: Worker and Schedule" aria-current="step" onclick="goToStep(1)">
      <div class="step-num-badge">
        <span class="step-num">1</span>
        <span class="step-check"><?= svgIcon('checkmark', 16) ?></span>
      </div>
      <div class="step-label-group">
        <span class="step-category">Step 1</span>
        <span class="step-title">Worker &amp; Schedule</span>
      </div>
    </button>
    <div class="step-connector" id="stepConn1"></div>
    <button type="button" class="step-indicator" id="stepInd2" aria-label="Step 2: Location and Terms" onclick="validateStep1AndProceed()">
      <div class="step-num-badge">
        <span class="step-num">2</span>
        <span class="step-check"><?= svgIcon('checkmark', 16) ?></span>
      </div>
      <div class="step-label-group">
        <span class="step-category">Step 2</span>
        <span class="step-title">Location &amp; Terms</span>
      </div>
    </button>
    <div class="step-connector" id="stepConn2"></div>
    <button type="button" class="step-indicator" id="stepInd3" aria-label="Step 3: Review and Confirm" onclick="validateStep2AndProceed()">
      <div class="step-num-badge">
        <span class="step-num">3</span>
        <span class="step-check"><?= svgIcon('checkmark', 16) ?></span>
      </div>
      <div class="step-label-group">
        <span class="step-category">Step 3</span>
        <span class="step-title">Review &amp; Confirm</span>
      </div>
    </button>
  </div>

  <!-- ═══════════════════════════════════════════════════════════ -->
  <!-- STEP 1: SELECT A WORKER & SCHEDULE                          -->
  <!-- ═══════════════════════════════════════════════════════════ -->
  <div class="booking-step-pane active" id="step1Pane">

    <!-- Pre-selected Worker Highlight Banner (if navigated from profile or landing) -->
    <?php if ($preselectedWorker): ?>
    <div class="card mb-3" id="preselectedWorkerBanner" style="border:2px solid var(--color-primary);background:var(--color-primary-subtle);">
      <button type="button" class="btn btn-ghost btn-sm" data-dss-worker-id="<?= (int)$preselectedWorker['id'] ?>" aria-controls="dssPopover_<?= (int)$preselectedWorker['id'] ?>" aria-expanded="false" onclick="toggleRankPopover(event, <?= (int)$preselectedWorker['id'] ?>)">Why this ranking? Current search details</button>
      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:1rem;">
        <div style="display:flex;align-items:center;gap:1rem;">
          <?php if (!empty($preselectedWorker['avatar_url'])): ?>
            <img src="<?= e($preselectedWorker['avatar_url']) ?>" alt="<?= e($preselectedWorker['name']) ?>" width="54" height="54" decoding="async" style="width:54px;height:54px;border-radius:50%;object-fit:cover;border:2px solid var(--color-primary);">
          <?php else: ?>
            <div style="width:54px;height:54px;border-radius:50%;background:var(--color-primary);color:#fff;font-weight:700;font-size:1.4rem;display:flex;align-items:center;justify-content:center;">
              <?= strtoupper(substr($preselectedWorker['name'], 0, 1)) ?>
            </div>
          <?php endif; ?>
          <div>
            <span style="font-size:0.75rem;text-transform:uppercase;color:var(--color-primary);font-weight:700;letter-spacing:0.5px;">Selected Worker</span>
            <h3 style="margin:0;font-size:1.25rem;display:flex;align-items:center;gap:6px;">
              <?= e($preselectedWorker['name']) ?>
              <?php if (!empty($preselectedWorker['is_verified'])): ?>
                <span class="badge badge-success" style="font-size:0.68rem;padding:2px 5px;"><?= svgIcon('checkmark', 12) ?> Verified Pro</span>
              <?php endif; ?>
              <span class="avail-indicator-badge <?= !empty($preselectedWorker['is_available']) && empty($preselectedWorker['is_busy']) ? 'available' : 'unavailable' ?>" style="font-size:0.7rem;"><?= e($preselectedWorker['status_label']) ?></span>
            </h3>
            <div style="font-size:0.85rem;color:var(--text-muted);margin-top:2px;">
              Service area: Bacolod City ·
              <?= !empty($preselectedWorker['services_names']) ? e($preselectedWorker['services_names']) . ' · ' : '' ?>
              <span class="worker-rating-text" style="display:inline-flex;align-items:center;gap:2px;"><?= svgIcon('star', 12) ?> <?= (int)($preselectedWorker['review_count'] ?? 0) > 0 ? number_format($preselectedWorker['avg_rating'], 1) : 'No customer reviews yet' ?></span> (<?= (int)($preselectedWorker['review_count'] ?? 0) ?> reviews) · ₱<?= number_format($preselectedWorker['hourly_rate'], 2) ?>/hr · ₱<?= number_format($preselectedWorker['hourly_rate'] * ($preselectedWorker['minimum_billable_hours'] ?? 1), 2) ?> minimum labor (<?= (float)($preselectedWorker['minimum_billable_hours'] ?? 1) ?> h) · <?= (int)$preselectedWorker['total_jobs'] ?> jobs completed
            </div>
          </div>
        </div>
        <div style="display:flex;gap:0.5rem;align-items:center;">
          <a href="<?= BASE_URL ?>/customer/worker_profile.php?id=<?= (int)$preselectedWorker['id'] ?>" target="_blank" class="btn btn-ghost btn-sm" onclick="openWorkerProfileModal(<?= (int)$preselectedWorker['id'] ?>); return false;">View Full Profile</a>
          <button type="button" class="btn btn-ghost btn-sm" onclick="clearPreselectedWorker()">Choose Different Worker</button>
          <button type="button" class="btn btn-primary" onclick="confirmPreselectedWorker()">
            Continue with <?= e(explode(' ', $preselectedWorker['name'])[0]) ?> →
          </button>
        </div>
      </div>
    </div>
    <?php endif; ?>

    <!-- Search & Filter Bar (Service, Date, Time Slot) -->
    <p class="booking-help booking-filter-help">Choose a service, start time and estimated work duration. Times are in Philippine time. A match means you can send a request; the worker still needs to accept it.</p>
    <div class="step1-filter-bar">
      <div class="filter-inputs-row">
        <!-- Service Filter -->
        <div class="filter-item-wrap">
          <label for="filterCategory">
            <?= svgIcon('wrench', 15) ?> <span>Service</span>
          </label>
          <select id="filterCategory" class="form-control" onchange="onCategoryFilterChange()">
            <option value="">All Services</option>
            <?php foreach ($categories as $c): ?>
            <option value="<?= $c['id'] ?>" <?= ($preCatId === (int)$c['id']) ? 'selected' : '' ?>><?= e($c['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <!-- Date Filter -->
        <div class="filter-item-wrap">
          <label for="filterBookingDate">
            <?= svgIcon('calendar', 15) ?> <span>Date</span>
          </label>
          <input type="date" id="filterBookingDate" class="form-control" min="<?= date('Y-m-d') ?>"<?= (defined('BOOKING_MAX_HORIZON_DAYS') && (int)BOOKING_MAX_HORIZON_DAYS > 0) ? ' max="' . date('Y-m-d', strtotime('+' . (int)BOOKING_MAX_HORIZON_DAYS . ' days')) . '"' : '' ?> value="<?= e($draftDate) ?>" onchange="onScheduleFilterChange()">
        </div>

        <!-- Time Slot Filter -->
        <div class="filter-item-wrap">
          <label for="filterBookingSlot">
            <?= svgIcon('clock', 15) ?> <span>Start time</span>
          </label>
          <select id="filterBookingSlot" class="form-control" onchange="onScheduleFilterChange()">
            <option value="">Choose a time</option>
            <?php foreach (BookingService::STANDARD_SLOTS as $slot): ?>
            <option value="<?= e($slot) ?>" <?= $slot === $draftSlot ? 'selected' : '' ?>><?= e(date('h:i A', strtotime($slot))) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="filter-item-wrap">
          <label for="searchDurationSelect">Estimated duration</label>
          <select id="searchDurationSelect" class="form-control" onchange="bookingDurationChanged(this)">
            <?php foreach ($durationChoices as $hours): ?>
              <option value="<?= $hours ?>" <?= (string)$hours === $draftDuration ? 'selected' : '' ?>><?= $hours ?> hour<?= $hours > 1 ? 's' : '' ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>

    </div>

    <!-- Map & List Layout -->
    <aside class="live-quote-estimator" id="bookingLiveQuoteEstimator" aria-live="polite">
      <div class="live-quote-estimator-main">
        <span class="live-quote-estimator-eyebrow">Live Quotation Summary</span>
        <span class="live-quote-estimator-summary" id="bookingEstSummary">Select a service category, date, and start time to preview your booking estimate.</span>
        <span class="live-quote-estimator-notice" id="bookingEstNotice">Itemized quotation &amp; service scope are confirmed before work begins. Verified Bacolod City workers only.</span>
      </div>
      <div class="live-quote-estimator-price">
        <strong class="live-quote-estimator-range" id="bookingEstRange">Pending selection</strong>
        <span class="live-quote-estimator-meta" id="bookingEstMeta">Cash settled after completion</span>
      </div>
    </aside>
    <p id="discoverySummary" class="search-summary" aria-live="polite"></p>
    <p id="bookingMapNotice" class="booking-help" role="status"></p>
    <p id="bookingSearchFeedback" class="booking-help" role="status"></p>
    <div class="step1-grid view-split" id="step1Grid">
      <!-- Left: Interactive Map -->
      <div class="card map-card-wrapper" style="padding:0;position:relative;">
        <div id="bookingMap" style="width:100%;height:100%;"></div>
        <button type="button" id="btnExpandBookingMap" class="btn btn-ghost btn-sm map-expand-toggle" aria-expanded="false" style="position:absolute;top:12px;right:12px;z-index:1001;background:var(--bg-card);border:1px solid var(--border);">Expand Map</button>
        
        <!-- Floating overlay status -->
        <div id="mapOverlayStatus" style="position:absolute;top:14px;left:50%;transform:translateX(-50%);z-index:1000;background:var(--bg-card);border:1px solid var(--border);padding:0.5rem 1.25rem;border-radius:999px;box-shadow:var(--shadow-md);display:flex;align-items:center;gap:0.5rem;max-width:90%;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
          <span style="color:var(--color-primary);display:inline-flex;align-items:center;"><?= svgIcon('pin', 16) ?></span>
          <span id="mapOverlayText" style="font-weight:600;color:var(--text-primary);font-size:0.85rem;">Click map to pin service address in Bacolod City</span>
        </div>

        <!-- Map Legend Overlay -->
        <div class="map-legend-overlay" id="mapLegend">
          <span class="legend-item"><span class="legend-dot online"></span> Online · Check Schedule</span>
          <span class="legend-item"><span class="legend-dot advance"></span> Offline / Advance</span>
        </div>
      </div>

      <!-- Right: Worker Selection List -->
      <div class="card worker-scroll-list-card" style="padding:1.25rem;">
        <h3 id="bookingStepHeading1" style="margin-bottom:0.75rem;font-size:1.15rem;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;">
          <span>Available Workers</span>
          <small id="workerCountLabel" role="status" style="font-size:0.875rem;color:var(--text-muted);font-weight:normal;">Loading...</small>
        </h3>

        <!-- DSS Sort Toggle Bar -->
        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:0.85rem;background:var(--bg-secondary);padding:6px 10px;border-radius:var(--radius-md);border:1px solid var(--border);">
          <label for="dssSortSelect" style="font-size:0.75rem;font-weight:600;color:var(--text-muted);margin:0;display:flex;align-items:center;gap:4px;">
            <?= svgIcon('sliders', 14) ?> Sort:
          </label>
          <select id="dssSortSelect" class="form-control" style="font-size:0.78rem;padding:3px 8px;height:auto;max-width:180px;" onchange="onSortChange()">
            <option value="recommended" selected>Recommended</option>
            <option value="rating">Highest Rated</option>
            <option value="distance">Closest Distance</option>
            <option value="price_low">Lowest Hourly Rate</option>
          </select>
        </div>
        
        <div class="worker-scroll-list" id="workersListContainer">
          <!-- Populated dynamically via JS / DSS -->
          <div style="text-align:center;padding:2rem;color:var(--text-muted);">
            <?= svgIcon('hourglass', 24) ?><br><span style="margin-top:0.5rem;display:inline-block;">Loading recommended workers...</span>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- ═══════════════════════════════════════════════════════════ -->
  <!-- FORM WRAPPER FOR STEP 2 & STEP 3                           -->
  <!-- ═══════════════════════════════════════════════════════════ -->
  <form method="POST" action="" id="bookingMainForm" class="no-loader" novalidate enctype="multipart/form-data">
    <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
    <input type="hidden" name="action" value="confirm_booking">
    <input type="hidden" name="idempotency_token" value="<?= e(http_response_code() !== 409 && preg_match('/\A[0-9a-f]{32}\z/', $submittedIdempotencyToken ?? '') ? $submittedIdempotencyToken : bin2hex(random_bytes(16))) ?>">
    <input type="hidden" name="worker_id" id="postWorkerId" value="<?= (int)($preselectedWorker['id'] ?? 0) ?>">
    <input type="hidden" name="lat" id="postLat" value="<?= e($prefillLat ?? '') ?>">
    <input type="hidden" name="lng" id="postLng" value="<?= e($prefillLng ?? '') ?>">

    <!-- ═══════════════════════════════════════════════════════════ -->
    <!-- STEP 2: JOB DETAILS & SCHEDULE                              -->
    <!-- ═══════════════════════════════════════════════════════════ -->
    <div class="booking-step-pane" id="step2Pane">
      <div style="max-width:760px;margin:0 auto;">
        
        <!-- Selected Worker Pill Bar -->
        <div class="card mb-3" style="padding:1rem 1.25rem;background:var(--bg-secondary);border:1px solid var(--border);">
          <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:0.75rem;">
            <div style="display:flex;align-items:center;gap:0.75rem;">
              <div id="step2WorkerAvatar" style="width:42px;height:42px;border-radius:50%;background:var(--color-primary);color:#fff;font-weight:700;font-size:1.1rem;display:flex;align-items:center;justify-content:center;">
                W
              </div>
              <div>
                <div style="font-size:0.75rem;color:var(--text-muted);text-transform:uppercase;font-weight:600;">Selected Professional</div>
                <strong id="step2WorkerName" style="font-size:1.05rem;color:var(--text-primary);">Worker Name</strong>
                <span id="step2WorkerMeta" style="font-size:0.82rem;color:var(--text-muted);margin-left:6px;">₱0/hr</span>
                <div id="step2WorkerStatus" style="font-size:.78rem;color:var(--text-secondary);margin-top:3px;"></div>
              </div>
            </div>
            <button type="button" class="btn btn-ghost btn-sm" onclick="goToStep(1)">← Change Worker</button>
          </div>
        </div>

        <div class="card" style="padding:1.5rem 2rem;">
          <h3 id="bookingStepHeading2" style="margin-bottom:1.5rem;padding-bottom:0.75rem;border-bottom:1px solid var(--border);">
            Confirm Service Location &amp; Provider Terms
          </h3>


          <!-- Selected Appointment Recap -->
          <div class="card mb-4" style="padding:1rem 1.25rem;background:var(--bg-secondary);border:1px solid var(--border);">
            <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:0.75rem;">
              <div style="display:flex;align-items:center;gap:0.75rem;">
                <div style="color:var(--color-primary);"><?= svgIcon('calendar', 24) ?></div>
                <div>
                  <div style="font-size:0.75rem;color:var(--text-muted);text-transform:uppercase;font-weight:600;">Selected Appointment Time</div>
                  <strong id="step2AppointmentDisplay" style="font-size:1rem;color:var(--text-primary);">Loading appointment...</strong>
                  <div id="step2AppointmentSubtext" style="font-size:0.75rem;color:var(--color-success);margin-top:2px;">Requested time · subject to worker acceptance</div>
                </div>
              </div>
              <button type="button" class="btn btn-ghost btn-sm" onclick="goToStep(1)">Change Time</button>
            </div>
            <input type="hidden" id="inputScheduledAt" name="scheduled_at" required>
          </div>

          <!-- Selected service comes from search and is revalidated on submission. -->
          <div class="form-group mb-3">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:.75rem;flex-wrap:wrap">
              <div>
                <div style="font-weight:600;display:flex;align-items:center;gap:6px;"> <?= svgIcon('wrench', 16) ?> Selected Service</div>
                <strong id="selectedServiceName" style="display:block;margin-top:.35rem;font-size:1rem"><?= e($preCatId ? (string)($categories[array_search($preCatId, $validCategoryIds, true)]['name'] ?? 'Choose a service from search') : 'Choose a service from search') ?></strong>
                <span id="selectedServicePrice" style="font-size:.82rem;color:var(--text-muted)">Worker rate shown after selecting a worker</span>
              </div>
              <button type="button" class="btn btn-ghost btn-sm" onclick="changeSelectedService()">Change Service</button>
            </div>
            <input type="hidden" id="inputCategory" name="category_id" value="<?= $preCatId ?: '' ?>">
            <div id="serviceSelectionAlert" class="alert alert-warning alert-persistent" style="display:<?= $preCatId ? 'none' : 'block' ?>;margin-top:.75rem">Choose a service in the search filter, then select a worker who offers it.</div>
          </div>

          <!-- 2. Job Description -->
          <div class="form-group mb-3">
            <div class="job-desc-header">
              <label for="inputJobDescription" style="font-weight:600;display:flex;align-items:center;gap:6px;margin-bottom:0;">
                <?= svgIcon('clipboard', 16) ?> Detailed Job Description *
              </label>
              <span id="jobDescWordBadge" class="job-desc-badge">0/5 words</span>
            </div>
            <p class="booking-help" style="margin-top:0.15rem;margin-bottom:0.4rem;font-size:0.8125rem;">Describe the problem, its location, and any important details the worker should know.</p>
            <textarea id="inputJobDescription" name="description" class="form-control" rows="3" placeholder="Describe the problem, its location, and any important details the worker should know so they can prepare..." required><?= e($bookingDraft['description'] ?? '') ?></textarea>
            <div class="job-desc-progress-track">
              <div id="jobDescProgressBar" class="job-desc-progress-bar"></div>
            </div>
            <div class="job-desc-status">
              <span id="jobDescRemainingWords">5 more words required</span>
              <span id="jobDescStatusIndicator" class="job-desc-status-valid"><?= svgIcon('checkmark', 14) ?> Minimum reached</span>
            </div>
          </div>

          <!-- 3. Optional Job Photo Upload -->
          <div class="form-group mb-4">
            <label style="font-weight:600;display:flex;align-items:center;gap:6px;">
              <?= svgIcon('camera', 16) ?> Optional Job Photo
            </label>
            <?php if (!empty($bookingDraft) && !empty($_FILES['job_photo']['name'])): ?>
              <p class="booking-help">Choose the photo again if you want to include it. Browsers can’t restore file selections.</p>
            <?php endif; ?>
            <input type="file" id="inputJobPhoto" name="job_photo" accept="image/jpeg,image/png,image/webp" hidden onchange="handleJobPhotoSelected(this)">
            <button type="button" class="job-photo-dropzone" id="jobPhotoDropzone" onclick="document.getElementById('inputJobPhoto').click()" aria-describedby="bookingPhotoHint">
              Choose a job photo
            </button>
            <p class="booking-help" id="bookingPhotoHint">Optional. JPG, PNG or WebP up to 5 MB.</p>
              <div id="jobPhotoPreviewContainer" style="display:none;align-items:center;gap:12px;text-align:left;">
                <img id="jobPhotoPreviewImg" src="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 1 1'/%3E" alt="Job photo preview" style="width:60px;height:60px;border-radius:6px;object-fit:cover;border:1px solid var(--border);">
                <div style="flex:1;min-width:0;">
                  <div id="jobPhotoFileName" style="font-weight:600;font-size:0.875rem;color:var(--text-primary);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">photo.jpg</div>
                  <div id="jobPhotoFileSize" style="font-size:0.75rem;color:var(--text-muted);">1.2 MB</div>
                </div>
                <button type="button" class="btn btn-ghost btn-sm" onclick="clearJobPhoto(event)" style="color:var(--color-danger);font-size:0.875rem;min-height:44px;min-width:44px;display:inline-flex;align-items:center;justify-content:center;">Remove</button>
              </div>
          </div>

          <!-- 4. Service Address Details -->
          <div class="form-group mb-4">
            <label style="font-weight:600;display:flex;align-items:center;gap:6px;">
              <?= svgIcon('pin', 16) ?> Service Location (Bacolod City Only) *
            </label>

            <?php if ($hasSavedCustomerAddress): ?>
            <div role="group" aria-label="Choose a booking destination" style="display:flex;gap:.5rem;flex-wrap:wrap;margin:.5rem 0 .75rem;">
              <button type="button" class="btn btn-secondary btn-sm" id="useSavedBookingAddress" aria-pressed="true">Use My Saved Address</button>
              <button type="button" class="btn btn-ghost btn-sm" id="useAnotherBookingAddress" aria-pressed="false">Use Another Address</button>
            </div>
            <p class="form-text" id="bookingAddressChoiceHint">Your saved address is prefilled. Confirm the destination for this booking or choose another one.</p>
            <?php endif; ?>

            <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(min(100%, 240px), 1fr));gap:0.75rem;">
              <div>
                <label for="inputHouse" style="font-size:0.8rem;color:var(--text-muted);font-weight:600;">House No. / Block / Lot / Unit (optional)</label>
                <input type="text" id="inputHouse" name="address" class="form-control" maxlength="250" value="<?= e($prefillHouse) ?>" placeholder="e.g. Block 2 Lot 5" oninput="updateLiveSummary()">
              </div>
              <div>
                <label for="inputStreet" style="font-size:0.8rem;color:var(--text-muted);font-weight:600;">Street / Purok / Sitio / Subdivision *</label>
                <input type="text" id="inputStreet" name="street" class="form-control" minlength="8" value="<?= e($prefillStreet) ?>" placeholder="e.g. Lacson Street or Purok San Jose" required oninput="updateLiveSummary()">
              </div>
              <div>
                <label for="inputBarangay" style="font-size:0.8rem;color:var(--text-muted);font-weight:600;">Barangay *</label>
                <select id="inputBarangay" name="barangay" class="form-control" required onchange="updateLiveSummary()">
                  <option value="" disabled <?= empty($prefillBarangay) ? 'selected' : '' ?>>Select Barangay</option>
                  <?php foreach ($bacolod_barangays as $brgy): ?>
                  <option value="<?= htmlspecialchars($brgy) ?>" <?= ($prefillBarangay === $brgy) ? 'selected' : '' ?>><?= htmlspecialchars($brgy) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>
            <small style="color:var(--text-muted);font-size:0.75rem;margin-top:6px;display:block;">
              Enter the service address and select its exact map pin within Bacolod City.
            </small>
            <p id="bookingGeocodeStatus" role="status" aria-live="polite" class="form-text">For privacy, your address is not sent to a public lookup. Select and check the exact map pin yourself.</p>
            <button type="button" class="btn btn-ghost btn-sm" onclick="goToStep(1)">Set pin and refresh workers</button>
            <label style="display:block;margin:1rem 0;color:var(--text-secondary)">
              <input type="checkbox" id="destination" name="destination_confirmed" value="1" required <?= $draftHasPin && ($bookingDraft['destination_confirmed'] ?? '') === '1' ? 'checked' : '' ?>>
              I confirm this address and map pin identify the exact service destination within Bacolod City for this booking.
            </label>
          </div>

          <!-- 5. Provider Terms & Service Policy -->
          <div class="form-group mb-4" style="background:var(--bg-secondary);border:1px solid var(--border);border-radius:var(--radius-md);padding:1rem;">
            <div style="font-weight:700;font-size:0.9rem;margin-bottom:0.5rem;display:flex;align-items:center;gap:6px;">
              <?= svgIcon('clipboard', 16) ?> Provider Terms &amp; Conditions
            </div>
            <ul style="margin:0;padding-left:1.25rem;font-size:0.8rem;color:var(--text-secondary);line-height:1.6;">
              <li>Labor rate is listed at <strong id="termsHourlyRate">₱0.00 / hour</strong>.</li>
              <li>Minimum billing is <strong><span id="termsMinimumHours">—</span> hours</strong>, as configured by this worker. Your selected work duration determines the reserved appointment interval.</li>
              <li>Service address must be strictly within the <strong>Bacolod City boundary</strong>.</li>
              <li>Payment method is <strong>Cash upon satisfactory job completion</strong>.</li>
            </ul>
          </div>

          <!-- Step 2 Navigation: Proceed to Step 3 Review & Summary Confirmation -->
          <div class="mobile-sticky-bar" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:1rem;padding-top:1.5rem;border-top:1px solid var(--border);margin-top:1.5rem;">
            <button type="button" class="btn btn-ghost" onclick="goToStep(1)">← Back to Worker Selection</button>
            <button type="button" class="btn btn-primary btn-lg" id="btnGoToStep3" onclick="validateStep2AndProceed(true)" style="display:inline-flex;align-items:center;gap:8px;">
              Continue to Review &amp; Summary →
            </button>
          </div>
        </div>
      </div>
    </div>

    <!-- ═══════════════════════════════════════════════════════════ -->
    <!-- STEP 3: REVIEW & SUMMARY CONFIRMATION                       -->
    <!-- ═══════════════════════════════════════════════════════════ -->
    <div class="booking-step-pane" id="step3Pane">
      <div style="max-width:760px;margin:0 auto;">

        <!-- Selected Professional Card -->
        <div class="card mb-3" style="padding:1rem 1.25rem;background:var(--bg-secondary);border:1px solid var(--border);">
          <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:0.75rem;">
            <div style="display:flex;align-items:center;gap:0.75rem;">
              <div id="step3WorkerAvatar" style="width:46px;height:46px;border-radius:50%;background:var(--color-primary);color:#fff;font-weight:700;font-size:1.15rem;display:flex;align-items:center;justify-content:center;overflow:hidden;">
                W
              </div>
              <div>
                <div style="font-size:0.72rem;color:var(--text-muted);text-transform:uppercase;font-weight:600;">Selected Worker</div>
                <strong id="step3WorkerName" style="font-size:1.05rem;color:var(--text-primary);">Worker Name</strong>
                <span id="step3ServiceBadge" style="font-size:0.875rem;font-weight:600;margin-left:6px;">Service</span>
                <div id="step3WorkerRateDisplay" style="font-size:0.78rem;color:var(--text-secondary);margin-top:2px;">₱0.00 / hr</div>
              </div>
            </div>
            <button type="button" class="btn btn-ghost btn-sm" onclick="goToStep(1)">Change Worker</button>
          </div>
        </div>

        <!-- Appointment Details Summary Card -->
        <div class="card mb-3" style="padding:1.5rem;">
          <h3 id="bookingStepHeading3" style="font-size:1.05rem;margin-bottom:1rem;padding-bottom:0.5rem;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;">
            <span style="display:flex;align-items:center;gap:6px;">
              <?= svgIcon('clipboard', 16) ?> Appointment &amp; Service Details
            </span>
            <button type="button" class="btn btn-ghost btn-sm" onclick="goToStep(2)" style="font-size:0.8rem;padding:2px 8px;">Edit Details</button>
          </h3>

          <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(220px, 1fr));gap:1rem;margin-bottom:1rem;">
            <div>
              <div style="font-size:0.75rem;color:var(--text-muted);text-transform:uppercase;font-weight:600;">Scheduled Appointment</div>
              <div id="step3ReviewSchedule" style="font-weight:600;color:var(--text-primary);margin-top:3px;font-size:0.95rem;">—</div>
            </div>
            <div>
              <div style="font-size:0.75rem;color:var(--text-muted);text-transform:uppercase;font-weight:600;">Service Address</div>
              <div id="step3ReviewAddress" style="font-weight:600;color:var(--text-primary);margin-top:3px;font-size:0.95rem;">—</div>
            </div>
          </div>

          <div style="margin-bottom:0.75rem;">
            <div style="font-size:0.75rem;color:var(--text-muted);text-transform:uppercase;font-weight:600;">Problem Description</div>
            <div id="step3ReviewDesc" style="color:var(--text-secondary);margin-top:4px;white-space:pre-wrap;background:var(--bg-card);padding:0.75rem;border-radius:var(--radius-sm);border:1px solid var(--border);font-size:0.88rem;line-height:1.5;">—</div>
          </div>

          <div id="step3PhotoPreviewWrapper" style="display:none;margin-top:0.75rem;">
            <div style="font-size:0.75rem;color:var(--text-muted);text-transform:uppercase;font-weight:600;margin-bottom:4px;">Attached Job Photo</div>
            <img id="step3ReviewPhoto" src="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 1 1'/%3E" alt="Attached job photo" style="max-height:120px;border-radius:var(--radius-sm);border:1px solid var(--border);object-fit:cover;">
          </div>
        </div>

        <!-- ═════════════════════════════════════════════════════════ -->
        <!-- ESTIMATED COST BREAKDOWN CARD                             -->
        <!-- ═════════════════════════════════════════════════════════ -->
        <div class="card mb-3" style="padding:1.5rem;border:2px solid var(--border);border-top:4px solid var(--color-primary);">
          <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:1.25rem;flex-wrap:wrap;gap:8px;">
            <h3 style="margin:0;font-size:1.15rem;display:flex;align-items:center;gap:6px;">
              <?= svgIcon('sliders', 18) ?> Estimated Cost Breakdown
            </h3>
            <span class="badge badge-success" style="font-size:0.75rem;padding:3px 8px;">Direct Cash Settlement</span>
          </div>

          <!-- Duration Selector & Rate Control -->
          <div style="background:var(--bg-secondary);border:1px solid var(--border);border-radius:var(--radius-md);padding:1.25rem;margin-bottom:1.25rem;">
            <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(200px, 1fr));gap:1.25rem;align-items:center;">
              <div>
                <label for="estimatedDurationSelect" style="font-weight:600;font-size:0.85rem;margin-bottom:4px;display:block;">
                  Estimated Job Duration *
                </label>
                <select id="estimatedDurationSelect" name="duration_hours" class="form-control" style="font-weight:600;font-size:0.95rem;" onchange="bookingDurationChanged(this)">
                  <?php foreach ($durationChoices as $hours): ?>
                  <option value="<?= $hours ?>" <?= (string)$hours === $draftDuration ? 'selected' : '' ?>><?= $hours ?> hour<?= $hours > 1 ? 's' : '' ?></option>
                  <?php endforeach; ?>
                </select>
                <small style="font-size:0.72rem;color:var(--text-muted);display:block;margin-top:3px;">
                  Choose how much time to reserve. Discuss any additional time and compensation directly with the worker.
                </small>
              </div>

              <div style="border-left:1px solid var(--border);padding-left:1.25rem;">
                <div style="font-size:0.75rem;color:var(--text-muted);text-transform:uppercase;font-weight:600;">Worker Hourly Rate</div>
                <div id="costWorkerRate" style="font-size:1.25rem;font-weight:700;color:var(--text-primary);margin-top:2px;">₱0.00 / hr</div>
                <div id="costMinChargeNotice" style="font-size:0.75rem;color:var(--text-muted);margin-top:2px;">
                  Worker-configured minimum billing
                </div>
              </div>
            </div>
          </div>

          <!-- Itemized Calculation Table -->
          <div style="border:1px solid var(--border);border-radius:var(--radius-md);overflow:hidden;margin-bottom:1.25rem;">
            <div style="display:flex;justify-content:space-between;padding:0.75rem 1rem;background:var(--bg-card);border-bottom:1px solid var(--border);font-size:0.88rem;">
              <span style="color:var(--text-secondary);">Worker Hourly Rate</span>
              <span id="calcRowRate" style="font-weight:600;color:var(--text-primary);">₱0.00 / hr</span>
            </div>
            <div style="display:flex;justify-content:space-between;padding:0.75rem 1rem;background:var(--bg-card);border-bottom:1px solid var(--border);font-size:0.88rem;">
              <span style="color:var(--text-secondary);">Selected Duration</span>
              <span id="calcRowDuration" style="font-weight:600;color:var(--text-primary);">2 hours</span>
            </div>
            <div style="display:flex;justify-content:space-between;padding:0.75rem 1rem;background:var(--bg-card);border-bottom:1px solid var(--border);font-size:0.88rem;">
              <span style="color:var(--text-secondary);">
                Estimated Labor Cost
                <span id="calcMinTag" style="display:none;margin-left:6px;font-size:0.75rem;padding:2px 6px;background:rgba(245,158,11,0.12);color:var(--color-warning);border-radius:var(--radius-xs);font-weight:600;">Minimum Applied</span>
              </span>
              <span id="calcRowLabor" style="font-weight:600;color:var(--text-primary);">₱0.00</span>
            </div>
            <div style="display:flex;justify-content:space-between;align-items:center;padding:1rem;background:var(--bg-secondary);">
              <div>
                <div style="font-weight:700;font-size:1.05rem;color:var(--text-primary);">Total Estimated Cost</div>
                <div style="font-size:0.75rem;color:var(--text-muted);margin-top:2px;">Labor estimate based on worker rate rules</div>
              </div>
              <div id="calcRowTotal" style="font-size:1.5rem;font-weight:800;color:var(--color-success);font-family:monospace;">
                ₱0.00
              </div>
            </div>
          </div>

          <!-- Mandatory Disclaimers -->
          <div style="display:flex;flex-direction:column;gap:0.75rem;">
            <!-- Important Notice -->
            <div style="padding:0.875rem 1rem;background:var(--bg-card);border:1px solid var(--border);border-radius:var(--radius-sm);font-size:0.875rem;color:var(--text-secondary);line-height:1.5;">
              <strong style="color:var(--color-primary);display:block;margin-bottom:3px;">Important Notice:</strong>
              This is a labor estimate based on the booked rate and minimum charge; it excludes materials. Discuss any additional time and compensation directly with the worker.
            </div>

            <!-- Payment Method -->
            <div style="padding:0.875rem 1rem;background:var(--bg-card);border:1px solid var(--border);border-radius:var(--radius-sm);font-size:0.875rem;color:var(--text-secondary);line-height:1.5;display:flex;align-items:flex-start;gap:10px;">
              <div style="color:var(--color-success);flex-shrink:0;margin-top:2px;"><?= svgIcon('checkmark', 16) ?></div>
              <div>
                <strong style="color:var(--color-success);display:block;margin-bottom:3px;">Payment Method: Cash upon completion.</strong>
                Arrange payment directly with the worker in cash after the work is complete. FixItPro does not verify the payment.
              </div>
            </div>
          </div>

        </div>

        <div id="bookingSubmitStatus" class="booking-help" role="status"></div>
        <a id="bookingCheckHistory" href="<?= BASE_URL ?>/customer/history.php" target="_blank" rel="noopener" hidden>Check Booking History (opens in a new tab)</a>
        <?php if ($cancellationPolicy): ?>
          <fieldset class="card booking-policy-card" aria-labelledby="bookingPolicyTitle">
            <div class="booking-policy-header">
              <div class="booking-policy-title-wrap">
                <span class="booking-policy-icon-badge" aria-hidden="true"><?= svgIcon('shield', 18) ?></span>
                <h3 id="bookingPolicyTitle" class="booking-policy-title">Booking Cancellation Policy</h3>
              </div>
              <span class="booking-policy-version-badge" title="Active policy version">v<?= e($cancellationPolicy['version']) ?></span>
            </div>
            <p id="cancellationPolicySummary" class="booking-policy-summary"><?= e($cancellationPolicy['summary']) ?></p>
            <div class="booking-policy-link-row">
              <a href="<?= BASE_URL ?>/terms.php?policy_version=<?= rawurlencode($cancellationPolicy['version']) ?>" target="_blank" rel="noopener" class="booking-policy-link">
                <span class="booking-policy-link-icon" aria-hidden="true"><?= svgIcon('document', 14) ?></span>
                <span>Read full cancellation policy</span>
                <span class="policy-link-ext">(opens in a new tab)</span>
              </a>
            </div>
            <input type="hidden" name="cancellation_policy_version" value="<?= e($cancellationPolicy['version']) ?>">
            <label for="cancellationPolicyAgreement" class="checkbox-label booking-policy-agreement-wrap">
              <input type="checkbox" id="cancellationPolicyAgreement" name="cancellation_policy_agreed" value="1"
                     class="booking-policy-checkbox"
                     aria-required="true" aria-describedby="cancellationPolicySummary">
              <span class="booking-policy-label-text">I have read and agree to the booking cancellation policy.</span>
            </label>
          </fieldset>
        <?php endif; ?>
        <!-- Step 3 Action Navigation -->
        <div class="mobile-sticky-bar" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:1rem;padding-top:1.5rem;border-top:1px solid var(--border);margin-top:1.5rem;">
          <button type="button" class="btn btn-ghost" onclick="goToStep(2)">← Back to Schedule &amp; Address</button>
          <button type="submit" class="btn btn-primary btn-lg" id="btnConfirmBook" <?= $bookingOutcomeUnknown || $cancellationPolicyUnavailable || ($profileStorageReady && !$profileComplete) ? 'disabled' : '' ?> style="display:inline-flex;align-items:center;gap:8px;">
            <?= svgIcon('checkmark', 18) ?> Send Booking Request
          </button>
        </div>

      </div>
    </div>
  </form>

  <?php include __DIR__ . '/../includes/worker_profile_modal.php'; ?>

</div>
  <!-- Booking config injected from PHP -->
  <script>
  window.BOOKING_CONFIG = {
      baseUrl: '<?= BASE_URL ?>',
      categories: <?= json_encode($categories) ?>,
      preselectedWorker: <?= json_encode($preselectedWorker) ?>,
      preselectedCategory: <?= (int)$preCatId ?>,
      restoringDraft: <?= $bookingDraft ? 'true' : 'false' ?>,
      bacolodPolygon: <?= json_encode(getBacolodBoundaryPolygon()) ?>,
      barangayCoords: <?= json_encode(getBacolodBarangayCoordinates()) ?>,
      customerLat: <?= $prefillLat !== null ? (float)$prefillLat : 'null' ?>,
      customerLng: <?= $prefillLng !== null ? (float)$prefillLng : 'null' ?>,
      savedCustomerAddress: <?= $hasSavedCustomerAddress ? json_encode([
          'street' => $customerProfile['address'],
          'barangay' => $customerProfile['default_barangay'],
          'house' => customerProfileAddressParts($customerProfile)['house'],
          'lat' => (float)$customerProfile['default_lat'],
          'lng' => (float)$customerProfile['default_lng'],
      ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) : 'null' ?>,
      svgIcons: {
          hourglass16: <?= json_encode(svgIcon('hourglass', 16)) ?>,
          hourglass14: <?= json_encode(svgIcon('hourglass', 14)) ?>,
          search14: <?= json_encode(svgIcon('search', 14)) ?>,
          search24: <?= json_encode(svgIcon('search', 24)) ?>,
          hourglass20: <?= json_encode(svgIcon('hourglass', 20)) ?>,
          calendar22: <?= json_encode(svgIcon('calendar', 22)) ?>,
          clock14: <?= json_encode(svgIcon('clock', 14)) ?>,
          checkmark16: <?= json_encode(svgIcon('checkmark', 16)) ?>,
          checkmark18: <?= json_encode(svgIcon('checkmark', 18)) ?>
      }
  };
  </script>
  <script src="<?= BASE_URL ?>/assets/js/service_area.js"></script>
  <script src="<?= BASE_URL ?>/assets/js/worker_profile_modal.js?v=<?= filemtime(__DIR__ . '/../assets/js/worker_profile_modal.js') ?>"></script>
  <script src="<?= BASE_URL ?>/assets/js/pin_autofill.js?v=<?= filemtime(__DIR__ . '/../assets/js/pin_autofill.js') ?>"></script>
  <script src="<?= BASE_URL ?>/assets/js/booking.js?v=<?= filemtime(__DIR__ . '/../assets/js/booking.js') ?>"></script>
<?php endif; ?>
<?php include __DIR__ . '/../includes/footer.php'; ?>
