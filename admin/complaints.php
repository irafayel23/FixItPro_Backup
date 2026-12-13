<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/admin_enforcement.php';
requireLogin(ROLE_ADMIN);
require_once __DIR__ . '/../includes/booking_cancellation_view.php';
require_once __DIR__ . '/../includes/classes/PaymentAcknowledgmentService.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteAccountabilityService.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteSettlementService.php';
$pdo = getDB();

// Preserve the legacy accountability GET route while keeping its POST actions compatible.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && (($_GET['tab'] ?? '') === 'accountability')) {
    redirect('/admin/accountability.php');
}

// ── Tab Selection ───────────────────────────────────────────
$currentTab = $_GET['tab'] ?? 'complaints';
$cancellationInstalled = BookingCancellation::installed($pdo);
$accountabilityInstalled = SpecificQuoteAccountabilityService::schemaReady($pdo);
$allowedTabs = ['complaints', 'reports', 'low_ratings'];
if ($cancellationInstalled) $allowedTabs[] = 'cancellations';
if ($accountabilityInstalled) $allowedTabs[] = 'accountability';
if (!in_array($currentTab, $allowedTabs, true)) {
    $currentTab = 'complaints';
}

$success = '';
$error = '';
$statusFilter = $_GET['status'] ?? '';
$search = trim($_GET['q'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = ITEMS_PER_PAGE;

// ── Handle Actions ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    verifyCsrf();
    $action = $_POST['action'] ?? '';

    // 1. Complaint Status Update
    if ($action === 'update_status') {
        $cid = (int)($_POST['complaint_id'] ?? 0);
        $newStatus  = $_POST['status'] ?? 'open';
        $adminNotes = trim($_POST['admin_notes'] ?? '');
        $allowed    = ['open','under_review','upheld','not_upheld','resolved','dismissed'];
        if ($cid <= 0 || !in_array($newStatus, $allowed, true) || (in_array($newStatus, ['upheld','not_upheld','resolved','dismissed'], true) && $adminNotes === '')) {
            $error = 'Choose a valid status and provide resolution rationale notes for finalized decisions.';
        } else {
            try {
                $pdo->beginTransaction();
                $beforeStmt = $pdo->prepare('SELECT status,admin_notes,complaint_type,dispute_scope,complainant_id,against_id,booking_id FROM complaints WHERE id=? FOR UPDATE');
                $beforeStmt->execute([$cid]);
                $before = $beforeStmt->fetch();
                if (!$before) {
                    throw new RuntimeException('Complaint not found.');
                }
                $savedNotes = $adminNotes !== '' ? $adminNotes : null;
                $pdo->prepare('UPDATE complaints SET status=?,admin_notes=?,updated_at=NOW() WHERE id=?')->execute([$newStatus, $savedNotes, $cid]);
                recordAdminAudit($pdo, (int)$_SESSION['user_id'], 'complaint.' . $newStatus, 'complaint', $cid, $savedNotes, ['status'=>$before['status'],'admin_notes'=>$before['admin_notes']], ['status'=>$newStatus,'admin_notes'=>$savedNotes]);

                // Only general disputes count toward automatic customer booking restriction.
                // Cash discrepancy reports are reviewed separately without automatic suspension.
                $isGeneralComplaint = (($before['dispute_scope'] ?? 'general') === 'general')
                    && (($before['complaint_type'] ?? '') !== 'cash_discrepancy');
                $userStmt = $pdo->prepare("SELECT u.id, u.role, u.name, u.booking_restricted_until FROM users u JOIN complaints c ON c.against_id = u.id WHERE c.id = ?");
                $userStmt->execute([$cid]);
                $againstUser = $userStmt->fetch();

                if ($isGeneralComplaint && $againstUser && $againstUser['role'] === 'customer') {
                    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM complaints WHERE against_id = ? AND status = 'upheld' AND dispute_scope = 'general' AND complaint_type <> 'cash_discrepancy'");
                    $countStmt->execute([$againstUser['id']]);
                    $upheldCount = (int)$countStmt->fetchColumn();

                    if ($newStatus === 'upheld' && $upheldCount >= 3) {
                        $days = defined('CUSTOMER_DISPUTE_RESTRICTION_DAYS') ? (int)CUSTOMER_DISPUTE_RESTRICTION_DAYS : 30;
                        $restrStmt = $pdo->prepare("UPDATE users SET booking_restricted_until = DATE_ADD(NOW(), INTERVAL ? DAY) WHERE id = ?");
                        $restrStmt->execute([$days, $againstUser['id']]);
                        recordAdminAudit($pdo, (int)$_SESSION['user_id'], 'user.restrict_booking', 'user', $againstUser['id'], "Automatic {$days}-day booking restriction triggered by {$upheldCount} upheld dispute reports.", null, ['booking_restricted_until' => date('Y-m-d H:i:s', strtotime("+{$days} days"))]);
                    } elseif ($before['status'] === 'upheld' && $newStatus !== 'upheld') {
                        // Outcome reversed: if customer now has fewer than 3 upheld complaints, lift the restriction
                        if ($upheldCount < 3 && !empty($againstUser['booking_restricted_until'])) {
                            $restrStmt = $pdo->prepare("UPDATE users SET booking_restricted_until = NULL WHERE id = ?");
                            $restrStmt->execute([$againstUser['id']]);
                            recordAdminAudit($pdo, (int)$_SESSION['user_id'], 'user.lift_restriction_reversed', 'user', $againstUser['id'], "Automatic booking restriction lifted after complaint #{$cid} outcome reversed from upheld to {$newStatus} (remaining upheld disputes: {$upheldCount}).", ['booking_restricted_until' => $againstUser['booking_restricted_until']], ['booking_restricted_until' => null]);
                        }
                    }
                }

                if ($before['status'] !== $newStatus) {
                    $notifyStmt = $pdo->prepare("INSERT INTO notifications(user_id,title,message,type,dedupe_key)
                        VALUES (?,?,?,'complaint',?) ON DUPLICATE KEY UPDATE id=id");
                    foreach (array_unique([(int)$before['complainant_id'], (int)$before['against_id']]) as $participantId) {
                        $notifyStmt->execute([
                            $participantId,
                            'Complaint case updated',
                            "An administrator updated complaint #{$cid} for booking #{$before['booking_id']} to " . str_replace('_', ' ', $newStatus) . '. Sign in to review the case status.',
                            "complaint:{$cid}:admin:{$newStatus}:{$participantId}",
                        ]);
                    }
                }

                $pdo->commit();
                flash('success', 'Complaint #' . $cid . ' updated to ' . ucfirst(str_replace('_', ' ', $newStatus)) . '.');
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = $exception instanceof RuntimeException ? $exception->getMessage() : 'Unable to update this complaint.';
            }
            if (!$error) redirect('/admin/complaints.php?' . http_build_query(['tab'=>'complaints','status'=>$statusFilter,'q'=>$search,'page'=>$page]));
        }
    }

    // 2. Lift Customer Restriction
    elseif ($action === 'lift_restriction') {
        $targetUserId = (int)($_POST['target_user_id'] ?? 0);
        $cid = (int)($_POST['complaint_id'] ?? 0);
        try {
            $res = adminLiftCustomerBookingRestriction($pdo, (int)$_SESSION['user_id'], $targetUserId, trim((string)($_POST['enforcement_reason'] ?? '')), $cid > 0 ? $cid : null);
            flash('success', "Booking restriction for {$res['name']} has been lifted.");
        } catch (Throwable $e) {
            flash('error', $e->getMessage());
        }
        $redir = ['tab'=>'complaints','status'=>$statusFilter,'q'=>$search,'page'=>$page];
        if ($cid > 0) $redir['edit'] = $cid;
        redirect('/admin/complaints.php?' . http_build_query($redir));
    }

    // 2b. Explicit Admin Enforcement Controls (Suspend / Restore / Restrict / Force Offline / Formal Warning)
    elseif (in_array($action, ['suspend_account', 'restore_account', 'restrict_customer', 'force_worker_offline', 'issue_warning'], true)) {
        $targetUserId = (int)($_POST['target_user_id'] ?? 0);
        $cid = (int)($_POST['complaint_id'] ?? 0);
        $bookingIdRef = (int)($_POST['booking_id'] ?? 0);
        $reason = trim((string)($_POST['enforcement_reason'] ?? ''));
        try {
            if ($action === 'suspend_account') {
                $res = adminSuspendOrRestoreAccount($pdo, (int)$_SESSION['user_id'], $targetUserId, true, $reason, $cid > 0 ? $cid : null);
                flash('success', "Account for {$res['name']} has been suspended and logged.");
            } elseif ($action === 'restore_account') {
                $res = adminSuspendOrRestoreAccount($pdo, (int)$_SESSION['user_id'], $targetUserId, false, $reason, $cid > 0 ? $cid : null);
                flash('success', "Account access for {$res['name']} has been restored.");
            } elseif ($action === 'restrict_customer') {
                $days = (int)($_POST['restriction_days'] ?? 7);
                $res = adminRestrictCustomerBooking($pdo, (int)$_SESSION['user_id'], $targetUserId, $days, $reason, $cid > 0 ? $cid : null);
                flash('success', "Customer {$res['name']} restricted from new bookings for {$res['days']} days.");
            } elseif ($action === 'force_worker_offline') {
                $res = adminForceWorkerOffline($pdo, (int)$_SESSION['user_id'], $targetUserId, $reason, $cid > 0 ? $cid : null);
                flash('success', "Worker {$res['name']} has been set offline pending review.");
            } elseif ($action === 'issue_warning') {
                $res = adminIssueFormalWarning($pdo, (int)$_SESSION['user_id'], $targetUserId, $reason, $cid > 0 ? $cid : null, $bookingIdRef > 0 ? $bookingIdRef : null);
                flash('success', "Formal warning sent to {$res['name']} and recorded in audit log.");
            }
        } catch (Throwable $e) {
            flash('error', ($e instanceof DomainException || $e instanceof InvalidArgumentException) ? $e->getMessage() : 'Unable to apply this enforcement action.');
        }
        $redir = ['tab'=>'complaints','status'=>$statusFilter,'q'=>$search,'page'=>$page];
        if ($cid > 0) $redir['edit'] = $cid;
        redirect('/admin/complaints.php?' . http_build_query($redir));
    }

    // 3. Dismiss Review Report
    elseif ($action === 'dismiss_report') {
        $reportId = (int)($_POST['report_id'] ?? 0);
        if ($reportId > 0) {
            $repStmt = $pdo->prepare('SELECT reported_by, review_id FROM review_reports WHERE id = ?');
            $repStmt->execute([$reportId]);
            $repRow = $repStmt->fetch(PDO::FETCH_ASSOC);
            $pdo->prepare('UPDATE review_reports SET status = "dismissed" WHERE id = ?')->execute([$reportId]);
            recordAdminAudit($pdo, (int)$_SESSION['user_id'], 'review_report.dismissed', 'review_report', $reportId, 'Admin dismissed review dispute report.', ['status' => 'pending'], ['status' => 'dismissed']);
            if ($repRow && !empty($repRow['reported_by'])) {
                $reporterId = (int)$repRow['reported_by'];
                $pdo->prepare("INSERT INTO notifications(user_id,title,message,type,dedupe_key) VALUES (?,?,?,'complaint',?) ON DUPLICATE KEY UPDATE id=id")
                    ->execute([$reporterId, 'Review report dismissed', "An administrator reviewed your report (#{$reportId}) and kept the review visible.", "review_report:{$reportId}:dismissed:{$reporterId}"]);
            }
            flash('success', 'Review report dismissed and reporter notified.');
        }
        redirect('/admin/complaints.php?' . http_build_query(['tab'=>'reports','status'=>$_GET['status'] ?? 'pending']));
    }

    elseif ($action === 'resolve_specific_incident' && $accountabilityInstalled) {
        $incId = (int)($_POST['incident_id'] ?? 0);
        $decision = (string)($_POST['decision'] ?? '');
        $notes = (string)($_POST['admin_notes'] ?? '');
        try {
            (new SpecificQuoteAccountabilityService($pdo))->resolveIncident($incId, $decision, $notes);
            flash('success', 'Accountability incident resolved.');
        } catch (Throwable $e) {
            flash('error', $e->getMessage());
        }
        redirect('/admin/accountability.php');
    }

    elseif ($action === 'resolve_specific_settlement' && SpecificQuoteSettlementService::schemaReady($pdo)) {
        $setId = (int)($_POST['settlement_id'] ?? 0);
        $amt = $_POST['approved_amount'] ?? '';
        $notes = (string)($_POST['admin_notes'] ?? '');
        try {
            (new SpecificQuoteSettlementService($pdo))->adminResolveSettlement($setId, $amt, $notes);
            flash('success', 'Disputed cash settlement resolved.');
        } catch (Throwable $e) {
            flash('error', $e->getMessage());
        }
        redirect('/admin/accountability.php');
    }

    // 4. Remove / Hide Review from Report
    elseif ($action === 'remove_review') {
        $reportId = (int)($_POST['report_id'] ?? 0);
        if ($reportId > 0) {
            $stmt = $pdo->prepare('SELECT review_id, reported_by FROM review_reports WHERE id = ?');
            $stmt->execute([$reportId]);
            $repMeta = $stmt->fetch(PDO::FETCH_ASSOC);
            $reviewId = (int)($repMeta['review_id'] ?? 0);
            $reporterId = (int)($repMeta['reported_by'] ?? 0);
            if ($reviewId > 0) {
                $pdo->prepare('UPDATE review_reports SET status = "removed" WHERE id = ?')->execute([$reportId]);
                $pdo->prepare('UPDATE reviews SET is_hidden = 1 WHERE id = ?')->execute([$reviewId]);

                // Recalculate worker average rating from remaining visible reviews
                $wStmt = $pdo->prepare('SELECT worker_id FROM reviews WHERE id = ?');
                $wStmt->execute([$reviewId]);
                $workerUserId = (int)$wStmt->fetchColumn();
                $newAvg = 0.00;
                if ($workerUserId > 0) {
                    require_once __DIR__ . '/../includes/classes/SpecificQuoteReviewService.php';
                    SpecificQuoteReviewService::recalculateWorkerAvgRating($pdo, $workerUserId);
                    $newAvg = (float)$pdo->query("SELECT COALESCE(avg_rating, 0.00) FROM worker_profiles WHERE user_id = $workerUserId")->fetchColumn();
                }

                if ($reporterId > 0) {
                    $pdo->prepare("INSERT INTO notifications(user_id,title,message,type,dedupe_key) VALUES (?,?,?,'complaint',?) ON DUPLICATE KEY UPDATE id=id")
                        ->execute([$reporterId, 'Reported review removed', "An administrator upheld your report (#{$reportId}), hid the review, and updated your rating.", "review_report:{$reportId}:removed:{$reporterId}"]);
                }

                recordAdminAudit($pdo, (int)$_SESSION['user_id'], 'review.removed', 'review', $reviewId, "Admin removed review #{$reviewId} via report #{$reportId}; recalculated worker #{$workerUserId} rating to {$newAvg}.", ['is_hidden' => 0], ['is_hidden' => 1, 'worker_avg_rating' => $newAvg]);
                flash('success', 'Review removed and hidden from public display. Worker rating recalculated and reporter notified.');
            }
        }
        redirect('/admin/complaints.php?' . http_build_query(['tab'=>'reports','status'=>$_GET['status'] ?? 'pending']));
    }

    // 5. Toggle Review Visibility (Direct Low-Rating Moderation)
    elseif ($action === 'toggle_review_hidden') {
        $reviewId = (int)($_POST['review_id'] ?? 0);
        if ($reviewId > 0) {
            $rStmt = $pdo->prepare('SELECT is_hidden, worker_id FROM reviews WHERE id = ?');
            $rStmt->execute([$reviewId]);
            $rev = $rStmt->fetch();
            if ($rev) {
                $newHidden = $rev['is_hidden'] ? 0 : 1;
                $pdo->prepare('UPDATE reviews SET is_hidden = ? WHERE id = ?')->execute([$newHidden, $reviewId]);

                $workerUserId = (int)$rev['worker_id'];
                require_once __DIR__ . '/../includes/classes/SpecificQuoteReviewService.php';
                SpecificQuoteReviewService::recalculateWorkerAvgRating($pdo, $workerUserId);
                $newAvg = (float)$pdo->query("SELECT COALESCE(avg_rating, 0.00) FROM worker_profiles WHERE user_id = $workerUserId")->fetchColumn();

                $actionType = $newHidden ? 'review.hidden' : 'review.unhidden';
                $reasonText = $newHidden ? "Admin hid review #{$reviewId} from public display." : "Admin unhid review #{$reviewId}.";
                recordAdminAudit($pdo, (int)$_SESSION['user_id'], $actionType, 'review', $reviewId, $reasonText, ['is_hidden' => $rev['is_hidden']], ['is_hidden' => $newHidden, 'worker_avg_rating' => $newAvg]);
                flash('success', $newHidden ? "Review #{$reviewId} has been hidden from public display." : "Review #{$reviewId} is now visible.");
            }
        }
        redirect('/admin/complaints.php?' . http_build_query(['tab'=>'low_ratings','rating'=>$_GET['rating'] ?? 'all','visibility'=>$_GET['visibility'] ?? 'all','q'=>$search]));
    }

    else {
        http_response_code(400);
        exit('Invalid complaint or review action.');
    }
}

// ── Count Stats for Header & Badges ─────────────────────────
require_once __DIR__ . '/../includes/classes/SpecificQuoteReviewService.php';
$lowReviewScope = SpecificQuoteReviewService::schemaReady($pdo)
    ? " AND is_published = 1 AND reviewer_role = 'customer'"
    : '';
$unresolvedComplaints = (int)$pdo->query("SELECT COUNT(*) FROM complaints WHERE status IN ('open','under_review')")->fetchColumn();
$pendingReports = (int)$pdo->query("SELECT COUNT(*) FROM review_reports WHERE status = 'pending'")->fetchColumn();
$lowRatingsCount = (int)$pdo->query("SELECT COUNT(*) FROM reviews WHERE rating <= 2{$lowReviewScope}")->fetchColumn();

// ── Tab 1: Booking Complaints Data ──────────────────────────
$complaints = [];
$totalCount = 0;
$totalPages = 1;
$statusCounts = [];
$editing = null;

if ($currentTab === 'complaints') {
    $statusCounts = $pdo->query("SELECT status, COUNT(*) AS cnt FROM complaints GROUP BY status")->fetchAll(\PDO::FETCH_KEY_PAIR);

    $filters = [];
    $params = [];
    if ($statusFilter === 'unresolved') {
        $filters[] = "c.status IN ('open','under_review')";
    } elseif (in_array($statusFilter, ['open','under_review','upheld','not_upheld','resolved','dismissed'], true)) {
        $filters[] = 'c.status=?';
        $params[] = $statusFilter;
    } else {
        $statusFilter = '';
    }
    if ($search !== '') {
        $filters[] = '(c.subject LIKE ? OR c.description LIKE ? OR cu.name LIKE ? OR aw.name LIKE ? OR CAST(c.booking_id AS CHAR) = ?)';
        array_push($params, "%{$search}%", "%{$search}%", "%{$search}%", "%{$search}%", $search);
    }
    $where = $filters ? 'WHERE ' . implode(' AND ', $filters) : '';
    $baseQuery = "
        SELECT c.*,
               COALESCE(cu.name, 'Unknown user') AS complainant_name, cu.email AS complainant_email, COALESCE(cu.role, 'customer') AS complainant_role,
               COALESCE(aw.name, 'Unlinked account') AS against_name, aw.email AS against_email, COALESCE(aw.role, 'worker') AS against_role,
               aw.booking_restricted_until AS against_restricted_until,
               b.scheduled_at, COALESCE(" . BookingPricing::serviceScopeSql('b', 'cat') . ", 'General / Unlinked') AS service, cat.icon
        FROM complaints c
        LEFT JOIN users cu ON c.complainant_id = cu.id
        LEFT JOIN users aw ON c.against_id     = aw.id
        LEFT JOIN bookings b ON c.booking_id   = b.id
        LEFT JOIN categories cat ON b.category_id = cat.id
        $where
    ";
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM complaints c LEFT JOIN users cu ON c.complainant_id=cu.id LEFT JOIN users aw ON c.against_id=aw.id LEFT JOIN bookings b ON c.booking_id=b.id $where");
    $countStmt->execute($params);
    $totalCount = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalCount / $limit));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $limit;
    $complaintsStmt = $pdo->prepare($baseQuery . " ORDER BY c.created_at DESC LIMIT {$limit} OFFSET {$offset}");
    $complaintsStmt->execute($params);
    $complaints = $complaintsStmt->fetchAll();

    if (isset($_GET['edit'])) {
        $stmt = $pdo->prepare("
            SELECT c.*,
                   COALESCE(cu.name, 'Unknown user') AS complainant_name,
                   COALESCE(aw.name, 'Unlinked account') AS against_name, aw.email AS against_email, COALESCE(aw.role, 'worker') AS against_role,
                   aw.id AS against_user_exists,
                   aw.is_active AS against_is_active, aw.booking_restricted_until AS against_restricted_until,
                   wp.is_available AS against_is_available,
                   b.booking_model, b.estimated_labor_cost,
                   " . BookingPricing::displayTotalSql('b') . " AS agreed_amount,
                   b.scheduled_at AS booking_scheduled_at,
                   COALESCE(" . BookingPricing::serviceScopeSql('b', 'cat') . ", 'General / Unlinked') AS service
            FROM complaints c
            LEFT JOIN users cu ON c.complainant_id = cu.id
            LEFT JOIN users aw ON c.against_id = aw.id
            LEFT JOIN worker_profiles wp ON wp.user_id = aw.id
            LEFT JOIN bookings b ON c.booking_id = b.id
            LEFT JOIN categories cat ON b.category_id = cat.id
            WHERE c.id = ?
        ");
        $stmt->execute([(int)$_GET['edit']]);
        $editing = $stmt->fetch();
        if ($editing && ($editing['complaint_type'] ?? '') === 'cash_discrepancy') {
            $editing['payment_record'] = PaymentAcknowledgmentService::getForBooking($pdo, (int)$editing['booking_id']);
            $editing['payment_events'] = PaymentAcknowledgmentService::getEventsForBooking($pdo, (int)$editing['booking_id']);
        }
    }
}

// ── Tab 2: Review Reports Data ──────────────────────────────
$reports = [];
$reportStatusFilter = $_GET['status'] ?? 'pending';
$allowedReportStatus = ['pending', 'dismissed', 'removed'];
if (!in_array($reportStatusFilter, $allowedReportStatus, true)) {
    $reportStatusFilter = 'pending';
}

if ($currentTab === 'reports') {
    $reportStmt = $pdo->prepare("
        SELECT rr.*, r.rating, r.comment, r.created_at AS review_created_at, r.is_hidden,
               review_customer.name AS customer_name,
               review_worker.name AS worker_name,
               reporter.name AS reported_by_name,
               b.id AS booking_id,
               " . BookingPricing::serviceScopeSql('b', 'c') . " AS category_name, c.icon AS category_icon
        FROM review_reports rr
        JOIN reviews r ON r.id = rr.review_id
        JOIN users review_customer ON review_customer.id = r.customer_id
        JOIN users review_worker ON review_worker.id = r.worker_id
        JOIN users reporter ON reporter.id = rr.reported_by
        JOIN bookings b ON b.id = r.booking_id
        LEFT JOIN categories c ON c.id = b.category_id
        WHERE rr.status = ?
        ORDER BY rr.created_at DESC
    ");
    $reportStmt->execute([$reportStatusFilter]);
    $reports = $reportStmt->fetchAll();
}

// ── Tab 3: Low Ratings (<= 2 Stars) Data ───────────────────
$lowReviews = [];
$ratingFilter = $_GET['rating'] ?? 'all';
$visibilityFilter = $_GET['visibility'] ?? 'all';

if ($currentTab === 'low_ratings') {
    $lowFilters = [];
    $lowParams = [];
    if (SpecificQuoteReviewService::schemaReady($pdo)) {
        $lowFilters[] = "r.is_published = 1 AND r.reviewer_role = 'customer'";
    }

    if ($ratingFilter === '1') {
        $lowFilters[] = 'r.rating = 1';
    } elseif ($ratingFilter === '2') {
        $lowFilters[] = 'r.rating = 2';
    } else {
        $lowFilters[] = 'r.rating <= 2';
    }

    if ($visibilityFilter === 'visible') {
        $lowFilters[] = 'r.is_hidden = 0';
    } elseif ($visibilityFilter === 'hidden') {
        $lowFilters[] = 'r.is_hidden = 1';
    }

    if ($search !== '') {
        $lowFilters[] = '(r.comment LIKE ? OR cu.name LIKE ? OR wu.name LIKE ? OR cat.name LIKE ? OR ' . BookingPricing::serviceScopeSql('b', 'cat') . ' LIKE ?)';
        array_push($lowParams, "%{$search}%", "%{$search}%", "%{$search}%", "%{$search}%", "%{$search}%");
    }

    $lowWhere = 'WHERE ' . implode(' AND ', $lowFilters);
    $lowStmt = $pdo->prepare("
        SELECT r.id, r.rating, r.comment, r.created_at, r.is_hidden,
               r.punctuality_rating, r.quality_rating, r.communication_rating,
               cu.name AS customer, cu.id AS customer_id,
               wu.name AS worker, wu.id AS worker_id,
               " . BookingPricing::serviceScopeSql('b', 'cat') . " AS service, cat.icon, b.id AS booking_id
        FROM reviews r
        JOIN bookings b ON r.booking_id = b.id
        JOIN users cu ON r.customer_id = cu.id
        JOIN users wu ON r.worker_id = wu.id
        LEFT JOIN categories cat ON b.category_id = cat.id
        $lowWhere
        ORDER BY r.created_at DESC
    ");
    $lowStmt->execute($lowParams);
    $lowReviews = $lowStmt->fetchAll();
}

$pageTitle = 'Complaints & Disputes';
$shellModule = BASE_URL . '/assets/js/shell_pages/admin_complaints.js?v=' . filemtime(__DIR__ . '/../assets/js/shell_pages/admin_complaints.js');
include __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/admin_section_nav.php';
?>

<div class="page-header">
  <div>
    <h1><?= svgIcon('siren', 28, 'icon-md') ?> Complaints & Disputes</h1>
    <p>Operational moderation center for booking disputes, review reports, and negative feedback.</p>
  </div>
</div>
<?php adminSectionNav($currentTab === 'reports' || $currentTab === 'low_ratings' ? 'moderation' : ($currentTab === 'accountability' || $currentTab === 'cancellations' ? 'accountability' : 'complaints')); ?>

<?php if ($error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php $errorFlash = getFlash('error'); if ($errorFlash): ?><div class="alert alert-danger alert-persistent" role="alert"><?= e($errorFlash) ?></div><?php endif; ?>
<?php $successFlash = getFlash('success'); if ($successFlash): ?><div class="alert alert-success" role="status"><?= e($successFlash) ?></div><?php endif; ?>

<!-- ── Navigation Tabs ──────────────────────────────────────── -->
<div class="tabs-nav" role="tablist" aria-label="Complaint and moderation queues" style="display:flex;gap:.5rem;margin-bottom:1.5rem;border-bottom:1px solid var(--border);padding-bottom:.5rem;flex-wrap:wrap;">
  <a data-async-tab role="tab" aria-selected="<?= $currentTab === 'complaints' ? 'true' : 'false' ?>" href="?tab=complaints" class="btn btn-sm <?= $currentTab === 'complaints' ? 'btn-primary is-active' : 'btn-ghost' ?>" style="display:inline-flex;align-items:center;gap:.5rem;">
    <?= svgIcon('siren', 16) ?> Booking Complaints
    <?php if ($unresolvedComplaints > 0): ?>
      <span class="badge <?= $currentTab === 'complaints' ? '' : 'badge-danger' ?>" style="font-size:0.75rem;padding:.15rem .45rem;border-radius:9999px;<?= $currentTab === 'complaints' ? 'background:rgba(255,255,255,0.22);color:#FFFFFF;' : '' ?>"><?= $unresolvedComplaints ?></span>
    <?php endif; ?>
  </a>
  <a data-async-tab role="tab" aria-selected="<?= $currentTab === 'reports' ? 'true' : 'false' ?>" href="?tab=reports" class="btn btn-sm <?= $currentTab === 'reports' ? 'btn-primary is-active' : 'btn-ghost' ?>" style="display:inline-flex;align-items:center;gap:.5rem;">
    <?= svgIcon('alert', 16) ?> Disputed Review Reports
    <?php if ($pendingReports > 0): ?>
      <span class="badge <?= $currentTab === 'reports' ? '' : 'badge-danger' ?>" style="font-size:0.75rem;padding:.15rem .45rem;border-radius:9999px;<?= $currentTab === 'reports' ? 'background:rgba(255,255,255,0.22);color:#FFFFFF;' : '' ?>"><?= $pendingReports ?></span>
    <?php endif; ?>
  </a>
  <a data-async-tab role="tab" aria-selected="<?= $currentTab === 'low_ratings' ? 'true' : 'false' ?>" href="?tab=low_ratings" class="btn btn-sm <?= $currentTab === 'low_ratings' ? 'btn-primary is-active' : 'btn-ghost' ?>" style="display:inline-flex;align-items:center;gap:.5rem;">
    <?= svgIcon('star', 16) ?> Low Ratings (&le; 2 Stars)
    <?php if ($lowRatingsCount > 0): ?>
      <span class="badge <?= $currentTab === 'low_ratings' ? '' : 'badge-warning' ?>" style="font-size:0.75rem;padding:.15rem .45rem;border-radius:9999px;<?= $currentTab === 'low_ratings' ? 'background:rgba(255,255,255,0.22);color:#FFFFFF;' : '' ?>"><?= $lowRatingsCount ?></span>
    <?php endif; ?>
  </a>
  <?php if ($accountabilityInstalled): ?>
    <a data-async-tab role="tab" aria-selected="<?= $currentTab === 'accountability' ? 'true' : 'false' ?>" href="<?= BASE_URL ?>/admin/accountability.php" class="btn btn-sm <?= $currentTab === 'accountability' ? 'btn-primary is-active' : 'btn-ghost' ?>" style="display:inline-flex;align-items:center;gap:.5rem;">
      Cancellation &amp; No-Show Tracker
    </a>
  <?php endif; ?>
  <?php if ($cancellationInstalled): ?><a data-async-tab role="tab" aria-selected="<?= $currentTab === 'cancellations' ? 'true' : 'false' ?>" href="?tab=cancellations" class="btn btn-sm <?= $currentTab === 'cancellations' ? 'btn-primary is-active' : 'btn-ghost' ?>">Cancellation Cases</a><?php endif; ?>
</div>

<?php if ($currentTab === 'cancellations'): ?>
  <?php
  $selectedCase = filter_var($_GET['case'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
  $queue = $pdo->prepare("SELECT cc.*,b.cancellation_policy_version,b.booking_model,b.status,b.customer_id,b.worker_id,
    " . BookingPricing::serviceScopeSql('b', 'cat') . " AS service, cat.icon
    FROM booking_cancellation_cases cc JOIN bookings b ON b.id=cc.booking_id LEFT JOIN categories cat ON cat.id=b.category_id
    WHERE (?=0 OR cc.id=?) ORDER BY cc.state='pending_admin' DESC, cc.opened_at, cc.id LIMIT 26 OFFSET ?");
  $queue->bindValue(1,(int)$selectedCase,PDO::PARAM_INT);
  $queue->bindValue(2,(int)$selectedCase,PDO::PARAM_INT);
  $queue->bindValue(3,$selectedCase ? 0 : (min($page,100000)-1)*25,PDO::PARAM_INT);
  $queue->execute();
  $cases = $queue->fetchAll();
  ?>
  <?php
  $outboxHealth = $pdo->query("SELECT COUNT(*) AS pending, COUNT(last_error) AS retrying,
      COALESCE(MAX(TIMESTAMPDIFF(SECOND,created_at,UTC_TIMESTAMP(3))),0) AS oldest_seconds
      FROM booking_notification_outbox WHERE delivered_at IS NULL")->fetch();
  ?>
  <h2>Cancellation cases</h2>
  <p><?= (int)$outboxHealth['pending'] ?> notices pending · <?= (int)$outboxHealth['retrying'] ?> retrying · Oldest pending <?= (int)$outboxHealth['oldest_seconds'] ?> seconds</p>
  <?php if ($selectedCase): ?><p><a href="?tab=cancellations">Back to cancellation queue</a></p><?php endif; ?>
  <?php if (!$cases): ?><p>No cancellation cases found.</p><?php endif; ?>
  <?php foreach (array_slice($cases,0,25) as $case): ?>
    <article class="card mb-3" style="padding:1rem">
      <h3><a href="?tab=cancellations&amp;case=<?= (int)$case['id'] ?>">Case #<?= (int)$case['id'] ?> · Booking #<?= (int)$case['booking_id'] ?></a></h3>
      <p style="margin:.25rem 0;color:var(--text-secondary);font-size:.875rem"><?= e($case['service'] ?? 'Home Service') ?></p>
      <p><?= e(cancellationCaseLabel($case['resolution'] ?? $case['state'])) ?></p>
      <?php if ($selectedCase):
      $caseBooking = $case;
      $caseBooking['id'] = $case['booking_id'];
      renderBookingCancellation($pdo, $caseBooking, 'admin', (int)$_SESSION['user_id'], $case);
      endif; ?>
    </article>
  <?php endforeach; ?>
  <?php if (!$selectedCase && $page > 1): ?><a class="btn btn-ghost" href="?tab=cancellations&amp;page=<?= $page-1 ?>">Previous page</a><?php endif; ?>
  <?php if (count($cases)>25): ?><a class="btn btn-ghost" href="?tab=cancellations&amp;page=<?= $page+1 ?>">Next page</a><?php endif; ?>
<?php elseif ($currentTab === 'complaints'): ?>
<!-- ══════════════════════════════════════════════════════════════
     TAB 1: BOOKING COMPLAINTS
     ══════════════════════════════════════════════════════════════ -->

<!-- Status Summary -->
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:1rem;margin-bottom:1.5rem">
  <?php
  $badges = [
    'open'         => ['label'=>'Open',         'color'=>'#EF4444', 'icon'=>svgIconColored('dot', '#EF4444', 16)],
    'under_review' => ['label'=>'Under Review',  'color'=>'#F59E0B', 'icon'=>svgIconColored('dot', '#F59E0B', 16)],
    'resolved'     => ['label'=>'Resolved',      'color'=>'#10B981', 'icon'=>svgIconColored('dot', '#10B981', 16)],
    'dismissed'    => ['label'=>'Dismissed',     'color'=>'#8B949E', 'icon'=>svgIconColored('dot', '#8B949E', 16)],
  ];
  foreach ($badges as $key => $b): ?>
  <a data-async-tab href="?tab=complaints&status=<?= $key ?>" style="text-decoration:none">
    <div class="kpi-card" style="<?= $statusFilter === $key ? 'border-color:' . $b['color'] . ';' : '' ?>">
      <div class="kpi-info">
        <span class="kpi-label"><?= $b['label'] ?></span>
        <span class="kpi-value" style="color:<?= $b['color'] ?>"><?= $statusCounts[$key] ?? 0 ?></span>
      </div>
      <div style="display:flex;align-items:center"><?= $b['icon'] ?></div>
    </div>
  </a>
  <?php endforeach; ?>
</div>

<!-- Filter controls -->
<div class="card mb-3" style="padding:1rem">
  <form method="GET" style="display:flex;gap:.75rem;margin:0;align-items:center;flex-wrap:wrap">
    <input type="hidden" name="tab" value="complaints">
    <input type="search" name="q" class="form-control" value="<?= e($search) ?>" placeholder="Search complaint, customer or worker" aria-label="Search complaints" style="max-width:320px">
    <select name="status" class="form-control" aria-label="Filter complaints by status" style="max-width:190px">
      <option value="" <?= !$statusFilter?'selected':'' ?>>All statuses</option>
      <option value="unresolved" <?= $statusFilter==='unresolved'?'selected':'' ?>>Unresolved</option>
      <?php foreach ($badges as $key => $b): ?><option value="<?= e($key) ?>" <?= $statusFilter===$key?'selected':'' ?>><?= e($b['label']) ?></option><?php endforeach; ?>
    </select>
    <button class="btn btn-primary btn-sm" type="submit">Search</button>
    <a href="<?= BASE_URL ?>/admin/complaints.php?tab=complaints" class="btn btn-ghost btn-sm">Clear</a>
    <span style="margin-left:auto;color:var(--text-muted);font-size:.875rem"><?= $totalCount ?> results</span>
  </form>
</div>

<!-- Edit Panel -->
<?php if ($editing):
  $againstIsActive = (int)($editing['against_is_active'] ?? 1) === 1;
  $againstIsRestricted = ($editing['against_role'] === 'customer') && !empty($editing['against_restricted_until']) && strtotime((string)$editing['against_restricted_until']) > time();
  $againstWorkerOnline = ($editing['against_role'] === 'worker') && (int)($editing['against_is_available'] ?? 0) === 1;
  $bookingLinkUrl = (($editing['booking_model'] ?? 'legacy_hourly') === 'specific_quote')
    ? BASE_URL . '/quotation_requests.php?id=' . (int)$editing['booking_id']
    : BASE_URL . '/admin/bookings.php?q=' . (int)$editing['booking_id'];
?>
<div id="complaint-editor" class="card mb-3" style="border-color:var(--border-accent);">
  <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:1rem;flex-wrap:wrap;margin-bottom:1rem;">
    <div>
      <span class="section-eyebrow">Complaint &amp; Dispute Review</span>
      <h3 style="margin:0;display:flex;align-items:center;gap:.5rem"><?= svgIcon('edit', 20) ?> Update Complaint #<?= (int)$editing['id'] ?></h3>
    </div>
    <div class="page-header-actions">
      <a href="<?= e($bookingLinkUrl) ?>" class="btn btn-ghost btn-sm">View Booking #<?= (int)$editing['booking_id'] ?></a>
      <a href="<?= BASE_URL ?>/admin/users.php?q=<?= urlencode((string)($editing['against_email'] ?? $editing['against_name'])) ?>" class="btn btn-ghost btn-sm">Manage Account</a>
    </div>
  </div>
  <div style="margin-bottom:1rem;font-size:.875rem;color:var(--text-secondary)">
    <strong><?= e($editing['complainant_name']) ?></strong> filed against <strong><?= e($editing['against_name']) ?></strong>
    <span class="badge <?= $editing['against_role']==='worker'?'badge-primary':'badge-neutral' ?>" style="margin-left:.25rem;"><?= ucfirst($editing['against_role']) ?></span>
    — Booking #<?= (int)$editing['booking_id'] ?> · Service: <?= e($editing['service']) ?><br>
    <em style="color:var(--text-muted)"><?= e($editing['subject']) ?></em>
  </div>
  <div style="margin-bottom:1rem;padding:.85rem 1rem;background:var(--bg-secondary);border:1px solid var(--border);border-radius:var(--radius-md);">
    <strong style="display:block;margin-bottom:.3rem;">Report details</strong>
    <p style="margin:0;white-space:pre-wrap;overflow-wrap:anywhere;"><?= e((string)$editing['description']) ?></p>
  </div>
  <?php if (($editing['complaint_type'] ?? '') === 'cash_discrepancy'):
    $payRec = $editing['payment_record'] ?? null;
  ?>
  <div class="alert alert-warning alert-persistent" style="margin-bottom:1rem;font-size:.875rem;display:block;">
    <strong>Cash Payment Discrepancy Review (No Automatic Suspension):</strong>
    <?php if (($editing['booking_model'] ?? 'legacy_hourly') === 'specific_quote'): ?>
      Agreed quote: <?= (float)($editing['agreed_amount'] ?? 0) > 0 ? '₱' . number_format((float)$editing['agreed_amount'], 2) : 'Unavailable' ?>
    <?php else: ?>
      Booking estimate: <?= $editing['estimated_labor_cost'] !== null ? 'Est. ₱' . number_format((float)$editing['estimated_labor_cost'], 2) : 'Unavailable' ?>
    <?php endif; ?>
    <?php if ($payRec): ?>
      · Worker reported cash: <strong>₱<?= number_format((float)$payRec['reported_amount'], 2) ?></strong>
      (v<?= (int)$payRec['version'] ?>, status: <?= e(PaymentAcknowledgmentService::statusLabel($payRec['status'])) ?>)
    <?php endif; ?>
    <div style="margin-top:.25rem;">Filing or reviewing a cash discrepancy does not automatically restrict either account or alter historical earnings.</div>
  </div>
  <?php endif; ?>
  <?php if ($editing['against_role'] === 'customer' && !empty($editing['against_restricted_until']) && strtotime($editing['against_restricted_until']) > time()): ?>
  <div style="margin-bottom:1rem;background:rgba(239,68,68,0.1);padding:0.75rem;border-radius:var(--radius-sm);border:1px solid var(--color-danger);display:flex;align-items:center;justify-content:space-between;gap:1rem;">
    <span class="admin-status-danger" style="font-weight:600;font-size:0.875rem;display:inline-flex;align-items:center;gap:6px;">
      <?= svgIcon('alert', 16) ?> Customer booking privileges suspended until <?= date('M d, Y, g:i A', strtotime($editing['against_restricted_until'])) ?> due to multiple upheld dispute reports.
    </span>
    <form method="POST" style="margin:0;">
      <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
      <input type="hidden" name="action" value="lift_restriction">
      <input type="hidden" name="complaint_id" value="<?= (int)$editing['id'] ?>">
      <input type="hidden" name="target_user_id" value="<?= (int)$editing['against_id'] ?>">
      <button type="submit" class="btn btn-sm btn-outline-danger" data-confirm="Lift booking restriction for this customer?">Lift Restriction</button>
    </form>
  </div>
  <?php endif; ?>
  <form method="POST" class="admin-form-grid-2">
    <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
    <input type="hidden" name="action" value="update_status">
    <input type="hidden" name="complaint_id" value="<?= $editing['id'] ?>">
    <div class="form-group">
      <label for="complaint-status">Status & Outcome</label>
      <select id="complaint-status" name="status" class="form-control" required>
        <?php foreach (['open','under_review','upheld','not_upheld','resolved','dismissed'] as $s): ?>
        <option value="<?= $s ?>" <?= $editing['status'] === $s ? 'selected' : '' ?>><?= ucfirst(str_replace('_',' ',$s)) ?><?= $s === 'upheld' && $editing['complaint_type'] === 'cash_discrepancy' ? ' (Confirmed discrepancy; no automatic suspension)' : ($s === 'upheld' && $editing['complaint_type'] === 'worker_no_show' ? ' (Counts in worker no-show record; no automatic restriction)' : ($s === 'upheld' && $editing['against_role'] === 'customer' ? ' (Counts toward customer restriction policy)' : '')) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="form-group">
      <label for="complaint-notes">Admin notes / resolution rationale</label>
      <textarea id="complaint-notes" name="admin_notes" class="form-control" rows="3" required><?= e($editing['admin_notes'] ?? '') ?></textarea>
    </div>
    <?php if (!empty($editing['evidence_file'])): ?>
    <div class="form-group admin-form-grid-2-wide" style="background:rgba(99,102,241,0.06);padding:0.75rem;border-radius:var(--radius-md);border:1px solid var(--border);">
      <strong style="display:block;margin-bottom:0.25rem;">Attached Evidence Document:</strong>
      <a href="<?= BASE_URL ?>/api/serve_document.php?type=complaint&id=<?= $editing['id'] ?>" target="_blank" class="btn btn-sm btn-ghost" style="display:inline-flex;align-items:center;gap:6px;">
        <?= svgIcon('file', 14) ?> View Evidence (<?= basename($editing['evidence_file']) ?>) &rarr;
      </a>
    </div>
    <?php endif; ?>
    <?php if (!empty($editing['customer_reply'])): ?>
    <div class="form-group admin-form-grid-2-wide" style="background:var(--bg-secondary);padding:0.75rem;border-radius:var(--radius-md);border:1px solid var(--border);">
      <strong style="display:block;margin-bottom:0.25rem;">Complainant Statement:</strong>
      <p style="margin:0;font-size:0.875rem;line-height:1.4;"><?= nl2br(e($editing['customer_reply'])) ?></p>
      <small style="color:var(--text-muted);">Recorded at <?= e($editing['customer_replied_at'] ?? '') ?></small>
    </div>
    <?php endif; ?>
    <?php if ($editing['respondent_reply'] !== null && $editing['respondent_reply'] !== ''): ?>
    <div class="form-group admin-form-grid-2-wide" style="background:var(--bg-secondary);padding:0.75rem;border-radius:var(--radius-md);border:1px solid var(--border);">
      <strong style="display:block;margin-bottom:0.25rem;">Respondent Statement:</strong>
      <p style="margin:0;font-size:0.875rem;line-height:1.4;white-space:pre-wrap;"><?= e($editing['respondent_reply']) ?></p>
      <small style="color:var(--text-muted);">Submitted <?= e($editing['respondent_replied_at'] ?? '') ?></small>
    </div>
    <?php endif; ?>
    <div class="admin-form-grid-2-wide form-actions-bar" style="margin-top:.5rem;">
      <a href="?tab=complaints" class="btn btn-ghost">Cancel</a>
      <button type="submit" class="btn btn-primary">Update Complaint</button>
    </div>
  </form>

  <!-- Explicit Account Enforcement Controls -->
  <?php if (!empty($editing['against_user_exists']) && (int)$editing['against_id'] > 0): ?>
  <section style="margin-top:1.5rem;padding:1.25rem;background:var(--bg-secondary);border:1px solid var(--border);border-radius:var(--radius-lg);" aria-labelledby="enforcementHeading">
    <div style="display:flex;align-items:center;justify-content:space-between;gap:.75rem;flex-wrap:wrap;margin-bottom:1rem;">
      <div style="display:flex;align-items:center;gap:.75rem;">
        <span class="section-icon-badge" aria-hidden="true"><?= svgIcon('shield', 18) ?></span>
        <div>
          <span class="section-eyebrow" style="margin-bottom:.1rem;">Explicit Administrator Controls</span>
          <h4 id="enforcementHeading" style="margin:0;font-size:1.05rem;">Account Enforcement for <?= e($editing['against_name']) ?></h4>
        </div>
      </div>
      <div style="display:flex;align-items:center;gap:.45rem;flex-wrap:wrap;">
        <span class="badge <?= $againstIsActive ? 'badge-success' : 'badge-danger' ?>"><?= $againstIsActive ? 'Account Active' : 'Account Suspended' ?></span>
        <?php if ($editing['against_role'] === 'worker'): ?>
          <span class="badge <?= $againstWorkerOnline ? 'badge-info' : 'badge-neutral' ?>"><?= $againstWorkerOnline ? 'Worker Online' : 'Worker Offline' ?></span>
        <?php elseif ($againstIsRestricted): ?>
          <span class="badge badge-warning tabular-nums">Restricted until <?= date('M d, Y', strtotime((string)$editing['against_restricted_until'])) ?></span>
        <?php endif; ?>
      </div>
    </div>
    <p style="margin:0 0 1rem;font-size:.85rem;color:var(--text-secondary);">
      Every enforcement action below is explicit, logged in the administrator audit trail, and notifies the account holder.
    </p>

    <div class="form-grid-2">
      <!-- 1. Issue Formal Warning -->
      <form method="POST" class="card" style="padding:1rem;margin:0;display:flex;flex-direction:column;gap:.75rem;">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="action" value="issue_warning">
        <input type="hidden" name="complaint_id" value="<?= (int)$editing['id'] ?>">
        <input type="hidden" name="booking_id" value="<?= (int)$editing['booking_id'] ?>">
        <input type="hidden" name="target_user_id" value="<?= (int)$editing['against_id'] ?>">
        <div class="form-group" style="margin-bottom:0;">
          <label for="enforce-warn-reason">Issue Formal Warning</label>
          <textarea id="enforce-warn-reason" name="enforcement_reason" class="form-control" rows="3" minlength="5" maxlength="1000" required placeholder="State the policy violation or expected corrective action..."></textarea>
        </div>
        <div style="display:flex;justify-content:flex-end;margin-top:auto;">
          <button type="submit" class="btn btn-outline btn-sm" data-confirm="Send a formal warning to <?= e($editing['against_name']) ?>?">Send Warning</button>
        </div>
      </form>

      <!-- 2. Suspend / Restore Account -->
      <form method="POST" class="card" style="padding:1rem;margin:0;display:flex;flex-direction:column;gap:.75rem;">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="action" value="<?= $againstIsActive ? 'suspend_account' : 'restore_account' ?>">
        <input type="hidden" name="complaint_id" value="<?= (int)$editing['id'] ?>">
        <input type="hidden" name="target_user_id" value="<?= (int)$editing['against_id'] ?>">
        <div class="form-group" style="margin-bottom:0;">
          <label for="enforce-suspend-reason"><?= $againstIsActive ? 'Suspend Account' : 'Restore Account Access' ?></label>
          <textarea id="enforce-suspend-reason" name="enforcement_reason" class="form-control" rows="3" <?= $againstIsActive ? 'minlength="5" required' : '' ?> maxlength="1000" placeholder="<?= $againstIsActive ? 'Required rationale for suspending this account...' : 'Optional note for restoring account access...' ?>"></textarea>
        </div>
        <div style="display:flex;justify-content:flex-end;margin-top:auto;">
          <?php if ($againstIsActive): ?>
            <button type="submit" class="btn btn-danger btn-sm" data-confirm="Suspend <?= e($editing['against_name']) ?>'s account immediately?<?= $editing['against_role'] === 'worker' ? ' This will also take the worker offline.' : '' ?>">Suspend Account</button>
          <?php else: ?>
            <button type="submit" class="btn btn-primary btn-sm" data-confirm="Restore account access for <?= e($editing['against_name']) ?>?">Restore Account</button>
          <?php endif; ?>
        </div>
      </form>

      <?php if ($editing['against_role'] === 'worker' && $againstWorkerOnline): ?>
      <!-- 3a. Force Worker Offline -->
      <form method="POST" class="card form-grid-full" style="padding:1rem;margin:0;display:flex;flex-direction:column;gap:.75rem;">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="action" value="force_worker_offline">
        <input type="hidden" name="complaint_id" value="<?= (int)$editing['id'] ?>">
        <input type="hidden" name="target_user_id" value="<?= (int)$editing['against_id'] ?>">
        <div class="form-group" style="margin-bottom:0;">
          <label for="enforce-offline-reason">Set Worker Offline (Temporary Hold)</label>
          <textarea id="enforce-offline-reason" name="enforcement_reason" class="form-control" rows="3" minlength="5" maxlength="1000" required placeholder="Explain why this worker is being set offline while the dispute is reviewed..."></textarea>
        </div>
        <div style="display:flex;justify-content:flex-end;">
          <button type="submit" class="btn btn-danger btn-sm" data-confirm="Force <?= e($editing['against_name']) ?> offline right now?">Force Worker Offline</button>
        </div>
      </form>
      <?php elseif ($editing['against_role'] === 'customer'): ?>
      <!-- 3b. Restrict Customer Bookings (7 / 14 / 30 days) -->
      <form method="POST" class="card form-grid-full" style="padding:1rem;margin:0;display:flex;flex-direction:column;gap:.75rem;">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="action" value="restrict_customer">
        <input type="hidden" name="complaint_id" value="<?= (int)$editing['id'] ?>">
        <input type="hidden" name="target_user_id" value="<?= (int)$editing['against_id'] ?>">
        <div class="form-grid-2">
          <div class="form-group">
            <label for="enforce-restrict-days">Restrict Customer Bookings</label>
            <select id="enforce-restrict-days" name="restriction_days" class="form-select" required>
              <option value="7">7 days</option>
              <option value="14">14 days</option>
              <option value="30">30 days</option>
            </select>
          </div>
          <div class="form-group">
            <label for="enforce-restrict-reason">Restriction Rationale</label>
            <textarea id="enforce-restrict-reason" name="enforcement_reason" class="form-control" rows="3" minlength="5" maxlength="1000" required placeholder="State why new bookings are being restricted..."></textarea>
          </div>
        </div>
        <div style="display:flex;justify-content:flex-end;">
          <button type="submit" class="btn btn-danger btn-sm" data-confirm="Restrict new bookings for <?= e($editing['against_name']) ?>?">Restrict Customer</button>
        </div>
      </form>
      <?php endif; ?>
    </div>
  </section>
  <?php endif; ?>
</div>
<?php endif; ?>

<!-- Complaints Table -->
<div class="table-wrapper" style="margin-bottom:1.5rem">
  <div class="table-header">
    <h3>Complaints <span class="badge badge-neutral"><?= $totalCount ?></span></h3>
  </div>
  <?php if (empty($complaints)): ?>
  <div class="empty-state" style="padding:3rem">
    <div class="icon"><?= svgIcon('checkmark', 48) ?></div>
    <h3>No complaints<?= $statusFilter ? ' with status "' . ucfirst(str_replace('_',' ',$statusFilter)) . '"' : '' ?></h3>
    <p>The platform is running smoothly.</p>
    <?php if ($statusFilter): ?>
    <a href="?tab=complaints" class="btn btn-ghost mt-2">View All</a>
    <?php endif; ?>
  </div>
  <?php else: ?>
  <table>
    <thead>
      <tr>
        <th>#</th>
        <th>Service</th>
        <th>Filed By</th>
        <th>Against</th>
        <th>Subject</th>
        <th>Status</th>
        <th>Filed / Updated</th>
        <th>Resolution notes</th>
        <th>Actions</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($complaints as $c): ?>
      <tr>
        <td style="color:var(--text-muted);font-size:0.875rem;white-space:nowrap;">#<?= $c['id'] ?></td>
        <td><span style="display:inline-flex;align-items:center;gap:.35rem;white-space:nowrap;"><?= getCategoryIconSvg($c['icon'] ?? $c['service'], 16) ?> <?= e($c['service']) ?></span></td>
        <td style="font-size:.875rem">
          <?= e($c['complainant_name']) ?>
          <span class="badge badge-neutral" style="font-size:0.75rem"><?= $c['complainant_role'] ?></span>
        </td>
        <td style="font-size:.875rem">
          <?= e($c['against_name']) ?>
          <span class="badge badge-neutral" style="font-size:0.75rem"><?= $c['against_role'] ?></span>
          <?php if ($c['against_role'] === 'customer' && !empty($c['against_restricted_until']) && strtotime($c['against_restricted_until']) > time()): ?>
            <div style="margin-top:2px;">
              <span class="badge admin-status-badge admin-status-danger">Suspended</span>
            </div>
          <?php endif; ?>
        </td>
        <td style="font-size:0.875rem;max-width:200px;" title="<?= e($c['subject']) ?>">
          <div style="margin-bottom:2px;">
            <?php $complaintTypeClass = match($c['complaint_type']) {
              'ghosting' => 'admin-status-danger',
              'scam' => 'admin-status-purple',
              'cash_discrepancy' => 'admin-status-warning',
              default => 'admin-status-orange',
            }; ?>
            <span class="badge admin-status-badge <?= $complaintTypeClass ?>">
              <?= e(str_replace('_', ' ', $c['complaint_type'])) ?>
            </span>
            <?php if (!empty($c['evidence_file'])): ?>
              <span title="Evidence attached" style="display:inline-flex;align-items:center;color:var(--color-primary);cursor:help;"><?= svgIcon('document', 14) ?></span>
            <?php endif; ?>
          </div>
          <strong><?= e(substr($c['subject'], 0, 45)) ?></strong>
        </td>
        <td>
          <?php
          $statusClass = match($c['status']) {
            'open' => 'admin-status-danger',
            'under_review' => 'admin-status-warning',
            'upheld' => 'admin-status-solid-danger',
            'not_upheld' => 'badge-neutral',
            'resolved' => 'admin-status-success',
            default => 'badge-neutral',
          };
          ?>
          <span class="badge admin-status-badge <?= $statusClass ?>">
            <?= ucfirst(str_replace('_', ' ', $c['status'])) ?>
          </span>
        </td>
        <td style="font-size:0.875rem;color:var(--text-muted)">Filed <?= date('M d, Y H:i', strtotime($c['created_at'])) ?><br>Updated <?= date('M d, Y H:i', strtotime($c['updated_at'])) ?></td>
        <td style="font-size:0.875rem;max-width:220px"><?= e($c['admin_notes'] ?: '—') ?></td>
        <td style="text-align:center;">
          <a href="?<?= e(http_build_query(['tab'=>'complaints','edit'=>$c['id'],'status'=>$statusFilter,'q'=>$search,'page'=>$page])) ?>" class="btn btn-ghost btn-sm">Review</a>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<?php if ($totalPages > 1): ?>
<nav aria-label="Complaint pages" style="display:flex;gap:.5rem;justify-content:center;margin:1.5rem 0;flex-wrap:wrap">
  <?php for ($pageNumber=1; $pageNumber<=$totalPages; $pageNumber++): ?>
  <a href="?<?= e(http_build_query(['tab'=>'complaints','page'=>$pageNumber,'status'=>$statusFilter,'q'=>$search])) ?>" class="btn btn-sm <?= $pageNumber===$page?'btn-primary':'btn-ghost' ?>" aria-current="<?= $pageNumber===$page?'page':'false' ?>"><?= $pageNumber ?></a>
  <?php endfor; ?>
</nav>
<?php endif; ?>

<?php elseif ($currentTab === 'reports'): ?>
<!-- ══════════════════════════════════════════════════════════════
     TAB 2: DISPUTED REVIEW REPORTS
     ══════════════════════════════════════════════════════════════ -->

<div class="card mb-3" style="padding:1rem 1.5rem;">
  <form method="GET" style="display:flex;gap:1rem;flex-wrap:wrap;align-items:center;">
    <input type="hidden" name="tab" value="reports">
    <label for="report-status-filter" style="font-size:.875rem; color:var(--text-muted);">Status Filter</label>
    <select id="report-status-filter" name="status" class="form-control" style="max-width:180px;" onchange="this.form.submit()">
      <option value="pending" <?= $reportStatusFilter === 'pending' ? 'selected' : '' ?>>Pending Review</option>
      <option value="dismissed" <?= $reportStatusFilter === 'dismissed' ? 'selected' : '' ?>>Dismissed</option>
      <option value="removed" <?= $reportStatusFilter === 'removed' ? 'selected' : '' ?>>Removed / Hidden</option>
    </select>
  </form>
</div>

<div class="table-wrapper">
  <table>
    <thead>
      <tr>
        <th>Report</th>
        <th>Review Details</th>
        <th>Worker</th>
        <th>Reported By</th>
        <th>Dispute Reason</th>
        <th>Action</th>
      </tr>
    </thead>
    <tbody>
      <?php if (empty($reports)): ?>
      <tr>
        <td colspan="6" style="text-align:center;color:var(--text-muted);padding:3rem;">
          <div style="font-size:1.25rem;font-weight:600;margin-bottom:0.25rem;">No review reports found</div>
          <p style="margin:0;font-size:0.875rem;">No reviews currently have "<?= e($reportStatusFilter) ?>" dispute reports.</p>
        </td>
      </tr>
      <?php else: ?>
      <?php foreach ($reports as $report): ?>
      <tr id="report-<?= (int)$report['id'] ?>">
        <td>
          <div style="font-weight:700;">#<?= (int)$report['id'] ?></div>
          <div style="font-size:.75rem;color:var(--text-muted);"><?= date('M d, Y', strtotime($report['created_at'])) ?></div>
        </td>
        <td>
          <div style="display:flex;align-items:center;gap:.35rem;font-size:0.875rem;color:var(--text-muted)">
            <?= getCategoryIconSvg($report['category_icon'] ?? $report['category_name'], 16) ?> <?= e($report['category_name']) ?>
          </div>
          <div style="font-weight:600;font-size:.875rem;">Customer: <?= e($report['customer_name']) ?></div>
          <div style="color:var(--color-warning);font-weight:600;margin:2px 0;">
            <?= renderStarRating((int)$report['rating'], 5, 14) ?>
          </div>
          <div style="font-size:.75rem;color:var(--text-secondary);max-width:240px;line-height:1.5;">
            <?= e(mb_substr($report['comment'] ?: 'No comment.', 0, 120)) ?>
          </div>
        </td>
        <td><?= e($report['worker_name']) ?></td>
        <td><?= e($report['reported_by_name']) ?></td>
        <td style="max-width:220px;">
          <div style="font-size:0.875rem;color:var(--text-secondary);line-height:1.5;"><?= e($report['reason']) ?></div>
        </td>
        <td>
          <div style="display:flex;flex-direction:column;gap:.5rem;">
            <?php if ($reportStatusFilter === 'pending'): ?>
            <form method="POST" action="">
              <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
              <input type="hidden" name="action" value="dismiss_report">
              <input type="hidden" name="report_id" value="<?= (int)$report['id'] ?>">
              <button type="submit" class="btn btn-sm btn-ghost" style="width:100%;">Dismiss</button>
            </form>
            <button type="button" class="btn btn-sm btn-danger remove-review-btn" data-report-id="<?= (int)$report['id'] ?>">Remove Review</button>
            <?php else: ?>
            <span class="badge <?= $reportStatusFilter === 'dismissed' ? 'badge-success' : 'badge-danger' ?>"><?= ucfirst($reportStatusFilter) ?></span>
            <?php endif; ?>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>
</div>



<?php elseif ($currentTab === 'low_ratings'): ?>
<!-- ══════════════════════════════════════════════════════════════
     TAB 3: LOW RATINGS (<= 2 STARS)
     ══════════════════════════════════════════════════════════════ -->

<div class="card mb-3" style="padding:1rem 1.5rem;">
  <form method="GET" style="display:flex;gap:1rem;flex-wrap:wrap;align-items:center;">
    <input type="hidden" name="tab" value="low_ratings">
    <label class="sr-only" for="low-ratings-search">Search comment, worker, or customer</label>
    <input id="low-ratings-search" type="search" name="q" class="form-control" value="<?= e($search) ?>" placeholder="Search comment, worker, customer" style="max-width:260px;">
    
    <label for="low-ratings-rating" style="font-size:.875rem; color:var(--text-muted);">Rating</label>
    <select id="low-ratings-rating" name="rating" class="form-control" style="max-width:160px;" onchange="this.form.submit()">
      <option value="all" <?= $ratingFilter === 'all' ? 'selected' : '' ?>>All Low (&le; 2 ★)</option>
      <option value="1" <?= $ratingFilter === '1' ? 'selected' : '' ?>>1 Star Only</option>
      <option value="2" <?= $ratingFilter === '2' ? 'selected' : '' ?>>2 Stars Only</option>
    </select>

    <label for="low-ratings-visibility" style="font-size:.875rem; color:var(--text-muted);">Visibility</label>
    <select id="low-ratings-visibility" name="visibility" class="form-control" style="max-width:150px;" onchange="this.form.submit()">
      <option value="all" <?= $visibilityFilter === 'all' ? 'selected' : '' ?>>All Statuses</option>
      <option value="visible" <?= $visibilityFilter === 'visible' ? 'selected' : '' ?>>Publicly Visible</option>
      <option value="hidden" <?= $visibilityFilter === 'hidden' ? 'selected' : '' ?>>Hidden</option>
    </select>

    <button type="submit" class="btn btn-primary btn-sm">Filter</button>
    <a href="<?= BASE_URL ?>/admin/complaints.php?tab=low_ratings" class="btn btn-ghost btn-sm">Clear</a>
    <span style="margin-left:auto;color:var(--text-muted);font-size:.875rem"><?= count($lowReviews) ?> reviews</span>
  </form>
</div>

<div class="table-wrapper">
  <table>
    <thead>
      <tr>
        <th>Service</th>
        <th>Customer</th>
        <th>Worker</th>
        <th>Rating</th>
        <th>Comment</th>
        <th>Date</th>
        <th>Visibility</th>
        <th>Actions</th>
      </tr>
    </thead>
    <tbody>
      <?php if (empty($lowReviews)): ?>
      <tr>
        <td colspan="8" style="text-align:center;color:var(--text-muted);padding:3rem;">
          <div style="font-size:1.25rem;font-weight:600;margin-bottom:0.25rem;">No low-rating reviews found</div>
          <p style="margin:0;font-size:0.875rem;">All customer reviews meet or exceed standard ratings.</p>
        </td>
      </tr>
      <?php else: ?>
      <?php foreach ($lowReviews as $r): ?>
      <tr>
        <td>
          <div style="display:flex;align-items:center;gap:.35rem;font-size:0.875rem;font-weight:600;">
            <?= getCategoryIconSvg($r['icon'] ?? $r['service'], 16) ?> <?= e($r['service']) ?>
          </div>
          <div style="font-size:.75rem;color:var(--text-muted)">Booking #<?= (int)$r['booking_id'] ?></div>
        </td>
        <td style="font-size:.875rem"><?= e($r['customer']) ?></td>
        <td style="font-size:.875rem"><?= e($r['worker']) ?></td>
        <td>
          <div style="color:var(--color-warning);font-weight:700">
            <?= renderStarRating((int)$r['rating'], 5, 14) ?>
          </div>
          <?php if ($r['punctuality_rating'] || $r['quality_rating'] || $r['communication_rating']): ?>
          <div style="font-size:0.75rem;color:var(--text-muted);margin-top:2px;">
            P:<?= (int)$r['punctuality_rating'] ?> · Q:<?= (int)$r['quality_rating'] ?> · C:<?= (int)$r['communication_rating'] ?>
          </div>
          <?php endif; ?>
        </td>
        <td style="font-size:0.875rem;max-width:240px;color:var(--text-secondary);line-height:1.4;">
          <?= e($r['comment'] ?: 'No comment provided.') ?>
        </td>
        <td style="font-size:0.875rem;color:var(--text-muted)">
          <?= date('M d, Y', strtotime($r['created_at'])) ?>
        </td>
        <td>
          <?php if ($r['is_hidden']): ?>
            <span class="badge badge-danger">Hidden</span>
          <?php else: ?>
            <span class="badge badge-success">Visible</span>
          <?php endif; ?>
        </td>
        <td>
          <div style="display:flex;gap:.35rem;align-items:center;flex-wrap:wrap;">
            <a href="<?= BASE_URL ?>/admin/users.php?q=<?= urlencode($r['worker']) ?>" class="btn btn-ghost btn-sm" title="View worker profile">Worker</a>
            <a href="<?= BASE_URL ?>/admin/bookings.php?q=<?= (int)$r['booking_id'] ?>" class="btn btn-ghost btn-sm" title="View booking details">Booking</a>
            <form method="POST" style="margin:0;">
              <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
              <input type="hidden" name="action" value="toggle_review_hidden">
              <input type="hidden" name="review_id" value="<?= (int)$r['id'] ?>">
              <button type="submit" class="btn btn-sm <?= $r['is_hidden'] ? 'btn-ghost' : 'btn-outline-danger' ?>" style="font-size:.75rem;padding:.2rem .45rem;" data-confirm="<?= $r['is_hidden'] ? 'Unhide this review for public display?' : 'Hide this review from public display and recalculate worker rating?' ?>">
                <?= $r['is_hidden'] ? 'Unhide' : 'Hide' ?>
              </button>
            </form>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>
</div>

<?php elseif ($currentTab === 'accountability' && $accountabilityInstalled): ?>
<?php
  $incRows = $pdo->query("SELECT i.*, u.name AS subject_name, r.name AS reporter_name
      FROM booking_accountability_incidents i
      JOIN users u ON u.id = i.user_id
      JOIN users r ON r.id = i.reported_by_id
      ORDER BY FIELD(i.status,'disputed','reported','confirmed_qualifying','justified_excluded','dismissed'), i.created_at DESC
      LIMIT 100")->fetchAll();
?>
<div class="card" style="padding:1rem;overflow-x:auto;">
  <h2 style="margin-top:0;">Specific-Quote Accountability Incidents</h2>
  <p style="font-size:.85rem;color:var(--text-secondary);">Rolling 30-day thresholds: 1–2 reminder, 3 warning, 4+ admin review. No automatic suspension or financial penalty.</p>
  <table class="table">
    <thead><tr><th>ID</th><th>Booking</th><th>Subject (30d)</th><th>Type</th><th>Status</th><th>Reason / Dispute</th><th>Resolution</th></tr></thead>
    <tbody>
      <?php if (!$incRows): ?>
        <tr><td colspan="7">No accountability incidents recorded.</td></tr>
      <?php else: foreach ($incRows as $ir): $r30 = SpecificQuoteAccountabilityService::rolling30DayCount($pdo, (int)$ir['user_id']); ?>
        <tr>
          <td>#<?= (int)$ir['id'] ?></td>
          <td><a href="<?= BASE_URL ?>/quotation_requests.php?id=<?= (int)$ir['booking_id'] ?>">#<?= (int)$ir['booking_id'] ?></a></td>
          <td><?= e($ir['subject_name']) ?> (<?= e($ir['user_role']) ?>)<br><small>30d confirmed: <?= $r30 ?></small></td>
          <td><?= e($ir['incident_type']) ?></td>
          <td><?= e($ir['status']) ?><?= $ir['threshold_action'] !== 'none' ? ' (' . e($ir['threshold_action']) . ')' : '' ?></td>
          <td style="max-width:260px;font-size:.85rem;">
            <div><?= e($ir['reason']) ?></div>
            <?php if (!empty($ir['dispute_text'])): ?><div style="margin-top:.25rem;color:var(--text-secondary);"><strong>Dispute:</strong> <?= e($ir['dispute_text']) ?></div><?php endif; ?>
          </td>
          <td>
            <?php if (in_array($ir['status'], ['reported', 'disputed'], true)): ?>
              <form method="POST" style="display:grid;gap:.35rem;min-width:200px;">
                <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                <input type="hidden" name="action" value="resolve_specific_incident">
                <input type="hidden" name="incident_id" value="<?= (int)$ir['id'] ?>">
                <select class="form-control" name="decision" required>
                  <option value="confirmed_qualifying">Confirm qualifying</option>
                  <option value="justified_excluded">Justified (exclude)</option>
                  <option value="dismissed">Dismiss</option>
                </select>
                <input type="text" class="form-control" name="admin_notes" minlength="5" maxlength="1000" required placeholder="Resolution rationale">
                <button type="submit" class="btn btn-primary btn-sm">Resolve</button>
              </form>
            <?php else: ?>
              <small><?= e((string)($ir['admin_notes'] ?? '')) ?></small>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; endif; ?>
    </tbody>
  </table>
</div>
<?php if (SpecificQuoteSettlementService::schemaReady($pdo)): ?>
<?php
  $setRows = $pdo->query("SELECT s.*, c.name AS customer_name, w.name AS worker_name
      FROM booking_settlements s
      JOIN bookings b ON b.id = s.booking_id
      JOIN users c ON c.id = b.customer_id
      JOIN users w ON w.id = b.worker_id
      ORDER BY FIELD(s.status,'disputed','proposed','approved','admin_resolved','rejected'), s.created_at DESC
      LIMIT 50")->fetchAll();
?>
<div class="card" style="padding:1rem;overflow-x:auto;margin-top:1rem;">
  <h2 style="margin-top:0;">Specific-Quote Cash Settlements</h2>
  <table class="table">
    <thead><tr><th>ID</th><th>Booking</th><th>Parties</th><th>Quote / Proposed</th><th>Status</th><th>Notes / Dispute</th><th>Resolution</th></tr></thead>
    <tbody>
      <?php if (!$setRows): ?>
        <tr><td colspan="7">No cash settlements recorded.</td></tr>
      <?php else: foreach ($setRows as $sr): ?>
        <tr>
          <td>#<?= (int)$sr['id'] ?></td>
          <td><a href="<?= BASE_URL ?>/quotation_requests.php?id=<?= (int)$sr['booking_id'] ?>">#<?= (int)$sr['booking_id'] ?></a></td>
          <td><?= e($sr['customer_name']) ?> / <?= e($sr['worker_name']) ?></td>
          <td>₱<?= BookingPricing::formatQuoteAmount($sr['agreed_quote_total']) ?> / ₱<?= number_format((float)$sr['proposed_settlement_amount'], 2) ?></td>
          <td><?= e($sr['status']) ?> (<?= e($sr['settlement_type']) ?>)</td>
          <td style="max-width:240px;font-size:.85rem;">
            <div><?= e($sr['adjustment_notes']) ?></div>
            <?php if (!empty($sr['dispute_reason'])): ?><div><strong>Dispute:</strong> <?= e($sr['dispute_reason']) ?></div><?php endif; ?>
          </td>
          <td>
            <?php if (in_array($sr['status'], ['proposed', 'disputed'], true)): ?>
              <form method="POST" style="display:grid;gap:.35rem;min-width:200px;">
                <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                <input type="hidden" name="action" value="resolve_specific_settlement">
                <input type="hidden" name="settlement_id" value="<?= (int)$sr['id'] ?>">
                <input type="number" step="0.01" min="0" class="form-control" name="approved_amount" value="<?= e((string)$sr['proposed_settlement_amount']) ?>" required>
                <input type="text" class="form-control" name="admin_notes" minlength="5" maxlength="1000" required placeholder="Admin settlement notes">
                <button type="submit" class="btn btn-primary btn-sm">Resolve Settlement</button>
              </form>
            <?php else: ?>
              <small>Approved: ₱<?= number_format((float)($sr['approved_settlement_amount'] ?? 0), 2) ?></small>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; endif; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
