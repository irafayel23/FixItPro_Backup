<?php
/**
 * FixItPro — Canonical Admin Review Queue & Dashboard Counters
 *
 * Single source of truth for all pending admin counts across:
 *   - admin/dashboard.php
 *   - includes/sidebar.php
 *   - includes/admin_section_nav.php
 *
 * Every query matches the exact WHERE predicate of its corresponding admin list page
 * so sidebar badges, dashboard KPIs, and list views never contradict each other.
 */

require_once __DIR__ . '/worker_identity_checks.php';
require_once __DIR__ . '/classes/SpecificQuoteAccountabilityService.php';
require_once __DIR__ . '/classes/SpecificQuoteSettlementService.php';

function getAdminQueueCounts(PDO $pdo): array
{
    static $cached = null;
    if (is_array($cached)) {
        return $cached;
    }

    $counts = [
        'identity' => 0,
        'credentials' => 0,
        'portfolio' => 0,
        'service_apps' => 0,
        'complaints' => 0,
        'review_reports' => 0,
        'accountability_pending' => 0,
        'accountability_escalated_30d' => 0,
        'settlements_pending' => 0,
        'cancellations_pending' => 0,
        'completion_pending' => 0,
        'account_deletions' => 0,
        'pending_verifications_workers' => 0,
        'total_review_queue' => 0,
    ];

    try {
        $identitySchemaReady = workerIdentityPhase1SchemaReady($pdo);
        $identitySql = "SELECT COUNT(*) FROM worker_verifications x WHERE x.status='pending'"
            . ($identitySchemaReady
                ? " AND (x.submission_group IS NULL OR x.id=(SELECT MIN(y.id) FROM worker_verifications y WHERE y.worker_id=x.worker_id AND y.submission_group=x.submission_group))"
                : '');
        $counts['identity'] = (int)$pdo->query($identitySql)->fetchColumn();
    } catch (Throwable $e) {
        $counts['identity'] = 0;
    }

    try {
        $counts['credentials'] = (int)$pdo->query("SELECT COUNT(*) FROM worker_certifications WHERE status='pending'")->fetchColumn();
    } catch (Throwable $e) {
        $counts['credentials'] = 0;
    }

    try {
        $counts['portfolio'] = (int)$pdo->query("SELECT COUNT(*) FROM portfolio_images WHERE status='pending'")->fetchColumn();
    } catch (Throwable $e) {
        $counts['portfolio'] = 0;
    }

    try {
        $counts['pending_verifications_workers'] = (int)$pdo->query("
            SELECT COUNT(DISTINCT worker_id) FROM (
                SELECT worker_id FROM worker_verifications WHERE status='pending'
                UNION ALL SELECT worker_id FROM worker_certifications WHERE status='pending'
                UNION ALL SELECT worker_id FROM portfolio_images WHERE status='pending'
            ) pending_worker_items
        ")->fetchColumn();
    } catch (Throwable $e) {
        $counts['pending_verifications_workers'] = 0;
    }

    try {
        $counts['service_apps'] = (int)$pdo->query("SELECT COUNT(*) FROM worker_specific_services WHERE approval_status='pending_review'")->fetchColumn();
    } catch (Throwable $e) {
        $counts['service_apps'] = 0;
    }

    try {
        $counts['complaints'] = (int)$pdo->query("SELECT COUNT(*) FROM complaints WHERE status IN ('open','under_review')")->fetchColumn();
    } catch (Throwable $e) {
        $counts['complaints'] = 0;
    }

    try {
        $counts['review_reports'] = (int)$pdo->query("SELECT COUNT(*) FROM review_reports WHERE status='pending'")->fetchColumn();
    } catch (Throwable $e) {
        $counts['review_reports'] = 0;
    }

    try {
        if (SpecificQuoteAccountabilityService::schemaReady($pdo)) {
            $accRow = $pdo->query("
                SELECT
                    SUM(status IN ('reported','disputed')) AS pending_incidents,
                    COUNT(DISTINCT CASE WHEN threshold_action IN ('admin_review','case_updated') AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) THEN user_id END) AS escalated_accounts
                FROM booking_accountability_incidents
            ")->fetch(PDO::FETCH_ASSOC);
            $counts['accountability_pending'] = (int)($accRow['pending_incidents'] ?? 0);
            $counts['accountability_escalated_30d'] = (int)($accRow['escalated_accounts'] ?? 0);
        }
    } catch (Throwable $e) {
        $counts['accountability_pending'] = 0;
        $counts['accountability_escalated_30d'] = 0;
    }

    try {
        if (SpecificQuoteSettlementService::schemaReady($pdo)) {
            $counts['settlements_pending'] = (int)$pdo->query("SELECT COUNT(*) FROM booking_settlements WHERE status IN ('disputed','proposed')")->fetchColumn();
        }
    } catch (Throwable $e) {
        $counts['settlements_pending'] = 0;
    }

    try {
        $hasDeletionTable = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='account_deletion_requests'")->fetchColumn() === 1;
        if ($hasDeletionTable) {
            $counts['account_deletions'] = (int)$pdo->query("SELECT COUNT(*) FROM account_deletion_requests WHERE status='pending'")->fetchColumn();
        }
    } catch (Throwable $e) {
        $counts['account_deletions'] = 0;
    }

    try {
        $counts['cancellations_pending'] = (int)$pdo->query("SELECT COUNT(*) FROM booking_cancellation_cases WHERE state='pending_admin'")->fetchColumn();
        $counts['completion_pending'] = (int)$pdo->query("SELECT COUNT(*) FROM booking_travel_authorizations t
            JOIN bookings b ON b.id=t.booking_id WHERE t.completion_status='disputed'
            AND b.requires_admin_review=1 AND b.status='in_progress'")->fetchColumn();
    } catch (PDOException $error) {
        error_log('Admin case counts unavailable: '.$error->getMessage());
    }

    $counts['total_review_queue'] =
        $counts['cancellations_pending']
        + $counts['completion_pending']
        + $counts['identity']
        + $counts['credentials']
        + $counts['portfolio']
        + $counts['service_apps']
        + $counts['complaints']
        + $counts['review_reports']
        + $counts['accountability_pending']
        + $counts['settlements_pending']
        + $counts['account_deletions'];

    $cached = $counts;
    return $cached;
}
