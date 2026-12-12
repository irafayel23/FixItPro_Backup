<?php
// Run against the seeded local demo test database only.
if (PHP_SAPI !== 'cli') exit;
chdir(dirname(__DIR__));
ini_set('session.save_path',sys_get_temp_dir());
define('DB_NAME','skilledworker_backupdb_test');
require_once 'includes/db.php';
if (APP_ENV !== 'development' || DB_HOST !== '127.0.0.1' || getenv('FIXITPRO_DEMO_MODE') !== 'true') {
    throw new RuntimeException('Requires local development demo mode');
}
require_once 'includes/admin_queue_counts.php';
function checkReport(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
require_once 'includes/auth.php';
require_once 'includes/classes/AdminReports.php';
$db=getDB();
if ($db->query('SELECT DATABASE()')->fetchColumn()!=='skilledworker_backupdb_test') throw new Exception('Wrong DB');
$db->beginTransaction();
try {
    $db->exec("INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at)
        VALUES ('Report fixture','reports-qa@demo.invalid','disabled','admin',1,1,NOW())");
    $adminId=(int)$db->lastInsertId();
    loginUser($db->query("SELECT * FROM users WHERE id=$adminId")->fetch());
    $review=$db->query('SELECT * FROM reviews ORDER BY id LIMIT 1')->fetch();
    $bid=(int)$review['booking_id'];
    $customer=(int)$review['customer_id'];
    $worker=(int)$review['worker_id'];
    $rid=(int)$review['id'];
    $db->exec("INSERT INTO complaints(booking_id,complainant_id,against_id,subject,description,status,created_at)
     VALUES ($bid,$customer,$worker,'ReportQA missing work','Test only','under_review','2026-12-31 23:59:59')");
    $cid=(int)$db->lastInsertId();
    $db->exec("INSERT INTO review_reports(review_id,reported_by,reason,status,created_at)
     VALUES ($rid,$worker,'ReportQA review report','pending','2027-01-01 00:00:00')");
    $rr=(int)$db->lastInsertId();
    $db->exec("INSERT INTO booking_cancellation_cases(booking_id,initiator_id,initiator_role,case_type,state,original_status,scheduled_snapshot,reason,is_late,opened_at)
     VALUES ($bid,$customer,'customer','cancellation','pending_admin','accepted',NOW(),'ReportQA cancellation',0,'2026-12-31 16:00:00.123')");
    $cc=(int)$db->lastInsertId();
    $db->exec("INSERT INTO booking_accountability_incidents(booking_id,user_id,user_role,reported_by_id,reported_by_role,incident_type,status,dedupe_key,reason,disputed_at,dispute_text)
     VALUES ($bid,$worker,'worker',$customer,'customer','worker_no_show','disputed','qa-report-temp','ReportQA no show',NOW(),'Synthetic disagreement')");
    $iid=(int)$db->lastInsertId();
    $_SERVER['REQUEST_METHOD']='GET';
    $_SERVER['REQUEST_URI']='/admin/reports.php';
    $_SERVER['SCRIPT_NAME']='/admin/reports.php';

    $filter = fn(array $f=[])=>new AdminReports($db,$f+['q'=>'ReportQA']);
    $all=$filter();
    $summary=$all->summary();
    checkReport($summary['total']==4 && $summary['bookings']==1 && $summary['actionable']==4
        && $summary['disputes']==1,'Case summary');
    foreach (['type','month','status'] as $by) {
        checkReport(array_sum($all->breakdown($by))==4,"Grouping by $by");
    }
    $day=$filter(['from'=>'2027-01-01','to'=>'2027-01-01']);
    checkReport($day->summary()['total']==2 && $filter(['to'=>'2026-12-31','type'=>'complaint'])->summary()['total']==1,'Manila boundary');
    $stream=fopen('php://memory','w+');
    $day->writeCsv($stream,$day->rows());
    rewind($stream);
    $data=stream_get_contents($stream);
    checkReport(str_contains($data,'ReportQA cancellation') && str_contains($data,'ReportQA review report')
        && !str_contains($data,'ReportQA missing work'),'CSV matches filters');
    foreach (['complaint'=>$cid,'report'=>$rr,'incident'=>$iid,'cancellation'=>$cc,'dispute'=>$iid] as $type=>$id) {
        $rows=$filter(['type'=>$type])->rows()->fetchAll();
        checkReport(count($rows)===1 && $rows[0]['record_id']==$id && str_contains(AdminReports::action($rows[0])[1],(string)$id),$type);
    }
    foreach ([['from'=>'2027-02-29'],['from'=>'2027-02-01','to'=>'2027-01-01'],['type'=>'unknown']] as $input) {
        try { $filter($input); throw new RuntimeException('Invalid input accepted'); }
        catch (DomainException $expected) {}
    }
    $counts=getAdminQueueCounts($db);
    foreach (['complaints','review_reports','cancellations_pending'] as $key) {
        checkReport($counts[$key]>=1,"Queue $key");
    }
    $db->exec("UPDATE complaints SET status='resolved' WHERE id=$cid");
    checkReport($filter(['attention'=>'1'])->summary()['total']==3 && $filter(['status'=>'resolved'])->summary()['total']==1,'Status updates');
    $bookings=new AdminReports($db,['type'=>'booking']);
    checkReport($bookings->summary()['completed']==$db->query("SELECT COUNT(*) FROM bookings WHERE status='completed'")->fetchColumn(),'Completed jobs');
    $auditInsert=$db->prepare("INSERT INTO admin_audit_log(admin_id,action,target_type,target_id,reason)
        VALUES (?, 'report_test', 'booking', ?, ?)");
    for ($i=0;$i<26;$i++) $auditInsert->execute([$adminId,$bid,"ReportQA audit $i"]);
    $audit=$filter(['type'=>'audit']);
    $ids=array_merge($audit->rows(1)->fetchAll(PDO::FETCH_COLUMN,1),$audit->rows(2)->fetchAll(PDO::FETCH_COLUMN,1));
    checkReport(count(array_unique($ids))===26 && $audit->summary()['total']==26,'Pagination');
    rewind($stream);
    ftruncate($stream,0);
    $audit->writeCsv($stream,$audit->rows());
    rewind($stream);
    checkReport(substr_count(stream_get_contents($stream),'ReportQA audit')===26,'CSV includes all pages');
    fclose($stream);
    $_GET=['q'=>'ReportQA'];
    ob_start();
    require 'admin/reports.php';
    $html=ob_get_clean();
    checkReport(substr_count($html,'data-record=')===4,'Rendered records');
} finally {
    if ($db->inTransaction()) $db->rollBack();
    if (session_status()===PHP_SESSION_ACTIVE) session_destroy();
}
echo "Admin report checks passed.\n";
