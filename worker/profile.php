<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/worker_profile_workflows.php';
require_once __DIR__ . '/../includes/account_deletion.php';
require_once __DIR__ . '/../includes/numeric_validation.php';
require_once __DIR__ . '/../includes/classes/BookingPricing.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteReviewService.php';
requireLogin(ROLE_WORKER);
if (isset($_GET['specific_services'])) { $specificServiceMode='worker'; require __DIR__.'/../includes/specific_service_management_page.php'; exit; }
$user = getCurrentUser();
$pdo  = getDB();
$wp   = getCurrentWorkerProfile();
if (!$wp) { http_response_code(503); exit('Your worker profile is unavailable. Please contact support.'); }

$pendingDeletionRequest = null;
try {
    $deletionRequestStmt = $pdo->prepare("
        SELECT id, requested_at
        FROM account_deletion_requests
        WHERE user_id=? AND status='pending'
        ORDER BY id DESC
        LIMIT 1
    ");
    $deletionRequestStmt->execute([(int)$user['id']]);
    $pendingDeletionRequest = $deletionRequestStmt->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (Throwable $e) {
    error_log('Account deletion request lookup error: ' . $e->getMessage());
    $pendingDeletionRequest = null;
}

require_once __DIR__ . '/../includes/classes/WorkerCategoryEligibilityService.php';
$schemaReady = function_exists('workerEligibilitySchemaReady') && workerEligibilitySchemaReady($pdo);
$eligibilityService = $schemaReady ? new WorkerCategoryEligibilityService($pdo) : null;

$categories = $pdo->query('SELECT * FROM categories WHERE is_active=1 ORDER BY id ASC')->fetchAll();
$myServicesList = [];
$myServiceIds = [];
$myServicesMap = [];
$myCertsByCategory = [];

if ($schemaReady) {
    $myServices = $pdo->prepare('SELECT * FROM worker_services WHERE worker_id=?');
    $myServices->execute([$wp['id']]);
    $myServicesList = $myServices->fetchAll(PDO::FETCH_ASSOC);
    $myServiceIds = array_map('intval', array_column($myServicesList, 'category_id'));
    foreach ($myServicesList as $ms) {
        $myServicesMap[(int)$ms['category_id']] = $ms;
    }

    $myCertsStmt = $pdo->prepare('SELECT id, category_id, cert_name, credential_type, regulatory_scope, status FROM worker_certifications WHERE worker_id=?');
    $myCertsStmt->execute([$wp['id']]);
    foreach ($myCertsStmt->fetchAll(PDO::FETCH_ASSOC) as $cert) {
        $myCertsByCategory[(int)$cert['category_id']][] = $cert;
    }
} else {
    $myServices = $pdo->prepare('SELECT category_id,hourly_rate FROM worker_services WHERE worker_id=?');
    $myServices->execute([$wp['id']]);
    $myServicesList = $myServices->fetchAll(PDO::FETCH_ASSOC);
    $myServiceIds = array_map('intval', array_column($myServicesList, 'category_id'));
    foreach ($myServicesList as $ms) $myServicesMap[(int)$ms['category_id']] = $ms;
}

$specificCutover = BookingPricing::specificQuoteEnabled($pdo);
$specificServicesRows = [];
$activeSpecificCount = 0;
if ($specificCutover) {
    try {
        $ssStmt = $pdo->prepare('SELECT ws.*, s.name AS service_name, s.qualification_class, c.name AS category_name, c.icon AS category_icon FROM worker_specific_services ws JOIN service_catalog s ON s.id = ws.service_id AND s.is_active = 1 AND s.available_for_new_bookings = 1 AND ws.starting_price IS NOT NULL AND ws.starting_price > 0 AND ws.starting_price_unit = s.reference_price_unit JOIN categories c ON c.id = s.category_id WHERE ws.worker_id = ? ORDER BY ws.approval_status = \'approved\' DESC, ws.is_active DESC, c.id ASC, s.id ASC');
        $ssStmt->execute([$wp['id']]);
        $specificServicesRows = $ssStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($specificServicesRows as $ssr) {
            if (($ssr['approval_status'] ?? '') === 'approved' && (int)($ssr['is_active'] ?? 0) === 1) {
                $activeSpecificCount++;
            }
        }
    } catch (Throwable $e) {
        $specificServicesRows = [];
    }
}

$reviewBreakdown = $pdo->prepare('SELECT AVG(rating) AS avg_rating, COUNT(*) AS review_count, AVG(punctuality_rating) AS punctuality, AVG(quality_rating) AS quality, AVG(communication_rating) AS communication FROM reviews WHERE worker_id=? AND ' . SpecificQuoteReviewService::publishedWorkerReviewSql($pdo));
$reviewBreakdown->execute([$user['id']]);
$reviewBreakdown = $reviewBreakdown->fetch();
$workerAvgRating = (int)($reviewBreakdown['review_count'] ?? 0) > 0
    ? round((float)$reviewBreakdown['avg_rating'], 2)
    : 0.0;

// Fetch portfolio images from the moderation-approved table.
$stmt = $pdo->prepare("SELECT * FROM portfolio_images WHERE worker_id=? AND status <> 'archived' ORDER BY created_at DESC");
$stmt->execute([$wp['id']]);
$portfolioImages = $stmt->fetchAll();

// Identity Verification and Trade Credential Data Integration
$identitySchemaReady = function_exists('workerIdentitySchemaReady') && workerIdentitySchemaReady($pdo);
$groupedIdentity = false;
$pendingIdentity = false;
$canReplaceIdentity = false;
$identityAdvice = '';
$correctionRounds = 0;
$identityRow = null;
if ($identitySchemaReady) {
    $q = $pdo->prepare('SELECT status,submission_group FROM worker_verifications WHERE worker_id=? AND submission_group IS NOT NULL ORDER BY id DESC LIMIT 1');
    $q->execute([$wp['id']]);
    $identityRow = $q->fetch(PDO::FETCH_ASSOC);
    $groupedIdentity = (bool)$identityRow;
    $pendingIdentity = ($identityRow['status'] ?? null) === 'pending';
    if ($pendingIdentity) {
        $precheckReady = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='worker_identity_prechecks'")->fetchColumn() === 1;
        if ($precheckReady) {
            $q = $pdo->prepare('SELECT status,ocr_results FROM worker_identity_prechecks WHERE worker_id=? AND submission_group=?');
            $q->execute([$wp['id'], $identityRow['submission_group']]);
            $precheck = $q->fetch(PDO::FETCH_ASSOC);
            $correctionRounds = workerIdentityCorrectionRounds($pdo, (int)$wp['id']);
            if ($precheck) {
                $checks = json_decode((string)($precheck['ocr_results'] ?? ''), true)['automated_checks'] ?? null;
                $canReplaceIdentity = !(int)$user['is_verified'] && workerIdentityCanReplace($precheck, $correctionRounds);
                if (is_array($checks)) {
                    $identityAdvice = match($checks['recommendation'] ?? '') {
                        'resubmission_recommended' => 'Your ID photo could not be read clearly. Please retake the entire ID in good lighting with readable text.',
                        'processing_failed' => 'Automatic reading could not finish. You may submit clearer photos or leave this submission for administrator review.',
                        'needs_manual_review' => $correctionRounds >= 2
                            ? 'Two correction rounds have been used. An administrator will review this submission.'
                            : (($checks['name']['status'] ?? '') === 'mismatch'
                                ? 'We could not confirm that the name on your ID matches your registration details. Review your information, retake the ID, or leave it for administrator review.'
                                : 'The automatic check is uncertain. You may retake the photos or leave this submission for administrator review.'),
                        default => 'Preliminary screening is complete. An administrator will make the final decision.'
                    };
                }
            }
        }
        if ($identityAdvice === '') $identityAdvice = 'Your ID and selfie are being screened. An administrator will make the final decision.';
    }
}

$verificationStmt = $pdo->prepare('SELECT * FROM worker_verifications WHERE worker_id=? ORDER BY created_at DESC');
$verificationStmt->execute([$wp['id']]);
$verifications = $verificationStmt->fetchAll();

$allCertsStmt = $pdo->prepare('SELECT wc.*, c.name AS category_name FROM worker_certifications wc LEFT JOIN categories c ON c.id=wc.category_id WHERE wc.worker_id=? ORDER BY wc.created_at DESC');
$allCertsStmt->execute([$wp['id']]);
$allCertifications = $allCertsStmt->fetchAll(PDO::FETCH_ASSOC);

if (!function_exists('submissionBadge')) {
    function submissionBadge(string $status): string {
        $class = match($status) {
            'pending', 'pending_review' => 'badge-warning',
            'approved', 'eligible' => 'badge-success',
            'rejected', 'not_eligible' => 'badge-danger',
            'incomplete' => 'badge-neutral',
            'correction_needed' => 'badge-warning',
            default => 'badge-neutral'
        };
        return '<span class="badge ' . $class . '">' . htmlspecialchars(ucwords(str_replace('_', ' ', $status))) . '</span>';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'request_account_deletion') {
  verifyCsrf();
  try {
    $requestId = submitAccountDeletionRequest($pdo, (int)$user['id']);
    flash('success', 'Your account deletion request #' . $requestId . ' was sent to the administrator for review.');
  } catch (Throwable $exception) {
    error_log('Account deletion request failed: ' . $exception->getMessage());
    flash('error', 'We could not submit your request. Please try again or contact support.');
  }
  redirect('/worker/profile.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'archive_portfolio') {
  verifyCsrf();
  try {
    $imgId = validatedInteger($_POST['id'] ?? null, 'Portfolio image', 1, PHP_INT_MAX);
    archiveWorkerPortfolio($pdo, (int)$user['id'], $imgId);
    flash('success', 'Image archived from your portfolio.');
  } catch (Throwable $exception) {
    flash('error', $exception instanceof DomainException || $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'Could not archive this image. Please try again.');
  }
  redirect('/worker/profile.php');
}

$error = getFlash('error') ?? ''; $success = getFlash('success') ?? '';
$credentialError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $uploadType = isset($_POST['upload_type']) ? trim((string)$_POST['upload_type']) : '';
    if (in_array($uploadType, ['identity_group', 'verification'], true)) {
        try {
            if ($uploadType === 'identity_group') {
                submitWorkerIdentityEvidence($pdo, (int)$user['id'], $_POST, $_FILES);
            } else {
                $file = $_FILES['document'] ?? [];
                submitWorkerDocument($pdo, (int)$user['id'], 'verification', $_POST, $file);
            }
            flash('success', 'Identity documents submitted successfully. An administrator will review your submission.');
            redirect('/worker/profile.php#identity-verification');
        } catch (Throwable $e) {
            $error = $e instanceof DomainException || $e instanceof InvalidArgumentException
                || ($e instanceof RuntimeException && !$e instanceof PDOException)
                ? $e->getMessage() : 'Could not submit your identity documents. Please try again.';
            if ($e instanceof PDOException) error_log('Worker identity submission failed.');
        }
    } elseif ($uploadType === 'certification') {
        try {
            $file = $_FILES['certificate'] ?? [];
            submitWorkerDocument($pdo, (int)$user['id'], 'certification', $_POST, $file);
            flash('success', 'Trade credential submitted successfully. An administrator will review your certification.');
            redirect('/worker/profile.php?modal=credentials&tab=submissions#skills-services');
        } catch (Throwable $e) {
            $error = $e instanceof DomainException || $e instanceof InvalidArgumentException
                || ($e instanceof RuntimeException && !$e instanceof PDOException)
                ? $e->getMessage() : 'Could not submit your trade credential. Please try again.';
            if ($e instanceof PDOException) error_log('Worker certification submission failed.');
            $credentialError = $error;
        }
    } else {
        try {
            if (!empty($_POST['action'])) throw new DomainException('Invalid profile request.');
            $result = saveWorkerProfile($pdo, (int)$user['id'], $_POST, $_FILES);
            if ($result['password_changed']) $_SESSION['auth_credential_stamp'] = $result['credential_stamp'];
            $_SESSION['user_name'] = trim($_POST['name']);
            flash('success', 'Profile updated successfully.');
            redirect('/worker/profile.php');
        } catch (Throwable $exception) {
            $error = $exception instanceof DomainException || $exception instanceof InvalidArgumentException
                || ($exception instanceof RuntimeException && !$exception instanceof PDOException)
                ? $exception->getMessage() : 'Could not save your profile. No profile changes were saved. Please try again.';
            if ($exception instanceof PDOException) error_log('Worker profile transaction failed.');
        }
    }
}
$profileRevision = workerProfileRevision($pdo, $user, $wp);

$pageTitle = 'My Profile';
$extraHead = '<link rel="stylesheet" href="' . e(BASE_URL) . '/assets/vendor/leaflet/leaflet.css"><link rel="stylesheet" href="' . e(BASE_URL) . '/assets/css/worker_phase3b.css?v=' . filemtime(__DIR__ . '/../assets/css/worker_phase3b.css') . '">';
$bacolodBarangays = function_exists('getBacolodBarangayCoordinates') ? getBacolodBarangayCoordinates() : [];
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header worker-page-header profile-page-header worker-account-header">
  <div>
    <h1><?= $specificCutover ? 'My Profile &amp; Base Location' : 'My Profile' ?></h1>
    <p><?= $specificCutover ? 'Manage your details, discovery pin, portfolio, and verification.' : 'Manage your services, rates, and information.' ?></p>
  </div>
</div>

<?php if ($error): ?><div class="alert alert-danger" role="alert" aria-live="polite"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<?php if ($pendingDeletionRequest): ?>
  <div class="alert alert-info">Account deletion request #<?= (int)$pendingDeletionRequest['id'] ?> is pending administrator review.</div>
<?php endif; ?>

<div class="profile-layout profile-page-layout">
  <!-- Profile Card -->
  <div>
    <div class="card text-center profile-worker-summary">
      <div class="worker-avatar">
        <?= strtoupper(substr($user['name'],0,1)) ?>
      </div>
      <h3 class="profile-worker-name"><?= e($user['name']) ?> <?php if ($user['is_verified']): ?><span class="badge badge-success" title="Verified worker" style="display:inline-flex;align-items:center;padding:2px 4px;"><?= svgIcon('checkmark', 12) ?></span><?php endif; ?></h3>
      <p class="profile-summary-email"><?= e($user['email']) ?></p>
      <div class="stars" style="justify-content:center;margin:.5rem 0;display:flex;align-items:center;gap:4px;">
        <?= renderStarRating($workerAvgRating, 5, 14) ?>
        <span style="font-size:0.875rem;color:var(--text-muted);margin-left:.25rem"><?= number_format($workerAvgRating,1) ?></span>
      </div>
      <?php if ($specificCutover): ?>
        <?php if (!$user['is_verified']): ?>
        <div class="bg-warning-subtle text-warning fw-600" style="margin-top:.5rem;padding:.55rem .75rem;border-radius:var(--radius-md);font-size:0.75rem;">
          Identity verification pending: complete ID verification to activate approved services.
        </div>
        <?php else: ?>
        <div class="bg-success-subtle text-success fw-600" style="margin-top:.5rem;padding:.55rem .75rem;border-radius:var(--radius-md);font-size:0.75rem;">
          Identity verified: eligible for approved specific-service bookings.
        </div>
        <?php endif; ?>
      <?php else: ?>
        <?php if (!$user['is_verified']): ?>
        <div class="bg-warning-subtle text-warning fw-600" style="margin-top:.5rem;padding:.55rem .75rem;border-radius:var(--radius-md);font-size:0.75rem;">
          Verification pending: pricing is limited to suggested category ranges.
        </div>
        <?php else: ?>
        <div class="bg-success-subtle text-success fw-600" style="margin-top:.5rem;padding:.55rem .75rem;border-radius:var(--radius-md);font-size:0.75rem;">
          Verified worker: premium rate is available.
        </div>
        <?php endif; ?>
      <?php endif; ?>
      <div class="profile-review-breakdown">
        <div><strong>Punctuality:</strong> <?= $reviewBreakdown['punctuality'] ? number_format((float)$reviewBreakdown['punctuality'],1) . ' ' . svgIcon('star', 12) : '—' ?></div>
        <div><strong>Quality:</strong> <?= $reviewBreakdown['quality'] ? number_format((float)$reviewBreakdown['quality'],1) . ' ' . svgIcon('star', 12) : '—' ?></div>
        <div><strong>Communication:</strong> <?= $reviewBreakdown['communication'] ? number_format((float)$reviewBreakdown['communication'],1) . ' ' . svgIcon('star', 12) : '—' ?></div>
      </div>
      <div class="worker-profile-stats">
        <div>
          <?php 
            $realJobsCount = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE worker_id=" . (int)$user['id'] . " AND status='completed'")->fetchColumn(); 
          ?>
          <div style="font-size:1.25rem;font-weight:700"><?= $realJobsCount ?></div>
          <div style="font-size:0.75rem;color:var(--text-muted)">Jobs</div>
        </div>
        <div>
          <div style="font-size:1.25rem;font-weight:700"><?= $wp['experience_years'] ?? 0 ?></div>
          <div style="font-size:0.75rem;color:var(--text-muted)">Years</div>
        </div>
        <div>
          <div style="font-size:1.25rem;font-weight:700"><?= $specificCutover ? $activeSpecificCount : count($myServiceIds) ?></div>
          <div style="font-size:0.75rem;color:var(--text-muted)"><?= $specificCutover ? 'active services' : 'priced services' ?></div>
        </div>
      </div>
      <?php if (!$specificCutover): ?>
      <?php $primarySkillName = ''; if (!empty($myServiceIds)) { foreach ($categories as $cat) { if ((int)$cat['id'] === (int)($myServiceIds[0] ?? 0)) { $primarySkillName = $cat['name']; break; } } } ?>
      <?php if ($primarySkillName): ?>
      <div class="bg-primary-subtle text-primary fw-600" style="margin-top:1rem; padding:.75rem; border-radius:var(--radius-md); font-size:0.875rem; text-align:center;">
        Primary skill: <?= e($primarySkillName) ?>
      </div>
      <?php endif; ?>
      <?php endif; ?>

      <div style="margin-top:0.75rem;padding:0.65rem 0.75rem;background:var(--bg-secondary);border:1px solid var(--border);border-radius:var(--radius-md);text-align:left;">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:6px;">
          <span style="font-size:0.875rem;font-weight:600;display:inline-flex;align-items:center;gap:4px;">
            <?= svgIcon('shield', 14) ?> Government ID
          </span>
          <?= submissionBadge((int)$user['is_verified'] === 1 ? 'approved' : ($pendingIdentity ? 'pending' : 'incomplete')) ?>
        </div>
        <a href="#identity-verification" style="font-size:0.75rem;color:var(--color-primary);margin-top:4px;display:inline-block;font-weight:600;">
          <?= (int)$user['is_verified'] === 1 ? 'View ID verification' : 'Complete ID verification' ?> &rarr;
        </a>
      </div>
    </div>
    <?php if (!$specificCutover): ?>
    <div class="card profile-skills">
      <h2 class="worker-section-title" style="font-size:1.25rem;font-weight:700;margin:0 0 0.75rem;color:var(--text-primary);">Selected Skills &amp; Eligibility</h2>
      <?php if ($myServiceIds): ?>
        <div class="profile-skill-list" style="display:flex;flex-direction:column;gap:8px;">
          <?php foreach ($categories as $cat): ?>
            <?php if (in_array((int)$cat['id'], $myServiceIds, true)):
              if ($schemaReady && $eligibilityService) {
                $cEval = $eligibilityService->evaluateCategoryEligibility((int)$wp['id'], (int)$cat['id']);
                $badgeClass = $cEval['eligible'] ? 'badge-success' : ($cEval['state'] === 'pending_review' ? 'badge-warning' : 'badge-neutral');
                $badgeText = $cEval['eligible'] ? 'Eligible' : ($cEval['state'] === 'pending_review' ? 'Pending Review' : 'Incomplete');
              } else {
                $badgeClass = 'badge-neutral';
                $badgeText = 'Selected';
              }
            ?>
              <div style="display:flex;align-items:center;justify-content:space-between;padding:6px 10px;background:var(--bg-secondary);border-radius:var(--radius-sm);border:1px solid var(--border);">
                <span style="display:inline-flex;align-items:center;gap:6px;font-size:0.875rem;font-weight:500;">
                  <?= getCategoryIconSvg($cat['icon'] ?? $cat['name'], 14) ?> <?= e($cat['name']) ?>
                </span>
                <span class="badge <?= $badgeClass ?>" style="font-size:0.75rem;padding:2px 6px;">
                  <?= e($badgeText) ?>
                </span>
              </div>
            <?php endif; ?>
          <?php endforeach; ?>
        </div>
        <div style="margin-top:0.85rem;padding-top:0.75rem;border-top:1px solid var(--border);">
          <button type="button" class="btn btn-secondary btn-sm" onclick="openCredentialsModal()" style="width:100%;font-size:0.875rem;display:inline-flex;align-items:center;justify-content:center;gap:6px;">
            <?= svgIcon('shield', 14) ?> Trade Credentials (<?= count($allCertifications) ?>)
          </button>
        </div>
      <?php else: ?>
        <p class="form-text" style="font-size:0.875rem;">No skills selected yet.</p>
        <div style="margin-top:0.85rem;padding-top:0.75rem;border-top:1px solid var(--border);">
          <button type="button" class="btn btn-secondary btn-sm" onclick="openCredentialsModal()" style="width:100%;font-size:0.875rem;display:inline-flex;align-items:center;justify-content:center;gap:6px;">
            <?= svgIcon('shield', 14) ?> Manage Trade Credentials
          </button>
        </div>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </div>

  <!-- Edit Form & Verification Column -->
  <div class="profile-main-column" style="display:flex;flex-direction:column;gap:1.5rem;min-width:0;">
    <!-- In-page Jump Navigation -->
    <nav class="profile-jump-nav" aria-label="Profile section navigation">
      <div class="profile-jump-pills">
        <a href="#personal-info" class="profile-jump-pill"><?= svgIcon('user', 14) ?> Personal Details</a>
        <a href="#experience-resume" class="profile-jump-pill"><?= svgIcon('document', 14) ?> Experience</a>
        <a href="#base-location" class="profile-jump-pill"><?= svgIcon('pin', 14) ?> Base Location</a>
        <?php if (!$specificCutover): ?>
        <a href="#skills-services" class="profile-jump-pill"><?= svgIcon('tools', 14) ?> Services &amp; Rates</a>
        <?php endif; ?>
        <a href="#portfolio-gallery" class="profile-jump-pill"><?= svgIcon('camera', 14) ?> Portfolio</a>
        <a href="#security-password" class="profile-jump-pill"><?= svgIcon('lock', 14) ?> Password</a>
        <a href="#identity-verification" class="profile-jump-pill"><?= svgIcon('shield', 14) ?> ID Verification</a>
      </div>
    </nav>

    <div class="card profile-editor">
    <h2 class="worker-section-title" id="personal-info" style="font-size:1.25rem;font-weight:700;margin:0 0 0.5rem;color:var(--text-primary);">Personal Details</h2>
    <form class="profile-form" method="POST" enctype="multipart/form-data" data-loading>
      <input type="hidden" name="profile_revision" value="<?= e($profileRevision) ?>">
      <input type="hidden" name="csrf_token" value="<?= csrf() ?>">

      <div class="form-row">
        <div class="form-group">
          <label for="name" style="font-size:0.875rem;font-weight:600;">Full Name *</label>
          <input id="name" type="text" name="name" class="form-control" value="<?= e($user['name'] ?? '') ?>" placeholder="Juan Dela Cruz" required>
        </div>
        <div class="form-group">
          <label for="phone" style="font-size:0.875rem;font-weight:600;">Phone Number</label>
          <div class="input-with-icon-wrap">
            <span class="input-icon-prefix" aria-hidden="true"><?= svgIcon('phone', 18) ?></span>
            <input id="phone" type="tel" name="phone" class="form-control input-with-icon" value="<?= e($user['phone']??'') ?>" placeholder="0917 123 4567">
          </div>
        </div>
      </div>
      
      <div class="form-row">
        <div class="form-group">
          <label for="address" style="font-size:0.875rem;font-weight:600;">City / Area</label>
          <input id="address" type="text" name="address" class="form-control" value="<?= e($user['address']??'') ?>" placeholder="e.g. Bacolod City">
        </div>
        <div class="form-group">
          <label for="experience_years" style="font-size:0.875rem;font-weight:600;">Years of Experience</label>
          <input id="experience_years" type="number" name="experience_years" class="form-control" min="0" max="50" value="<?= $wp['experience_years'] ?? 0 ?>">
          <small class="form-text" style="font-size:0.75rem;">Beginners are welcome! Enter 0 if you are just starting out.</small>
        </div>
      </div>

      <div class="form-group">
        <label for="bio" style="font-size:0.875rem;font-weight:600;">Bio / Professional Introduction *</label>
        <textarea id="bio" name="bio" class="form-control" rows="3" placeholder="Introduce yourself, your work ethic, and your dedication to quality service..."><?= e($wp['bio']??'') ?></textarea>
        <small class="form-text" style="font-size:0.75rem;">Required: Introduce your skills and experience to customers.</small>
      </div>

      <details class="p6-disclosure profile-optional-section" id="experience-resume" <?= empty($wp['safety_pledge_agreed_at']) ? 'open' : '' ?>>
        <summary><?= svgIcon('document', 18) ?> Experience, tools &amp; safety pledge</summary>
        <p class="form-text">Document your professional work background, equipment, and residential safety pledge.</p>

      <?php
        $whText = '';
        if (!empty($wp['work_history_json'])) {
            $whDec = json_decode((string)$wp['work_history_json'], true);
            if (is_array($whDec)) {
                $whRows = [];
                foreach ($whDec as $item) {
                    if (is_string($item)) $whRows[] = $item;
                    elseif (is_array($item) && isset($item['description'])) $whRows[] = $item['description'];
                }
                $whText = implode("\n", $whRows);
            }
        }
      ?>
      <div class="form-group">
        <label for="work_history" style="font-size:0.875rem;font-weight:600;">Past Work Experience &amp; Background <span style="font-weight:400;color:var(--text-muted);">(Optional)</span></label>
        <textarea id="work_history" name="work_history" class="form-control" rows="3" placeholder="e.g. 2024-Present: Independent Residential Cleaner; 2022-2024: Assistant at ABC Maintenance..."><?= e($whText) ?></textarea>
        <small class="form-text" style="font-size:0.75rem;">Share your past projects, former employers, or informal practical experience.</small>
      </div>

      <?php
        $toolsText = '';
        if (!empty($wp['tools_declared_json'])) {
            $toolsDec = json_decode((string)$wp['tools_declared_json'], true);
            if (is_array($toolsDec)) {
                $toolsText = implode(', ', $toolsDec);
            }
        }
      ?>
      <div class="form-group">
        <label for="tools_declared" style="font-size:0.875rem;font-weight:600;">Available Tools &amp; Equipment <span style="font-weight:400;color:var(--text-muted);">(General Summary)</span></label>
        <input id="tools_declared" type="text" name="tools_declared" class="form-control" value="<?= e($toolsText) ?>" placeholder="e.g. Cordless drill, hammer, ladder, safety goggles, multitester, vacuum">
        <small class="form-text" style="font-size:0.75rem;">List the primary equipment and tools you have available for work.</small>
      </div>

      <div class="form-group">
        <label for="resume_pdf" style="display:flex;align-items:center;gap:6px;font-size:0.875rem;font-weight:600;">
          <?= svgIcon('document', 18) ?> Upload Resume (PDF, Optional)
        </label>
        <input id="resume_pdf" type="file" name="resume_pdf" class="form-control" accept="application/pdf" style="background:var(--bg-secondary);padding:.5rem;">
        <small class="form-text" style="font-size:0.75rem;">Max 5MB. PDF format only.</small>
        <div class="alert alert-info" style="font-size:0.75rem;margin-top:0.4rem;padding:0.5rem 0.75rem;line-height:1.45;">
          <strong>Privacy Protection (RA 10173):</strong> Your uploaded resume is strictly confidential. Only you and platform administrators can view or download it. It is never displayed to customers.
        </div>
        <?php if (!empty($wp['resume_file_path'])): ?>
          <div style="margin-top:0.5rem;display:flex;align-items:center;gap:8px;">
            <span style="font-size:0.875rem;color:var(--text-muted);">Current Resume:</span>
            <a href="<?= BASE_URL ?>/api/serve_document.php?type=resume&id=<?= (int)$wp['id'] ?>" target="_blank" class="btn btn-secondary btn-sm" style="display:inline-flex;align-items:center;gap:4px;font-size:0.875rem;">
              <?= svgIcon('document', 14) ?> View My Resume (PDF)
            </a>
          </div>
        <?php endif; ?>
      </div>

      <div class="form-group">
        <label class="profile-advance-option" style="background:var(--bg-secondary);padding:0.85rem;border-radius:var(--radius-md);border:1px solid var(--border);">
          <input type="checkbox" name="agree_safety_pledge" value="1" <?= !empty($wp['safety_pledge_agreed_at']) ? 'checked disabled' : '' ?> style="margin-top:.2rem;accent-color:var(--color-primary);width:18px;height:18px;">
          <span>
            <strong style="font-size:0.875rem;">FixItPro Safety Pledge &amp; Worker Code of Conduct *</strong>
            <small class="form-text" style="display:block;margin-top:2px;font-size:0.75rem;">
              I commit to practice residential job safety, communicate honestly, perform only work within agreed scope, and provide professional service to customers.
              <?php if (!empty($wp['safety_pledge_agreed_at'])): ?>
                <span style="color:var(--color-secondary);font-weight:600;display:block;margin-top:2px;">
                  <span class="badge badge-success">Recorded</span> <?= date('M d, Y g:i A', strtotime($wp['safety_pledge_agreed_at'])) ?>
                </span>
              <?php endif; ?>
            </small>
          </span>
        </label>
      </div>

      <div class="form-group">
        <label for="certifications" style="font-size:0.875rem;font-weight:600;">Certifications &amp; Licenses</label>
        <textarea id="certifications" name="certifications" class="form-control" rows="3" placeholder="List any relevant certifications, licenses, or NC II credentials…"><?= e($wp['certifications']??'') ?></textarea>
        <small class="form-text" style="font-size:0.75rem;">Tip: To verify statutory trade credentials, submit official documentation via <button type="button" onclick="openCredentialsModal()" style="background:none;border:none;color:var(--color-primary);text-decoration:underline;cursor:pointer;padding:0;font-size:inherit;">Manage Trade Credentials</button>.</small>
      </div>
      </details>

      <?php if (!$specificCutover): ?>
      <div class="form-group">
        <div class="form-row profile-rate-row">
          <div class="form-group">
            <label for="minimum_billable_hours" style="font-size:0.875rem;font-weight:600;">Minimum billable duration (hours)</label>
            <input id="minimum_billable_hours" name="minimum_billable_hours" type="number" min="1" max="8" step="0.5" class="form-control" value="<?= e((string)($wp['minimum_billable_hours'] ?? 1)) ?>">
          </div>
        </div>
        <small class="form-text" style="font-size:0.75rem;">The minimum duration applies to each selected service. Set its hourly rate below.</small>
      </div>
      <?php endif; ?>

      <input type="hidden" name="service_radius_km" value="<?= (int)($wp['service_radius_km'] ?? 10) ?>">

      <details class="form-group profile-location p6-disclosure" id="base-location" <?= empty($wp['service_lat']) || empty($wp['service_lng']) || $error ? 'open' : '' ?>>
        <summary><?= svgIcon('pin', 16) ?> Service location <span style="font-size:.875rem;color:var(--text-secondary);font-weight:400;">Review or update your public discovery pin</span></summary>
        <div class="profile-location-heading">
          <span style="display:inline-flex;align-items:center;gap:6px;font-size:1rem;font-weight:700;color:var(--text-primary);">
            <?= svgIcon('pin', 16) ?> Saved Base Service Location (Bacolod City)
          </span>
          <button type="button" id="btnUseCurrentLoc" class="btn btn-secondary btn-sm" style="display:inline-flex;align-items:center;gap:4px;font-size:0.875rem;">
            <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><circle cx="12" cy="12" r="8"/><line x1="12" y1="2" x2="12" y2="4"/><line x1="12" y1="20" x2="12" y2="22"/><line x1="2" y1="12" x2="4" y2="12"/><line x1="20" y1="12" x2="22" y2="12"/></svg>
            Use Current Location
          </button>
        </div>
        <p class="form-text" style="font-size:0.875rem;color:var(--text-secondary);margin:0 0 0.5rem;">
          Public base pin for citywide discovery and initial proximity ranking. Customers can find you here even when offline. (Real-time GPS is used strictly during active travel).
        </p>
        
        <div class="profile-location-preset" style="margin-bottom:0.5rem;">
          <label for="barangayPreset" style="font-size:0.875rem;color:var(--text-secondary);font-weight:600;">Quick Barangay / Area Selector</label>
          <select id="barangayPreset" class="form-control" style="font-size:0.875rem;">
            <option value="">-- Choose Barangay to jump pin --</option>
            <?php foreach ($bacolodBarangays as $bName => $bCoords): ?>
              <option value="<?= e($bName) ?>" data-lat="<?= $bCoords[0] ?>" data-lng="<?= $bCoords[1] ?>"><?= e($bName) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div id="serviceLocationMap" style="height:360px;min-height:300px;border-radius:var(--radius-md);border:1px solid var(--border);position:relative;z-index:1;"></div>

        <div style="display:flex;justify-content:space-between;align-items:center;margin-top:0.75rem;flex-wrap:wrap;gap:0.5rem;">
          <div id="pinStatusText" class="pin-status-pill <?= (!empty($wp['service_lat']) && !empty($wp['service_lng'])) ? 'is-confirmed' : 'is-warning' ?>">
            <?= (!empty($wp['service_lat']) && !empty($wp['service_lng'])) ? 'Pinned at: Lat ' . number_format((float)$wp['service_lat'], 4) . ', Lng ' . number_format((float)$wp['service_lng'], 4) . ' (Bacolod City)' : 'No pin set yet. Click on the map or select a Barangay.' ?>
          </div>
          <button type="button" id="btnClearPin" class="btn btn-ghost btn-sm" style="font-size:0.75rem;padding:4px 8px;">Clear Pin</button>
        </div>

        <!-- Coordinates synced with map pin -->
        <input id="service_lat" type="hidden" name="service_lat" value="<?= e((string)($wp['service_lat'] ?? '')) ?>">
        <input id="service_lng" type="hidden" name="service_lng" value="<?= e((string)($wp['service_lng'] ?? '')) ?>">
      </details>

      <label class="profile-advance-option" style="background:var(--bg-secondary);padding:0.85rem;border-radius:var(--radius-md);border:1px solid var(--border);">
        <input type="checkbox" name="accepts_advance_booking" value="1" <?= !empty($wp['accepts_advance_booking']) ? 'checked' : '' ?> style="margin-top:.2rem;accent-color:var(--color-primary);width:18px;height:18px;">
        <span><strong style="font-size:0.875rem;">Accept advance booking requests while offline</strong><small class="form-text" style="display:block;font-size:0.75rem;margin-top:2px;">Requests remain pending until you accept them. Turning this off keeps your profile discoverable but prevents new advance requests.</small></span>
      </label>

      <?php if (!$specificCutover): ?>
      <div class="form-group">
        <label for="primary_skill" style="font-size:0.875rem;font-weight:600;">Primary Skill</label>
        <select id="primary_skill" name="primary_skill" class="form-control">
          <option value="">Select your main skill</option>
          <?php foreach ($categories as $cat): ?>
            <option value="<?= $cat['id'] ?>" <?= (!empty($myServiceIds) && (int)$cat['id'] === (int)($myServiceIds[0] ?? 0)) ? 'selected' : '' ?>><?= e($cat['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-group" id="skills-services" style="margin-top:1.5rem;padding-top:1.25rem;border-top:1px solid var(--border);">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:1rem;flex-wrap:wrap;gap:0.5rem;">
          <div>
            <h3 style="font-size:1.25rem;font-weight:700;margin:0 0 0.25rem;color:var(--text-primary);display:flex;align-items:center;gap:6px;">
              <?= svgIcon('tools', 18) ?> Services Offered &amp; Skills Profiling
            </h3>
            <p class="form-text" style="margin:0;font-size:0.875rem;color:var(--text-secondary);">Select your categories, declare your tools and skills, and review your eligibility status.</p>
          </div>
          <div style="display:flex;align-items:center;gap:8px;">
            <button type="button" class="btn btn-secondary btn-sm" id="btnOpenCredentialsModal" onclick="openCredentialsModal()" style="display:inline-flex;align-items:center;gap:4px;font-size:0.875rem;">
              <?= svgIcon('shield', 14) ?> Manage Trade Credentials
            </button>
            <span class="badge badge-neutral" style="font-size:0.75rem;">8 Canonical Categories</span>
          </div>
        </div>

        <div style="display:flex;flex-direction:column;gap:1rem;">
          <?php foreach ($categories as $cat):
            $catId = (int)$cat['id'];
            $isSelected = in_array($catId, $myServiceIds, true);
            $svc = $myServicesMap[$catId] ?? null;
            $isRestricted = in_array($catId, [1, 2, 6], true);
            if ($schemaReady && $eligibilityService) {
                $cEval = $eligibilityService->evaluateCategoryEligibility((int)$wp['id'], $catId);
                $badgeClass = $cEval['eligible'] ? 'badge-success' : match($cEval['state']) {
                    'pending_review' => 'badge-warning',
                    'correction_needed' => 'badge-warning',
                    'not_eligible', 'suspended' => 'badge-danger',
                    default => 'badge-neutral'
                };
                $statusLabel = $cEval['eligible'] ? 'Eligible' : match($cEval['state']) {
                    'pending_review' => 'Pending Verification',
                    'correction_needed' => 'Correction Needed',
                    'not_eligible' => 'Not Eligible',
                    'suspended' => 'Suspended',
                    default => 'Incomplete Requirements'
                };
            } else {
                $cEval = ['eligible' => false, 'state' => 'incomplete', 'reason' => 'Service eligibility features require database upgrade.'];
                $badgeClass = 'badge-neutral';
                $statusLabel = 'Selected';
            }
          ?>
            <div class="card" style="margin:0;padding:1rem;background:var(--bg-secondary);border:1px solid var(--border);border-radius:var(--radius-md);">
              <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:0.75rem;flex-wrap:wrap;">
                <label style="display:flex;align-items:center;gap:10px;cursor:pointer;margin:0;font-weight:600;font-size:1rem;">
                  <input type="checkbox" name="services[]" value="<?= $catId ?>" <?= $isSelected ? 'checked' : '' ?> style="accent-color:var(--color-primary);width:18px;height:18px;" onchange="toggleCategoryDetails(<?= $catId ?>, this.checked)">
                  <span style="display:inline-flex;align-items:center;gap:6px;">
                    <?= getCategoryIconSvg($cat['icon'] ?? $cat['name'], 20) ?> <?= e($cat['name']) ?>
                  </span>
                </label>
                <div style="display:flex;align-items:center;gap:6px;">
                  <span class="badge badge-neutral" style="font-size:0.75rem;text-transform:uppercase;">
                    <?= $isRestricted ? 'Restricted Trade' : 'General Service' ?>
                  </span>
                  <?php if ($isSelected): ?>
                    <span class="badge <?= $badgeClass ?>" style="font-size:0.75rem;display:inline-flex;align-items:center;gap:4px;">
                      <?= $cEval['eligible'] ? svgIcon('checkmark', 12) : ($cEval['state'] === 'pending_review' ? svgIcon('clock', 12) : svgIcon('alert-circle', 12)) ?>
                      <?= e($statusLabel) ?>
                    </span>
                  <?php endif; ?>
                </div>
              </div>

              <!-- Collapsible category configuration -->
              <div id="cat-details-<?= $catId ?>" style="<?= $isSelected ? 'display:block;' : 'display:none;' ?>margin-top:0.75rem;padding-top:0.75rem;border-top:1px solid var(--border);">
                <div class="form-group" style="max-width:280px;margin-bottom:0.75rem;">
                  <label for="service_rate_<?= $catId ?>" style="font-size:0.875rem;font-weight:600;margin-bottom:0.25rem;display:block;">
                    Hourly Rate for <?= e($cat['name']) ?> *
                  </label>
                  <div class="rate-input-group">
                    <span class="rate-currency-prefix" aria-hidden="true">₱</span>
                    <input id="service_rate_<?= $catId ?>" type="number" name="service_rates[<?= $catId ?>]" class="rate-input-field" min="0.01" max="99999999.99" step="0.01" placeholder="0.00" value="<?= e((string)($svc['hourly_rate'] ?? $wp['hourly_rate'] ?? '')) ?>" <?= $isSelected ? 'required' : 'disabled' ?>>
                  </div>
                  <?php if (!$user['is_verified']): ?><small class="form-text" style="font-size:0.75rem;margin-top:0.25rem;display:block;">Suggested range: ₱<?= number_format((float)$cat['suggested_min_rate'], 2) ?>–₱<?= number_format((float)$cat['suggested_max_rate'], 2) ?>/hr.</small><?php endif; ?>
                </div>
                <?php if ($isSelected && !$cEval['eligible']): ?>
                  <div class="alert alert-info" style="font-size:0.75rem;padding:0.5rem 0.75rem;margin-bottom:0.75rem;line-height:1.45;">
                    <strong>Requirement Guidance:</strong> <?= e($cEval['reason']) ?>
                  </div>
                <?php endif; ?>

                <div class="category-service-overview" style="margin-bottom:0.75rem;">
                  <span style="font-size:0.75rem;font-weight:700;text-transform:uppercase;letter-spacing:0.04em;color:var(--text-muted);display:block;margin-bottom:2px;">Service Overview</span>
                  <p style="margin:0;font-size:0.875rem;color:var(--text-secondary);line-height:1.45;">
                    <?= e($cat['description'] ?? 'Standard maintenance and repair services.') ?>
                  </p>
                </div>

                <div class="form-row">
                  <div class="form-group" style="margin-bottom:0.5rem;">
                    <label for="cat_skills_<?= $catId ?>" style="font-size:0.875rem;font-weight:600;">Declared Skills for <?= e($cat['name']) ?> *</label>
                    <input id="cat_skills_<?= $catId ?>" type="text" name="category_skills[<?= $catId ?>]" class="form-control" style="font-size:0.875rem;" value="<?= e($svc['declared_skills'] ?? '') ?>" placeholder="e.g. Specialized tasks, methods, experience">
                  </div>
                  <div class="form-group" style="margin-bottom:0.5rem;">
                    <label for="cat_tools_<?= $catId ?>" style="font-size:0.875rem;font-weight:600;">Tools &amp; Equipment for <?= e($cat['name']) ?> *</label>
                    <input id="cat_tools_<?= $catId ?>" type="text" name="category_tools[<?= $catId ?>]" class="form-control" style="font-size:0.875rem;" value="<?= e($svc['declared_tools'] ?? '') ?>" placeholder="e.g. Tools and safety gear you bring">
                  </div>
                </div>

                <!-- Native accessible expandable work scope & restrictions -->
                <details class="work-scope-accordion" style="margin:0.75rem 0;background:var(--bg-card);border:1px solid var(--border);border-radius:var(--radius-sm);overflow:hidden;">
                  <summary style="padding:0.5rem 0.75rem;font-size:0.75rem;font-weight:600;color:var(--text-primary);cursor:pointer;display:flex;align-items:center;gap:6px;user-select:none;background:var(--bg-secondary);">
                    <?= svgIcon('info', 14) ?> <span>View Work Scope &amp; Restrictions</span>
                  </summary>
                  <div class="work-scope-content" style="padding:0.75rem;font-size:0.75rem;color:var(--text-secondary);line-height:1.5;border-top:1px solid var(--border);">
                    <div style="margin-bottom:0.6rem;">
                      <strong style="color:var(--text-primary);display:block;margin-bottom:2px;">Permitted Scope:</strong>
                      <span><?= e($cat['permitted_scope'] ?? 'Standard maintenance, troubleshooting, and repairs within recognized trade practices.') ?></span>
                    </div>
                    <?php if (!empty($cat['excluded_scope'])): ?>
                      <div style="color:var(--color-danger, #EF4444);">
                        <strong style="display:block;margin-bottom:2px;">Work Exclusions &amp; Safety Restrictions:</strong>
                        <span><?= e($cat['excluded_scope']) ?></span>
                      </div>
                    <?php endif; ?>
                  </div>
                </details>

                <?php $categorySafetyRecorded = !empty($svc['safety_pledged_at']); ?>
                <label style="font-size:0.875rem;display:flex;align-items:flex-start;gap:8px;margin:0.5rem 0 0.75rem;cursor:<?= $categorySafetyRecorded ? 'default' : 'pointer' ?>;line-height:1.4;">
                  <input type="checkbox" name="category_safety[<?= $catId ?>]" value="1" <?= $categorySafetyRecorded ? 'checked disabled' : '' ?> style="accent-color:var(--color-primary);width:16px;height:16px;margin-top:2px;flex-shrink:0;">
                  <span>I have reviewed the permitted scope and restrictions for <?= e($cat['name']) ?>, and agree to perform only authorized work adhering to these safety standards.</span>
                </label>
                <?php if ($categorySafetyRecorded): ?>
                  <small class="form-text" role="status" style="display:block;margin:-0.35rem 0 0.75rem 1.5rem;">
                    <span class="badge badge-success">Recorded</span> <?= date('M d, Y g:i A', strtotime($svc['safety_pledged_at'])) ?>
                  </small>
                <?php endif; ?>

                <?php if ($isRestricted): ?>
                  <div class="statutory-notice-card">
                    <div class="statutory-notice-title">
                      <?= svgIcon('shield', 14) ?> Trade Credential Required
                    </div>
                    <div class="statutory-notice-text">
                      <?php if ($catId === 1): ?>
                        Regulated trade. Requires an active PRC Master Plumber license, or a TESDA Plumbing NC II certificate under verified professional supervision.
                      <?php elseif ($catId === 2): ?>
                        Regulated trade. Requires an active PRC Registered Master Electrician (RME/REE) license, or a TESDA EIM NC II certificate under verified professional supervision.
                      <?php elseif ($catId === 6): ?>
                        Regulated trade. Requires an active PRC Mechanical Engineer license, or a TESDA RAC NC II certificate with verified environmental refrigerant clearance.
                      <?php endif; ?>
                    </div>

                    <?php
                      $catCerts = $myCertsByCategory[$catId] ?? [];
                    ?>
                    <?php if (!empty($catCerts)): ?>
                      <div class="form-group" style="margin-bottom:0.5rem;">
                        <label for="cat_cert_<?= $catId ?>" style="font-size:0.875rem;font-weight:600;">Link Submitted Trade Credential:</label>
                        <select id="cat_cert_<?= $catId ?>" name="category_cert[<?= $catId ?>]" class="form-control" style="font-size:0.875rem;">
                          <option value="">-- Choose Credential --</option>
                          <?php foreach ($catCerts as $cc): ?>
                            <option value="<?= (int)$cc['id'] ?>" <?= (!empty($svc['approved_cert_id']) && (int)$svc['approved_cert_id'] === (int)$cc['id']) ? 'selected' : '' ?>>
                              <?= e($cc['cert_name']) ?> (<?= e(ucfirst($cc['status'])) ?><?= !empty($cc['regulatory_scope']) ? ' - ' . e($cc['regulatory_scope']) : '' ?>)
                            </option>
                          <?php endforeach; ?>
                        </select>
                      </div>
                    <?php else: ?>
                      <p style="margin:0 0 0.5rem 0;color:var(--text-muted);font-size:0.75rem;">No credentials uploaded for this category yet.</p>
                    <?php endif; ?>

                    <button type="button" class="btn btn-secondary btn-sm" onclick="openCredentialsModal(<?= $catId ?>)" style="font-size:0.75rem;padding:4px 10px;display:inline-flex;align-items:center;gap:4px;">
                      <?= svgIcon('shield', 12) ?> Upload / View Trade Credentials
                    </button>
                  </div>
                <?php endif; ?>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
      <script>
      function toggleCategoryDetails(catId, isChecked) {
        const details = document.getElementById('cat-details-' + catId);
        if (details) {
          details.style.display = isChecked ? 'block' : 'none';
        }
        const rate = document.getElementById('service_rate_' + catId);
        const selected = isChecked || document.getElementById('primary_skill')?.value === String(catId);
        if (rate) { rate.disabled = !selected; rate.required = selected; }
      }
      document.getElementById('primary_skill')?.addEventListener('change', () => {
        document.querySelectorAll('input[name="services[]"]').forEach(box => toggleCategoryDetails(box.value, box.checked));
      });
      </script>
      <?php endif; ?>

      <div class="form-group" id="portfolio-upload" style="margin-top:1.5rem;padding-top:1.25rem;border-top:1px solid var(--border);">
        <label for="portfolio_images" style="display:flex;align-items:center;gap:6px;font-size:0.875rem;font-weight:600;margin-bottom:0.25rem;">
          <?= svgIcon('camera', 18) ?> Upload Portfolio Images <span style="font-weight:400;color:var(--text-muted);">(Optional)</span>
        </label>
        <input type="file" name="portfolio_images[]" id="portfolio_images" class="form-control" multiple accept="image/jpeg, image/png, image/webp" style="background:var(--bg-secondary);padding:.5rem;">
        <small class="form-text" style="font-size:0.75rem;margin-top:0.25rem;">Showcase your past work. You can select multiple images (JPG, PNG, WEBP).</small>
      </div>

      <details class="p6-disclosure profile-optional-section" id="security-password">
        <summary><?= svgIcon('lock', 18) ?> Change password (optional)</summary>
        <p class="form-text">Leave these fields blank to keep your current password.</p>
      
      <div class="form-group">
        <label for="current_password" style="font-size:0.875rem;font-weight:600;">Current Password</label>
        <input id="current_password" type="password" name="current_password" class="form-control" placeholder="Leave blank to keep current" autocomplete="current-password">
      </div>
      <div class="form-row">
        <div class="form-group">
          <label for="new_password" style="font-size:0.875rem;font-weight:600;">New Password</label>
          <input id="new_password" type="password" name="new_password" class="form-control" placeholder="Min. 8 characters" minlength="8" maxlength="72" autocomplete="new-password" aria-describedby="pwdStrengthText">
          <!-- Password Strength Bar -->
          <div class="pwd-meter-wrap" id="pwdMeterWrap" style="display:none">
            <div class="pwd-meter-bars" aria-hidden="true">
              <div class="pwd-meter-bar" id="pwdBar1"></div>
              <div class="pwd-meter-bar" id="pwdBar2"></div>
              <div class="pwd-meter-bar" id="pwdBar3"></div>
              <div class="pwd-meter-bar" id="pwdBar4"></div>
            </div>
            <div class="pwd-meter-label">
              <span role="status">Strength: <strong id="pwdStrengthText">Use at least 8 characters.</strong></span>
              <span id="pwdLengthText">0 chars</span>
            </div>
          </div>
        </div>
        <div class="form-group">
          <label for="confirm_password" style="font-size:0.875rem;font-weight:600;">Confirm New Password</label>
          <input id="confirm_password" type="password" name="confirm_password" class="form-control" placeholder="Confirm your new password" maxlength="72" autocomplete="new-password" aria-describedby="pwdMatchFeedback">
          <div id="pwdMatchFeedback" role="status" style="font-size:0.75rem;color:var(--text-primary);margin-top:0.35rem;min-height:1rem;"></div>
        </div>
      </div>
      </details>

      <div class="form-actions-bar is-sticky-mobile">
        <button type="submit" class="btn btn-primary profile-save" style="display:inline-flex;align-items:center;gap:6px;">
          <?= svgIcon('checkmark', 16) ?> Save Profile
        </button>
      </div>
    </form>
    
    <!-- Portfolio Gallery -->
    <div class="profile-form-section" id="portfolio-gallery" style="margin-top:1.5rem;padding-top:1.25rem;border-top:1px solid var(--border);">
        <h3 style="font-size:1.25rem;font-weight:700;margin:0 0 0.5rem;color:var(--text-primary);display:flex;align-items:center;gap:6px;">
          <?= svgIcon('camera', 18) ?> My Portfolio Gallery
        </h3>
        <?php if (!empty($portfolioImages)): ?>
        <div class="profile-portfolio-grid">
            <?php foreach ($portfolioImages as $img): ?>
            <?php 
                $path = $img['file_path'] ?? $img['image_path'] ?? '';
                if (!str_starts_with($path, 'assets/')) {
                    $path = 'assets/uploads/portfolio/' . $path;
                }
                $imgUrl = BASE_URL . '/api/serve_document.php?type=portfolio&id=' . (int)$img['id'];
            ?>
            <div style="position:relative;border-radius:var(--radius-md);overflow:hidden;border:1px solid var(--border);aspect-ratio:1;">
                <button type="button" class="portfolio-preview" aria-label="View portfolio image" onclick="viewImage('<?= e($imgUrl) ?>', 'Portfolio Image')"><img src="<?= e($imgUrl) ?>" alt="Portfolio work" loading="lazy"></button>
                <?php if (isset($img['status'])): ?>
                <span class="badge" style="position:absolute;bottom:5px;left:5px;font-size:0.75rem;background:var(--color-slate-900, #0A0D14);color:#FFFFFF;">
                  <?= e(ucwords(str_replace('_', ' ', $img['status']))) ?>
                </span>
                <?php endif; ?>
                <form method="POST" data-confirm="Archive this portfolio image?" style="position:absolute;top:5px;right:5px;margin:0"><input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="action" value="archive_portfolio"><input type="hidden" name="id" value="<?= (int)$img['id'] ?>"><button type="submit" class="btn-icon-danger" style="font-size:1.25rem;line-height:1;" aria-label="Archive image" data-tooltip="Archive">&times;</button></form>
            </div>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="profile-portfolio-empty">
          <?= svgIcon('camera', 18) ?>
          <div>
            <p style="font-weight:600;">You haven't uploaded any portfolio images yet.</p>
            <p class="form-text" style="font-size:0.75rem;">Upload photos of your past work to build trust and attract more customers!</p>
          </div>
        </div>
        <?php endif; ?>
    </div>
  </div>

  <!-- Government ID Verification Card -->
  <div class="card" id="identity-verification">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:1rem;flex-wrap:wrap;gap:0.5rem;">
      <div>
        <h2 class="worker-section-title" style="margin:0;display:flex;align-items:center;gap:8px;">
          <?= svgIcon('shield', 20) ?> Government ID Verification
        </h2>
        <p class="form-text" style="margin:0.25rem 0 0 0;">
          <?= (int)$user['is_verified'] === 1 ? 'Your government ID and legal identity have been verified and approved.' : 'Verify your legal identity with a government-issued ID and selfie photo.' ?>
        </p>
      </div>
      <div>
        <?= submissionBadge((int)$user['is_verified'] === 1 ? 'approved' : ($pendingIdentity ? 'pending' : 'incomplete')) ?>
      </div>
    </div>

    <?php if ((int)$user['is_verified'] === 1): ?>
      <div class="alert alert-success" style="display:flex;align-items:flex-start;gap:10px;">
        <span style="font-size:1.25rem;line-height:1;"><?= svgIcon('checkmark', 20) ?></span>
        <div>
          <strong>Your identity is verified!</strong>
          <p style="margin:0.25rem 0 0 0;font-size:0.875rem;">Your government ID has been reviewed and approved by an administrator. Your worker account is verified and eligible to accept customer service bookings.</p>
        </div>
      </div>
      <p style="font-size:0.875rem;color:var(--text-muted);margin-top:0.5rem;">
        Your identity documents remain strictly confidential and protected under RA 10173 (Data Privacy Act of 2012). They are never shared with customers.
      </p>
    <?php elseif ($pendingIdentity && !$canReplaceIdentity): ?>
      <div class="alert alert-info" style="display:flex;align-items:flex-start;gap:10px;">
        <span style="font-size:1.25rem;line-height:1;"><?= svgIcon('clock', 20) ?></span>
        <div>
          <strong>Verification in progress</strong>
          <p style="margin:0.25rem 0 0 0;font-size:0.875rem;"><?= e($identityAdvice) ?></p>
        </div>
      </div>
      <p style="font-size:0.875rem;color:var(--text-muted);margin-top:0.5rem;">
        Your ID and selfie remain private. An administrator will review your documents before activation.
      </p>
    <?php elseif ($identitySchemaReady): ?>
      <div class="identity-notice" style="margin-bottom:1.25rem;">
        <div class="identity-notice-icon"><?= svgIcon('shield', 22) ?></div>
        <div class="identity-notice-body">
          <div class="identity-notice-title">Government ID &amp; Selfie Submission</div>
          <p class="identity-notice-text">
            <?= $canReplaceIdentity ? e($identityAdvice) . ' The current submission remains available for administrator review until you submit a replacement.' : ($groupedIdentity ? 'Your previous submission was not approved. Please provide a clear, complete replacement set.' : 'Provide clear photos of your valid government ID and a selfie.') ?>
            Documents are privately reviewed before worker profile activation.
          </p>
          <div class="identity-notice-specs">
            <span class="identity-spec-pill">JPG or PNG</span>
            <span class="identity-spec-pill">Max 5 MB each</span>
            <span class="identity-spec-pill">Flat &amp; well-lit</span>
          </div>
        </div>
      </div>

      <form id="identityResubmitForm" method="POST" enctype="multipart/form-data" data-loading>
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="upload_type" value="identity_group">

        <div class="form-group">
          <label for="identity_type" style="font-size:0.875rem;font-weight:600;">Government ID type <span class="identity-slot-req" aria-hidden="true">*</span></label>
          <select id="identity_type" name="identity_type" class="form-control" required>
            <option value="">Select your ID</option>
            <?php foreach (['Philippine National ID','Philippine Passport',"Driver's License",'PRC Professional ID','UMID'] as $identityOption): ?>
            <option value="<?= e($identityOption) ?>"><?= e($identityOption) ?></option>
            <?php endforeach; ?>
          </select>
          <p class="form-text" style="font-size:0.75rem;margin-top:0.35rem">Provide clear photos of the ID front / photo page and your selfie.</p>
        </div>

        <div class="identity-mode-group">
          <span class="identity-mode-legend">Capture method</span>
          <div class="identity-mode-toggle" role="radiogroup" aria-label="Capture method">
            <label class="identity-mode-pill active">
              <input type="radio" name="capture_mode" value="camera" checked>
              <span class="identity-mode-icon"><?= svgIcon('camera', 18) ?></span>
              <span class="identity-mode-label">Use Camera</span>
              <span class="identity-mode-badge">Recommended</span>
            </label>
            <label class="identity-mode-pill">
              <input type="radio" name="capture_mode" value="manual">
              <span class="identity-mode-icon"><?= svgIcon('upload', 18) ?></span>
              <span class="identity-mode-label">Upload Files</span>
            </label>
          </div>
        </div>

        <div id="identityCamera" class="identity-camera-container" hidden>
          <div class="identity-camera-viewfinder">
            <video id="identityVideo" autoplay playsinline muted aria-label="Camera preview"></video>
            <div class="identity-camera-guide" aria-hidden="true"></div>
          </div>
          <div class="identity-camera-controls">
            <button type="button" class="btn btn-primary btn-sm" id="capturePhoto"><?= svgIcon('camera', 16) ?> Capture Photo</button>
            <button type="button" class="btn btn-ghost btn-sm" id="stopCamera"><?= svgIcon('x-mark', 14) ?> Close Camera</button>
          </div>
        </div>

        <div id="identityCaptureStatus" class="identity-status-banner" role="status" aria-live="polite">
          <span class="identity-status-icon" aria-hidden="true"><?= svgIcon('alert', 16) ?></span>
          <span class="identity-status-text"></span>
        </div>

        <?php
        $slotSteps = ['front' => 1, 'selfie' => 2];
        $slotTitles = [
            'front' => 'ID Front / Passport Photo Page',
            'selfie'=> 'Selfie'
        ];
        $slotHints = [
            'front' => 'Capture the full front side of your ID card or passport photo page.',
            'selfie'=> 'Look straight at the camera. Ensure your face is centered and clearly lit.'
        ];
        foreach (['front','selfie'] as $kind):
        ?>
        <div class="identity-slot identity-slot-card" id="identitySlot_<?= $kind ?>" style="margin-top:0.75rem;">
          <div class="identity-slot-header">
            <div class="identity-slot-title-wrap">
              <span class="identity-slot-step" id="identityStep_<?= $kind ?>"><?= $slotSteps[$kind] ?></span>
              <label for="identity_<?= $kind ?>" class="identity-slot-title"><?= e($slotTitles[$kind]) ?> <span class="identity-slot-req" aria-hidden="true">*</span></label>
            </div>
            <span class="identity-slot-badge" id="identityBadge_<?= $kind ?>">Required</span>
          </div>
          <p class="identity-slot-hint"><?= e($slotHints[$kind]) ?></p>

          <div class="identity-action-row">
            <button type="button" class="btn btn-primary btn-sm identity-camera-button" data-kind="<?= $kind ?>">
              <?= svgIcon('camera', 16) ?> <span>Take Photo</span>
            </button>
            <div class="identity-manual identity-manual-wrap" hidden>
              <input id="identity_<?= $kind ?>" type="file" name="identity_<?= $kind ?>" accept="image/jpeg,image/png">
            </div>
          </div>

          <div class="identity-preview-wrap" id="identityPreviewWrap_<?= $kind ?>" hidden>
            <img id="identityPreview_<?= $kind ?>" src="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg'/%3E" alt="<?= e($slotTitles[$kind]) ?> preview" class="identity-preview-thumb">
            <div class="identity-preview-meta">
              <span class="identity-preview-status"><?= svgIcon('checkmark', 14) ?> Photo captured</span>
              <button type="button" class="btn btn-ghost btn-sm identity-retake" data-kind="<?= $kind ?>">
                <?= svgIcon('x-mark', 14) ?> Retake Photo
              </button>
            </div>
          </div>

          <?php if ($kind === 'front'): ?>
          <div class="identity-precheck-box" id="identityPrecheckWrap_<?= $kind ?>" hidden>
            <div class="identity-precheck-header">
              <span class="identity-precheck-title">Automated Pre-Check</span>
              <span class="identity-precheck-overall" id="precheckOverall_<?= $kind ?>">Pending</span>
            </div>
            <div class="identity-precheck-grid">
              <div class="precheck-item" id="precheckItem_quality_<?= $kind ?>">
                <div class="precheck-item-icon"><?= svgIcon('shield', 14) ?></div>
                <div class="precheck-item-info">
                  <span class="precheck-item-label">Photo Quality</span>
                  <span class="precheck-item-val" id="precheckVal_quality_<?= $kind ?>">Pending</span>
                </div>
              </div>
              <div class="precheck-item" id="precheckItem_type_<?= $kind ?>">
                <div class="precheck-item-icon"><?= svgIcon('document', 14) ?></div>
                <div class="precheck-item-info">
                  <span class="precheck-item-label">Government ID Type</span>
                  <span class="precheck-item-val" id="precheckVal_type_<?= $kind ?>">Pending</span>
                </div>
              </div>
              <div class="precheck-item" id="precheckItem_name_<?= $kind ?>">
                <div class="precheck-item-icon"><?= svgIcon('user', 14) ?></div>
                <div class="precheck-item-info">
                  <span class="precheck-item-label">Registered Name</span>
                  <span class="precheck-item-val" id="precheckVal_name_<?= $kind ?>">Pending</span>
                </div>
              </div>
            </div>
            <div class="precheck-message" id="precheckMsg_<?= $kind ?>" role="status"></div>
            <div class="precheck-manual-review-prompt" id="precheckManualReview_<?= $kind ?>" hidden>
              <strong>Manual Review Eligible:</strong> 3 automated screening attempts were inconclusive. You may submit this photo for manual administrator assessment.
            </div>
            <div class="precheck-name-mismatch-prompt" id="precheckNameMismatch_<?= $kind ?>" hidden style="margin-top:0.5rem;padding:0.6rem 0.75rem;background:var(--bg-secondary);border:1px solid var(--border);border-radius:var(--radius-sm);font-size:0.75rem;">
              <?= svgIcon('info', 14) ?> <span>Is your account name different from your ID? You can update your registered name in the Account Details section above before submitting.</span>
            </div>
          </div>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>

        <button class="btn btn-primary" type="submit" id="submitIdentityBtn" style="margin-top:1.25rem;width:100%;">
          <?= svgIcon('shield', 18) ?> <?= $canReplaceIdentity ? 'Submit corrected ID and selfie' : 'Submit complete identity set' ?>
        </button>
      </form>
    <?php else: ?>
      <form method="POST" enctype="multipart/form-data" data-loading>
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="upload_type" value="verification">
        <div class="form-group">
          <label for="document_type">Document Type *</label>
          <select id="document_type" name="document_type" class="form-control" required>
            <option value="">Select document</option>
            <option>National ID</option>
            <option>Driver's License</option>
            <option>TIN ID</option>
            <option>Passport</option>
            <option>Other Government ID</option>
          </select>
        </div>
        <div class="form-group">
          <label for="document">File *</label>
          <input id="document" type="file" name="document" class="form-control" accept="image/jpeg,image/png,application/pdf" required>
          <small class="form-text">JPG, PNG, or PDF, maximum 5MB.</small>
        </div>
        <button class="btn btn-primary" type="submit">Submit for Review</button>
      </form>
    <?php endif; ?>

    <!-- Verification History List -->
    <div style="margin-top:1.5rem;padding-top:1.25rem;border-top:1px solid var(--border);">
      <h3 style="font-size:1rem;font-weight:700;margin-bottom:0.75rem;color:var(--text-primary);">Submitted Identity Documents</h3>
      <?php if (empty($verifications)): ?>
        <?php if ((int)$user['is_verified'] === 1): ?>
          <div style="display:flex;align-items:center;gap:8px;padding:0.75rem 1rem;background:var(--bg-secondary);border:1px solid var(--border);border-radius:var(--radius-sm);font-size:0.875rem;color:var(--text-secondary);">
            <span style="color:var(--color-secondary);display:inline-flex;"><?= svgIcon('checkmark', 16) ?></span>
            <span>Identity verified by platform administration review. No additional verification documents are required at this time.</span>
          </div>
        <?php else: ?>
          <p class="form-text" style="margin:0;font-size:0.875rem;">No verification documents submitted yet. Please submit your government-issued ID to activate your profile.</p>
        <?php endif; ?>
      <?php else: ?>
        <div style="display:flex;flex-direction:column;gap:0.6rem;">
          <?php foreach ($verifications as $vDoc): ?>
            <div style="display:flex;align-items:center;justify-content:space-between;padding:0.6rem 0.75rem;background:var(--bg-secondary);border:1px solid var(--border);border-radius:var(--radius-sm);flex-wrap:wrap;gap:0.5rem;">
              <div>
                <a href="<?= BASE_URL ?>/api/serve_document.php?type=verification&id=<?= (int)$vDoc['id'] ?>" target="_blank" style="font-weight:600;font-size:0.875rem;display:inline-flex;align-items:center;gap:4px;">
                  <?= svgIcon('document', 14) ?> <?= e($vDoc['document_type']) ?><?= !empty($vDoc['evidence_kind']) ? ' · ' . e(ucfirst($vDoc['evidence_kind'])) : '' ?>
                </a>
                <small style="display:block;color:var(--text-muted);font-size:0.75rem;">Submitted on <?= date('M d, Y', strtotime($vDoc['created_at'])) ?></small>
                <?php if (!empty($vDoc['admin_notes'])): ?>
                  <small style="display:block;color:var(--color-danger);font-size:0.75rem;margin-top:2px;">Feedback: <?= e($vDoc['admin_notes']) ?></small>
                <?php endif; ?>
              </div>
              <div>
                <?= submissionBadge($vDoc['status']) ?>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div><!-- /.profile-main-column -->
</div><!-- /.profile-layout -->
<?php if (!$pendingDeletionRequest): ?>
<div class="profile-danger-box">
  <div style="display:flex;align-items:center;gap:8px;margin-bottom:0.35rem;">
    <span style="color:var(--color-danger);display:inline-flex;"><?= svgIcon('alert', 20) ?></span>
    <h3 style="margin:0;font-size:1.25rem;font-weight:700;color:var(--text-primary);">Account Deletion</h3>
  </div>
  <p style="margin:0 0 1rem;color:var(--text-secondary);font-size:0.875rem;line-height:1.5;">
    Request that an administrator review deletion of your account and associated information. This does not delete data automatically.
  </p>
  <form method="POST" data-confirm="Send an account deletion request to the administrator? Your account will not be deleted immediately.">
    <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
    <input type="hidden" name="action" value="request_account_deletion">
    <button type="submit" class="btn btn-ghost" style="color:var(--color-danger);border:1px solid rgba(239,68,68,0.3);display:inline-flex;align-items:center;gap:6px;">
      <?= svgIcon('trash', 15) ?> Request Account Deletion
    </button>
  </form>
</div>
<?php endif; ?>

<!-- Manage Trade Credentials Modal -->
<div id="credentialsModal" class="modal-overlay" role="dialog" aria-modal="true" aria-labelledby="credentialsModalTitle" hidden>
  <div class="modal-credentials-content" role="document">
    <!-- Header -->
    <div style="display:flex;align-items:center;justify-content:space-between;padding:1rem 1.25rem;border-bottom:1px solid var(--border);background:var(--bg-secondary);">
      <h3 id="credentialsModalTitle" style="margin:0;font-size:1.25rem;font-weight:700;display:flex;align-items:center;gap:8px;color:var(--text-primary);">
        <?= svgIcon('shield', 18) ?> Manage Trade Credentials
      </h3>
      <button type="button" class="btn-icon" aria-label="Close credentials dialog" onclick="closeCredentialsModal()" style="background:transparent;border:none;color:var(--text-muted);cursor:pointer;padding:6px;display:flex;align-items:center;justify-content:center;border-radius:var(--radius-sm);">
        <?= svgIcon('x-mark', 18) ?>
      </button>
    </div>

    <!-- Tabs -->
    <div class="modal-tabs" role="tablist" aria-label="Credential tabs">
      <button type="button" class="modal-tab-btn active" id="tabBtnUpload" role="tab" aria-selected="true" aria-controls="tabPanelUpload" onclick="switchCredentialsTab('upload')">
        <?= svgIcon('camera', 14) ?> Submit Credential
      </button>
      <button type="button" class="modal-tab-btn" id="tabBtnSubmissions" role="tab" aria-selected="false" aria-controls="tabPanelSubmissions" onclick="switchCredentialsTab('submissions')">
        <?= svgIcon('shield', 14) ?> My Credentials (<?= count($allCertifications) ?>)
      </button>
    </div>

    <!-- Modal Body -->
    <div class="modal-content-panels">
      <div id="tabPanelUpload" role="tabpanel" aria-labelledby="tabBtnUpload">
        <form id="credentialUploadForm" class="modal-upload-form" method="POST" action="<?= BASE_URL ?>/worker/profile.php" enctype="multipart/form-data" data-loading>
          <div class="modal-form-scroll">
            <?php if (!empty($success) && (isset($_GET['modal']) && $_GET['modal'] === 'credentials')): ?>
              <div class="alert alert-success" style="margin-bottom:1rem;display:flex;align-items:center;gap:8px;">
                <?= svgIcon('checkmark', 16) ?> <?= e($success) ?>
              </div>
            <?php endif; ?>
            <?php if (!empty($credentialError)): ?>
              <div class="alert alert-danger" role="alert" aria-live="polite" style="margin-bottom:1rem;display:flex;align-items:center;gap:8px;">
                <?= svgIcon('alert', 16) ?> <?= e($credentialError) ?>
              </div>
            <?php endif; ?>
            <p class="form-text" style="margin:0 0 1rem 0;font-size:0.875rem;">
              Submit statutory certifications or licenses (TESDA, PRC, DENR) to unlock restricted service categories and verify your trade skills.
            </p>
          <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
          <input type="hidden" name="upload_type" value="certification">

          <div class="form-group" style="margin-bottom:0.85rem;">
            <label for="modal_category_id" style="font-weight:600;font-size:0.875rem;display:block;margin-bottom:0.25rem;">Related Service *</label>
            <select id="modal_category_id" name="category_id" class="form-control" required style="width:100%;font-size:0.875rem;">
              <option value="">-- Choose a Service Category --</option>
              <?php foreach ($categories as $category): ?>
                <option value="<?= (int)$category['id'] ?>" <?= in_array((int)$category['id'], [1, 2, 6], true) ? 'data-restricted="1"' : '' ?>>
                  <?= e($category['name']) ?><?= in_array((int)$category['id'], [1, 2, 6], true) ? ' (Statutory Review Required)' : '' ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <?php if (function_exists('workerEligibilitySchemaReady') && workerEligibilitySchemaReady($pdo)): ?>
          <div class="form-group" style="margin-bottom:0.85rem;">
            <label for="modal_credential_type" style="font-weight:600;font-size:0.875rem;display:block;margin-bottom:0.25rem;">Credential Type *</label>
            <select id="modal_credential_type" name="credential_type" class="form-control" required style="width:100%;font-size:0.875rem;">
              <option value="">-- Choose Credential Type --</option>
              <option value="tesda_nc2">TESDA National Certificate II (NC II)</option>
              <option value="tesda_nc3">TESDA National Certificate III (NC III)</option>
              <option value="prc_license">PRC Professional License</option>
              <option value="denr_emb_clearance">DENR EMB Environmental Clearance</option>
              <option value="contractor_license">Contractor / Trade License</option>
              <option value="other_unclassified">Other Trade Credential</option>
            </select>
          </div>

          <div class="form-group" style="margin-bottom:0.85rem;">
            <label for="modal_cert_name" style="font-weight:600;font-size:0.875rem;display:block;margin-bottom:0.25rem;">Certification / License Name *</label>
            <input id="modal_cert_name" name="cert_name" class="form-control" placeholder="e.g. Electrical Installation & Maintenance NC II" required maxlength="150" style="width:100%;font-size:0.875rem;">
          </div>

          <div class="form-group" style="margin-bottom:0.85rem;">
            <label for="modal_regulatory_scope" style="font-weight:600;font-size:0.875rem;display:block;margin-bottom:0.25rem;">Registered Trade or Scope *</label>
            <input id="modal_regulatory_scope" name="regulatory_scope" class="form-control" placeholder="As written on your certificate or license" required maxlength="100" style="width:100%;font-size:0.875rem;">
          </div>

          <div class="modal-form-grid-2">
            <div class="form-group" style="margin:0;">
              <label for="modal_issuing_body" style="font-weight:600;font-size:0.875rem;display:block;margin-bottom:0.25rem;">Issuing Body</label>
              <input id="modal_issuing_body" name="issuing_body" class="form-control" placeholder="e.g. TESDA, PRC" maxlength="150" style="width:100%;font-size:0.875rem;">
            </div>
            <div class="form-group" style="margin:0;">
              <label for="modal_certificate_number" style="font-weight:600;font-size:0.875rem;display:block;margin-bottom:0.25rem;">Certificate / License #</label>
              <input id="modal_certificate_number" name="certificate_number" class="form-control" placeholder="e.g. 210603020001" maxlength="100" style="width:100%;font-size:0.875rem;">
            </div>
          </div>

          <div class="modal-form-grid-2">
            <div class="form-group" style="margin:0;">
              <label for="modal_expiry_date" style="font-weight:600;font-size:0.875rem;display:block;margin-bottom:0.25rem;">Expiry Date</label>
              <input id="modal_expiry_date" type="date" name="expiry_date" class="form-control" style="width:100%;font-size:0.875rem;">
            </div>
            <div class="form-group" style="margin:0;display:flex;align-items:flex-end;">
              <label style="font-size:0.875rem;display:flex;align-items:center;gap:6px;cursor:pointer;padding-bottom:0.4rem;">
                <input type="checkbox" name="requires_expiry_date" value="1" checked id="modal_requires_expiry"> Has Expiry Date
              </label>
            </div>
          </div>

          <div class="modal-form-grid-2">
            <div class="form-group" style="margin:0;">
              <label for="modal_supervising_license" style="font-weight:600;font-size:0.875rem;display:block;margin-bottom:0.25rem;">Supervising License # (Optional)</label>
              <input id="modal_supervising_license" name="supervising_license_number" class="form-control" placeholder="Optional" maxlength="100" style="width:100%;font-size:0.875rem;">
            </div>
            <div class="form-group" style="margin:0;">
              <label for="modal_accredited_entity" style="font-weight:600;font-size:0.875rem;display:block;margin-bottom:0.25rem;">Accredited Entity (Optional)</label>
              <input id="modal_accredited_entity" name="accredited_entity_name" class="form-control" placeholder="Optional" maxlength="150" style="width:100%;font-size:0.875rem;">
            </div>
          </div>
          <?php else: ?>
          <div class="form-group" style="margin-bottom:0.85rem;">
            <label for="modal_cert_name" style="font-weight:600;font-size:0.875rem;display:block;margin-bottom:0.25rem;">Certification Name *</label>
            <input id="modal_cert_name" name="cert_name" class="form-control" placeholder="TESDA NC II" required style="width:100%;font-size:0.875rem;">
          </div>
          <div class="form-group" style="margin-bottom:0.85rem;">
            <label for="modal_issuing_body" style="font-weight:600;font-size:0.875rem;display:block;margin-bottom:0.25rem;">Issuing Body</label>
            <input id="modal_issuing_body" name="issuing_body" class="form-control" placeholder="TESDA" style="width:100%;font-size:0.875rem;">
          </div>
          <?php endif; ?>

          <div class="form-group" style="margin-bottom:1.25rem;">
            <label for="modal_certificate_file" style="font-weight:600;font-size:0.875rem;display:block;margin-bottom:0.25rem;">Certificate Document / Photo *</label>
            <input id="modal_certificate_file" type="file" name="certificate" class="form-control" accept="image/jpeg,image/png,application/pdf" required style="width:100%;font-size:0.875rem;background:var(--bg-secondary);padding:0.5rem;">
            <small class="form-text" style="display:block;margin-top:0.25rem;font-size:0.75rem;">Accepted: JPG, PNG, or PDF up to 5MB.</small>
          </div>

          </div>
        </form>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" onclick="closeCredentialsModal()">Cancel</button>
          <button type="submit" form="credentialUploadForm" class="btn btn-primary" id="btnSubmitCredentialModal" data-loading-text="Submitting..." style="display:inline-flex;align-items:center;gap:6px;">
            <?= svgIcon('shield', 16) ?> Submit Trade Credential
          </button>
        </div>
      </div>

      <!-- Submissions Tab Panel -->
      <div id="tabPanelSubmissions" role="tabpanel" aria-labelledby="tabBtnSubmissions" hidden>
        <?php if (empty($allCertifications)): ?>
          <div style="text-align:center;padding:2rem 1rem;color:var(--text-muted);">
            <?= svgIcon('shield', 32) ?>
            <p style="margin:0.75rem 0 0.25rem 0;font-weight:600;color:var(--text-primary);">No Trade Credentials Submitted</p>
            <p class="form-text" style="margin:0;font-size:0.875rem;">Switch to the Submit Credential tab to upload your licenses or certifications.</p>
            <button type="button" class="btn btn-primary btn-sm" onclick="switchCredentialsTab('upload')" style="margin-top:1rem;">
              Submit Your First Credential
            </button>
          </div>
        <?php else: ?>
          <div style="display:flex;flex-direction:column;gap:0.75rem;">
            <?php foreach ($allCertifications as $cert): ?>
              <div class="credential-item-card">
                <div class="credential-item-header">
                  <div>
                    <h4 style="margin:0 0 0.2rem 0;font-size:1rem;font-weight:600;color:var(--text-primary);">
                      <?= e($cert['cert_name']) ?>
                    </h4>
                    <span style="font-size:0.75rem;color:var(--color-primary);font-weight:600;">
                      <?= e($cert['category_name'] ?? 'General / Unlinked') ?>
                    </span>
                  </div>
                  <div>
                    <?= submissionBadge($cert['status']) ?>
                  </div>
                </div>

                <div class="credential-item-meta">
                  <div>
                    <span style="display:block;color:var(--text-muted);font-size:0.75rem;text-transform:uppercase;">Credential Type</span>
                    <strong><?= e(ucwords(str_replace('_', ' ', $cert['credential_type'] ?? 'Standard Certificate'))) ?></strong>
                  </div>
                  <?php if (!empty($cert['regulatory_scope'])): ?>
                  <div>
                    <span style="display:block;color:var(--text-muted);font-size:0.75rem;text-transform:uppercase;">Trade / Scope</span>
                    <span><?= e($cert['regulatory_scope']) ?></span>
                  </div>
                  <?php endif; ?>
                  <?php if (!empty($cert['certificate_number'])): ?>
                  <div>
                    <span style="display:block;color:var(--text-muted);font-size:0.75rem;text-transform:uppercase;">License / Cert #</span>
                    <span><?= e($cert['certificate_number']) ?></span>
                  </div>
                  <?php endif; ?>
                  <?php if (!empty($cert['issuing_body'])): ?>
                  <div>
                    <span style="display:block;color:var(--text-muted);font-size:0.75rem;text-transform:uppercase;">Issuing Body</span>
                    <span><?= e($cert['issuing_body']) ?></span>
                  </div>
                  <?php endif; ?>
                  <?php if (!empty($cert['expiry_date'])): ?>
                  <div>
                    <span style="display:block;color:var(--text-muted);font-size:0.75rem;text-transform:uppercase;">Expires</span>
                    <span><?= e($cert['expiry_date']) ?></span>
                  </div>
                  <?php endif; ?>
                </div>

                <?php if (!empty($cert['admin_notes'])): ?>
                <div style="background:var(--bg-primary);border:1px solid var(--border);border-radius:var(--radius-sm);padding:0.5rem 0.75rem;margin-bottom:0.5rem;font-size:0.75rem;">
                  <strong style="color:var(--text-primary);">Reviewer Notes:</strong> <?= e($cert['admin_notes']) ?>
                </div>
                <?php endif; ?>

                <div class="credential-item-actions">
                  <span style="font-size:0.75rem;color:var(--text-muted);">
                    Submitted: <?= !empty($cert['created_at']) ? date('M j, Y', strtotime($cert['created_at'])) : '—' ?>
                  </span>
                  <a href="<?= BASE_URL ?>/api/serve_document.php?type=certification&id=<?= (int)$cert['id'] ?>" target="_blank" rel="noopener" class="btn btn-secondary btn-sm" style="font-size:0.75rem;padding:3px 8px;display:inline-flex;align-items:center;gap:4px;">
                    <?= svgIcon('shield', 12) ?> View Document
                  </a>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<script>
let lastCredentialsTrigger = null;

function openCredentialsModal(categoryId = null) {
  window.location.href = '<?= e(BASE_URL) ?>/worker/profile.php?specific_services=1' + (categoryId !== null ? '&category=' + encodeURIComponent(categoryId) : '') + '#category-credentials';
}

function closeCredentialsModal() {
  const modal = document.getElementById('credentialsModal');
  if (!modal || modal.hasAttribute('hidden') || modal.classList.contains('is-closing')) return;
  if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
    modal.setAttribute('hidden', '');
    document.body.style.overflow = '';
    if (lastCredentialsTrigger && typeof lastCredentialsTrigger.focus === 'function') {
      lastCredentialsTrigger.focus();
    }
    return;
  }
  modal.classList.add('is-closing');
  setTimeout(() => {
    modal.setAttribute('hidden', '');
    modal.classList.remove('is-closing');
    document.body.style.overflow = '';
    if (lastCredentialsTrigger && typeof lastCredentialsTrigger.focus === 'function') {
      lastCredentialsTrigger.focus();
    }
  }, 160);
}

function switchCredentialsTab(tabName) {
  const tabBtnUpload = document.getElementById('tabBtnUpload');
  const tabBtnSubmissions = document.getElementById('tabBtnSubmissions');
  const tabPanelUpload = document.getElementById('tabPanelUpload');
  const tabPanelSubmissions = document.getElementById('tabPanelSubmissions');

  if (tabName === 'upload') {
    tabBtnUpload?.classList.add('active');
    tabBtnUpload?.setAttribute('aria-selected', 'true');
    tabBtnSubmissions?.classList.remove('active');
    tabBtnSubmissions?.setAttribute('aria-selected', 'false');
    tabPanelUpload?.removeAttribute('hidden');
    tabPanelSubmissions?.setAttribute('hidden', '');
  } else {
    tabBtnSubmissions?.classList.add('active');
    tabBtnSubmissions?.setAttribute('aria-selected', 'true');
    tabBtnUpload?.classList.remove('active');
    tabBtnUpload?.setAttribute('aria-selected', 'false');
    tabPanelSubmissions?.removeAttribute('hidden');
    tabPanelUpload?.setAttribute('hidden', '');
  }
}

// Backdrop dismissal
document.getElementById('credentialsModal')?.addEventListener('click', function(e) {
  if (e.target === this) {
    closeCredentialsModal();
  }
});

// Escape key listener & Tab key focus trapping
window.addEventListener('keydown', function(e) {
  const modal = document.getElementById('credentialsModal');
  if (!modal || modal.hasAttribute('hidden')) return;

  if (e.key === 'Escape') {
    e.preventDefault();
    closeCredentialsModal();
    return;
  }

  if (e.key === 'Tab') {
    const focusable = Array.from(modal.querySelectorAll('button, input, select, textarea, a[href]'))
      .filter(el => !el.disabled && el.tabIndex >= 0 && el.getClientRects().length && !el.closest('[hidden], [inert]'));
    if (focusable.length === 0) return;
    const first = focusable[0];
    const last = focusable[focusable.length - 1];

    if (e.shiftKey && document.activeElement === first) {
      e.preventDefault();
      last.focus();
    } else if (!e.shiftKey && document.activeElement === last) {
      e.preventDefault();
      first.focus();
    }
  }
});

// Auto-open on page load if query param or post error indicates it
document.addEventListener('DOMContentLoaded', function() {
  const urlParams = new URLSearchParams(window.location.search);
  const openModalParam = urlParams.get('modal');
  const tabParam = urlParams.get('tab');
  const autoOpenError = <?= (!empty($credentialError)) ? 'true' : 'false' ?>;

  if (openModalParam === 'credentials' || window.location.hash === '#trade-credentials' || autoOpenError) {
    openCredentialsModal();
    if (tabParam === 'submissions') {
      switchCredentialsTab('submissions');
    } else if (tabParam === 'upload' || autoOpenError) {
      switchCredentialsTab('upload');
    }
  }

  // Validate file size on client before delegated data-loading guard locks the button
  const form = document.getElementById('credentialUploadForm');
  if (form) {
    form.addEventListener('submit', function(e) {
      const fileInput = document.getElementById('modal_certificate_file');
      if (fileInput && fileInput.files && fileInput.files[0]) {
        const file = fileInput.files[0];
        if (file.size > 5 * 1024 * 1024) {
          e.preventDefault();
          alert('File size exceeds the 5MB limit. Please choose a smaller file.');
          return;
        }
      }
    });
  }
});
</script>
<script src="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.js"></script>
<script src="<?= BASE_URL ?>/assets/js/service_area.js"></script>
<script src="<?= BASE_URL ?>/assets/js/map_controller.js?v=<?= filemtime(__DIR__ . '/../assets/js/map_controller.js') ?>"></script>
<script src="<?= BASE_URL ?>/assets/js/pin_autofill.js?v=<?= filemtime(__DIR__ . '/../assets/js/pin_autofill.js') ?>"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const defaultLat = <?= !empty($wp['service_lat']) ? (float)$wp['service_lat'] : 10.6765 ?>;
    const defaultLng = <?= !empty($wp['service_lng']) ? (float)$wp['service_lng'] : 122.9509 ?>;
    const hasExistingPin = <?= (!empty($wp['service_lat']) && !empty($wp['service_lng'])) ? 'true' : 'false' ?>;

    const latInput = document.getElementById('service_lat');
    const lngInput = document.getElementById('service_lng');
    const statusText = document.getElementById('pinStatusText');
    const brgySelect = document.getElementById('barangayPreset');
    const btnUseLoc = document.getElementById('btnUseCurrentLoc');
    const btnClear = document.getElementById('btnClearPin');

    const map = L.map('serviceLocationMap').setView([defaultLat, defaultLng], hasExistingPin ? 14 : 12);
    document.getElementById('base-location')?.addEventListener('toggle', event => {
        if (event.target.open) requestAnimationFrame(() => map.invalidateSize());
    });
    if (window.FixItMap) window.FixItMap.attachTileLayer(map, 'serviceLocationMap', statusText);
    else L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        attribution: '&copy; OpenStreetMap contributors',
        maxZoom: 18
    }).addTo(map);

    window.addEventListener('resize', () => {
        if (map) map.invalidateSize();
    }, { passive: true });
    setTimeout(() => {
        if (map) map.invalidateSize();
    }, 200);

    const boundary = <?= json_encode(getBacolodBoundaryPolygon()) ?>;
    L.polygon(boundary, {color:'#6366F1',weight:2,fillOpacity:0.04}).addTo(map).bindTooltip('Bacolod City administrative boundary · © OpenStreetMap contributors');
    let marker = null;
    const workerPinAutofill = window.FixItPinAutofill?.create({
        barangaySelect: brgySelect,
        addressInput: document.getElementById('address'),
        barangayCoordinates: <?= json_encode(getBacolodBarangayCoordinates()) ?>,
        statusEl: statusText,
        onFilled: ({ barangay, street }) => {
            const place = [street, barangay, 'Bacolod City'].filter(Boolean).join(', ');
            if (place && latInput.value && lngInput.value) {
                statusText.textContent = `Pinned at: ${place} (${Number(latInput.value).toFixed(4)}, ${Number(lngInput.value).toFixed(4)})`;
                statusText.className = 'pin-status-pill is-confirmed';
            }
        }
    }) || null;

    let pinVersion = 0;
    document.getElementById('address')?.addEventListener('input', () => { pinVersion++; });
    function updatePin(lat, lng, shouldAutofill = false) {
        pinVersion++;
        if (!window.FixItServiceArea.contains(lat, lng, boundary)) {
            workerPinAutofill?.cancel();
            statusText.textContent = 'Choose a base service location inside Bacolod City.';
            statusText.className = 'pin-status-pill is-warning';
            if (marker && latInput.value && lngInput.value) marker.setLatLng([Number(latInput.value), Number(lngInput.value)]);
            return;
        }
        lat = parseFloat(lat.toFixed(6));
        lng = parseFloat(lng.toFixed(6));
        latInput.value = lat;
        lngInput.value = lng;
        statusText.textContent = `Pinned at: Lat ${lat.toFixed(4)}, Lng ${lng.toFixed(4)} (Bacolod City)`;
        statusText.className = 'pin-status-pill is-confirmed';

        if (!marker) {
            const pinIcon = window.FixItMap?.pinIcon?.('#EA580C');
            marker = L.marker([lat, lng], pinIcon ? { draggable: true, icon: pinIcon } : { draggable: true }).addTo(map);
            marker.on('dragend', function(e) {
                const pos = e.target.getLatLng();
                updatePin(pos.lat, pos.lng, true);
            });
        } else {
            marker.setLatLng([lat, lng]);
        }
        if (shouldAutofill) workerPinAutofill?.lookup(lat, lng);
    }

    if (hasExistingPin) {
        updatePin(defaultLat, defaultLng, false);
    }

    map.on('click', function(e) {
        updatePin(e.latlng.lat, e.latlng.lng, true);
    });

    brgySelect.addEventListener('change', function() {
        const opt = this.options[this.selectedIndex];
        if (!opt || !opt.dataset.lat) return;
        const bLat = parseFloat(opt.dataset.lat);
        const bLng = parseFloat(opt.dataset.lng);
        map.setView([bLat, bLng], 14);
        updatePin(bLat, bLng, true);
    });

    btnClear.addEventListener('click', function() {
        workerPinAutofill?.cancel();
        if (marker) {
            map.removeLayer(marker);
            marker = null;
        }
        latInput.value = '';
        lngInput.value = '';
        pinVersion++;
        brgySelect.value = '';
        window.FixItPinAutofill?.syncSelectDisplay(brgySelect);
        document.getElementById('address').value = '';
        statusText.textContent = 'Pin cleared. Click on the map or select a Barangay.';
        statusText.className = 'pin-status-pill is-warning';
    });

    btnUseLoc.addEventListener('click', function() {
        if (!navigator.geolocation) {
            if (typeof SwalToast !== 'undefined') {
                SwalToast.fire({ icon: 'warning', title: 'Geolocation is not supported by your browser.' });
            } else {
                alert('Geolocation is not supported by your browser.');
            }
            return;
        }
        const requestedVersion = pinVersion;
        btnUseLoc.disabled = true;
        btnUseLoc.textContent = 'Locating...';

        navigator.geolocation.getCurrentPosition(
            function(pos) {
                btnUseLoc.disabled = false;
                btnUseLoc.innerHTML = '<svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><circle cx="12" cy="12" r="8"/><line x1="12" y1="2" x2="12" y2="4"/><line x1="12" y1="20" x2="12" y2="22"/><line x1="2" y1="12" x2="4" y2="12"/><line x1="20" y1="12" x2="22" y2="12"/></svg> Use Current Location';
                if (requestedVersion !== pinVersion) return;
                const lat = pos.coords.latitude;
                const lng = pos.coords.longitude;
                updatePin(lat, lng, true);
                if (window.FixItServiceArea.contains(lat, lng, boundary)) map.setView([lat, lng], 15);
            },
            function(err) {
                btnUseLoc.disabled = false;
                btnUseLoc.innerHTML = '<svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><circle cx="12" cy="12" r="8"/><line x1="12" y1="2" x2="12" y2="4"/><line x1="12" y1="20" x2="12" y2="22"/><line x1="2" y1="12" x2="4" y2="12"/><line x1="20" y1="12" x2="22" y2="12"/></svg> Use Current Location';
                if (typeof SwalToast !== 'undefined') {
                    SwalToast.fire({ icon: 'info', title: 'Could not retrieve your location. Please select your Barangay or click on the map.' });
                } else {
                    alert('Could not retrieve your location. Please select your Barangay from the dropdown or click on the map.');
                }
            },
            { enableHighAccuracy: true, timeout: 8000 }
        );
    });
});
</script>
<?php if ($identitySchemaReady && (!$pendingIdentity || $canReplaceIdentity) && (int)$user['is_verified'] !== 1): ?>
<script src="<?= BASE_URL ?>/assets/js/identity_capture.js?v=<?= filemtime(__DIR__ . '/../assets/js/identity_capture.js') ?>"></script>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
