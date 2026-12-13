<?php
// Requires the isolated local demo test schema with Sofia's cleaning service and policy.
if (PHP_SAPI!=='cli') exit;
chdir(dirname(__DIR__));
define('DB_NAME','skilledworker_backupdb_test');
require_once 'includes/db.php';
require_once 'includes/classes/QuotationRequestService.php';
$db=getDB();
if (APP_ENV!=='development' || getenv('FIXITPRO_DEMO_MODE')!=='true' || DB_HOST!=='127.0.0.1'
    || $db->query('SELECT DATABASE()')->fetchColumn()!=='skilledworker_backupdb_test')
throw new RuntimeException('Use an isolated local demo test database.');
putenv('FIXITPRO_CANCELLATION_POLICY_VERSION=2026-11-10-v1');
$policy=['cancellation_policy_version'=>'2026-11-10-v1','cancellation_policy_agreed'=>'1'];
$db->exec("SET time_zone='+08:00'");
$db->beginTransaction();
try {
    $customer=(int)$db->query("SELECT id FROM users WHERE email='maria@example.com'")->fetchColumn();
    $worker=(int)$db->query("SELECT id FROM users WHERE email='sofia@example.com'")->fetchColumn();
    $db->exec("UPDATE users SET default_barangay='Barangay 1',default_lat=10.6765,default_lng=122.9509,address='123 Lacson Street',phone='09171234567' WHERE id=$customer");
    saveCustomerDeclarations($db,$customer,['adult_declared'=>'1','terms_accepted'=>'1','safety_accepted'=>'1']);
    $db->exec("INSERT INTO worker_specific_services
        (worker_id,service_id,starting_price,starting_price_unit,approval_status,evidence_summary,reviewed_by,reviewed_at,is_active)
        SELECT worker_id,10,(SELECT reference_price_lower FROM service_catalog WHERE id=10),'Visit','approved','Synthetic local demo',reviewed_by,NOW(),1
        FROM worker_specific_services WHERE worker_id=3 AND service_id=9");
    $db->exec("INSERT INTO worker_specific_service_credentials
        (worker_id,service_id,certification_id,evidence_role,review_status,reviewed_by,review_notes,reviewed_at,credential_fingerprint)
        SELECT worker_id,10,certification_id,evidence_role,review_status,reviewed_by,review_notes,reviewed_at,credential_fingerprint
        FROM worker_specific_service_credentials WHERE worker_id=3 AND service_id=9");
    foreach ([9,10] as $serviceId) {
        $eligibility=(new WorkerSpecificServiceManagement($db))->eligibility(3,$serviceId,true,null,true);
        if (!$eligibility['eligible']) throw new RuntimeException("Service $serviceId: ".$eligibility['reason']);
    }
    $asCustomer=fn()=>$_SESSION=['user_id'=>$customer,'user_role'=>'customer'];
    $asWorker=fn()=>$_SESSION=['user_id'=>$worker,'user_role'=>'worker'];
    $svc=new QuotationRequestService($db);
    $asCustomer();
    $day=fn($n)=>['scheduled_at'=>date('Y-m-d 09:00:00',strtotime("next Monday +1 week +$n days")),'duration_minutes'=>120];
    $days=json_encode([$day(0),$day(2)]);
    $bid=$svc->create($policy+['services'=>'9,10','worker_id'=>(string)$worker,'description'=>'Please clean household surfaces throughout the house','barangay'=>'Barangay 1','street'=>'Synthetic Lacson Street','house_or_landmark'=>'Near synthetic public landmark','lat'=>'10.6765','lng'=>'122.9509','pin_confirmed'=>'1','request_key'=>bin2hex(random_bytes(16)),'work_days'=>$days]);
    echo "request $bid\n";
    $asWorker();
    $deepPrice=$db->query("SELECT reference_price_lower FROM service_catalog WHERE id=10")->fetchColumn();
    $total=number_format(900+(float)$deepPrice,2,'.','');
    $offer=$policy+['work_days'=>json_encode([$day(0),$day(3)]),'labor'=>[9=>['method'=>'fixed','amount'=>'900.00','scope_note'=>'Clean household surfaces throughout the house'],
        10=>['method'=>'fixed','amount'=>$deepPrice,'scope_note'=>'Deep clean the kitchen and bathroom']]];
    $qid=$svc->offer($bid,$offer);
    echo "offer $qid\n";
    $asCustomer();
    $profile=(int)$db->query("SELECT id FROM worker_profiles WHERE user_id=$worker")->fetchColumn();
    $db->exec("UPDATE worker_schedule SET is_working=0 WHERE worker_id=$profile AND weekday=4");
    try {
            $svc->accept($bid,$qid);
        throw new RuntimeException('Reserved an unavailable day');
    } catch (DomainException $e) {
        if (!str_contains($e->getMessage(),substr($day(3)['scheduled_at'],0,10))) throw $e;
    }
    if ($db->query("SELECT accepted_quotation_id FROM bookings WHERE id=$bid")->fetchColumn()!==null) throw new RuntimeException('Partial reservation');
    $db->exec("UPDATE worker_schedule SET is_working=1 WHERE worker_id=$profile AND weekday=4");
    $svc->accept($bid,$qid);
    echo "accepted\n";
    $asWorker();
    $offer['work_days']=json_encode([$day(0),$day(4)]);
    $revision=$svc->reviseOffer($bid,$offer+['services'=>'9,10','revision_note'=>'Move the last visit to Friday.']);
    $asCustomer();
    $svc->accept($bid,$revision);
    $qid=$revision;
    echo "revised\n";
    $asWorker();
    $booking=$db->query("SELECT * FROM bookings WHERE id=$bid")->fetch();
    $workerSvc=new BookingService($db,$worker,'worker');
    $workerSvc->reschedule($booking,$day(1)['scheduled_at'],$policy);
    $asCustomer();
    (new BookingService($db,$customer,'customer'))->acceptReschedule($booking);
    if(BookingWorkDays::rows($db,$bid,$qid)[0]['scheduled_at']!==$day(1)['scheduled_at'])throw new Exception('replacement did not propagate');
    echo "rescheduled\n";
    $validator=new AppointmentValidator($db);
    foreach([0=>true,1=>false,2=>true,3=>true,4=>false] as $i=>$expected){
        $result=$validator->validateAppointment($worker,$day($i)['scheduled_at'],['context'=>'acceptance','duration_minutes'=>60]);
        if ($result['valid']!==$expected) throw new Exception("overlap day $i ".json_encode($result));
    }
    echo "conflicts passed\n";
    foreach(BookingWorkDays::rows($db,$bid,$qid) as $i=>$row){
        $ts=strtotime($row['scheduled_at'])-600;
        $db->exec("SET timestamp=$ts");
        $travel=new SpecificQuoteTravelService($db,fn()=>$ts*1000);
        $asWorker();
        $auth=$travel->requestReadiness($bid,10,bin2hex(random_bytes(16)));
        $asCustomer();
        $travel->confirmReadiness($bid,(int)$auth['id'],true);
        $asWorker();
        $travel->depart($bid);
        $db->prepare("REPLACE INTO worker_locations(worker_id,booking_id,lat,lng,accuracy_m,fix_timestamp_ms)
            VALUES (?,?,10.6765,122.9509,5,?)")->execute([$worker,$bid,$ts*1000]);
        $travel->confirmWorkerArrival($bid,'gps');
        $asCustomer();
        $travel->confirmCustomerArrival($bid,true);
        $travel->acknowledgeCustomerSafety($bid,true);
        $asWorker();
        $travel->acknowledgeWorkerSafety($bid);
        $travel->startWork($bid);
        echo "started $i\n";
        if(!$i) {
            try {
                    $travel->submitCompletionReport($bid,[]);
                throw new RuntimeException('Final report available too soon');
            } catch (DomainException $e) {
                if (!str_contains($e->getMessage(),'Finish each workday')) throw $e;
            }
        }
        if(!$i)$travel->finishWorkDay($bid,(int)$row['id'],'First stage completed.');
    }
    require_once 'includes/classes/PaymentAcknowledgmentService.php';
    $file=tempnam(sys_get_temp_dir(),'proof');
    file_put_contents($file,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
    try {
        $report=$travel->submitCompletionReport(
        $bid,[9=>['status'=>'completed'],10=>['status'=>'completed']],
        'All work done',
        ['name'=>'proof.png','tmp_name'=>$file,'error'=>0,'size'=>filesize($file),'type'=>'image/png'],true);
    } finally {
        unlink($file);
    }
    try {
        $asCustomer();
        echo $travel->confirmCompletion($bid,true);
        $pay=new PaymentAcknowledgmentService($db);
        $asWorker();
        $p=$pay->recordCash($bid,$worker,$total,'');
        $asCustomer();
        $ack=$pay->confirmPayment($bid,$customer,$p['version'],$total);
        if ($ack['status']!=='confirmed' || count(array_filter(array_column(BookingWorkDays::rows($db,$bid,$qid),'completed_at')))!==2)
        throw new RuntimeException('Project completion or payment failed');
        echo " and payment confirmed\n";
        require_once 'includes/classes/SpecificQuoteReviewService.php';
        $reviews=new SpecificQuoteReviewService($db);
        $first=$reviews->submitOrEditReview($bid,5,'Both visits completed.');
        if ($first['is_published']) throw new RuntimeException('Review published before both evaluations');
        $asWorker();
        $reviews->submitOrEditReview($bid,5,'Customer ready on both days.');
        if ($db->query("SELECT COUNT(*) FROM reviews WHERE booking_id=$bid AND is_published=1")->fetchColumn()!=2)
            throw new RuntimeException('Project evaluations were not published together');
        echo "Both project evaluations published\n";
    } finally {
        $path=$report['worker_completion_evidence'];
        if(preg_match('~^assets/uploads/proofs/[a-f0-9]{32}\.png$~D',$path))unlink($path);
    }
} finally {
    if ($db->inTransaction()) $db->rollBack();
}
