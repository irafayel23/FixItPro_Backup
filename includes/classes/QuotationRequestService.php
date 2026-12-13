<?php
declare(strict_types=1);
require_once __DIR__.'/SpecificServiceDiscovery.php';
require_once __DIR__.'/BookingService.php';
require_once __DIR__.'/BookingCancellation.php';
require_once __DIR__.'/SpecificQuoteTravelService.php';
require_once __DIR__.'/AppointmentValidator.php';
require_once __DIR__.'/../customer_declarations.php';
require_once __DIR__.'/../upload_helper.php';
require_once __DIR__.'/ScopeReviewService.php';

/** Staged request, offer, acceptance and atomic reservation workflow. */
final class QuotationRequestService {
    private PDO $p;
    public function __construct(PDO $p){$this->p=$p;}
    private function lockSchedulingRow():void {
        if(!$this->p->inTransaction())throw new LogicException('Scheduling lock requires a transaction.');
        $name='booking-offer-scheduling';
        $this->p->prepare('INSERT INTO system_jobs (job_key) VALUES (?) ON DUPLICATE KEY UPDATE job_key=VALUES(job_key)')->execute([$name]);
        $lock=$this->p->prepare('SELECT job_key FROM system_jobs WHERE job_key=? FOR UPDATE');
        $lock->execute([$name]);
        if($lock->fetchColumn()!==$name)throw new RuntimeException('Scheduling lock unavailable.');
    }
    public static function enabled(PDO $p):bool {
        return BookingPricing::specificQuoteEnabled($p);
    }
    public static function readOnlyBookingAccessible(PDO $p,int $bid,string $role,int $uid):bool {
        if($bid<=0||!in_array($role,['customer','worker','admin'],true)||$uid<=0||!BookingPricing::quotationSchemaReady($p))return false;
        $owner=$role==='admin'?'1=1':"b.{$role}_id=?";
        $q=$p->prepare("SELECT 1 FROM bookings b WHERE b.id=? AND b.booking_model='specific_quote' AND {$owner} LIMIT 1");
        $q->execute($role==='admin'?[$bid]:[$bid,$uid]);
        return (bool)$q->fetchColumn();
    }
    public static function hasReadOnlyListRecords(PDO $p,string $role,int $uid):bool {
        if(!in_array($role,['customer','worker','admin'],true)||$uid<=0||!BookingPricing::quotationSchemaReady($p))return false;
        $owner=$role==='admin'?'1=1':"b.{$role}_id=?";
        $q=$p->prepare("SELECT 1 FROM bookings b WHERE b.booking_model='specific_quote' AND {$owner} LIMIT 1");
        $q->execute($role==='admin'?[]:[$uid]);
        return (bool)$q->fetchColumn();
    }
    private function atomic(callable $fn){
        if(!self::enabled($this->p))throw new DomainException('Quotation requests are unavailable outside the isolated test environment.',403);
        $owns=!$this->p->inTransaction();if($owns)$this->p->beginTransaction();else $this->p->exec('SAVEPOINT phase3b_operation');
        try{$r=$fn();if($owns)$this->p->commit();else $this->p->exec('RELEASE SAVEPOINT phase3b_operation');return $r;}
        catch(Throwable $e){if($owns&&$this->p->inTransaction())$this->p->rollBack();elseif(!$owns)$this->p->exec('ROLLBACK TO SAVEPOINT phase3b_operation');throw $e;}
    }
    private function actor(string $role):array {
        if(($_SESSION['user_role']??'')!==$role)throw new DomainException('Unauthorized quotation action.',403);
        $q=$this->p->prepare('SELECT * FROM users WHERE id=? AND role=? AND is_active=1 AND email_verified_at IS NOT NULL FOR UPDATE');$q->execute([(int)($_SESSION['user_id']??0),$role]);$u=$q->fetch();if(!$u)throw new DomainException('Active verified account required.',403);return $u;
    }
    public static function text($value,int $max=2000):string {
        if(!is_string($value)||trim($value)===''||mb_strlen(trim($value))>$max)throw new DomainException('Provide a meaningful value within the field length limit.');return trim($value);
    }
    public static function decimal($value,int $digits,int $scale,bool $positive):string {
        if(!is_string($value)||!preg_match('/\A(?:0|[1-9][0-9]{0,'.($digits-1).'})(?:\.[0-9]{1,'.$scale.'})?\z/D',$value))throw new DomainException('Enter an exact decimal within the supported range.');
        [$whole,$part]=array_pad(explode('.',$value),2,'');$part=str_pad($part,$scale,'0');
        if($positive&&trim($whole.$part,'0')==='')throw new DomainException('Quantity must be positive.');return $whole.'.'.$part;
    }
    private static function validateWholePesos(array $lines): void {
        foreach ($lines as [, , , $quantity, $price]) {
            if (!str_ends_with($price, '.00')) {
                throw new DomainException('Enter labor and material prices in whole pesos.');
            }
            // Quantities have three decimal places. Check fractional units without floating point rounding.
            $fraction = (int)substr($quantity, -3);
            if (($fraction * (int)$price) % 1000 !== 0) {
                throw new DomainException('Choose a price and quantity that give a whole-peso total for each item.');
            }
        }
    }

    public static function quantity($value,string $unit,bool $enforceDiscrete=true):string {
        $quantity=self::decimal($value,7,3,true);
        $discrete=['job','visit','point','fixture','item','unit'];
        if($enforceDiscrete&&in_array(strtolower(trim($unit)),$discrete,true)&&trim(substr(strrchr($quantity,'.'),1),'0')!=='')throw new DomainException('Quantity for '.$unit.' must be a whole number.');
        return $quantity;
    }
    private function booking(int $id,string $role,int $uid,bool $lock=true):array {
        $q=$this->p->prepare('SELECT * FROM bookings WHERE id=?'.($lock?' FOR UPDATE':''));$q->execute([$id]);$b=$q->fetch();
        if(!$b||$b['booking_model']!=='specific_quote'||($role!=='admin'&&(int)$b[$role.'_id']!==$uid))throw new DomainException('Request not found or access denied.',403);return $b;
    }
    private function checkWorkDays(int $worker,array $services,array $days,int $bid=0,bool $reserve=false): void {
        $validator=new AppointmentValidator($this->p);
        foreach ($days as $day) {
            $at=$day['scheduled_at'];
            $this->eligible($worker,$services,$at);
            $result=$validator->validateAppointment($worker,$at,[
                'context'=>$reserve ? 'acceptance' : 'request','duration_minutes'=>(int)$day['duration_minutes'],
                'exclude_booking_id'=>$bid,'for_update'=>$reserve,'lock_active'=>$reserve,
            ]);
            if (!$result['valid']) throw new DomainException(substr($at,0,10).' — '.$result['reason']);
        }
    }

    private function proposedDays(array $booking,array $in,array $ids): array {
        $bid=(int)$booking['id'];
        $request=BookingWorkDays::rows($this->p,$bid);
        $days=BookingWorkDays::parse($in['work_days']??null);
        if ((bool)$request !== (bool)$days) throw new DomainException('Keep the original single-day or multi-day booking type.');
        if (!$days) return [];
        if (!empty($booking['accepted_quotation_id'])) {
            $prior=BookingWorkDays::rows($this->p,$bid,(int)$booking['accepted_quotation_id']);
            if (array_filter(array_column($prior,'completed_at')) || !empty($booking['travel_started_at']))
                throw new DomainException('The project has started. A new quotation cannot replace completed work.');
        }
        if (($in['change_address']??'')==='1') throw new DomainException('Keep one project address.');
        $this->checkWorkDays((int)$booking['worker_id'],$ids,$days,$bid);
        return $days;
    }

    private function appointment(int $worker,string $at,int $minutes=120):void {
        $date=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$at,new DateTimeZone('Asia/Manila'));
        if(!$date||$date->format('Y-m-d H:i:s')!==$at||!in_array($date->format('H:i'),AppointmentValidator::STANDARD_SLOTS,true)||$date->format('s')!=='00')throw new DomainException('Choose a valid date and standard appointment time.');
        // Preliminary preview uses the existing validator capacity, not a reservation.
        if($minutes<1||$minutes>480)throw new DomainException('The current appointment preview supports 1–480 minutes.');
        $r=(new AppointmentValidator($this->p))->validateAppointment($worker,$at,['for_slot_view'=>true,'duration_minutes'=>$minutes]);
        if(!$r['valid'])throw new DomainException($r['reason']);
    }
    private function eligible(int $worker,array $ids,string $at):void {
        $q=$this->p->prepare("SELECT wp.id,wp.service_lat,wp.service_lng,u.is_active,u.is_verified FROM worker_profiles wp JOIN users u ON u.id=wp.user_id WHERE u.id=? FOR UPDATE");$q->execute([$worker]);$w=$q->fetch();
        if(!$w||!$w['is_active']||!$w['is_verified']||!isWithinBacolodBoundary($w['service_lat'],$w['service_lng']))throw new DomainException('Worker unavailable or outside supported coverage.');
        $m=new WorkerSpecificServiceManagement($this->p);
        foreach($ids as $id){$q=$this->p->prepare('SELECT service_code,qualification_class,authorization_validation_status FROM service_catalog WHERE id=? FOR UPDATE');$q->execute([$id]);$sc=$q->fetch();if($sc&&WorkerSpecificServiceManagement::isServiceRestrictedForRollout($this->p,$sc))throw new DomainException('Regulated services remain restricted during this rollout.');
            if(!$m->eligibility((int)$w['id'],(int)$id,true,null,true)['eligible']||!$m->eligibility((int)$w['id'],(int)$id,true,substr($at,0,10),true)['eligible'])throw new DomainException('The assigned worker must remain eligible for every selected service now and on the proposed date.');}
    }
    private function laborLine(array $service, ?string $requestedQuantity, $confirmedQuantity, $input): array {
        $sid=(int)$service['service_id'];
        $unit=(string)$service['quantity_unit'];
        $isJob=strcasecmp(trim($unit),'Job')===0;
        if(!is_array($input)){
            if($isJob&&(is_string($input)||is_int($input)||is_float($input)))$input=['amount'=>(string)$input];
            else throw new DomainException('Provide a pricing method and labor amount for every service.');
        }
        $method=$isJob?'fixed':($input['method']??'');
        if(!$isJob&&!in_array($method,['unit_based','fixed'],true))throw new DomainException('Choose Unit-Based Pricing or Fixed Price for each service.');
        if($isJob&&isset($input['method'])&&$input['method']!=='fixed')throw new DomainException('Job services use Fixed Price automatically.');
        $rawQuantity=is_string($confirmedQuantity)?$confirmedQuantity:(is_int($confirmedQuantity)||is_float($confirmedQuantity)?(string)$confirmedQuantity:'');
        $quantity=self::quantity($rawQuantity?:((string)($service['quantity']??'')),$unit,(bool)($service['enforce_discrete_quantity']??true));
        $quantityCeiling=max((float)($requestedQuantity??0),(float)($service['quantity_ceiling']??0));
        $scopeNote='';
        if(is_scalar($input['scope_note']??null)&&trim((string)$input['scope_note'])!=='')$scopeNote=self::text((string)$input['scope_note'],1000);
        if($quantityCeiling>0&&(float)$quantity>$quantityCeiling+0.000001){
            $reason=is_scalar($input['quantity_reason']??null)?trim((string)$input['quantity_reason']):'';
            if($reason!=='' && BookingService::countWords($reason)>=5)
                $scopeNote=self::text(rtrim($scopeNote).($scopeNote!==''?' — ':'').'Quantity correction: '.$reason,1000);
            elseif(!str_contains($scopeNote,'Quantity correction:')||BookingService::countWords($scopeNote)<7)
                throw new DomainException($service['service_name_snapshot'].' quantity exceeds the customer request or approved amount. Explain the correction in at least five words for customer approval.');
        }
        if($method==='fixed'&&BookingService::countWords($scopeNote)<5)throw new DomainException('Describe the fixed-price included work and deliverables in at least five words.');
        $amount=self::decimal($input['amount']??null,10,2,false);
        $lower=$service['reference_price_lower']??null;$upper=$service['reference_price_upper']??null;
        if($lower===null||$upper===null||!is_numeric($lower)||!is_numeric($upper)||(float)$lower<=0||(float)$upper<(float)$lower)
            throw new DomainException('The validated Service Price Range is unavailable for '.$service['service_name_snapshot'].'. Contact support before sending this quotation.');
        $amountCents=(int)round((float)$amount*100);$lowerCents=(int)round((float)$lower*100);$upperCents=(int)round((float)$upper*100);
        $quantityMilli=(int)round((float)$quantity*1000);
        $below=$method==='fixed'?$amountCents*1000<$lowerCents*$quantityMilli:$amountCents<$lowerCents;
        $above=$method==='fixed'?$amountCents*1000>$upperCents*$quantityMilli:$amountCents>$upperCents;
        if($below||$above)throw new DomainException($service['service_name_snapshot'].' labor must be within PHP '.BookingPricing::formatQuoteAmount($lower).'–'.BookingPricing::formatQuoteAmount($upper).' per '.$unit.'.'.($method==='fixed'?' Enter a Pakyawan amount whose equivalent rate is within that range for the confirmed quantity.':''));
        return [
            'service'=>[
                'service_id'=>$sid,
                'service_name_snapshot'=>(string)$service['service_name_snapshot'],
                'requested_quantity'=>$requestedQuantity,
                'quantity'=>$quantity,
                'quantity_unit'=>$unit,
                'included_work_snapshot'=>(string)($service['included_work_snapshot']??''),
                'scope_limitations_snapshot'=>(string)($service['scope_limitations_snapshot']??''),
                'scope_note'=>$scopeNote,
            ],
            'line'=>[
                $sid,'labor',(string)$service['service_name_snapshot'],
                $method==='fixed'?'1.000':$quantity,$amount,
                $method==='fixed'?'Fixed labor':$unit,'worker',$method,
            ],
        ];
    }
    private function event(array $b,int $actor,string $role,string $event,string $reason,int $recipient,string $key,?string $toStatus=null):void {
        $this->p->prepare('INSERT INTO booking_status_history(booking_id,from_status,to_status,changed_by,actor_role,reason) VALUES (?,?,?,?,?,?)')->execute([$b['id'],$b['status'],$toStatus??$b['status'],$actor,$role,$event.': '.$reason]);
        $this->p->prepare("INSERT INTO notifications(user_id,title,message,type,dedupe_key) VALUES (?,?,?,'booking',?) ON DUPLICATE KEY UPDATE id=id")->execute([$recipient,$event,'Request #'.$b['id'].': '.$reason,$key]);
    }
    private function screenDescriptionForCategories(array $categoryIds,string $description):array {
        $terms=[];$ambiguous=false;
        foreach(array_unique(array_map('intval',$categoryIds)) as $categoryId){
            if($categoryId<1)continue;
            $screen=ScopeReviewService::screen($this->p,$categoryId,$description);
            ScopeReviewService::assertAllowed($screen);
            if(!empty($screen['is_ambiguous'])){$ambiguous=true;$terms=array_merge($terms,$screen['flagged_terms']??[]);}
        }
        $terms=array_values(array_unique($terms));
        return ['is_prohibited'=>false,'is_ambiguous'=>$ambiguous,'requires_admin_review'=>$ambiguous,'flagged_terms'=>$terms];
    }
    private static function mergeScopeScreens(array $first,array $second):array {
        $terms=array_values(array_unique(array_merge($first['flagged_terms']??[],$second['flagged_terms']??[])));
        $ambiguous=!empty($first['is_ambiguous'])||!empty($second['is_ambiguous']);
        return ['is_prohibited'=>false,'is_ambiguous'=>$ambiguous,'requires_admin_review'=>$ambiguous,'flagged_terms'=>$terms];
    }
    private static function materialName($raw):string {
        $name=self::text($raw,200);
        if(preg_match('/\b(labor|labour|workmanship|manpower|pakyawan|service fee|installation fee|repair fee|travel fee|inspection fee|call[\s-]?out|transportation)\b/i',$name)){
            throw new DomainException('Material lines must describe physical materials only; travel, inspection, service, call-out, and transportation charges cannot be listed as materials.');
        }
        return $name;
    }
    public function create(array $in, ?array $files = null):int {
        $jobPhotoPath = null;
        if ($files !== null && isset($files['job_photo']) && (int)($files['job_photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            try {
                $jobPhotoPath = handleSecureUpload($files['job_photo'], 'jobs', ['image/jpeg', 'image/png', 'image/webp']);
            } catch (RuntimeException $e) {
                throw new DomainException($e->getMessage(), 422);
            }
        }
        try {
        return $this->atomic(function()use($in, $jobPhotoPath):int{
            if(!AppointmentValidator::schedulingPreferencesEnabled($this->p))throw new DomainException('Flexible scheduling is unavailable until its isolated schema migration is applied.',503);
            $u=$this->actor('customer');assertCustomerProfileAddressComplete($this->p,(int)$u['id']);assertCustomerDeclarations($this->p,(int)$u['id']);
            $cancellationPolicy=BookingCancellation::enrollment($this->p);
            if($cancellationPolicy)BookingCancellation::validateAgreement($in,(string)$cancellationPolicy['version']);
            elseif(array_key_exists('cancellation_policy_version',$in))throw new DomainException(BookingCancellation::POLICY_CHANGED,422);
            $ids=SpecificServiceDiscovery::ids($in['services']??null);sort($ids);
            $bookable=$this->p->prepare('SELECT id,category_id,reference_price_unit FROM service_catalog WHERE id=? AND is_active=1 AND available_for_new_bookings=1 FOR UPDATE');
            $serviceUnits=[];$serviceCategories=[];foreach($ids as $serviceId){$bookable->execute([$serviceId]);$service=$bookable->fetch();if(!$service)throw new DomainException('One or more selected services are unavailable.');$serviceUnits[$serviceId]=(string)$service['reference_price_unit'];$serviceCategories[$serviceId]=(int)$service['category_id'];}
            $worker=filter_var($in['worker_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!$worker)throw new DomainException('Choose a worker.');
            $days=BookingWorkDays::parse($in['work_days']??null);
            if (($in['booking_length']??'')==='Multi-day' && !$days) throw new DomainException('Choose at least two workdays.');
            if ($days) {
                $in['preferred_at']=$in['requested_at']=$days[0]['scheduled_at'];
                $in['scheduling_mode']='specific';
            }
            $at=self::text($in['preferred_at']??null,19);$description=self::text($in['description']??null);if(BookingService::countWords($description)<5)throw new DomainException('Describe the job in at least five words.');
            $scopeReview=$this->screenDescriptionForCategories(array_values($serviceCategories),$description);
            $mode=$in['scheduling_mode']??'specific';if(!is_string($mode)||!in_array($mode,['specific','preferred_period','next_available','urgent'],true))throw new DomainException('Choose a supported scheduling preference.');
            $preferredDate=$in['preferred_date']??null;$preferredPeriod=$in['preferred_period']??null;
            if($preferredDate!==null&&!is_string($preferredDate))throw new DomainException('Invalid preferred date.');
            if($preferredPeriod!==null&&!is_string($preferredPeriod))throw new DomainException('Invalid preferred time of day.');
            if($mode==='preferred_period'){
                $date=DateTimeImmutable::createFromFormat('!Y-m-d',(string)$preferredDate,new DateTimeZone('Asia/Manila'));
                $dateErrors=DateTimeImmutable::getLastErrors();
                if(!$date||($dateErrors!==false&&($dateErrors['warning_count']||$dateErrors['error_count']))||$date->format('Y-m-d')!==$preferredDate
                    ||!in_array($preferredPeriod,['morning','afternoon','anytime','evening'],true))throw new DomainException('Choose a valid preferred date and time of day.');
            }else{$preferredDate=null;$preferredPeriod=null;}
            $requestedAt=$in['requested_at']??$at;
            if($mode==='specific'){
                if(!is_string($requestedAt))throw new DomainException('Choose a valid preferred appointment time.');
                $requestedDate=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$requestedAt,new DateTimeZone('Asia/Manila'));
                if(!$requestedDate||$requestedDate->format('Y-m-d H:i:s')!==$requestedAt||$requestedDate->format('s')!=='00'||!in_array($requestedDate->format('H:i'),AppointmentValidator::STANDARD_SLOTS,true))throw new DomainException('Choose a valid preferred appointment time.');
            }else{$requestedAt=null;}
            if(($in['pin_confirmed']??null)!=='1')throw new DomainException('Confirm the service location pin.');
            $barangay=self::text($in['barangay']??null,100);$street=self::text($in['street']??null,500);$landmark=self::text($in['house_or_landmark']??null,250);
            if(!in_array($barangay,customerProfileBarangays(),true)||!isWithinBacolodBoundary($in['lat']??null,$in['lng']??null))throw new DomainException('Choose a valid Bacolod barangay and map pin.');
            assertAddressBarangayPinConsistency($barangay,(float)$in['lat'],(float)$in['lng']);
            if(($error=validateBookingAddressQuality($street,$landmark))!==null)throw new DomainException($error);
            $recipient=$phone=null;if(($in['recipient_mode']??'self')==='adult'){
                $recipient=self::text($in['recipient_name']??null,150);$phone=normalizeRegistrationMobile($in['recipient_phone']??null);
                if(!$phone||($in['recipient_consent']??null)!=='1')throw new DomainException('Confirm the adult recipient consent, adult status and permission, with a valid mobile number.');
            }elseif(($in['recipient_mode']??'self')!=='self')throw new DomainException('Invalid recipient choice.');
            if(isset($in['quantities'])&&!is_array($in['quantities']))throw new DomainException('Invalid service quantities.');
            $quantities=[];foreach($ids as $id)$quantities[$id]=self::quantity($in['quantities'][$id]??'1',$serviceUnits[$id]);
            $key=$in['request_key']??null;if(!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key))throw new DomainException('Invalid request receipt.');
            $fingerprint=hash('sha256',json_encode([$worker,$ids,$quantities,$at,$mode,$preferredDate,$preferredPeriod,$requestedAt,$description,$barangay,$street,$landmark,(string)$in['lat'],(string)$in['lng'],$recipient,$phone,$cancellationPolicy['version']??null],JSON_THROW_ON_ERROR));
            if ($days) $fingerprint=hash('sha256',$fingerprint.json_encode($days,JSON_THROW_ON_ERROR));
            // Serialize retries for this customer before looking up the receipt.
            $q=$this->p->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');$q->execute([$u['id']]);
            $q=$this->p->prepare('SELECT id,request_fingerprint FROM bookings WHERE customer_id=? AND request_key=? FOR UPDATE');$q->execute([$u['id'],$key]);$old=$q->fetch();
            if($old){if(!hash_equals((string)$old['request_fingerprint'],$fingerprint))throw new DomainException('This receipt was used for different request details.');return (int)$old['id'];}
            if ($days) {
                $this->checkWorkDays($worker,$ids,$days);
            } else {
                $suggestions=(new AppointmentValidator($this->p))->suggestAppointments($worker,120,$mode,$preferredDate,$preferredPeriod,$requestedAt);
                $offeredSlots=array_merge($suggestions['preferred'],$suggestions['alternatives']);
                if(!in_array($at,array_column($offeredSlots,'scheduled_at'),true))throw new DomainException('Choose one of the currently suggested appointment times.');
                $this->eligible($worker,$ids,$at);$this->appointment($worker,$at);
            }
            $bookingColumns='customer_id,worker_id,category_id,scheduled_at,address,lat,lng,destination_confirmed,status,booking_model,notes,request_key,request_fingerprint,service_barangay,service_street,service_house_or_landmark,recipient_name,recipient_phone,recipient_consent_at';
            $bookingValues="?,?,NULL,?,?,?,?,1,'quotation_pending','specific_quote',?,?,?,?,?,?,?,?,?";
            $bookingParams=[$u['id'],$worker,$at,$street.', '.$landmark.', '.$barangay.', Bacolod City',$in['lat'],$in['lng'],$description,$key,$fingerprint,$barangay,$street,$landmark,$recipient,$phone,$recipient?date('Y-m-d H:i:s'):null];
            if($jobPhotoPath!==null){$bookingColumns.=',job_photo';$bookingValues.=',?';$bookingParams[]=$jobPhotoPath;}
            if($cancellationPolicy){$bookingColumns.=',cancellation_policy_version';$bookingValues.=',?';$bookingParams[]=$cancellationPolicy['version'];}
            $this->p->prepare("INSERT INTO bookings($bookingColumns) VALUES ($bookingValues)")->execute($bookingParams);
            $id=(int)$this->p->lastInsertId();$insert=$this->p->prepare('INSERT INTO booking_requested_services(booking_id,service_id,service_name_snapshot,quantity,quantity_unit) SELECT ?,id,name,?,COALESCE(reference_price_unit,\'Job\') FROM service_catalog WHERE id=? AND is_active=1 AND available_for_new_bookings=1');
            BookingWorkDays::save($this->p,$id,null,$days);
            if($cancellationPolicy)BookingCancellation::acknowledge($this->p,$cancellationPolicy,(int)$u['id'],'customer',$id);
            foreach($ids as $service){$insert->execute([$id,$quantities[$service],$service]);if($insert->rowCount()!==1)throw new DomainException('Selected service is unavailable.');}
            ScopeReviewService::flagAmbiguousBooking($this->p,$id,$scopeReview,(int)$u['id'],'customer');
            $this->p->prepare('INSERT INTO booking_scheduling_preferences(booking_id,scheduling_mode,preferred_date,preferred_period,requested_at,selected_suggestion_at) VALUES (?,?,?,?,?,?)')
                ->execute([$id,$mode,$preferredDate,$preferredPeriod,$requestedAt,$at]);
            $b=$this->booking($id,'customer',(int)$u['id']);$this->event($b,(int)$u['id'],'customer','Specific-service request received','Review services and prepare a fixed quotation.',(int)$worker,"quote-request:$id");return $id;
        });
        } catch (Throwable $e) {
            if ($jobPhotoPath !== null) {
                @unlink(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, ltrim($jobPhotoPath, '/')));
            }
            throw $e;
        }
    }

    public function expireUnansweredRequest(int $bookingId, ?int $now = null): bool {
        if ($bookingId < 1) throw new InvalidArgumentException('Invalid booking identifier.');
        return $this->atomic(function () use ($bookingId, $now): bool {
            $query = $this->p->prepare('SELECT * FROM bookings WHERE id=? FOR UPDATE');
            $query->execute([$bookingId]);
            $booking = $query->fetch();
            if (!$booking || $booking['booking_model'] !== 'specific_quote'
                || $booking['status'] !== 'quotation_pending'
                || $booking['accepted_quotation_id'] !== null
                || !AppointmentValidator::isPendingSlaExpired($booking, $now)) {
                return false;
            }

            $existingOffer = $this->p->prepare('SELECT 1 FROM booking_quotations WHERE booking_id=? LIMIT 1 FOR UPDATE');
            $existingOffer->execute([$bookingId]);
            if ($existingOffer->fetchColumn()) return false;

            $expiryStatus = BookingStateMachine::expiryStatus($this->p);
            $update = $this->p->prepare("
                UPDATE bookings
                SET status=?, cancelled_by='system', updated_at=NOW()
                WHERE id=? AND booking_model='specific_quote'
                  AND status='quotation_pending' AND accepted_quotation_id IS NULL
            ");
            $update->execute([$expiryStatus, $bookingId]);
            if ($update->rowCount() !== 1) return false;

            $reason = 'Specific-service request expired under the unanswered-response SLA.';
            $this->p->prepare('
                INSERT INTO booking_status_history(booking_id,from_status,to_status,changed_by,actor_role,reason)
                VALUES (?, ?, ?, NULL, ?, ?)
            ')->execute([$bookingId, 'quotation_pending', $expiryStatus, 'system', $reason]);

            $insertNotification = $this->p->prepare("
                INSERT INTO notifications(user_id,title,message,type,dedupe_key)
                VALUES (?, ?, ?, 'booking', ?) ON DUPLICATE KEY UPDATE id=id
            ");
            $insertNotification->execute([
                (int)$booking['customer_id'],
                'Worker did not respond in time',
                "Your specific-service request expired because the worker did not respond within the response window. Use this notice's rebooking link to compare other eligible workers; your requested services are prefilled.",
                "booking-sla:{$bookingId}:customer",
            ]);
            $insertNotification->execute([
                (int)$booking['worker_id'],
                'Unanswered booking request expired',
                'A specific-service request was closed because no response was recorded before its response window ended. This does not create a no-show finding.',
                "booking-sla:{$bookingId}:worker",
            ]);

            return true;
        });
    }

    public function offer(int $bid,array $in):int {
        return $this->atomic(function()use($bid,$in){$u=$this->actor('worker');$b=$this->booking($bid,'worker',(int)$u['id']);
            if($b['status']!=='quotation_pending'||$b['accepted_quotation_id']!==null)throw new DomainException('This request cannot receive an initial quotation.');
            if(AppointmentValidator::isPendingSlaExpired($b))throw new DomainException('The response window for this request has expired.',409);
            $policyVersion=$b['cancellation_policy_version']??null;
            if($policyVersion!==null){
                if(array_key_exists('cancellation_policy_version',$in)&&$in['cancellation_policy_version']!==$policyVersion)throw new DomainException(BookingCancellation::POLICY_CHANGED,422);
                if(!BookingCancellation::workerAcknowledged($this->p,(int)$u['id'],(string)$policyVersion)){
                    BookingCancellation::validateAgreement($in,(string)$policyVersion);
                    $policy=BookingCancellation::policy($this->p,(string)$policyVersion);
                    if(!$policy)throw new RuntimeException('Booking cancellation policy is unavailable.');
                    BookingCancellation::acknowledge($this->p,$policy,(int)$u['id'],'worker',$bid);
                }
            }elseif(array_key_exists('cancellation_policy_version',$in))throw new DomainException(BookingCancellation::POLICY_CHANGED,422);
            $q=$this->p->prepare('SELECT rs.*,sc.category_id,sc.description AS included_work_snapshot,sc.scope_limitations AS scope_limitations_snapshot,sc.reference_price_unit AS current_quantity_unit,sc.reference_price_lower,sc.reference_price_upper,sc.available_for_new_bookings AS current_bookable FROM booking_requested_services rs JOIN service_catalog sc ON sc.id=rs.service_id WHERE rs.booking_id=? ORDER BY rs.service_id');$q->execute([$bid]);$services=$q->fetchAll();$ids=array_map('intval',array_column($services,'service_id'));
            $scopeReview=$this->screenDescriptionForCategories(array_column($services,'category_id'),(string)($b['notes']??''));
            $days=$this->proposedDays($b,$in,$ids);
            if ($days) {
                $in['proposed_at']=$days[0]['scheduled_at'];
                $in['duration_minutes']=$days[0]['duration_minutes'];
            }
            $at=self::text($in['proposed_at']??null,19);$duration=filter_var($in['duration_minutes']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>480]]);if(!$duration)throw new DomainException('Enter a supported positive duration in minutes.');
            $this->eligible((int)$u['id'],$ids,$at);$this->appointment((int)$u['id'],$at,$duration);
            $q=$this->p->prepare("SELECT * FROM booking_quotations WHERE booking_id=? ORDER BY version FOR UPDATE");$q->execute([$bid]);$prior=$q->fetchAll();
            foreach($prior as $quote)if($quote['status']==='offered'){
                if($quote['expires_at']<=date('Y-m-d H:i:s'))$this->transitionLocked($b,$quote,'expired',(int)$u['id'],'worker','Offer expired.');
                else throw new DomainException('Withdraw the current offer before preparing a fresh version.');
            }
            $labor=$in['labor']??null;$quantities=$in['quantities']??[];if(!is_array($labor)||count($labor)!==count($ids)||!is_array($quantities))throw new DomainException('Provide one labor line and confirmed quantity for every requested service.');
            $lines=[];$serviceSnapshots=[];
            foreach($services as $s){$sid=(int)$s['service_id'];if(!array_key_exists($sid,$labor))throw new DomainException('Missing requested labor service.');$s['enforce_discrete_quantity']=(int)$s['current_bookable']===1&&strcasecmp((string)$s['quantity_unit'],(string)$s['current_quantity_unit'])===0;$built=$this->laborLine($s,(string)$s['quantity'],$quantities[$sid]??$s['quantity'],$labor[$sid]);$scopeReview=self::mergeScopeScreens($scopeReview,$this->screenDescriptionForCategories([(int)$s['category_id']],(string)$built['service']['scope_note']));$serviceSnapshots[]=$built['service'];$lines[]=$built['line'];}
            $materials=$in['materials']??[];if(!is_array($materials)||count($materials)>100)throw new DomainException('Invalid material list.');$seen=[];
            foreach($materials as $material){if(!is_array($material))throw new DomainException('Invalid material item.');$sid=filter_var($material['service_id']??null,FILTER_VALIDATE_INT);if(!in_array($sid,$ids,true))throw new DomainException('Material service was not requested.');
                $name=self::materialName($material['description']??null);$identity=mb_strtolower(preg_replace('/\s+/u',' ',$name));if(isset($seen[$identity]))throw new DomainException('Combine duplicate materials into one quantity, including materials shared across services.');$seen[$identity]=true;
                $supplier=$material['supplied_by']??'';if(!in_array($supplier,['worker','customer'],true))throw new DomainException('Choose who supplies each material.');
                $amount=self::decimal($material['unit_amount']??null,10,2,false);if($supplier==='customer'&&$amount!=='0.00')throw new DomainException('Customer-supplied materials cannot be charged.');
                $lines[]=[$sid,'material',$name,self::decimal($material['quantity']??null,7,3,true),$amount,self::text($material['unit']??null,80),$supplier,null];
            }
            self::validateWholePesos($lines);
            $now=$this->p->query('SELECT NOW()')->fetchColumn();$expires=min(date('Y-m-d H:i:s',strtotime($now.' +24 hours')),$at);$version=$prior?(int)end($prior)['version']+1:1;
            $this->p->prepare("INSERT INTO booking_quotations(booking_id,customer_id,worker_id,version,total_amount,estimated_duration_minutes,proposed_scheduled_at,proposed_address,proposed_barangay,proposed_street,proposed_house_or_landmark,proposed_lat,proposed_lng,created_at,expires_at) VALUES (?,?,?,?,0,?,?,?,?,?,?,?,?,?,?)")->execute([$bid,$b['customer_id'],$u['id'],$version,$duration,$at,$b['address'],$b['service_barangay'],$b['service_street'],$b['service_house_or_landmark'],$b['lat'],$b['lng'],$now,$expires]);$qid=(int)$this->p->lastInsertId();
            BookingWorkDays::save($this->p,$bid,$qid,$days);
            $svcSnap=$this->p->prepare('INSERT INTO booking_quotation_services(quotation_id,booking_id,service_id,service_name_snapshot,requested_quantity,quantity,quantity_unit,included_work_snapshot,scope_limitations_snapshot,scope_note) VALUES (?,?,?,?,?,?,?,?,?,?)');
            foreach($serviceSnapshots as $s)$svcSnap->execute([$qid,$bid,$s['service_id'],$s['service_name_snapshot'],$s['requested_quantity'],$s['quantity'],$s['quantity_unit'],$s['included_work_snapshot'],$s['scope_limitations_snapshot'],$s['scope_note']]);
            $insert=$this->p->prepare('INSERT INTO booking_quotation_items(quotation_id,booking_id,service_id,item_type,description,quantity,unit_amount,unit_label,supplied_by,pricing_method) VALUES (?,?,?,?,?,?,?,?,?,?)');foreach($lines as $line)$insert->execute(array_merge([$qid,$bid],$line));
            $q=$this->p->prepare('SELECT COALESCE(SUM(line_amount),0) FROM booking_quotation_items WHERE quotation_id=?');$q->execute([$qid]);$total=(string)$q->fetchColumn();$total=self::decimal($total,16,2,false);
            $this->p->prepare("UPDATE booking_quotations SET total_amount=?,status='offered' WHERE id=? AND status='draft'")->execute([$total,$qid]);
            ScopeReviewService::flagAmbiguousBooking($this->p,$bid,$scopeReview,(int)$u['id'],'worker');
            $this->event($b,(int)$u['id'],'worker','Quotation offered','Version '.$version.'; total PHP '.BookingPricing::formatQuoteAmount($total).'; no reservation or purchase authorization.',(int)$b['customer_id'],"quotation:$qid:offered");return $qid;
        });
    }
    public function reviseOffer(int $bid,array $in):int {
        return $this->atomic(function()use($bid,$in){
            $this->lockSchedulingRow();
            $u=$this->actor('worker');$b=$this->booking($bid,'worker',(int)$u['id']);
            $onSiteVariation=($in['on_site_variation']??'')==='1'&&($b['status']??'')==='in_progress';
            if($onSiteVariation){
                if($b['accepted_quotation_id']===null||$b['reservation_confirmed_at']===null)throw new DomainException('On-site variation requires active in-progress work.');
                if(($in['change_address']??'')==='1')throw new DomainException('Service destination cannot be changed during on-site work.');
                $this->assertOnSiteVariationAllowed($bid);
            }else{
                if($b['status']!=='accepted'||$b['accepted_quotation_id']===null||$b['reservation_confirmed_at']===null)throw new DomainException('Revised quotations are only allowed on confirmed accepted bookings.');
                if(!empty($b['travel_started_at']))throw new DomainException('Revisions and address changes are unavailable once travel has started.');
            }
            $revisionNote=self::text($in['revision_note']??null,1000);
            $ids=SpecificServiceDiscovery::ids($in['services']??null);sort($ids);
            if(isset($in['quantities'])&&!is_array($in['quantities']))throw new DomainException('Invalid service quantities.');
            $quantities=[];foreach($ids as $id)$quantities[$id]=self::decimal($in['quantities'][$id]??'1',7,3,true);
            $days=$this->proposedDays($b,$in,$ids);
            if ($days) {
                $in['proposed_at']=$days[0]['scheduled_at'];
                $in['duration_minutes']=$days[0]['duration_minutes'];
            }
            $at=$onSiteVariation?(string)$b['scheduled_at']:self::text($in['proposed_at']??null,19);
            $duration=filter_var($in['duration_minutes']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>480]]);
            if(!$duration)throw new DomainException('Enter a supported positive duration in minutes.');
            $this->eligible((int)$u['id'],$ids,$at);
            $date=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$at,new DateTimeZone('Asia/Manila'));
            if(!$date||$date->format('Y-m-d H:i:s')!==$at||!in_array($date->format('H:i'),AppointmentValidator::STANDARD_SLOTS,true)||$date->format('s')!=='00')throw new DomainException('Choose a valid date and standard appointment time.');
            $fit=(new AppointmentValidator($this->p))->validateAppointment((int)$u['id'],$at,['context'=>'acceptance','duration_minutes'=>$duration,'travel_buffer_minutes'=>BookingPricing::travelBufferMinutes($b),'exclude_booking_id'=>$bid,'allow_in_progress_variation'=>$onSiteVariation]);
            if(!$fit['valid'])throw new DomainException($fit['reason']);
            $proposedAddress=$b['address'];$proposedBarangay=$b['service_barangay'];$proposedStreet=$b['service_street'];$proposedLandmark=$b['service_house_or_landmark'];$proposedLat=$b['lat'];$proposedLng=$b['lng'];
            if(($in['change_address']??'')==='1'){
                if(($in['pin_confirmed']??null)!=='1')throw new DomainException('Confirm the proposed service location pin.');
                $proposedBarangay=self::text($in['barangay']??null,100);$proposedStreet=self::text($in['street']??null,500);$proposedLandmark=self::text($in['house_or_landmark']??null,250);
                if(!in_array($proposedBarangay,customerProfileBarangays(),true)||!isWithinBacolodBoundary($in['lat']??null,$in['lng']??null))throw new DomainException('Choose a valid Bacolod barangay and map pin.');
                assertAddressBarangayPinConsistency($proposedBarangay,(float)$in['lat'],(float)$in['lng']);
                if(($addrErr=validateBookingAddressQuality($proposedStreet,$proposedLandmark))!==null)throw new DomainException($addrErr);
                $proposedAddress=$proposedStreet.', '.$proposedLandmark.', '.$proposedBarangay.', Bacolod City';
                $proposedLat=$in['lat'];$proposedLng=$in['lng'];
            }
            $q=$this->p->prepare("SELECT * FROM booking_quotations WHERE booking_id=? ORDER BY version FOR UPDATE");$q->execute([$bid]);$prior=$q->fetchAll();
            $now=(string)$this->p->query('SELECT NOW()')->fetchColumn();
            foreach($prior as $quote)if($quote['status']==='offered'){
                if($quote['expires_at']<=$now)$this->transitionLocked($b,$quote,'expired',(int)$u['id'],'worker','Revision offer expired.');
                else throw new DomainException('Withdraw the current revision offer before preparing a fresh version.');
            }
            $catStmt=$this->p->prepare('SELECT id,category_id,name,COALESCE(reference_price_unit,\'Job\') AS unit,reference_price_lower,reference_price_upper,available_for_new_bookings,description AS included_work_snapshot,scope_limitations AS scope_limitations_snapshot FROM service_catalog WHERE id=? AND is_active=1');
            $priorServiceStmt=$this->p->prepare('SELECT service_id,quantity,requested_quantity,quantity_unit FROM booking_quotation_services WHERE quotation_id=?');
            $priorServiceStmt->execute([(int)$b['accepted_quotation_id']]);
            $priorServices=[];
            foreach($priorServiceStmt->fetchAll(PDO::FETCH_ASSOC) as $priorService)$priorServices[(int)$priorService['service_id']]=$priorService;
            $requestedServiceStmt=$this->p->prepare('SELECT quantity FROM booking_requested_services WHERE booking_id=? AND service_id=?');
            $servicesMeta=[];
            foreach($ids as $sid){
                $catStmt->execute([$sid]);$meta=$catStmt->fetch();
                if(!$meta)throw new DomainException('Selected service is unavailable.');
                $currentUnitApplies=(int)$meta['available_for_new_bookings']===1&&(!isset($priorServices[$sid])||strcasecmp((string)$priorServices[$sid]['quantity_unit'],(string)$meta['unit'])===0);
                $quantities[$sid]=self::quantity($quantities[$sid],(string)$meta['unit'],$currentUnitApplies);
                $requestedQuantity=$priorServices[$sid]['requested_quantity']??null;
                if($requestedQuantity===null&&isset($priorServices[$sid]))$requestedQuantity=$priorServices[$sid]['quantity'];
                if($requestedQuantity===null){$requestedServiceStmt->execute([$bid,$sid]);$requestedQuantity=$requestedServiceStmt->fetchColumn();}
                if($requestedQuantity===false||$requestedQuantity===null)$requestedQuantity=$quantities[$sid];
                $servicesMeta[$sid]=[
                    'service_id'=>$sid,
                    'category_id'=>(int)$meta['category_id'],
                    'service_name_snapshot'=>$meta['name'],
                    'requested_quantity'=>(string)$requestedQuantity,
                    'quantity'=>$quantities[$sid],
                    'quantity_ceiling'=>$priorServices[$sid]['quantity']??null,
                    'quantity_unit'=>$meta['unit'],
                    'reference_price_lower'=>$meta['reference_price_lower'],
                    'reference_price_upper'=>$meta['reference_price_upper'],
                    'enforce_discrete_quantity'=>$currentUnitApplies,
                    'included_work_snapshot'=>$meta['included_work_snapshot']??'',
                    'scope_limitations_snapshot'=>$meta['scope_limitations_snapshot']??'',
                ];
            }
            $scopeReview=$this->screenDescriptionForCategories(array_column($servicesMeta,'category_id'),(string)($b['notes']??'').' '.$revisionNote);
            $labor=$in['labor']??null;if(!is_array($labor)||count($labor)!==count($ids))throw new DomainException('Provide exactly one labor charge for every service in the revision.');
            $lines=[];$serviceSnapshots=[];
            foreach($servicesMeta as $sid=>$s){if(!array_key_exists($sid,$labor))throw new DomainException('Missing requested labor service.');$built=$this->laborLine($s,$s['requested_quantity'],$s['quantity'],$labor[$sid]);$scopeReview=self::mergeScopeScreens($scopeReview,$this->screenDescriptionForCategories([(int)$s['category_id']],(string)$built['service']['scope_note']));$serviceSnapshots[]=$built['service'];$lines[]=$built['line'];}
            $materials=$in['materials']??[];if(!is_array($materials)||count($materials)>100)throw new DomainException('Invalid material list.');$seen=[];
            foreach($materials as $material){if(!is_array($material))throw new DomainException('Invalid material item.');$sid=filter_var($material['service_id']??null,FILTER_VALIDATE_INT);if(!in_array($sid,$ids,true))throw new DomainException('Material service was not included in the revision.');
                $name=self::materialName($material['description']??null);$identity=mb_strtolower(preg_replace('/\s+/u',' ',$name));if(isset($seen[$identity]))throw new DomainException('Combine duplicate materials into one quantity, including materials shared across services.');$seen[$identity]=true;
                $supplier=$material['supplied_by']??'';if(!in_array($supplier,['worker','customer'],true))throw new DomainException('Choose who supplies each material.');
                $amount=self::decimal($material['unit_amount']??null,10,2,false);if($supplier==='customer'&&$amount!=='0.00')throw new DomainException('Customer-supplied materials cannot be charged.');
                $lines[]=[$sid,'material',$name,self::decimal($material['quantity']??null,7,3,true),$amount,self::text($material['unit']??null,80),$supplier,null];
            }
            self::validateWholePesos($lines);
            // Ensure fk_3a_item_requested is satisfied without activating unapproved services on the active booking.
            $chkReq=$this->p->prepare('SELECT 1 FROM booking_requested_services WHERE booking_id=? AND service_id=?');
            $insReq=$this->p->prepare("INSERT INTO booking_requested_services(booking_id,service_id,service_name_snapshot,quantity,quantity_unit,progress_status) VALUES (?,?,?,?,?,'staged')");
            foreach($servicesMeta as $sid=>$s){
                $chkReq->execute([$bid,$sid]);
                if(!$chkReq->fetchColumn())$insReq->execute([$bid,$sid,$s['service_name_snapshot'],$s['quantity'],$s['quantity_unit']]);
            }
            $expires=$onSiteVariation?date('Y-m-d H:i:s',strtotime($now.' +2 hours')):min(date('Y-m-d H:i:s',strtotime($now.' +24 hours')),$at);
            $version=$prior?(int)end($prior)['version']+1:1;
            $this->p->prepare("INSERT INTO booking_quotations(booking_id,customer_id,worker_id,supersedes_quotation_id,version,total_amount,estimated_duration_minutes,proposed_scheduled_at,proposed_address,proposed_barangay,proposed_street,proposed_house_or_landmark,proposed_lat,proposed_lng,revision_note,created_at,expires_at) VALUES (?,?,?,?,?,0,?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([$bid,$b['customer_id'],$u['id'],(int)$b['accepted_quotation_id'],$version,$duration,$at,$proposedAddress,$proposedBarangay,$proposedStreet,$proposedLandmark,$proposedLat,$proposedLng,$revisionNote,$now,$expires]);
            $qid=(int)$this->p->lastInsertId();
            BookingWorkDays::save($this->p,$bid,$qid,$days);
            $svcSnap=$this->p->prepare('INSERT INTO booking_quotation_services(quotation_id,booking_id,service_id,service_name_snapshot,requested_quantity,quantity,quantity_unit,included_work_snapshot,scope_limitations_snapshot,scope_note) VALUES (?,?,?,?,?,?,?,?,?,?)');
            foreach($serviceSnapshots as $s)$svcSnap->execute([$qid,$bid,$s['service_id'],$s['service_name_snapshot'],$s['requested_quantity'],$s['quantity'],$s['quantity_unit'],$s['included_work_snapshot'],$s['scope_limitations_snapshot'],$s['scope_note']]);
            $insert=$this->p->prepare('INSERT INTO booking_quotation_items(quotation_id,booking_id,service_id,item_type,description,quantity,unit_amount,unit_label,supplied_by,pricing_method) VALUES (?,?,?,?,?,?,?,?,?,?)');
            foreach($lines as $line)$insert->execute(array_merge([$qid,$bid],$line));
            $q=$this->p->prepare('SELECT COALESCE(SUM(line_amount),0) FROM booking_quotation_items WHERE quotation_id=?');$q->execute([$qid]);
            $total=self::decimal((string)$q->fetchColumn(),16,2,false);
            $this->p->prepare("UPDATE booking_quotations SET total_amount=?,status='offered' WHERE id=? AND status='draft'")->execute([$total,$qid]);
            ScopeReviewService::flagAmbiguousBooking($this->p,$bid,$scopeReview,(int)$u['id'],'worker');
            $this->event($b,(int)$u['id'],'worker','Revised quotation offered','Version '.$version.'; total PHP '.BookingPricing::formatQuoteAmount($total).'; pending customer approval (no reservation change or purchase authorization yet).',(int)$b['customer_id'],"quotation:$qid:offered");
            return $qid;
        });
    }
    public static function transitionAllowed(string $from,string $to):bool {return ($from==='draft'&&$to==='offered')||($from==='offered'&&in_array($to,['accepted','rejected','withdrawn','expired'],true))||($from==='accepted'&&$to==='superseded');}
    private function transitionLocked(array $b,array $q,string $to,int $uid,string $role,string $reason):void {
        if(!self::transitionAllowed($q['status'],$to))throw new DomainException('Quotation transition is unavailable.');
        $this->p->prepare('UPDATE booking_quotations SET status=?,decided_at=NOW(),decision_reason=? WHERE id=? AND status=?')->execute([$to,$reason,$q['id'],$q['status']]);
        $recipient=$role==='worker'?(int)$b['customer_id']:(int)$b['worker_id'];
        $this->event($b,$uid,$role,'Quotation '.$to,'Version '.$q['version'].': '.$reason,$recipient,'quotation:'.$q['id'].':'.$to);
    }
    public function accept(int $bid,int $qid):void {
        $this->atomic(function()use($bid,$qid){
            $this->lockSchedulingRow();
            $u=$this->actor('customer');$uid=(int)$u['id'];
            assertCustomerDeclarations($this->p,$uid);
            $b=$this->booking($bid,'customer',$uid);
            $q=$this->p->prepare('SELECT * FROM booking_quotations WHERE id=? AND booking_id=? FOR UPDATE');$q->execute([$qid,$bid]);$quote=$q->fetch();
            if(!$quote)throw new DomainException('Quotation not found.');
            if((int)($b['accepted_quotation_id']??0)===$qid&&$quote['status']==='accepted'&&$b['status']==='accepted'&&$b['reservation_confirmed_at']!==null)return;
            $isRevision=$quote['supersedes_quotation_id']!==null;
            $isOnSiteVariation=$isRevision&&($b['status']??'')==='in_progress';
            if($isRevision){
                if($isOnSiteVariation){
                    if($b['accepted_quotation_id']===null||$b['reservation_confirmed_at']===null)throw new DomainException('This booking is not eligible for on-site variation acceptance.');
                    if((string)$quote['proposed_scheduled_at']!==(string)$b['scheduled_at']||($quote['proposed_address']!==null&&(string)$quote['proposed_address']!==(string)$b['address']))throw new DomainException('On-site variation cannot change appointment time or destination.');
                    $this->assertOnSiteVariationAllowed($bid);
                }else{
                    if($b['status']!=='accepted'||$b['accepted_quotation_id']===null||$b['reservation_confirmed_at']===null)throw new DomainException('This booking is not eligible for revision acceptance.');
                    if(!empty($b['travel_started_at']))throw new DomainException('Revisions cannot be accepted once travel has started.');
                }
                if((int)$quote['supersedes_quotation_id']!==(int)$b['accepted_quotation_id'])throw new DomainException('This revision no longer matches the current accepted quotation.');
            }else{
                if($b['status']!=='quotation_pending'||$b['accepted_quotation_id']!==null||$b['reservation_confirmed_at']!==null)throw new DomainException('This request already has a confirmed reservation or is no longer awaiting quotation acceptance.');
            }
            $now=(string)$this->p->query('SELECT NOW()')->fetchColumn();
            if($quote['status']!=='offered')throw new DomainException('Only an active offered quotation version can be accepted.');
            if($quote['expires_at']<=$now)throw new DomainException('This quotation has expired. Ask the worker for a new offer.');
            $q=$this->p->prepare('SELECT * FROM booking_quotation_services WHERE quotation_id=? ORDER BY service_id FOR UPDATE');$q->execute([$qid]);$services=$q->fetchAll();
            if(!$services){
                $q=$this->p->prepare('SELECT * FROM booking_requested_services WHERE booking_id=? ORDER BY service_id FOR UPDATE');$q->execute([$bid]);$services=$q->fetchAll();
            }
            $ids=array_map('intval',array_column($services,'service_id'));
            if(!$ids)throw new DomainException('Requested services not found.');
            $servicesById=[];
            foreach($services as $service)$servicesById[(int)$service['service_id']]=$service;
            $categoryStmt=$this->p->prepare('SELECT category_id FROM service_catalog WHERE id=? AND is_active=1');
            $categoryIds=[];
            foreach($ids as $sid){$categoryStmt->execute([$sid]);$categoryId=$categoryStmt->fetchColumn();if($categoryId===false)throw new DomainException('Selected service is unavailable.');$categoryIds[]=(int)$categoryId;}
            $scopeReview=$this->screenDescriptionForCategories($categoryIds,(string)($b['notes']??''));
            foreach($services as $service){
                if(trim((string)($service['scope_note']??''))!==''){
                    $categoryStmt->execute([(int)$service['service_id']]);$categoryId=(int)$categoryStmt->fetchColumn();
                    $scopeReview=self::mergeScopeScreens($scopeReview,$this->screenDescriptionForCategories([$categoryId],(string)$service['scope_note']));
                }
            }
            $approvedQuantityCeilings=[];
            if($quote['supersedes_quotation_id']!==null){
                $priorQuantities=$this->p->prepare('SELECT service_id,quantity FROM booking_quotation_services WHERE quotation_id=?');
                $priorQuantities->execute([(int)$quote['supersedes_quotation_id']]);
                foreach($priorQuantities->fetchAll() as $priorRow)$approvedQuantityCeilings[(int)$priorRow['service_id']]=$priorRow['quantity'];
            }
            $this->eligible((int)$b['worker_id'],$ids,(string)$quote['proposed_scheduled_at']);
            if($quote['proposed_address']!==null){
                if(!in_array((string)$quote['proposed_barangay'],customerProfileBarangays(),true)||!isWithinBacolodBoundary($quote['proposed_lat'],$quote['proposed_lng']))throw new DomainException('Proposed service address is outside supported Bacolod coverage.');
            }
            $q=$this->p->prepare('SELECT * FROM booking_quotation_items WHERE quotation_id=? ORDER BY id FOR UPDATE');$q->execute([$qid]);$items=$q->fetchAll();
            $rangeStmt=$this->p->prepare('SELECT reference_price_lower,reference_price_upper FROM service_catalog WHERE id=?');
            $laborFound=[];
            foreach($items as $item){
                $sid=(int)$item['service_id'];
                if(!in_array($sid,$ids,true))throw new DomainException('Quotation contains an unrequested service.');
                if($item['item_type']==='labor'){
                    $laborFound[$sid]=($laborFound[$sid]??0)+1;
                    if($item['pricing_method']===null)throw new DomainException('This older offer needs a new quotation under the validated Service Price Range.');
                    if($item['pricing_method']!==null){
                        $service=$servicesById[$sid]??null;
                        if(!$service)throw new DomainException('Quotation is missing its service scope snapshot.');
                        $rangeStmt->execute([$sid]);$range=$rangeStmt->fetch();if(!$range)throw new DomainException('Service Price Range is unavailable.');
                        $service=array_merge($service,$range);
                        $service['quantity_ceiling']=$approvedQuantityCeilings[$sid]??null;
                        $this->laborLine($service,(string)($service['requested_quantity']??$service['quantity']),(string)$service['quantity'],['method'=>(string)$item['pricing_method'],'amount'=>(string)$item['unit_amount'],'scope_note'=>(string)($service['scope_note']??'')]);
                        $method=(string)$item['pricing_method'];
                        if(!in_array($method,['unit_based','fixed'],true))throw new DomainException('Invalid labor pricing method.');
                        $unit=(string)$service['quantity_unit'];
                        if(strcasecmp(trim($unit),'Job')===0&&$method!=='fixed')throw new DomainException('Job services must use Fixed Price.');
                        if($method==='fixed'){
                            if((float)$item['quantity']!==1.0||trim((string)($service['scope_note']??''))==='')throw new DomainException('Fixed-price labor requires a defined scope and must be charged once.');
                            if((string)$item['unit_label']!=='Fixed labor')throw new DomainException('Fixed-price labor must not use a catalog quantity rate.');
                        }elseif((float)$item['quantity']!==(float)$service['quantity']||(string)$item['unit_label']!==$unit){
                            throw new DomainException('Unit-based labor must use the confirmed quantity and catalog unit.');
                        }
                    }
                }elseif($item['pricing_method']!==null){
                    throw new DomainException('Material lines cannot declare a labor pricing method.');
                }else{
                    self::materialName((string)$item['description']);
                }
                if(($item['supplied_by']??'worker')==='customer'&&(string)$item['unit_amount']!=='0.00')throw new DomainException('Customer-supplied materials cannot be charged.');
            }
            if(count($laborFound)!==count($ids))throw new DomainException('Quotation does not cover every requested service.');
            foreach($ids as $sid)if(($laborFound[$sid]??0)!==1)throw new DomainException('Quotation must include exactly one labor charge per requested service.');
            $sumStmt=$this->p->prepare('SELECT COALESCE(SUM(line_amount),0) FROM booking_quotation_items WHERE quotation_id=?');$sumStmt->execute([$qid]);
            $sum=self::decimal((string)$sumStmt->fetchColumn(),16,2,false);
            if($sum!==(string)$quote['total_amount'])throw new DomainException('Quotation total does not match itemized amounts.');
            $days=BookingWorkDays::rows($this->p,$bid,$qid);
            if ($days) {
                if ($isOnSiteVariation || ($isRevision && array_filter(array_column(BookingWorkDays::rows($this->p,$bid,(int)$b['accepted_quotation_id']),'completed_at'))))
                    throw new DomainException('The project has already started.');
                $this->checkWorkDays((int)$b['worker_id'],$ids,$days,$bid,true);
            }
            $bufferMinutes=BookingPricing::travelBufferMinutes($b);
            $valid=(new AppointmentValidator($this->p))->validateAppointment((int)$b['worker_id'],(string)$quote['proposed_scheduled_at'],[
                'context'=>'acceptance',
                'duration_minutes'=>(int)$quote['estimated_duration_minutes'],
                'travel_buffer_minutes'=>$bufferMinutes,
                'exclude_booking_id'=>$bid,
                'for_update'=>true,
                'lock_active'=>true,
                'allow_in_progress_variation'=>$isOnSiteVariation,
            ]);
            if(!$valid['valid'])throw new DomainException($valid['reason']);
            if($isRevision){
                $oldQid=(int)$b['accepted_quotation_id'];
                $supQ=$this->p->prepare("UPDATE booking_quotations SET status='superseded' WHERE id=? AND booking_id=? AND status='accepted'");
                $supQ->execute([$oldQid,$bid]);
                if($supQ->rowCount()!==1)throw new DomainException('Prior accepted quotation changed; refresh and retry.');
            }
            $updQ=$this->p->prepare("UPDATE booking_quotations SET status='accepted',accepted_at=?,accepted_by=?,decided_at=COALESCE(decided_at,?) WHERE id=? AND booking_id=? AND status='offered'");
            $updQ->execute([$now,$uid,$now,$qid,$bid]);
            if($updQ->rowCount()!==1)throw new DomainException('Quotation status changed; refresh and retry.');
            if($isOnSiteVariation){
                $upReq=$this->p->prepare("INSERT INTO booking_requested_services(booking_id,service_id,service_name_snapshot,quantity,quantity_unit,progress_status) VALUES (?,?,?,?,?,'in_progress') ON DUPLICATE KEY UPDATE quantity=VALUES(quantity),service_name_snapshot=VALUES(service_name_snapshot),quantity_unit=VALUES(quantity_unit),progress_status=IF(progress_status='staged','in_progress',progress_status)");
                foreach($services as $s)$upReq->execute([$bid,(int)$s['service_id'],$s['service_name_snapshot'],$s['quantity'],$s['quantity_unit']]);
                $updB=$this->p->prepare("UPDATE bookings SET accepted_quotation_id=?,travel_buffer_minutes=? WHERE id=? AND status='in_progress' AND accepted_quotation_id=?");
                $updB->execute([$qid,$bufferMinutes,$bid,(int)$b['accepted_quotation_id']]);
            }elseif($isRevision){
                $this->p->prepare("UPDATE booking_requested_services SET progress_status='cancelled' WHERE booking_id=? AND progress_status='requested'")->execute([$bid]);
                $upReq=$this->p->prepare("INSERT INTO booking_requested_services(booking_id,service_id,service_name_snapshot,quantity,quantity_unit,progress_status) VALUES (?,?,?,?,?,'requested') ON DUPLICATE KEY UPDATE quantity=VALUES(quantity),service_name_snapshot=VALUES(service_name_snapshot),quantity_unit=VALUES(quantity_unit),progress_status='requested'");
                foreach($services as $s)$upReq->execute([$bid,(int)$s['service_id'],$s['service_name_snapshot'],$s['quantity'],$s['quantity_unit']]);
                if($quote['proposed_address']!==null){
                    $updB=$this->p->prepare("UPDATE bookings SET status='accepted',scheduled_at=?,accepted_quotation_id=?,reservation_confirmed_at=?,travel_buffer_minutes=?,address=?,service_barangay=?,service_street=?,service_house_or_landmark=?,lat=?,lng=? WHERE id=? AND status='accepted' AND accepted_quotation_id=?");
                    $updB->execute([$quote['proposed_scheduled_at'],$qid,$now,$bufferMinutes,$quote['proposed_address'],$quote['proposed_barangay'],$quote['proposed_street'],$quote['proposed_house_or_landmark'],$quote['proposed_lat'],$quote['proposed_lng'],$bid,(int)$b['accepted_quotation_id']]);
                }else{
                    $updB=$this->p->prepare("UPDATE bookings SET status='accepted',scheduled_at=?,accepted_quotation_id=?,reservation_confirmed_at=?,travel_buffer_minutes=? WHERE id=? AND status='accepted' AND accepted_quotation_id=?");
                    $updB->execute([$quote['proposed_scheduled_at'],$qid,$now,$bufferMinutes,$bid,(int)$b['accepted_quotation_id']]);
                }
            }else{
                $updB=$this->p->prepare("UPDATE bookings SET status='accepted',scheduled_at=?,accepted_quotation_id=?,reservation_confirmed_at=?,travel_buffer_minutes=? WHERE id=? AND status='quotation_pending' AND accepted_quotation_id IS NULL");
                $updB->execute([$quote['proposed_scheduled_at'],$qid,$now,$bufferMinutes,$bid]);
            }
            if($updB->rowCount()!==1)throw new DomainException('Booking status changed; refresh and retry.');
            $note=$isRevision
                ?'Revision version '.$quote['version'].' accepted (PHP '.BookingPricing::formatQuoteAmount($quote['total_amount']).'); appointment updated to '.$quote['proposed_scheduled_at'].($quote['proposed_address']!==null&&!$isOnSiteVariation?' and address updated to '.$quote['proposed_address']:'').'.'
                :'Version '.$quote['version'].' accepted (PHP '.BookingPricing::formatQuoteAmount($quote['total_amount']).'); appointment reserved for '.$quote['proposed_scheduled_at'].'.';
            ScopeReviewService::flagAmbiguousBooking($this->p,$bid,$scopeReview,$uid,'customer');
            $this->event($b,$uid,'customer',$isOnSiteVariation?'On-site variation accepted':($isRevision?'Revised quotation accepted':'Quotation accepted'),$note,(int)$b['worker_id'],"quotation:$qid:accepted",(string)$b['status']==='in_progress'?'in_progress':'accepted');
            if($isRevision&&!$isOnSiteVariation){
                (new SpecificQuoteTravelService($this->p))->invalidateActiveReadiness($bid,$uid,'customer','Accepted quotation revision updated the agreed scope, schedule, or address.');
            }
            foreach (array_slice($days,1) as $day) {
                $this->handleConflictingPending($bid,(int)$b['worker_id'],$day['scheduled_at'],(int)$day['duration_minutes'],$bufferMinutes);
            }
            $this->handleConflictingPending($bid,(int)$b['worker_id'],(string)$quote['proposed_scheduled_at'],(int)$quote['estimated_duration_minutes'],$bufferMinutes);
        });
    }
    private function assertOnSiteVariationAllowed(int $bid):void {
        if(!SpecificQuoteTravelService::completionSchemaReady($this->p))throw new DomainException('On-site variation requires active in-progress work.');
        $aq=$this->p->prepare('SELECT id,safety_verified_at,work_started_at,completion_status FROM booking_travel_authorizations WHERE booking_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE');
        $aq->execute([$bid]);$auth=$aq->fetch(PDO::FETCH_ASSOC);
        if(!$auth||empty($auth['safety_verified_at'])||empty($auth['work_started_at']))throw new DomainException('On-site variation requires verified work-start evidence.');
        if(($auth['completion_status']??'none')!=='none')throw new DomainException('On-site variations are closed once completion is submitted or disputed.');
        $hasSettled=(int)$this->p->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_settlements'")->fetchColumn()===1
            &&(int)$this->p->query("SELECT COUNT(*) FROM booking_settlements WHERE booking_id={$bid} AND status IN ('approved','admin_resolved')")->fetchColumn()>0;
        if($hasSettled)throw new DomainException('Variations are closed once a settlement is finalized.');
    }
    private static function moneyCents(string $amount): int {
        $amount=self::decimal($amount,16,2,false);
        [$whole,$fraction]=array_pad(explode('.',$amount,2),2,'00');
        return ((int)$whole*100)+(int)$fraction;
    }
    private static function signedMoneyDifference(string $new,string $original): string {
        $difference=self::moneyCents($new)-self::moneyCents($original);
        return ($difference>0?'+':($difference<0?'-':'' )).number_format(abs($difference)/100,2,'.','');
    }
    private function handleConflictingPending(int $confirmedBid,int $workerId,string $scheduledAt,int $durationMinutes,int $confirmedBuffer):void {
        $start=strtotime($scheduledAt);
        if($start===false)return;
        $end=$start+($durationMinutes*60);
        // Close conflicting legacy pending requests as unavailable_conflict
        if(AppointmentValidator::multipleOffersEnabled($this->p)){
            $q=$this->p->prepare("SELECT id,customer_id,worker_id,scheduled_at,estimated_duration_hours,travel_buffer_minutes,status,created_at,pending_expires_at,cancellation_policy_version FROM bookings WHERE status='pending' AND booking_model='legacy_hourly' AND id<>? AND worker_id=? ORDER BY id FOR UPDATE");
            $q->execute([$confirmedBid,$workerId]);
            foreach($q->fetchAll() as $offer){
                if(AppointmentValidator::isPendingRequestExpired($offer))continue;
                $oStart=strtotime((string)$offer['scheduled_at']);if($oStart===false)continue;
                $oEnd=$oStart+(BookingPricing::reservationMinutes($offer)*60);
                $buf=max($confirmedBuffer,BookingPricing::travelBufferMinutes($offer))*60;
                if(!($start<$oEnd+$buf&&$oStart<$end+$buf))continue;
                $oid=(int)$offer['id'];
                $this->p->prepare("UPDATE bookings SET status='unavailable_conflict',updated_at=NOW() WHERE id=? AND status='pending'")->execute([$oid]);
                $this->p->prepare('INSERT INTO booking_status_history(booking_id,from_status,to_status,changed_by,actor_role,reason) VALUES (?,?,?,?,?,?)')->execute([$oid,'pending','unavailable_conflict',null,'system','Automatically closed because a confirmed appointment conflicts.']);
                $this->p->prepare("INSERT INTO notifications(user_id,title,message,type,dedupe_key) VALUES (?,?,?,'booking',?) ON DUPLICATE KEY UPDATE id=id")->execute([(int)$offer['customer_id'],'Request unavailable','The worker is no longer available at this time. Choose another worker or time.',"booking:$oid:offer_conflict:customer"]);
                $this->p->prepare("INSERT INTO notifications(user_id,title,message,type,dedupe_key) VALUES (?,?,?,'booking',?) ON DUPLICATE KEY UPDATE id=id")->execute([$workerId,'Request unavailable','This request conflicts with another confirmed appointment on your schedule.',"booking:$oid:offer_conflict:worker"]);
            }
        }
        // Notify conflicting quotation_pending requests without cancelling them so revised offers remain possible
        $q=$this->p->prepare("SELECT b.id,b.customer_id,b.scheduled_at,b.travel_buffer_minutes,q.id AS qid,q.proposed_scheduled_at,q.estimated_duration_minutes FROM bookings b LEFT JOIN booking_quotations q ON q.booking_id=b.id AND q.status='offered' WHERE b.status='quotation_pending' AND b.booking_model='specific_quote' AND b.id<>? AND b.worker_id=? ORDER BY b.id FOR UPDATE");
        $q->execute([$confirmedBid,$workerId]);
        foreach($q->fetchAll() as $pending){
            $pendingDays=BookingWorkDays::rows($this->p,(int)$pending['id'],$pending['qid']===null?null:(int)$pending['qid']);
            foreach ($pendingDays ?: [$pending] as $visit) {
                $pAt=(string)($visit['proposed_scheduled_at']??$visit['scheduled_at']);
                $pStart=strtotime($pAt);if($pStart===false)continue;
                $pDur=(int)($visit['duration_minutes']??$pending['estimated_duration_minutes']??120);
                $pEnd=$pStart+($pDur*60);
                $buf=max($confirmedBuffer,BookingPricing::travelBufferMinutes($pending))*60;
                if(!($start<$pEnd+$buf&&$pStart<$end+$buf))continue;
                $pid=(int)$pending['id'];
                $this->p->prepare("INSERT INTO notifications(user_id,title,message,type,dedupe_key) VALUES (?,?,?,'booking',?) ON DUPLICATE KEY UPDATE id=id")->execute([(int)$pending['customer_id'],'Schedule conflict notice','Request #'.$pid.': Another appointment was reserved near '.$pAt.'. You may request a revised offer for another time.',"booking:$pid:reserved_conflict:$confirmedBid:customer"]);
                $this->p->prepare("INSERT INTO notifications(user_id,title,message,type,dedupe_key) VALUES (?,?,?,'booking',?) ON DUPLICATE KEY UPDATE id=id")->execute([$workerId,'Schedule conflict notice','Request #'.$pid.': Another appointment was reserved near '.$pAt.'. Prepare a revised quotation for another time if needed.',"booking:$pid:reserved_conflict:$confirmedBid:worker"]);
                break;
            }
        }
    }
    public function respond(int $bid,int $qid,string $action,string $reason):void {
        $this->atomic(function()use($bid,$qid,$action,$reason){
            $this->lockSchedulingRow();
            $role=($action==='reject')?'customer':'worker';$u=$this->actor($role);$b=$this->booking($bid,$role,(int)$u['id']);
            if(!in_array($b['status'],['quotation_pending','accepted','in_progress'],true))throw new DomainException('Request is no longer awaiting quotations.');
            $reason=self::text($reason,1000);
            if($action==='decline'){
                if($b['status']!=='quotation_pending')throw new DomainException('Confirmed bookings cannot be declined here.');
                if(AppointmentValidator::isPendingSlaExpired($b))throw new DomainException('The response window for this request has expired.',409);
                $q=$this->p->prepare("SELECT * FROM booking_quotations WHERE booking_id=? AND status='offered' ORDER BY version FOR UPDATE");$q->execute([$bid]);foreach($q->fetchAll() as $quote)$this->transitionLocked($b,$quote,$quote['expires_at']<=date('Y-m-d H:i:s')?'expired':'withdrawn',(int)$u['id'],$role,$reason);
                $this->p->prepare("UPDATE bookings SET status='declined' WHERE id=? AND status='quotation_pending'")->execute([$bid]);$this->event($b,(int)$u['id'],$role,'Specific-service request declined',$reason,(int)$b['customer_id'],"quote-request:$bid:declined",'declined');return;
            }
            if(!in_array($action,['reject','withdraw'],true))throw new DomainException('Acceptance and arbitrary status changes are unavailable in Phase 3B.');
            $q=$this->p->prepare('SELECT * FROM booking_quotations WHERE id=? AND booking_id=? FOR UPDATE');$q->execute([$qid,$bid]);$quote=$q->fetch();if(!$quote)throw new DomainException('Quotation not found.');
            if($b['status']==='in_progress'){
                if($quote['supersedes_quotation_id']===null||(int)$quote['supersedes_quotation_id']!==(int)$b['accepted_quotation_id'])throw new DomainException('Only the pending on-site variation can be rejected or withdrawn.');
                $this->assertOnSiteVariationAllowed($bid);
            }
            if($b['status']==='accepted'&&$quote['supersedes_quotation_id']===null)throw new DomainException('Only pending revision offers can be rejected or withdrawn after confirmation.');
            $to=$quote['expires_at']<=date('Y-m-d H:i:s')?'expired':($action==='reject'?'rejected':'withdrawn');$this->transitionLocked($b,$quote,$to,(int)$u['id'],$role,$reason);
        });
    }
    public function view(int $bid,bool $allowReadOnly=false):array {
        $role=$_SESSION['user_role']??'';if(!in_array($role,['customer','worker','admin'],true))throw new DomainException('Unauthorized',403);$u=$this->actor($role);
        if(!self::enabled($this->p)){
            if(!$allowReadOnly||!self::readOnlyBookingAccessible($this->p,$bid,$role,(int)$u['id']))throw new DomainException('Quotation requests are staged for isolated tests only.',403);
        }
        $b=$this->booking($bid,$role,(int)$u['id'],false);
        $b['scheduling_preference']=null;
        if(AppointmentValidator::schedulingPreferencesEnabled($this->p)){
            $q=$this->p->prepare('SELECT * FROM booking_scheduling_preferences WHERE booking_id=?');$q->execute([$bid]);$b['scheduling_preference']=$q->fetch()?:null;
        }
        if($b['accepted_quotation_id']!==null){
            $q=$this->p->prepare('SELECT * FROM booking_quotation_services WHERE quotation_id=? ORDER BY service_id');$q->execute([(int)$b['accepted_quotation_id']]);$b['services']=$q->fetchAll();
        }
        if(empty($b['services'])){
            $q=$this->p->prepare("SELECT * FROM booking_requested_services WHERE booking_id=? AND progress_status NOT IN ('staged','cancelled') ORDER BY service_id");$q->execute([$bid]);$b['services']=$q->fetchAll();
        }
        $q=$this->p->prepare('SELECT id FROM worker_profiles WHERE user_id=?');$q->execute([$b['worker_id']]);$profile=(int)$q->fetchColumn();$manager=new WorkerSpecificServiceManagement($this->p);
        foreach($b['services'] as &$requested)$requested['eligibility']=$manager->eligibility($profile,(int)$requested['service_id'],true,substr($b['scheduled_at'],0,10));unset($requested);
        $q=$this->p->prepare('SELECT * FROM booking_quotations WHERE booking_id=? ORDER BY version DESC');$q->execute([$bid]);$b['quotes']=$q->fetchAll();
        $quoteById=[];
        $quoteIds=array_map(static fn(array $quote):int=>(int)$quote['id'],$b['quotes']);
        $quoteServicesById=[];$quoteItemsById=[];$quoteTotalsById=[];
        if($quoteIds){
            $quoteIdPlaceholders=implode(',',array_fill(0,count($quoteIds),'?'));
            $qs=$this->p->prepare("SELECT * FROM booking_quotation_services WHERE quotation_id IN ({$quoteIdPlaceholders}) ORDER BY quotation_id,service_id");
            $qs->execute($quoteIds);
            foreach($qs->fetchAll(PDO::FETCH_ASSOC) as $service)$quoteServicesById[(int)$service['quotation_id']][]=$service;
            $qi=$this->p->prepare("SELECT * FROM booking_quotation_items WHERE quotation_id IN ({$quoteIdPlaceholders}) ORDER BY quotation_id,item_type,id");
            $qi->execute($quoteIds);
            foreach($qi->fetchAll(PDO::FETCH_ASSOC) as $item)$quoteItemsById[(int)$item['quotation_id']][]=$item;
            $totals=$this->p->prepare("SELECT quotation_id,item_type,COALESCE(SUM(line_amount),0) AS subtotal FROM booking_quotation_items WHERE quotation_id IN ({$quoteIdPlaceholders}) GROUP BY quotation_id,item_type");
            $totals->execute($quoteIds);
            foreach($totals->fetchAll(PDO::FETCH_ASSOC) as $subtotal)$quoteTotalsById[(int)$subtotal['quotation_id']][]=$subtotal;
        }
        foreach($b['quotes'] as &$quote){
            $quoteId=(int)$quote['id'];
            $quote['effective_status']=$quote['status']==='offered'&&$quote['expires_at']<=date('Y-m-d H:i:s')?'expired':$quote['status'];
            $quote['services']=$quoteServicesById[$quoteId]??[];
            $quote['items']=$quoteItemsById[$quoteId]??[];
            $quote['labor_subtotal']='0.00';$quote['materials_subtotal']='0.00';
            foreach($quoteTotalsById[$quoteId]??[] as $subtotal){
                if($subtotal['item_type']==='labor')$quote['labor_subtotal']=(string)$subtotal['subtotal'];
                if($subtotal['item_type']==='material')$quote['materials_subtotal']=(string)$subtotal['subtotal'];
            }
            $quoteById[$quoteId]=$quote;
        }unset($quote);
        foreach($b['quotes'] as &$quote){
            $baseId=(int)($quote['supersedes_quotation_id']??0);
            if($baseId>0&&isset($quoteById[$baseId])){
                $original=$quoteById[$baseId];
                $originalItems=[];
                foreach($original['items'] as $item)$originalItems[$item['item_type']."\0".(int)$item['service_id']."\0".strtolower(trim((string)$item['description']))]=$item;
                $revisedItems=[];
                foreach($quote['items'] as $item)$revisedItems[$item['item_type']."\0".(int)$item['service_id']."\0".strtolower(trim((string)$item['description']))]=$item;
                $itemAdjustments=[];
                foreach(array_unique(array_merge(array_keys($originalItems),array_keys($revisedItems))) as $key){
                    $before=$originalItems[$key]??null;$after=$revisedItems[$key]??null;
                    $beforeAmount=(string)($before['line_amount']??'0.00');$afterAmount=(string)($after['line_amount']??'0.00');
                    if(self::moneyCents($beforeAmount)===self::moneyCents($afterAmount))continue;
                    $itemAdjustments[]=[
                        'item_type'=>(string)($after['item_type']??$before['item_type']),
                        'description'=>(string)($after['description']??$before['description']),
                        'original_amount'=>$beforeAmount,
                        'revised_amount'=>$afterAmount,
                        'delta'=>self::signedMoneyDifference($afterAmount,$beforeAmount),
                    ];
                }
                $quote['revision_comparison']=[
                    'original_reference'=>'#'.$baseId.' v'.(int)$original['version'],
                    'original_total_amount'=>(string)$original['total_amount'],
                    'labor_delta'=>self::signedMoneyDifference((string)$quote['labor_subtotal'],(string)$original['labor_subtotal']),
                    'materials_delta'=>self::signedMoneyDifference((string)$quote['materials_subtotal'],(string)$original['materials_subtotal']),
                    'net_adjustment'=>self::signedMoneyDifference((string)$quote['total_amount'],(string)$original['total_amount']),
                    'revised_total'=>(string)$quote['total_amount'],
                    'item_adjustments'=>$itemAdjustments,
                ];
            }
        }unset($quote);return $b;
    }
}
