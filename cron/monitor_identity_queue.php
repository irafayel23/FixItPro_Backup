<?php
/**
 * FixItPro — Worker Identity OCR Queue & Health Monitor
 *
 * Provides real-time operational metrics for identity verification backlog,
 * OCR pipeline health, automated check findings, dependency readiness,
 * and background scheduler execution.
 *
 * Privacy Invariant:
 * Strictly outputs aggregate counts and health indicators.
 * NEVER outputs personal names, email addresses, submission hashes, or OCR text.
 *
 * Usage:
 *   php cron/monitor_identity_queue.php [--json] [--database=<name>]
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "FATAL: CLI-only execution is permitted.\n");
    exit(2);
}

require_once __DIR__ . '/../includes/config.php';

$asJson = in_array('--json', $argv, true);
$targetDb = DB_NAME;

foreach ($argv as $arg) {
    if (str_starts_with($arg, '--database=')) {
        $targetDb = substr($arg, 11);
    }
}

// Only allow the isolated duplicate database or authorized test schema (never skilledworkers)
$allowedDbs = ['skilledworker_backupdb', 'skilledworker_backupdb_test'];
if (!in_array($targetDb, $allowedDbs, true)) {
    fwrite(STDERR, "FATAL: Unauthorized target database: {$targetDb}\n");
    exit(2);
}

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . $targetDb . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    $actualDb = $pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($actualDb !== $targetDb || $actualDb === 'skilledworkers') {
        throw new RuntimeException('Database identity mismatch.');
    }
} catch (Throwable $e) {
    fwrite(STDERR, "FATAL: Database connection failed.\n");
    exit(1);
}

// 1. Dependency checks
$gdAvailable = extension_loaded('gd') && function_exists('imagecreatefromjpeg') && function_exists('imagecreatefrompng');
$tesseractPath = PHP_OS_FAMILY === 'Linux' ? '/usr/bin/tesseract' : 'C:\\Program Files\\Tesseract-OCR\\tesseract.exe';
$tesseractAvailable = is_file($tesseractPath);
$tessdataAvailable = PHP_OS_FAMILY === 'Linux'
    ? is_file('/usr/share/tesseract-ocr/5/tessdata/eng.traineddata')
    : is_file('C:\\Program Files\\Tesseract-OCR\\tessdata\\eng.traineddata');

$tesseractVersion = 'unavailable';
if ($tesseractAvailable) {
    $verOutput = @shell_exec('"' . $tesseractPath . '" --version 2>&1');
    if ($verOutput && preg_match('/tesseract\s+([v0-9.]+)/i', $verOutput, $m)) {
        $tesseractVersion = $m[1];
    }
}

// 2. Precheck tables check
$precheckTableExists = (int)$pdo->query("
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'worker_identity_prechecks'
")->fetchColumn() === 1;

// 3. Queue metrics
$metrics = [
    'timestamp' => date('Y-m-d H:i:s'),
    'database' => $targetDb,
    'dependencies' => [
        'php_gd' => $gdAvailable ? 'ok' : 'missing',
        'tesseract_executable' => $tesseractAvailable ? 'ok' : 'missing',
        'tesseract_version' => $tesseractVersion,
        'english_data' => $tessdataAvailable ? 'ok' : 'missing',
        'database_connection' => 'ok',
        'precheck_tables' => $precheckTableExists ? 'ok' : 'missing',
    ],
    'queue' => [
        'total_pending_verifications' => 0,
        'not_checked' => 0,
        'ready_for_review' => 0,
        'needs_resubmission' => 0,
        'currently_processing' => 0,
        'stale_processing' => 0,
    ],
    'advisory_summary' => [
        'inconclusive_names' => 0,
        'name_matches' => 0,
        'name_mismatches' => 0,
        'quality_warnings' => 0,
        'processing_failures' => 0,
        'duplicate_signals' => 0,
    ],
    'scheduler' => [
        'concurrency_lock_held' => false,
        'last_log_entry' => null,
    ],
];

if ($precheckTableExists) {
    // Pending groups
    $pendingTotal = (int)$pdo->query("
        SELECT COUNT(DISTINCT worker_id, submission_group)
        FROM worker_verifications
        WHERE status = 'pending' AND submission_group IS NOT NULL
    ")->fetchColumn();
    $metrics['queue']['total_pending_verifications'] = $pendingTotal;

    // Status breakdown in worker_identity_prechecks
    $statusRows = $pdo->query("
        SELECT p.status, COUNT(*) as cnt
        FROM worker_identity_prechecks p
        JOIN worker_verifications v ON v.worker_id = p.worker_id AND v.submission_group = p.submission_group
        WHERE v.status = 'pending'
        GROUP BY p.status
    ")->fetchAll();

    foreach ($statusRows as $r) {
        if ($r['status'] === 'ready_for_review') $metrics['queue']['ready_for_review'] = (int)$r['cnt'];
        elseif ($r['status'] === 'needs_resubmission') $metrics['queue']['needs_resubmission'] = (int)$r['cnt'];
        elseif ($r['status'] === 'processing') $metrics['queue']['currently_processing'] = (int)$r['cnt'];
    }

    $metrics['queue']['not_checked'] = max(0, $pendingTotal - (
        $metrics['queue']['ready_for_review'] +
        $metrics['queue']['needs_resubmission'] +
        $metrics['queue']['currently_processing']
    ));

    // Stale processing (> 10 minutes)
    $staleCount = (int)$pdo->query("
        SELECT COUNT(*)
        FROM worker_identity_prechecks
        WHERE status = 'processing' AND updated_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE)
    ")->fetchColumn();
    $metrics['queue']['stale_processing'] = $staleCount;

    // Advisory findings summary
    $advRows = $pdo->query("
        SELECT
            SUM(name_comparison = 'inconclusive') as inc_names,
            SUM(name_comparison = 'match') as match_names,
            SUM(name_comparison = 'mismatch') as mis_names,
            SUM(possible_duplicate = 1) as duplicates,
            SUM(JSON_EXTRACT(image_quality_results, '$.front.status') = 'warning'
                OR JSON_EXTRACT(image_quality_results, '$.back.status') = 'warning') as quality_warns,
            SUM(JSON_UNQUOTE(JSON_EXTRACT(ocr_results, '$.automated_checks.recommendation')) = 'processing_failed') as proc_fails
        FROM worker_identity_prechecks
    ")->fetch();

    if ($advRows) {
        $metrics['advisory_summary']['inconclusive_names'] = (int)($advRows['inc_names'] ?? 0);
        $metrics['advisory_summary']['name_matches'] = (int)($advRows['match_names'] ?? 0);
        $metrics['advisory_summary']['name_mismatches'] = (int)($advRows['mis_names'] ?? 0);
        $metrics['advisory_summary']['duplicate_signals'] = (int)($advRows['duplicates'] ?? 0);
        $metrics['advisory_summary']['quality_warnings'] = (int)($advRows['quality_warns'] ?? 0);
        $metrics['advisory_summary']['processing_failures'] = (int)($advRows['proc_fails'] ?? 0);
    }
}

// 4. Lock and log check
$lockName = $targetDb === 'skilledworker_backupdb' ? 'fixitpro_backup_identity_ocr' : 'fixitpro_identity_ocr_rehearsal';
$lockStatus = (int)$pdo->query("SELECT IS_FREE_LOCK('{$lockName}')")->fetchColumn();
$metrics['scheduler']['concurrency_lock_held'] = ($lockStatus === 0);

$logFile = PHP_OS_FAMILY === 'Linux'
    ? PRIVATE_STORAGE_PATH . '/ocr_scheduler.log'
    : 'C:\\xampp\\logs\\fixitpro_backup\\ocr_scheduler.log';
if (!is_file($logFile)) {
    $logFile = __DIR__ . '/ocr_scheduler.log';
}
if (is_file($logFile)) {
    $lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines) {
        $lastLines = array_slice($lines, -3);
        $metrics['scheduler']['last_log_entry'] = implode(' | ', $lastLines);
    }
}

// Determine overall status
$allDepsOk = $gdAvailable && $tesseractAvailable && $tessdataAvailable && $precheckTableExists;
$metrics['healthy'] = $allDepsOk && ($metrics['queue']['stale_processing'] === 0);

if ($asJson) {
    echo json_encode($metrics, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
} else {
    echo "==========================================================\n";
    echo "FixItPro — Worker Identity OCR Queue & Health Monitor\n";
    echo "Timestamp: {$metrics['timestamp']} | Database: {$targetDb}\n";
    echo "==========================================================\n";
    echo "\n[Dependencies]\n";
    echo "  PHP GD Extension:       " . strtoupper($metrics['dependencies']['php_gd']) . "\n";
    echo "  Tesseract Executable:   " . strtoupper($metrics['dependencies']['tesseract_executable']) . " ({$tesseractVersion})\n";
    echo "  English Traineddata:    " . strtoupper($metrics['dependencies']['english_data']) . "\n";
    echo "  Precheck Tables:        " . strtoupper($metrics['dependencies']['precheck_tables']) . "\n";

    echo "\n[Queue & Backlog]\n";
    echo "  Total Pending Applications: " . $metrics['queue']['total_pending_verifications'] . "\n";
    echo "  - Ready for Review:         " . $metrics['queue']['ready_for_review'] . "\n";
    echo "  - Needs Resubmission:       " . $metrics['queue']['needs_resubmission'] . "\n";
    echo "  - Unprocessed (Not Checked):" . $metrics['queue']['not_checked'] . "\n";
    echo "  - Currently Processing:     " . $metrics['queue']['currently_processing'] . "\n";
    echo "  - Stale (>10m Timeout):     " . $metrics['queue']['stale_processing'] . "\n";

    echo "\n[Advisory Heuristics Summary]\n";
    echo "  Name Comparison:        {$metrics['advisory_summary']['name_matches']} match, {$metrics['advisory_summary']['inconclusive_names']} inconclusive, {$metrics['advisory_summary']['name_mismatches']} mismatch\n";
    echo "  Quality Warnings:       {$metrics['advisory_summary']['quality_warnings']}\n";
    echo "  Duplicate Signals:      {$metrics['advisory_summary']['duplicate_signals']}\n";
    echo "  Processing Failures:    {$metrics['advisory_summary']['processing_failures']}\n";

    echo "\n[Scheduler Health]\n";
    echo "  Advisory Lock Held:     " . ($metrics['scheduler']['concurrency_lock_held'] ? "YES (Active run)" : "NO (Idle)") . "\n";
    if ($metrics['scheduler']['last_log_entry']) {
        echo "  Last Execution Log:     " . $metrics['scheduler']['last_log_entry'] . "\n";
    }

    echo "\n[Overall Status]: " . ($metrics['healthy'] ? "OPERATIONAL (HEALTHY)" : "WARNING / ATTENTION NEEDED") . "\n";
    echo "==========================================================\n";
}

exit($metrics['healthy'] ? 0 : 1);

