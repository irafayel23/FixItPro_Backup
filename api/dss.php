<?php
/**
 * DSS Agent — Worker Ranking API
 * GET /api/dss.php?lat=XX&lng=XX&category=X
 *
 * Scoring formula:
 *   score = (rating × 0.4) + (proximity × 0.4) + (availability × 0.2)
 *
 * Public discovery only uses a worker-defined saved service-area location.
 * Booking-specific live GPS is served separately after travel starts.
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/classes/AppointmentValidator.php';
require_once __DIR__ . '/../includes/classes/WorkerRecommendationRanker.php';
require_once __DIR__ . '/../includes/worker_profile_workflows.php';
require_once __DIR__ . '/../includes/classes/WorkerCategoryEligibilityService.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteReviewService.php';

// Public exploration is allowed for discovery; private phone numbers are redacted for guests.

ob_start();
header('Content-Type: application/json');
header('Cache-Control: no-store');
$pdo = getDB();
$dssRevFilter = SpecificQuoteReviewService::publishedWorkerReviewSql($pdo);
$dssRevFilterR = SpecificQuoteReviewService::publishedWorkerReviewSql($pdo, 'r');

// Booking cards intentionally omit review details. Load them only when a
// customer opens one worker's profile modal, using the same visible-review
// rules as the full public profile page.
if (($_GET['view'] ?? '') === 'reviews') {
    $rawWorkerId = $_GET['worker_id'] ?? null;
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || !is_string($rawWorkerId)
        || !preg_match('/^[1-9][0-9]*$/D', $rawWorkerId)) {
        http_response_code(400);
        echo json_encode(['error'=>'Choose a valid worker.']);
        exit;
    }
    $workerId = (int)$rawWorkerId;
    $visible = $pdo->prepare("SELECT 1 FROM users
        WHERE id=? AND role='worker' AND is_active=1 AND is_verified=1
          AND email_verified_at IS NOT NULL LIMIT 1");
    $visible->execute([$workerId]);
    if (!$visible->fetchColumn()) {
        http_response_code(404);
        echo json_encode(['error'=>'Worker not found.']);
        exit;
    }
    $ratings = $pdo->prepare("SELECT COUNT(*) AS review_count,
        ROUND(AVG(rating), 2) AS avg_rating,
        ROUND(AVG(punctuality_rating), 1) AS punctuality,
        ROUND(AVG(quality_rating), 1) AS quality,
        ROUND(AVG(communication_rating), 1) AS communication
        FROM reviews WHERE worker_id=? AND {$dssRevFilter}");
    $ratings->execute([$workerId]);
    $summary = $ratings->fetch(PDO::FETCH_ASSOC);
    $recent = $pdo->prepare("SELECT r.rating, r.comment, r.created_at, u.name AS customer_name
        FROM reviews r JOIN users u ON u.id=r.customer_id
        WHERE r.worker_id=? AND {$dssRevFilterR} AND TRIM(COALESCE(r.comment,''))<>''
        ORDER BY r.created_at DESC, r.id DESC LIMIT 3");
    $recent->execute([$workerId]);
    if (ob_get_length()) ob_clean();
    echo json_encode([
        'review_count'=>(int)$summary['review_count'],
        'avg_rating'=>$summary['avg_rating'] === null ? null : (float)$summary['avg_rating'],
        'review_breakdown'=>[
            'punctuality'=>$summary['punctuality'] === null ? null : (float)$summary['punctuality'],
            'quality'=>$summary['quality'] === null ? null : (float)$summary['quality'],
            'communication'=>$summary['communication'] === null ? null : (float)$summary['communication'],
        ],
        'recent_reviews'=>$recent->fetchAll(PDO::FETCH_ASSOC),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Location-aware browser requests put private coordinates in the body to
// keep them out of access-log URLs. Keep legacy GET discovery compatible.
$locationInput = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? $_POST : $_GET;
$rawLat = $locationInput['lat'] ?? null;
$rawLng = $locationInput['lng'] ?? null;
$isOutsideBacolod = false;
// Missing both coordinates is citywide browsing, not a confirmed service destination.
$lat = BACOLOD_LAT;
$lng = BACOLOD_LNG;
if ($rawLat !== null || $rawLng !== null) {
    $valid = serviceCoordinatesValid($rawLat, $rawLng);
    $inside = $valid && isWithinBacolodBoundary($rawLat, $rawLng);
    if (!$inside) {
        http_response_code($valid ? 422 : 400);
        echo json_encode(['success'=>false, 'workers'=>[], 'count'=>0,
            'outside_service_area'=>$valid, 'error'=>$valid ? 'Choose a service location inside Bacolod City.' : 'Provide valid latitude and longitude together.']);
        exit;
    }
    $lat = (float)$rawLat; $lng = (float)$rawLng;
}

if (array_key_exists('services',$_GET)) {
    requireLogin(ROLE_CUSTOMER);
    require_once __DIR__.'/../includes/classes/SpecificServiceDiscovery.php';
    try { $result=SpecificServiceDiscovery::search($pdo,['work_days'=>$_POST['work_days']??null]+$_GET,$lat,$lng); }
    catch(DomainException|InvalidArgumentException $e){http_response_code(422);$result=['workers'=>[],'count'=>0,'error'=>$e->getMessage()];}
    if(ob_get_length())ob_clean();echo json_encode($result,JSON_UNESCAPED_UNICODE);exit;
}
foreach (['sort','categories','category','date','slot','time_slot','duration_hours','available','is_available','view'] as $key) {
    if (isset($_GET[$key]) && !is_string($_GET[$key])) { http_response_code(400); echo json_encode(['error'=>'Invalid search filters.','workers'=>[]]); exit; }
}
$cardsOnly = ($_GET['view'] ?? '') === 'cards';
$profileOnly = ($_GET['view'] ?? '') === 'profile';
$profileWorkerId = 0;
if ($profileOnly) {
    $rawWorkerId = $_GET['worker_id'] ?? null;
    if (!is_string($rawWorkerId) || !preg_match('/^[1-9][0-9]*$/D', $rawWorkerId)) {
        http_response_code(400);
        echo json_encode(['error'=>'Choose a valid worker.','workers'=>[]]);
        exit;
    }
    $profileWorkerId = (int)$rawWorkerId;
}
try { $requestedDuration = BookingPricing::estimatedDuration($_GET['duration_hours'] ?? 2); }
catch (InvalidArgumentException $e) { http_response_code(400); echo json_encode(['error'=>$e->getMessage(),'workers'=>[]]); exit; }
$sortMode = strtolower(trim($_GET['sort'] ?? 'recommended'));
$allowedSorts = ['recommended', 'rating', 'distance', 'price_low', 'price_high'];
if (!in_array($sortMode, $allowedSorts, true)) {
    $sortMode = 'recommended';
}

$reqDate = trim($_GET['date'] ?? '');
$reqSlot = trim($_GET['slot'] ?? ($_GET['time_slot'] ?? ''));
if (($reqDate !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $reqDate) || date('Y-m-d', strtotime($reqDate)) !== $reqDate))
    || ($reqSlot !== '' && $reqSlot !== 'immediate' && !in_array($reqSlot, AppointmentValidator::STANDARD_SLOTS, true))
    || ($reqSlot !== '' && $reqSlot !== 'immediate' && $reqDate === '')) {
    http_response_code(400); echo json_encode(['error'=>'Choose a valid date and standard appointment time.','workers'=>[]]); exit;
}


// Build query — filter by categories if provided, otherwise return all eligible verified Bacolod workers
$cats = $_GET['categories'] ?? ($_GET['category'] ?? '');
if ($cats !== '' && !preg_match('/^\d+(,\d+)*$/D', $cats)) { http_response_code(400); echo json_encode(['error'=>'Invalid service filter.','workers'=>[]]); exit; }
$catIds = array_values(array_unique(array_filter(array_map('intval', explode(',', $cats)))));

$schemaReady = function_exists('workerEligibilitySchemaReady') && workerEligibilitySchemaReady($pdo);
$specificCutover = BookingPricing::specificQuoteEnabled($pdo);
$statusClause = $schemaReady ? "AND ws.status = 'eligible'" : "";

$params = [];
if ($specificCutover) {
    if (!empty($catIds)) {
        $placeholders = implode(',', array_fill(0, count($catIds), '?'));
        $joinWs = "JOIN worker_specific_services ws ON ws.worker_id = wp.id AND ws.approval_status = 'approved' AND ws.is_active = 1 AND ws.starting_price IS NOT NULL AND ws.starting_price > 0
                   JOIN service_catalog dss_svc ON dss_svc.id = ws.service_id AND dss_svc.is_active = 1 AND dss_svc.available_for_new_bookings = 1 AND ws.starting_price_unit = dss_svc.reference_price_unit AND dss_svc.category_id IN ($placeholders)
                   JOIN categories dss_category ON dss_category.id = dss_svc.category_id AND dss_category.is_active = 1";
        $matchedSkillsSelect = "COUNT(DISTINCT dss_svc.id) AS matched_skills_count, MIN(dss_category.id) AS matched_category_id";
        $params = $catIds;
    } else {
        $joinWs = "JOIN worker_specific_services ws ON ws.worker_id = wp.id AND ws.approval_status = 'approved' AND ws.is_active = 1 AND ws.starting_price IS NOT NULL AND ws.starting_price > 0
                   JOIN service_catalog dss_svc ON dss_svc.id = ws.service_id AND dss_svc.is_active = 1 AND dss_svc.available_for_new_bookings = 1 AND ws.starting_price_unit = dss_svc.reference_price_unit
                   JOIN categories dss_category ON dss_category.id = dss_svc.category_id AND dss_category.is_active = 1";
        $matchedSkillsSelect = "COUNT(DISTINCT dss_svc.id) AS matched_skills_count, MIN(dss_category.id) AS matched_category_id";
    }
} elseif (!empty($catIds)) {
    $placeholders = implode(',', array_fill(0, count($catIds), '?'));
    $joinWs = "JOIN worker_services ws ON ws.worker_id = wp.id AND ws.category_id IN ($placeholders) $statusClause
               JOIN categories dss_category ON dss_category.id=ws.category_id AND dss_category.is_active=1";
    $matchedSkillsSelect = "COUNT(DISTINCT dss_category.id) AS matched_skills_count, MIN(dss_category.id) AS matched_category_id";
    $params = $catIds;
} else {
    $joinWs = "LEFT JOIN worker_services ws ON ws.worker_id = wp.id $statusClause";
    $joinWs .= " LEFT JOIN categories dss_category ON dss_category.id=ws.category_id AND dss_category.is_active=1";
    $matchedSkillsSelect = "COUNT(DISTINCT dss_category.id) AS matched_skills_count, MIN(dss_category.id) AS matched_category_id";
}

// ── Visibility filter ─────────────────────────────────────────
// Only a valid saved public service-area pin is used; home/live GPS is never a fallback.
// is_available is NO LONGER a visibility gate — it only affects the DSS score and status badge.
// The optional ?available=1 query param is kept for backwards compatibility.
$availFilter = $_GET['available'] ?? ($_GET['is_available'] ?? '');
$whereAvail  = ($availFilter === '1') ? "AND wp.is_available = 1" : "";
$whereWorker = $profileOnly ? 'AND u.id = ?' : '';
if ($profileOnly) $params[] = $profileWorkerId;

$sql = "
    SELECT u.id, wp.id AS profile_id, u.name, u.avatar,
           wp.bio, wp.minimum_billable_hours,
           COALESCE((SELECT ROUND(AVG(r.rating), 2) FROM reviews r WHERE r.worker_id = u.id AND {$dssRevFilterR}), wp.avg_rating, 0.00) AS avg_rating,
           (SELECT COUNT(*) FROM bookings b WHERE b.worker_id = u.id AND b.status = 'completed') AS total_jobs,
           wp.is_available,
           wp.accepts_advance_booking,
           wp.service_lat, wp.service_lng,
           wp.service_radius_km,
           wp.experience_years, wp.certifications, wp.availability_note,
           u.is_verified,
           EXISTS(
               SELECT 1 FROM bookings b
               WHERE b.worker_id = u.id
                 AND b.status IN ('arrived', 'in_progress')
           ) AS is_busy,
           $matchedSkillsSelect,
           (SELECT COUNT(*) FROM reviews WHERE worker_id = u.id AND {$dssRevFilter}) AS review_count
    FROM users u
    JOIN worker_profiles wp ON wp.user_id = u.id
    $joinWs
    WHERE u.role='worker' AND u.is_active = 1 AND u.is_verified = 1 AND u.email_verified_at IS NOT NULL
      AND wp.service_lat IS NOT NULL AND wp.service_lng IS NOT NULL
      $whereAvail
      $whereWorker
    GROUP BY u.id
    HAVING matched_skills_count > 0
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$workers = $stmt->fetchAll();

// Resolve each service independently before choosing a worker's displayed rate.
// A stored eligible status can become invalid when a credential expires.
$eligibleServicesByProfile = [];
if ($workers) {
    $profileIds = array_values(array_unique(array_map(static fn($worker) => (int)$worker['profile_id'], $workers)));
    $profilePlaceholders = implode(',', array_fill(0, count($profileIds), '?'));
    $eligibilityDate = $reqDate !== '' ? $reqDate : date('Y-m-d');
    if ($specificCutover) {
        require_once __DIR__ . '/../includes/classes/WorkerSpecificServiceManagement.php';
        $specificManager = new WorkerSpecificServiceManagement($pdo);
        $servicesStmt = $pdo->prepare("SELECT ws.worker_id, sc.id AS service_id, sc.name AS service_name, sc.category_id, c.name AS category_name, c.icon, ws.starting_price, ws.starting_price_unit
            FROM worker_specific_services ws
            JOIN service_catalog sc ON sc.id = ws.service_id AND sc.is_active = 1 AND sc.available_for_new_bookings = 1 AND ws.starting_price IS NOT NULL AND ws.starting_price > 0 AND ws.starting_price_unit = sc.reference_price_unit
            JOIN categories c ON c.id = sc.category_id AND c.is_active = 1
            WHERE ws.worker_id IN ($profilePlaceholders) AND ws.approval_status = 'approved' AND ws.is_active = 1
            ORDER BY ws.worker_id, c.id, sc.id");
        $servicesStmt->execute($profileIds);
        foreach ($servicesStmt->fetchAll(PDO::FETCH_ASSOC) as $service) {
            $profileId = (int)$service['worker_id'];
            $serviceId = (int)$service['service_id'];
            if (!$specificManager->eligibility($profileId, $serviceId, true, $eligibilityDate)['eligible']) continue;
            $eligibleServicesByProfile[$profileId][$serviceId] = [
                'id' => $serviceId,
                'service_id' => $serviceId,
                'category_id' => (int)$service['category_id'],
                'name' => $service['service_name'],
                'category_name' => $service['category_name'],
                'icon' => $service['icon'],
                'starting_price' => (float)$service['starting_price'],
                'starting_price_unit' => $service['starting_price_unit'],
                'hourly_rate' => 0.0,
            ];
        }
        $requestedCategories = array_fill_keys($catIds, true);
        $eligibleWorkers = [];
        foreach ($workers as $worker) {
            $services = $eligibleServicesByProfile[(int)$worker['profile_id']] ?? [];
            $matches = $catIds
                ? array_filter($services, static fn(array $svc): bool => isset($requestedCategories[$svc['category_id']]))
                : $services;
            if (!$matches) continue;
            $selected = reset($matches);
            $worker['matched_category_id'] = $selected['category_id'];
            $worker['matched_skills_count'] = count($matches);
            $worker['hourly_rate'] = 0.0;
            $eligibleWorkers[] = $worker;
        }
        $workers = $eligibleWorkers;
    } else {
        $serviceStatusClause = $schemaReady ? "AND ws.status='eligible'" : '';
        $servicesStmt = $pdo->prepare("SELECT ws.worker_id, c.id AS category_id, c.name, c.icon, ws.hourly_rate
            FROM worker_services ws JOIN categories c ON c.id=ws.category_id AND c.is_active=1
            WHERE ws.worker_id IN ($profilePlaceholders) $serviceStatusClause AND ws.hourly_rate>0
            ORDER BY ws.worker_id, c.id");
        $servicesStmt->execute($profileIds);
        // Discovery is read-only; reuse repeated category/profile lookups within this request.
        $eligibilityService = $schemaReady ? new WorkerCategoryEligibilityService($pdo, null, true) : null;
        foreach ($servicesStmt->fetchAll() as $service) {
            $profileId = (int)$service['worker_id'];
            $categoryId = (int)$service['category_id'];
            if ($eligibilityService && !$eligibilityService->evaluateCategoryEligibility($profileId, $categoryId, $eligibilityDate)['eligible']) continue;
            $eligibleServicesByProfile[$profileId][$categoryId] = [
                'id'=>$categoryId, 'name'=>$service['name'], 'icon'=>$service['icon'],
                'hourly_rate'=>(float)$service['hourly_rate'],
            ];
        }
        $requestedCategories = array_fill_keys($catIds, true);
        $eligibleWorkers = [];
        foreach ($workers as $worker) {
            $services = $eligibleServicesByProfile[(int)$worker['profile_id']] ?? [];
            $matches = $catIds ? array_intersect_key($services, $requestedCategories) : $services;
            if (!$matches) continue;
            $selected = reset($matches);
            $worker['matched_category_id'] = $selected['id'];
            $worker['matched_skills_count'] = count($matches);
            $worker['hourly_rate'] = $selected['hourly_rate'];
            $eligibleWorkers[] = $worker;
        }
        $workers = $eligibleWorkers;
    }
}

// ── Haversine distance ──────────────────────────────────────
if (!function_exists('haversine')) {
    function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float {
        $R = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat/2)**2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng/2)**2;
        return $R * 2 * atan2(sqrt($a), sqrt(1-$a));
    }
}

// ── Score each worker ────────────────────────────────────────
// Bacolod City exclusive service zone: workers accept jobs anywhere in the city boundary
$scored = [];
$cityCoverageKm = 25.0; // Bacolod City extent

$wRating = defined('DSS_WEIGHT_RATING') ? (float)DSS_WEIGHT_RATING : 0.40;
$wProx   = defined('DSS_WEIGHT_PROXIMITY') ? (float)DSS_WEIGHT_PROXIMITY : 0.40;
$wAvail  = defined('DSS_WEIGHT_AVAILABILITY') ? (float)DSS_WEIGHT_AVAILABILITY : 0.20;
$bayesianM = defined('DSS_BAYESIAN_M') ? (float)DSS_BAYESIAN_M : 3.0;
$bayesianPrior = defined('DSS_BAYESIAN_PRIOR') ? (float)DSS_BAYESIAN_PRIOR : 3.5;

$isFutureAppointment = WorkerRecommendationRanker::isFutureAppointment($reqDate);
$availabilityBasis = $isFutureAppointment ? 'future_appointment' : ($reqDate !== '' ? 'same_day_presence' : 'current_presence');
$availabilityExplanation = $isFutureAppointment
    ? (($reqSlot !== '' && $reqSlot !== 'immediate') ? 'Selected future appointment is eligible; current online status does not affect these points.' : 'At least one start time is eligible on the selected future date; current online status does not affect these points.')
    : ($reqDate !== '' ? 'Points reflect current online and busy status, after schedule eligibility checks.' : 'Points reflect current online and busy status; no appointment has been selected.');
$today = date('Y-m-d');
$previewCategories = [];
foreach ($workers as $worker) {
    if ($reqDate !== '' || ($worker['is_available'] && !$worker['is_busy'])) {
        $previewCategories[(int)$worker['id']] = (int)$worker['matched_category_id'];
    }
}
$appointmentValidator = (new AppointmentValidator($pdo))->forSlotPreview(
    $previewCategories, $reqDate === '' ? [$today] : [$today, $reqDate]
);
// Request-local memoization only: never reused by booking/acceptance transactions.
$appointmentChecks = [];
$appointmentEligible = static function(array $worker, string $at) use ($appointmentValidator, &$appointmentChecks, $requestedDuration, $lat, $lng): bool {
    $key = $worker['id'].':'.$worker['matched_category_id'].':'.$at;
    if (!array_key_exists($key, $appointmentChecks)) {
        $appointmentChecks[$key] = $appointmentValidator->validateAppointment((int)$worker['id'], $at, [
            'for_slot_view'=>true, 'category_id'=>(int)$worker['matched_category_id'],
            'estimated_duration_hours'=>$requestedDuration, 'lat'=>$lat, 'lng'=>$lng
        ])['valid'];
    }
    return $appointmentChecks[$key];
};

foreach ($workers as $w) {
    $savedLocationValid = $w['service_lat'] !== null && $w['service_lng'] !== null
        && isWithinBacolodBoundary((float)$w['service_lat'], (float)$w['service_lng']);

    if (!$savedLocationValid) {
        continue;
    }

    $isOnline = (bool)$w['is_available'];
    $acceptsAdvanceBooking = $w['accepts_advance_booking'] !== null
        ? (bool)$w['accepts_advance_booking']
        : null;
    if (!AppointmentValidator::isBookableByAvailability($isOnline, $acceptsAdvanceBooking)) {
        continue;
    }

    // Schedule Paradox Filter: Ensure worker is actively available for the selected appointment slot
    if (!empty($reqDate) && !empty($reqSlot) && $reqSlot !== 'immediate') {
        $slotTime = strlen($reqSlot) === 5 ? ($reqSlot . ':00') : $reqSlot;
        $scheduledAt = $reqDate . ' ' . $slotTime;
        if (!$appointmentEligible($w, $scheduledAt)) {
            continue; // Exclude worker due to conflict, past time, or unavailability
        }
    }

    if ($reqDate !== '' && ($reqSlot === '' || $reqSlot === 'immediate')) {
        $hasSlot = false;
        foreach (AppointmentValidator::STANDARD_SLOTS as $time) {
            if ($appointmentEligible($w, $reqDate.' '.$time.':00')) { $hasSlot=true; break; }
        }
        if (!$hasSlot) continue;
    }

    $mapLat = (float)$w['service_lat'];
    $mapLng = (float)$w['service_lng'];
    $locationType = 'saved';

    $dist = haversine($lat, $lng, $mapLat, $mapLng);

    // Legacy radius is retained as data, never a citywide eligibility gate.
    $radiusKm = (float)($w['service_radius_km'] ?? 0);

    $n = (int)($w['review_count'] ?? 0);
    $rawAvg = (float)($w['avg_rating'] ?? 0.0);
    $isBusy = (bool)$w['is_busy'];
    $scoreComponents = WorkerRecommendationRanker::score(
        $rawAvg,
        $n,
        $dist,
        $isOnline,
        $isBusy,
        $wRating,
        $wProx,
        $wAvail,
        $bayesianM,
        $bayesianPrior,
        $cityCoverageKm,
        $isFutureAppointment
    );
    $bayesianRating = $scoreComponents['bayesian_rating'];
    $ratingScore = $scoreComponents['rating_score'];
    $proximityScore = $scoreComponents['proximity_score'];
    $availScore = $scoreComponents['availability_score'];
    $finalScore = $scoreComponents['final_score'];

    // Presence alone does not promise a valid appointment today.
    $canBookToday = false;
    if ($isOnline && !$isBusy) {
        foreach (AppointmentValidator::STANDARD_SLOTS as $time) {
            if ($appointmentEligible($w, $today.' '.$time.':00')) { $canBookToday=true; break; }
        }
    }
    // Derive human-readable status label
    if ($isBusy) {
        $statusLabel = 'Busy — Book for Another Date';
    } elseif ($isOnline) {
        $statusLabel = 'Online — Choose an Appointment';
    } elseif ((bool)($w['accepts_advance_booking'] ?? 1)) {
        $statusLabel = 'Offline — Advance Booking';
    } else {
        $statusLabel = 'Unavailable — Not Accepting Bookings';
    }

    // Generate explainability match reasons (chips)
    $matchReasons = [];
    if ($dist <= 1.0) {
        $matchReasons[] = 'Under 1 km straight-line';
    } elseif ($dist <= 3.0) {
        $matchReasons[] = 'Nearby (' . round($dist, 1) . ' km straight-line)';
    } else {
        $matchReasons[] = 'Citywide service (' . round($dist, 1) . ' km straight-line)';
    }

    if ($n >= 5 && $rawAvg >= 4.5) {
        $matchReasons[] = 'Customer rating (' . number_format($rawAvg, 1) . ' ★, ' . $n . ' reviews)';
    } elseif ($n === 0) {
        $matchReasons[] = 'No customer reviews yet';
    } else {
        $matchReasons[] = number_format($rawAvg, 1) . ' ★ (' . $n . ' ' . ($n === 1 ? 'review' : 'reviews') . ')';
    }

    // Real jobs completed chip
    $completedJobs = (int)($w['total_jobs'] ?? 0);
    if ($completedJobs > 0) {
        $matchReasons[] = $completedJobs . ' ' . ($completedJobs === 1 ? 'job completed' : 'jobs completed');
    }

    if ($isFutureAppointment) {
        $matchReasons[] = ($reqSlot !== '' && $reqSlot !== 'immediate') ? 'Eligible for selected future appointment' : 'Open slots on selected future date';
    } elseif ($isOnline && !$isBusy) {
        $matchReasons[] = $reqDate !== '' ? 'Online; eligible appointment required' : 'Online now; select an appointment';
    } elseif ($isBusy) {
        $matchReasons[] = 'Currently on another job';
    } elseif ((bool)($w['accepts_advance_booking'] ?? 1)) {
        $matchReasons[] = 'Accepts advance booking';
    }

    $expYears = (int)($w['experience_years'] ?? 0);
    if ($expYears >= 2) {
        $matchReasons[] = $expYears . '+ yrs experience';
    }

    $ratingExplanation = $n > 0
        ? number_format($rawAvg, 2).' / 5 from '.$n.' customer review(s). The ranking rating blends these reviews with a '.number_format($bayesianPrior, 1).'-star starting value weighted as '.$bayesianM.' reviews.'
        : 'No customer reviews yet. The ranking uses a '.number_format($bayesianPrior, 1).'-star starting value, not an actual customer rating.';
    $distanceBasis = ($rawLat === null && $rawLng === null) ? 'city_center_reference' : 'customer_location';
    $distanceExplanation = ($distanceBasis === 'city_center_reference'
        ? 'No customer location selected: distance uses the Bacolod City centre reference.'
        : 'Distance is measured from your selected service-location coordinates.')
        .' It is approximate straight-line distance to the saved public worker service-area pin, not travel time, live GPS or a home address. The 25 km scale normalizes points; eligible workers serve citywide.';
    $presenceExplanation = $isOnline ? ($isBusy ? 'Online and currently busy: 0.3 availability factor.' : 'Online and currently idle: 1.0 availability factor.') : 'Offline: 0.0 current-presence factor; eligible advance bookings remain possible.';
    $workerAvailabilityExplanation = $availabilityExplanation.($isFutureAppointment
        ? ' Every eligible future worker receives the same full availability contribution. Eligibility is checked again when booking.'
        : ' '.$presenceExplanation.' Presence does not guarantee responsiveness or reserve an appointment.');

    // Weighted points summing to match percentage (0 - 100%)
    $ratingPts = round($ratingScore * $wRating * 100, 1);
    $proxPts   = round($proximityScore * $wProx * 100, 1);
    $availPts  = round($availScore * $wAvail * 100, 1);
    $matchPct  = (int)round($finalScore * 100);

    $scoreBreakdown = [
        'rating'          => round($ratingScore, 4),
        'proximity'       => round($proximityScore, 4),
        'availability'    => round($availScore, 4),
        'availability_basis' => $availabilityBasis,
        'availability_explanation' => $workerAvailabilityExplanation,
        'rating_explanation' => $ratingExplanation,
        'distance_basis' => $distanceBasis,
        'distance_explanation' => $distanceExplanation,
        'score_explanation' => 'This is a ranking score out of 100, not a probability, performance statistic or guarantee. Display values are rounded independently and may not sum exactly. Equal displayed scores may have different unrounded values; ordering uses full precision.',
        'final_score'     => round($finalScore, 4),
        'match_pct'       => $matchPct,
        'points'          => [
            'rating'       => $ratingPts,
            'proximity'    => $proxPts,
            'availability' => $availPts,
            'total'        => $matchPct
        ],
        'weights'         => [
            'rating'       => (int)($wRating * 100),
            'proximity'    => (int)($wProx * 100),
            'availability' => (int)($wAvail * 100)
        ],
        'bayesian_rating' => round($bayesianRating, 2),
        'raw_avg_rating'  => round($rawAvg, 2),
        'review_count'    => $n,
        'distance_km'     => round($dist, 2),
        'radius_km'       => $radiusKm > 0 ? $radiusKm : null
    ];

    $scored[] = array_merge($w, [
        'map_lat'         => $mapLat,
        'map_lng'         => $mapLng,
        'location_type'   => $locationType,
        'is_online'       => $isOnline,
        'can_book_today'  => $canBookToday,
        'is_busy'         => $isBusy,
        'status_label'    => $statusLabel,
        'distance_km'     => $dist,
        'score'           => $finalScore,
        'bayesian_rating' => $bayesianRating,
        'score_breakdown' => $scoreBreakdown,
        'match_reasons'   => $matchReasons,
    ]);
}

WorkerRecommendationRanker::sort($scored, $sortMode);

$allSkillsByWorker       = [];
$reviewBreakdownByWorker = [];
$recentReviewsByWorker   = [];
$portfolioByWorker       = [];
$certificationsByWorker  = [];

if ($scored) {
    $workerIds    = array_values(array_unique(array_map(fn($worker) => (int)$worker['id'], $scored)));
    $placeholders = implode(',', array_fill(0, count($workerIds), '?'));

    // 1. Reuse the same dynamically eligible service/rate pairs shown in discovery.
    foreach ($scored as $worker) {
        $skills = array_values($eligibleServicesByProfile[(int)$worker['profile_id']] ?? []);
        usort($skills, static fn($a, $b) => strcmp($a['name'], $b['name']));
        $allSkillsByWorker[(int)$worker['id']] = $skills;
    }

    if (!$cardsOnly) {
        // 2. Batch fetch review ratings breakdown
        $rbStmt = $pdo->prepare("SELECT worker_id,
            AVG(punctuality_rating) AS punctuality_rating,
            AVG(quality_rating) AS quality_rating,
            AVG(communication_rating) AS communication_rating
            FROM reviews
            WHERE worker_id IN ($placeholders) AND {$dssRevFilter}
            GROUP BY worker_id");
        $rbStmt->execute($workerIds);
        foreach ($rbStmt->fetchAll() as $rb) {
            $reviewBreakdownByWorker[(int)$rb['worker_id']] = [
                'punctuality'   => $rb['punctuality_rating']   ? round((float)$rb['punctuality_rating'], 1)   : null,
                'quality'       => $rb['quality_rating']       ? round((float)$rb['quality_rating'], 1)       : null,
                'communication' => $rb['communication_rating'] ? round((float)$rb['communication_rating'], 1) : null,
            ];
        }

        // 3. Batch fetch recent reviews (up to 3 per worker)
        $rrStmt = $pdo->prepare("SELECT r.id, r.worker_id, r.rating, r.comment, r.worker_reply, r.created_at, u.name AS customer_name
            FROM (
                SELECT id, ROW_NUMBER() OVER (PARTITION BY worker_id ORDER BY created_at DESC, id DESC) AS review_position
                FROM reviews
                WHERE worker_id IN ($placeholders) AND {$dssRevFilter}
            ) ranked
            JOIN reviews r ON r.id = ranked.id
            JOIN users u ON u.id = r.customer_id
            WHERE ranked.review_position <= 3
            ORDER BY r.created_at DESC, r.id DESC");
        $rrStmt->execute($workerIds);
        // SQL returns at most three visible reviews per worker.
        while ($rr = $rrStmt->fetch()) {
            $wid = (int)$rr['worker_id'];
            if (!isset($recentReviewsByWorker[$wid])) {
                $recentReviewsByWorker[$wid] = [];
            }
            if (count($recentReviewsByWorker[$wid]) < 3) {
                $recentReviewsByWorker[$wid][] = [
                    'id'           => $rr['id'],
                    'rating'       => $rr['rating'],
                    'comment'      => $rr['comment'],
                    'worker_reply' => $rr['worker_reply'],
                    'created_at'   => $rr['created_at'],
                    'customer_name'=> $rr['customer_name'],
                ];
            }
        }

        // 4. Batch fetch portfolio images
        $portStmt = $pdo->prepare("SELECT pi.id, pi.file_path, wp.user_id
            FROM portfolio_images pi
            JOIN worker_profiles wp ON wp.id = pi.worker_id
            WHERE wp.user_id IN ($placeholders) AND pi.status = 'approved'
            ORDER BY pi.created_at DESC");
        $portStmt->execute($workerIds);
        foreach ($portStmt->fetchAll() as $pi) {
            $portfolioByWorker[(int)$pi['user_id']][] = 'api/serve_document.php?type=portfolio&id=' . (int)$pi['id'];
        }

    }

    // 5. Batch fetch verified certifications
    $certStmt = $pdo->prepare("SELECT wc.cert_name, wc.issuing_body, wc.category_id, wp.user_id 
        FROM worker_certifications wc
        JOIN worker_profiles wp ON wp.id = wc.worker_id
        WHERE wp.user_id IN ($placeholders) AND wc.status = 'approved' 
        ORDER BY wc.created_at DESC");
    $certStmt->execute($workerIds);
    foreach ($certStmt->fetchAll() as $wc) {
        $certificationsByWorker[(int)$wc['user_id']][] = [
            'cert_name'   => $wc['cert_name'],
            'issuing_body'=> $wc['issuing_body'],
            'category_id' => $wc['category_id'],
        ];
    }
}

$result = array_map(function($w) use ($allSkillsByWorker, $reviewBreakdownByWorker, $recentReviewsByWorker, $portfolioByWorker, $certificationsByWorker, $cardsOnly, $specificCutover) {
    $avatarUrl = null;
    if (!empty($w['avatar'])) {
        $av = $w['avatar'];
        if (str_starts_with($av, 'http://') || str_starts_with($av, 'https://')) {
            $avatarUrl = $av;
        } elseif (str_starts_with($av, 'assets/')) {
            $avatarUrl = BASE_URL . '/' . $av;
        } else {
            $avatarUrl = BASE_URL . '/assets/uploads/avatars/' . $av;
        }
    }

    $isOnline              = (bool)$w['is_online'];
    $isBusy                = (bool)$w['is_busy'];
    $acceptsAdvanceBooking = (bool)($w['accepts_advance_booking'] ?? 1);

    $card = [
        'id'                     => (int)$w['id'],
        'name'                   => $w['name'],
        'avatar'                 => $avatarUrl,
        'is_verified'            => (bool)($w['is_verified'] ?? 1),
        'phone'                  => null,
        'hourly_rate'            => (float)$w['hourly_rate'],
        'minimum_billable_hours' => (float)$w['minimum_billable_hours'],
        'rate_badge'             => ((int)($w['is_verified'] ?? 0) === 1) ? 'Verified Pro' : null,
        'avg_rating'             => (int)($w['review_count'] ?? 0) > 0 ? (float)$w['avg_rating'] : null,
        'review_count'           => (int)($w['review_count'] ?? 0),
        'total_jobs'             => (int)$w['total_jobs'],
        'experience'             => (int)($w['experience_years'] ?? 0),
        // Availability — online flag is separate from map visibility
        'is_available'           => $isOnline,   // kept for backwards compat with existing JS
        'is_online'              => $isOnline,   // explicit alias
        'is_busy'                => $isBusy,
        'can_book_immediate'     => (bool)$w['can_book_today'],
        'accepts_advance_booking'=> $acceptsAdvanceBooking,
        'status_label'           => $w['status_label'],
        // Public discovery exposes the saved service-area pin only, never current GPS.
        'lat'                    => $w['map_lat'],
        'lng'                    => $w['map_lng'],
        'location_type'           => 'saved',
        'service_area'           => 'Bacolod City',
        'service'                => count($allSkillsByWorker[(int)$w['id']] ?? []) > 1 ? count($allSkillsByWorker[(int)$w['id']]) . ' Qualified Services' : (($allSkillsByWorker[(int)$w['id']] ?? [])[0]['name'] ?? 'Worker'),
        'service_icon'           => ($allSkillsByWorker[(int)$w['id']] ?? [])[0]['icon'] ?? 'wrench',
        'all_skills'             => $allSkillsByWorker[(int)$w['id']] ?? [],
        'specific_services'      => $specificCutover ? ($allSkillsByWorker[(int)$w['id']] ?? []) : [],
        'matched_skills_count'   => (int)($w['matched_skills_count'] ?? 0),
        'distance_km'            => round($w['distance_km'], 2),
        'score'                  => round($w['score'], 4),
        'rating'                 => (int)($w['review_count'] ?? 0) > 0 ? (float)$w['avg_rating'] : null,
        'bayesian_rating'        => round($w['bayesian_rating'], 2),
        'score_breakdown'        => $w['score_breakdown'],
        'match_reasons'          => $w['match_reasons'],
        'certifications'         => $certificationsByWorker[(int)$w['id']] ?? [],
    ];
    if ($cardsOnly) return $card;
    return $card + [
        'bio'                    => $w['bio'],
        'availability_note'      => $w['availability_note'],
        'review_breakdown'       => $reviewBreakdownByWorker[(int)$w['id']] ?? [
            'punctuality'   => null,
            'quality'       => null,
            'communication' => null,
        ],
        'recent_reviews'         => $recentReviewsByWorker[(int)$w['id']] ?? [],
        'portfolio'              => $portfolioByWorker[(int)$w['id']] ?? [],
    ];
}, $scored);

if (ob_get_length()) {
    ob_clean();
}

echo json_encode([
    'workers'              => $result,
    'count'                => count($result),
    'lat'                  => $lat,
    'lng'                  => $lng,
    'service_area'         => BACOLOD_SERVICE_AREA_NAME,
    'outside_service_area' => $isOutsideBacolod,
    'sort'                 => $sortMode,
    'dss_weights'          => [
        'rating'       => $wRating,
        'proximity'    => $wProx,
        'availability' => $wAvail,
        'bayesian_m'   => $bayesianM,
        'bayesian_prior' => $bayesianPrior,
    ],
] + ($cardsOnly || $profileOnly ? [] : ['bacolod_polygon' => getBacolodBoundaryPolygon()]));
