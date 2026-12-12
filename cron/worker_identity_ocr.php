<?php
/**
 * FixItPro — Worker Identity OCR & Automated Advisory Checks Runner
 * CLI-only batch execution with strict database verification and concurrency protection.
 *
 * Supported modes:
 *   --test        : Isolated test mode (OCR extraction on fixitpro_identity_phase1_test)
 *   --checks-test : Isolated test mode (Advisory checks on fixitpro_identity_phase1_test)
 *   --rehearsal   : Isolated production-equivalent pipeline on fixitpro_identity_phase1_test
 *   --production  : Duplicate environment batch pipeline (bound to DB_NAME, never skilledworkers)
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "FATAL: CLI-only execution is permitted.\n");
    exit(2);
}

$mode = $argv[1] ?? '';
$allowedModes = ['--test', '--checks-test', '--rehearsal', '--production'];
if (!in_array($mode, $allowedModes, true)) {
    fwrite(STDERR, "Usage: php cron/worker_identity_ocr.php [--test | --checks-test | --rehearsal | --production] [--worker-id=<id> --group=<hash>]\n");
    exit(2);
}

// Optional targeted single-submission scope
$scopedWorkerId = null;
$scopedGroup = null;

for ($i = 2; $i < $argc; $i++) {
    $arg = $argv[$i];
    if (str_starts_with($arg, '--worker-id=')) {
        $scopedWorkerId = (int)substr($arg, 12);
    } elseif ($arg === '--worker-id' && isset($argv[$i + 1])) {
        $scopedWorkerId = (int)$argv[++$i];
    } elseif (str_starts_with($arg, '--group=')) {
        $scopedGroup = trim(substr($arg, 8));
    } elseif (str_starts_with($arg, '--submission-group=')) {
        $scopedGroup = trim(substr($arg, 19));
    } elseif (($arg === '--group' || $arg === '--submission-group') && isset($argv[$i + 1])) {
        $scopedGroup = trim($argv[++$i]);
    } else {
        fwrite(STDERR, "Unrecognized argument: {$arg}\n");
        exit(2);
    }
}

if ($scopedWorkerId !== null || $scopedGroup !== null) {
    if ($scopedWorkerId === null || $scopedWorkerId <= 0 || empty($scopedGroup) || !preg_match('/^[a-f0-9]{32}$/i', $scopedGroup)) {
        fwrite(STDERR, "FATAL: Targeted execution requires valid --worker-id=<positive int> and --group=<32-char hex hash>.\n");
        exit(2);
    }
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/worker_identity_ocr.php';
require_once __DIR__ . '/../includes/worker_identity_checks.php';

// 1. Database connection configuration strictly bound by mode (never skilledworkers)
if ($mode === '--production') {
    $database = DB_NAME;
    if (!is_string($database) || $database !== 'skilledworker_backupdb') {
        fwrite(STDERR, "FATAL: Duplicate OCR runner refuses to run against unauthorized database.\n");
        exit(2);
    }
    $lockName = 'fixitpro_backup_identity_ocr';

    // Guard: Batch execution remains disabled until explicitly authorized for this duplicate
    $activated = getenv('FIXITPRO_BACKUP_OCR_ACTIVATED');
    if ($activated !== '1' && PHP_OS_FAMILY === 'Windows') {
        $userEnv = @shell_exec('reg query "HKCU\Environment" /v FIXITPRO_BACKUP_OCR_ACTIVATED 2>NUL');
        if ($userEnv && preg_match('/FIXITPRO_BACKUP_OCR_ACTIVATED\s+REG_\w+\s+1/i', $userEnv)) {
            $activated = '1';
            putenv('FIXITPRO_BACKUP_OCR_ACTIVATED=1');
        }
    }
    if ($activated !== '1') {
        fwrite(STDERR, "OCR runner is staged but not activated. Explicit owner authorization required (FIXITPRO_BACKUP_OCR_ACTIVATED=1).\n");
        exit(3);
    }
} else {
    // Test and rehearsal modes are strictly bound to isolated test schema
    $database = 'fixitpro_identity_phase1_test';
    $lockName = $mode === '--rehearsal' ? 'fixitpro_identity_ocr_rehearsal' : 'fixitpro_identity_phase1_ocr_test';
}

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . $database . ';charset=utf8mb4',
    DB_USER,
    DB_PASS,
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]
);

// 2. Strict identity verification of connected database
$identity = $pdo->query('SELECT DATABASE() db, @@port port, @@datadir dir')->fetch();
$expectedDirectory = PHP_OS_FAMILY === 'Linux'
    ? rtrim($identity['dir'], '/') === '/var/lib/mysql'
    : strcasecmp(rtrim(str_replace('/', '\\', $identity['dir']), '\\'), 'C:\\xampp\\mysql\\data') === 0;
if ($identity['db'] !== $database || $identity['db'] === 'skilledworkers' || (int)$identity['port'] !== (int)DB_PORT
    || !$expectedDirectory) {
    throw new RuntimeException("Database identity check failed. Refusing execution against: {$identity['db']}");
}

// 3. Tesseract executable verification
$exe = PHP_OS_FAMILY === 'Linux' ? '/usr/bin/tesseract' : 'C:\\Program Files\\Tesseract-OCR\\tesseract.exe';
if (!is_file($exe)) {
    throw new RuntimeException('Tesseract executable is unavailable at ' . $exe);
}

// 4. Non-blocking exclusive concurrency lock
$locked = (int)$pdo->query("SELECT GET_LOCK('{$lockName}', 0)")->fetchColumn();
if ($locked !== 1) {
    fwrite(STDERR, "Another OCR batch is currently running. Exiting.\n");
    exit(0);
}

try {
    $results = [];

    // ── Pipeline Stage 1: OCR Extraction ──
    if ($mode === '--test' || $mode === '--rehearsal' || $mode === '--production') {
        $whereSql = "WHERE v.status = 'pending' AND v.submission_group IS NOT NULL
              AND v.document_type IN ('Philippine Passport', 'Philippine National ID', \"Driver's License\", 'PRC Professional ID', 'UMID')
              AND (p.status IS NULL OR p.status = 'pending'
                   OR (p.status = 'processing' AND (p.updated_at IS NULL
                       OR p.updated_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE))))";
        $ocrParams = [];
        if ($scopedWorkerId !== null && $scopedGroup !== null) {
            $whereSql .= " AND v.worker_id = :scoped_worker_id AND v.submission_group = :scoped_group";
            $ocrParams['scoped_worker_id'] = $scopedWorkerId;
            $ocrParams['scoped_group'] = $scopedGroup;
        }

        $ocrStmt = $pdo->prepare("
            SELECT v.worker_id, v.submission_group, p.status, p.updated_at
            FROM worker_verifications v
            LEFT JOIN worker_identity_prechecks p ON p.worker_id = v.worker_id AND p.submission_group = v.submission_group
            {$whereSql}
            GROUP BY v.worker_id, v.submission_group, p.status, p.updated_at
            HAVING SUM(v.evidence_kind = 'front') >= 1 AND SUM(v.evidence_kind = 'selfie') >= 1
            ORDER BY MIN(v.id) LIMIT " . ($scopedWorkerId !== null ? "1" : "20") . "
        ");
        $ocrStmt->execute($ocrParams);
        $ocrGroups = $ocrStmt->fetchAll();

        $ocrCounts = ['processed' => 0, 'skipped' => 0, 'failed' => 0];
        foreach ($ocrGroups as $group) {
            $state = $group['status'];
            if ($state === 'ready_for_review' || $state === 'needs_resubmission') {
                $ocrCounts['skipped']++;
                continue;
            }
            if ($state === 'processing' && $group['updated_at'] !== null
                && strtotime($group['updated_at']) > time() - 600) {
                $ocrCounts['skipped']++;
                continue;
            }

            try {
                if ($state === null || $state === 'pending') {
                    recordWorkerIdentityPrecheck($pdo, (int)$group['worker_id'], $group['submission_group'], 'processing');
                }
                processWorkerIdentityOcr($pdo, (int)$group['worker_id'], $group['submission_group'], $exe);
                $ocrCounts['processed']++;
            } catch (Throwable $error) {
                // Privacy protection: log only class name; never log OCR text, filenames, or person names
                error_log('Worker identity OCR batch item failed: ' . get_class($error));
                $ocrCounts['failed']++;
            }
        }
        $results['ocr'] = $ocrCounts;
    }

    // ── Pipeline Stage 2: Automated Advisory Checks ──
    if ($mode === '--checks-test' || $mode === '--rehearsal' || $mode === '--production') {
        $checkWhereSql = "WHERE p.status IN ('ready_for_review', 'needs_resubmission') AND p.ocr_results IS NOT NULL
              AND JSON_EXTRACT(p.ocr_results, '$.automated_checks.version') IS NULL
              AND EXISTS (SELECT 1 FROM worker_verifications v WHERE v.worker_id = p.worker_id
                  AND v.submission_group = p.submission_group AND v.status = 'pending')
              AND NOT EXISTS (SELECT 1 FROM worker_verifications v WHERE v.worker_id = p.worker_id
                  AND v.submission_group = p.submission_group AND v.status <> 'pending')";
        $checkParams = [];
        if ($scopedWorkerId !== null && $scopedGroup !== null) {
            $checkWhereSql .= " AND p.worker_id = :scoped_worker_id AND p.submission_group = :scoped_group";
            $checkParams['scoped_worker_id'] = $scopedWorkerId;
            $checkParams['scoped_group'] = $scopedGroup;
        }

        $checkStmt = $pdo->prepare("
            SELECT p.worker_id, p.submission_group
            FROM worker_identity_prechecks p
            {$checkWhereSql}
            ORDER BY p.id LIMIT " . ($scopedWorkerId !== null ? "1" : "20") . "
        ");
        $checkStmt->execute($checkParams);
        $checkGroups = $checkStmt->fetchAll();

        $checkCounts = ['processed' => 0, 'skipped' => 0, 'failed' => 0];
        foreach ($checkGroups as $group) {
            try {
                if (runWorkerIdentityAutomatedChecks($pdo, (int)$group['worker_id'], $group['submission_group'])) {
                    $checkCounts['processed']++;
                } else {
                    $checkCounts['skipped']++;
                }
            } catch (Throwable $error) {
                // Privacy protection: log only class name
                error_log('Worker identity checks batch item failed: ' . get_class($error));
                $checkCounts['failed']++;
            }
        }
        $results['checks'] = $checkCounts;
    }

    if ($scopedWorkerId !== null && $scopedGroup !== null) {
        $results['target'] = [
            'worker_id' => $scopedWorkerId,
            'submission_group' => $scopedGroup,
        ];
    }

    $jsonOutput = json_encode($results, JSON_THROW_ON_ERROR) . "\n";
    echo $jsonOutput;

    // Direct logging when executed via windowless php-win.exe (isolated duplicate log path)
    if ($mode === '--production' && (str_contains(PHP_BINARY, 'php-win') || getenv('FIXITPRO_DIRECT_LOG') === '1')) {
        $logFile = PHP_OS_FAMILY === 'Linux'
            ? PRIVATE_STORAGE_PATH . '/ocr_scheduler.log'
            : 'C:\\xampp\\logs\\fixitpro_backup\\ocr_scheduler.log';
        if (!is_dir(dirname($logFile))) {
            @mkdir(dirname($logFile), 0777, true);
        }
        $logEntry = '[' . date('D m/d/Y  g:i:s.v') . "] Starting FixItPro Backup OCR Batch \n"
                  . $jsonOutput
                  . '[' . date('D m/d/Y  g:i:s.v') . "] Completed with exit code 0 \n";
        @file_put_contents($logFile, $logEntry, FILE_APPEND);
    }
} finally {
    $pdo->query("SELECT RELEASE_LOCK('{$lockName}')");
}
