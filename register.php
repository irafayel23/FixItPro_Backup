<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/mailer.php';
require_once __DIR__ . '/includes/upload_helper.php';
redirectIfLoggedIn();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'abandon_booking_intent') {
    verifyCsrf(); clearBookingIntent($_SESSION); redirect('/');
}
$hadBookingIntent = isset($_SESSION['pending_booking']);
$bookingIntent = currentBookingIntent($_SESSION);
$bookingIntentExpired = $hadBookingIntent && $bookingIntent === null;

if (($target = safeAuthRedirect($_GET['redirect'] ?? null)) !== null) $_SESSION['redirect_after_login'] = $target;

$pdo        = getDB();
$categories = $pdo->query('SELECT * FROM categories WHERE is_active=1')->fetchAll();
$error      = '';
$errorField = null;
$selectedRole = is_string($_GET['role'] ?? null) && in_array($_GET['role'], ['customer','worker'], true) ? $_GET['role'] : 'customer';

function isValidFullName($name) {
    $trimmed = trim((string)$name);
    return preg_match('/\p{L}/u', $trimmed) === 1
        && preg_match('/\A[\p{L}\p{M}\p{Zs}\p{Pd}\'’.·\x{200C}\x{200D}]+\z/u', $trimmed) === 1;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $firstName = $_POST['first_name'] ?? '';
    $lastName = $_POST['last_name'] ?? '';
    $name = is_string($firstName) && is_string($lastName) ? trim(trim($firstName) . ' ' . trim($lastName)) : '';
    $email        = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
    $phone        = is_string($_POST['phone'] ?? null) ? trim($_POST['phone']) : '';
    $cleanPhone   = preg_replace('/[\s\-]/', '', $phone);
    $password     = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $confirm      = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
    $selectedRole = is_string($_POST['role'] ?? null) ? $_POST['role'] : '';
    $registrationPhone = normalizeRegistrationMobile($cleanPhone);

    if (!is_string($firstName) || !isValidFullName($firstName)) {
        $errorField = 'first_name';
        $error = 'Enter your first name using letters and any spaces or punctuation in your name.';
    } elseif (!is_string($lastName) || !isValidFullName($lastName)) {
        $errorField = 'last_name';
        $error = 'Enter your last name using letters and any spaces or punctuation in your name.';
    } elseif ($email === '') {
        $errorField = 'email';
        $error = 'Enter your email address.';
    } elseif ($password === '') {
        $errorField = 'password';
        $error = 'Create a password.';
    } elseif ($confirm === '') {
        $errorField = 'confirm_password';
        $error = 'Confirm your password.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errorField = 'email';
        $error = 'Please enter a valid email address.';
    } elseif (mb_strlen($name)>100) {
        $errorField = 'first_name';
        $error = 'Your full name must be at most 100 characters.';
    } elseif (strlen($email)>150) {
        $errorField = 'email';
        $error = 'Your email address is too long.';
    } elseif (mb_strlen($phone)>20) {
        $errorField = 'phone';
        $error = 'Your phone number is too long.';
    } elseif (!in_array($selectedRole, ['customer', 'worker'], true)) {
        $error = 'Invalid role selected.';
    } elseif ($registrationPhone === null) {
        $errorField = 'phone';
        $error = 'Enter a valid mobile number.';
    } elseif (($passwordError = newPasswordError($password)) !== null) {
        $errorField = 'password';
        $error = $passwordError;
    } elseif ($password !== $confirm) {
        $errorField = 'confirm_password';
        $error = 'Passwords do not match.';
    } elseif ($selectedRole==='customer' && (($_POST['adult_declared']??'')!=='1'||($_POST['safety_accepted']??'')!=='1')) {
        $errorField = 'adult_declared';
        $error='Confirm that you are at least 18 and accept the platform safety responsibilities.';
    } elseif (empty($_POST['agree_terms'])) {
        $errorField = 'agree_terms';
        $error = 'Please review and agree to the Terms of Service and Privacy Policy to continue.';
    } elseif ($selectedRole === 'customer' && canResumeCustomerRegistration($_SESSION, [
        'role' => $selectedRole, 'name' => $name, 'email' => $email,
        'phone' => $registrationPhone, 'password' => $password,
        'terms_accepted' => !empty($_POST['agree_terms']), 'adult_declared'=>($_POST['adult_declared']??'')==='1', 'safety_accepted'=>($_POST['safety_accepted']??'')==='1',
    ])) {
        redirect('/verify_otp.php');
    } elseif ($selectedRole === 'customer' && !recordCustomerRegistrationAttempt($pdo, $email, $_SERVER['REMOTE_ADDR'] ?? null)) {
        $error = 'Too many registration attempts. Please wait 15 minutes and try again.';
    } else {
        // Check for duplicate email before generating OTP
        $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ?');
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            $errorField = 'email';
            $error = $selectedRole === 'customer'
                ? 'Registration cannot be started with these details. Please sign in or recover your account if you have one.'
                : 'An account with this email already exists.';
        } else {
            $pending = $_SESSION['pending_register'] ?? null;
            if ($selectedRole === 'worker' && is_array($pending) && ($pending['email'] ?? '') === $email && ($pending['role'] ?? '') === $selectedRole && password_verify($password, (string)($pending['password'] ?? '')) && isset($_SESSION['login_otp'])) redirect('/verify_otp.php');
            // New worker evidence is private until email OTP creates the account.
            $identityEvidence = [];
            $identityType = '';
            $captureMethod = '';
            $uploadRecovery = null;
            if ($selectedRole === 'worker') {
                try {
                    if (!workerIdentitySchemaReady($pdo)) throw new DomainException('Worker identity registration is being updated. Please try again later.');
                    $identityType = is_string($_POST['identity_type'] ?? null) ? $_POST['identity_type'] : '';
                    $kinds = workerIdentityKinds($identityType);
                    $mode = $_POST['capture_mode'] ?? null;
                    if (!in_array($mode, ['camera', 'manual'], true)) throw new DomainException('Choose camera capture or the manual upload fallback.');
                    $captureMethod = $mode === 'camera' ? 'camera_claimed' : 'manual_upload';
                    foreach ($kinds as $kind) {
                        if (!is_array($_FILES['identity_' . $kind] ?? null)) throw new DomainException('Add the required ID images and selfie.');
                        inspectSecureUpload($_FILES['identity_' . $kind], ['image/jpeg', 'image/png']);
                    }

                    // Validate pre-submission checks
                    $precheckResults = $_SESSION['identity_precheck_results'] ?? [];
                    $frontPrecheck = $precheckResults['front'] ?? null;
                    if ($frontPrecheck === null) {
                        throw new DomainException('Please complete automated ID validation before submitting.');
                    }
                    if (time() > ($frontPrecheck['expires_at'] ?? 0)) {
                        throw new DomainException('Your ID check has expired. Please verify your photo again.');
                    }
                    $frontHash = hash_file('sha256', $_FILES['identity_front']['tmp_name']);
                    if (!hash_equals($frontPrecheck['sha256'] ?? '', $frontHash)) {
                        throw new DomainException('The submitted ID photo does not match the checked photo. Please re-check your photo before submitting.');
                    }
                    if (($frontPrecheck['document_type'] ?? '') !== $identityType) {
                        throw new DomainException('The selected document type changed after photo checking. Please re-check your photo.');
                    }
                    if (($frontPrecheck['worker_id'] ?? null) !== 0 || empty($frontPrecheck['registration_precheck'])) {
                        throw new DomainException('This ID check belongs to a different session. Please re-check your photo.');
                    }
                    if (($frontPrecheck['registered_name'] ?? '') !== $name) {
                        throw new DomainException('The name entered does not match the name checked on your ID. Please re-check your photo.');
                    }
                    if (empty($frontPrecheck['can_submit'])) {
                        throw new DomainException('Your ID photo did not pass pre-submission validation. Please review the errors or retake the photo.');
                    }

                    if (in_array('back', $kinds, true) || isset($_FILES['identity_back'])) {
                        $backPrecheck = $precheckResults['back'] ?? null;
                        if ($backPrecheck === null) {
                            throw new DomainException('Please complete automated validation for the back of your ID before submitting.');
                        }
                        if (time() > ($backPrecheck['expires_at'] ?? 0)) {
                            throw new DomainException('The validation for the back of your ID has expired. Please verify again.');
                        }
                        $backHash = hash_file('sha256', $_FILES['identity_back']['tmp_name']);
                        if (!hash_equals($backPrecheck['sha256'] ?? '', $backHash)) {
                            throw new DomainException('The submitted back ID photo does not match the checked photo.');
                        }
                        if (($backPrecheck['document_type'] ?? '') !== $identityType) {
                            throw new DomainException('The selected document type changed after back photo checking.');
                        }
                        if (($backPrecheck['worker_id'] ?? null) !== 0 || empty($backPrecheck['registration_precheck'])) {
                            throw new DomainException('The back ID check belongs to a different session.');
                        }
                        if (empty($backPrecheck['can_submit'])) {
                            throw new DomainException('The back of your ID did not pass pre-submission validation.');
                        }
                    }

                    $uploadRecovery = new ProfileUploadRecovery('registration_identity');
                    foreach ($kinds as $kind) $identityEvidence[$kind] = $uploadRecovery->save($_FILES['identity_' . $kind], 'verifications', ['image/jpeg', 'image/png']);
                    $uploadRecovery->finish('awaiting_verification');
                } catch (Throwable $e) {
                    if ($uploadRecovery) $uploadRecovery->finish('failed_retained');
                    $errorField = 'identity_type';
                    $error = $e instanceof DomainException || ($e instanceof RuntimeException && !$e instanceof PDOException) ? $e->getMessage() : 'Could not save your document. Please try again.';
                }
            }

            if (!$error) {
                // ── Store pending registration data & generate OTP ──────────────
                $pendingRegistration = [
                    'name'             => $name,
                    'email'            => $email,
                    'phone'            => $registrationPhone,
                    'password'         => password_hash($password, PASSWORD_DEFAULT),
                    'role'             => $selectedRole,
                    'terms_accepted'   => $selectedRole === 'customer',
                    'adult_declared'=>($_POST['adult_declared']??'')==='1', 'safety_accepted'=>($_POST['safety_accepted']??'')==='1',
                    'identity_type'    => $identityType,
                    'identity_evidence'=> $identityEvidence,
                    'identity_precheck'=> $frontPrecheck ?? null,
                    'capture_method'   => $captureMethod,
                    'upload_recovery'  => $uploadRecovery ? $uploadRecovery->id : null,
                ];
            try {
                beginAuthOtp($pendingRegistration, 'register');
                redirect('/verify_otp.php');
            } catch (Throwable $exception) {
                if ($uploadRecovery) $uploadRecovery->finish('challenge_failed_retained');
                $error = $exception instanceof DomainException ? $exception->getMessage() : 'Could not start registration. Please try again.';
                if (!$exception instanceof DomainException) error_log('Registration challenge could not be prepared.');
            }
            }
        }
    }
}

$pageTitle = 'Create Account';
include __DIR__ . '/includes/header.php';
?>

<style>
#roleSelectorGrid { border: 0; padding: 0; min-width: 0; }
#roleSelectorGrid legend { font-weight: 600; margin-bottom: .75rem; color: var(--text-primary); font-size: var(--text-sm); }
.role-select-card:focus-within, #uploadDropzone:focus-within {
  outline: 3px solid var(--color-primary); outline-offset: 3px;
}
.role-choice {
  position: absolute;
  opacity: 0;
  width: 1px;
  height: 1px;
  margin: -1px;
  overflow: hidden;
  clip: rect(0, 0, 0, 0);
  pointer-events: none;
}
#workerFields [hidden] { display: none !important; }
.identity-slot { padding: .75rem; margin-top: .75rem; border: 1px solid var(--border); border-radius: var(--radius-md); }
.identity-slot input[type=file] { display: block; width: 100%; min-height: 44px; margin-top: .5rem; }
.registration-password-field > .form-control { padding-inline-end: 4rem; }
.registration-password-field .password-toggle-btn { font-size: .875rem; }
#removeDocument { min-width: 44px; min-height: 44px; }
/* Page-specific overrides for Register; base auth & role styles are in enhancements.css */
.auth-panel-brand h2 { transition: opacity .2s ease, transform .2s ease; }
.auth-panel-brand .brand-sub { transition: opacity .2s ease; }
.auth-panel-brand .auth-perks-container { transition: opacity .25s ease; }

#workerDocumentNotice { margin: -.25rem 0 1rem; color: var(--text-secondary); font-size: .875rem; }
#registrationError a { color: inherit; text-decoration: underline; text-underline-offset: .15em; }

/* Password Strength Meter */
.pwd-meter-wrap { margin-top: 0.45rem; }
.pwd-meter-bars { display: flex; gap: 4px; height: 4px; margin-bottom: 0.25rem; }
.pwd-meter-bar { flex: 1; border-radius: 2px; background: var(--border); transition: background .25s ease; }
.pwd-meter-label { font-size: 0.75rem; color: var(--text-muted); display: flex; justify-content: space-between; }

/* Worker ID Dropzone */
.upload-dropzone {
  border: 2px dashed var(--border);
  border-radius: var(--radius-lg);
  padding: 1.25rem 1rem;
  background: var(--bg-secondary);
  text-align: center;
  cursor: pointer;
  transition: all .2s;
  position: relative;
}
.upload-dropzone:hover, .upload-dropzone.dragover {
  border-color: var(--color-primary);
  background: var(--color-primary-subtle);
}
.dropzone-file-preview {
  display: none;
  align-items: center;
  justify-content: space-between;
  background: var(--bg-card);
  border: 1px solid var(--border);
  border-radius: var(--radius-md);
  padding: 0.65rem 0.85rem;
  margin-top: 0.75rem;
}

@media(max-width: 480px) {
  .upload-dropzone { padding: 0.875rem 0.75rem; }
}
</style>

<main class="auth-split auth-entry" id="main-content" tabindex="-1">
  <!-- ── Left Brand Panel ── -->
  <div class="auth-panel-brand">
    <a href="<?= BASE_URL ?>/" style="display:inline-block">
      <img src="<?= BASE_URL ?>/assets/uploads/FixitProLogo-removebg-preview.png" alt="FixItPro" class="brand-logo">
    </a>

    <!-- Dynamic Headlines -->
    <div id="brandHeaderCustomer">
      <h2>Hire trusted skilled<br>pros in Bacolod.</h2>
      <p class="brand-sub">Find eligible local workers and review an itemized fixed quotation before work begins.</p>
    </div>

    <div id="brandHeaderWorker" style="display:none">
      <h2>Grow your trade<br>business in Bacolod.</h2>
      <p class="brand-sub">Receive direct appointment requests from verified local customers. Accept jobs on your schedule, track travel transparently, and earn on completion.</p>
    </div>

    <!-- Dynamic Hero Perks -->
    <div id="brandPerksCustomer" class="auth-perks-container">
      <div class="auth-feature">
        <div class="auth-feature-icon"><?= svgIcon('checkmark', 18) ?></div>
        <span class="auth-feature-text">Government-ID verified skilled workers</span>
      </div>
      <div class="auth-feature">
        <div class="auth-feature-icon"><?= svgIcon('pin', 18) ?></div>
        <span class="auth-feature-text">Live map arrival tracking &amp; real-time updates</span>
      </div>
      <div class="auth-feature">
        <div class="auth-feature-icon"><?= svgIcon('money', 18) ?></div>
        <span class="auth-feature-text">Itemized quotations and cash on completion</span>
      </div>
      <div class="auth-feature">
        <div class="auth-feature-icon"><?= svgIcon('lock', 18) ?></div>
        <span class="auth-feature-text">OTP-secured accounts &amp; direct in-app chat</span>
      </div>
    </div>

    <div id="brandPerksWorker" class="auth-perks-container" style="display:none">
      <div class="auth-feature">
        <div class="auth-feature-icon"><?= svgIcon('zap', 18) ?></div>
        <span class="auth-feature-text">Apply for individual services and set starting prices</span>
      </div>
      <div class="auth-feature">
        <div class="auth-feature-icon"><?= svgIcon('users', 18) ?></div>
        <span class="auth-feature-text">Booking requests from Bacolod City customers</span>
      </div>
      <div class="auth-feature">
        <div class="auth-feature-icon"><?= svgIcon('calendar', 18) ?></div>
        <span class="auth-feature-text">Manage availability and eligible appointment times</span>
      </div>
      <div class="auth-feature">
        <div class="auth-feature-icon"><?= svgIcon('shield', 18) ?></div>
        <span class="auth-feature-text">Official verified badge after credential approval</span>
      </div>
    </div>
  </div>

  <!-- ── Right Form Panel ── -->
  <div class="auth-panel-form">
    <div class="auth-form-inner">

      <!-- Mobile Top Brand Header -->

      <!-- Form title -->
      <div class="auth-header">
        <h1 id="registerHeading"><?= $selectedRole === 'worker' ? 'Create a worker account' : 'Create a customer account' ?></h1>
        <p style="color:var(--text-secondary);font-size:0.925rem;margin:0">Choose an account type to get started. You’ll verify your email after submitting the form.</p>
      </div>

      <?php include __DIR__ . '/includes/booking_intent_notice.php'; ?>
      <?php $restartNotice = getFlash('error'); if ($restartNotice): ?>
      <div class="alert alert-danger" role="alert" style="margin-bottom:1rem"><?= e($restartNotice) ?></div>
      <?php endif; ?>
      <?php if ($error): ?>
      <div class="alert alert-danger" id="registrationError" tabindex="-1" role="alert" aria-live="polite" style="margin-bottom:1rem">
        <p><?= e($error) ?></p>
        <?php if (!empty($errorField)): ?>
        <a href="#<?= e($errorField) ?>">Go to the field that needs attention</a>
        <?php endif; ?>
        <?php if ($selectedRole === 'worker' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'): ?>
        <p>Select your document again before resubmitting.</p>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <!-- ── Role Selector ── -->
      <fieldset class="role-cards-grid" id="roleSelectorGrid">
        <legend>Account type</legend>
        <label class="role-select-card <?= $selectedRole === 'customer' ? 'active' : '' ?>" id="cardRoleCustomer">
          <input class="role-choice" type="radio" name="role" value="customer" form="registerForm" aria-label="Customer — I need a service" <?= $selectedRole === 'customer' ? 'checked' : '' ?> required onchange="selectAccountRole(this.value)">
          <div class="role-check-badge"><?= svgIcon('checkmark', 12) ?></div>
          <div class="role-icon-box"><?= svgIcon('user', 22) ?></div>
          <div class="role-title">Customer</div>
          <div class="role-desc">Hire a local worker</div>
        </label>

        <label class="role-select-card <?= $selectedRole === 'worker' ? 'active' : '' ?>" id="cardRoleWorker">
          <input class="role-choice" type="radio" name="role" value="worker" form="registerForm" aria-label="Worker — I offer services" <?= $selectedRole === 'worker' ? 'checked' : '' ?> required onchange="selectAccountRole(this.value)">
          <div class="role-check-badge"><?= svgIcon('checkmark', 12) ?></div>
          <div class="role-icon-box"><?= svgIcon('wrench', 22) ?></div>
          <div class="role-title">Worker</div>
          <div class="role-desc">Offer your services</div>
        </label>
      </fieldset>

      <p id="workerDocumentNotice" <?= $selectedRole === 'worker' ? '' : 'hidden' ?>>
        Verify your email, then an administrator reviews your complete ID and selfie submission. Skill certificates can be added later from your worker profile.
        <?php if ($bookingIntent !== null): ?>Your service search can only continue with a customer account.<?php endif; ?>
      </p>

      <!-- ── Registration Form ── -->
      <form method="POST" action="" enctype="multipart/form-data" data-loading id="registerForm">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">

        <div class="form-row">
          <div class="form-group">
            <label for="first_name">First Name <span style="color:var(--color-danger)">*</span></label>
            <input id="first_name" name="first_name" class="form-control" type="text" autocomplete="given-name" required
                   <?= ($errorField ?? null) === 'first_name' ? 'aria-invalid="true" aria-errormessage="registrationError"' : '' ?>
                  placeholder="First name" value="<?= e(is_string($_POST['first_name'] ?? null) ? $_POST['first_name'] : '') ?>">
          </div>
          <div class="form-group">
            <label for="last_name">Last Name <span style="color:var(--color-danger)">*</span></label>
            <input id="last_name" name="last_name" class="form-control" type="text" autocomplete="family-name" required
                   <?= ($errorField ?? null) === 'last_name' ? 'aria-invalid="true" aria-errormessage="registrationError"' : '' ?>
                  placeholder="Last name" value="<?= e(is_string($_POST['last_name'] ?? null) ? $_POST['last_name'] : '') ?>">
          </div>
        </div>

        <div class="form-row">
          <div class="form-group">
            <label for="email">Email Address <span style="color:var(--color-danger)">*</span></label>
            <input id="email" <?= ($errorField ?? null) === 'email' ? 'aria-invalid="true" aria-errormessage="registrationError"' : '' ?> type="email" name="email" class="form-control"
                   placeholder="Enter your email" required value="<?= e(is_string($_POST['email'] ?? null) ? $_POST['email'] : '') ?>" autocomplete="email">
          </div>
          <div class="form-group">
            <label for="phone">Phone Number <span style="color:var(--color-danger)">*</span></label>
            <div class="input-with-icon-wrap">
              <span class="input-icon-prefix" aria-hidden="true"><?= svgIcon('phone', 18) ?></span>
              <input id="phone" type="tel" name="phone" class="form-control input-with-icon" autocomplete="tel" inputmode="tel"
                     required pattern="(?:09[0-9]{9}|\+639[0-9]{9})"
                     <?= ($errorField ?? null) === 'phone' ? 'aria-invalid="true" aria-errormessage="registrationError"' : '' ?>
                     placeholder="0917 123 4567" value="<?= e(is_string($_POST['phone'] ?? null) ? $_POST['phone'] : '') ?>">
            </div>
          </div>
        </div>

        <div class="form-row auth-password-row">
          <div class="form-group">
            <label for="password">Password <span style="color:var(--color-danger)">*</span></label>
            <div class="input-with-icon-wrap auth-password-field registration-password-field">
              <input id="password" <?= ($errorField ?? null) === 'password' ? 'aria-invalid="true" aria-errormessage="registrationError"' : '' ?> type="password" name="password" class="form-control"
                     placeholder="Min. 8 characters" minlength="8" required autocomplete="new-password" aria-describedby="pwdStrengthText">
              <button type="button" class="password-toggle-btn" onclick="togglePasswordVisibility('password', this)" title="Show password" aria-label="Show password" aria-controls="password" aria-pressed="false">
                <span class="eye-open" style="display:inline-flex;align-items:center;"><?= svgIcon('eye', 18) ?></span>
                <span class="eye-closed" style="display:none;align-items:center;"><?= svgIcon('eye-off', 18) ?></span>
              </button>
            </div>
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
            <label for="confirm_password">Confirm Password <span style="color:var(--color-danger)">*</span></label>
            <div class="input-with-icon-wrap auth-password-field registration-password-field">
              <input id="confirm_password" <?= ($errorField ?? null) === 'confirm_password' ? 'aria-invalid="true" aria-errormessage="registrationError"' : '' ?> type="password" name="confirm_password" class="form-control"
                     placeholder="Repeat password" required autocomplete="new-password" aria-describedby="pwdMatchFeedback">
              <button type="button" class="password-toggle-btn" onclick="togglePasswordVisibility('confirm_password', this)" title="Show password" aria-label="Show password" aria-controls="confirm_password" aria-pressed="false">
                <span class="eye-open" style="display:inline-flex;align-items:center;"><?= svgIcon('eye', 18) ?></span>
                <span class="eye-closed" style="display:none;align-items:center;"><?= svgIcon('eye-off', 18) ?></span>
              </button>
            </div>
            <div id="pwdMatchFeedback" role="status" style="font-size:0.75rem;color:var(--text-primary)"></div>
          </div>
        </div>

        <!-- Worker identity evidence is reviewed as one submission. -->
        <div id="workerFields" style="display: <?= $selectedRole === 'worker' ? 'block' : 'none' ?>;">
          <div class="form-group">
            <div class="identity-notice">
              <div class="identity-notice-icon"><?= svgIcon('shield', 22) ?></div>
              <div class="identity-notice-body">
                <div class="identity-notice-title">Government ID & Selfie Verification</div>
                <p class="identity-notice-text">Provide clear photos of your valid government ID and a selfie. Documents are securely verified by our team before worker profile activation.</p>
                <div class="identity-notice-specs">
                  <span class="identity-spec-pill">JPG or PNG</span>
                  <span class="identity-spec-pill">Max 5 MB each</span>
                  <span class="identity-spec-pill">Flat & well-lit</span>
                </div>
              </div>
            </div>

            <label for="identity_type">Government ID type <span aria-hidden="true">*</span></label>
            <select id="identity_type" name="identity_type" class="form-control" <?= $selectedRole === 'worker' ? 'required' : 'disabled' ?> aria-describedby="identityGuidance" <?= ($errorField ?? null) === 'identity_type' ? 'aria-invalid="true" aria-errormessage="registrationError"' : '' ?>>
              <option value="">Select your ID</option>
              <?php foreach (['Philippine National ID','Philippine Passport',"Driver's License",'PRC Professional ID','UMID'] as $identityOption): ?>
              <option value="<?= e($identityOption) ?>" <?= ($_POST['identity_type'] ?? '') === $identityOption ? 'selected' : '' ?>><?= e($identityOption) ?></option>
              <?php endforeach; ?>
            </select>
            <p id="identityGuidance" class="form-text" style="margin-top:0.35rem">Provide clear photos of the ID front / photo page and your selfie.</p>

            <div class="identity-mode-group">
              <span class="identity-mode-legend">Capture method</span>
              <div class="identity-mode-toggle" role="radiogroup" aria-label="Capture method">
                <label class="identity-mode-pill <?= ($selectedRole === 'worker' || !isset($_POST['capture_mode']) || $_POST['capture_mode'] === 'camera') ? 'active' : '' ?>">
                  <input type="radio" name="capture_mode" value="camera" <?= ($selectedRole === 'worker' || !isset($_POST['capture_mode']) || $_POST['capture_mode'] === 'camera') ? 'checked' : '' ?>>
                  <span class="identity-mode-icon"><?= svgIcon('camera', 18) ?></span>
                  <span class="identity-mode-label">Use Camera</span>
                  <span class="identity-mode-badge">Recommended</span>
                </label>
                <label class="identity-mode-pill <?= (isset($_POST['capture_mode']) && $_POST['capture_mode'] === 'manual') ? 'active' : '' ?>">
                  <input type="radio" name="capture_mode" value="manual" <?= (isset($_POST['capture_mode']) && $_POST['capture_mode'] === 'manual') ? 'checked' : '' ?>>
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
                'front' => 'Capture the full front side of your government ID card or passport photo page.',
                'selfie'=> 'Look straight at the camera. Ensure your face is centered and clearly lit.'
            ];
            foreach (['front','selfie'] as $kind):
            ?>
            <div class="identity-slot identity-slot-card" id="identitySlot_<?= $kind ?>">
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
                  <input id="identity_<?= $kind ?>" type="file" name="identity_<?= $kind ?>" accept="image/jpeg,image/png" <?= $selectedRole === 'worker' ? '' : 'disabled' ?>>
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
                <div class="precheck-name-mismatch-prompt" id="precheckNameMismatch_<?= $kind ?>" hidden style="margin-top:0.5rem;padding:0.6rem 0.75rem;background:var(--bg-secondary);border:1px solid var(--border);border-radius:var(--radius-sm);font-size:0.8125rem;">
                  <?= svgIcon('info', 14) ?> <span>Ensure your first and last name entered above match the official full name on your ID.</span>
                </div>
              </div>
              <?php endif; ?>
            </div>
            <?php endforeach; ?>
            <small class="form-text" style="margin-top:0.75rem">Identity images are stored in protected document storage and reviewed together. Existing professional certifications remain available after registration.</small>
          </div>
        </div>

        <div class="form-group" id="customerDeclarationsGroup" <?= $selectedRole === 'customer' ? '' : 'hidden' ?>>
          <label for="adult_declared"><input type="checkbox" id="adult_declared" name="adult_declared" value="1" <?= !empty($_POST['adult_declared']) ? 'checked' : '' ?> <?= $selectedRole === 'customer' ? 'required' : 'disabled' ?>> I declare that I am at least 18 years old.</label>
          <label for="safety_accepted"><input type="checkbox" id="safety_accepted" name="safety_accepted" value="1" <?= !empty($_POST['safety_accepted']) ? 'checked' : '' ?> <?= $selectedRole === 'customer' ? 'required' : 'disabled' ?>> I accept the platform safety responsibilities: provide accurate information, arrange safe access and report safety concerns.</label>
        </div>
        <div class="form-group auth-terms-group">
          <label class="auth-terms-label" for="agree_terms">
            <input type="checkbox" name="agree_terms" id="agree_terms" value="1" required
                   <?= !empty($_POST['agree_terms']) ? 'checked' : '' ?>
                   <?= ($errorField ?? null) === 'agree_terms' ? 'aria-invalid="true" aria-errormessage="registrationError"' : '' ?>>
            <span class="auth-terms-text">
              I agree to the <a href="<?= BASE_URL ?>/terms.php" target="_blank" rel="noopener noreferrer" class="auth-terms-link">Terms of Service</a> and <a href="<?= BASE_URL ?>/privacy.php" target="_blank" rel="noopener noreferrer" class="auth-terms-link">Privacy Policy</a>.
            </span>
          </label>
        </div>

        <button type="submit" class="btn btn-primary btn-full btn-lg" id="createAccountBtn" data-loading-text="Creating Account..." style="font-weight:700">
          Continue to Email Verification
        </button>
      </form>

      <!-- ── Social Login & Sign In Link ── -->
      <div id="customerGoogleOption">
      <div class="auth-divider">
        <hr style="flex:1;border:none;border-top:1px solid var(--border)">
        <span style="padding:0 1rem;color:var(--text-muted);font-size:.8rem;font-weight:600">OR CONTINUE WITH</span>
        <hr style="flex:1;border:none;border-top:1px solid var(--border)">
      </div>

      <a class="btn-google" <?php if (GOOGLE_OAUTH_ENABLED): ?>href="<?= BASE_URL ?>/google_login.php"<?php else: ?>role="link" aria-disabled="true" aria-describedby="googleUnavailable" style="cursor:not-allowed"<?php endif; ?>>
        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 48 48"><path fill="#FFC107" d="M43.611 20.083H42V20H24v8h11.303c-1.649 4.657-6.08 8-11.303 8c-6.627 0-12-5.373-12-12s5.373-12 12-12c3.059 0 5.842 1.154 7.961 3.039l5.657-5.657C34.046 6.053 29.268 4 24 4C12.955 4 4 12.955 4 24s8.955 20 20 20s20-8.955 20-20c0-1.341-.138-2.65-.389-3.917z"/><path fill="#FF3D00" d="m6.306 14.691l6.571 4.819C14.655 15.108 18.961 12 24 12c3.059 0 5.842 1.154 7.961 3.039l5.657-5.657C34.046 6.053 29.268 4 24 4C16.318 4 9.656 8.337 6.306 14.691z"/><path fill="#4CAF50" d="M24 44c5.166 0 9.86-1.977 13.409-5.192l-6.19-5.238A11.91 11.91 0 0 1 24 36c-5.222 0-9.654-3.343-11.303-8l-6.571 4.819C9.656 39.663 16.318 44 24 44z"/><path fill="#1976D2" d="M43.611 20.083H42V20H24v8h11.303a12.04 12.04 0 0 1-4.087 5.571l.003-.002l6.19 5.238C36.971 39.205 44 34 44 24c0-1.341-.138-2.65-.389-3.917z"/></svg>
        Sign in with Google<?= $selectedRole === 'worker' ? ' (existing account)' : '' ?>
      </a>
      <?php if (!GOOGLE_OAUTH_ENABLED): ?>
      <p id="googleUnavailable" class="text-center" style="margin-top:.5rem;color:var(--text-secondary);font-size:.875rem">Google sign-in is currently unavailable. Use the email form above.</p>
      <?php endif; ?>
      </div>

      <p class="text-center auth-switch">
        Already have an account? <a href="<?= BASE_URL ?>/login.php" style="font-weight:700">Sign in &rarr;</a>
      </p>

    </div>
  </div>
</main>

<script>
const registrationError = document.getElementById('registrationError');
if (registrationError) {
  registrationError.focus();
  registrationError.querySelector('a')?.addEventListener('click', event => {
    const field = document.getElementById(event.currentTarget.hash.slice(1));
    if (field) {
      event.preventDefault();
      field.focus();
    }
  });
}

// Role Selection Switcher
function selectAccountRole(role) {
  const roleInputs = document.querySelectorAll('input.role-choice');
  const cardCustomer = document.getElementById('cardRoleCustomer');
  const cardWorker = document.getElementById('cardRoleWorker');
  const workerFields = document.getElementById('workerFields');
  const typeInput = document.getElementById('identity_type');

  // Brand panel dynamic elements
  const headerCustomer = document.getElementById('brandHeaderCustomer');
  const headerWorker = document.getElementById('brandHeaderWorker');
  const perksCustomer = document.getElementById('brandPerksCustomer');
  const perksWorker = document.getElementById('brandPerksWorker');

  roleInputs.forEach(input => { input.checked = input.value === role; });
  document.getElementById('registerHeading').textContent = role === 'worker' ? 'Create a worker account' : 'Create a customer account';
  const googleButton = document.querySelector('#customerGoogleOption .btn-google');
  if (googleButton) googleButton.lastChild.textContent = role === 'worker' ? ' Sign in with Google (existing account)' : ' Sign in with Google';
  typeInput.disabled = role !== 'worker';
  typeInput.required = role === 'worker';
  document.querySelectorAll('#workerFields input[type=file]').forEach(input => { input.disabled = role !== 'worker' || input.closest('[hidden]') !== null; });
  document.getElementById('workerDocumentNotice').hidden = role !== 'worker';
  const customerDeclarations = document.getElementById('customerDeclarationsGroup');
  if (customerDeclarations) {
    customerDeclarations.hidden = role !== 'customer';
    customerDeclarations.querySelectorAll('input[type=checkbox]').forEach(cb => {
      cb.disabled = role !== 'customer';
      cb.required = role === 'customer';
    });
  }

  if (role === 'worker') {
    cardCustomer.classList.remove('active');
    cardWorker.classList.add('active');
    workerFields.style.display = 'block';
    updateIdentityControls();

    // Switch Brand Panel
    if (headerCustomer && headerWorker) {
      headerCustomer.style.display = 'none';
      headerWorker.style.display = 'block';
    }
    if (perksCustomer && perksWorker) {
      perksCustomer.style.display = 'none';
      perksWorker.style.display = 'flex';
    }
  } else {
    cardWorker.classList.remove('active');
    cardCustomer.classList.add('active');
    workerFields.style.display = 'none';
    stopIdentityCamera();

    // Switch Brand Panel
    if (headerCustomer && headerWorker) {
      headerWorker.style.display = 'none';
      headerCustomer.style.display = 'block';
    }
    if (perksCustomer && perksWorker) {
      perksWorker.style.display = 'none';
      perksCustomer.style.display = 'flex';
    }
  }
}

// Password Visibility Toggle
function togglePasswordVisibility(fieldId, btn) {
  const input = document.getElementById(fieldId);
  if (!input) return;
  const isPassword = input.type === 'password';
  input.type = isPassword ? 'text' : 'password';
  btn.style.color = isPassword ? 'var(--color-primary)' : 'var(--text-muted)';
  const label = isPassword ? 'Hide password' : 'Show password';
  btn.setAttribute('aria-label', label);
  btn.setAttribute('title', label);
  btn.setAttribute('aria-pressed', isPassword ? 'true' : 'false');
  const eyeOpen = btn.querySelector('.eye-open');
  const eyeClosed = btn.querySelector('.eye-closed');
  if (eyeOpen && eyeClosed) {
    eyeOpen.style.display = isPassword ? 'none' : 'inline-flex';
    eyeClosed.style.display = isPassword ? 'inline-flex' : 'none';
  } else {
    btn.textContent = isPassword ? 'Hide' : 'Show';
  }
}

// Password Strength & Match Validation
const pwdInput = document.getElementById('password');
const confirmPwdInput = document.getElementById('confirm_password');
const pwdMeterWrap = document.getElementById('pwdMeterWrap');
const pwdBar1 = document.getElementById('pwdBar1');
const pwdBar2 = document.getElementById('pwdBar2');
const pwdBar3 = document.getElementById('pwdBar3');
const pwdBar4 = document.getElementById('pwdBar4');
const pwdStrengthText = document.getElementById('pwdStrengthText');
const pwdLengthText = document.getElementById('pwdLengthText');
const pwdMatchFeedback = document.getElementById('pwdMatchFeedback');

if (pwdInput) {
  pwdInput.addEventListener('input', () => {
    const val = pwdInput.value;
    if (!val) {
      pwdMeterWrap.style.display = 'none';
      pwdStrengthText.textContent = 'Use at least 8 characters.';
      checkPasswordMatch();
      return;
    }
    pwdMeterWrap.style.display = 'block';
    pwdLengthText.textContent = `${val.length} chars`;

    let score = 0;
    if (val.length >= 8) score++;
    if (val.length >= 12) score++;
    if (/[A-Z]/.test(val) && /[a-z]/.test(val)) score++;
    if (/\d/.test(val) || /[^A-Za-z0-9]/.test(val)) score++;

    const bars = [pwdBar1, pwdBar2, pwdBar3, pwdBar4];
    bars.forEach(b => b.style.background = 'var(--border)');

    if (val.length < 8) {
      pwdBar1.style.background = '#EF4444';
      pwdStrengthText.textContent = 'Too short (min 8)';
    } else if (score <= 1) {
      pwdBar1.style.background = '#EF4444';
      pwdStrengthText.textContent = 'Weak';
    } else if (score === 2) {
      pwdBar1.style.background = '#F59E0B';
      pwdBar2.style.background = '#F59E0B';
      pwdStrengthText.textContent = 'Fair';
    } else if (score === 3) {
      pwdBar1.style.background = '#3B82F6';
      pwdBar2.style.background = '#3B82F6';
      pwdBar3.style.background = '#3B82F6';
      pwdStrengthText.textContent = 'Good';
    } else {
      bars.forEach(b => b.style.background = '#10B981');
      pwdStrengthText.textContent = 'Strong';
    }

    checkPasswordMatch();
  });
}

if (confirmPwdInput) {
  confirmPwdInput.addEventListener('input', checkPasswordMatch);
}

function checkPasswordMatch() {
  const hasConfirmation = Boolean(confirmPwdInput.value);
  const matches = pwdInput.value === confirmPwdInput.value;
  const message = !hasConfirmation ? '' : matches ? 'Passwords match' : 'Passwords do not match';
  if (pwdMatchFeedback.textContent !== message) pwdMatchFeedback.textContent = message;
  if (hasConfirmation && !matches) confirmPwdInput.setAttribute('aria-invalid', 'true');
  else confirmPwdInput.removeAttribute('aria-invalid');
}

// Initialize on page load
document.addEventListener('DOMContentLoaded', () => {
  const currentRole = document.querySelector('input.role-choice:checked')?.value || 'customer';
  selectAccountRole(currentRole);
});
</script>
<script src="<?= BASE_URL ?>/assets/js/identity_capture.js?v=<?= filemtime(__DIR__ . '/assets/js/identity_capture.js') ?>"></script>

<?php include __DIR__ . '/includes/footer.php'; ?>
