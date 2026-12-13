<?php
require_once __DIR__.'/WorkerSpecificServiceManagement.php';
require_once __DIR__.'/WorkerRecommendationRanker.php';
require_once __DIR__.'/AppointmentValidator.php';
class SpecificServiceDiscovery {
    public static function ids($raw): array {
        if(!is_string($raw)||!preg_match('/^[1-9][0-9]*(,[1-9][0-9]*)*$/D',$raw))throw new DomainException('Select at least one valid specific service.');
        $ids=array_map('intval',explode(',',$raw));if(count($ids)>25||count($ids)!==count(array_unique($ids)))throw new DomainException('Select each specific service only once.');return $ids;
    }
    public static function search(PDO $pdo,array $input,float $lat,float $lng): array {
        if(!isWithinBacolodBoundary($lat,$lng))throw new DomainException('Choose a service location inside Bacolod City.');
        $ids=self::ids($input['services']??null);$manager=new WorkerSpecificServiceManagement($pdo);
        if(!$manager->ready())throw new DomainException('Specific-service discovery is awaiting its database upgrade.');
        $date=$input['date']??'';$slot=$input['slot']??'';$sort=$input['sort']??'recommended';
        $mode=$input['scheduling_mode']??'specific';$period=$input['preferred_period']??'anytime';
        $days=BookingWorkDays::parse($input['work_days']??null);
        if ($mode==='multi_day') {
            if (!$days) throw new DomainException('Choose at least two workdays.');
            $date=substr($days[0]['scheduled_at'],0,10);
            $slot=substr($days[0]['scheduled_at'],11,5);
            $mode='specific';
        } elseif ($days) {
            throw new DomainException('Select a multi-day project to use multiple workdays.');
        }
        if(!is_string($mode)||!in_array($mode,['specific','preferred_period','next_available','urgent'],true)
            ||!is_string($period)||!in_array($period,['morning','afternoon','anytime','evening'],true))throw new DomainException('Choose a supported scheduling preference.');
        if(!is_string($date)||!is_string($slot)||!in_array($sort,['recommended','rating','distance'],true))throw new DomainException('Choose valid discovery filters. Price sorting is not available for combined services.');
        if(($date!==''&&(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)||date('Y-m-d',strtotime($date))!==$date||$date<date('Y-m-d')))||($slot!==''&&($date===''||!in_array($slot,AppointmentValidator::STANDARD_SLOTS,true)))
            ||($mode==='preferred_period'&&$date==='')||(in_array($mode,['next_available','urgent'],true)&&($date!==''||$slot!=='')))throw new DomainException('Choose a valid appointment date and standard start time.');
        $workerFilterId = null;
        if (isset($input['worker_id']) && $input['worker_id'] !== '') {
            if (!is_scalar($input['worker_id'])) throw new DomainException('Choose a valid worker filter.');
            $parsedWorker = filter_var((string)$input['worker_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($parsedWorker === false) throw new DomainException('Choose a valid worker filter.');
            $workerFilterId = (int)$parsedWorker;
        }
        $duration=BookingPricing::estimatedDuration($input['duration_hours']??2);
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $q=$pdo->prepare("SELECT s.* FROM service_catalog s JOIN categories c ON c.id=s.category_id WHERE s.id IN ($marks) AND s.is_active=1 AND s.available_for_new_bookings=1 AND c.is_active=1");$q->execute($ids);$services=$q->fetchAll();
        if(count($services)!==count($ids))throw new DomainException('One or more selected services are unavailable.');
        foreach($services as $s)if(WorkerSpecificServiceManagement::isServiceRestrictedForRollout($pdo,$s))throw new DomainException('Selected regulated services await external legal validation.');
        // SQL limits runtime evaluation to workers approved and activated for ALL selections.
        $workerFilterSql = $workerFilterId !== null ? ' AND u.id=?' : '';
        $queryParams = array_merge($ids, $workerFilterId !== null ? [$workerFilterId] : [], [count($ids)]);
        $q=$pdo->prepare("SELECT wp.id AS profile_id,u.id,u.name,u.avatar,wp.service_lat,wp.service_lng,wp.is_available,wp.accepts_advance_booking,
            EXISTS(SELECT 1 FROM bookings b WHERE b.worker_id=u.id AND b.status IN ('arrived','in_progress')) AS busy
            FROM worker_profiles wp JOIN users u ON u.id=wp.user_id
            JOIN worker_specific_services ws ON ws.worker_id=wp.id
            JOIN service_catalog price_svc ON price_svc.id=ws.service_id
                AND price_svc.is_active=1 AND price_svc.available_for_new_bookings=1
                AND ws.starting_price IS NOT NULL AND ws.starting_price>0
                AND ws.starting_price_unit=price_svc.reference_price_unit
            WHERE ws.service_id IN ($marks) AND ws.approval_status='approved' AND ws.is_active=1
            AND u.role='worker' AND u.is_active=1 AND u.is_verified=1 AND u.email_verified_at IS NOT NULL{$workerFilterSql}
            GROUP BY wp.id HAVING COUNT(DISTINCT ws.service_id)=?");$q->execute($queryParams);$candidates=$q->fetchAll();
        $validator=new AppointmentValidator($pdo);$out=[];
        if($date!==''&&$mode==='specific')$validator=$validator->forSlotPreview(array_fill_keys(array_map('intval',array_column($candidates,'id')),null),$days ? array_map(static fn($day)=>substr($day['scheduled_at'],0,10),$days) : [$date]);
        foreach($candidates as $w){
            if(!isWithinBacolodBoundary($w['service_lat'],$w['service_lng'])||!AppointmentValidator::isBookableByAvailability((bool)$w['is_available'],$w['accepts_advance_booking']===null?null:(bool)$w['accepts_advance_booking']))continue;
            foreach($ids as $sid)if(!$manager->eligibility((int)$w['profile_id'],$sid,true,$date?:null)['eligible'])continue 2;
            $scheduleStatus='Check appointment times';$suggestedAt=null;$scoreDate=$date;
            if ($days) {
                foreach ($days as $day) {
                    $visitDate=substr($day['scheduled_at'],0,10);
                    if (!$validator->validateAppointment((int)$w['id'],$day['scheduled_at'],[
                        'for_slot_view'=>true,'duration_minutes'=>$day['duration_minutes'],'lat'=>$lat,'lng'=>$lng
                    ])['valid']) continue 2;
                    if ($visitDate!==$date) foreach ($ids as $sid) {
                        if (!$manager->eligibility((int)$w['profile_id'],$sid,true,$visitDate)['eligible']) continue 3;
                    }
                }
                $scheduleStatus='Available for all '.count($days).' workdays';
                $suggestedAt=$days[0]['scheduled_at'];
            }elseif($mode==='specific'&&$date!==''&&$slot!==''){
                if(!$validator->validateAppointment((int)$w['id'],$date.' '.$slot.':00',['for_slot_view'=>true,'estimated_duration_hours'=>$duration,'lat'=>$lat,'lng'=>$lng])['valid'])continue;
                $scheduleStatus='Preferred time feasible';$suggestedAt=$date.' '.$slot.':00';
            }elseif($mode==='preferred_period'||in_array($mode,['next_available','urgent'],true)){
                $suggestions=$validator->suggestAppointments((int)$w['id'],$duration*60,$mode,$mode==='preferred_period'?$date:null,$mode==='preferred_period'?$period:null);
                $choice=$suggestions['preferred'][0]??$suggestions['alternatives'][0]??null;
                if($choice===null)continue;
                $suggestedAt=$choice['scheduled_at'];$scoreDate=substr($suggestedAt,0,10);
                $scheduleStatus=in_array($mode,['next_available','urgent'],true)?($mode==='urgent'?'Available today':'Upcoming time feasible'):($suggestions['preferred']?'Preferred window feasible':'Alternative time available');
            }elseif($date!==''){
                $available=false;foreach(AppointmentValidator::STANDARD_SLOTS as $time){if($validator->validateAppointment((int)$w['id'],$date.' '.$time.':00',['for_slot_view'=>true,'estimated_duration_hours'=>$duration,'lat'=>$lat,'lng'=>$lng])['valid']){$available=true;break;}}
                if(!$available)continue;
            }
            if($suggestedAt!==null)foreach($ids as $sid)if(!$manager->eligibility((int)$w['profile_id'],$sid,true,substr($suggestedAt,0,10))['eligible'])continue 2;
            // Phase 5C: only published, non-hidden customer-to-worker reviews enter DSS rating.
            require_once __DIR__ . '/SpecificQuoteReviewService.php';
            $revFilter = SpecificQuoteReviewService::publishedWorkerReviewSql($pdo);
            $r=$pdo->prepare("SELECT COUNT(*) n,COALESCE(AVG(rating),0) average FROM reviews WHERE worker_id=? AND {$revFilter}");$r->execute([$w['id']]);$rating=$r->fetch();
            $distance=bacolodDistanceKm($lat,$lng,(float)$w['service_lat'],(float)$w['service_lng']);
            $score=WorkerRecommendationRanker::score((float)$rating['average'],(int)$rating['n'],$distance,(bool)$w['is_available'],(bool)$w['busy'],DSS_WEIGHT_RATING,DSS_WEIGHT_PROXIMITY,DSS_WEIGHT_AVAILABILITY,DSS_BAYESIAN_M,DSS_BAYESIAN_PRIOR,25.0,WorkerRecommendationRanker::isFutureAppointment($scoreDate));
            $q=$pdo->prepare("SELECT service_id,starting_price,starting_price_unit FROM worker_specific_services WHERE worker_id=? AND service_id IN ($marks)");$q->execute(array_merge([$w['profile_id']],$ids));
            $avatar = null;
            if (!empty($w['avatar'])) {
                $av = (string)$w['avatar'];
                $avatar = preg_match('~^https?://~i', $av) ? $av
                    : (str_starts_with($av, 'assets/uploads/avatars/') ? BASE_URL . '/' . $av : BASE_URL . '/assets/uploads/avatars/' . basename($av));
            }
            $out[]=['avatar'=>$avatar,'is_available'=>(bool)$w['is_available'],'accepts_advance_booking'=>(bool)$w['accepts_advance_booking'],'id'=>(int)$w['id'],'name'=>$w['name'],'service_lat'=>(float)$w['service_lat'],'service_lng'=>(float)$w['service_lng'],'avg_rating'=>$rating['n']?(float)$rating['average']:null,'review_count'=>(int)$rating['n'],'distance_km'=>$distance,'bayesian_rating'=>$score['bayesian_rating'],'score'=>$score['final_score'],'schedule_status'=>$scheduleStatus,'suggested_at'=>$suggestedAt,'starting_prices'=>$q->fetchAll()];
        }
        WorkerRecommendationRanker::sort($out,$sort);
        $cutoverActive = defined('SPECIFIC_QUOTE_CUTOVER_ENABLED') && SPECIFIC_QUOTE_CUTOVER_ENABLED === true && BookingPricing::specificQuoteEnabled($pdo);
        $requestsEnabled = BookingPricing::specificQuoteEnabled($pdo);
        $emptyMsg = $workerFilterId !== null
            ? 'The pre-selected worker does not qualify for every selected service or appointment filter. Clear the worker filter or adjust your selection.'
            : 'No worker currently qualifies for every selected service. Change your selections or appointment.';
        $msg = $out
            ? ($requestsEnabled
                ? 'Found ' . count($out) . ' eligible ' . (count($out) === 1 ? 'worker' : 'workers') . '. Choose a worker to request a fixed-price quotation.'
                : 'Specific-service recommendations only. Booking these selections will be available in a later rollout.')
            : $emptyMsg;
        return ['workers'=>$out,'count'=>count($out),'selected_services'=>$ids,'staged'=>!$cutoverActive,'booking_available'=>$cutoverActive,'message'=>$msg];
    }
}
