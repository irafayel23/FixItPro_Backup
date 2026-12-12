# Deployment configuration

## Azure Ubuntu VM

Use one Ubuntu 24.04 VM for a pilot with Apache, PHP and local MariaDB. The two phone browsers share one HTTPS origin. Allow HTTPS through the network security group, restrict SSH to the administrator and keep MariaDB on loopback. Use a trusted certificate and redirect HTTP to HTTPS.

1. Install Apache with rewrite enabled, MariaDB, Composer, cron, PHP CLI and Apache PHP with MySQL, curl, mbstring, XML, GD, fileinfo and OpenSSL. Install Tesseract 5 with English data for identity checks. Set the MariaDB time zone to +08:00 and verify that SQL NOW() agrees with PHP in Asia/Manila.
2. Deploy the filtered application release to /var/www/fixitpro. Install locked dependencies with `composer install --no-dev --prefer-dist --optimize-autoloader` as the deployment user. Point the HTTPS virtual host at the release and enable Apache overrides for its access rules. Deny direct web access to vendor, storage, includes, cron and db. Use the private media and logging checks below.
3. Provision /var/lib/fixitpro/private outside the document root with owner www-data and mode 0700. Grant that user write access to the application's storage and assets/uploads directories. Keep code and configuration read-only for www-data. Preserve private files and uploads across releases.
4. On a fresh VM, create an empty utf8mb4 database named skilledworker_backupdb, the schema allowed by the existing configuration. Use a local application account scoped to that database. Import db/install.sql once with an installation account. Set DB_HOST to 127.0.0.1, DB_PORT to 3306, DB_NAME to skilledworker_backupdb and PRIVATE_STORAGE_PATH to /var/lib/fixitpro/private in includes/config.local.php. Set the credentials, production URL, empty BASE_URL for a root install, legal contact and SMTP settings. Verify email delivery before first admin sign-in.
5. From the release directory run `sudo -u www-data php create_first_admin.php` in an interactive terminal. Remove the bootstrap from the deployed web root after use. Check the schema through the administrator System check page.
6. Run `sudo -u www-data php cron/expire_bookings.php` and verify its result. Schedule the following line in /etc/cron.d/fixitpro with a trailing newline.

```cron
*/5 * * * * www-data /usr/bin/php /var/www/fixitpro/cron/expire_bookings.php
```

The optional OCR process retains the explicit activation requirement and checks the local MariaDB data directory /var/lib/mysql. Use `php cron/monitor_identity_queue.php --json` to check dependencies. The separate specific-service quotation cutover remains restricted to the original nonproduction workspace. Keep it disabled on Azure.

Before opening the site to users, verify a complete booking with synthetic accounts on separate networks. Check a new request, acceptance, chat in both directions, travel updates, GPS denial and recovery, manual arrival, completion, cash acknowledgment, review and cancellation. Check that private images are accessible only to authorized participants. Verify email OTP, reset links, any configured Google callback, worker document review and expiry with both browsers closed.

Copy `includes/config.local.example.php` to `includes/config.local.php` and configure local credentials there. The local file is ignored by Git; do not put real credentials, reset tokens, or production customer data in the example file.

## Canonical application URL

Set `APP_ENV` and `APP_URL` in `config.local.php`. `APP_URL` is the trusted **origin only**: scheme, hostname, and optional port. It must not contain an application path, query, or fragment. The install path is configured once in `BASE_URL`.

Production must use HTTPS:

```php
define('APP_ENV', 'production');
define('APP_URL', 'https://app.example.invalid');
define('BASE_URL', '');
```

For an application installed in a subdirectory, keep the path only in `BASE_URL`:

```php
define('APP_ENV', 'production');
define('APP_URL', 'https://app.example.invalid');
define('BASE_URL', '/Skilledworkers2');
```

Local development may explicitly use HTTP with a loopback host:

```php
define('APP_ENV', 'development');
define('APP_URL', 'http://localhost');
define('BASE_URL', '/Skilledworkers2');
```

For an instance using synthetic demonstration records, set the `FIXITPRO_DEMO_MODE`
process environment variable to `true`. The public landing page then labels its
marketplace figures as sample data and its review copy as demonstration content.
The default is off; set the variable only when the displayed data is synthetic.

HTTP is rejected for production and for non-loopback development hosts. A missing, malformed, or path-bearing `APP_URL` prevents password-reset email generation; the browser receives the same non-enumerating response regardless of whether the account exists. Reset email delivery failures do not write message bodies/tokens to the local mail fallback log. Configure a functioning SMTP transport for delivery.

Email-verification and password-reset links use the same trusted URL builder and do not read `HTTP_HOST`, `SERVER_NAME`, `Forwarded`, or `X-Forwarded-Host`. Verification delivery failures leave the account unverified and the signed-in user can retry through the authenticated resend-verification flow. Token-bearing messages are not written to the mail fallback log.

## Google OAuth callback

Google sign-in is enabled only when the client ID/secret are configured and a valid canonical application URL is available. The callback defaults to `APP_URL` + `BASE_URL` + `/google_login.php`. If setting `GOOGLE_REDIRECT_URI` explicitly, it must exactly match that derived URI; arbitrary paths, origins, or request headers are rejected. Register that exact URI in Google Cloud Console as an authorized redirect URI. If Google configuration is missing or invalid, Google sign-in is disabled while password login remains available.

Each Google sign-in start creates one random, session-bound OAuth `state` value that expires after 10 minutes. Starting sign-in again in the same session replaces the previous attempt. A matching callback, including a cancellation/error callback, consumes that attempt; missing, malformed, expired, mismatched, or replayed callbacks are rejected without exchanging a code. The browser must retain the initiating session cookie through the Google redirect.

The callback exchanges the authorization code server-side and reads identity only from Google's fixed v2 userinfo endpoint. The response must contain a numeric-string Google `id`, a valid email, and `verified_email` exactly equal to boolean `true`. Google identities are stored in `users.google_subject`, protected by a unique index, and future sign-ins look up that identifier rather than the profile email. The application does not support self-service account linking: an existing local account with the same email but no stored Google identity is not attached or duplicated; the user must sign in using the existing method. A stored Google identity continues to map to the same local account if its Google profile email changes; the local email is not rewritten.

Before deployment to an existing database, apply [`db/migration_google_identity.sql`](../db/migration_google_identity.sql) to add the nullable identity column and unique index. It does not backfill existing users. Legacy Google-created accounts without a stored provider identity cannot continue with Google sign-in automatically; they must use password recovery with their account email or contact support for a separately verified recovery. New installations must use the canonical [`db/install.sql`](../db/install.sql) in a new, empty database, following [README](../README.md). `db/skilledworkers.sql` and `db/schema_reconciled.sql` are historical snapshots, not installation or live-upgrade instructions. Existing-database migrations require a separate reviewed deployment procedure and backup; agents must never execute them against the live database.

State and provider-identity validation are OAuth safeguards, not a complete authentication security review. Account linking is not implemented; verified-email and stable-identity handling must not be interpreted as Google ID-token validation, because this flow uses the authenticated userinfo response rather than ID tokens.

## Booking logs and private media

Use HTTPS for phone GPS checks. A phone opening a laptop's HTTP LAN address is not a secure browser context for geolocation. Test with synthetic bookings and an HTTPS origin the phone trusts.

Keep PHP `display_errors` off, `log_errors` on and `zend.exception_ignore_args` on. Booking diagnostics record the operation and failure category without request bodies, database messages, credentials, or coordinates. Disable request-body logging at proxies and diagnostics collectors.

In the app's Apache virtual host, use a path-only access format and replace any inherited or duplicate full-request logging for this application. The default combined format includes the query string and Referer; old location clients may still send coordinates in a query string.

```apache
LogFormat "%h %t %m %U %H %>s %b" fixitpro_path_only
CustomLog "logs/fixitpro-access.log" fixitpro_path_only
```

Keep Apache directory overrides enabled for the private upload directories, or configure equivalent deny rules at the server. Verify that direct URLs under `assets/uploads/jobs/`, `assets/uploads/proofs/`, and `assets/uploads/complaints/` are denied while authorized downloads through `api/serve_document.php` work. PHP's development server does not honor `.htaccess`. Keep log access restricted and follow your retention policy for any earlier logs that include query strings.

## Focused URL checks

Run the isolated builder tests with the PHP CLI from the project root:

```powershell
& 'C:\xampp\php\php.exe' 'tests\test_configured_reset_url.php'
& 'C:\xampp\php\php.exe' 'tests\test_auth_url_integration.php'
& 'C:\xampp\php\php.exe' 'tests\test_google_callback_config.php'
& 'C:\xampp\php\php.exe' 'tests\test_google_oauth_state.php'
& 'C:\xampp\php\php.exe' 'tests\test_password_login_regression.php'
```

These tests use synthetic origins/accounts/tokens and isolated temporary data. The authentication and OAuth state suites use a SQLite mock database and a mocked Google transport; the password-login test runs the application handler with a SQLite dialect adapter for its MySQL lockout query. They do not connect to the application database, send real email, or contact Google. They are not MySQL/MariaDB integration tests.
