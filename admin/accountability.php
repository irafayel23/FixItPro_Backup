<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/admin_enforcement.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteAccountabilityService.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteSettlementService.php';
requireLogin(ROLE_ADMIN);
$pdo = getDB();
$installed = SpecificQuoteAccountabilityService::schemaReady($pdo);
$error = getFlash('error') ?: '';
$success = getFlash('success') ?: '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    try {
        $postAction = (string)($_POST['action'] ?? '');
        if (in_array($postAction, ['suspend_account', 'restore_account', 'restrict_customer', 'lift_restriction', 'force_worker_offline', 'issue_warning'], true)) {
            $targetUserId = (int)($_POST['target_user_id'] ?? 0);
            $bookingIdRef = (int)($_POST['booking_id'] ?? 0);
            $reason = trim((string)($_POST['enforcement_reason'] ?? ''));
            if ($postAction === 'suspend_account') {
                $res = adminSuspendOrRestoreAccount($pdo, (int)$_SESSION['user_id'], $targetUserId, true, $reason);
                flash('success', "Account for {$res['name']} has been suspended.");
            } elseif ($postAction === 'restore_account') {
                $res = adminSuspendOrRestoreAccount($pdo, (int)$_SESSION['user_id'], $targetUserId, false, $reason);
                flash('success', "Account access for {$res['name']} has been restored.");
            } elseif ($postAction === 'restrict_customer') {
                $days = (int)($_POST['restriction_days'] ?? 7);
                $res = adminRestrictCustomerBooking($pdo, (int)$_SESSION['user_id'], $targetUserId, $days, $reason);
                flash('success', "Customer {$res['name']} restricted from new bookings for {$res['days']} days.");
            } elseif ($postAction === 'lift_restriction') {
                $res = adminLiftCustomerBookingRestriction($pdo, (int)$_SESSION['user_id'], $targetUserId, $reason);
                flash('success', "Booking restriction lifted for {$res['name']}.");
            } elseif ($postAction === 'force_worker_offline') {
                $res = adminForceWorkerOffline($pdo, (int)$_SESSION['user_id'], $targetUserId, $reason);
                flash('success', "Worker {$res['name']} set offline.");
            } elseif ($postAction === 'issue_warning') {
                $res = adminIssueFormalWarning($pdo, (int)$_SESSION['user_id'], $targetUserId, $reason, null, $bookingIdRef > 0 ? $bookingIdRef : null);
                flash('success', "Formal warning sent to {$res['name']}.");
            }
        } elseif (!$installed) {
            throw new DomainException('The accountability tracker is unavailable.');
        } elseif ($postAction === 'resolve_specific_settlement') {
            if (!SpecificQuoteSettlementService::schemaReady($pdo)) throw new DomainException('The settlement review is unavailable.');
            (new SpecificQuoteSettlementService($pdo))->adminResolveSettlement(
                (int)($_POST['settlement_id'] ?? 0),
                (string)($_POST['approved_amount'] ?? ''),
                (string)($_POST['admin_notes'] ?? '')
            );
            flash('success', 'Disputed cash settlement resolved.');
        } else {
            (new SpecificQuoteAccountabilityService($pdo))->resolveIncident(
                (int)($_POST['incident_id'] ?? 0),
                (string)($_POST['decision'] ?? ''),
                (string)($_POST['admin_notes'] ?? '')
            );
            flash('success', 'Incident decision recorded and the account notified.');
        }
    } catch (Throwable $e) {
        flash('error', $e instanceof DomainException || $e instanceof InvalidArgumentException ? $e->getMessage() : 'The action could not be completed. Please retry.');
    }
    parse_str((string)($_POST['return_query'] ?? ''), $requestedFilters);
    $returnQuery = http_build_query(array_filter(array_intersect_key($requestedFilters, array_flip(['q','state','role','type','threshold'])), 'is_scalar'));
    redirect('/admin/accountability.php' . ($returnQuery !== '' ? '?' . $returnQuery : ''));
}

$search = trim((string)($_GET['q'] ?? ''));
$state = (string)($_GET['state'] ?? 'all');
$role = (string)($_GET['role'] ?? 'all');
$type = (string)($_GET['type'] ?? 'all');
$threshold = (string)($_GET['threshold'] ?? 'all');
$page = max(1, (int)($_GET['page'] ?? 1));
if (!in_array($state, ['all','needs_decision','confirmed_qualifying','justified_excluded','dismissed'], true)) $state = 'all';
if (!in_array($role, ['all','customer','worker'], true)) $role = 'all';
if (!in_array($type, ['all','late_cancellation','customer_no_show','worker_no_show','false_arrival'], true)) $type = 'all';
if (!in_array($threshold, ['all','reminder','warning','admin_review','case_updated'], true)) $threshold = 'all';
$summary = ['total'=>0,'reminders'=>0,'warnings'=>0,'review_accounts'=>0,'needs_decision'=>0,'no_shows'=>0];
$rows = [];
$total = 0;
$pages = 1;
if ($installed) {
    $summary = $pdo->query("SELECT COUNT(*) AS total,
        SUM(threshold_action='reminder') AS reminders,
        SUM(threshold_action='warning') AS warnings,
        COUNT(DISTINCT CASE WHEN threshold_action IN ('admin_review','case_updated') AND created_at>=DATE_SUB(NOW(), INTERVAL 30 DAY) THEN user_id END) AS review_accounts,
        SUM(status IN ('reported','disputed')) AS needs_decision,
        SUM(incident_type IN ('customer_no_show','worker_no_show')) AS no_shows
        FROM booking_accountability_incidents")->fetch(PDO::FETCH_ASSOC);
    $where = [];
    $params = [];
    $selectedIncident = filter_var($_GET['incident'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if ($selectedIncident) { $where[] = 'i.id=?'; $params[] = $selectedIncident; }
    if ($search !== '') {
        $where[] = '(u.name LIKE ? OR CAST(i.booking_id AS CHAR) LIKE ? OR CAST(i.id AS CHAR) LIKE ? OR i.reason LIKE ?)';
        $term = '%' . $search . '%';
        array_push($params, $term, $term, $term, $term);
    }
    if ($state === 'needs_decision') $where[] = "i.status IN ('reported','disputed')";
    elseif ($state !== 'all') { $where[] = 'i.status=?'; $params[] = $state; }
    if ($role !== 'all') { $where[] = 'i.user_role=?'; $params[] = $role; }
    if ($type !== 'all') { $where[] = 'i.incident_type=?'; $params[] = $type; }
    if ($threshold !== 'all') { $where[] = 'i.threshold_action=?'; $params[] = $threshold; }
    $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM booking_accountability_incidents i JOIN users u ON u.id=i.user_id' . $whereSql);
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();
    $pages = max(1, (int)ceil($total / 25));
    $page = min($page, $pages);
    $offset = ($page - 1) * 25;
    $sql = "SELECT i.*, u.name AS subject_name, u.is_active AS subject_is_active, u.booking_restricted_until AS subject_restricted_until,
        wp.is_available AS subject_is_available,
        r.name AS reporter_name, b.status AS booking_status,
        (SELECT COUNT(*) FROM booking_accountability_incidents recent WHERE recent.user_id=i.user_id AND recent.status='confirmed_qualifying' AND recent.created_at>=DATE_SUB(NOW(), INTERVAL 30 DAY)) AS current_rolling_count,
        (SELECT cc.id FROM booking_cancellation_cases cc WHERE cc.booking_id=i.booking_id ORDER BY cc.id DESC LIMIT 1) AS cancellation_case_id,
        (SELECT cc.state FROM booking_cancellation_cases cc WHERE cc.booking_id=i.booking_id ORDER BY cc.id DESC LIMIT 1) AS cancellation_case_state
        FROM booking_accountability_incidents i
        JOIN users u ON u.id=i.user_id LEFT JOIN worker_profiles wp ON wp.user_id=u.id JOIN users r ON r.id=i.reported_by_id
        JOIN bookings b ON b.id=i.booking_id" . $whereSql . "
        ORDER BY CASE WHEN i.threshold_action IN ('admin_review','case_updated') AND i.created_at>=DATE_SUB(NOW(), INTERVAL 30 DAY) THEN 0 WHEN i.status IN ('disputed','reported') THEN 1 ELSE 2 END,
        i.created_at DESC, i.id DESC LIMIT 25 OFFSET " . $offset;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
}
$query = $_GET;
unset($query['page']);
$returnQuery = http_build_query($query);
$pageTitle = 'Cancellation & No-Show Tracker';
include __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/admin_section_nav.php';
?>
<div class="page-header"><div><h1>Cancellation &amp; No-Show Tracker</h1><p>Review reported incidents and the existing 30-day accountability record.</p></div><a class="btn btn-ghost btn-sm" href="<?= BASE_URL ?>/admin/complaints.php?tab=cancellations">Cancellation cases</a></div>
<?php adminSectionNav('accountability'); ?>
<?php if ($error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success" role="status"><?= e($success) ?></div><?php endif; ?>
<?php if (!$installed): ?><div class="admin-panel admin-empty">Accountability records are unavailable in this database.</div>
<?php else: ?>
<div class="admin-workspace">
  <div class="admin-metric-strip" aria-label="Accountability summary">
    <div class="admin-metric"><span>Recorded incidents</span><strong><?= number_format((int)$summary['total']) ?></strong></div>
    <div class="admin-metric"><span>Automatic reminders</span><strong><?= number_format((int)$summary['reminders']) ?></strong></div>
    <div class="admin-metric"><span>Third-incident warnings</span><strong><?= number_format((int)$summary['warnings']) ?></strong></div>
    <a class="admin-metric" href="?threshold=admin_review"><span>Accounts escalated for review</span><strong><?= number_format((int)$summary['review_accounts']) ?></strong></a>
  </div>
  <div class="admin-workspace-head"><div><h2>Incident history</h2><p><?= (int)$summary['needs_decision'] ?> awaiting a decision · <?= (int)$summary['no_shows'] ?> no-show records · escalated cases appear first</p></div></div>
  <section class="admin-panel" aria-label="Incident search and filters">
    <form method="get" class="admin-filterbar">
      <label>Search <input class="form-control" type="search" name="q" value="<?= e($search) ?>" placeholder="Person, booking, reason"></label>
      <label>Decision <select class="form-control" name="state"><?php foreach (['all'=>'All decisions','needs_decision'=>'Needs decision','confirmed_qualifying'=>'Confirmed','justified_excluded'=>'Justified','dismissed'=>'Dismissed'] as $v=>$label): ?><option value="<?= e($v) ?>" <?= $state===$v?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
      <label>Role <select class="form-control" name="role"><?php foreach (['all'=>'Both roles','customer'=>'Customer','worker'=>'Worker'] as $v=>$label): ?><option value="<?= e($v) ?>" <?= $role===$v?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
      <label>Incident <select class="form-control" name="type"><?php foreach (['all'=>'All types','late_cancellation'=>'Late cancellation','customer_no_show'=>'Customer no-show','worker_no_show'=>'Worker no-show','false_arrival'=>'False arrival'] as $v=>$label): ?><option value="<?= e($v) ?>" <?= $type===$v?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
      <label>Automatic action <select class="form-control" name="threshold"><?php foreach (['all'=>'All actions','reminder'=>'Reminder','warning'=>'Warning','admin_review'=>'Review opened','case_updated'=>'Case updated'] as $v=>$label): ?><option value="<?= e($v) ?>" <?= $threshold===$v?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
      <button class="btn btn-primary" type="submit">Apply filters</button>
      <a class="btn btn-ghost" href="<?= BASE_URL ?>/admin/accountability.php">Clear</a>
    </form>
  </section>
  <section class="admin-panel" aria-label="Accountability incidents">
    <div class="admin-workspace-head"><h2><?= number_format($total) ?> incidents</h2><span>Rolling count reflects confirmed incidents in the past 30 days</span></div>
    <div class="admin-table-scroll admin-accountability-table"><table class="table"><thead><tr><th>Incident / booking</th><th>Account</th><th>Type &amp; reason</th><th>30-day record</th><th>Status</th><th>Decision</th></tr></thead><tbody>
      <?php if (!$rows): ?><tr><td colspan="6" class="admin-empty">No incidents match these filters.</td></tr><?php endif; ?>
      <?php foreach ($rows as $item): $open = in_array($item['status'], ['reported','disputed'], true); $priority = in_array($item['threshold_action'], ['admin_review','case_updated'], true) && strtotime($item['created_at']) >= strtotime('-30 days'); ?>
      <tr id="incident-<?= (int)$item['id'] ?>" class="<?= $priority?'admin-priority':'' ?>">
        <td><strong>#<?= (int)$item['id'] ?></strong><div class="admin-case-detail"><a href="<?= BASE_URL ?>/admin/bookings.php?q=<?= (int)$item['booking_id'] ?>">Booking #<?= (int)$item['booking_id'] ?></a> · <?= e(str_replace('_',' ',(string)$item['booking_status'])) ?></div><div class="admin-case-detail"><?= e(date('M j, Y g:i A', strtotime($item['created_at']))) ?></div><?php if ($item['cancellation_case_id']): ?><div class="admin-case-detail"><a href="<?= BASE_URL ?>/admin/complaints.php?tab=cancellations&amp;case=<?= (int)$item['cancellation_case_id'] ?>">Cancellation case #<?= (int)$item['cancellation_case_id'] ?></a> · <?= e(str_replace('_',' ',(string)$item['cancellation_case_state'])) ?></div><?php endif; ?></td>
        <td>
          <strong><?= e($item['subject_name']) ?></strong>
          <div class="admin-case-detail"><?= e(ucfirst($item['user_role'])) ?> · <a href="<?= BASE_URL ?>/admin/users.php?q=<?= urlencode($item['subject_name']) ?>">Account</a></div>
          <div class="admin-case-detail">Reported by <?= e($item['reporter_name']) ?></div>
          <?php
            $subjActive = (int)($item['subject_is_active'] ?? 1) === 1;
            $subjRestricted = ($item['user_role'] === 'customer') && !empty($item['subject_restricted_until']) && strtotime((string)$item['subject_restricted_until']) > time();
            $subjWorkerOnline = ($item['user_role'] === 'worker') && (int)($item['subject_is_available'] ?? 0) === 1;
          ?>
          <div style="display:flex;gap:.3rem;flex-wrap:wrap;margin-top:.35rem;">
            <span class="badge <?= $subjActive ? 'badge-success' : 'badge-danger' ?>"><?= $subjActive ? 'Active' : 'Suspended' ?></span>
            <?php if ($subjRestricted): ?><span class="badge badge-warning">Restricted</span><?php endif; ?>
            <?php if ($subjWorkerOnline): ?><span class="badge badge-info">Online</span><?php endif; ?>
          </div>
          <details class="p6-disclosure" style="margin-top:.5rem;">
            <summary style="font-size:.78rem;min-height:32px;">Enforcement actions</summary>
            <div style="display:grid;gap:.55rem;margin-top:.4rem;">
              <form method="post" class="admin-case-form">
                <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                <input type="hidden" name="action" value="issue_warning">
                <input type="hidden" name="target_user_id" value="<?= (int)$item['user_id'] ?>">
                <input type="hidden" name="booking_id" value="<?= (int)$item['booking_id'] ?>">
                <input type="hidden" name="return_query" value="<?= e($returnQuery) ?>">
                <input type="text" class="form-control" name="enforcement_reason" minlength="5" maxlength="500" required placeholder="Warning message...">
                <button type="submit" class="btn btn-outline btn-sm" data-confirm="Send formal warning to <?= e($item['subject_name']) ?>?">Issue Warning</button>
              </form>
              <form method="post" class="admin-case-form">
                <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                <input type="hidden" name="action" value="<?= $subjActive ? 'suspend_account' : 'restore_account' ?>">
                <input type="hidden" name="target_user_id" value="<?= (int)$item['user_id'] ?>">
                <input type="hidden" name="return_query" value="<?= e($returnQuery) ?>">
                <input type="text" class="form-control" name="enforcement_reason" <?= $subjActive ? 'minlength="5" required' : '' ?> maxlength="500" placeholder="<?= $subjActive ? 'Suspension rationale...' : 'Restore note (optional)' ?>">
                <button type="submit" class="btn <?= $subjActive ? 'btn-danger' : 'btn-primary' ?> btn-sm" data-confirm="<?= $subjActive ? 'Suspend ' . e($item['subject_name']) . '\'s account?' : 'Restore ' . e($item['subject_name']) . '\'s account?' ?>"><?= $subjActive ? 'Suspend Account' : 'Restore Account' ?></button>
              </form>
              <?php if ($item['user_role'] === 'customer'): ?>
                <?php if ($subjRestricted): ?>
                <form method="post" class="admin-case-form">
                  <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                  <input type="hidden" name="action" value="lift_restriction">
                  <input type="hidden" name="target_user_id" value="<?= (int)$item['user_id'] ?>">
                  <input type="hidden" name="return_query" value="<?= e($returnQuery) ?>">
                  <button type="submit" class="btn btn-ghost btn-sm" data-confirm="Lift booking restriction for <?= e($item['subject_name']) ?>?">Lift Restriction</button>
                </form>
                <?php else: ?>
                <form method="post" class="admin-case-form">
                  <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                  <input type="hidden" name="action" value="restrict_customer">
                  <input type="hidden" name="target_user_id" value="<?= (int)$item['user_id'] ?>">
                  <input type="hidden" name="return_query" value="<?= e($returnQuery) ?>">
                  <select class="form-select" name="restriction_days" required><option value="7">7 days</option><option value="14">14 days</option><option value="30">30 days</option></select>
                  <input type="text" class="form-control" name="enforcement_reason" minlength="5" maxlength="500" required placeholder="Restriction rationale...">
                  <button type="submit" class="btn btn-danger btn-sm" data-confirm="Restrict new bookings for <?= e($item['subject_name']) ?>?">Restrict Customer</button>
                </form>
                <?php endif; ?>
              <?php elseif ($subjWorkerOnline): ?>
                <form method="post" class="admin-case-form">
                  <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                  <input type="hidden" name="action" value="force_worker_offline">
                  <input type="hidden" name="target_user_id" value="<?= (int)$item['user_id'] ?>">
                  <input type="hidden" name="return_query" value="<?= e($returnQuery) ?>">
                  <input type="text" class="form-control" name="enforcement_reason" minlength="5" maxlength="500" required placeholder="Reason for setting offline...">
                  <button type="submit" class="btn btn-danger btn-sm" data-confirm="Force <?= e($item['subject_name']) ?> offline now?">Force Worker Offline</button>
                </form>
              <?php endif; ?>
            </div>
          </details>
        </td>
        <td><strong><?= e(ucwords(str_replace('_',' ',$item['incident_type']))) ?></strong><div class="admin-case-detail"><?= e($item['reason']) ?></div><?php if ($item['dispute_text']): ?><div class="admin-case-detail"><strong>Dispute:</strong> <?= e($item['dispute_text']) ?></div><?php endif; ?><?php if ($item['evidence_summary']): ?><div class="admin-case-detail"><strong>Evidence:</strong> <?= e($item['evidence_summary']) ?></div><?php endif; ?></td>
        <td><strong><?= (int)$item['current_rolling_count'] ?> current</strong><?php if ($item['rolling_30d_count'] !== null): ?><div class="admin-case-detail"><?= (int)$item['rolling_30d_count'] ?> at decision</div><?php endif; ?></td>
        <td><span class="badge <?= $open?'badge-warning':($priority?'badge-danger':'badge-neutral') ?>"><?= e(ucwords(str_replace('_',' ',$item['status']))) ?></span><div class="admin-case-detail"><?= e(ucwords(str_replace('_',' ',$item['threshold_action']))) ?></div></td>
        <td><?php if ($open): ?><form method="post" class="admin-case-form"><input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="incident_id" value="<?= (int)$item['id'] ?>"><input type="hidden" name="return_query" value="<?= e($returnQuery) ?>"><label class="sr-only" for="decision-<?= (int)$item['id'] ?>">Decision</label><select class="form-control" id="decision-<?= (int)$item['id'] ?>" name="decision" required><option value="confirmed_qualifying">Confirm qualifying</option><option value="justified_excluded">Justified, exclude</option><option value="dismissed">Dismiss</option></select><label class="sr-only" for="notes-<?= (int)$item['id'] ?>">Resolution rationale</label><textarea class="form-control" id="notes-<?= (int)$item['id'] ?>" name="admin_notes" minlength="5" maxlength="1000" rows="3" required placeholder="Resolution rationale"></textarea><button class="btn btn-primary btn-sm" type="submit" data-confirm="Record this accountability decision?">Record decision</button></form><?php else: ?><div class="admin-case-detail"><?= e((string)$item['admin_notes']) ?></div><?php endif; ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody></table></div>
    <div class="admin-pager"><span>Page <?= $page ?> of <?= $pages ?></span><div class="admin-pager-links"><?php if ($page>1): ?><a class="btn btn-ghost btn-sm" href="?<?= e(http_build_query($query+['page'=>$page-1])) ?>">Previous</a><?php endif; ?><?php if ($page<$pages): ?><a class="btn btn-ghost btn-sm" href="?<?= e(http_build_query($query+['page'=>$page+1])) ?>">Next</a><?php endif; ?></div></div>
  </section>
</div>
<?php if (SpecificQuoteSettlementService::schemaReady($pdo)): ?>
<?php
$selectedSettlement = filter_var($_GET['settlement'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
$settlementQuery = $pdo->prepare("SELECT s.*, c.name AS customer_name, w.name AS worker_name
    FROM booking_settlements s
    JOIN bookings b ON b.id=s.booking_id
    JOIN users c ON c.id=b.customer_id
    JOIN users w ON w.id=b.worker_id
    WHERE (?=0 OR s.id=?)
    ORDER BY FIELD(s.status,'disputed','proposed','approved','admin_resolved','rejected'), s.created_at DESC
    LIMIT 50");
$settlementQuery->execute([(int)$selectedSettlement,(int)$selectedSettlement]);
$settlements = $settlementQuery->fetchAll(PDO::FETCH_ASSOC);
?>
<section class="admin-panel" aria-label="Specific-quote cash settlements">
  <div class="admin-workspace-head"><div><h2>Cash settlement review</h2><p>Resolve disputed or proposed specific-quote settlements.</p></div></div>
  <div class="admin-table-scroll">
    <table class="table">
      <thead><tr><th>Settlement</th><th>Booking</th><th>Parties</th><th>Agreed / Proposed</th><th>Status</th><th>Resolution</th></tr></thead>
      <tbody>
      <?php if (!$settlements): ?>
        <tr><td colspan="6" class="admin-empty">No cash settlements recorded.</td></tr>
      <?php else: foreach ($settlements as $settlement): ?>
        <tr id="settlement-<?= (int)$settlement['id'] ?>">
          <td><strong>#<?= (int)$settlement['id'] ?></strong></td>
          <td><a href="<?= BASE_URL ?>/quotation_requests.php?id=<?= (int)$settlement['booking_id'] ?>">Booking #<?= (int)$settlement['booking_id'] ?></a></td>
          <td><?= e($settlement['customer_name']) ?> / <?= e($settlement['worker_name']) ?></td>
          <td>₱<?= BookingPricing::formatQuoteAmount($settlement['agreed_quote_total']) ?> / ₱<?= number_format((float)$settlement['proposed_settlement_amount'], 2) ?></td>
          <td><span class="badge <?= ($settlement['status'] === 'disputed') ? 'badge-warning' : 'badge-neutral' ?>"><?= e(ucwords(str_replace('_',' ',(string)$settlement['status']))) ?></span>
            <?php if (!empty($settlement['dispute_reason'])): ?><div class="admin-case-detail"><strong>Dispute:</strong> <?= e($settlement['dispute_reason']) ?></div><?php endif; ?>
            <?php if (!empty($settlement['adjustment_notes'])): ?><div class="admin-case-detail"><?= e($settlement['adjustment_notes']) ?></div><?php endif; ?>
          </td>
          <td>
          <?php if (in_array($settlement['status'], ['proposed','disputed'], true)): ?>
            <form method="post" class="admin-case-form">
              <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
              <input type="hidden" name="action" value="resolve_specific_settlement">
              <input type="hidden" name="settlement_id" value="<?= (int)$settlement['id'] ?>">
              <label class="sr-only" for="approved-<?= (int)$settlement['id'] ?>">Approved amount</label>
              <input class="form-control" id="approved-<?= (int)$settlement['id'] ?>" type="number" step="0.01" min="0" name="approved_amount" value="<?= e((string)$settlement['proposed_settlement_amount']) ?>" required>
              <label class="sr-only" for="settlement-notes-<?= (int)$settlement['id'] ?>">Resolution rationale</label>
              <textarea class="form-control" id="settlement-notes-<?= (int)$settlement['id'] ?>" name="admin_notes" minlength="5" maxlength="1000" rows="3" required placeholder="Resolution rationale"></textarea>
              <button class="btn btn-primary btn-sm" type="submit" data-confirm="Resolve this cash settlement?">Resolve settlement</button>
            </form>
          <?php else: ?>
            <strong>Approved ₱<?= number_format((float)($settlement['approved_settlement_amount'] ?? 0), 2) ?></strong>
            <?php if (!empty($settlement['admin_notes'])): ?><div class="admin-case-detail"><?= e($settlement['admin_notes']) ?></div><?php endif; ?>
          <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endif; ?>
<?php endif; ?>
<?php include __DIR__ . '/../includes/footer.php'; ?>
