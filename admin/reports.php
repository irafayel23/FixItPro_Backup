<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/auth.php';
requireLogin(ROLE_ADMIN);
require_once __DIR__.'/../includes/classes/AdminReports.php';
header('Cache-Control: private, no-store');
$pdo=getDB();
$pageTitle='Reports & Audit';
try {
    $report=new AdminReports($pdo,$_GET);
    $filters=$report->filters;
    $type=$filters['type'];
    $url=static fn(array $changes)=>BASE_URL.'/admin/reports.php?'.http_build_query(
        array_filter(array_replace($filters,$changes),static fn($v)=>$v!==''));
    if (($_GET['export']??'')==='csv') {
        $records=$report->rows();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="fixitpro-'.$type.'-'.date('Y-m-d').'.csv"');
        $out=fopen('php://output','wb');
        $report->writeCsv($out,$records);
        fclose($out);
        exit;
    }
    // Keep the counters, charts and current page on one consistent database snapshot.
    $ownsTransaction=!$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->beginTransaction();
    }
    $summary=$report->summary();
    $pages=max(1,(int)ceil($summary['total']/AdminReports::PAGE_SIZE));
    $page=min($pages,max(1,(int)($_GET['page']??1)));
    $rows=$report->rows($page)->fetchAll(PDO::FETCH_ASSOC);
    $statuses=(new AdminReports($pdo,['type'=>$type]))->breakdown('status');
    if ($filters['status']!=='') $statuses[$filters['status']] ??= 0;
    ksort($statuses);
    $monthly=$report->breakdown('month');
    $distribution=$type==='booking' ? $report->services() : $report->breakdown('type');
    if ($ownsTransaction) $pdo->commit();
} catch (Throwable $error) {
    if (!empty($ownsTransaction) && $pdo->inTransaction()) $pdo->rollBack();
    $invalid=$error instanceof DomainException;
    if (!$invalid) error_log('Admin reports failed: '.$error->getMessage());
    http_response_code($invalid?422:500);
    $message=$invalid ? $error->getMessage() : 'Reports are unavailable. No totals were calculated.';
    if (($_GET['export']??'')==='csv') { header('Content-Type: text/plain'); exit($message); }
    include __DIR__.'/../includes/header.php';
    echo '<p class="alert alert-danger" role="alert">'.e($message).'</p><a class="btn btn-outline" href="'.e(BASE_URL).'/admin/reports.php">Reset filters</a>';
    include __DIR__.'/../includes/footer.php';
    return;
}
$extraHead='<link rel="stylesheet" href="'.e(BASE_URL).'/assets/css/admin_reports.css?v='.filemtime(__DIR__.'/../assets/css/admin_reports.css').'">';
include __DIR__.'/../includes/header.php';
?>
<div class="page-header">
  <div><h1>Reports &amp; Audit</h1><p>Review system records and open the corresponding administrator controls.</p></div>
  <div class="report-actions">
    <button type="button" class="btn btn-outline" onclick="window.print()">Print page</button>
    <a class="btn btn-primary" download href="<?= e($url(['export'=>'csv'])) ?>">Download CSV (<?= number_format($summary['total']) ?>)</a>
  </div>
</div>
<div class="admin-workspace report-workspace">
  <nav class="report-actions" aria-label="Report types">
    <?php foreach (AdminReports::TYPES as $key=>$label): ?>
      <a class="btn btn-sm <?= $type===$key?'btn-primary':'btn-outline' ?>" <?= $type===$key?'aria-current="page"':'' ?>
         href="<?= e($url(['type'=>$key,'status'=>'','attention'=>$key==='audit'?'':$filters['attention']])) ?>"><?= e($label) ?></a>
    <?php endforeach ?>
  </nav>
  <section class="admin-panel">
    <form method="get" class="report-filters" action="<?= BASE_URL ?>/admin/reports.php">
      <input type="hidden" name="type" value="<?= e($type) ?>">
      <label>Search<input class="form-control" type="search" name="q" value="<?= e($filters['q']) ?>" placeholder="Name, details or ID" maxlength="120"></label>
      <label>From<input class="form-control" type="date" name="from" value="<?= e($filters['from']) ?>"></label>
      <label>Through<input class="form-control" type="date" name="to" value="<?= e($filters['to']) ?>"></label>
      <label>Status<select name="status" class="form-control"><option value="">All statuses</option>
        <?php foreach ($statuses as $state=>$count): ?>
          <option value="<?= e($state) ?>" <?= $state===$filters['status']?'selected':'' ?>><?= e(AdminReports::label($state)) ?></option>
        <?php endforeach ?>
      </select></label>
      <?php if ($type!=='audit'): ?>
      <label class="report-check"><input type="checkbox" name="attention" value="1" <?= $filters['attention']?'checked':'' ?>> Needs admin action</label>
      <?php endif ?>
      <button class="btn btn-primary" type="submit">Generate report</button>
      <a class="btn btn-ghost" href="?type=<?= e($type) ?>">Reset</a>
    </form>
    <p class="admin-report-caption">Dates include both days in Manila time. Bookings use their creation date. Cases use the date opened. Direct cancellations use the cancellation history or last booking update.</p>
  </section>
  <?php
    $metrics=match($type) {
        'booking'=>['total'=>'Bookings','completed'=>'Completed','pending'=>'Pending or awaiting quote','active'=>'Arrived or in progress','cancelled'=>'Cancelled'],
        'audit'=>['total'=>'Audit entries','bookings'=>'Linked bookings'],
        default=>['total'=>'Matching records','bookings'=>'Distinct bookings','actionable'=>'Needs admin action','disputes'=>'Dispute records']
    };
  ?>
  <div class="admin-metric-strip">
    <?php foreach ($metrics as $key=>$label): ?>
      <div class="admin-metric"><span><?= e($label) ?></span><strong data-total="<?= e($key) ?>"><?= number_format($summary[$key]) ?></strong></div>
    <?php endforeach ?>
  </div>
  <section class="admin-panel">
    <div class="admin-workspace-head"><div><h2><?= e(AdminReports::TYPES[$type]) ?></h2>
      <p><?= number_format($summary['total']) ?> matching records · Page <?= $page ?> of <?= $pages ?></p>
    </div></div>
    <?php if (in_array($type,['all','dispute','cancellation'],true)): ?>
    <p class="admin-report-caption">Direct cancellations appear as cancelled bookings in All operations. Each booking, complaint, review report, incident, settlement and cancellation case is a separate record. Disputes include cash complaints, completion disputes and challenged incidents or settlements. A linked payment dispute counts once.</p>
    <?php endif ?>
    <div class="admin-table-scroll">
      <table class="table">
        <thead><tr><th>Recorded</th><th>Record</th><th>People</th><th>Details</th><th>Status</th><th>Action</th></tr></thead>
        <tbody>
        <?php if (!$rows): ?><tr><td colspan="6" class="admin-empty">No records match these filters.</td></tr><?php endif ?>
        <?php foreach ($rows as $row): [$action,$link]=AdminReports::action($row); ?>
          <tr data-record="<?= e($row['kind']) ?>-<?= (int)$row['record_id'] ?>">
            <td><?= e(date('M j, Y',strtotime($row['recorded_at']))) ?><br><small><?= e(date('g:i A',strtotime($row['recorded_at']))) ?></small></td>
            <td><strong><?= e(AdminReports::label($row['kind'])) ?> #<?= (int)$row['record_id'] ?></strong>
              <?php if ($row['booking_id'] && $row['kind']!=='booking'): ?><br><a href="bookings.php?booking_id=<?= (int)$row['booking_id'] ?>">Booking #<?= (int)$row['booking_id'] ?></a><?php endif ?>
            </td>
            <td><?= e((string)$row['parties']) ?></td>
            <td class="report-text"><?= e((string)$row['subject']) ?></td>
            <td><span class="badge <?= $row['needs_action']?'badge-warning':'badge-neutral' ?>"><?= e(AdminReports::label($row['state'])) ?></span></td>
            <td><?php if ($row['kind']==='audit'): ?>Read only<?php else: ?>
              <a class="btn btn-sm <?= $row['needs_action']?'btn-primary':'btn-outline' ?>" href="<?= e(BASE_URL.'/admin/'.$link) ?>"><?= e($action) ?></a>
            <?php endif ?></td>
          </tr>
        <?php endforeach ?>
        </tbody>
      </table>
    </div>
    <div class="report-actions">
      <?php if ($page>1): ?><a class="btn btn-outline btn-sm" href="<?= e($url(['page'=>$page-1])) ?>">Previous</a><?php endif ?>
      <?php if ($page<$pages): ?><a class="btn btn-outline btn-sm" href="<?= e($url(['page'=>$page+1])) ?>">Next</a><?php endif ?>
    </div>
  </section>
  <div class="admin-report-grid">
    <?php foreach (['Records by month'=>$monthly,($type==='booking'?'Completed services':'Records by type')=>$distribution] as $heading=>$series): ?>
      <section class="admin-panel"><h2><?= e($heading) ?></h2>
        <?php if ($heading==='Completed services'): ?><p class="admin-report-caption">Each service counts once per completed booking. A booking can include several services.</p><?php endif ?>
        <?php if (!$series): ?><p class="admin-empty">No matching data.</p><?php else: $max=max($series); ?>
          <div class="admin-bars"><?php foreach ($series as $bucket=>$value): ?>
            <div class="admin-bar-row">
              <span><?= e($heading==='Records by month'?date('M Y',strtotime($bucket.'-01')):($heading==='Records by type'?AdminReports::label($bucket):$bucket)) ?></span>
              <div class="admin-bar-track"><span style="width:<?= round(100*$value/$max,2) ?>%"></span></div>
              <strong><?= number_format($value) ?></strong>
            </div>
          <?php endforeach ?></div>
        <?php endif ?>
      </section>
    <?php endforeach ?>
  </div>
</div>
<?php include __DIR__.'/../includes/footer.php'; ?>
