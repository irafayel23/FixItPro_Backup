<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/customer_profile.php';
require_once __DIR__.'/../includes/customer_declarations.php';
if(!isLoggedIn()){$intent=rememberBookingIntent($_SESSION,$_GET);$_SESSION['redirect_after_login']=bookingIntentTarget($intent,BASE_URL,true);redirect('/login.php');}
requireLogin(ROLE_CUSTOMER);
currentBookingIntent($_SESSION);
$pdo=getDB();$user=getCurrentUser();$pageTitle='Book a Service';
require_once __DIR__.'/../includes/classes/QuotationRequestService.php';
require_once __DIR__.'/../includes/classes/BookingCancellation.php';
require_once __DIR__.'/../includes/classes/SpecificServiceDiscovery.php';
require_once __DIR__.'/../includes/classes/WorkerSpecificServiceManagement.php';
require_once __DIR__.'/../includes/classes/AppointmentValidator.php';

$quotationRequestsEnabled=QuotationRequestService::enabled($pdo);
$cancellationPolicy=null;
$cancellationPolicyUnavailable=false;
if($quotationRequestsEnabled){
    try{$cancellationPolicy=BookingCancellation::enrollment($pdo);}
    catch(Throwable $exception){$cancellationPolicyUnavailable=true;error_log('Customer discovery could not load the configured cancellation policy.');}
}
$submitError = '';
$wantsJson = str_contains(strtolower($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create') {
    verifyCsrf();
    if (!$quotationRequestsEnabled) {
        if ($wantsJson) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Specific-service requests are staged for the isolated test environment.']);
            exit;
        }
        http_response_code(403);
        exit('Specific-service requests are staged for the isolated test environment.');
    }
    try {
        if ($cancellationPolicyUnavailable) {
            throw new DomainException('The cancellation policy could not be verified. Please refresh and try again.', 503);
        }
        $createdBid = (new QuotationRequestService($pdo))->create($_POST, $_FILES);
        $targetUrl = BASE_URL . '/quotation_requests.php?id=' . $createdBid;
        if ($wantsJson) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => true, 'booking_id' => $createdBid, 'redirect' => $targetUrl]);
            exit;
        }
        header('Location: ' . $targetUrl);
        exit;
    } catch (DomainException | InvalidArgumentException $e) {
        $submitError = $e->getMessage();
    } catch (Throwable $e) {
        $submitError = 'The request could not be saved. Refresh and try again.';
    }
    if ($wantsJson) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => $submitError]);
        exit;
    }
}

$extraHead='<link rel="stylesheet" href="'.e(BASE_URL).'/assets/vendor/leaflet/leaflet.css">'
    .'<link rel="stylesheet" href="'.e(BASE_URL).'/assets/css/booking.css?v='.filemtime(__DIR__.'/../assets/css/booking.css').'">'
    .'<link rel="stylesheet" href="'.e(BASE_URL).'/assets/css/customer_discovery_maps.css?v='.filemtime(__DIR__.'/../assets/css/customer_discovery_maps.css').'">'
    .'<link rel="stylesheet" href="'.e(BASE_URL).'/assets/css/customer_phase2a.css?v='.filemtime(__DIR__.'/../assets/css/customer_phase2a.css').'">'
    .'<link rel="stylesheet" href="'.e(BASE_URL).'/assets/css/worker_profile_modal.css?v='.filemtime(__DIR__.'/../assets/css/worker_profile_modal.css').'">';
include __DIR__.'/../includes/header.php';

$catalog=$pdo->query('SELECT s.*,c.name category_name,c.icon category_icon FROM service_catalog s JOIN categories c ON c.id=s.category_id WHERE s.is_active=1 AND s.available_for_new_bookings=1 AND c.is_active=1 ORDER BY c.id,s.id')->fetchAll();
$catalogByCategory=[];
foreach($catalog as $service){$cid=(int)$service['category_id'];$catalogByCategory[$cid]['name']=$service['category_name'];$catalogByCategory[$cid]['icon']=$service['category_icon']??'';$catalogByCategory[$cid]['services'][]=$service;}

$serviceWorkerCounts = [];
try {
    $specificMgr = new WorkerSpecificServiceManagement($pdo);
    $activeAppRows = $pdo->query("SELECT ws.worker_id, ws.service_id FROM worker_specific_services ws JOIN service_catalog sc ON sc.id=ws.service_id AND sc.is_active=1 AND sc.available_for_new_bookings=1 AND ws.starting_price IS NOT NULL AND ws.starting_price>0 AND ws.starting_price_unit=sc.reference_price_unit JOIN worker_profiles wp ON wp.id = ws.worker_id JOIN users u ON u.id = wp.user_id WHERE ws.approval_status = 'approved' AND ws.is_active = 1 AND u.role = 'worker' AND u.is_active = 1 AND u.is_verified = 1 AND u.email_verified_at IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($activeAppRows as $ar) {
        $widCheck = (int)$ar['worker_id'];
        $sidCheck = (int)$ar['service_id'];
        if ($specificMgr->eligibility($widCheck, $sidCheck, true)['eligible']) {
            $serviceWorkerCounts[$sidCheck] = ($serviceWorkerCounts[$sidCheck] ?? 0) + 1;
        }
    }
} catch (Throwable $e) {
    $serviceWorkerCounts = [];
}

$preselectedServices=[];
if(isset($_GET['services'])&&is_string($_GET['services'])){
    try{$preselectedServices=SpecificServiceDiscovery::ids($_GET['services']);}catch(DomainException $e){$preselectedServices=[];}
}
$preselectedCategory=filter_var($_GET['category']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if($preselectedCategory===false)$preselectedCategory=0;
$preselectedWorkerId=filter_var($_GET['worker_id']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if($preselectedWorkerId===false)$preselectedWorkerId=0;
$preselectedWorkerName='';
if($preselectedWorkerId>0){
    $wq=$pdo->prepare("SELECT u.name FROM users u JOIN worker_profiles wp ON wp.user_id=u.id WHERE u.id=? AND u.role='worker' AND u.is_active=1 AND u.is_verified=1 AND u.email_verified_at IS NOT NULL");
    $wq->execute([$preselectedWorkerId]);
    $preselectedWorkerName=(string)($wq->fetchColumn()?:'');
    if($preselectedWorkerName==='')$preselectedWorkerId=0;
}

$savedLocation=loadCustomerProfileAddress($pdo,(int)$user['id']);
$addrParts=customerProfileAddressParts($savedLocation);
$savedBarangay=(string)($savedLocation['default_barangay']??'');
$savedLandmark=($addrParts['house']??'')!==''?(string)$addrParts['house']:(string)($addrParts['legacy_landmark']??'');
$hasSavedPin=serviceCoordinatesValid($savedLocation['default_lat']??null,$savedLocation['default_lng']??null)&&isWithinBacolodBoundary($savedLocation['default_lat'],$savedLocation['default_lng']);
$initialLat=$hasSavedPin?(float)$savedLocation['default_lat']:BACOLOD_LAT;
$initialLng=$hasSavedPin?(float)$savedLocation['default_lng']:BACOLOD_LNG;
$declarationsComplete = true;
$declarationsMessage = '';
try {
    assertCustomerDeclarations($pdo, (int)$user['id']);
} catch (DomainException $e) {
    $declarationsComplete = false;
    $declarationsMessage = $e->getMessage();
}
$requestKey = bin2hex(random_bytes(16));
$preferredStartTimes = AppointmentValidator::preferredStartTimes($pdo);
?>

<div class="booking-page-container guided-booking-shell">
  <div class="page-header" style="margin-bottom:1.15rem;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:1rem;">
    <div>
      <h1 style="margin:0 0 .25rem;">
        <?= $quotationRequestsEnabled ? 'Book a Service' : 'Explore specific services' ?>
      </h1>
      <p style="margin:0;"><?= $quotationRequestsEnabled ? 'Tell us what you need, choose an eligible worker, then request a quotation.' : 'Select services to find workers qualified for every selection. Specific-service booking is awaiting the next rollout.' ?></p>
    </div>
    <div style="display:flex;align-items:center;gap:.6rem;flex-wrap:wrap;">
      <span class="bacolod-service-tag" title="FixItPro exclusively serves Bacolod City, Negros Occidental">
        <?= svgIcon('pin', 12) ?> Bacolod City Service Zone
      </span>
      <?php if ($quotationRequestsEnabled): ?>
      <a class="btn btn-ghost btn-sm" style="border:1px solid var(--border);" href="<?= e(BASE_URL) ?>/quotation_requests.php">My quotation requests</a>
      <?php endif ?>
    </div>
  </div>

  <?php if ($submitError !== ''): ?>
  <div class="alert alert-danger" role="alert" style="margin-bottom:1rem;"><?= e($submitError) ?></div>
  <?php endif ?>

  <?php if (empty($savedLocation['storage_ready'])): ?>
  <div class="alert alert-danger" role="alert" style="margin-bottom:1rem;">
    Customer address setup cannot be verified because required database columns are unavailable. Booking creation is disabled until the approved database update is installed.
    <a href="<?= e(BASE_URL) ?>/customer/profile.php?setup=1">Review My Profile</a>
  </div>
  <?php elseif (empty($savedLocation['complete'])): ?>
  <div class="alert alert-warning" role="alert" style="margin-bottom:1rem;">
    Complete your Bacolod address and confirmed map pin in <a href="<?= e(BASE_URL) ?>/customer/profile.php?setup=1">My Profile</a> before submitting a request.
  </div>
  <?php endif ?>
  <?php if (!$declarationsComplete): ?>
  <div class="alert alert-warning" role="status" style="margin-bottom:1rem;">
    <strong>Customer declarations need attention.</strong>
    <?= e($declarationsMessage !== '' ? $declarationsMessage : 'Complete your age, terms, and safety declarations before submitting a request.') ?>
    <a href="<?= e(BASE_URL) ?>/customer/profile.php?setup=1">Open My Profile</a>
  </div>
  <?php endif ?>
  <?php if ($cancellationPolicyUnavailable): ?>
  <div class="alert alert-danger" role="alert" style="margin-bottom:1rem;">
    The required cancellation policy could not be verified. Requests are unavailable until it can be loaded.
  </div>
  <?php endif ?>

  <?php if ($preselectedWorkerId > 0): ?>
  <div class="alert alert-info" id="preselectedWorkerBanner" role="status" style="margin-bottom:1rem;">
    Pre-selected worker: <strong><?= e($preselectedWorkerName) ?></strong>. Select or confirm your services to verify eligibility.
    <a id="clearWorkerFilterLink" href="<?= e(BASE_URL) ?>/customer/discover.php<?= $preselectedServices ? '?services=' . e(implode(',', $preselectedServices)) : '' ?>" style="margin-left:.5rem;">Clear worker filter</a>
  </div>
  <?php endif ?>
  <?php if ($preselectedCategory > 0): ?>
  <div class="alert alert-info" role="status" style="margin-bottom:1rem;">
    Showing services in your selected category. Pick one or more specific services to compare qualified workers.
  </div>
  <?php endif ?>

  <!-- Three-stage booking progress; the step controls retain their existing behavior. -->
  <div class="booking-stepper" role="navigation" aria-label="Booking Progress">
    <button type="button" class="step-indicator active" id="stepInd1" aria-current="step" data-step-target="1">
      <div class="step-num-badge">
        <span class="step-num">1</span>
        <span class="step-check"><?= svgIcon('checkmark', 16) ?></span>
      </div>
      <div class="step-label-group">
        <span class="step-category">Step 1</span>
        <span class="step-title">Tell us what you need</span>
      </div>
    </button>
    <div class="step-connector" id="stepConn1"></div>
    <button type="button" class="step-indicator is-locked" id="stepInd2" aria-disabled="true" data-step-target="2">
      <div class="step-num-badge">
        <span class="step-num">2</span>
        <span class="step-check"><?= svgIcon('checkmark', 16) ?></span>
      </div>
      <div class="step-label-group">
        <span class="step-category">Step 2</span>
        <span class="step-title">Choose your worker</span>
      </div>
    </button>
    <div class="step-connector" id="stepConn2"></div>
    <button type="button" class="step-indicator is-locked" id="stepInd3" aria-disabled="true" data-step-target="3">
      <div class="step-num-badge">
        <span class="step-num">3</span>
        <span class="step-check"><?= svgIcon('checkmark', 16) ?></span>
      </div>
      <div class="step-label-group">
        <span class="step-category">Step 3</span>
        <span class="step-title">Review and request</span>
      </div>
    </button>
  </div>

  <!-- STEP 1: SERVICES, SCHEDULE, MAP & WORKER COMPARISON -->
  <form id="specificDiscoveryForm"
        data-api="<?= e(BASE_URL.'/api/dss.php') ?>"
        data-booking-url="<?= e(BASE_URL.'/quotation_requests.php?new=1') ?>"
        data-worker-profile-url="<?= e(BASE_URL.'/customer/worker_profile.php') ?>"
        data-cutover-enabled="<?= $quotationRequestsEnabled ? '1' : '0' ?>"
        data-preselected-worker-id="<?= (int)$preselectedWorkerId ?>"
        data-initial-lat="<?= e((string)$initialLat) ?>"
        data-initial-lng="<?= e((string)$initialLng) ?>"
        data-has-saved-pin="<?= $hasSavedPin ? '1' : '0' ?>"
        data-saved-barangay="<?= e($savedBarangay) ?>"
        data-discovery-config="<?= e(json_encode(['auto_search' => count($preselectedServices) > 0])) ?>">
    <input type="hidden" name="lat" id="discoveryLatInput" value="<?= $hasSavedPin ? e((string)$initialLat) : '' ?>">
    <input type="hidden" name="lng" id="discoveryLngInput" value="<?= $hasSavedPin ? e((string)$initialLng) : '' ?>">

    <section class="guided-step-pane active" id="guidedPane1" aria-labelledby="guidedPane1Title">
      <div class="fx-step-guide-bar" role="note">
        <span class="fx-step-guide-badge"><?= svgIcon('info', 14) ?> Step 1 of 3</span>
        <span>Pick your service &amp; location first — next you'll compare eligible workers and request an itemized quotation (no payment required yet).</span>
      </div>
      <h2 id="guidedPane1Title" class="guided-pane-title">Tell us what you need</h2>
      <p class="guided-pane-subtitle">Start with the service, then add the recipient, location, schedule, and job details.</p>

      <div class="phase2a-service-panel">
      <?php $drawerOpenOnLoad = count($preselectedServices) === 0; ?>
      <!-- Horizontal Filter Toolbar (Matching Reference Layout) -->
      <div class="step1-filter-bar discover-toolbar" style="margin-bottom:.85rem;">
        <div class="discover-toolbar-grid">
          <div class="filter-item-wrap">
             <label for="toggleServiceDrawerBtn"><?= svgIcon('wrench', 15) ?> <span>Specific services</span></label>
             <button type="button" id="toggleServiceDrawerBtn" class="form-control discover-service-trigger" aria-controls="serviceDrawerBody" aria-expanded="true">
               Hide service choices
            </button>
          </div>
          <div class="filter-item-wrap">
            <label for="discoveryDateInput"><?= svgIcon('calendar', 15) ?> <span>Preferred Date</span></label>
            <input class="form-control" type="date" name="date" id="discoveryDateInput" min="<?= date('Y-m-d') ?>">
          </div>
          <div class="filter-item-wrap">
            <label for="discoverySlotInput"><?= svgIcon('clock', 15) ?> <span>Preferred Start Time</span></label>
            <select class="form-control" name="slot" id="discoverySlotInput" data-no-combobox>
              <option value="">Choose a start time</option>
              <?php foreach($preferredStartTimes as $time): ?>
                <option value="<?= e($time) ?>"><?= e(date('g:i A', strtotime($time))) ?></option>
              <?php endforeach ?>
            </select>
          </div>
          <div class="filter-item-wrap discover-toolbar-cta">
            <button class="btn btn-primary" type="submit" id="btnFindWorkers" style="width:100%;">Find Pros</button>
          </div>
        </div>
      </div>

      <!-- Selection Summary Line -->
      <div class="discover-selection-strip">
        <div id="discoverySelectionSummary" style="font-size:.84rem;color:var(--text-secondary);">
           <strong><?= count($preselectedServices) ?></strong> <span id="discoverySelectionNoun"><?= count($preselectedServices)===1?'service':'services' ?> selected</span>
          <span id="discoverySelectedNames" style="color:var(--text-primary);font-weight:600;margin-left:.35rem;"></span>
        </div>
        <button type="button" id="discoveryClearBtn" class="btn btn-ghost btn-sm" style="border:1px solid var(--border);" <?= count($preselectedServices) ? '' : 'hidden' ?>>Clear</button>
      </div>
      </div>

      <!-- One category list reveals the exact services and their scope. -->
      <div id="serviceDrawerMotion" class="motion-disclosure-shell" <?= $drawerOpenOnLoad ? '' : 'hidden' ?>>
      <div class="guided-service-drawer" id="serviceDrawerBody" <?= $drawerOpenOnLoad ? '' : 'hidden' ?>>
        <h3 class="discovery-picker-title">Service needed</h3>
        <p class="discovery-picker-help">Open a category, then select one or more services. Check what each service includes before comparing workers.</p>
        <div style="display:flex;gap:.65rem;flex-wrap:wrap;margin-bottom:.85rem;">
          <label for="discoveryFilterInput" class="sr-only">Filter services</label>
          <input type="search" id="discoveryFilterInput" class="form-control" style="flex:1 1 240px;min-width:0;" placeholder="Search 25 services (e.g. cleaning, aircon, carpentry, painting)..." autocomplete="off">
        </div>

        <fieldset style="border:none;padding:0;margin:0;">
          <legend class="sr-only">Specific services</legend>
          <div class="discovery-categories">
            <?php foreach($catalogByCategory as $categoryId=>$group):$open=$categoryId===$preselectedCategory;foreach($group['services'] as $service){if(in_array((int)$service['id'],$preselectedServices,true))$open=true;} ?>
            <details class="discovery-category" data-category-id="<?= (int)$categoryId ?>" <?= $open?'open':'' ?>>
              <summary>
                <span class="discovery-category-title">
                  <span class="discovery-category-icon" aria-hidden="true"><?= getCategoryIconSvg($group['icon'] ?: $group['name'], 18, '', $group['name']) ?></span>
                  <span><?= e($group['name']) ?></span>
                </span>
                <span class="discovery-category-right">
                  <span class="discovery-category-count"><?= count($group['services']) ?> services</span>
                  <span class="discovery-category-chevron" aria-hidden="true">▾</span>
                </span>
              </summary>
              <div class="discovery-category-options">
                <?php foreach($group['services'] as $s):$sid=(int)$s['id'];$isChecked=in_array($sid,$preselectedServices,true);$wCount=(int)($serviceWorkerCounts[$sid]??0);$isRegulated=WorkerSpecificServiceManagement::isServiceRestrictedForRollout($pdo,$s); ?>
                <div class="discovery-service" data-service-name="<?= e(strtolower($s['name'].' '.$group['name'])) ?>">
                  <label>
                    <input type="checkbox" name="services" value="<?= $sid ?>" data-unit="<?= e($s['reference_price_unit'] ?: 'Job') ?>" data-price-lower="<?= (float)$s['reference_price_lower'] ?>" data-price-upper="<?= (float)$s['reference_price_upper'] ?>" data-reference-status="<?= e((string)$s['reference_status']) ?>" data-reference-range="<?= e($s['reference_status']==='pending_reference'?'Range pending':'₱'.number_format((float)$s['reference_price_lower'],0).'–₱'.number_format((float)$s['reference_price_upper'],0).' / '.$s['reference_price_unit']) ?>" <?= $isRegulated ? 'disabled' : ($isChecked ? 'checked' : '') ?>>
                    <span style="flex:1;min-width:0;"><?= e($s['name']) ?></span>
                    <?php if($isRegulated): ?>
                      <span class="badge badge-warning" style="font-size:.75rem;">Currently unavailable</span>
                    <?php elseif($wCount>0): ?>
                      <span class="badge badge-success" style="font-size:.75rem;"><?= $wCount ?> eligible <?= $wCount === 1 ? 'worker' : 'workers' ?></span>
                    <?php else: ?>
                      <span class="badge badge-neutral" style="font-size:.75rem;">0 eligible workers</span>
                    <?php endif ?>
                  </label>
                  <p class="discovery-service-scope"><strong>Includes:</strong> <?= e($s['description']) ?></p>
                  <p class="discovery-service-scope"><strong>Limits:</strong> <?= e($s['scope_limitations']) ?></p>
                  <div class="discovery-service-price tabular-nums">
                    <?= $s['reference_status']==='pending_reference'?'Labor price range pending':e('Labor price range: ₱'.number_format((float)$s['reference_price_lower'],0).'–₱'.number_format((float)$s['reference_price_upper'],0).' / '.$s['reference_price_unit']) ?>
                  </div>
                </div>
                <?php endforeach ?>
              </div>
            </details>
            <?php endforeach ?>
          </div>
          <p class="discovery-price-help">Worker labor quotes must stay within the approved service price range. Review the worker's final labor and material quotation before accepting.</p>
        </fieldset>
        <button type="button" class="btn btn-secondary btn-sm" id="btnDoneSelectingServices">Continue with booking details</button>
      </div>
      </div>

      <div class="discovery-view-toggle" role="group" aria-label="Worker comparison view">
        <button type="button" class="btn btn-ghost" data-discovery-view="list" aria-pressed="true">List</button>
        <button type="button" class="btn btn-ghost" data-discovery-view="map" aria-pressed="false">Map</button>
      </div>
      <!-- Split Map (Left) & Available Workers Panel (Right) -->
      <div class="guided-split-grid" data-view="list">
        <div class="card guided-map-card"><div class="phase2a-map-heading"><strong>Bacolod Service Map</strong><span>Approximate service areas</span><button type="button" id="btnExpandSpecificMap" class="btn btn-ghost btn-sm map-expand-toggle" aria-expanded="false">Expand Map</button></div>
          <div class="guided-map-frame">
            <div id="specific-map" aria-label="Service location and worker map"></div>
            <div class="map-floating-legend" aria-label="Map legend">
              <span><span class="legend-pin-dot customer"></span> Service destination</span>
              <span><span class="legend-dot online"></span> Online worker</span>
              <span><span class="legend-dot advance"></span> Offline / Advance Booking</span>
            </div>
          </div>
          <p id="specific-location-status" class="discovery-location-status" role="status" aria-live="polite"></p>
          <div id="specific-map-notice" role="status"></div>
        </div>

        <div class="card guided-workers-panel">
          <div class="guided-workers-panel-head">
            <h2 style="margin:0;font-size:1.05rem;font-weight:800;color:var(--text-primary);">Available Workers</h2>
            <div class="guided-workers-sort">
              <label for="discoverySortInput" style="font-size:.8rem;color:var(--text-muted);font-weight:600;">Sort:</label>
              <select class="form-control" id="discoverySortInput" style="width:auto;min-width:155px;padding:.38rem .65rem;font-size:.82rem;">
                <option value="recommended">Best Match</option>
                <option value="rating">Highest Rated</option>
                <option value="distance">Closest Distance</option>
              </select>
            </div>
          </div>
          <details class="p6-disclosure" id="discovery-qualification-policy" style="margin:.75rem 0;">
            <summary>What does “eligible worker” mean?</summary>
            <p>Workers shown meet FixItPro’s service-level eligibility checks for every selected service. The Verified badge refers to identity verification; it is not a guarantee of work quality or a substitute for any permit required by law. Review the worker’s service information and quotation before accepting.</p>
          </details>
          <div id="specific-results" role="status" aria-live="polite">
            <div class="discovery-result-state">
              <div class="discovery-empty-icon" aria-hidden="true"><?= svgIcon('search', 22) ?></div>
              <h3 style="margin:0;font-size:1rem;">Find matching workers</h3>
              <p style="margin:0;font-size:.86rem;color:var(--text-secondary);max-width:340px;">Complete your service details to compare eligible workers.</p>
              <ul class="discovery-empty-steps">
                <li><strong>1.</strong> Pick specific services you need</li>
                <li><strong>2.</strong> Set your destination pin on the Bacolod map</li>
                <li><strong>3.</strong> Compare ranked workers &amp; starting prices</li>
              </ul>
            </div>
          </div>
        </div>
      </div>
    </section>
  </form>

  <!-- STEP 2 & STEP 3: DETAILS + REVIEW & SUBMIT -->
  <form method="post" action="<?= e(BASE_URL) ?>/customer/discover.php" id="guidedQuotationSubmitForm" enctype="multipart/form-data" novalidate data-declarations-complete="<?= $declarationsComplete ? '1' : '0' ?>" data-cancellation-policy-unavailable="<?= $cancellationPolicyUnavailable ? '1' : '0' ?>" data-suggestions-url="<?= e(BASE_URL.'/api/appointment_suggestions.php') ?>">
    <input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>">
    <input type="hidden" name="action" value="create">
    <input type="hidden" name="request_key" value="<?= e($requestKey) ?>">
    <input type="hidden" name="worker_id" id="guidedWorkerId" value="<?= (int)$preselectedWorkerId ?>">
    <input type="hidden" data-field="services" id="guidedServicesInput" value="<?= e(implode(',', $preselectedServices)) ?>">
    <input type="hidden" name="preferred_at" id="guidedPreferredAtInput" value="">
    <input type="hidden" name="requested_at" id="guidedRequestedAtInput" value="">

    <!-- STEP 2: DETAILS & LOCATION -->
    <section class="card guided-step-pane" id="guidedPane2" style="padding:1.25rem;" aria-labelledby="guidedPane2Title">
      <div class="fx-step-guide-bar" role="note">
        <span class="fx-step-guide-badge"><?= svgIcon('info', 14) ?> Step 2 of 3</span>
        <span>Choose your preferred schedule &amp; compare workers below. Next you'll review your details before sending the quotation request.</span>
      </div>
      <div class="fx-choice-summary-strip" id="fxStep2ChoiceSummary" aria-label="Your Step 1 selections">
        <span class="fx-choice-chip" id="fxSummaryServiceChip"><?= svgIcon('wrench', 13) ?> <span>Selected service</span></span>
        <span class="fx-choice-chip" id="fxSummaryLocationChip"><?= svgIcon('pin', 13) ?> <span>Bacolod City</span></span>
        <button type="button" class="fx-choice-edit-link" onclick="document.getElementById('btnBackToStep1')?.click()">Edit Step 1</button>
      </div>
      <div style="display:flex;align-items:center;justify-content:space-between;gap:.75rem;flex-wrap:wrap;margin-bottom:1rem;">
        <div>
          <h2 id="guidedPane2Title" class="guided-pane-title">Choose your worker</h2>
          <p class="guided-pane-subtitle">Compare eligible workers and choose one. Online status does not confirm an appointment time.</p>
        </div>
        <button type="button" class="btn btn-ghost btn-sm" id="btnBackToStep1" style="border:1px solid var(--border);">← Edit details</button>
      </div>

      <div class="alert alert-info" id="step2WorkerBanner" style="margin-bottom:1rem;"></div>
      <div class="alert alert-danger" id="step2RevalidateNotice" hidden role="alert" style="margin-bottom:1rem;"></div>

      <div class="guided-details-grid">
        <div>
          <fieldset class="guided-schedule-preferences">
            <legend>Scheduling preference</legend>
            <div class="form-group">
              <label for="step2SchedulingMode">What works best for you?</label>
              <select class="form-control sr-only" id="step2SchedulingMode" name="scheduling_mode" tabindex="-1" aria-hidden="true">
                <option value="" selected disabled>Choose a scheduling preference</option>
                <option value="next_available">Earliest available</option>
                <option value="urgent">Urgent (today only)</option>
                <option value="preferred_period">Flexible Schedule — Pick a date and preferred time of day</option>
                <option value="multi_day">Multi-day project</option>
                <option value="specific">Specific Date &amp; Time — Exact date and 30-minute start time</option>
              </select>
              <div class="guided-schedule-modes" role="radiogroup" aria-label="Scheduling preference">
                <label><input type="radio" name="visible_scheduling_mode" value="next_available"><strong>Earliest available</strong><span>Find the soonest open slot, including future dates.</span></label>
                <label><input type="radio" name="visible_scheduling_mode" value="urgent"><strong>Urgent (today only)</strong><span>Online workers with enough time left in their shift. Allow at least one hour.</span></label>
                <label><input type="radio" name="visible_scheduling_mode" value="preferred_period"><strong>Flexible Schedule</strong><span>Pick a date and preferred time of day (morning, afternoon, evening, or any time).</span></label>
                <label><input type="radio" name="visible_scheduling_mode" value="specific"><strong>Specific Date &amp; Time</strong><span>Choose an exact date and 30-minute start time.</span></label>
                <label><input type="radio" name="visible_scheduling_mode" value="multi_day"><strong>Multi-day project</strong><span>Choose 2–7 workdays within one week and set hours for each visit.</span></label>
              </div>
            </div>
            <div class="guided-preference-fields" id="step2PreferredPeriodFields" hidden>
              <div class="form-group">
                <label for="step2PreferredDate">Preferred date</label>
                <input class="form-control" type="date" id="step2PreferredDate" name="preferred_date" min="<?= date('Y-m-d') ?>" disabled>
              </div>
              <div class="form-group">
                <label for="step2PreferredPeriod">Preferred time of day</label>
                <select class="form-control" id="step2PreferredPeriod" name="preferred_period" disabled>
                  <option value="anytime">Any time</option>
                  <option value="morning">Morning (before noon)</option>
                  <option value="afternoon">Afternoon (noon to before 6 PM)</option>
                  <option value="evening">Evening (6 PM to 10 PM)</option>
                </select>
              </div>
            </div>
            <p class="guided-schedule-help" id="step2SchedulingHelp">Choose a preferred date and 30-minute start time. We’ll check the worker’s full appointment availability before confirmation.</p>
            <button type="button" class="btn btn-ghost btn-sm" id="btnFindAppointmentSuggestions">Find appointment times</button>
            <work-days id="guidedWorkDays" data-guided hidden data-today="<?= date('Y-m-d') ?>"></work-days>
            <div id="step2AppointmentSuggestions" class="guided-appointment-suggestions" role="status" aria-live="polite" hidden></div>
          </fieldset>

          <fieldset class="card" style="padding:.9rem 1rem;margin:0 0 1rem;background:var(--bg-secondary);border:1px solid var(--border);">
            <legend style="font-weight:700;font-size:1rem;padding:0 .35rem;">Selected Services &amp; Quantities</legend>
            <div id="step2QuantitiesList"></div>
          </fieldset>

          <div class="form-group">
            <label for="step2Notes">Job Description &amp; Instructions (at least 5 words) *</label>
            <textarea class="form-control" name="description" id="step2Notes" rows="3" minlength="20" maxlength="2000" required placeholder="Describe the specific work needed, room/area size, fixtures, or access instructions..."></textarea>
            <small style="color:var(--text-muted);">At least 5 words required.</small>
          </div>

          <div class="form-group" style="margin-bottom:1rem;">
            <label for="step2JobPhoto" style="display:flex;align-items:center;gap:6px;">
              <?= svgIcon('camera', 16) ?> Problem Photo <span style="font-weight:400;color:var(--text-muted);">(Optional)</span>
            </label>
            <input type="file" id="step2JobPhoto" name="job_photo" form="guidedQuotationSubmitForm" accept="image/jpeg,image/png,image/webp" class="form-control" style="padding:.5rem;">
            <small style="display:block;color:var(--text-muted);margin-top:.25rem;">Optional. Attach a photo of the repair area (JPG, PNG, or WebP, max 5 MB) to help the worker quote accurately.</small>
            <div id="step2JobPhotoError" class="alert alert-danger" hidden role="alert" style="margin-top:.5rem;padding:.5rem .75rem;font-size:.82rem;"></div>
            <div id="step2JobPhotoPreview" hidden style="margin-top:.5rem;align-items:center;gap:.75rem;padding:.6rem .75rem;border:1px solid var(--border);border-radius:12px;background:var(--bg-secondary);">
              <img id="step2JobPhotoThumb" src="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 1 1'/%3E" alt="Job photo preview" style="width:56px;height:56px;border-radius:8px;object-fit:cover;border:1px solid var(--border);flex-shrink:0;">
              <div style="flex:1;min-width:0;">
                <div id="step2JobPhotoName" style="font-size:.85rem;font-weight:600;color:var(--text-primary);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"></div>
                <div id="step2JobPhotoSize" style="font-size:.75rem;color:var(--text-muted);font-variant-numeric:tabular-nums;"></div>
              </div>
              <button type="button" id="btnRemoveStep2JobPhoto" class="btn btn-ghost btn-sm" style="color:var(--color-danger);">Remove</button>
            </div>
          </div>
          <style>#step2JobPhotoPreview:not([hidden]) { display: flex; }</style>

          <div id="step2SpecificDateTimeRow" class="guided-preference-fields" hidden>
            <div class="form-group">
              <label for="step2DatePicker">Selected Appointment Date *</label>
              <input class="form-control" type="date" id="step2DatePicker" min="<?= date('Y-m-d') ?>" required>
            </div>
            <div class="form-group">
              <label for="step2SlotPicker">Preferred Start Time * (Worker availability checked after selection)</label>
              <select class="form-control" id="step2SlotPicker" required>
                <option value="">Choose a time slot</option>
                <?php foreach($preferredStartTimes as $time): ?>
                  <option value="<?= e($time) ?>"><?= e(date('g:i A', strtotime($time))) ?></option>
                <?php endforeach ?>
              </select>
            </div>
          </div>

          <div style="display:grid;grid-template-columns:1fr 1fr;gap:.75rem;">
            <div class="form-group">
              <label for="step2Barangay">Barangay *</label>
              <select class="form-control" name="barangay" id="step2Barangay" required>
                <option value="">Select Bacolod barangay</option>
                <?php foreach(customerProfileBarangays() as $brgy): ?>
                  <option value="<?= e($brgy) ?>" <?= $savedBarangay === $brgy ? 'selected' : '' ?>><?= e($brgy) ?></option>
                <?php endforeach ?>
              </select>
            </div>
            <div class="form-group">
              <label for="step2Street">Street *</label>
              <input class="form-control" name="street" id="step2Street" value="<?= e($addrParts['street'] ?? '') ?>" maxlength="160" required placeholder="e.g. Lacson Street">
            </div>
          </div>

          <div class="form-group">
            <label for="step2Landmark">House / Landmark *</label>
            <input class="form-control" name="house_or_landmark" id="step2Landmark" value="<?= e($savedLandmark) ?>" maxlength="160" required placeholder="e.g. Unit 2B, near corner plaza">
          </div>

          <div class="form-group">
            <label for="step2RecipientType">Service Recipient *</label>
            <select class="form-control" name="recipient_mode" id="step2RecipientType" required>
              <option value="" selected disabled>Choose who will receive the service</option>
              <option value="self">Myself (Account holder)</option>
              <option value="adult">Authorized adult recipient</option>
            </select>
          </div>
          <div id="step2OtherRecipientFields" style="display:none;grid-template-columns:1fr 1fr;gap:.75rem;">
            <div class="form-group"><label for="step2RecipientName">Recipient Name *</label><input class="form-control" name="recipient_name" id="step2RecipientName" maxlength="100"></div>
            <div class="form-group"><label for="step2RecipientPhone">Recipient Phone *</label><input class="form-control" name="recipient_phone" id="step2RecipientPhone" maxlength="20"></div>
            <label class="guided-recipient-consent"><input type="checkbox" name="recipient_consent" id="step2RecipientConsent" value="1"> I confirm the adult recipient's status, consent and permission to arrange this service.</label>
          </div>
        </div>

        <div class="card" style="padding:1rem;background:var(--bg-secondary);">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:.5rem;flex-wrap:wrap;margin-bottom:.25rem;">
            <h3 class="guided-pin-heading" style="margin:0;">Service Destination Pin</h3>
            <button type="button" id="btnExpandDestMap" class="btn btn-ghost btn-sm map-expand-toggle" aria-expanded="false">Expand Map</button>
          </div>
          <p id="destinationMapHelp" class="guided-field-hint" style="margin:0 0 .6rem;">Check that the pin marks the exact service address. The blue circle shows how accurate your device location is. For someone else, use the recipient’s address. To place the pin with a keyboard, focus the map, move with the arrow keys and choose Place pin at map center.</p>
          <div id="step3DestMap" aria-label="Service destination map" aria-describedby="destinationMapHelp"></div>
          <small id="step2PinAutofillStatus" class="guided-field-hint" role="status" aria-live="polite" style="display:block;margin-top:.45rem;"></small>
          <button type="button" id="placeDestinationPin" class="btn btn-ghost btn-sm" style="margin-top:.6rem;">Place pin at map center</button>
          <input type="hidden" name="lat" id="step2LatInput" value="<?= $hasSavedPin ? e((string)$initialLat) : '' ?>">
          <input type="hidden" name="lng" id="step2LngInput" value="<?= $hasSavedPin ? e((string)$initialLng) : '' ?>">

          <label class="guided-pin-confirm">
            <input type="checkbox" name="pin_confirmed" id="step2PinConfirmed" value="1" <?= $hasSavedPin ? 'checked' : '' ?> required style="margin-top:.2rem;accent-color:var(--color-primary);">
            <span>I confirm this pin marks the service destination in Bacolod City.</span>
          </label>
          <details class="p6-disclosure" id="booking-privacy-policy" style="margin-top:.85rem;">
            <summary>How we use your booking and location details</summary>
            <p>Your service address, destination pin, recipient contact and job details are shared with your selected worker and authorized FixItPro administrators to coordinate this booking. Live worker location is available to booking participants only during an eligible active travel session. <a href="<?= e(BASE_URL) ?>/privacy.php">Read the Privacy Policy</a>.</p>
          </details>
        </div>
      </div>

      <div class="guided-step-footer">
        <span class="guided-field-hint">These times are preliminary. An appointment is reserved only after you accept the worker's quotation.</span>
      </div>
    </section>

    <!-- STEP 3: REVIEW & SUBMIT -->
    <section class="card guided-step-pane" id="guidedPane3" style="padding:1.25rem;" aria-labelledby="guidedPane3Title">
      <div style="margin-bottom:1rem;">
        <h2 id="guidedPane3Title" class="guided-pane-title">Review and request quotation</h2>
        <p class="guided-pane-subtitle">Check the details the worker will receive before you send your request.</p>
      </div>

      <div class="guided-review-grid">
        <div class="guided-review-box">
          <h3>Selected Services</h3>
          <div id="step3ReviewServices"></div>
        </div>
        <div class="guided-review-box">
          <h3>Selected Worker</h3>
          <div id="step3ReviewWorker"></div>
        </div>
        <div class="guided-review-box">
          <h3>Schedule &amp; Destination</h3>
          <div id="step3ReviewSchedule"></div>
        </div>
      </div>

      <div class="guided-review-box" style="margin-bottom:1rem;">
        <h3>Job Description</h3>
        <p id="step3ReviewNotes" style="margin:0;font-size:.9rem;color:var(--text-primary);"></p>
        <p id="step3ReviewPhoto" style="margin:.45rem 0 0;font-size:.84rem;color:var(--text-secondary);" hidden></p>
      </div>
      <p class="guided-schedule-help">Final labor charges and applicable material costs will be provided in the worker's quotation for your approval. Requesting a quotation does not reserve an appointment or require payment.</p>
      <?php if ($cancellationPolicy): ?>
      <section class="booking-policy-card" aria-labelledby="specificCancellationPolicyTitle">
        <div class="booking-policy-header">
          <div class="booking-policy-title-wrap">
            <span class="booking-policy-icon-badge" aria-hidden="true"><?= svgIcon('shield', 18) ?></span>
            <h3 id="specificCancellationPolicyTitle" class="booking-policy-title">Cancellation, no-show and rescheduling</h3>
          </div>
          <span class="booking-policy-version-badge" title="Active policy version">v<?= e($cancellationPolicy['version']) ?></span>
        </div>
        <p id="specificCancellationPolicySummary" class="booking-policy-summary"><?= e($cancellationPolicy['summary']) ?></p>
        <details class="p6-disclosure">
          <summary>Read policy details</summary>
          <div style="white-space:pre-wrap;"><?= e($cancellationPolicy['policy_text']) ?></div>
        </details>
        <div class="booking-policy-link-row">
          <a href="<?= e(BASE_URL) ?>/terms.php?policy_version=<?= rawurlencode($cancellationPolicy['version']) ?>" target="_blank" rel="noopener" class="booking-policy-link">
            <span class="booking-policy-link-icon" aria-hidden="true"><?= svgIcon('document', 14) ?></span>
            <span>Open full cancellation policy</span>
            <span class="policy-link-ext">(opens in a new tab)</span>
          </a>
        </div>
        <input type="hidden" name="cancellation_policy_version" value="<?= e($cancellationPolicy['version']) ?>">
        <label for="specificCancellationAgreement" class="checkbox-label booking-policy-agreement-wrap">
          <input type="checkbox" id="specificCancellationAgreement" name="cancellation_policy_agreed" value="1" class="booking-policy-checkbox" required aria-required="true" aria-describedby="specificCancellationPolicySummary">
          <span class="booking-policy-label-text">I have read and agree to the booking cancellation policy.</span>
        </label>
      </section>
      <?php endif ?>

      <h3 class="guided-next-heading">What happens next?</h3>
      <div class="phase2a-review-process" aria-label="What happens next">
        <span><b>1</b> Worker reviews your request</span>
        <span><b>2</b> Receive an itemized quotation</span>
        <span><b>3</b> Accept the quotation to confirm</span>
      </div>

      <div class="alert alert-danger" id="step3SubmitError" hidden role="alert" style="margin-bottom:1rem;"></div>
      <?php if (!$declarationsComplete): ?>
      <div class="alert alert-warning" role="status" style="margin-bottom:1rem;">
        <strong>Complete your profile declarations first:</strong> Submitting requires confirming your customer declarations in <a href="<?= e(BASE_URL) ?>/customer/profile.php?setup=1">My Profile</a>.
      </div>
      <?php endif ?>

      <div class="guided-step-footer form-actions-bar is-sticky-mobile">
        <button type="button" class="btn btn-ghost" id="btnEditServiceDetails" style="border:1px solid var(--border);">← Edit details</button>
        <button type="button" class="btn btn-ghost" id="btnBackToStep2" style="border:1px solid var(--border);">← Change worker</button>
        <button type="submit" class="btn btn-primary" id="btnSubmitQuotationRequest" <?= ($quotationRequestsEnabled && $declarationsComplete && !$cancellationPolicyUnavailable) ? '' : 'disabled' ?>>Request Quotation</button>
      </div>
    </section>
  </form>
  <?php include __DIR__.'/../includes/worker_profile_modal.php'; ?>
</div>

<script id="discoveryConfig" type="application/json"><?= json_encode(['auto_search' => count($preselectedServices) > 0, 'boundary' => getBacolodBoundaryPolygon(), 'barangays' => getBacolodBarangayCoordinates()], JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script type="application/x-fixitpro-shell-dependency" src="<?= e(BASE_URL) ?>/assets/vendor/leaflet/leaflet.js"></script>
<script type="application/x-fixitpro-shell-dependency" src="<?= e(BASE_URL) ?>/assets/js/service_area.js"></script>
<script type="application/x-fixitpro-shell-dependency" src="<?= e(BASE_URL) ?>/assets/js/map_controller.js?v=<?= filemtime(__DIR__.'/../assets/js/map_controller.js') ?>"></script>
<script type="application/x-fixitpro-shell-dependency" src="<?= e(BASE_URL) ?>/assets/js/disclosure_motion.js?v=<?= filemtime(__DIR__.'/../assets/js/disclosure_motion.js') ?>"></script>
<script type="application/x-fixitpro-shell-dependency" src="<?= e(BASE_URL) ?>/assets/js/pin_autofill.js?v=<?= filemtime(__DIR__.'/../assets/js/pin_autofill.js') ?>"></script>
<script type="application/x-fixitpro-shell-dependency" src="<?= e(BASE_URL) ?>/assets/js/worker_profile_modal.js?v=<?= filemtime(__DIR__.'/../assets/js/worker_profile_modal.js') ?>"></script>
<script type="application/x-fixitpro-shell-dependency" src="<?= e(BASE_URL) ?>/assets/js/specific_discovery.js?v=<?= filemtime(__DIR__.'/../assets/js/specific_discovery.js') ?>"></script>
<script type="application/x-fixitpro-shell-page">(() => { const cleanup = window.FixItDiscoveryMount(); window.FixItShellPage = { unmount: cleanup }; })();</script>
<?php include __DIR__.'/../includes/footer.php';
