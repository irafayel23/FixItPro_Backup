<?php
declare(strict_types=1);
require_once __DIR__.'/../audit.php';
require_once __DIR__.'/BookingPricing.php';

/** Staged service applications only. Never writes category eligibility or bookings. */
class WorkerSpecificServiceManagement {
    private PDO $pdo;
    private ?bool $schemaReadyCache=null;
    public function __construct(PDO $pdo) { $this->pdo=$pdo; }
    public function ready(): bool {
        if($this->schemaReadyCache!==null)return $this->schemaReadyCache;
        $q=$this->pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND ((TABLE_NAME='worker_specific_services' AND COLUMN_NAME='is_active') OR (TABLE_NAME='worker_specific_service_credentials' AND COLUMN_NAME='credential_fingerprint') OR (TABLE_NAME='service_catalog' AND COLUMN_NAME='reference_researched_at') OR (TABLE_NAME='service_catalog' AND COLUMN_NAME='available_for_new_bookings'))");
        return $this->schemaReadyCache=(int)$q->fetchColumn()===4;
    }
    private function actor(int $id,string $role): array {
        if (!$this->ready()) throw new DomainException('Specific-service management is awaiting its database upgrade.');
        if ((int)($_SESSION['user_id']??0)!==$id || ($_SESSION['user_role']??'')!==$role) throw new DomainException('Unauthorized service request.');
        $q=$this->pdo->prepare('SELECT * FROM users WHERE id=? AND role=? AND is_active=1 FOR UPDATE');$q->execute([$id,$role]);$u=$q->fetch();
        if (!$u) throw new DomainException('An active authorized account is required.');
        return $u;
    }
    private function worker(int $uid): array {
        $q=$this->pdo->prepare('SELECT wp.*,u.is_verified,u.is_active AS account_active,u.email_verified_at FROM worker_profiles wp JOIN users u ON u.id=wp.user_id WHERE wp.user_id=? FOR UPDATE');$q->execute([$uid]);$w=$q->fetch();
        if (!$w || !$w['is_verified'] || !$w['account_active'] || !$w['email_verified_at']) throw new DomainException('Active account, verified email and approved identity are required.');
        return $w;
    }
    public static function price($value): string {
        if (!is_string($value) || !preg_match('/\A(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?\z/D',$value) || (float)$value<=0) throw new DomainException('Enter a positive price with at most two decimal places.');
        return number_format((float)$value,2,'.','');
    }
    private static function priceInReferenceRange(string $price,array $service): bool {
        return ($service['reference_status']??'')!=='pending_reference'
            && is_numeric($service['reference_price_lower']??null)
            && is_numeric($service['reference_price_upper']??null)
            && (float)$price>=(float)$service['reference_price_lower']
            && (float)$price<=(float)$service['reference_price_upper'];
    }
    private static function requireReferencePrice(string $price,array $service): void {
        if (($service['reference_status']??'')==='pending_reference' || !is_numeric($service['reference_price_lower']??null) || !is_numeric($service['reference_price_upper']??null))
            throw new DomainException('An administrator must set a reference price range before you can set a Starting Price.');
        if (!self::priceInReferenceRange($price,$service))
            throw new DomainException('Starting Price must be between ₱'.number_format((float)$service['reference_price_lower'],2).' and ₱'.number_format((float)$service['reference_price_upper'],2).' per '.$service['reference_price_unit'].'.');
    }
    public static function hasConfirmedStartingPrice(array $application,array $service): bool {
        return is_numeric($application['starting_price']??null)
            && (float)$application['starting_price']>0
            && is_string($application['starting_price_unit']??null)
            && $application['starting_price_unit']!==''
            && is_string($service['reference_price_unit']??null)
            && $service['reference_price_unit']!==''
            && $application['starting_price_unit']===$service['reference_price_unit'];
    }
    private static function text($value,int $max=2000): string {
        if (!is_string($value) || trim($value)==='' || mb_strlen(trim($value))>$max) throw new DomainException('Provide a meaningful value within the field length limit.');
        return trim($value);
    }
    public static function fingerprint(array $cert): string {
        $data=[];
        foreach(['worker_id','category_id','credential_type','regulatory_scope','cert_name','issuing_body','certificate_number','supervising_license_number','supervision_status','accredited_entity_name','environmental_clearance_status','issued_date','expiry_date','requires_expiry_date','verified_registry_url','file_path','status','reviewed_by','reviewed_at'] as $key) $data[$key]=$cert[$key]===null?null:(string)$cert[$key];
        return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
    }
    public static function isServiceRestrictedForRollout(PDO $pdo, array $service): bool {
        return ($service['qualification_class'] ?? '') === 'professional_authorization'
            && (string)($service['authorization_validation_status'] ?? '') !== 'validated';
    }
    public function assertSingleCategory(array $serviceIds): int {
        if (!$serviceIds) throw new DomainException('Select at least one service.');
        $placeholders=implode(',',array_fill(0,count($serviceIds),'?'));
        $q=$this->pdo->prepare("SELECT DISTINCT category_id FROM service_catalog WHERE id IN ($placeholders) ORDER BY category_id");
        $q->execute($serviceIds);
        $categoryIds=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
        if(count($categoryIds)>1)throw new DomainException('Apply for services in one category at a time. Each service will still be reviewed separately.');
        return $categoryIds[0]??0;
    }
    public static function regulatedCompetencyPolicy(array $service): ?array {
        $code = (string)($service['service_code'] ?? '');
        $plumbing = ['faucet_replacement', 'drain_unclogging', 'toilet_fixture_repair', 'minor_accessible_pipe_repair',
            'catalog_2026_plumbing_repair', 'catalog_2026_declogging', 'catalog_2026_leak_repair', 'catalog_2026_toilet_repair_installation'];
        $electrical = ['light_fixture_replacement', 'electrical_outlet_replacement', 'light_switch_replacement',
            'catalog_2026_electrical_repair', 'catalog_2026_wiring_installation', 'catalog_2026_outlets_switches', 'catalog_2026_lighting_installation'];
        $rac = ['catalog_2026_aircon_cleaning', 'catalog_2026_aircon_repair', 'catalog_2026_aircon_installation', 'catalog_2026_refrigerator_repair'];
        if (in_array($code, $plumbing, true)) {
            return ['trade' => 'plumbing', 'label' => 'Plumbing NC II (or verified higher Plumbing competency)'];
        }
        if (in_array($code, $electrical, true)) {
            return ['trade' => 'electrical', 'label' => 'Electrical Installation and Maintenance (EIM) NC II (or verified higher EIM competency)'];
        }
        if (in_array($code, $rac, true)) {
            return ['trade' => 'rac', 'label' => 'Refrigeration and Air Conditioning (RAC) NC II (or verified higher RAC competency)'];
        }
        return null;
    }
    // Use the same candidate list at upload time and when reopening an application.
    // Final approval still requires administrator review.
    public static function canAttachCredential(array $service, array $credential): bool {
        if ($credential['category_id'] !== null && (int)$credential['category_id'] !== (int)$service['category_id']) {
            return false;
        }
        $professional = $service['qualification_class'] === 'professional_authorization';
        if (!$professional && self::regulatedCompetencyPolicy($service) === null) return true;
        $type = $credential['credential_type'] ?? '';
        if ($professional && $type === 'prc_license') {
            return self::credentialMatchesServiceCompetency($service, $credential, 'professional_authorization');
        }
        return in_array($type, ['tesda_nc2', 'tesda_nc3'], true)
            && self::credentialMatchesServiceCompetency($service, $credential, 'technical_competency');
    }

    public static function credentialMatchesServiceCompetency(array $service, array $cert, string $role): bool {
        $policy = self::regulatedCompetencyPolicy($service);
        if ($policy === null) {
            return true;
        }
        $type = (string)($cert['credential_type'] ?? '');
        $text = trim((string)($cert['cert_name'] ?? '') . ' ' . (string)($cert['regulatory_scope'] ?? ''));
        $issuer = trim((string)($cert['issuing_body'] ?? ''));
        if ($role === 'professional_authorization') {
            if ($type !== 'prc_license') {
                return false; // Contractor licenses and unclassified docs are not individual professional authorization.
            }
            if ($policy['trade'] === 'plumbing') {
                return preg_match('/\b(electrical|electrician|eim)\b/i', $text) !== 1;
            }
            if ($policy['trade'] === 'electrical') {
                return preg_match('/\b(plumbing|plumber)\b/i', $text) !== 1;
            }
            return false;
        }
        if ($role === 'technical_competency') {
            if (!in_array($type, ['tesda_nc2', 'tesda_nc3'], true)) {
                return false;
            }
            if ($issuer === '' || preg_match('/\btesda\b|technical\s+education\s+and\s+skills\s+development\s+authority/i', $issuer) !== 1) {
                return false;
            }
            if (preg_match('/\bnc\s*(?:1|i)\b(?!i)/i', $text) === 1) {
                return false; // Plumbing NC I is not accepted; minimum is NC II.
            }
            if ($policy['trade'] === 'plumbing') {
                return preg_match('/\b(plumbing|plumber)\b/i', $text) === 1
                    && preg_match('/\b(electrical|electrician|eim)\b/i', $text) !== 1;
            }
            if ($policy['trade'] === 'electrical') {
                return preg_match('/\b(eim|electrical\s+installation(?:\s*(?:and|&)\s*maintenance)?|electrical)\b/i', $text) === 1
                    && preg_match('/\b(plumbing|plumber)\b/i', $text) !== 1;
            }
            return preg_match('/\b(rac|refrigeration|air[\s-]?conditioning|aircon)\b/i', $text) === 1;
        }
        return false;
    }
    private static function validCredential(array $c, ?string $targetDate=null): bool {
        $currentDate=date('Y-m-d');
        $effectiveEnd=$targetDate??$currentDate;
        return $c['status']==='approved' && $c['reviewed_by'] && $c['reviewed_at'] && $c['reviewed_at']<=date('Y-m-d H:i:s')
            && (!$c['issued_date'] || $c['issued_date']<=$currentDate)
            && ($c['expiry_date'] ? ($c['expiry_date']>=$currentDate && $c['expiry_date']>=$effectiveEnd) : !$c['requires_expiry_date']);
    }
    private function transaction(callable $fn): void {
        if ($this->pdo->inTransaction()) throw new RuntimeException('Service operations require their own transaction.');
        $this->pdo->beginTransaction();
        try { $fn();$this->pdo->commit(); } catch(Throwable $e) {if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
    public function submit(int $uid,int $sid,array $input): void {
        $this->transaction(function()use($uid,$sid,$input){
            $this->actor($uid,'worker');$w=$this->worker($uid);
            $q=$this->pdo->prepare('SELECT * FROM service_catalog WHERE id=? AND is_active=1 AND available_for_new_bookings=1 FOR UPDATE');$q->execute([$sid]);$s=$q->fetch();if(!$s)throw new DomainException('Service unavailable.');
            $price=self::price($input['starting_price']??null);$unit=self::text($input['starting_price_unit']??null,80);$summary=self::text($input['evidence_summary']??null);
            if($unit!==(string)$s['reference_price_unit'])throw new DomainException('Starting Price must use the current catalog unit: '.$s['reference_price_unit'].'.');
            self::requireReferencePrice($price,$s);
            $ids=$input['credentials']??[];if(!is_array($ids)||count($ids)<1||count($ids)>20)throw new DomainException('Select at least one supporting document.');
            $ids=array_values(array_unique(array_map(static function($id){if(!is_scalar($id)||!ctype_digit((string)$id)||(int)$id<1)throw new DomainException('Invalid credential.');return (int)$id;},$ids)));
            $q=$this->pdo->prepare('SELECT * FROM worker_specific_services WHERE worker_id=? AND service_id=? FOR UPDATE');$q->execute([$w['id'],$sid]);$before=$q->fetch();
            if($before && $before['approval_status']==='pending_review')throw new DomainException('This application is already awaiting review.');
            $selectedCerts = [];
            foreach($ids as $id){
                $q=$this->pdo->prepare("SELECT * FROM worker_certifications WHERE id=? AND worker_id=? AND status<>'archived' FOR UPDATE");
                $q->execute([$id,$w['id']]);
                $c=$q->fetch();
                if(!$c)throw new DomainException('Choose your own retained supporting documents.');
                if($c['category_id']!==null&&(int)$c['category_id']!==(int)$s['category_id'])throw new DomainException('The document category does not match this service.');
                $tradePolicy = self::regulatedCompetencyPolicy($s);
                if ($s['qualification_class'] === 'professional_authorization' || $tradePolicy !== null) {
                    $ct = (string)($c['credential_type'] ?? '');
                    if ($s['qualification_class'] !== 'professional_authorization') {
                        if (!in_array($ct, ['tesda_nc2', 'tesda_nc3'], true)) {
                            throw new DomainException('This service requires verified TESDA technical competency' . ($tradePolicy ? ': ' . $tradePolicy['label'] : '') . '.');
                        }
                        $role = 'technical_competency';
                    } elseif ($ct === 'prc_license') {
                        $role = 'professional_authorization';
                    } elseif (in_array($ct, ['tesda_nc2', 'tesda_nc3'], true)) {
                        $role = 'technical_competency';
                    } else {
                        throw new DomainException('Contractor licenses and unclassified documents do not satisfy individual technical competency or professional authorization.');
                    }
                    if (!self::credentialMatchesServiceCompetency($s, $c, $role)) {
                        throw new DomainException('Submitted credential does not match the required trade qualification' . ($tradePolicy ? ': ' . $tradePolicy['label'] : '') . '.');
                    }
                    $selectedCerts[$id] = $role;
                } else {
                    $selectedCerts[$id] = $s['qualification_class'];
                }
            }
            if($before){
                $this->pdo->prepare("UPDATE worker_specific_services SET starting_price=?,starting_price_unit=?,evidence_summary=?,approval_status='pending_review',is_active=0 WHERE worker_id=? AND service_id=?")->execute([$price,$unit,$summary,$w['id'],$sid]);
                // Audit retains previous service relevance decisions before replacement.
                $this->pdo->prepare('DELETE FROM worker_specific_service_credentials WHERE worker_id=? AND service_id=?')->execute([$w['id'],$sid]);
            }else $this->pdo->prepare("INSERT INTO worker_specific_services(worker_id,service_id,starting_price,starting_price_unit,evidence_summary,approval_status) VALUES (?,?,?,?,?,'pending_review')")->execute([$w['id'],$sid,$price,$unit,$summary]);
            foreach($selectedCerts as $id=>$role)$this->pdo->prepare('INSERT INTO worker_specific_service_credentials(worker_id,service_id,certification_id,evidence_role) VALUES (?,?,?,?)')->execute([$w['id'],$sid,$id,$role]);
        });
    }
    public function confirmStartingPrice(int $uid,int $sid,$rawPrice): void {
        $this->transaction(function()use($uid,$sid,$rawPrice){
            $this->actor($uid,'worker');$w=$this->worker($uid);
            $q=$this->pdo->prepare('SELECT * FROM service_catalog WHERE id=? AND is_active=1 AND available_for_new_bookings=1 FOR UPDATE');$q->execute([$sid]);$s=$q->fetch();
            if(!$s)throw new DomainException('Service unavailable.');
            $q=$this->pdo->prepare('SELECT * FROM worker_specific_services WHERE worker_id=? AND service_id=? FOR UPDATE');$q->execute([$w['id'],$sid]);$application=$q->fetch();
            if(!$application||$application['approval_status']!=='approved')throw new DomainException('Only an approved service application can confirm a Starting Price.');
            $price=self::price($rawPrice);
            self::requireReferencePrice($price,$s);
            $this->pdo->prepare('UPDATE worker_specific_services SET starting_price=?,starting_price_unit=? WHERE worker_id=? AND service_id=? AND approval_status=\'approved\'')
                ->execute([$price,$s['reference_price_unit'],$w['id'],$sid]);
            if(!$this->eligibility((int)$w['id'],$sid,false,null,true)['eligible'])throw new DomainException('Current approved credentials are required before changing this Starting Price.');
        });
    }
    public function eligibility(int $wid,int $sid,bool $activation=true,?string $targetDate=null,bool $currentRead=false): array {
        if($targetDate!==null && (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$targetDate)||date('Y-m-d',strtotime($targetDate))!==$targetDate||$targetDate<date('Y-m-d')))return ['eligible'=>false,'reason'=>'Invalid service date.'];
        if(!$this->ready())return ['eligible'=>false,'reason'=>'Service management is awaiting its database upgrade.'];
        if($currentRead){
            if(!$this->pdo->inTransaction())throw new LogicException('Current eligibility requires a transaction.');
            // Locking current reads bypass old repeatable-read snapshots and hold
            // every qualification dependency until the caller commits publication.
            $q=$this->pdo->prepare('SELECT ws.*,s.reference_price_unit,s.reference_status,s.reference_price_lower,s.reference_price_upper,s.service_code,s.qualification_class,s.authorization_validation_status,s.is_active service_active,c.is_active category_active,u.is_active account_active,u.is_verified,u.email_verified_at FROM worker_specific_services ws JOIN service_catalog s ON s.id=ws.service_id JOIN categories c ON c.id=s.category_id JOIN worker_profiles wp ON wp.id=ws.worker_id JOIN users u ON u.id=wp.user_id WHERE ws.worker_id=? AND ws.service_id=? FOR UPDATE');$q->execute([$wid,$sid]);$r=$q->fetch();
            if($r)$r['is_eligible']=$r['approval_status']==='approved'&&$r['reviewed_at']!==null&&$r['reviewed_at']<=date('Y-m-d H:i:s')&&(!$r['approval_valid_until']||$r['approval_valid_until']>=date('Y-m-d'))&&$r['service_active']&&$r['category_active']&&$r['account_active']&&$r['is_verified']&&$r['email_verified_at']&&!self::isServiceRestrictedForRollout($this->pdo,$r);
        }else{
            $q=$this->pdo->prepare('SELECT v.is_eligible,ws.is_active,ws.approval_valid_until,ws.starting_price,ws.starting_price_unit,s.reference_price_unit,s.reference_status,s.reference_price_lower,s.reference_price_upper,s.service_code,s.qualification_class,s.authorization_validation_status FROM worker_specific_service_eligibility v JOIN worker_specific_services ws ON ws.worker_id=v.worker_id AND ws.service_id=v.service_id JOIN service_catalog s ON s.id=v.service_id WHERE v.worker_id=? AND v.service_id=?');$q->execute([$wid,$sid]);$r=$q->fetch();
        }
        if(!$r || !$r['is_eligible']){
            $msg='Approval, identity, service availability or required evidence is not currently valid.';
            if($r && self::isServiceRestrictedForRollout($this->pdo,$r))$msg.=' Regulated services await external legal validation.';
            return ['eligible'=>false,'reason'=>$msg];
        }
        if($targetDate && $r['approval_valid_until'] && $r['approval_valid_until']<$targetDate)return ['eligible'=>false,'reason'=>'Approval expires before the requested appointment.'];
        if(!self::priceInReferenceRange((string)$r['starting_price'],$r))return ['eligible'=>false,'reason'=>'Starting Price is outside the current administrator reference range. Update it to become eligible.'];
        if($activation&&!$r['is_active'])return ['eligible'=>false,'reason'=>'Approved service is deactivated.'];
        if($activation&&!self::hasConfirmedStartingPrice($r,$r))return ['eligible'=>false,'reason'=>'Starting Price must be reconfirmed using the current catalog unit.'];
        $q=$this->pdo->prepare('SELECT wc.*,e.evidence_role,e.reviewed_at relevance_reviewed_at,e.credential_fingerprint FROM worker_specific_service_credentials e JOIN worker_certifications wc ON wc.id=e.certification_id AND wc.worker_id=e.worker_id WHERE e.worker_id=? AND e.service_id=? AND e.review_status=\'verified\''.($currentRead?' FOR UPDATE':''));$q->execute([$wid,$sid]);$roles=[];
        foreach($q->fetchAll() as $c)if($c['relevance_reviewed_at']!==null&&$c['relevance_reviewed_at']<=date('Y-m-d H:i:s')&&self::validCredential($c,$targetDate)&&self::credentialMatchesServiceCompetency($r,$c,(string)$c['evidence_role'])&&($c['evidence_role']!=='professional_authorization'||($c['issued_date']!==null&&$c['issued_date']<=date('Y-m-d')&&$c['expiry_date']!==null))&&is_string($c['credential_fingerprint'])&&hash_equals($c['credential_fingerprint'],self::fingerprint($c)))$roles[$c['evidence_role']]=true;
        $required=$r['qualification_class']==='professional_authorization'?['technical_competency','professional_authorization']:[$r['qualification_class']];
        foreach($required as $role)if(empty($roles[$role]))return ['eligible'=>false,'reason'=>'Supporting evidence changed or requires a fresh relevance review.'];
        return ['eligible'=>true,'reason'=>'Approved evidence is current.'];
    }
    public function activate(int $uid,int $sid,bool $active): void {
        $this->transaction(function()use($uid,$sid,$active){$this->actor($uid,'worker');$w=$this->worker($uid);
            $q=$this->pdo->prepare('SELECT ws.*,sc.reference_price_unit,sc.is_active AS catalog_active,sc.available_for_new_bookings FROM worker_specific_services ws JOIN service_catalog sc ON sc.id=ws.service_id WHERE ws.worker_id=? AND ws.service_id=? FOR UPDATE');$q->execute([$w['id'],$sid]);$application=$q->fetch();if(!$application)throw new DomainException('Service application not found.');
            if($active&&!self::hasConfirmedStartingPrice($application,$application))throw new DomainException('Confirm a positive Starting Price using the current catalog unit before activation.');
            if($active&&(!(int)$application['catalog_active']||!(int)$application['available_for_new_bookings']))throw new DomainException('This service is not available for new bookings.');
            if($active&&!$this->eligibility((int)$w['id'],$sid,false,null,true)['eligible'])throw new DomainException('Only an approved service with current evidence can be activated.');
            $this->pdo->prepare('UPDATE worker_specific_services SET is_active=? WHERE worker_id=? AND service_id=?')->execute([$active?1:0,$w['id'],$sid]);
        });
    }
    public function review(int $admin,int $wid,int $sid,string $decision,string $reason,array $relevance): void {
        $this->transaction(function()use($admin,$wid,$sid,$decision,$reason,$relevance){
            $this->actor($admin,'admin');$reason=self::text($reason);
            if(!in_array($decision,['approved','rejected','suspended'],true))throw new DomainException('Invalid decision.');
            $q=$this->pdo->prepare('SELECT user_id FROM worker_profiles WHERE id=?');$q->execute([$wid]);$uid=(int)$q->fetchColumn();
            if($decision==='approved')$this->worker($uid);
            $q=$this->pdo->prepare('SELECT * FROM service_catalog WHERE id=? FOR UPDATE');$q->execute([$sid]);$s=$q->fetch();
            $q=$this->pdo->prepare('SELECT * FROM worker_specific_services WHERE worker_id=? AND service_id=? FOR UPDATE');$q->execute([$wid,$sid]);$before=$q->fetch();if(!$before||!$s)throw new DomainException('Application not found.');
            if($decision==='approved' && ($before['approval_status']!=='pending_review'||!$s['is_active']||self::isServiceRestrictedForRollout($this->pdo,$s)))throw new DomainException('Only pending, non-regulated or externally validated applications can be approved.');
            if($decision==='approved'&&!self::hasConfirmedStartingPrice($before,$s))throw new DomainException('The Starting Price must use the current catalog unit before approval.');
            if($decision==='approved')self::requireReferencePrice((string)$before['starting_price'],$s);
            $q=$this->pdo->prepare('SELECT wc.*,e.evidence_role,e.review_status,e.review_notes,e.credential_fingerprint FROM worker_specific_service_credentials e JOIN worker_certifications wc ON wc.id=e.certification_id AND wc.worker_id=e.worker_id WHERE e.worker_id=? AND e.service_id=? FOR UPDATE');$q->execute([$wid,$sid]);$certs=$q->fetchAll();
            if($decision==='approved'){
                $accepted=0;
                foreach($certs as $c){$note=$relevance[$c['id']]??'';if($note==='')continue;$note=self::text($note);
                    if(!self::validCredential($c)||($c['category_id']!==null&&(int)$c['category_id']!==(int)$s['category_id'])||!self::credentialMatchesServiceCompetency($s,$c,(string)$c['evidence_role']))throw new DomainException('Selected evidence is unverified, expired, future-issued, archived, belongs to another category or does not match the required qualification.');
                    $this->pdo->prepare("UPDATE worker_specific_service_credentials SET review_status='verified',reviewed_by=?,reviewed_at=NOW(),review_notes=?,credential_fingerprint=? WHERE worker_id=? AND service_id=? AND certification_id=?")->execute([$admin,$note,self::fingerprint($c),$wid,$sid,$c['id']]);$accepted++;
                }
                if(!$accepted)throw new DomainException('Record why at least one verified document establishes relevant service competency.');
            }
            $this->pdo->prepare('UPDATE worker_specific_services SET approval_status=?,review_notes=?,reviewed_by=?,reviewed_at=NOW(),is_active=0 WHERE worker_id=? AND service_id=?')->execute([$decision,$reason,$admin,$wid,$sid]);
            if($decision==='approved'&&!$this->eligibility($wid,$sid,false)['eligible'])throw new DomainException('The application does not satisfy effective service eligibility.');
            recordAdminAudit($this->pdo,$admin,'specific_service.'.$decision,'worker_specific_service',$wid,$reason,['service_id'=>$sid,'application'=>$before,'evidence'=>$certs],['service_id'=>$sid,'status'=>$decision,'relevance'=>$relevance]);
            $this->pdo->prepare('INSERT INTO notifications(user_id,title,message,type) VALUES (?,?,?,?)')->execute([$uid,'Service application '.$decision,$s['name'].': '.$reason,'info']);
        });
    }
    /** Read-only monitoring candidates; no scheduler activation or unrelated service mutations. */
    public function restrictions(): array {
        if(!$this->ready())return [];$out=[];
        foreach($this->pdo->query("SELECT worker_id,service_id FROM worker_specific_services WHERE approval_status='approved'")->fetchAll() as $r){$state=$this->eligibility((int)$r['worker_id'],(int)$r['service_id'],false);if(!$state['eligible'])$out[]=array_merge($r,$state);}
        return $out;
    }
    public function reference(int $admin,int $sid,array $in): void {
        $this->transaction(function()use($admin,$sid,$in){$this->actor($admin,'admin');
            $status=$in['reference_status']??'validated';if(!in_array($status,['pending_reference','preliminary_unvalidated','validated'],true))throw new DomainException('Invalid reference status.');
            $q=$this->pdo->prepare('SELECT * FROM service_catalog WHERE id=? AND is_active=1 AND available_for_new_bookings=1 FOR UPDATE');$q->execute([$sid]);$before=$q->fetch();if(!$before)throw new DomainException('Current service not found.');
            $unit=(string)$before['reference_price_unit'];
            if($unit==='')throw new DomainException('The catalog pricing unit is fixed and cannot be changed through reference-price management.');
            $lo=$hi=$source=$url=$date=$notes=null;
            if($status!=='pending_reference'){
                $lo=self::price($in['reference_price_lower']??null);
                $hi=self::price($in['reference_price_upper']??null);
                if((float)$hi<(float)$lo)throw new DomainException('Maximum price must not be below minimum price.');
                $submittedUnit=array_key_exists('reference_price_unit',$in)&&trim((string)$in['reference_price_unit'])!==''?self::text($in['reference_price_unit'],80):null;
                if($submittedUnit!==null&&$submittedUnit!==$unit)throw new DomainException('The catalog pricing unit is fixed and cannot be changed through reference-price management.');
                $rawSource=trim((string)($in['reference_source']??''));
                $source=$rawSource!==''?self::text($rawSource):(trim((string)($before['reference_source']??''))?:'Administrator-configured rate');
                $rawNotes=trim((string)($in['reference_validation_notes']??''));
                $existingNotes=trim((string)($before['reference_validation_notes']??''));
                $notes=$rawNotes!==''?$rawNotes:($existingNotes!==''?$existingNotes:($status==='validated'?'Published by administrator.':null));
                $rawUrl=trim((string)($in['reference_source_url']??''));
                $url=$rawUrl!==''?$rawUrl:($before['reference_source_url']??null);
                if($url&&(!filter_var($url,FILTER_VALIDATE_URL)||!in_array(parse_url($url,PHP_URL_SCHEME),['http','https'],true)))throw new DomainException('Use a valid source URL.');
                $rawDate=trim((string)($in['reference_researched_at']??''));
                $date=$rawDate!==''?$rawDate:date('Y-m-d');
                $d=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
                if(!$d||$d->format('Y-m-d')!==$date||$date>date('Y-m-d'))throw new DomainException('Provide a valid research date.');
            }
            $this->pdo->prepare('UPDATE service_catalog SET reference_price_lower=?,reference_price_upper=?,reference_price_unit=?,reference_status=?,reference_source=?,reference_source_url=?,reference_researched_at=?,reference_validation_notes=?,reference_validated_at=? WHERE id=?')->execute([$lo,$hi,$unit,$status,$source,$url,$date,$notes,$status==='validated'?date('Y-m-d H:i:s'):null,$sid]);
            recordAdminAudit($this->pdo,$admin,'service_reference.updated','service_catalog',$sid,'Reference price range updated',$before,['status'=>$status,'lower'=>$lo,'upper'=>$hi,'unit'=>$unit,'source'=>$source]);
        });
    }
}
