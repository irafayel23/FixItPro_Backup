<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/account_deletion.php';
require_once __DIR__ . '/../includes/customer_profile.php';
requireLogin(ROLE_CUSTOMER);
require_once __DIR__.'/../includes/customer_declarations.php';
if(($_POST['action']??'')==='customer_declarations'){verifyCsrf();try{$declarationPdo=getDB();$customerId=(int)getCurrentUser()['id'];saveCustomerDeclarations($declarationPdo,$customerId,$_POST);if(loadCustomerDeclarations($declarationPdo,$customerId)===null)throw new DomainException('Your declarations could not be verified after saving. Please try again.');flash('success','Your declarations have been recorded.');}catch(DomainException $e){flash('error',$e->getMessage());}redirect('/customer/profile.php#customer-declarations');}
$user = getCurrentUser();
$pdo  = getDB();
$customerDeclarations = customerDeclarationsReady($pdo) ? loadCustomerDeclarations($pdo, (int)$user['id']) : null;
$declarationsRecorded = $customerDeclarations !== null;
$profileAddress = loadCustomerProfileAddress($pdo, (int)$user['id']);
$profileStorageReady = !empty($profileAddress['storage_ready']);
$profileComplete = !empty($profileAddress['complete']);
$profileStepsComplete = $profileStorageReady ? array_sum([
    trim((string)($profileAddress['name'] ?? '')) !== '' && trim((string)($profileAddress['email'] ?? '')) !== '' && trim((string)($profileAddress['phone'] ?? '')) !== '',
    trim((string)($profileAddress['address'] ?? '')) !== '',
    in_array((string)($profileAddress['default_barangay'] ?? ''), customerProfileBarangays(), true),
    serviceCoordinatesValid($profileAddress['default_lat'] ?? null, $profileAddress['default_lng'] ?? null)
        && isWithinBacolodBoundary($profileAddress['default_lat'], $profileAddress['default_lng']),
]) : 0;
$profileSetupRequired = !empty($_SESSION['customer_profile_setup_pending']) || (($_GET['setup'] ?? '') === '1');

$error = ''; $success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'request_account_deletion') {
    verifyCsrf();
    try {
        $requestId = submitAccountDeletionRequest($pdo, (int)$user['id']);
        flash('success', 'Your account deletion request #' . $requestId . ' was sent to the administrator for review.');
    } catch (Throwable $exception) {
        error_log('Account deletion request failed: ' . $exception->getMessage());
        flash('error', 'We could not submit your request. Please try again or contact support.');
    }
    redirect('/customer/profile.php');
}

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

// Stats
$stmt = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE customer_id=? AND status='completed'");
$stmt->execute([$user['id']]);
$totalCompleted = $stmt->fetchColumn();


function isValidFullName($name) {
    $trimmed = trim((string)$name);
    if ($trimmed === '') return false;
    if (preg_match('/\s+/', $trimmed) === 0) return false;
    return preg_match('/^[A-Za-zÀ-ÖØ-öø-ÿ\'’.-]+(?:\s+[A-Za-zÀ-ÖØ-öø-ÿ\'’.-]+)+$/u', $trimmed) === 1;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $profileFieldsValid = true;
    foreach (['name', 'phone', 'address', 'default_house', 'address_confirmed', 'current_password', 'new_password', 'confirm_password'] as $field) {
        if (isset($_POST[$field]) && !is_string($_POST[$field])) {
            $profileFieldsValid = false;
            break;
        }
    }
    $name    = is_string($_POST['name'] ?? null) ? trim($_POST['name']) : '';
    $phone   = is_string($_POST['phone'] ?? null) ? trim($_POST['phone']) : '';
    $address = is_string($_POST['address'] ?? null) ? trim($_POST['address']) : '';
    $submittedHouse = is_string($_POST['default_house'] ?? null) ? trim($_POST['default_house']) : '';
    $oldAddressParts = customerProfileAddressParts($profileAddress);
    $addressWasEdited = $profileStorageReady && (
        $address !== trim((string)($profileAddress['address'] ?? ''))
        || $submittedHouse !== $oldAddressParts['house']
        || trim((string)($_POST['default_barangay'] ?? '')) !== (string)($profileAddress['default_barangay'] ?? '')
        || (float)($_POST['default_lat'] ?? 0) !== (float)($profileAddress['default_lat'] ?? 0)
        || (float)($_POST['default_lng'] ?? 0) !== (float)($profileAddress['default_lng'] ?? 0)
    );

    $addressError = $profileStorageReady ? customerProfileAddressInputError($_POST) : null;
    if (!$profileFieldsValid) {
        $error = 'The submitted profile contains an invalid field. Review it and try again.';
    } elseif (!isValidFullName($name)) {
        $error = 'Please enter your full name (first and last name).';
    } elseif ($profileStorageReady && $phone === '') {
        $error = 'Enter the phone number workers should use for appointment updates.';
    } elseif ($profileStorageReady && $addressError !== null) {
        $error = $addressError;
    } else {
        if ($profileStorageReady) {
            $stmt = $pdo->prepare("UPDATE users SET name=?, phone=?, address=?, default_barangay=?, default_landmark=?, default_lat=?, default_lng=? WHERE id=? AND role='customer'");
            $stmt->execute([
                $name, $phone, trim($address), trim((string)($_POST['default_barangay'] ?? '')),
                $addressWasEdited ? 'unit:' . $submittedHouse : ($profileAddress['default_landmark'] ?? null),
                (string)$_POST['default_lat'], (string)$_POST['default_lng'], (int)$user['id'],
            ]);
        } else {
            $pdo->prepare("UPDATE users SET name=?, phone=?, address=? WHERE id=? AND role='customer'")
                ->execute([$name, $phone, $address, $user['id']]);
        }
        
        // Handle password update if provided
        $currentPassword = $_POST['current_password'] ?? '';
        $newPassword = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';
        
        if ($newPassword !== '') {
            if (!$currentPassword) {
                $error = 'Please enter your current password to set a new one.';
            } elseif ($newPassword !== $confirmPassword) {
                $error = 'New passwords do not match.';
            } elseif (($pwdErr = newPasswordError($newPassword)) !== null) {
                $error = $pwdErr;
            } else {
                $stmt = $pdo->prepare('SELECT password FROM users WHERE id=?');
                $stmt->execute([$user['id']]);
                $dbPass = $stmt->fetchColumn();
                
                if (!password_verify($currentPassword, $dbPass)) {
                    $error = 'Current password is incorrect.';
                } else {
                    $hash = password_hash($newPassword, PASSWORD_DEFAULT);
                    $pdo->prepare('UPDATE users SET password=? WHERE id=?')->execute([$hash, $user['id']]);
                    $success = 'Profile and password updated successfully.';
                }
            }
        }
        
        if (!$error && !$success) {
            $success = 'Profile updated successfully.';
        }
        
        // Refresh session data
        $_SESSION['user_name'] = $name;
        $user = getCurrentUser();
        $profileAddress = loadCustomerProfileAddress($pdo, (int)$user['id']);
        $profileStorageReady = !empty($profileAddress['storage_ready']);
        $profileComplete = !empty($profileAddress['complete']);
        if (!$error && !empty($_SESSION['customer_profile_setup_pending']) && $profileComplete) {
            unset($_SESSION['customer_profile_setup_pending']);
            flash('success', 'Your customer profile is complete. You can now book a service.');
            redirectToDashboard();
        }
    }
}

$pageTitle = 'My Profile';
$extraHead = ($profileStorageReady ? '<link rel="stylesheet" href="' . e(BASE_URL) . '/assets/vendor/leaflet/leaflet.css">' : '')
    . '<link rel="stylesheet" href="' . e(BASE_URL) . '/assets/css/customer_phase2b.css?v=' . filemtime(__DIR__ . '/../assets/css/customer_phase2b.css') . '">';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header profile-page-header">
  <div>
    <h1>My Profile</h1>
    <p>Manage your personal information, address, and login credentials.</p>
  </div>
</div>


<?php if ($profileStorageReady && !$profileComplete): ?>
<div class="alert alert-warning" role="status">
  <div style="font-weight:700;margin-bottom:0.25rem;">Complete your profile before booking</div>
  <div style="font-size:0.875rem;">Add a Bacolod City address and confirm its map pin below. Your existing account and booking history are unchanged.</div>
  <div class="customer-setup-progress-wrap">
    <label for="customerProfileProgress" style="font-size:0.75rem;font-weight:600;color:var(--text-secondary);display:block;margin-bottom:0.25rem;">
      Profile setup progress: <?= (int)$profileStepsComplete ?> of 4 required steps
    </label>
    <progress id="customerProfileProgress" max="4" value="<?= (int)$profileStepsComplete ?>"><?= (int)$profileStepsComplete ?> of 4</progress>
  </div>
</div>
<?php elseif (!$profileStorageReady): ?>
<div class="alert alert-danger" role="alert">
  Customer address setup cannot be verified because the required address columns are unavailable. New booking requests are disabled until the approved database update is installed; your existing account and bookings are unchanged.
</div>
<?php endif; ?>
<?php if (!customerDeclarationsReady($pdo)): ?>
<div class="alert alert-danger" role="alert">
  Customer declarations cannot be verified because the declarations table is unavailable. New booking requests are disabled until the approved database update is installed.
</div>
<?php endif; ?>

<?php if ($error): ?><div class="alert alert-danger" role="alert" aria-live="polite"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>

<div class="profile-layout-grid profile-page-layout">
  <!-- Profile Summary Card -->
  <div>
    <div class="customer-profile-card">
      <div class="customer-avatar-box">
        <?= strtoupper(substr($user['name'],0,1)) ?>
      </div>
      <h2 style="margin:0 0 0.25rem;font-size:1.25rem;font-weight:700;color:var(--text-primary);"><?= e($user['name']) ?></h2>
      <p class="profile-summary-email"><?= e($user['email']) ?></p>
      <div>
        <span class="badge badge-neutral" style="padding:4px 10px;font-weight:600;font-size:0.75rem;">Customer Account</span>
      </div>

      <div class="profile-stat-box">
        <span style="color:var(--color-primary);display:inline-flex;"><?= svgIcon('clipboard', 20) ?></span>
        <div style="text-align:left;">
          <div style="font-size:1.25rem;font-weight:700;line-height:1.2;color:var(--text-primary);font-variant-numeric:tabular-nums;"><?= (int)$totalCompleted ?></div>
          <div style="font-size:0.75rem;color:var(--text-muted);text-transform:uppercase;letter-spacing:0.04em;">Completed Bookings</div>
        </div>
      </div>

      <div class="profile-summary-note">
        Verified resident account for service bookings in Bacolod City.
      </div>
    </div>
  </div>

  <nav class="customer-account-tabs" aria-label="Account sections">
    <a class="is-active" href="#personal-address" aria-current="location">Personal &amp; Address</a>
    <?php if (customerDeclarationsReady($pdo)): ?><a href="#customer-declarations">Declarations</a><?php endif; ?>
    <a href="#account-password">Password &amp; Security</a>
    <a href="#account-deletion">Account Deletion</a>
  </nav>

  <!-- Edit Profile Form -->
  <div class="card profile-editor" id="personal-address">
    <div class="profile-editor-heading">
      <h2 style="margin:0 0 0.25rem;font-size:1.25rem;font-weight:700;color:var(--text-primary);">Personal Information</h2>
      <p style="margin:0;font-size:0.875rem;color:var(--text-muted);">Keep your contact details up to date so service providers can reach you.</p>
    </div>

    <form class="profile-form" method="POST" data-loading>
      <input type="hidden" name="csrf_token" value="<?= csrf() ?>">

      <div class="form-group">
        <label for="name" style="font-size:0.875rem;font-weight:600;">Full Name *</label>
        <input id="name" type="text" name="name" class="form-control" value="<?= e($user['name'] ?? '') ?>" required>
      </div>

      <div class="form-row">
        <div class="form-group">
          <label for="email_display" style="font-size:0.875rem;font-weight:600;">Email Address</label>
          <input id="email_display" type="email" class="form-control" value="<?= e($user['email'] ?? '') ?>" disabled style="opacity:0.75;cursor:not-allowed;">
          <small class="form-text" style="font-size:0.75rem;">Verified sign-in email (cannot be modified).</small>
        </div>
        <div class="form-group">
          <label for="phone" style="font-size:0.875rem;font-weight:600;">Phone Number *</label>
          <div class="input-with-icon-wrap">
            <span class="input-icon-prefix" aria-hidden="true"><?= svgIcon('phone', 18) ?></span>
            <input id="phone" type="tel" name="phone" class="form-control input-with-icon" value="<?= e($user['phone'] ?? '') ?>" placeholder="0917 123 4567" required>
          </div>
        </div>
      </div>

      <?php if ($profileStorageReady): ?>
      <fieldset class="form-group profile-address-section" style="border:0;padding:0;margin:1.25rem 0 1rem;">
        <div style="margin-bottom:0.75rem;">
          <legend style="font-size:1rem;font-weight:700;color:var(--text-primary);margin:0 0 0.25rem;display:flex;align-items:center;gap:6px;">
            <?= svgIcon('pin', 16) ?> Default Service Address · Bacolod City
          </legend>
          <p class="form-text" style="font-size:0.75rem;margin:0;">Confirmed home location where workers will provide service. Must be inside the Bacolod City boundary.</p>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label for="default_house" style="font-size:0.875rem;font-weight:600;">House No. / Block / Lot / Unit (optional)</label>
            <input id="default_house" name="default_house" class="form-control" maxlength="250" value="<?= e(customerProfileAddressParts($profileAddress)['house']) ?>" placeholder="e.g. Block 2 Lot 5">
          </div>
          <div class="form-group">
            <label for="address" style="font-size:0.875rem;font-weight:600;">Street / Purok / Sitio / Subdivision *</label>
            <input id="address" name="address" class="form-control" maxlength="500" required value="<?= e($profileAddress['address'] ?? '') ?>" placeholder="e.g. Lacson Street or Purok San Jose">
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label for="default_barangay" style="font-size:0.875rem;font-weight:600;">Barangay *</label>
            <select id="default_barangay" name="default_barangay" class="form-control" required>
              <option value="">Choose a Bacolod barangay</option>
              <?php foreach (customerProfileBarangays() as $barangay): ?>
              <option value="<?= e($barangay) ?>" <?= (($profileAddress['default_barangay'] ?? '') === $barangay) ? 'selected' : '' ?>><?= e($barangay) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div style="margin:0.75rem 0 0.35rem;">
          <button type="button" class="btn btn-ghost btn-sm" id="customerUseLocation" style="min-height:44px"><?= svgIcon('pin', 16) ?> Use current location</button>
          <p class="form-text" style="font-size:0.75rem;margin:0 0 0.5rem;">Click or drag the map within the Bacolod City boundary to confirm the exact location pin.</p>
        </div>
        <div id="customerProfileMap" role="region" aria-label="Map to confirm your default service address" style="height:360px;min-height:300px;border:1px solid var(--border);border-radius:var(--radius-md);overflow:hidden;"></div>
        <p id="customerProfileMapTileNotice" class="form-text" style="margin:.5rem 0 0;" aria-live="polite"></p>
        <div style="margin-top:0.75rem;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:0.5rem;">
          <p id="customerProfilePinStatus" role="status" aria-live="polite" class="pin-status-pill <?= customerProfileAddressIsComplete($profileAddress) ? 'is-confirmed' : 'is-warning' ?>" style="margin:0;">
            <?= customerProfileAddressIsComplete($profileAddress) ? 'Saved location pin. Click the map to change it.' : 'A map pin is required. Click the map to place it.' ?>
          </p>
          <?php if ($profileSetupRequired): ?><a class="btn btn-ghost btn-sm" href="<?= BASE_URL ?>/customer/dashboard.php">Cancel setup</a><?php endif; ?>
        </div>
        <input type="hidden" id="default_lat" name="default_lat" value="<?= e($profileAddress['default_lat'] ?? '') ?>">
        <input type="hidden" id="default_lng" name="default_lng" value="<?= e($profileAddress['default_lng'] ?? '') ?>">
        <p id="customerProfileGeocodeStatus" role="status" aria-live="polite" class="form-text">For privacy, address text and your pin are never sent to public geocoders. Select a barangay to use its approximate local reference point, then adjust the pin to your exact destination. House and street text will not move the pin.</p>
        <label style="display:flex;gap:.5rem;align-items:flex-start;margin-top:.75rem;">
          <input type="checkbox" id="address_confirmed" name="address_confirmed" value="1" <?= (customerProfileAddressIsComplete($profileAddress) || ($_POST['address_confirmed'] ?? '') === '1') ? 'checked' : '' ?> required>
          <span>I confirm this address and pin show the actual service destination.</span>
        </label>
      </fieldset>
      <?php else: ?>
      <div class="form-group">
        <label for="address" style="font-size:0.875rem;font-weight:600;">Default Service Address / Location</label>
        <textarea id="address" name="address" class="form-control" rows="3" placeholder="e.g. Rizal St, Villamonte, Bacolod City"><?= e($user['address'] ?? '') ?></textarea>
        <small class="form-text" style="font-size:0.75rem;">The structured address and map-pin setup becomes available after the required additive database update.</small>
      </div>
      <?php endif; ?>

      <div class="profile-form-section" id="account-password" style="margin-top:1.5rem;padding-top:1.25rem;border-top:1px solid var(--border);">
        <h3 style="margin:0 0 0.25rem;font-size:1.25rem;font-weight:700;color:var(--text-primary);">Change Password</h3>
        <p style="margin:0 0 0.75rem;font-size:0.875rem;color:var(--text-muted);">Leave these fields blank if you do not want to change your password.</p>
      </div>
      
      <div class="form-group">
        <label for="current_password" style="font-size:0.875rem;font-weight:600;">Current Password</label>
        <input id="current_password" type="password" name="current_password" class="form-control" placeholder="Enter current password" autocomplete="current-password">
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

      <div class="form-actions-bar is-sticky-mobile">
        <button type="submit" class="btn btn-primary profile-save" style="display:inline-flex;align-items:center;gap:6px;">
          <?= svgIcon('checkmark', 16) ?> Save Changes
        </button>
      </div>
    </form>
  </div>
</div>

<?php if(customerDeclarationsReady($pdo)): ?>
<section class="card customer-declarations-panel" id="customer-declarations" aria-labelledby="customer-declarations-title">
  <h2 id="customer-declarations-title">Customer declarations</h2>
  <p>Email verification confirms access to your email. Your mobile number has not been verified. No government ID is required for ordinary customer registration.</p>
  <form method="post">
    <?php if ($declarationsRecorded): ?>
      <p class="alert alert-success" role="status"><span class="badge badge-success">Recorded</span> <?= e(date('M j, Y g:i A', strtotime((string)$customerDeclarations['declared_at']))) ?></p>
    <?php else: ?>
      <input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="customer_declarations">
    <?php endif; ?>
    <fieldset <?= $declarationsRecorded ? 'disabled' : '' ?> style="border:0;padding:0;margin:0;">
      <label><input type="checkbox" name="adult_declared" value="1" <?= $declarationsRecorded ? 'checked' : 'required' ?>> I declare that I am at least 18 years old.</label>
      <label><input type="checkbox" name="terms_accepted" value="1" <?= $declarationsRecorded ? 'checked' : 'required' ?>> I accept the <a href="<?= e(BASE_URL) ?>/terms.php">platform terms</a>.</label>
      <label><input type="checkbox" name="safety_accepted" value="1" <?= $declarationsRecorded ? 'checked' : 'required' ?>> I accept responsibility for accurate information, safe access and reporting safety concerns.</label>
    </fieldset>
    <?php if (!$declarationsRecorded): ?><button class="btn btn-primary">Record declarations</button><?php endif; ?>
  </form>
</section>
<?php endif ?>

<div class="profile-danger-box" id="account-deletion">
  <div style="display:flex;align-items:center;gap:8px;margin-bottom:0.35rem;">
    <span style="color:var(--color-danger);display:inline-flex;"><?= svgIcon('alert', 20) ?></span>
    <h3 style="margin:0;font-size:1.25rem;font-weight:700;color:var(--text-primary);">Account Deletion</h3>
  </div>
  <p style="margin:0 0 1rem;color:var(--text-secondary);font-size:0.875rem;line-height:1.5;">
    Request that an administrator review deletion of your account and personal records. This action requires administrative review and does not delete active records immediately.
  </p>
  <?php if ($pendingDeletionRequest): ?>
    <div class="alert alert-info" style="display:flex;align-items:center;gap:8px;margin:0;">
      <?= svgIcon('info', 18) ?>
      <span>Request <strong>#<?= (int)$pendingDeletionRequest['id'] ?></strong> submitted on <?= date('M d, Y', strtotime($pendingDeletionRequest['requested_at'])) ?> is pending administrator review.</span>
    </div>
  <?php else: ?>
    <form method="POST" data-confirm="Send an account deletion request to the administrator? Your account will not be deleted immediately.">
      <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
      <input type="hidden" name="action" value="request_account_deletion">
      <button type="submit" class="btn btn-ghost" style="color:var(--color-danger);border:1px solid rgba(239,68,68,0.3);display:inline-flex;align-items:center;gap:6px;">
        <?= svgIcon('trash', 15) ?> Request Account Deletion
      </button>
    </form>
  <?php endif; ?>
</div>

<?php if ($profileStorageReady): ?>
<script type="application/x-fixitpro-shell-dependency" src="<?= e(BASE_URL) ?>/assets/vendor/leaflet/leaflet.js"></script>
<script type="application/x-fixitpro-shell-dependency" src="<?= e(BASE_URL) ?>/assets/js/service_area.js"></script>
<script type="application/x-fixitpro-shell-dependency" src="<?= e(BASE_URL) ?>/assets/js/map_controller.js?v=<?= filemtime(__DIR__ . '/../assets/js/map_controller.js') ?>"></script>
<script type="application/x-fixitpro-shell-dependency" src="<?= e(BASE_URL) ?>/assets/js/profile_address_lookup.js?v=<?= filemtime(__DIR__ . '/../assets/js/profile_address_lookup.js') ?>"></script>
<script type="application/x-fixitpro-shell-dependency" src="<?= e(BASE_URL) ?>/assets/js/pin_autofill.js?v=<?= filemtime(__DIR__ . '/../assets/js/pin_autofill.js') ?>"></script>
<script type="application/x-fixitpro-shell-page">
(function () {
  let map = null;
  let addressLookup = null;
  let pinVersion = 0;
  window.FixItShellPage = {
    unmount() {
      addressLookup?.destroy();
      map?.remove();
      map = null;
      addressLookup = null;
    }
  };
  const mapElement = document.getElementById('customerProfileMap');
  const status = document.getElementById('customerProfilePinStatus');
  const latInput = document.getElementById('default_lat');
  const lngInput = document.getElementById('default_lng');
  const geocodeStatus = document.getElementById('customerProfileGeocodeStatus');
  const tileNotice = document.getElementById('customerProfileMapTileNotice');
  const confirmation = document.getElementById('address_confirmed');
  if (!mapElement || !status || !latInput || !lngInput) return;
  if (typeof L === 'undefined' || !window.FixItServiceArea) {
    status.textContent = 'The map could not load. Your address cannot be saved until you can confirm its pin.';
    return;
  }

  const polygon = <?= json_encode(getBacolodBoundaryPolygon(), JSON_UNESCAPED_SLASHES) ?>;
  const land = <?= json_encode(getBacolodLandDisplay(), JSON_UNESCAPED_SLASHES) ?>;
  const barangayCoordinates = <?= json_encode(getBacolodBarangayCoordinates(), JSON_UNESCAPED_SLASHES) ?>;
  const hasPrivateGeocoder = <?= json_encode(is_string(PRIVATE_REVERSE_GEOCODER_URL) && trim(PRIVATE_REVERSE_GEOCODER_URL) !== '') ?>;
  addressLookup = hasPrivateGeocoder ? (window.FixItProfileAddressLookup?.create({
    endpoint: <?= json_encode(BASE_URL . '/api/reverse_geocode.php', JSON_UNESCAPED_SLASHES) ?>,
    csrfToken: document.querySelector('.profile-form input[name="csrf_token"]')?.value || '',
    houseInput: document.getElementById('default_house'),
    streetInput: document.getElementById('address'),
    barangaySelect: document.getElementById('default_barangay'),
    status: geocodeStatus
  }) || null) : null;
  addressLookup ??= window.FixItPinAutofill?.create({
    barangaySelect: document.getElementById('default_barangay'),
    streetInput: document.getElementById('address'),
    houseInput: document.getElementById('default_house'),
    barangayCoordinates,
    statusEl: geocodeStatus
  }) || null;
  const initialLat = Number(latInput.value);
  const initialLng = Number(lngInput.value);
  const hasInitialPin = Number.isFinite(initialLat) && Number.isFinite(initialLng)
      && window.FixItServiceArea.contains(initialLat, initialLng, polygon);
  map = L.map(mapElement).setView(hasInitialPin ? [initialLat, initialLng] : [10.6680, 122.9980], hasInitialPin ? 15 : 12);
  if (window.FixItMap) window.FixItMap.attachTileLayer(map, mapElement.id, tileNotice);
  else L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    attribution: '&copy; OpenStreetMap contributors', maxZoom: 19
  }).addTo(map);
  const boundary = window.FixItServiceArea.addLandOverlay(map, land);
  if (!hasInitialPin && boundary) map.fitBounds(boundary.getBounds(), {padding: [12, 12]});
  let marker = null;
  function checkAddressPin(customGeocodeText = '') {
    if (geocodeStatus) {
      geocodeStatus.dataset.state = customGeocodeText ? 'success' : 'idle';
      geocodeStatus.textContent = customGeocodeText || 'Check that this pin marks the exact destination, then confirm it yourself. Your pin is not sent to a public lookup service.';
    }
    confirmation.disabled = false;
  }

  function setPin(lat, lng, preserveConfirmation = false, skipReverseLookup = false, customGeocodeText = '') {
    pinVersion++;
    latInput.value = lat.toFixed(8);
    lngInput.value = lng.toFixed(8);
    if (marker) marker.setLatLng([lat, lng]);
    else {
      const pinIcon = window.FixItMap?.pinIcon?.('#EA580C');
      marker = L.marker([lat, lng], pinIcon ? {draggable: true, icon: pinIcon} : {draggable: true}).addTo(map);
    }
    marker.off('dragend', onMarkerDrag);
    marker.on('dragend', onMarkerDrag);
    status.className = 'pin-status-pill is-confirmed';
    status.textContent = preserveConfirmation
      ? 'Saved pin inside Bacolod City. Click the map to adjust it.'
      : 'Pin placed within Bacolod City. Confirm the exact destination below.';
    if (!preserveConfirmation) confirmation.checked = false;
    confirmation.disabled = false;
    checkAddressPin(customGeocodeText);
    if (!preserveConfirmation && !skipReverseLookup) addressLookup?.lookup(lat, lng);
  }

  const onMarkerDrag = () => {
    const point = marker.getLatLng();
    if (!window.FixItServiceArea.contains(point.lat, point.lng, polygon)) {
      addressLookup?.cancel();
      marker.setLatLng([Number(latInput.value), Number(lngInput.value)]);
      status.textContent = 'That pin is outside Bacolod City. Choose a location inside the boundary.';
      if (geocodeStatus) {
        geocodeStatus.dataset.state = 'error';
        geocodeStatus.textContent = 'That drag left Bacolod City, so the previous pin was restored. The outside pin was not looked up.';
      }
      return;
    }
    setPin(point.lat, point.lng);
  };

  if (hasInitialPin) setPin(initialLat, initialLng, true, true);

  document.getElementById('customerUseLocation')?.addEventListener('click', event => {
    const version = pinVersion;
    const report = message => {
      status.className = 'pin-status-pill is-warning';
      status.textContent = message;
    };
    window.FixItPinAutofill.locate(event.currentTarget, () => map && version === pinVersion,
      (lat, lng, accuracy) => {
        if (!window.FixItServiceArea.contains(lat, lng, polygon)) {
          report('Location appears outside Bacolod City. Tap the map to select a service address in the city.');
          return;
        }
        map.setView([lat, lng], accuracy > 200 ? 14 : 17);
        setPin(lat, lng);
      }, report);
  });

  const onAddressTextEdit = () => {
    pinVersion++;
    addressLookup?.cancel();
    confirmation.checked = false;
    confirmation.disabled = false;
    status.className = 'pin-status-pill is-warning';
    status.textContent = 'Address details changed. The current pin was kept; review it and confirm the exact destination again.';
    if (geocodeStatus) {
      geocodeStatus.dataset.state = 'idle';
      geocodeStatus.textContent = 'House and street edits do not move the pin. Adjust it on the map if needed, then confirm the address.';
    }
  };
  ['default_house', 'address'].forEach(id => {
    document.getElementById(id)?.addEventListener('input', onAddressTextEdit);
  });

  const barangaySelect = document.getElementById('default_barangay');
  barangaySelect?.addEventListener('change', () => {
    pinVersion++;
    addressLookup?.cancel();
    confirmation.checked = false;
    confirmation.disabled = false;
    const barangay = barangaySelect.value;
    if (!barangay) {
      status.className = 'pin-status-pill is-warning';
      status.textContent = 'Choose a Bacolod barangay. The existing map pin is unchanged.';
      if (geocodeStatus) {
        geocodeStatus.dataset.state = 'idle';
        geocodeStatus.textContent = 'Select a barangay to center the map on its local reference point.';
      }
      return;
    }

    const center = barangayCoordinates[barangay];
    if (!Array.isArray(center) || center.length !== 2 || !center.every(Number.isFinite)
        || !window.FixItServiceArea.contains(center[0], center[1], polygon)) {
      status.className = 'pin-status-pill is-warning';
      status.textContent = 'No valid local map reference point is available for this barangay. The existing pin is unchanged.';
      if (geocodeStatus) {
        geocodeStatus.dataset.state = 'error';
        geocodeStatus.textContent = 'Could not safely center on this barangay. Place the pin manually inside Bacolod City.';
      }
      return;
    }

    map.setView(center, 15);
    setPin(center[0], center[1], false, true,
      `Map moved to ${barangay}'s approximate local reference point. Adjust the pin to the exact service destination and confirm it; your house and street text were not changed.`);
  });

  map.on('click', event => {
    addressLookup?.cancel();
    const {lat, lng} = event.latlng;
    if (!window.FixItServiceArea.contains(lat, lng, polygon)) {
      latInput.value = '';
      lngInput.value = '';
      if (marker) { map.removeLayer(marker); marker = null; }
      confirmation.checked = false;
      confirmation.disabled = false;
      status.className = 'pin-status-pill is-warning';
      status.textContent = 'That pin is outside Bacolod City. Choose a location inside the boundary.';
      if (geocodeStatus) {
        geocodeStatus.dataset.state = 'error';
        geocodeStatus.textContent = 'This pin is outside Bacolod City. Choose a location inside the boundary.';
      }
      return;
    }
    setPin(lat, lng);
  });
})();
</script>
<?php endif; ?>

<script src="<?= e(BASE_URL) ?>/assets/js/customer_phase2b.js?v=1" defer></script>
<?php include __DIR__ . '/../includes/footer.php'; ?>
