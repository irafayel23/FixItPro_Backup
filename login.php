<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/mailer.php';
redirectIfLoggedIn();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'abandon_booking_intent') {
    verifyCsrf(); clearBookingIntent($_SESSION); redirect('/');
}
$hadBookingIntent = isset($_SESSION['pending_booking']);
$bookingIntent = currentBookingIntent($_SESSION);
$bookingIntentExpired = $hadBookingIntent && $bookingIntent === null;

if (($target = safeAuthRedirect($_GET['redirect'] ?? null)) !== null) $_SESSION['redirect_after_login'] = $target;

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $email    = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

    if ($email === '' || $password === '') {
        $error = 'Please fill in all fields.';
    } elseif (strlen($email) > 600) {
        $error = 'Invalid email or password.';
    } else {
        $pdo = getDB();
        try {
            $user = verifyThrottledPassword($pdo, $email, $password, $_SERVER['REMOTE_ADDR'] ?? null);
            // Email was proven at registration. Administrators still require a code.
            if ($user['role'] !== ROLE_ADMIN && !empty($user['email_verified_at'])) {
                $user = currentAuthAccount($pdo, $user);
                loginUser($user);
                flash('success', 'Welcome back, ' . $user['name'] . '!');
                redirectToDashboard();
            }
            beginAuthOtp($user, $user['role'] === ROLE_ADMIN ? 'login' : 'email_verify');
            redirect('/verify_otp.php');
        } catch (Throwable $exception) {
            $error = $exception instanceof DomainException ? $exception->getMessage() : 'Could not complete sign-in. Please try again.';
            if (!$exception instanceof DomainException) error_log('Password sign-in could not be completed.');
        }
    }
}

$pageTitle = 'Log In';
include __DIR__ . '/includes/header.php';
?>


<main class="auth-split auth-entry" id="main-content" tabindex="-1">
  <!-- ── Brand Panel ── -->
  <div class="auth-panel-brand">
    <a href="<?= BASE_URL ?>/" style="display:inline-block">
      <img src="<?= BASE_URL ?>/assets/uploads/FixitProLogo-removebg-preview.png" alt="FixItPro" class="brand-logo">
    </a>
    <h2>Home services<br>in Bacolod City</h2>
    <p class="brand-sub">Manage bookings, messages and job updates in one place.</p>
    <div class="auth-feature">
      <div class="auth-feature-icon"><?= svgIcon('checkmark', 18) ?></div>
      <span class="auth-feature-text">Verified skilled workers near you</span>
    </div>
    <div class="auth-feature">
      <div class="auth-feature-icon"><?= svgIcon('pin', 18) ?></div>
      <span class="auth-feature-text">Real-time GPS tracking</span>
    </div>
    <div class="auth-feature">
      <div class="auth-feature-icon"><?= svgIcon('star', 18) ?></div>
      <span class="auth-feature-text">Ratings & reviews you can trust</span>
    </div>
    <div class="auth-feature">
      <div class="auth-feature-icon"><?= svgIcon('lock', 18) ?></div>
      <span class="auth-feature-text">Cash on service & OTP verification</span>
    </div>
  </div>

  <!-- ── Form Panel ── -->
  <div class="auth-panel-form">
    <div class="auth-form-inner">
      <div class="auth-header">
        <h1>Welcome back</h1>
        <p>Use the email linked to your FixItPro account.</p>
      </div>

      <?php include __DIR__ . '/includes/booking_intent_notice.php'; ?>
      <?php $sessionError = getFlash('error'); if ($sessionError): ?>
      <div class="alert alert-danger" role="alert" aria-live="polite"><?= e($sessionError) ?></div>
      <?php endif; ?>
      <?php if ($error): ?>
      <div class="alert alert-danger" role="alert" aria-live="polite"><?= e($error) ?></div>
      <?php endif; ?>
      <?php $success = getFlash('success'); if ($success): ?>
      <div class="alert alert-success" role="status" aria-live="polite"><?= e($success) ?></div>
      <?php endif; ?>
      <?php $info = getFlash('info'); if ($info): ?>
      <div class="alert alert-info" role="status" aria-live="polite"><?= e($info) ?></div>
      <?php endif; ?>

      <form method="POST" action="" data-loading id="loginForm">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">

        <div class="form-group">
          <label for="email">Email address</label>
          <input id="email" type="email" name="email" inputmode="email" class="form-control"
                 placeholder="Enter your email" required autocomplete="username" autocapitalize="none" spellcheck="false"
                 value="<?= e(is_string($_POST['email'] ?? null) ? $_POST['email'] : '') ?>">
        </div>

        <div class="form-group">
          <label for="password">Password</label>
          <div class="input-with-icon-wrap auth-password-field">
            <input id="password" type="password" name="password" class="form-control"
                   placeholder="Enter your password" required autocomplete="current-password">
            <button type="button" class="password-toggle-btn" id="passwordToggleBtn" onclick="togglePasswordVisibility('password', this)" title="Show password" aria-label="Show password" aria-controls="password" aria-pressed="false">
              <span class="eye-open" style="display:inline-flex;align-items:center;"><?= svgIcon('eye', 18) ?></span>
              <span class="eye-closed" style="display:none;align-items:center;"><?= svgIcon('eye-off', 18) ?></span>
            </button>
          </div>
        </div>

        <div class="auth-recovery">
          <a href="<?= BASE_URL ?>/forgot-password.php" class="auth-forgot-link">Forgot password?</a>
        </div>

        <button type="submit" class="btn btn-primary btn-full btn-lg" id="loginBtn" data-loading-text="Signing in...">Sign In</button>
      </form>

      <?php if (GOOGLE_OAUTH_ENABLED): ?>
      <div class="auth-divider">
        <hr style="flex:1;border:none;border-top:1px solid var(--border)">
        <span style="padding:0 1rem;color:var(--text-muted);font-size:.875rem">OR</span>
        <hr style="flex:1;border:none;border-top:1px solid var(--border)">
      </div>

      <a href="<?= BASE_URL ?>/google_login.php" class="btn-google">
        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 48 48"><path fill="#FFC107" d="M43.611 20.083H42V20H24v8h11.303c-1.649 4.657-6.08 8-11.303 8c-6.627 0-12-5.373-12-12s5.373-12 12-12c3.059 0 5.842 1.154 7.961 3.039l5.657-5.657C34.046 6.053 29.268 4 24 4C12.955 4 4 12.955 4 24s8.955 20 20 20s20-8.955 20-20c0-1.341-.138-2.65-.389-3.917z"/><path fill="#FF3D00" d="m6.306 14.691l6.571 4.819C14.655 15.108 18.961 12 24 12c3.059 0 5.842 1.154 7.961 3.039l5.657-5.657C34.046 6.053 29.268 4 24 4C16.318 4 9.656 8.337 6.306 14.691z"/><path fill="#4CAF50" d="M24 44c5.166 0 9.86-1.977 13.409-5.192l-6.19-5.238A11.91 11.91 0 0 1 24 36c-5.222 0-9.654-3.343-11.303-8l-6.571 4.819C9.656 39.663 16.318 44 24 44z"/><path fill="#1976D2" d="M43.611 20.083H42V20H24v8h11.303a12.04 12.04 0 0 1-4.087 5.571l.003-.002l6.19 5.238C36.971 39.205 44 34 44 24c0-1.341-.138-2.65-.389-3.917z"/></svg>
        Sign in with Google
      </a>

      <?php endif; ?>
      <p class="text-center auth-switch">
        Don't have an account? <a href="<?= BASE_URL ?>/register.php" style="font-weight:600">Create one →</a>
      </p>

    </div>
  </div>
</main>

<script>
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
  }
}

</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
