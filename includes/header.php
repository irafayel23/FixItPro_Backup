<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/notification_workflows.php';
$user = getCurrentUser();
$role = $user['role'] ?? null;
$chatModal = !empty($_GET['modal']) && str_ends_with($_SERVER['SCRIPT_NAME'] ?? '', 'chat.php');
$embeddedTracking = (!empty($trackingModal) || !empty($reviewModal)) && $role === ROLE_CUSTOMER;
$embeddedChat = $chatModal && in_array($role, [ROLE_CUSTOMER, ROLE_WORKER], true);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover, interactive-widget=resizes-content">
    <meta name="theme-color" content="#F8FAFC">
    <meta name="color-scheme" content="light dark">
    <meta name="base-url" content="<?= e(BASE_URL) ?>">
    <?php if ($role): ?><meta name="fixitpro-shell-role" content="<?= e($role) ?>"><?php endif; ?>
    <?php if (!empty($shellModule)): ?><meta name="fixitpro-shell-module" content="<?= e($shellModule) ?>"><?php endif; ?>
    <meta name="description" content="<?= e($pageDescription ?? 'Find and book trusted skilled workers near you for plumbing, electrical, cleaning and more.') ?>">
    <title><?= e(($pageTitle ?? 'Find Skilled Workers') . ' — ' . SITE_NAME) ?></title>
    <?php if ($embeddedTracking || $embeddedChat): ?><base target="_top"><?php endif; ?>
    <script>
        (function() {
            var theme = localStorage.getItem('sw-theme');
            var dark = theme === 'dark';
            document.documentElement.setAttribute('data-theme', dark ? 'dark' : 'light');
            var tc = document.querySelector('meta[name="theme-color"]');
            if (tc) tc.setAttribute('content', dark ? '#0A0D14' : '#F8FAFC');
        })();
    </script>
    <link rel="preload" href="<?= BASE_URL ?>/assets/vendor/fonts/InstrumentSans.ttf" as="font" type="font/ttf" crossorigin>
    <link rel="preload" href="<?= BASE_URL ?>/assets/vendor/fonts/WixMadeforDisplay.ttf" as="font" type="font/ttf" crossorigin>
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/main.css?v=<?= filemtime(__DIR__.'/../assets/css/main.css') ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/enhancements.css?v=<?= filemtime(__DIR__.'/../assets/css/enhancements.css') ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/workflow.css?v=<?= filemtime(__DIR__.'/../assets/css/workflow.css') ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/phase6_foundation.css?v=<?= filemtime(__DIR__.'/../assets/css/phase6_foundation.css') ?>">
    <?php if ($role): ?>
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/dashboard.css?v=<?= filemtime(__DIR__.'/../assets/css/dashboard.css') ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/dashboard-enhancements.css?v=<?= filemtime(__DIR__.'/../assets/css/dashboard-enhancements.css') ?>">
    <?php endif; ?>
    <?php if ($role): ?><link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/shell_navigation.css?v=<?= filemtime(__DIR__.'/../assets/css/shell_navigation.css') ?>"><?php endif; ?>
    <?php if ($role === ROLE_ADMIN): ?><link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/admin_phase4.css?v=<?= filemtime(__DIR__.'/../assets/css/admin_phase4.css') ?>"><?php endif; ?>
    <?php if (!$role): ?><link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/public_auth_phase5.css?v=<?= filemtime(__DIR__.'/../assets/css/public_auth_phase5.css') ?>"><?php endif; ?>
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/sweetalert2/sweetalert2.min.css?v=11.26.26">
    <?php require_once __DIR__ . '/svg_icons.php'; ?>
    <?= $extraHead ?? '' ?>
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/stitch_foundation.css?v=<?= filemtime(__DIR__.'/../assets/css/stitch_foundation.css') ?>">
<script src="<?= BASE_URL ?>/assets/js/work_days.js?v=<?= filemtime(__DIR__.'/../assets/js/work_days.js') ?>"></script>
</head>
<body class="<?= ($embeddedTracking || $embeddedChat) ? 'tracking-embedded' . (!empty($reviewModal) ? ' review-embedded' : '') . ($embeddedChat ? ' chat-embedded' : '') : ($role ? 'has-sidebar has-mobile-nav' : '') ?>">

<div id="shellNavProgress" class="shell-nav-progress" aria-hidden="true"></div>
<?php if ($embeddedTracking || $embeddedChat): ?>
<main class="tracking-embedded-content <?= $embeddedChat ? 'chat-embedded-content' : '' ?>">
<?php elseif (!$role): ?>
<!-- ── Public Navigation ── -->
<a class="skip-link" href="#main-content">Skip to main content</a>
<nav class="public-nav" id="mainNav">
    <div class="nav-container">
        <a href="<?= BASE_URL ?>/" class="nav-logo">
            <img class="brand-logo-original" src="<?= BASE_URL ?>/assets/uploads/FixitProLogo-removebg-preview.png" alt="FixItPro" decoding="async" fetchpriority="high">
        </a>
        <ul class="nav-links" id="navLinks">
            <li><a href="<?= BASE_URL ?>/#services">Services</a></li>
            <li><a href="<?= BASE_URL ?>/#how-it-works">How It Works</a></li>
            <li><a href="<?= BASE_URL ?>/#about">About</a></li>
            <li class="mobile-nav-auth"><a href="<?= BASE_URL ?>/login.php" class="btn btn-ghost btn-sm" style="width:100%;text-align:center;">Log In</a></li>
            <li class="mobile-nav-auth"><a href="<?= BASE_URL ?>/register.php" class="btn btn-primary btn-sm" style="width:100%;text-align:center;">Get Started</a></li>
        </ul>
        <div class="nav-actions">
            <button type="button" class="icon-btn theme-toggle" id="themeToggle" aria-label="Switch to dark theme" aria-pressed="false" title="Toggle theme">
                <svg id="themeIconMoon" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>
                </svg>
                <svg id="themeIconSun" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" style="display:none">
                    <circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.41-1.41M17.66 6.34l1.41-1.41"/>
                </svg>
            </button>
            <a href="<?= BASE_URL ?>/login.php" class="btn btn-ghost">Log In</a>
            <a href="<?= BASE_URL ?>/register.php" class="btn btn-primary">Get Started</a>
        </div>
        <button type="button" class="nav-toggle" id="navToggle" aria-label="Toggle menu" aria-controls="navLinks" aria-expanded="false">
            <span></span><span></span><span></span>
        </button>
    </div>
</nav>
<?php else: ?>
<!-- ── Dashboard: Sidebar + Top Bar ── -->
<a href="#main-content" class="skip-link">Skip to main content</a>
<?php include __DIR__ . '/sidebar.php'; ?>
<div class="dashboard-wrapper">
    <header class="topbar">
        <div class="topbar-location"><button type="button" class="sidebar-toggle" id="sidebarToggle" aria-label="Open menu" aria-controls="sidebar" aria-expanded="false">
            <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/>
            </svg>
        </button><span class="location-chip"><?= svgIcon('pin', 16) ?> Bacolod City</span></div>
        <div class="topbar-right">
            <?php
            $unread = 0;
            $latestNotificationId = 0;
            if ($user) {
                $stmt = getDB()->prepare('SELECT COALESCE(SUM(CASE WHEN is_read=0 THEN 1 ELSE 0 END), 0) AS unread_count, COALESCE(MAX(id), 0) AS latest_id FROM notifications WHERE user_id=? AND ' . visibleNotificationPredicate());
                $stmt->execute([(int)$user['id']]);
                $notifMeta = $stmt->fetch(PDO::FETCH_ASSOC);
                $unread = (int)($notifMeta['unread_count'] ?? 0);
                $latestNotificationId = (int)($notifMeta['latest_id'] ?? 0);
            }
            ?>
            <button type="button" class="icon-btn notif-btn" id="notifBtn" aria-haspopup="dialog" aria-expanded="false" aria-label="Notifications<?= $unread > 0 ? ' (' . $unread . ' unread)' : '' ?>">
                <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/>
                </svg>
                <span class="notif-badge" id="notifBadge" style="<?= $unread > 0 ? '' : 'display:none;' ?>"><?= $unread ?></span>
            </button>
            <button type="button" class="icon-btn theme-toggle" id="themeToggle" aria-label="Switch to dark theme" aria-pressed="false" title="Toggle theme">
                <svg id="themeIconMoon" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>
                </svg>
                <svg id="themeIconSun" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" style="display:none">
                    <circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.41-1.41M17.66 6.34l1.41-1.41"/>
                </svg>
            </button>
            <div class="user-chip">
                <div class="user-avatar-sm"><?= strtoupper(substr($user['name'] ?? 'U', 0, 1)) ?></div>
                <span><?= e(explode(' ', $user['name'] ?? '')[0]) ?></span>
                <a href="<?= BASE_URL ?>/logout.php" class="logout-link" title="Logout" aria-label="Logout">
                    <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>
                    </svg>
                </a>
            </div>
        </div>
    </header>
<?php endif; ?>

<script src="<?= BASE_URL ?>/assets/js/app.js?v=<?= filemtime(__DIR__.'/../assets/js/app.js') ?>" defer></script>
<?php if ($role && !$embeddedTracking && !$embeddedChat): ?>
<script src="<?= BASE_URL ?>/assets/js/shell_navigation.js?v=<?= filemtime(__DIR__.'/../assets/js/shell_navigation.js') ?>" defer></script>
<?php endif; ?>
<script src="<?= BASE_URL ?>/assets/vendor/sweetalert2/sweetalert2.all.min.js?v=11.26.26" defer></script>
<script>
// Global Image Lightbox
function viewImage(url, title = 'Image View') {
    if (typeof Swal !== 'undefined') {
        Swal.fire({
            title: title,
            imageUrl: url,
            imageAlt: title,
            width: 'auto',
            padding: '1em',
            background: 'var(--bg-card)',
            color: 'var(--text-primary)',
            showConfirmButton: false,
            showCloseButton: true,
            showClass: {
                popup: 'swal2-modal-scale-in',
                backdrop: 'swal2-backdrop-smooth-in'
            },
            hideClass: {
                popup: 'swal2-modal-scale-out',
                backdrop: 'swal2-backdrop-smooth-out'
            },
            customClass: {
                image: 'swal2-lightbox-img'
            }
        });
    } else {
        window.open(url, '_blank');
    }
}
</script>
<style>
.swal2-lightbox-img { max-height: 80vh !important; object-fit: contain; border-radius: var(--radius-md); }
</style>
<script>
window.APP_BASE_URL = <?= json_encode(BASE_URL, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
</script>
<?php if ($role): ?>
<script>
window.APP_CSRF_TOKEN = <?= json_encode(csrf()) ?>;
window.APP_USER_ROLE = <?= json_encode($role) ?>;
</script>
<?php if (!$embeddedTracking): ?>
<script>
window.FIXITPRO_NOTIFICATIONS = <?= json_encode(['latest_id' => $latestNotificationId]) ?>;
</script>
<script src="<?= BASE_URL ?>/assets/js/notification_center.js?v=<?= filemtime(__DIR__ . '/../assets/js/notification_center.js') ?>" defer></script>
<?php endif; ?>
<?php endif; ?>
<?php if ($role && !$embeddedTracking && !$embeddedChat): ?>
    <main class="dashboard-main" id="main-content" tabindex="-1">
        <?php include __DIR__ . '/context_navigation.php'; ?>
        <?php if ($user && empty($user['email_verified_at']) && $role !== 'admin'): ?>
        <div class="alert alert-warning alert-persistent" role="alert" style="margin:0 0 1rem;display:flex;align-items:center;justify-content:space-between;gap:1rem;flex-wrap:wrap;">
            <div>Please verify your email before booking or going online.</div>
            <form method="POST" action="<?= BASE_URL ?>/resend-verification.php" style="margin:0">
                <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                <button type="submit" class="btn btn-sm btn-primary">Resend verification email</button>
            </form>
        </div>
        <?php endif; ?>
<?php endif; ?>
