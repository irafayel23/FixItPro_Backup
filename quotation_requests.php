<?php
require_once __DIR__.'/includes/auth.php';
requireLogin();require_once __DIR__.'/includes/classes/QuotationRequestService.php';require_once __DIR__.'/includes/classes/BookingCancellation.php';require_once __DIR__.'/includes/classes/SpecificQuoteTravelService.php';
$pdo=getDB();$requestsEnabled=QuotationRequestService::enabled($pdo);
require_once __DIR__.'/includes/work_day_view.php';
$actor=getCurrentUser();$role=$actor['role'];if(!in_array($role,['customer','worker','admin'],true)){http_response_code(403);exit;}
$newCancellationPolicy=null;
$newCancellationPolicyUnavailable=false;
if($role==='customer'&&isset($_GET['new'])&&$requestsEnabled){
    try{$newCancellationPolicy=BookingCancellation::enrollment($pdo);}
    catch(Throwable $exception){$newCancellationPolicyUnavailable=true;error_log('Quotation request form could not load the configured cancellation policy.');}
}
$service=new QuotationRequestService($pdo);$error='';$bid=filter_var($_GET['booking_id']??$_GET['id']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);if($bid===false){http_response_code(400);exit('Invalid request.');}
if(!$requestsEnabled){
    if($_SERVER['REQUEST_METHOD']==='POST'||isset($_GET['new'])){http_response_code(403);exit('Specific-service requests are staged for the isolated test environment.');}
    if($bid>0?!QuotationRequestService::readOnlyBookingAccessible($pdo,$bid,$role,(int)$actor['id']):!QuotationRequestService::hasReadOnlyListRecords($pdo,$role,(int)$actor['id'])){
        http_response_code(403);exit('Specific-service requests are staged for the isolated test environment.');
    }
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    verifyCsrf();
    try{
        $action=$_POST['action']??'';
        $prepared=false;
        $publishedQuotationId=0;
        if($action==='prepare'&&$role==='customer'){
            SpecificServiceDiscovery::ids($_POST['services']??null);
            if(!isWithinBacolodBoundary($_POST['lat']??null,$_POST['lng']??null))throw new DomainException('Choose a service location inside Bacolod City.');
            $prepared=true;
        }
        elseif($action==='create'){
            if($newCancellationPolicyUnavailable)throw new DomainException('The cancellation policy could not be verified. Please refresh and try again.',503);
            $bid=$service->create($_POST, $_FILES);
        }
        elseif($action==='offer')$publishedQuotationId=$service->offer($bid,$_POST);
        elseif($action==='revise_offer')$service->reviseOffer($bid,$_POST);
        elseif($action==='accept')$service->accept($bid,(int)($_POST['quotation_id']??0));
        elseif($action==='cancel_pending')(new SpecificQuoteTravelService($pdo))->cancelBeforeDeparture($bid,is_string($_POST['reason']??null)?$_POST['reason']:'');
        elseif(in_array($action,['reject','withdraw','decline'],true))$service->respond($bid,(int)($_POST['quotation_id']??0),$action,QuotationRequestService::text($_POST['reason']??null,1000));
        else throw new DomainException('Acceptance and arbitrary transitions are unavailable.');
        if(!$prepared){
            $redirect=BASE_URL.'/quotation_requests.php?id='.$bid;
            if($publishedQuotationId>0)$redirect.='#quotation-'.$publishedQuotationId;
            header('Location: '.$redirect);
            exit;
        }
    }catch(DomainException|InvalidArgumentException $e){$error=$e->getMessage();}catch(Throwable $e){$error='The request could not be saved. Refresh and try again.';}
}
$detail=null;if($bid){try{$detail=$service->view($bid,!$requestsEnabled);}catch(DomainException $e){http_response_code(403);exit('Request unavailable.');}}
$workerCancellationPolicy=null;
$workerCancellationPolicyUnavailable=false;
$workerCancellationAgreementRequired=false;
if($detail&&$role==='worker'&&!empty($detail['cancellation_policy_version'])){
    try{
        $workerCancellationPolicy=BookingCancellation::policy($pdo,(string)$detail['cancellation_policy_version']);
        if(!$workerCancellationPolicy)throw new RuntimeException('Booking cancellation policy is unavailable.');
        $workerCancellationAgreementRequired=!BookingCancellation::workerAcknowledged($pdo,(int)$actor['id'],(string)$detail['cancellation_policy_version']);
    }catch(Throwable $exception){
        $workerCancellationPolicyUnavailable=true;
        error_log('Quotation request could not verify the worker cancellation policy.');
    }
}
$bookingComplaints=[];
$ownGeneralComplaint=false;
if($detail&&in_array($role,['customer','worker'],true)){
    $complaintsStmt=$pdo->prepare("SELECT c.id,c.complainant_id,c.subject,c.complaint_type,c.status,c.created_at,cu.role AS complainant_role
        FROM complaints c JOIN users cu ON cu.id=c.complainant_id
        WHERE c.booking_id=? AND c.dispute_scope='general' ORDER BY c.id DESC");
    $complaintsStmt->execute([$bid]);
    $bookingComplaints=$complaintsStmt->fetchAll(PDO::FETCH_ASSOC);
    foreach($bookingComplaints as $complaint)if((int)$complaint['complainant_id']===(int)$actor['id'])$ownGeneralComplaint=true;
}
// Validation sees original input. Only string-safe values may be redisplayed.
foreach(['worker_id','preferred_at','proposed_at','description','request_key','services','barangay','street','house_or_landmark','lat','lng'] as $field)if(isset($_POST[$field])&&!is_string($_POST[$field]))$_POST[$field]='';
if(isset($_POST['quantities']))$_POST['quantities']=is_array($_POST['quantities'])?array_map(static fn($v)=>is_string($v)?$v:'',$_POST['quantities']):[];
foreach(['worker_id','preferred_at','lat','lng','services'] as $field)if(isset($_GET[$field])&&!is_string($_GET[$field]))$_GET[$field]='';
$newSelection=$_POST['services']??($_GET['services']??'');try{$newSelectedIds=SpecificServiceDiscovery::ids($newSelection);}catch(DomainException $e){$newSelectedIds=[];}
$newWorkerId=$_POST['worker_id']??($_GET['worker_id']??'');
$workerName='';
if(ctype_digit((string)$newWorkerId)&&(int)$newWorkerId>0){
    $wq=$pdo->prepare("SELECT name FROM users WHERE id=? AND role='worker' AND is_active=1");
    $wq->execute([(int)$newWorkerId]);
    $workerName=(string)($wq->fetchColumn()?:'');
}
$discoveryReturnParams=[];
if($newSelectedIds)$discoveryReturnParams['services']=implode(',',$newSelectedIds);
elseif($detail&&!empty($detail['services']))$discoveryReturnParams['services']=implode(',',array_map(static fn($s)=>(int)$s['service_id'],$detail['services']));
if($workerName!==''&&ctype_digit((string)$newWorkerId)&&(int)$newWorkerId>0)$discoveryReturnParams['worker_id']=(int)$newWorkerId;
$discoverBackUrl=BASE_URL.'/customer/discover.php'.($discoveryReturnParams?'?'.http_build_query($discoveryReturnParams):'');
$schedulingMode=is_string($_POST['scheduling_mode']??null)?$_POST['scheduling_mode']:(is_string($_GET['scheduling_mode']??null)?$_GET['scheduling_mode']:'specific');
if(!in_array($schedulingMode,['specific','preferred_period','next_available','urgent'],true))$schedulingMode='specific';
$preferredDate=is_string($_POST['preferred_date']??null)?$_POST['preferred_date']:(is_string($_GET['preferred_date']??null)?$_GET['preferred_date']:'');
$preferredPeriod=is_string($_POST['preferred_period']??null)?$_POST['preferred_period']:(is_string($_GET['preferred_period']??null)?$_GET['preferred_period']:'anytime');
if(!in_array($preferredPeriod,['morning','afternoon','anytime','evening'],true))$preferredPeriod='anytime';
$selectedSuggestionAt=is_string($_POST['preferred_at']??null)?$_POST['preferred_at']:'';
$requestedAt=is_string($_POST['requested_at']??null)?$_POST['requested_at']:'';
if($requestedAt===''&&is_string($_GET['preferred_at']??null))$requestedAt=$_GET['preferred_at'];
if($requestedAt===''&&is_string($_GET['date']??null)&&is_string($_GET['slot']??null)&&preg_match('/^\d{4}-\d{2}-\d{2}$/',$_GET['date'])&&preg_match('/^\d{2}:\d{2}$/',$_GET['slot']))$requestedAt=$_GET['date'].' '.$_GET['slot'].':00';
if($requestedAt===''&&$schedulingMode==='specific')$requestedAt=$selectedSuggestionAt;
$atDate='';$atSlot='';
if(preg_match('/^(\d{4}-\d{2}-\d{2})\s+(\d{2}:\d{2}):\d{2}$/',$requestedAt,$m)){$atDate=$m[1];$atSlot=$m[2];}
$scheduleMinDate=(new DateTimeImmutable('today',new DateTimeZone('Asia/Manila')))->format('Y-m-d');
if($role==='customer'&&isset($_GET['new'])&&$requestsEnabled&&$_SERVER['REQUEST_METHOD']!=='POST'&&$workerName===''){
    header('Location: '.$discoverBackUrl,true,303);
    exit;
}
$pageTitle=$role==='worker'?'Incoming Requests & Quotations':'Specific-service requests and quotations';
$extraHead='<link rel="stylesheet" href="'.e(BASE_URL).'/assets/vendor/leaflet/leaflet.css">';
if($role==='customer')$extraHead.='<link rel="stylesheet" href="'.e(BASE_URL).'/assets/css/customer_phase2b.css?v='.filemtime(__DIR__.'/assets/css/customer_phase2b.css').'">';
elseif($role==='worker')$extraHead.='<link rel="stylesheet" href="'.e(BASE_URL).'/assets/css/worker_phase3a.css?v='.filemtime(__DIR__.'/assets/css/worker_phase3a.css').'">';
include __DIR__.'/includes/header.php';
?>
<div class="page-header <?= $role==='worker'?'worker-requests-header':'' ?>"><div><h1><?= $role==='worker'?'Incoming Requests':'Specific-service requests' ?></h1><p><?= $role==='worker'?'Review new service requests, send transparent quotations, and manage accepted work.':'Review the agreed scope, proposed changes and decisions for this booking.' ?></p></div></div>
<?php if(!$requestsEnabled):?><div class="alert alert-info" role="status">Specific-service rollout is currently disabled for new requests. Showing authorized read-only access to your existing quotation records.</div><?php endif ?>
<?php if($error):?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif ?>
<?php if(!$detail&&isset($_GET['new'])&&$role==='customer'&&$requestsEnabled&&$workerName===''):?><div class="alert alert-info" role="status">Choose services and an eligible worker in discovery before starting a request. <a href="<?= e($discoverBackUrl) ?>">Go to service discovery</a></div><?php endif ?>
<nav class="quotation-page-actions" aria-label="Quotation navigation">
  <a class="btn <?= (!$detail && !isset($_GET['new'])) ? 'btn-primary' : 'btn-outline' ?> btn-sm" href="<?= e(BASE_URL) ?>/quotation_requests.php">All requests</a>
  <?php if($role==='customer'): ?>
    <?php if($requestsEnabled && !$detail): ?><a class="btn btn-ghost btn-sm" href="<?= e($discoverBackUrl) ?>">Change service selection</a><?php endif ?>
    <a class="btn btn-ghost btn-sm" href="<?= e(BASE_URL) ?>/customer/history.php">Booking History</a>
  <?php elseif($role==='worker'): ?>
    <a class="btn btn-ghost btn-sm" href="<?= e(BASE_URL) ?>/worker/dashboard.php">Worker Dashboard</a>
  <?php else: ?>
    <a class="btn btn-ghost btn-sm" href="<?= e(BASE_URL) ?>/admin/bookings.php">Booking Monitor</a>
  <?php endif ?>
</nav>
<?php if(!$detail&&isset($_GET['new'])&&$role==='customer'&&$requestsEnabled&&$workerName!==''):
$selection=$newSelection;$selected=$newSelectedIds;
$defaults=loadCustomerProfileAddress($pdo,(int)$actor['id']);$defaultAddrParts=customerProfileAddressParts($defaults);$defaultLandmark=($defaultAddrParts['house']??'')!==''?$defaultAddrParts['house']:($defaultAddrParts['legacy_landmark']??'');$worker=$newWorkerId;$key=$_POST['request_key']??bin2hex(random_bytes(16));
$requestCatalog=$pdo->query('SELECT s.*,c.name category_name FROM service_catalog s JOIN categories c ON c.id=s.category_id WHERE s.is_active=1 AND s.available_for_new_bookings=1 AND c.is_active=1 ORDER BY c.id,s.id')->fetchAll();
$requestChoice=static function(array $s,bool $checked):string {
    $sid=(int)$s['id'];
    $quantity=is_scalar($_POST['quantities'][$sid]??null)?(string)$_POST['quantities'][$sid]:'1';
    return '<label class="quotation-service-choice" data-request-service-row><span><input type="checkbox" class="request-service" value="'.$sid.'" '.($checked?'checked':'').'> '.e($s['category_name'].' — '.$s['name']).'</span><span>Quantity <input aria-label="'.e($s['name'].' quantity').'" class="form-control" name="quantities['.$sid.']" inputmode="decimal" value="'.e($quantity).'" '.($checked?'':'disabled').'></span><small>'.e($s['reference_price_unit']??'Job').'</small></label>';
};
?>
<div class="card" style="padding:1.25rem;">
<form method="post" id="create-quotation-request-form" data-suggestions-url="<?= e(BASE_URL) ?>/api/appointment_suggestions.php"><input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="create"><input type="hidden" name="request_key" value="<?= e($key) ?>"><input type="hidden" name="worker_id" value="<?= e((string)$worker) ?>">
<?php if($newCancellationPolicyUnavailable): ?><div class="alert alert-danger" role="alert">The required cancellation policy could not be verified. Refresh this page before submitting a request.</div><?php endif ?>
<div class="alert alert-info" role="status" style="margin-bottom:1rem;">Selected worker: <strong><?= e($workerName) ?></strong></div>
<fieldset class="quotation-selected-services" id="request-selected-services"><legend>Requested services and quantities</legend>
<?php foreach($requestCatalog as $s)if(in_array((int)$s['id'],$selected,true))echo $requestChoice($s,true); ?>
<p id="request-empty-services" <?= $selected?'hidden':'' ?>>Select a service below to continue.</p>
</fieldset>
<details class="p6-disclosure quotation-more-services" <?= !$selected?'open':'' ?>><summary>Add or change services</summary><div class="quotation-more-services-list" id="request-other-services">
<?php foreach($requestCatalog as $s)if(!in_array((int)$s['id'],$selected,true))echo $requestChoice($s,false); ?>
</div></details><input type="hidden" name="services" id="request-services" value="<?= e(is_string($selection)?$selection:'') ?>">
<div class="form-group" style="margin-bottom:1rem;"><label>Job description and instructions (at least 5 words)<textarea class="form-control" name="description" required maxlength="2000" rows="3"><?= e($_POST['description']??'') ?></textarea></label></div>
<fieldset class="quick-schedule">
  <legend>Scheduling preference</legend>
  <label for="req-scheduling-mode">What works best for you?</label>
  <select class="form-control" id="req-scheduling-mode" name="scheduling_mode">
    <option value="specific" <?= $schedulingMode==='specific'?'selected':'' ?>>A specific date and time</option>
    <option value="preferred_period" <?= $schedulingMode==='preferred_period'?'selected':'' ?>>A preferred date and time of day</option>
    <option value="urgent" <?= $schedulingMode==='urgent'?'selected':'' ?>>Urgent (today only)</option>
    <option value="next_available" <?= $schedulingMode==='next_available'?'selected':'' ?>>The next available appointment</option>
  </select>
  <div class="quick-schedule-fields" id="req-specific-fields" <?= $schedulingMode==='specific'?'':'hidden' ?>>
    <label for="req-specific-date">Preferred date</label>
    <input class="form-control" type="date" id="req-specific-date" min="<?= e($scheduleMinDate) ?>" value="<?= e($atDate) ?>" <?= $schedulingMode==='specific'?'required':'disabled' ?>>
    <label for="req-specific-slot">Preferred start time</label>
    <select class="form-control" id="req-specific-slot" <?= $schedulingMode==='specific'?'required':'disabled' ?>>
      <option value="">Choose a time</option>
      <?php foreach(AppointmentValidator::STANDARD_SLOTS as $slot): ?><option value="<?= e($slot) ?>" <?= $atSlot===$slot?'selected':'' ?>><?= e(date('g:i A',strtotime($slot))) ?></option><?php endforeach ?>
    </select>
  </div>
  <div class="quick-schedule-fields" id="req-preferred-fields" <?= $schedulingMode==='preferred_period'?'':'hidden' ?>>
    <label for="req-preferred-date">Preferred date</label>
    <input class="form-control" type="date" id="req-preferred-date" name="preferred_date" min="<?= e($scheduleMinDate) ?>" value="<?= e($preferredDate) ?>" <?= $schedulingMode==='preferred_period'?'required':'disabled' ?>>
    <label for="req-preferred-period">Preferred time of day</label>
    <select class="form-control" id="req-preferred-period" name="preferred_period" <?= $schedulingMode==='preferred_period'?'':'disabled' ?>>
      <option value="anytime" <?= $preferredPeriod==='anytime'?'selected':'' ?>>Any time</option>
      <option value="morning" <?= $preferredPeriod==='morning'?'selected':'' ?>>Morning</option>
      <option value="evening" <?= $preferredPeriod==='evening'?'selected':'' ?>>Evening (6 PM to 10 PM)</option>
      <option value="afternoon" <?= $preferredPeriod==='afternoon'?'selected':'' ?>>Afternoon</option>
    </select>
  </div>
  <p class="quick-schedule-help" id="req-schedule-help">Choose a preference and review the worker’s suggested times. Your request does not reserve an appointment.</p>
  <div class="quick-schedule-actions">
    <button class="btn btn-outline" type="button" id="req-find-suggestions" aria-controls="req-suggestions">Find appointment times</button>
  </div>
  <input type="hidden" id="req-preferred-at" name="preferred_at" value="<?= e($selectedSuggestionAt) ?>">
  <input type="hidden" id="req-requested-at" name="requested_at" value="<?= e($requestedAt) ?>">
  <?php workDayEditor(); ?>
  <div class="quick-schedule-suggestions" id="req-suggestions" role="status" aria-live="polite" aria-atomic="true" hidden></div>
</fieldset>
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:.75rem;margin-bottom:1rem;">
<label>Barangay<select class="form-control" name="barangay"><?php foreach(customerProfileBarangays() as $b):?><option <?= $b===($_POST['barangay']??$defaults['default_barangay']??'')?'selected':'' ?>><?= e($b) ?></option><?php endforeach ?></select></label>
<?php foreach(['street'=>['Street',$defaultAddrParts['street']??''],'house_or_landmark'=>['House or landmark',$defaultLandmark]] as $field=>[$label,$value]):?><label><?= e($label) ?><input class="form-control" id="request-<?= $field ?>" name="<?= $field ?>" value="<?= e((string)($_POST[$field]??$value)) ?>" required></label><?php endforeach ?>
</div>
<button type="button" class="btn btn-ghost btn-sm" id="request-use-location">Use current location</button>
<div id="request-map" style="height:280px;margin:.75rem 0;border-radius:var(--radius-md);overflow:hidden;border:1px solid var(--border);"></div>
<p id="request-map-status" role="status" style="color:var(--text-secondary);font-size:.875rem;">Tap the map to refine the service pin, then confirm it below.</p>
<details class="p6-disclosure quotation-coordinate-fallback" id="request-coordinate-fallback"><summary>Map unavailable? Enter the pin coordinates</summary><div class="quotation-coordinate-fields">
<?php foreach(['lat'=>['Service latitude',$_GET['lat']??$defaults['default_lat']??''],'lng'=>['Service longitude',$_GET['lng']??$defaults['default_lng']??'']] as $field=>[$label,$value]):?><label><?= e($label) ?><input class="form-control" id="request-<?= $field ?>" name="<?= $field ?>" value="<?= e((string)($_POST[$field]??$value)) ?>" required></label><?php endforeach ?>
</div></details>
<label style="display:block;margin-bottom:1rem;"><input type="checkbox" name="pin_confirmed" value="1" required> I confirm this pin identifies the service destination.</label>
<label style="display:block;margin-bottom:.6rem;">Who will receive the worker?<select class="form-control" name="recipient_mode" id="request-recipient-mode"><option value="self" <?= ($_POST['recipient_mode']??'self')==='self'?'selected':'' ?>>Myself</option><option value="adult" <?= ($_POST['recipient_mode']??'')==='adult'?'selected':'' ?>>Authorized adult recipient</option></select></label>
<div id="request-recipient-details" class="quotation-recipient-details" <?= ($_POST['recipient_mode']??'self')==='adult'?'':'hidden' ?>><label>Adult recipient name<input class="form-control" name="recipient_name" maxlength="150" value="<?= e(is_scalar($_POST['recipient_name']??null)?(string)$_POST['recipient_name']:'') ?>"></label><label>Recipient mobile<input class="form-control" name="recipient_phone" value="<?= e(is_scalar($_POST['recipient_phone']??null)?(string)$_POST['recipient_phone']:'') ?>"></label><label class="quotation-recipient-consent"><input type="checkbox" name="recipient_consent" value="1" <?= !empty($_POST['recipient_consent'])?'checked':'' ?>> I confirm the adult recipient's status, consent and permission to arrange this service.</label></div>
<?php if($newCancellationPolicy): ?>
<section class="booking-policy-card" aria-labelledby="quotationCancellationPolicyTitle">
  <div class="booking-policy-header">
    <div class="booking-policy-title-wrap">
      <span class="booking-policy-icon-badge" aria-hidden="true"><?= svgIcon('shield',18) ?></span>
      <h3 id="quotationCancellationPolicyTitle" class="booking-policy-title">Cancellation, no-show and rescheduling</h3>
    </div>
    <span class="booking-policy-version-badge" title="Active policy version">v<?= e($newCancellationPolicy['version']) ?></span>
  </div>
  <p id="quotationCancellationPolicySummary" class="booking-policy-summary"><?= e($newCancellationPolicy['summary']) ?></p>
  <details class="p6-disclosure">
    <summary>Read policy details</summary>
    <div style="white-space:pre-wrap;"><?= e($newCancellationPolicy['policy_text']) ?></div>
  </details>
  <div class="booking-policy-link-row">
    <a href="<?= e(BASE_URL) ?>/terms.php?policy_version=<?= rawurlencode($newCancellationPolicy['version']) ?>" target="_blank" rel="noopener" class="booking-policy-link">
      <span class="booking-policy-link-icon" aria-hidden="true"><?= svgIcon('document',14) ?></span>
      <span>Open full cancellation policy</span>
      <span class="policy-link-ext">(opens in a new tab)</span>
    </a>
  </div>
  <input type="hidden" name="cancellation_policy_version" value="<?= e($newCancellationPolicy['version']) ?>">
  <label for="quotationCancellationAgreement" class="checkbox-label booking-policy-agreement-wrap">
    <input type="checkbox" id="quotationCancellationAgreement" name="cancellation_policy_agreed" value="1" class="booking-policy-checkbox" required aria-required="true" aria-describedby="quotationCancellationPolicySummary">
    <span class="booking-policy-label-text">I have read and agree to the booking cancellation policy.</span>
  </label>
</section>
<?php endif; ?>
<button class="btn btn-primary" <?= $newCancellationPolicyUnavailable?'disabled':'' ?>>Submit Quotation Request</button></form>
</div>
<script src="<?= e(BASE_URL) ?>/assets/vendor/leaflet/leaflet.js"></script>
<script src="<?= e(BASE_URL) ?>/assets/js/service_area.js"></script>
<script src="<?= e(BASE_URL) ?>/assets/js/pin_autofill.js?v=<?= filemtime(__DIR__.'/assets/js/pin_autofill.js') ?>"></script>
<script src="<?= e(BASE_URL) ?>/assets/js/map_controller.js?v=<?= filemtime(__DIR__ . '/assets/js/map_controller.js') ?>"></script>
<script>
const createForm=document.getElementById('create-quotation-request-form');
const syncServices=()=>{const selected=[];document.querySelectorAll('[data-request-service-row]').forEach(row=>{const checked=row.querySelector('.request-service').checked;row.querySelector('input[name^="quantities["]').disabled=!checked;if(checked)selected.push(row.querySelector('.request-service').value);(checked?document.getElementById('request-selected-services'):document.getElementById('request-other-services')).append(row);});document.getElementById('request-services').value=selected.join(',');document.getElementById('request-empty-services').hidden=selected.length>0;};
document.querySelectorAll('.request-service').forEach(el=>el.addEventListener('change',syncServices));
const schedulingMode=document.getElementById('req-scheduling-mode');
const specificFields=document.getElementById('req-specific-fields'),preferredFields=document.getElementById('req-preferred-fields');
const specificDate=document.getElementById('req-specific-date'),specificSlot=document.getElementById('req-specific-slot');
const preferredDateInput=document.getElementById('req-preferred-date'),preferredPeriodInput=document.getElementById('req-preferred-period');
const requestedAtInput=document.getElementById('req-requested-at'),selectedAtInput=document.getElementById('req-preferred-at');
const scheduleHelp=document.getElementById('req-schedule-help'),suggestionsRegion=document.getElementById('req-suggestions');
const findSuggestionsButton=document.getElementById('req-find-suggestions');
let suggestionSequence=0,suggestionController=null;
const currentRequestedAt=()=>schedulingMode.value==='specific'&&specificDate.value&&specificSlot.value?specificDate.value+' '+specificSlot.value+':00':'';
const clearSuggestions=()=>{
  suggestionSequence++;
  suggestionController?.abort();
  suggestionController=null;
  selectedAtInput.value='';
  suggestionsRegion.replaceChildren();
  suggestionsRegion.hidden=true;
  findSuggestionsButton.disabled=false;
  findSuggestionsButton.removeAttribute('aria-busy');
};
const syncSchedulingMode=()=>{
  const mode=schedulingMode.value,specific=mode==='specific',preferred=mode==='preferred_period';
  specificFields.hidden=!specific;
  specificDate.disabled=!specific;specificDate.required=specific;
  specificSlot.disabled=!specific;specificSlot.required=specific;
  preferredFields.hidden=!preferred;
  preferredDateInput.disabled=!preferred;preferredDateInput.required=preferred;
  preferredPeriodInput.disabled=!preferred;
  requestedAtInput.value=currentRequestedAt();
  scheduleHelp.textContent=specific
    ? 'Choose your preferred date and start time. We’ll check the worker’s full appointment availability.'
    : preferred
      ? 'Choose a preferred date and time of day. Suggestions are not reservations.'
      : mode==='urgent' ? 'Only online workers with enough time today can take this appointment.'
      : 'We’ll suggest the next eligible times based on this worker’s schedule. No appointment is reserved yet.';
};
const invalidateSchedule=()=>{syncSchedulingMode();clearSuggestions();};
schedulingMode.addEventListener('change',invalidateSchedule);
for(const field of [specificDate,specificSlot,preferredDateInput,preferredPeriodInput])field.addEventListener('change',invalidateSchedule);
const selectSuggestion=(choice,button,buttons)=>{
  selectedAtInput.value=choice.scheduled_at;
  createForm.querySelector('work-days')?.selectStart(choice.scheduled_at);
  buttons.forEach(option=>option.setAttribute('aria-pressed',String(option===button)));
  scheduleHelp.textContent='Selected '+choice.label+'. This is a requested time, not a reservation; the appointment is confirmed only if you accept the worker’s quotation.';
};
const showScheduleError=message=>{
  suggestionsRegion.replaceChildren();
  suggestionsRegion.hidden=false;
  suggestionsRegion.textContent=message;
};
const loadAppointmentSuggestions=async(preserveSelection=false)=>{
  const mode=schedulingMode.value,requestedAt=currentRequestedAt();
  const preferredDate=preferredDateInput.value,preferredPeriod=preferredPeriodInput.value;
  if(mode==='specific'&&!requestedAt){showScheduleError('Choose the specific date and start time you prefer before searching.');(specificDate.value?specificSlot:specificDate).focus();return;}
  if(mode==='preferred_period'&&!preferredDate){showScheduleError('Choose a preferred date before searching.');preferredDateInput.focus();return;}
  const previousSelection=preserveSelection?selectedAtInput.value:'';
  const sequence=++suggestionSequence;
  suggestionController?.abort();
  suggestionController=new AbortController();
  const controller=suggestionController;
  selectedAtInput.value='';
  requestedAtInput.value=requestedAt;
  suggestionsRegion.replaceChildren();
  suggestionsRegion.hidden=false;
  suggestionsRegion.textContent='Checking this worker’s schedule…';
  findSuggestionsButton.disabled=true;
  findSuggestionsButton.setAttribute('aria-busy','true');
  try{
    const body=new URLSearchParams({
      worker_id:createForm.querySelector('[name="worker_id"]').value,
      duration_minutes:'120',
      scheduling_mode:mode,
      preferred_date:mode==='preferred_period'?preferredDate:'',
      preferred_period:mode==='preferred_period'?preferredPeriod:'',
      preferred_at:mode==='specific'?requestedAt:''
    });
    const response=await fetch(createForm.dataset.suggestionsUrl,{
      method:'POST',
      headers:{Accept:'application/json','Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},
      body,
      signal:controller.signal
    });
    const data=await response.json().catch(()=>({}));
    if(sequence!==suggestionSequence)return;
    if(!response.ok||!data.success)throw new Error(data.error||'Could not load appointment suggestions. Please try again.');
    const choices=[
      ...(Array.isArray(data.preferred)?data.preferred:[]).map(item=>({...item,kind:'preferred'})),
      ...(Array.isArray(data.alternatives)?data.alternatives:[]).map(item=>({...item,kind:'alternative'}))
    ].filter(item=>typeof item.scheduled_at==='string'&&typeof item.label==='string');
    suggestionsRegion.replaceChildren();
    const intro=document.createElement('p');
    intro.className='quick-schedule-help';
    intro.textContent=data.preferred_unavailable
      ?'Your preferred time is unavailable. Review and choose one of these alternatives.'
      :mode==='next_available'
        ?'Choose the next eligible appointment or another available time.'
        :'Choose the preferred time or another available option.';
    suggestionsRegion.append(intro);
    if(!choices.length){
      const empty=document.createElement('p');
      empty.textContent='No eligible appointment times were found. Try another preference or check again later.';
      suggestionsRegion.append(empty);
      return;
    }
    const buttons=[];
    choices.forEach(choice=>{
      const option=document.createElement('button');
      option.type='button';
      option.className='quick-schedule-option';
      option.setAttribute('aria-pressed','false');
      const label=document.createElement('strong');
      label.textContent=choice.kind==='alternative'?'Alternative':mode==='next_available'?'Next available':'Preferred';
      const time=document.createElement('span');
      time.textContent=choice.label;
      option.append(label,time);
      option.addEventListener('click',()=>selectSuggestion(choice,option,buttons));
      buttons.push(option);
      suggestionsRegion.append(option);
    });
    const retained=previousSelection&&choices.find(choice=>choice.scheduled_at===previousSelection);
    if(retained){
      const index=choices.indexOf(retained);
      selectSuggestion(retained,buttons[index],buttons);
    }else if(previousSelection){
      const stale=document.createElement('p');
      stale.textContent='Your previously selected time is no longer available. Choose a current option above.';
      suggestionsRegion.prepend(stale);
    }else{
      const preferredIndex=choices.findIndex(choice=>choice.kind==='preferred');
      if(preferredIndex>=0)selectSuggestion(choices[preferredIndex],buttons[preferredIndex],buttons);
    }
  }catch(error){
    if(sequence!==suggestionSequence||error.name==='AbortError')return;
    showScheduleError(error.message||'Appointment suggestions are temporarily unavailable. Please try again.');
  }finally{
    if(sequence===suggestionSequence){
      findSuggestionsButton.disabled=false;
      findSuggestionsButton.removeAttribute('aria-busy');
      suggestionController=null;
    }
  }
};
findSuggestionsButton.addEventListener('click',()=>loadAppointmentSuggestions());
createForm.addEventListener('submit',event=>{
  syncServices();
  if(!selectedAtInput.value){
    event.preventDefault();
    showScheduleError('Select a currently suggested appointment time before submitting your request.');
    findSuggestionsButton.focus();
  }
});
syncSchedulingMode();
if(selectedAtInput.value)loadAppointmentSuggestions(true);
const lat=document.getElementById('request-lat'),lng=document.getElementById('request-lng');
const coordinateFallback=document.getElementById('request-coordinate-fallback'),mapStatus=document.getElementById('request-map-status');
const requestLookup=window.FixItPinAutofill?.create({
  barangaySelect:createForm.querySelector('[name=barangay]'),
  streetInput:document.getElementById('request-street'),
  landmarkInput:document.getElementById('request-house_or_landmark'),
  barangayCoordinates:<?= json_encode(getBacolodBarangayCoordinates()) ?>,
  statusEl:mapStatus
});
let displayPin, pinRevision=0;
for (const field of createForm.querySelectorAll('[name=barangay], [name=street], [name=house_or_landmark]')) {
  field.addEventListener('input',()=>{pinRevision++;});
}
function setRequestPin(latitude,longitude){
  if(!window.FixItServiceArea?.contains(latitude,longitude,<?= json_encode(getBacolodBoundaryPolygon()) ?>)){
    mapStatus.textContent='Choose a pin within Bacolod City.';
    return false;
  }
  pinRevision++;
  lat.value=latitude.toFixed(8);
  lng.value=longitude.toFixed(8);
  createForm.querySelector('[name=pin_confirmed]').checked=false;
  displayPin?.(latitude,longitude);
  requestLookup?.lookup(latitude,longitude);
  return true;
}
document.getElementById('request-use-location').addEventListener('click',event=>{
  const button=event.currentTarget;
  if(!navigator.geolocation){mapStatus.textContent='Location unavailable. Place the pin manually.';return;}
  const revision=pinRevision;
  button.disabled=true;
  navigator.geolocation.getCurrentPosition(position=>{
    button.disabled=false;
    if(revision===pinRevision)setRequestPin(position.coords.latitude,position.coords.longitude);
  },()=>{
    button.disabled=false;
    if(revision===pinRevision)mapStatus.textContent='Allow location access or place the pin manually.';
  },{enableHighAccuracy:true,timeout:10000});
});
for(const field of [lat,lng]){
  field.addEventListener('invalid',()=>{coordinateFallback.open=true;});
  field.addEventListener('input',()=>{pinRevision++;requestLookup?.cancel();document.querySelector('[name=pin_confirmed]').checked=false;mapStatus.textContent='Pin coordinates changed. Confirm the destination below.';});
}
const recipientMode=document.getElementById('request-recipient-mode'),recipientDetails=document.getElementById('request-recipient-details');
const syncRecipient=()=>{const adult=recipientMode.value==='adult';recipientDetails.hidden=!adult;recipientDetails.querySelectorAll('input').forEach(input=>{input.disabled=!adult;input.required=adult;});};
recipientMode.addEventListener('change',syncRecipient);syncRecipient();
try{
  if(typeof L!=='undefined'){
    const map=L.map('request-map').setView([Number(lat.value)||10.6765,Number(lng.value)||122.9509],13);
    const tiles=window.FixItMap?window.FixItMap.attachTileLayer(map,'request-map',null)
      :L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',{attribution:'© OpenStreetMap contributors'}).addTo(map);
    tiles?.on('tileerror',()=>{mapStatus.textContent='Map background unavailable. Verify the address and enter the pin coordinates below.';coordinateFallback.open=true;});
    const marker=L.marker(map.getCenter(),{draggable:true}).addTo(map);
    displayPin=(latitude,longitude)=>{marker.setLatLng([latitude,longitude]);map.panTo(marker.getLatLng());};
    marker.on('dragend',()=>{
      const point=marker.getLatLng();
      if(!setRequestPin(point.lat,point.lng))marker.setLatLng([Number(lat.value)||10.6765,Number(lng.value)||122.9509]);
    });
    if(window.FixItServiceArea) FixItServiceArea.addLandOverlay(map,<?= json_encode(getBacolodLandDisplay(), JSON_HEX_TAG|JSON_HEX_AMP) ?>);
    else L.polygon(<?= json_encode(getBacolodBoundaryPolygon()) ?>,{color:'#EA580C',weight:2,fillOpacity:.04}).addTo(map);
    const syncManualPin=()=>setRequestPin(Number(lat.value),Number(lng.value));
    lat.addEventListener('change',syncManualPin);lng.addEventListener('change',syncManualPin);
    map.on('click',ev=>setRequestPin(ev.latlng.lat,ev.latlng.lng));
  }else{mapStatus.textContent='Map unavailable. Enter the pin coordinates below.';coordinateFallback.open=true;}
}catch(e){mapStatus.textContent='Map unavailable. Enter the pin coordinates below.';coordinateFallback.open=true;}
</script>
<?php elseif($detail):
$partyStmt=$pdo->prepare('SELECT u_c.name AS customer_name, u_w.name AS worker_name FROM users u_c, users u_w WHERE u_c.id=? AND u_w.id=?');
$partyStmt->execute([(int)$detail['customer_id'],(int)$detail['worker_id']]);
$parties=$partyStmt->fetch() ?: ['customer_name'=>'Customer','worker_name'=>'Worker'];
$dStatus = (string)($detail['status'] ?? 'quotation_pending');
$requestedDays=BookingWorkDays::rows($pdo,(int)$bid);
$confirmedDays=empty($detail['accepted_quotation_id']) ? [] : BookingWorkDays::rows($pdo,(int)$bid,(int)$detail['accepted_quotation_id']);
$hasOfferedQuote = false;
$customerOffer = null;
foreach ($detail['quotes'] as $qq) {
    if (($qq['effective_status'] ?? '') === 'offered') {
        $hasOfferedQuote = true;
        if ($role === 'customer' && $dStatus === 'quotation_pending' && $customerOffer === null) $customerOffer = $qq;
    }
}
$displayQuoteDate = static function($value): string {
    $timestamp = strtotime((string)$value);
    return $timestamp === false ? (string)$value : date('M j, Y · g:i A', $timestamp);
};
$displayQuoteQuantity = static function($value, $unit): string {
    return formatServiceQuantityLabel($value, (string)$unit);
};
$lcStep = match ($dStatus) {
    'quotation_pending' => 1,
    'accepted' => 2,
    'arrived' => 3,
    'in_progress' => 4,
    'completed' => 5,
    default => 0,
};
$nextTitle = 'Booking Status: ' . ucwords(str_replace('_', ' ', $dStatus));
$nextDesc = '';
$nextHref = '';
$nextBtn = '';
if ($dStatus === 'quotation_pending') {
    if ($role === 'worker') {
        $nextTitle = $hasOfferedQuote ? 'Waiting for customer decision' : 'Next step: Send a quotation';
        $nextDesc = $hasOfferedQuote
            ? 'Your quote is waiting for the customer. Withdraw the active quote before sending a replacement.'
            : 'Set a price for each service, choose a proposed appointment, then review and send your quote.';
    } elseif ($role === 'customer') {
        $nextTitle = $hasOfferedQuote ? 'Next step: Review & accept the quotation' : 'Waiting for worker quotation';
        $nextDesc = $hasOfferedQuote ? 'Review the itemized price breakdown below and accept to reserve your appointment.' : 'Your worker is reviewing the job details and preparing a quotation.';
    }
} elseif (in_array($dStatus, ['accepted', 'arrived', 'in_progress', 'completed'], true)) {
    $nextTitle = match ($dStatus) {
        'accepted' => 'Next step: Travel readiness & departure',
        'arrived' => 'Next step: Mutual safety acknowledgment',
        'in_progress' => 'Next step: Service execution & completion',
        'completed' => 'Next step: Cash settlement & review',
    };
    if ($role === 'customer') {
        $nextDesc = 'Manage travel readiness, live tracking, safety checks, completion confirmation, cash acknowledgment, and review in one place.';
        $nextHref = BASE_URL . '/customer/tracking.php?id=' . (int)$detail['id'];
        $nextBtn = 'Open Live Tracking & Next Action →';
    } elseif ($role === 'worker') {
        $nextDesc = 'Manage readiness, departure, arrival, safety acknowledgment, completion report, cash receipt, and review from your active job workspace.';
        $nextHref = BASE_URL . '/worker/dashboard.php?booking_id=' . (int)$detail['id'];
        $nextBtn = 'Open Active Job Workspace →';
    }
}
?>
<?php if ($lcStep > 0): ?>
<div class="lifecycle-stepper" aria-label="Booking progress">
  <?php foreach ([1=>'1. Quotation', 2=>'2. Travel & Arrival', 3=>'3. Safety Check', 4=>'4. Work & Completion', 5=>'5. Cash & Review'] as $sNum => $sLabel):
    $sCls = $sNum < $lcStep ? 'is-done' : ($sNum === $lcStep ? 'is-current' : '');
  ?>
    <div class="lifecycle-step <?= $sCls ?>"><span class="lifecycle-step-num"><?= $sNum < $lcStep ? '✓' : $sNum ?></span><span><?= e($sLabel) ?></span></div>
  <?php endforeach ?>
</div>
<?php endif ?>

<?php if ($nextDesc !== ''): ?>
<div class="quote-next-action-card" role="region" aria-label="Next recommended action">
  <div>
    <strong style="display:block;font-size:1rem;"><?= e($nextTitle) ?></strong>
    <span style="font-size:.88rem;color:var(--text-secondary);"><?= e($nextDesc) ?></span>
    <?php if ($customerOffer): ?>
      <div class="quotation-offer-preview">
        <span><small>Worker-proposed appointment · reserved only if accepted</small><strong><?= e($displayQuoteDate($customerOffer['proposed_scheduled_at'])) ?></strong></span>
        <span><small>Total quotation</small><strong>₱<?= BookingPricing::formatQuoteAmount($customerOffer['total_amount']) ?></strong></span>
      </div>
    <?php endif ?>
  </div>
  <?php if ($customerOffer): ?><a class="btn btn-primary btn-sm" href="#quotation-<?= (int)$customerOffer['id'] ?>">Review full offer</a><?php endif ?>
  <?php if ($nextHref !== ''): ?>
    <a class="btn btn-primary btn-sm" href="<?= e($nextHref) ?>"><?= e($nextBtn) ?></a>
  <?php endif ?>
</div>
<?php endif ?>

<section class="card quotation-request-summary" style="padding:1.25rem;margin-bottom:1.25rem;">
<div class="quotation-request-header">
  <h2 style="margin:0;">Request #<?= (int)$detail['id'] ?> — <span data-status="<?= e($detail['status']) ?>"><?= e(ucwords(str_replace('_',' ',$detail['status']))) ?></span></h2>
  <?php if(in_array($role,['customer','worker'],true)): ?>
    <a href="<?= e(BASE_URL) ?>/chat.php?booking_id=<?= (int)$detail['id'] ?>" class="btn btn-outline btn-sm">Message <?= e($role==='customer'?$parties['worker_name']:$parties['customer_name']) ?></a>
  <?php endif ?>
</div>
<?php if (in_array($dStatus, ['accepted', 'arrived', 'in_progress', 'completed'], true) && in_array($role, ['customer', 'worker'], true)):
  $handoffUrl = $role === 'customer'
    ? BASE_URL . '/customer/tracking.php?id=' . (int)$detail['id']
    : BASE_URL . '/worker/dashboard.php?booking_id=' . (int)$detail['id'] . '#activeJobHandoffSection';
  $handoffBtn = $role === 'customer' ? 'Open Booking Tracker →' : 'Open Active Job →';
?>
<div class="fx-handoff-card" role="region" aria-label="Next lifecycle step">
  <div>
    <strong style="display:block;color:var(--text-primary);margin-bottom:.15rem;">Booking Confirmed — Proceed to Live Workflow</strong>
    <span style="font-size:.84rem;color:var(--text-secondary);">Manage appointment-day readiness, travel &amp; arrival, safety check, work completion, cash acknowledgment, and review in the live tracker.</span>
  </div>
  <div class="fx-handoff-actions">
    <a href="<?= e($handoffUrl) ?>" class="btn btn-primary btn-sm"><?= e($handoffBtn) ?></a>
    <a href="<?= e(BASE_URL) ?>/chat.php?booking_id=<?= (int)$detail['id'] ?>" class="btn btn-outline btn-sm">Chat</a>
  </div>
</div>
<?php endif; ?>
<p class="quotation-request-parties">Customer: <strong><?= e($parties['customer_name']) ?></strong> <span aria-hidden="true">·</span> Worker: <strong><?= e($parties['worker_name']) ?></strong></p>
<h3 class="quotation-summary-heading">Agreed / Requested Service Scope</h3>
<ul class="quotation-service-list"><?php foreach($detail['services'] as $s):?><li><?= e($s['service_name_snapshot'].' × '.$displayQuoteQuantity($s['quantity'],$s['quantity_unit'])) ?><?php if(!$s['eligibility']['eligible']):?><p class="alert alert-warning"><?= e($s['eligibility']['reason']) ?></p><?php endif ?></li><?php endforeach ?></ul>
<p class="quotation-job-description"><strong>Job description:</strong> <?= e($detail['notes']) ?></p>
<?php if(!empty($detail['job_photo'])): $jobPhotoUrl = BASE_URL . '/api/serve_document.php?type=job&id=' . (int)$detail['id']; ?>
<div class="quotation-problem-photo">
  <a href="<?= e($jobPhotoUrl) ?>" onclick="event.preventDefault();viewImage('<?= e($jobPhotoUrl) ?>','Booking #<?= (int)$detail['id'] ?> Problem Photo');" style="display:block;flex-shrink:0;" title="Click to enlarge attached problem photo">
    <img src="<?= e($jobPhotoUrl) ?>" alt="Customer attached problem photo for Request #<?= (int)$detail['id'] ?>" loading="lazy" decoding="async" style="width:72px;height:72px;object-fit:cover;border-radius:8px;border:1px solid var(--border);display:block;">
  </a>
  <div>
    <strong style="display:block;font-size:.875rem;color:var(--text-primary);">Customer problem photo</strong>
    <span style="display:block;font-size:.8rem;color:var(--text-secondary);">Tap the photo to zoom in before preparing or reviewing the quotation.</span>
  </div>
</div>
<?php endif ?>
<p style="margin:0 0 .75rem;color:var(--text-secondary);"><?= $detail['reservation_confirmed_at'] ? 'Confirmed appointment' : 'Selected request time (not reserved)' ?>: <strong><?= e($displayQuoteDate($detail['scheduled_at'])) ?></strong> · <?= e($detail['address']) ?></p>
<?php if(!empty($detail['scheduling_preference'])):
  $schedulePreference=$detail['scheduling_preference'];
  $scheduleMode=(string)$schedulePreference['scheduling_mode'];
  $scheduleDescription=match($scheduleMode) {
    'specific'=>'Specific date and time: '.(!empty($schedulePreference['requested_at'])?$displayQuoteDate($schedulePreference['requested_at']):'Not recorded'),
    'preferred_period'=>'Preferred date and time of day: '.(!empty($schedulePreference['preferred_date'])?date('M j, Y',strtotime($schedulePreference['preferred_date'])):'Not set').' · '.ucfirst((string)($schedulePreference['preferred_period']??'anytime')),
    'urgent'=>'Urgent (same day)',
    default=>'Next available appointment',
  };
?>
<?php if($scheduleMode!=='specific'||($schedulePreference['requested_at']??null)!==($schedulePreference['selected_suggestion_at']??null)||($detail['reservation_confirmed_at']&&$detail['scheduled_at']!==$schedulePreference['selected_suggestion_at'])): ?>
<p style="margin:0 0 .75rem;color:var(--text-secondary);">Customer schedule preference: <strong><?= e($scheduleDescription) ?></strong>
  · <?= $detail['reservation_confirmed_at'] ? 'Originally selected request time' : 'Selected request time (not reserved)' ?>: <strong><?= e($displayQuoteDate($schedulePreference['selected_suggestion_at'])) ?></strong>
  <?php if(!empty($schedulePreference['requested_at'])&&$schedulePreference['requested_at']!==$schedulePreference['selected_suggestion_at']): ?><span>(alternative selected)</span><?php endif ?>
</p>
<?php endif ?>
<?php endif ?>
<?php showWorkDays($confirmedDays ?: $requestedDays,$confirmedDays?'Confirmed project':'Requested workdays',$dStatus==='cancelled'); ?>
<?php if($detail['reservation_confirmed_at']):?><p class="alert alert-success">Reservation confirmed on <?= e($displayQuoteDate($detail['reservation_confirmed_at'])) ?> (Accepted quotation #<?= (int)$detail['accepted_quotation_id'] ?>).</p><?php endif ?>
<?php if($detail['recipient_name']):?><p>Authorized adult recipient: <?= e($detail['recipient_name'].' · '.$detail['recipient_phone']) ?></p><?php endif ?>
</section>
<?php
$quotePriceMeta=[];
if($role==='worker'){
  $priceQ=$pdo->prepare('SELECT s.id,s.description AS catalog_description,s.reference_price_lower,s.reference_price_upper,s.reference_price_unit,ws.starting_price FROM service_catalog s LEFT JOIN worker_profiles wp ON wp.user_id=? LEFT JOIN worker_specific_services ws ON ws.worker_id=wp.id AND ws.service_id=s.id');
  $priceQ->execute([(int)$detail['worker_id']]);
  foreach($priceQ->fetchAll() as $priceRow)$quotePriceMeta[(int)$priceRow['id']]=$priceRow;
}
?>
<?php if($requestsEnabled&&$role==='worker'&&$detail['status']==='quotation_pending'): ?>
<details open class="card worker-quote-editor" id="prepare-quotation" style="padding:1rem;margin-bottom:1rem;"><summary><strong>Send a quote</strong></summary>
<p><?= $hasOfferedQuote ? 'An active quote is already waiting for the customer. Withdraw it in Quotation History before sending a replacement.' : 'Set a labor price for each service, choose a proposed appointment, then review the total and send it. The time is booked only if the customer accepts.' ?></p>
<form method="post" id="worker-offer-form"><input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="offer">
<?php if($workerCancellationPolicyUnavailable): ?>
<div class="alert alert-danger" role="alert">The cancellation policy could not be verified. Do not send a quotation; refresh the page or contact support.</div>
<?php elseif($workerCancellationPolicy): ?>
<details class="p6-disclosure" style="margin-bottom:.75rem;"><summary>Cancellation, no-show and rescheduling policy v<?= e($workerCancellationPolicy['version']) ?></summary>
  <p><?= e($workerCancellationPolicy['summary']) ?></p>
  <div style="white-space:pre-wrap;"><?= e($workerCancellationPolicy['policy_text']) ?></div>
  <a href="<?= e(BASE_URL) ?>/terms.php?policy_version=<?= rawurlencode($workerCancellationPolicy['version']) ?>" target="_blank" rel="noopener">Open full policy (new tab)</a>
</details>
<?php if($workerCancellationAgreementRequired): ?>
<input type="hidden" name="cancellation_policy_version" value="<?= e($workerCancellationPolicy['version']) ?>">
<label style="display:block;margin:0 0 .85rem;"><input type="checkbox" name="cancellation_policy_agreed" value="1" required> I have read and agree to the cancellation policy before sending this quotation.</label>
<?php endif; ?>
<?php endif; ?>
<?php
$offerRetry=$error!==''&&($_POST['action']??'')==='offer';
$postedOfferLabor=$offerRetry&&is_array($_POST['labor']??null)?$_POST['labor']:[];
$postedOfferQty=$offerRetry&&is_array($_POST['quantities']??null)?$_POST['quantities']:[];
$postedOfferMaterials=[];
if($offerRetry&&is_array($_POST['materials']??null)){
    foreach(array_slice($_POST['materials'],0,100) as $row){
        if(!is_array($row))continue;
        $item=[];
        foreach(['service_id','description','quantity','unit','unit_amount','supplied_by'] as $field)
            $item[$field]=is_scalar($row[$field]??null)?(string)$row[$field]:'';
        $postedOfferMaterials[]=$item;
    }
}
$postedOfferAt=$offerRetry&&is_string($_POST['proposed_at']??null)?$_POST['proposed_at']:(string)$detail['scheduled_at'];
$proposedDate='';$proposedTime='';
if(preg_match('/^(\d{4}-\d{2}-\d{2})\s+(\d{2}:\d{2}):\d{2}$/',$postedOfferAt,$proposedAtParts)){$proposedDate=$proposedAtParts[1];$proposedTime=$proposedAtParts[2];}
$offerMinDate=(new DateTimeImmutable('today',new DateTimeZone('Asia/Manila')))->format('Y-m-d');
?>
<fieldset class="quotation-form-stage quotation-labor-stage" style="margin-bottom:.75rem;"><legend><span class="quotation-stage-number" aria-hidden="true">1</span><span>Set a labor price for each service</span></legend><p class="quotation-stage-intro">Job services use one fixed price automatically. For other services, choose one total price or a rate per unit. Materials are added separately.</p>
<?php foreach($detail['services'] as $s):
$sid=(int)$s['service_id'];$isJob=strcasecmp((string)$s['quantity_unit'],'Job')===0;$retryEntry=is_array($postedOfferLabor[$sid]??null)?$postedOfferLabor[$sid]:[];$retryMethod=is_scalar($retryEntry['method']??null)?(string)$retryEntry['method']:'fixed';$retryAmount=is_scalar($retryEntry['amount']??null)?(string)$retryEntry['amount']:'';$retryScope=is_scalar($retryEntry['scope_note']??null)?(string)$retryEntry['scope_note']:'';$retryQuantity=is_scalar($postedOfferQty[$sid]??null)?(string)$postedOfferQty[$sid]:(string)$s['quantity'];
if($isJob&&is_numeric($retryQuantity)&&(float)$retryQuantity===floor((float)$retryQuantity))$retryQuantity=(string)(int)$retryQuantity;
?>
<fieldset class="hybrid-quotation-service" data-hybrid-line data-job="<?= $isJob?'1':'0' ?>" data-unit="<?= e($s['quantity_unit']) ?>" data-min="<?= e((string)($quotePriceMeta[$sid]['reference_price_lower']??'')) ?>" data-max="<?= e((string)($quotePriceMeta[$sid]['reference_price_upper']??'')) ?>" data-ceiling="<?= e((string)$s['quantity']) ?>">
<legend><?= e($s['service_name_snapshot']) ?> <span class="text-muted">· <?= e($s['quantity_unit']) ?></span></legend>
<div class="quotation-price-meta">
  <span class="quotation-price-range-pill">Allowed labor · ₱<?= BookingPricing::formatQuoteAmount(($quotePriceMeta[$sid]['reference_price_lower']??0)) ?>–₱<?= BookingPricing::formatQuoteAmount(($quotePriceMeta[$sid]['reference_price_upper']??0)) ?> / <?= e($s['quantity_unit']) ?></span>
  <span class="quotation-price-guide-pill">Starting price · <?= isset($quotePriceMeta[$sid]['starting_price'])?'₱'.BookingPricing::formatQuoteAmount($quotePriceMeta[$sid]['starting_price']):'Unavailable' ?> · guide only</span>
</div>
<p class="quotation-requested-quantity">Customer requested <strong><?= e($displayQuoteQuantity($s['quantity'],$s['quantity_unit'])) ?></strong></p>
<label style="display:block;margin:.5rem 0;"><?= $isJob ? 'Number of jobs in this quote' : 'Quantity in this quote (' . e($s['quantity_unit']) . ')' ?><input class="form-control" name="quantities[<?= $sid ?>]" type="number" inputmode="decimal" min="0.001" step="0.001" value="<?= e($retryQuantity) ?>" required></label>
<label data-quantity-reason-wrap hidden>Why is this quantity higher than requested?<textarea class="form-control" name="labor[<?= $sid ?>][quantity_reason]" maxlength="500" placeholder="Explain what changed and why."><?= e(is_scalar($retryEntry['quantity_reason']??null)?(string)$retryEntry['quantity_reason']:'') ?></textarea></label>
<?php if($isJob): ?><p>Price type: <strong>One fixed total (automatic)</strong></p>
<?php else: ?><label style="display:block;margin:.5rem 0;">How should labor be priced?<select class="form-control" data-pricing-method name="labor[<?= $sid ?>][method]" required><option value="fixed" <?= $retryMethod==='fixed'?'selected':'' ?>>One total price (Pakyawan)</option><option value="unit_based" <?= $retryMethod==='unit_based'?'selected':'' ?>>Rate per <?= e($s['quantity_unit']) ?></option></select></label><?php endif ?>
<label style="display:block;margin:.5rem 0;"><span data-amount-label><?= $isJob||$retryMethod==='fixed'?'Total labor price':'Labor price per '.$s['quantity_unit'] ?> (PHP)</span><input class="form-control" name="labor[<?= $sid ?>][amount]" inputmode="numeric" pattern="[0-9]{1,10}" title="Enter whole pesos" value="<?= e(preg_replace('/\.00$/D', '', $retryAmount)) ?>" required placeholder="0"></label>
<?php
  $spVal = $quotePriceMeta[$sid]['starting_price'] ?? null;
  $loVal = $quotePriceMeta[$sid]['reference_price_lower'] ?? null;
  $hiVal = $quotePriceMeta[$sid]['reference_price_upper'] ?? null;
  $hasValidSp = $spVal !== null && $loVal !== null && $hiVal !== null && (float)$spVal >= (float)$loVal && (float)$spVal <= (float)$hiVal;
  $catDesc = trim((string)($quotePriceMeta[$sid]['catalog_description'] ?? ''));
?>
<?php if($hasValidSp || $catDesc !== ''): ?>
<div class="fx-quote-quickfill" style="display:flex;flex-wrap:wrap;gap:.4rem;margin:.25rem 0 .45rem;">
  <?php if($hasValidSp && (float)$spVal === (float)(int)$spVal): ?>
    <button type="button" class="btn btn-ghost btn-sm" style="border:1px solid var(--border);min-height:36px;padding:.25rem .65rem;font-size:.78rem;" data-fill-price="<?= e((string)(int)$spVal) ?>">Use starting price (₱<?= BookingPricing::formatQuoteAmount($spVal) ?>)</button>
  <?php endif ?>
  <?php if($catDesc !== ''): ?>
    <button type="button" class="btn btn-ghost btn-sm" style="border:1px solid var(--border);min-height:36px;padding:.25rem .65rem;font-size:.78rem;" data-fill-scope="<?= e($catDesc) ?>">Use standard scope</button>
  <?php endif ?>
</div>
<?php endif ?>
<small data-price-error style="display:block;color:var(--color-danger);"></small>
<label for="quote-scope-<?= $sid ?>" style="display:block;margin:.5rem 0;">Work included in this price<textarea class="form-control" id="quote-scope-<?= $sid ?>" aria-describedby="quote-scope-help-<?= $sid ?>" data-scope-note name="labor[<?= $sid ?>][scope_note]" maxlength="1000" <?= $isJob||$retryMethod==='fixed'?'required':'' ?>><?= e($retryScope) ?></textarea></label>
<small id="quote-scope-help-<?= $sid ?>" data-scope-help style="display:block;margin-top:-.25rem;margin-bottom:.5rem;font-weight:400;color:var(--text-secondary);"><?= $isJob||$retryMethod==='fixed'?'Required for one total price: describe the included work in at least five words.':'Optional for a per-unit rate.' ?></small>
</fieldset><?php endforeach ?></fieldset>
<fieldset class="quotation-form-stage quotation-appointment-stage" style="margin-bottom:.75rem;"><legend><span class="quotation-stage-number" aria-hidden="true">2</span><span>Choose a proposed appointment and work time</span></legend>
<?php $retryDuration=$offerRetry?(int)($_POST['duration_minutes']??0):0; ?>
<?php if ($requestedDays) { workDayEditor($requestedDays); } ?>
<fieldset style="border:none;padding:0;margin:0" <?= $requestedDays?'hidden disabled':'' ?>>
<p>Choose when you can do the work and how long it should take.</p>
<div style="display:flex;gap:.75rem;flex-wrap:wrap;margin-bottom:.5rem;"><label>Estimated work time (hours)<input class="form-control" id="offer-duration-hours" type="number" min="1" max="8" step="1" value="<?= $retryDuration>0?max(1,min(8,(int)round($retryDuration/60))):1 ?>" required></label></div><input type="hidden" name="duration_minutes" id="offer-duration-total" value="<?= $retryDuration>0?$retryDuration:60 ?>"><small>Enter between 1 and 8 hours.</small>
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:.75rem;margin-bottom:.5rem;">
  <label for="offer-proposed-date">Date you propose<input class="form-control" id="offer-proposed-date" type="date" min="<?= e($offerMinDate) ?>" value="<?= e($proposedDate) ?>" required></label>
  <label for="offer-proposed-time">Start time you propose<select class="form-control" id="offer-proposed-time" required><option value="">Choose a time</option><?php foreach(AppointmentValidator::STANDARD_SLOTS as $slot): ?><option value="<?= e($slot) ?>" <?= $proposedTime===$slot?'selected':'' ?>><?= e(date('g:i A',strtotime($slot))) ?></option><?php endforeach ?></select></label>
</div>
<input type="hidden" id="offer-proposed-at" name="proposed_at" value="<?= e($postedOfferAt) ?>">
</fieldset><p class="text-muted">This time is only a proposal. It is booked only after the customer accepts your quote.</p></fieldset>
<details class="p6-disclosure quotation-form-stage quotation-optional-materials" style="margin-bottom:.75rem;"><summary><span class="quotation-stage-number" aria-hidden="true">3</span><strong>Add materials (optional)</strong></summary>
<fieldset style="margin:.5rem 0 .75rem;"><legend>Materials to include</legend><p>Add materials only if the job needs them. Set customer-supplied materials to ₱0. Sending a quote does not authorize purchases.</p>
<div style="display:flex;flex-wrap:wrap;gap:.4rem;margin:0 0 .65rem;" aria-label="Quick add common materials">
  <?php foreach([['Teflon tape','roll'],['PVC pipe & fittings','set'],['Electrical tape & wire','set'],['Outlet / switch','pc'],['Aircon cleaning solution','bottle'],['Sealant / adhesive','tube']] as $preset): ?>
    <button type="button" class="btn btn-ghost btn-sm" style="border:1px solid var(--border);min-height:36px;padding:.25rem .65rem;font-size:.78rem;" data-material-preset="<?= e($preset[0]) ?>" data-material-unit="<?= e($preset[1]) ?>">+ <?= e($preset[0]) ?></button>
  <?php endforeach ?>
</div>
<div id="material-lines"></div><button type="button" class="btn btn-outline" id="add-material">Add a material</button></fieldset></details>
<h3 class="quotation-review-heading"><span class="quotation-stage-number" aria-hidden="true">4</span><span>Review the total</span></h3>
<div class="quotation-draft-preview" id="offer-total-preview" role="status" aria-live="polite"><span>Estimated quote total</span><strong id="offer-total-value">Enter labor amounts to preview the total</strong><small>Includes labor and worker-supplied materials. The final amount is checked when you send the quote.</small></div>
<div class="form-actions-bar is-sticky-mobile"><button class="btn btn-primary" <?= $workerCancellationPolicyUnavailable ? 'disabled' : '' ?>>Send quote to customer</button></div></form></details>
<details class="card quotation-secondary-action" id="decline-request"><summary>Need to decline this request?</summary><form method="post" class="worker-decline-form"><input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="decline"><label style="display:block;margin-bottom:.5rem;">Reason for declining<textarea class="form-control" name="reason" required></textarea></label><button class="btn btn-outline-danger">Decline request</button></form></details>
<script>
let materialIndex=0;const requestedServices=<?= json_encode(array_map(fn($s)=>['id'=>(int)$s['service_id'],'name'=>$s['service_name_snapshot']],$detail['services']),JSON_HEX_TAG|JSON_HEX_AMP) ?>;
const offerForm=document.getElementById('worker-offer-form'),proposedDateInput=document.getElementById('offer-proposed-date'),proposedTimeInput=document.getElementById('offer-proposed-time'),proposedAtInput=document.getElementById('offer-proposed-at');
const durationHours=document.getElementById('offer-duration-hours'),durationTotal=document.getElementById('offer-duration-total');
const retryOfferMaterials=<?= json_encode($postedOfferMaterials,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE) ?>;
const syncDuration=()=>{const hours=Number(durationHours.value);const valid=Number.isInteger(hours)&&hours>=1&&hours<=8;durationTotal.value=valid?String(hours*60):'';durationHours.setCustomValidity(valid?'':'Choose a duration from 1 to 8 hours.');};
durationHours.addEventListener('input',syncDuration);offerForm.addEventListener('submit',syncDuration);syncDuration();
const syncProposedAt=()=>{proposedAtInput.value=proposedDateInput.value&&proposedTimeInput.value?proposedDateInput.value+' '+proposedTimeInput.value+':00':'';};
proposedDateInput.addEventListener('change',syncProposedAt);proposedTimeInput.addEventListener('change',syncProposedAt);offerForm.addEventListener('submit',syncProposedAt);syncProposedAt();
document.querySelectorAll('#prepare-quotation [data-hybrid-line]').forEach(row=>{const method=row.querySelector('[data-pricing-method]'),scope=row.querySelector('[data-scope-note]'),scopeHelp=row.querySelector('[data-scope-help]'),label=row.querySelector('[data-amount-label]');const update=()=>{const fixed=row.dataset.job==='1'||method.value==='fixed';scope.required=fixed;label.textContent=(fixed?'Total labor price':'Labor price per '+row.dataset.unit)+' (PHP)';if(scopeHelp)scopeHelp.textContent=fixed?'Required for one total price: describe the included work in at least five words.':'Optional for a per-unit rate.';};if(method)method.addEventListener('change',update);update();});
document.getElementById('add-material').addEventListener('click',()=>{const i=materialIndex++,row=document.createElement('fieldset'),legend=document.createElement('legend');legend.textContent='Material '+(i+1);row.append(legend);const label=document.createElement('label');label.textContent='Related requested service';const select=document.createElement('select');select.name=`materials[${i}][service_id]`;select.className='form-control';for(const s of requestedServices){const opt=document.createElement('option');opt.value=s.id;opt.textContent=s.name;select.append(opt);}label.append(select);row.append(label);for(const [field,title] of Object.entries({description:'Material description',quantity:'Quantity',unit:'Unit',unit_amount:'Unit amount (whole pesos)'})){const l=document.createElement('label');l.textContent=title;const input=document.createElement('input');input.className='form-control';input.name=`materials[${i}][${field}]`;input.required=true;if(field==='unit_amount'){input.inputMode='numeric';input.pattern='[0-9]{1,10}';input.title='Enter whole pesos';}l.append(input);row.append(l);}const supply=document.createElement('select');supply.className='form-control';supply.name=`materials[${i}][supplied_by]`;supply.setAttribute('aria-label','Material supplied by');for(const [value,title] of [['worker','Worker supplied'],['customer','Customer supplied (zero charge)']]){const opt=document.createElement('option');opt.value=value;opt.textContent=title;supply.append(opt);}row.append(supply);const remove=document.createElement('button');remove.type='button';remove.textContent='Remove material';remove.className='btn btn-secondary';remove.onclick=()=>row.remove();row.append(remove);document.getElementById('material-lines').append(row);});
retryOfferMaterials.forEach((material,index)=>{
  document.getElementById('add-material').click();
  const row=document.querySelectorAll('#material-lines > fieldset')[index];
  for(const field of ['service_id','description','quantity','unit','unit_amount','supplied_by']){
    const control=row.querySelector(`[name="materials[${index}][${field}]"]`);
    if(control&&material[field]!=null)control.value=field==='unit_amount' ? String(material[field]).replace(/\.00$/,'') : material[field];
  }
});
offerForm.addEventListener('click',e=>{
  const priceBtn=e.target.closest('[data-fill-price]');
  if(priceBtn){const row=priceBtn.closest('[data-hybrid-line]');const inp=row?.querySelector('[name$="[amount]"]');if(inp){inp.value=priceBtn.dataset.fillPrice||'';inp.dispatchEvent(new Event('input',{bubbles:true}));}return;}
  const scopeBtn=e.target.closest('[data-fill-scope]');
  if(scopeBtn){const row=scopeBtn.closest('[data-hybrid-line]');const ta=row?.querySelector('[data-scope-note]');if(ta){ta.value=scopeBtn.dataset.fillScope||'';ta.dispatchEvent(new Event('input',{bubbles:true}));}return;}
  const matBtn=e.target.closest('[data-material-preset]');
  if(matBtn){document.getElementById('add-material').click();const rows=document.querySelectorAll('#material-lines > fieldset');const last=rows[rows.length-1];if(last){const desc=last.querySelector('[name$="[description]"]');const unit=last.querySelector('[name$="[unit]"]');const qty=last.querySelector('[name$="[quantity]"]');if(desc)desc.value=matBtn.dataset.materialPreset||'';if(unit)unit.value=matBtn.dataset.materialUnit||'pc';if(qty){qty.value='1';qty.focus();qty.dispatchEvent(new Event('input',{bubbles:true}));}}}
});
const offerPreview=document.getElementById('offer-total-value');
const peso=new Intl.NumberFormat('en-PH',{style:'currency',currency:'PHP',minimumFractionDigits:0,maximumFractionDigits:0});
const updateOfferPreview=()=>{
  let total=0,complete=true;
  document.querySelectorAll('#prepare-quotation [data-hybrid-line]').forEach(row=>{
    const amount=row.querySelector('[name$="[amount]"]')?.value;
    const quantity=row.querySelector('[name^="quantities["]')?.value;
    const method=row.querySelector('[data-pricing-method]')?.value||'fixed';
    if(amount===''||quantity===''||!Number.isFinite(Number(amount))||!Number.isFinite(Number(quantity))){complete=false;return;}
    const lineTotal=Number(amount)*(method==='unit_based'?Number(quantity):1);
    if(!Number.isInteger(Number(amount)) || Math.abs(lineTotal-Math.round(lineTotal))>0.000001){complete=false;return;}
    total+=Math.round(lineTotal);
  });
  document.querySelectorAll('#material-lines fieldset').forEach(row=>{
    if(row.querySelector('[name$="[supplied_by]"]')?.value==='customer')return;
    const amount=row.querySelector('[name$="[unit_amount]"]')?.value;
    const quantity=row.querySelector('[name$="[quantity]"]')?.value;
    if(amount===''||quantity===''||!Number.isFinite(Number(amount))||!Number.isFinite(Number(quantity))){complete=false;return;}
    const lineTotal=Number(amount)*Number(quantity);
    if(!Number.isInteger(Number(amount)) || Math.abs(lineTotal-Math.round(lineTotal))>0.000001){complete=false;return;}
    total+=Math.round(lineTotal);
  });
  offerPreview.textContent=complete?peso.format(total):'Enter whole pesos for prices and line totals';
};
offerForm.addEventListener('input',updateOfferPreview);
offerForm.addEventListener('change',updateOfferPreview);
offerForm.addEventListener('click',event=>{if(event.target.closest('#add-material, #material-lines button'))queueMicrotask(updateOfferPreview);});
updateOfferPreview();
</script>
<?php endif ?>
<?php
$isPreTravelRev = $requestsEnabled && $role === 'worker' && $detail['status'] === 'accepted' && empty($detail['travel_started_at']);
$varAuthStmt = $isPreTravelRev || ($requestsEnabled && $role === 'worker' && $detail['status'] === 'in_progress')
    ? $pdo->prepare('SELECT safety_verified_at, work_started_at, completion_status FROM booking_travel_authorizations WHERE booking_id=? ORDER BY id DESC LIMIT 1')
    : null;
$varAuth = null;
if ($varAuthStmt) { $varAuthStmt->execute([$bid]); $varAuth = $varAuthStmt->fetch(PDO::FETCH_ASSOC) ?: null; }
$isOnSiteVar = $requestsEnabled && $role === 'worker' && $detail['status'] === 'in_progress'
    && SpecificQuoteTravelService::completionSchemaReady($pdo)
    && $varAuth && !empty($varAuth['safety_verified_at']) && !empty($varAuth['work_started_at'])
    && ($varAuth['completion_status'] ?? 'none') === 'none';
if (($isPreTravelRev || $isOnSiteVar) && !($confirmedDays && ($isOnSiteVar || array_filter(array_column($confirmedDays,'completed_at'))))):
$activeSvcIds=array_map(fn($s)=>(int)$s['service_id'],$detail['services']);
$activeQtys=[];foreach($detail['services'] as $s)$activeQtys[(int)$s['service_id']]=$s['quantity'];
$activeMethods=[];$activeScopeNotes=[];$activeLaborAmounts=[];
foreach($detail['quotes'] as $acceptedQuote)if((int)$acceptedQuote['id']===(int)$detail['accepted_quotation_id']){
    foreach($acceptedQuote['services'] as $serviceSnapshot)$activeScopeNotes[(int)$serviceSnapshot['service_id']]=(string)($serviceSnapshot['scope_note']??'');
    foreach($acceptedQuote['items'] as $line)if($line['item_type']==='labor'){$activeMethods[(int)$line['service_id']]=$line['pricing_method']??null;$activeLaborAmounts[(int)$line['service_id']]=(string)$line['unit_amount'];}
}
$revRetry = $error !== '' && ($_POST['action'] ?? '') === 'revise_offer';
$postedQty = $revRetry && is_array($_POST['quantities'] ?? null) ? $_POST['quantities'] : [];
$postedLabor = $revRetry && is_array($_POST['labor'] ?? null) ? $_POST['labor'] : [];
$revisionProposedAt = $revRetry && is_string($_POST['proposed_at'] ?? null) ? $_POST['proposed_at'] : (string)$detail['scheduled_at'];
$revisionDate = '';
$revisionTime = '';
if (preg_match('/^(\d{4}-\d{2}-\d{2})\s+(\d{2}:\d{2}):\d{2}$/', $revisionProposedAt, $revisionAtParts)) {
    $revisionDate = $revisionAtParts[1];
    $revisionTime = $revisionAtParts[2];
}
$revisionMinDate = (new DateTimeImmutable('today', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
$revSelectedIds = $activeSvcIds;
if ($revRetry) {
    try { $revSelectedIds = SpecificServiceDiscovery::ids($_POST['services'] ?? ''); }
    catch (Throwable $e) { $revSelectedIds = $activeSvcIds; }
}
$retryMaterials = [];
if ($revRetry && is_array($_POST['materials'] ?? null)) {
    foreach ($_POST['materials'] as $row) {
        if (!is_array($row)) continue;
        $item = [];
        foreach (['service_id', 'description', 'quantity', 'unit', 'unit_amount', 'supplied_by'] as $field)
            $item[$field] = is_scalar($row[$field] ?? null) ? (string)$row[$field] : '';
        $retryMaterials[] = $item;
    }
}
$revProfileQ=$pdo->prepare('SELECT id FROM worker_profiles WHERE user_id=?');$revProfileQ->execute([(int)$detail['worker_id']]);$revProfileId=(int)$revProfileQ->fetchColumn();
$revManager=new WorkerSpecificServiceManagement($pdo);
$revDate=substr((string)$detail['scheduled_at'],0,10);
$allRevServices=[];$hiddenIneligibleCount=0;
foreach($pdo->query("SELECT s.*,c.name category_name FROM service_catalog s JOIN categories c ON c.id=s.category_id WHERE s.is_active=1 AND c.is_active=1 AND s.qualification_class<>'professional_authorization' ORDER BY c.id,s.id")->fetchAll() as $s){
    $sid=(int)$s['id'];
    $elig=$revProfileId>0&&$revManager->eligibility($revProfileId,$sid,true,null)['eligible']&&$revManager->eligibility($revProfileId,$sid,true,$revDate)['eligible'];
    if(($elig&&(int)$s['available_for_new_bookings']===1)||in_array($sid,$activeSvcIds,true))$allRevServices[]=$s;else $hiddenIneligibleCount++;
}
?>
<details id="on-site-variation" class="card p6-disclosure" style="padding:1rem;margin-bottom:1rem" <?= $isOnSiteVar ? 'open' : '' ?>><summary><strong><?= $isOnSiteVar ? 'Propose an on-site service variation (requires customer approval)' : 'Prepare a revised quotation (additional services, materials, schedule or address)' ?></strong></summary><p><?= $isOnSiteVar ? 'Appointment time and destination remain locked during active work. Additional services stay staged until the customer approves.' : 'Withdraw any active revision offer first. Pending revisions do not alter the confirmed appointment, address or purchase authorization until the customer approves.' ?></p><?php if($hiddenIneligibleCount>0):?><p style="font-size:.85rem;color:var(--text-secondary);">Showing only your active eligible non-regulated services (<?= $hiddenIneligibleCount ?> unavailable service(s) filtered).</p><?php endif ?>
<form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="revise_offer"><?php if($isOnSiteVar): ?><input type="hidden" name="on_site_variation" value="1"><?php endif; ?>
<label style="display:block;margin-bottom:.75rem;">Proposed scope changes and reason for adjustment<textarea class="form-control" name="revision_note" required maxlength="1000"><?= e($revRetry && is_scalar($_POST['revision_note'] ?? null) ? (string)$_POST['revision_note'] : '') ?></textarea></label>
<fieldset style="margin-bottom:.75rem;"><legend>Services, confirmed quantities and labor pricing</legend><p>Job services use Fixed Price automatically. Fixed amounts are charged once; other units may use a fixed amount or a unit rate. The accepted agreement and appointment remain unchanged until the Customer approves this revision.</p>
<?php foreach($allRevServices as $s){$sid=(int)$s['id'];$unit=(string)($s['reference_price_unit']??'Job');$isJob=strcasecmp($unit,'Job')===0;$checked=in_array($sid,$revSelectedIds,true);$retryQty=$revRetry && is_scalar($postedQty[$sid]??null)?(string)$postedQty[$sid]:($activeQtys[$sid]??'1');$retryEntry=is_array($postedLabor[$sid]??null)?$postedLabor[$sid]:[];$retryMethod=is_scalar($retryEntry['method']??null)?(string)$retryEntry['method']:($activeMethods[$sid]??'fixed');if(!in_array($retryMethod,['fixed','unit_based'],true))$retryMethod='fixed';$retryAmount=is_scalar($retryEntry['amount']??null)?(string)$retryEntry['amount']:($activeLaborAmounts[$sid]??'');$retryScope=is_scalar($retryEntry['scope_note']??null)?(string)$retryEntry['scope_note']:($activeScopeNotes[$sid]??'');?>
<div class="quotation-revision-service-row" data-revision-service-row data-job="<?= $isJob?'1':'0' ?>" data-unit="<?= e($unit) ?>" data-min="<?= e((string)($s['reference_price_lower']??'')) ?>" data-max="<?= e((string)($s['reference_price_upper']??'')) ?>" data-ceiling="<?= e((string)($activeQtys[$sid]??'')) ?>"><label><input type="checkbox" class="rev-service" value="<?= $sid ?>" <?= $checked?'checked':'' ?>> <?= e($s['category_name'].' — '.$s['name']) ?></label><div class="quotation-price-meta"><span class="quotation-price-range-pill">Allowed labor · ₱<?= BookingPricing::formatQuoteAmount(($s['reference_price_lower']??0)) ?>–₱<?= BookingPricing::formatQuoteAmount(($s['reference_price_upper']??0)) ?> / <?= e($unit) ?></span><span class="quotation-price-guide-pill">Starting price · <?= isset($quotePriceMeta[$sid]['starting_price'])?'₱'.BookingPricing::formatQuoteAmount($quotePriceMeta[$sid]['starting_price']):'Unavailable' ?> · guide only</span></div><label>Confirmed quantity / measurement<input class="form-control" data-revision-quantity name="quantities[<?= $sid ?>]" inputmode="decimal" min="0.001" step="0.001" value="<?= e((string)$retryQty) ?>" <?= $checked?'required':'disabled' ?>></label>
<?php if($isJob):?><p>Pricing method: <strong>Fixed Price (automatic)</strong></p><?php else:?><label>Labor pricing method<select class="form-control" data-pricing-method name="labor[<?= $sid ?>][method]" <?= $checked?'':'disabled' ?>><option value="fixed" <?= $retryMethod==='fixed'?'selected':'' ?>>Fixed Price (Pakyawan)</option><option value="unit_based" <?= $retryMethod==='unit_based'?'selected':'' ?>>Unit-Based Pricing</option></select></label><?php endif ?>
<label><span data-amount-label><?= $isJob||$retryMethod==='fixed'?'Fixed labor amount':'Labor rate per '.$unit ?> (PHP)</span><input class="form-control" data-revision-labor name="labor[<?= $sid ?>][amount]" inputmode="numeric" pattern="[0-9]{1,10}" title="Enter whole pesos" value="<?= e(preg_replace('/\.00$/D', '', $retryAmount)) ?>" placeholder="0" <?= $checked?'required':'disabled' ?>></label><small data-price-error style="display:block;color:var(--color-danger);"></small>
<label data-quantity-reason-wrap hidden>Why is the quantity above the customer request or approved amount?<textarea class="form-control" name="labor[<?= $sid ?>][quantity_reason]" maxlength="500" placeholder="Explain what measurement or work changed for customer approval." <?= $checked?'':'disabled' ?>><?= e(is_scalar($retryEntry['quantity_reason']??null)?(string)$retryEntry['quantity_reason']:'') ?></textarea></label>
<label>Included scope and deliverables (at least five words for fixed price)<textarea class="form-control" data-scope-note name="labor[<?= $sid ?>][scope_note]" maxlength="1000" <?= $checked&&($isJob||$retryMethod==='fixed')?'required':'' ?> <?= $checked?'':'disabled' ?>><?= e($retryScope) ?></textarea></label></div>
<?php } ?></fieldset><input type="hidden" name="services" id="rev-services" value="<?= e(implode(',',$revSelectedIds)) ?>">
<?php if ($confirmedDays) { workDayEditor($confirmedDays); } else { ?>
<label style="display:block;margin-bottom:.5rem;">Revised duration (minutes; 1–480)<input class="form-control" name="duration_minutes" type="number" min="1" max="480" value="<?= e($revRetry && is_scalar($_POST['duration_minutes']??null) ? (string)$_POST['duration_minutes'] : '') ?>" required></label>
<?php if (!$isOnSiteVar): ?>
<fieldset class="quotation-revision-appointment"><legend>Proposed appointment (Philippine time)</legend>
<label for="revision-proposed-date">Date<input class="form-control" id="revision-proposed-date" type="date" min="<?= e($revisionMinDate) ?>" value="<?= e($revisionDate) ?>" required></label>
<label for="revision-proposed-time">Start time<select class="form-control" id="revision-proposed-time" required><option value="">Choose a time</option><?php foreach(AppointmentValidator::STANDARD_SLOTS as $slot): ?><option value="<?= e($slot) ?>" <?= $revisionTime===$slot?'selected':'' ?>><?= e(date('g:i A',strtotime($slot))) ?></option><?php endforeach ?></select></label>
<input type="hidden" id="revision-proposed-at" name="proposed_at" value="<?= e($revisionProposedAt) ?>">
</fieldset>
<label style="display:block;margin-bottom:.5rem;"><input type="checkbox" name="change_address" value="1"> Also propose a mutually agreed Bacolod address change</label>
<?php endif; ?>
<?php } ?>
<?php if (!$isOnSiteVar && !$confirmedDays): ?>
<label style="display:block;margin-bottom:.5rem;">Proposed Barangay<select class="form-control" name="barangay"><?php foreach(customerProfileBarangays() as $b):?><option <?= $b===($detail['service_barangay']??'')?'selected':'' ?>><?= e($b) ?></option><?php endforeach ?></select></label>
<label style="display:block;margin-bottom:.5rem;">Proposed Street<input class="form-control" name="street" value="<?= e((string)($detail['service_street']??'')) ?>"></label>
<label style="display:block;margin-bottom:.5rem;">Proposed House / Landmark<input class="form-control" name="house_or_landmark" value="<?= e((string)($detail['service_house_or_landmark']??'')) ?>"></label>
<label style="display:block;margin-bottom:.5rem;">Proposed Latitude<input class="form-control" name="lat" value="<?= e((string)($detail['lat']??'')) ?>"></label>
<label style="display:block;margin-bottom:.5rem;">Proposed Longitude<input class="form-control" name="lng" value="<?= e((string)($detail['lng']??'')) ?>"></label>
<label style="display:block;margin-bottom:.75rem;"><input type="checkbox" name="pin_confirmed" value="1"> I confirm the proposed destination pin</label>
<?php else: ?><p class="alert alert-info">Service destination remains <?= e($detail['address']) ?>. Changing the address during active work is unavailable.</p><?php endif; ?>
<fieldset style="margin-bottom:.75rem;"><legend>Revised itemized materials</legend><div id="rev-material-lines"></div><button type="button" class="btn btn-secondary" id="add-rev-material">Add material</button></fieldset>
<div class="quotation-draft-preview" role="status" aria-live="polite"><span>Revised quotation total</span><strong id="revision-total-value">Enter labor amounts to preview the total</strong><small>Labor plus separately itemized worker-supplied materials.</small></div>
<div class="form-actions-bar is-sticky-mobile"><button class="btn btn-primary"><?= $isOnSiteVar ? 'Send variation for customer approval' : 'Send Revised Quotation' ?></button></div></form></details>
<script>
let revMaterialIndex=0;const revServices=<?= json_encode(array_map(fn($s)=>['id'=>(int)$s['id'],'name'=>$s['category_name'].' — '.$s['name']],$allRevServices),JSON_HEX_TAG|JSON_HEX_AMP) ?>;
const revForm=document.querySelector('#on-site-variation form');
const revisionDateInput=document.getElementById('revision-proposed-date'),revisionTimeInput=document.getElementById('revision-proposed-time'),revisionAtInput=document.getElementById('revision-proposed-at');
if(revisionDateInput&&revisionTimeInput&&revisionAtInput){
  const syncRevisionAt=()=>{
    const date=revisionDateInput.value,time=revisionTimeInput.value;
    revisionAtInput.value=date&&time?date+' '+time+':00':'';
    const proposedTime=date&&time?Date.parse(date+'T'+time+':00+08:00'):NaN;
    revisionTimeInput.setCustomValidity(Number.isFinite(proposedTime)&&proposedTime<=Date.now()?'Choose a future appointment time.':'');
  };
  revisionDateInput.addEventListener('change',syncRevisionAt);
  revisionTimeInput.addEventListener('change',syncRevisionAt);
  revForm.addEventListener('submit',syncRevisionAt);
  syncRevisionAt();
}
const syncRevisionServices=()=>{
  const selected=[];
  revForm.querySelectorAll('[data-revision-service-row]').forEach(row=>{
    const checked=row.querySelector('.rev-service').checked;
    if(checked)selected.push(row.querySelector('.rev-service').value);
    const quantity=row.querySelector('[data-revision-quantity]'),labor=row.querySelector('[data-revision-labor]'),method=row.querySelector('[data-pricing-method]'),scope=row.querySelector('[data-scope-note]'),label=row.querySelector('[data-amount-label]');
    quantity.disabled=!checked;quantity.required=checked;labor.disabled=!checked;labor.required=checked;
    if(method)method.disabled=!checked;
    scope.disabled=!checked;scope.required=checked&&(row.dataset.job==='1'||method.value==='fixed');
    label.textContent=(row.dataset.job==='1'||(method&&method.value==='fixed')?'Fixed labor amount':'Labor rate per '+row.dataset.unit)+' (PHP)';
  });
  revForm.querySelector('#rev-services').value=selected.join(',');
};
revForm.addEventListener('change',event=>{if(event.target.classList.contains('rev-service')||event.target.matches('[data-pricing-method]'))syncRevisionServices();});
revForm.addEventListener('submit',syncRevisionServices);
syncRevisionServices();
document.getElementById('add-rev-material').addEventListener('click',()=>{const i=revMaterialIndex++,row=document.createElement('fieldset'),legend=document.createElement('legend');legend.textContent='Material '+(i+1);row.append(legend);const label=document.createElement('label');label.textContent='Related service';const select=document.createElement('select');select.name=`materials[${i}][service_id]`;select.className='form-control';for(const s of revServices){const opt=document.createElement('option');opt.value=s.id;opt.textContent=s.name;select.append(opt);}label.append(select);row.append(label);for(const [field,title] of Object.entries({description:'Material description',quantity:'Quantity',unit:'Unit',unit_amount:'Unit amount (whole pesos)'})){const l=document.createElement('label');l.textContent=title;const input=document.createElement('input');input.className='form-control';input.name=`materials[${i}][${field}]`;input.required=true;if(field==='unit_amount'){input.inputMode='numeric';input.pattern='[0-9]{1,10}';input.title='Enter whole pesos';}l.append(input);row.append(l);}const supply=document.createElement('select');supply.className='form-control';supply.name=`materials[${i}][supplied_by]`;supply.setAttribute('aria-label','Material supplied by');for(const [value,title] of [['worker','Worker supplied'],['customer','Customer supplied (zero charge)']]){const opt=document.createElement('option');opt.value=value;opt.textContent=title;supply.append(opt);}row.append(supply);const remove=document.createElement('button');remove.type='button';remove.textContent='Remove material';remove.className='btn btn-secondary';remove.onclick=()=>row.remove();row.append(remove);document.getElementById('rev-material-lines').append(row);});
const retryRevisionMaterials=<?= json_encode($retryMaterials, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
retryRevisionMaterials.forEach((material,index)=>{
  document.getElementById('add-rev-material').click();
  const row=document.getElementById('rev-material-lines').lastElementChild;
  for(const field of ['service_id','description','quantity','unit','unit_amount','supplied_by']){
    const control=row.querySelector(`[name="materials[${index}][${field}]"]`);
    if(control && material[field]!=null) control.value=field==='unit_amount' ? String(material[field]).replace(/\.00$/,'') : material[field];
  }
});
const revisionTotal=document.getElementById('revision-total-value');
const refreshRevisionTotal=()=>{
  let total=0,complete=true;
  revForm.querySelectorAll('[data-revision-service-row]').forEach(row=>{
    if(!row.querySelector('.rev-service').checked)return;
    const amount=row.querySelector('[data-revision-labor]').value,quantity=row.querySelector('[data-revision-quantity]').value;
    if(amount===''||quantity===''||!Number.isFinite(Number(amount))||!Number.isFinite(Number(quantity))){complete=false;return;}
    const lineTotal=Number(amount)*(row.querySelector('[data-pricing-method]')?.value==='unit_based'?Number(quantity):1);
    if(!Number.isInteger(Number(amount)) || Math.abs(lineTotal-Math.round(lineTotal))>0.000001){complete=false;return;}
    total+=Math.round(lineTotal);
  });
  revForm.querySelectorAll('#rev-material-lines fieldset').forEach(row=>{
    if(row.querySelector('[name$="[supplied_by]"]')?.value==='customer')return;
    const amount=row.querySelector('[name$="[unit_amount]"]')?.value,quantity=row.querySelector('[name$="[quantity]"]')?.value;
    if(amount===''||quantity===''||!Number.isFinite(Number(amount))||!Number.isFinite(Number(quantity))){complete=false;return;}
    const lineTotal=Number(amount)*Number(quantity);
    if(!Number.isInteger(Number(amount)) || Math.abs(lineTotal-Math.round(lineTotal))>0.000001){complete=false;return;}
    total+=Math.round(lineTotal);
  });
  revisionTotal.textContent=complete?new Intl.NumberFormat('en-PH',{style:'currency',currency:'PHP',minimumFractionDigits:0,maximumFractionDigits:0}).format(total):'Enter whole pesos for prices and line totals';
};
revForm.addEventListener('input',refreshRevisionTotal);revForm.addEventListener('change',refreshRevisionTotal);
revForm.addEventListener('click',event=>{if(event.target.closest('#add-rev-material, #rev-material-lines button'))queueMicrotask(refreshRevisionTotal);});
refreshRevisionTotal();
</script>
<?php endif ?>
<?php
$onSiteDecisionReady = false;
if ($requestsEnabled && $detail['status'] === 'in_progress' && SpecificQuoteTravelService::completionSchemaReady($pdo)) {
    $decisionAuth = SpecificQuoteTravelService::latestForBooking($pdo, $bid);
    $onSiteDecisionReady = $decisionAuth && !empty($decisionAuth['safety_verified_at'])
        && !empty($decisionAuth['work_started_at']) && ($decisionAuth['completion_status'] ?? 'none') === 'none';
}
?>
<h2 id="quotation-history">Quotation history</h2>
<?php foreach($detail['quotes'] as $quoteIndex => $q):
  $isRev = $q['supersedes_quotation_id'] !== null;
  $offeredOnSite = $isRev && $detail['status'] === 'in_progress' && $onSiteDecisionReady
      && (int)$q['supersedes_quotation_id'] === (int)$detail['accepted_quotation_id'];
  $canRespond = $requestsEnabled && $q['effective_status'] === 'offered'
      && ((empty($detail['travel_started_at']) && (($detail['status'] === 'quotation_pending' && !$isRev)
          || ($detail['status'] === 'accepted' && $isRev))) || $offeredOnSite)
      && in_array($role, ['customer', 'worker'], true);
  $quoteMethods=[];foreach($q['items'] as $quoteItem)if($quoteItem['item_type']==='labor')$quoteMethods[(int)$quoteItem['service_id']]=$quoteItem['pricing_method']??null;
?>
<details class="card quotation-history-entry" id="quotation-<?= (int)$q['id'] ?>" <?= $quoteIndex === 0 || $canRespond ? 'open' : '' ?>>
  <summary><span class="quotation-history-title">Quotation #<?= (int)$q['id'] ?> · Version <?= (int)$q['version'] ?><?= $isRev ? ' · Revised offer' : ' · Initial offer' ?></span>
    <span class="quotation-history-meta"><strong>₱<?= BookingPricing::formatQuoteAmount($q['total_amount']) ?></strong><span data-status="<?= e($q['effective_status']) ?>"><?= e(ucwords(str_replace('_', ' ', $q['effective_status']))) ?></span><?php if($q['effective_status']==='offered'): ?><span class="badge badge-warning" data-quote-countdown="<?= e($q['expires_at']) ?>" style="font-variant-numeric:tabular-nums;">Active offer</span><?php endif ?></span></summary>
  <div class="quotation-history-body">
    <?php showWorkDays(BookingWorkDays::rows($pdo,(int)$bid,(int)$q['id']),'Workdays covered by this total',$dStatus==='cancelled'); ?>
    <dl class="quotation-history-facts">
      <div><dt><?= $q['effective_status'] === 'accepted' ? 'Confirmed appointment' : 'Worker-proposed appointment (reserved only if accepted)' ?></dt><dd><?= e($displayQuoteDate($q['proposed_scheduled_at'])) ?> · <?= (int)$q['estimated_duration_minutes'] ?> min</dd></div>
      <?php if(!empty($q['proposed_address'])): ?><div><dt>Service destination</dt><dd><?= e($q['proposed_address']) ?></dd></div><?php endif ?>
      <?php if(!empty($q['revision_note'])): ?><div><dt>What changed</dt><dd><?= e($q['revision_note']) ?></dd></div><?php endif ?>
      <div><dt><?= $q['effective_status'] === 'accepted' ? 'Original offer deadline' : 'Decision deadline' ?></dt><dd><?= e($displayQuoteDate($q['expires_at'])) ?></dd></div>
      <?php if(!empty($q['decision_reason'])): ?><div><dt>Decision reason</dt><dd><?= e($q['decision_reason']) ?></dd></div><?php endif ?>
    </dl>
    <?php if(!empty($q['services'])): ?><h4>Service scope</h4><ul class="quotation-service-scope"><?php foreach($q['services'] as $qs):
      $sid=(int)$qs['service_id'];$method=$quoteMethods[$sid]??null;$methodLabel=$method==='fixed'?'Fixed Price':($method==='unit_based'?'Unit-Based Pricing':'Legacy quotation pricing');$requested=$qs['requested_quantity']??$qs['quantity'];
    ?><li><strong><?= e($qs['service_name_snapshot']) ?></strong>
      <p>Pricing method: <?= e($methodLabel) ?> · Requested: <?= e($displayQuoteQuantity($requested,$qs['quantity_unit'])) ?> · Confirmed: <?= e($displayQuoteQuantity($qs['quantity'],$qs['quantity_unit'])) ?></p>
      <?php if(!empty($qs['included_work_snapshot'])):?><p>Catalog included work: <?= e($qs['included_work_snapshot']) ?></p><?php endif ?>
      <?php if(!empty($qs['scope_limitations_snapshot'])):?><p>Scope limitations: <?= e($qs['scope_limitations_snapshot']) ?></p><?php endif ?>
      <?php if(!empty($qs['scope_note'])):?><p>Agreed included work and deliverables: <?= e($qs['scope_note']) ?></p><?php endif ?>
    </li><?php endforeach ?></ul><?php endif ?>
    <?php if(!empty($q['revision_comparison'])):$comparison=$q['revision_comparison'];?><section class="alert alert-info" aria-label="Quotation revision comparison"><h4>Revision comparison</h4>
      <div class="fx-rev-delta-grid">
        <div class="fx-rev-delta-card">
          <span>Original Approved</span>
          <strong>₱<?= BookingPricing::formatQuoteAmount($comparison['original_total_amount']) ?></strong>
          <small><?= e($comparison['original_reference']) ?></small>
        </div>
        <div class="fx-rev-delta-card">
          <span>Net Adjustment</span>
          <strong>₱<?= e(preg_replace('/\.00$/D', '', $comparison['net_adjustment'])) ?></strong>
          <small>Labor: ₱<?= e(preg_replace('/\.00$/D', '', $comparison['labor_delta'])) ?> · Mat: ₱<?= e(preg_replace('/\.00$/D', '', $comparison['materials_delta'])) ?></small>
        </div>
        <div class="fx-rev-delta-card is-revised">
          <span>Revised Total</span>
          <strong>₱<?= BookingPricing::formatQuoteAmount($comparison['revised_total']) ?></strong>
          <small>Requires approval</small>
        </div>
      </div>
      <p>Proposed scope changes and reason: <?= e((string)($q['revision_note']??'')) ?></p>
      <?php if(!empty($comparison['item_adjustments'])):?><h5>Additional, removed, or changed charges</h5><ul><?php foreach($comparison['item_adjustments'] as $adjustment):?><li><?= e(ucfirst($adjustment['item_type']).' — '.$adjustment['description']) ?>: ₱<?= BookingPricing::formatQuoteAmount($adjustment['original_amount']) ?> → ₱<?= BookingPricing::formatQuoteAmount($adjustment['revised_amount']) ?> (<?= e(preg_replace('/\.00$/D', '', $adjustment['delta'])) ?>)</li><?php endforeach ?></ul><?php endif ?>
      <p>The existing agreement remains effective unless you accept this revision.</p></section><?php endif ?>
    <h4>Itemized quotation</h4><ul class="quotation-price-lines"><?php foreach($q['items'] as $line):
      $isLabor=$line['item_type']==='labor';$lineMethod=$line['pricing_method']??null;
      $priceDescription=$isLabor?($lineMethod==='fixed'?'Fixed labor amount':($lineMethod==='unit_based'?'Labor rate: ₱'.BookingPricing::formatQuoteAmount($line['unit_amount']).' per '.$line['unit_label']:'Legacy labor line')):'Material: '.$displayQuoteQuantity($line['quantity'],$line['unit_label']?:'unit').' × ₱'.BookingPricing::formatQuoteAmount($line['unit_amount']).' ('.($line['supplied_by']==='customer'?'Customer supplied — no charge':'Worker supplied').')';
    ?><li><span><strong><?= e($line['description']) ?></strong> · <?= e($priceDescription) ?></span><strong>₱<?= BookingPricing::formatQuoteAmount($line['line_amount']) ?></strong></li><?php endforeach ?></ul>
    <dl class="quotation-history-facts"><div><dt>Labor subtotal</dt><dd>₱<?= BookingPricing::formatQuoteAmount($q['labor_subtotal']) ?></dd></div><div><dt>Materials subtotal</dt><dd>₱<?= BookingPricing::formatQuoteAmount($q['materials_subtotal']) ?></dd></div><div><dt>Total quotation</dt><dd><strong>₱<?= BookingPricing::formatQuoteAmount($q['total_amount']) ?></strong></dd></div></dl>
    <p class="text-muted"><?= $q['effective_status'] === 'accepted' ? 'This quotation is the accepted agreement.' : 'This quotation is a proposal.' ?> Additional work, materials, and charges require explicit approval.</p>
    <?php if($canRespond): ?>
      <?php if($role === 'customer'): ?><form method="post" class="quotation-decision"><input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="accept"><input type="hidden" name="quotation_id" value="<?= (int)$q['id'] ?>"><button class="btn btn-primary"><?= $offeredOnSite ? 'Approve on-site variation and updated price' : ($isRev ? 'Accept revised quotation and update reservation' : 'Accept quotation and reserve appointment') ?></button></form><?php endif ?>
      <details class="quotation-alternative-action"><summary><?= $role === 'customer' ? 'Request a corrected offer' : 'Withdraw this offer' ?></summary><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="<?= $role === 'customer' ? 'reject' : 'withdraw' ?>"><input type="hidden" name="quotation_id" value="<?= (int)$q['id'] ?>"><label><?= $role === 'customer' ? 'Reason for rejection / requested correction' : 'Withdrawal reason' ?><textarea class="form-control" name="reason" required></textarea></label><button class="btn btn-secondary"><?= $role === 'customer' ? 'Reject and request corrected offer' : 'Withdraw offer' ?></button></form></details>
    <?php endif ?>
  </div>
</details>
<?php endforeach ?>
<?php if($requestsEnabled&&$role==='customer'&&$dStatus==='quotation_pending'&&empty($detail['accepted_quotation_id'])&&empty($detail['reservation_confirmed_at'])): ?>
<details class="card quotation-secondary-action">
  <summary>Withdraw pending request</summary>
  <form method="post" onsubmit="return confirm('Cancel this pending quotation request? Any active offer will be withdrawn.');">
    <input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="cancel_pending">
    <label for="pending-cancel-reason">Reason (optional)</label>
    <textarea class="form-control" id="pending-cancel-reason" name="reason" maxlength="1000" rows="2"></textarea>
    <button type="submit" class="btn btn-outline-danger" style="margin-top:.75rem;">Cancel quotation request</button>
  </form>
</details>
<?php endif ?>
<?php if($requestsEnabled&&in_array($role,['customer','worker'],true)): ?>
<details class="card quotation-secondary-action" <?= $bookingComplaints ? 'open' : '' ?>>
  <summary>Booking concerns and complaints<?= $bookingComplaints ? ' · '.count($bookingComplaints).' '.(count($bookingComplaints)===1?'case':'cases') : '' ?></summary>
  <div>
    <p>General service or conduct concerns are reviewed by an administrator. Filing a complaint does not change the booking, completion, payment, or settlement state. No-show, safety, completion, and cash matters use their dedicated workflows.</p>
    <?php if(!$ownGeneralComplaint): ?>
      <button type="button" class="btn btn-outline-danger" onclick="fileComplaint(<?= (int)$detail['id'] ?>,'specific-service booking',true)">File a general complaint</button>
    <?php else: ?>
      <p role="status">You have already filed a general complaint for this booking.</p>
    <?php endif ?>
    <?php if($bookingComplaints): ?>
      <h3>Case history</h3>
      <ul>
        <?php foreach($bookingComplaints as $complaint): ?>
          <li>Complaint #<?= (int)$complaint['id'] ?> — <?= e($complaint['subject']) ?> (<?= e(ucwords(str_replace('_',' ',$complaint['status']))) ?>; filed by <?= e(ucfirst($complaint['complainant_role'])) ?> on <?= e(date('M j, Y',strtotime($complaint['created_at']))) ?>)</li>
        <?php endforeach ?>
      </ul>
    <?php else: ?>
      <p>No general complaints have been filed for this booking.</p>
    <?php endif ?>
  </div>
</details>
<?php endif ?>
<?php else:
$scopeSql=BookingPricing::serviceScopeSql('b','c');
$totalSql=BookingPricing::displayTotalSql('b');
$listFilter=is_string($_GET['filter']??null)&&in_array($_GET['filter'],['all','quotation_pending','active','completed'],true)?$_GET['filter']:'all';
$rawListSearch=$_GET['q']??'';
$listSearch=is_string($rawListSearch)?mb_substr(trim($rawListSearch),0,100,'UTF-8'):'';
$listBaseWhere="b.booking_model='specific_quote'";
$listBaseParams=[];
if($role!=='admin'){$listBaseWhere.=" AND b.".$role."_id=?";$listBaseParams[]=(int)$actor['id'];}
if($listSearch!==''){
    $listBaseWhere.=" AND (CAST(b.id AS CHAR) LIKE ? OR CONCAT('#',b.id) LIKE ? OR {$scopeSql} LIKE ? OR cu.name LIKE ? OR wu.name LIKE ?)";
    $searchPattern='%'.$listSearch.'%';
    $listBaseParams=array_merge($listBaseParams,array_fill(0,5,$searchPattern));
}
$countQuery=$pdo->prepare("SELECT COUNT(*) AS all_count,
    SUM(CASE WHEN b.status='quotation_pending' THEN 1 ELSE 0 END) AS pending_count,
    SUM(CASE WHEN b.status IN ('accepted','arrived','in_progress') THEN 1 ELSE 0 END) AS active_count,
    SUM(CASE WHEN b.status='completed' THEN 1 ELSE 0 END) AS completed_count
    FROM bookings b LEFT JOIN categories c ON b.category_id=c.id
    JOIN users cu ON cu.id=b.customer_id JOIN users wu ON wu.id=b.worker_id WHERE {$listBaseWhere}");
$countQuery->execute($listBaseParams);
$countRow=$countQuery->fetch(PDO::FETCH_ASSOC)?:[];
$bucketCounts=['all'=>(int)($countRow['all_count']??0),'quotation_pending'=>(int)($countRow['pending_count']??0),'active'=>(int)($countRow['active_count']??0),'completed'=>(int)($countRow['completed_count']??0)];
$requestStatusSql=match($listFilter){'quotation_pending'=>" AND b.status='quotation_pending'",'active'=>" AND b.status IN ('accepted','arrived','in_progress')",'completed'=>" AND b.status='completed'",default=>''};
$requestTotal=$bucketCounts[$listFilter];
$requestPageSize=25;
$rawRequestPage=$_GET['page']??'1';
$requestPage=is_scalar($rawRequestPage)&&ctype_digit((string)$rawRequestPage)?max(1,(int)$rawRequestPage):1;
$requestPageCount=max(1,(int)ceil($requestTotal/$requestPageSize));
$requestPage=min($requestPage,$requestPageCount);
$requestOffset=($requestPage-1)*$requestPageSize;
$requestQuery=$pdo->prepare("SELECT b.id,b.status,b.scheduled_at,{$scopeSql} AS summary,c.icon AS category_icon,{$totalSql} AS display_total,cu.name AS customer_name,wu.name AS worker_name
    FROM bookings b LEFT JOIN categories c ON b.category_id=c.id
    JOIN users cu ON cu.id=b.customer_id JOIN users wu ON wu.id=b.worker_id
    WHERE {$listBaseWhere}{$requestStatusSql} ORDER BY b.id DESC LIMIT {$requestPageSize} OFFSET {$requestOffset}");
$requestQuery->execute($listBaseParams);
$requests=$requestQuery->fetchAll(PDO::FETCH_ASSOC);
$listUrlParams=['filter'=>$listFilter];
if($listSearch!=='')$listUrlParams['q']=$listSearch;
$requestListUrl=static function(array $overrides=[])use($listUrlParams):string{
    $params=array_merge($listUrlParams,$overrides);
    foreach($params as $key=>$value)if($value===null||$value==='')unset($params[$key]);
    return BASE_URL.'/quotation_requests.php?'.http_build_query($params);
};
?>
<div class="quotation-filter-bar">
  <div class="quotation-filter-links" role="group" aria-label="Filter quotation requests">
    <a class="btn btn-sm <?= $listFilter==='all'?'btn-primary':'btn-ghost' ?> qr-filter-btn" href="<?= e($requestListUrl(['filter'=>'all','page'=>1])) ?>" data-filter="all" <?= $listFilter==='all'?'aria-current="page"':'' ?>>All (<?= $bucketCounts['all'] ?>)</a>
    <a class="btn btn-sm <?= $listFilter==='quotation_pending'?'btn-primary':'btn-ghost' ?> qr-filter-btn" href="<?= e($requestListUrl(['filter'=>'quotation_pending','page'=>1])) ?>" data-filter="quotation_pending" <?= $listFilter==='quotation_pending'?'aria-current="page"':'' ?>>Pending Quote (<?= $bucketCounts['quotation_pending'] ?>)</a>
    <a class="btn btn-sm <?= $listFilter==='active'?'btn-primary':'btn-ghost' ?> qr-filter-btn" href="<?= e($requestListUrl(['filter'=>'active','page'=>1])) ?>" data-filter="active" <?= $listFilter==='active'?'aria-current="page"':'' ?>>Accepted / Active (<?= $bucketCounts['active'] ?>)</a>
    <a class="btn btn-sm <?= $listFilter==='completed'?'btn-primary':'btn-ghost' ?> qr-filter-btn" href="<?= e($requestListUrl(['filter'=>'completed','page'=>1])) ?>" data-filter="completed" <?= $listFilter==='completed'?'aria-current="page"':'' ?>>Completed (<?= $bucketCounts['completed'] ?>)</a>
  </div>
  <form class="quotation-search-form" method="get" action="<?= e(BASE_URL) ?>/quotation_requests.php" role="search">
    <input type="hidden" name="filter" value="<?= e($listFilter) ?>">
    <label class="quotation-search-field" for="qrSearchInput"><span>Search requests</span><input type="search" id="qrSearchInput" name="q" class="form-control" value="<?= e($listSearch) ?>" maxlength="100" placeholder="Request number, service, or name" autocomplete="off"></label>
    <button class="btn btn-outline" type="submit">Search</button>
    <?php if($listSearch!==''): ?><a class="btn btn-ghost" href="<?= e($requestListUrl(['q'=>'','page'=>1])) ?>">Clear search</a><?php endif ?>
  </form>
</div>
<?php if(!$requests): ?>
<div class="card quotation-list-empty" style="padding:1.5rem;text-align:center;">
  <?php if($listSearch!==''||$listFilter!=='all'): ?>
    <p>No quotation requests match this search and filter.</p><a class="btn btn-outline" href="<?= e($requestListUrl(['filter'=>'all','q'=>'','page'=>1])) ?>">Clear filters</a>
  <?php else: ?>
    <p>No specific-service requests yet.</p><?php if($role==='customer'&&$requestsEnabled):?><a class="btn btn-primary" href="<?= e(BASE_URL) ?>/customer/discover.php">Explore specific services</a><?php endif ?>
  <?php endif ?>
</div>
<?php else:
foreach($requests as $r):
$rBucket = $r['status']==='quotation_pending' ? 'quotation_pending' : (in_array($r['status'], ['accepted','arrived','in_progress'], true) ? 'active' : ($r['status']==='completed' ? 'completed' : 'closed'));
$appointmentTimeLabel = match ($r['status']) {
    'quotation_pending' => 'Requested time (not reserved)',
    'accepted', 'arrived', 'in_progress', 'completed' => 'Confirmed appointment',
    default => 'Appointment time',
};
?>
<?php if($role==='worker'): ?>
<article class="card worker-request-card" data-qr-bucket="<?= e($rBucket) ?>" data-qr-text="<?= e(strtolower('#'.$r['id'].' '.($r['summary']??'').' '.$r['customer_name'].' '.$r['worker_name'])) ?>">
  <div class="worker-request-icon" aria-hidden="true"><?= e($r['category_icon'] ?: '🛠') ?></div>
  <div class="worker-request-main"><div class="worker-request-heading"><a href="?id=<?= (int)$r['id'] ?>">Request #<?= (int)$r['id'] ?> · <?= e($r['summary']??'') ?></a><span class="badge <?= $rBucket==='quotation_pending'?'badge-warning':($rBucket==='active'?'badge-success':'badge-neutral') ?>"><?= e(ucwords(str_replace('_',' ',$r['status']))) ?></span></div><p>From <strong><?= e($r['customer_name']) ?></strong> <span aria-hidden="true">·</span> <?= e($appointmentTimeLabel) ?>: <?= e(date('M j, Y · g:i A', strtotime($r['scheduled_at']))) ?></p><?php if((float)($r['display_total']??0)>0):?><small>Fixed quotation: ₱<?= BookingPricing::formatQuoteAmount($r['display_total']) ?></small><?php endif ?></div>
  <div class="worker-request-actions"><a class="btn <?= $rBucket==='quotation_pending'?'btn-primary':'btn-outline' ?> btn-sm" href="?id=<?= (int)$r['id'] ?><?= $rBucket==='quotation_pending'?'#prepare-quotation':'' ?>"><?= $rBucket==='quotation_pending'?'Send quote':'Open request' ?></a><a class="btn btn-ghost btn-sm" href="<?= e(BASE_URL) ?>/chat.php?booking_id=<?= (int)$r['id'] ?>">Message</a><?php if($rBucket==='quotation_pending'):?><a class="btn btn-ghost btn-sm" href="?id=<?= (int)$r['id'] ?>#decline-request">Decline</a><?php endif ?></div>
</article>
<?php else: ?>
<article class="card" data-qr-bucket="<?= e($rBucket) ?>" data-qr-text="<?= e(strtolower('#'.$r['id'].' '.($r['summary']??'').' '.$r['customer_name'].' '.$r['worker_name'])) ?>" style="padding:1rem;margin-bottom:.75rem"><div style="display:flex;justify-content:space-between;align-items:center;gap:.75rem;flex-wrap:wrap;"><div><a href="?id=<?= (int)$r['id'] ?>" style="font-weight:700;">Request #<?= (int)$r['id'] ?> — <?= e($r['summary']??'') ?></a><p style="margin:.25rem 0 0;font-size:.875rem;color:var(--text-secondary);"><?= e($r['customer_name']) ?> → <?= e($r['worker_name']) ?> · <?= $role==='customer'?e($appointmentTimeLabel).': ':'' ?><?= e($r['scheduled_at']) ?></p></div><div style="display:flex;align-items:center;gap:.75rem;"><span data-status="<?= e($r['status']) ?>"><?= e(ucwords(str_replace('_',' ',$r['status']))) ?></span><?php if((float)($r['display_total']??0)>0):?><strong>PHP <?= BookingPricing::formatQuoteAmount($r['display_total']) ?></strong><?php endif ?><a class="btn btn-secondary btn-sm" href="?id=<?= (int)$r['id'] ?>">Open</a></div></div></article>
<?php endif; endforeach; endif; ?>
<?php
$requestRangeStart=$requestTotal>0?$requestOffset+1:0;
$requestRangeEnd=min($requestOffset+$requestPageSize,$requestTotal);
?>
<?php if($requestPageCount>1): ?><nav class="quotation-pagination" aria-label="Quotation request pages">
  <p>Showing <?= $requestRangeStart ?>–<?= $requestRangeEnd ?> of <?= $requestTotal ?> requests</p>
  <div>
    <?php if($requestPage>1): ?><a class="btn btn-outline btn-sm" rel="prev" href="<?= e($requestListUrl(['page'=>$requestPage-1])) ?>">Previous page</a><?php else: ?><span class="btn btn-outline btn-sm" aria-disabled="true">Previous page</span><?php endif ?>
    <span class="quotation-page-count" aria-current="page">Page <?= $requestPage ?> of <?= $requestPageCount ?></span>
    <?php if($requestPage<$requestPageCount): ?><a class="btn btn-outline btn-sm" rel="next" href="<?= e($requestListUrl(['page'=>$requestPage+1])) ?>">Next page</a><?php else: ?><span class="btn btn-outline btn-sm" aria-disabled="true">Next page</span><?php endif ?>
  </div>
</nav><?php endif ?>
<?php endif; ?>
<script>
(() => {
  document.querySelectorAll('[data-hybrid-line], [data-revision-service-row]').forEach(row => {
    const amount=row.querySelector('[name$="[amount]"]');
    const quantity=row.querySelector('[name^="quantities["], [data-revision-quantity]');
    const method=row.querySelector('[data-pricing-method]');
    const message=row.querySelector('[data-price-error]');
    const check=()=>{
      if(!amount || amount.disabled)return true;
      const min=Number(row.dataset.min),max=Number(row.dataset.max),qty=Number(quantity?.value),value=Number(amount.value);
      const fixed=row.dataset.job==='1'||!method||method.value==='fixed';
      const rate=fixed?value/qty:value;
      let error='';
      if(amount.value!=='' && quantity?.value!=='' && Number.isFinite(rate)){
        if(!Number.isInteger(value) || (!fixed && Math.abs(value*qty-Math.round(value*qty))>0.000001))error='Enter a whole-peso price and line total.';
        else if(!Number.isFinite(min)||!Number.isFinite(max)||min<=0||max<min)error='Validated Service Price Range is unavailable.';
        else if(qty<=0||rate<min-0.000001||rate>max+0.000001)error='Labor must be ₱'+String(min)+'–₱'+String(max)+' per '+row.dataset.unit+(fixed?' (Pakyawan equivalent for the confirmed quantity).':'.');
      }
      amount.setCustomValidity(error);
      if(message)message.textContent=error;
      const reasonWrap=row.querySelector('[data-quantity-reason-wrap]'),reason=reasonWrap?.querySelector('textarea');
      const needsReason=!!row.dataset.ceiling && qty>Number(row.dataset.ceiling)+0.000001 && !amount.disabled;
      if(reasonWrap)reasonWrap.hidden=!needsReason;
      if(reason){reason.required=needsReason;reason.disabled=amount.disabled;reason.setCustomValidity(needsReason&&reason.value.trim().split(/\s+/).filter(Boolean).length<5?'Explain the quantity correction in at least five words.':'');}
      return !error;
    };
    for(const input of [amount,quantity,method,row.querySelector('.rev-service'),row.querySelector('[data-quantity-reason-wrap] textarea')])input?.addEventListener('input',check);
    row.closest('form')?.addEventListener('submit',event=>{if(!check()){event.preventDefault();amount.reportValidity();}});
    check();
  });
  const countdownEls=document.querySelectorAll('[data-quote-countdown]');
  if(countdownEls.length){
    const updateCountdowns=()=>{
      const nowMs=Date.now();
      countdownEls.forEach(el=>{
        const raw=(el.dataset.quoteCountdown||'').trim();
        const ts=Date.parse(raw.replace(' ','T')+'+08:00');
        if(!Number.isFinite(ts))return;
        const diffMin=Math.floor((ts-nowMs)/60000);
        if(diffMin<=0){el.textContent='Expired';el.classList.remove('badge-warning');el.classList.add('badge-danger');}
        else if(diffMin<60){el.textContent='Expires in '+diffMin+'m';}
        else{const h=Math.floor(diffMin/60),m=diffMin%60;el.textContent='Expires in '+h+'h'+(m>0?' '+m+'m':'');}
      });
    };
    updateCountdowns();
    setInterval(updateCountdowns,30000);
  }
})();
</script>
<?php include __DIR__.'/includes/footer.php'; ?>
