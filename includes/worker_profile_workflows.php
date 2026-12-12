<?php
require_once __DIR__ . '/profile_uploads.php';
require_once __DIR__ . '/auth_workflows.php';
require_once __DIR__ . '/numeric_validation.php';
require_once __DIR__ . '/classes/BookingPricing.php';
require_once __DIR__ . '/classes/WorkerSpecificServiceManagement.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/worker_identity_precheck.php';

function workerEligibilitySchemaReady(PDO $pdo, bool $refresh = false): bool {
    static $cache = [];
    try {
        $dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    } catch (Throwable) {
        return false;
    }
    if ($dbName === '') return false;
    if (!$refresh && isset($cache[$dbName])) {
        return $cache[$dbName];
    }

    try {
        $stmt = $pdo->prepare("
            SELECT
                (SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = :db1
                   AND (
                     (TABLE_NAME = 'categories' AND COLUMN_NAME IN ('eligibility_tier','required_credential_type','permitted_scope','excluded_scope'))
                     OR (TABLE_NAME = 'worker_certifications' AND COLUMN_NAME IN ('credential_type','regulatory_scope','certificate_number','supervising_license_number','supervision_status','accredited_entity_name','environmental_clearance_status','issued_date','expiry_date','requires_expiry_date','verified_registry_url','rejection_reason'))
                     OR (TABLE_NAME = 'worker_services' AND COLUMN_NAME IN ('status','approved_cert_id','declared_skills','declared_tools','safety_pledged_at','admin_notes','reviewed_by','reviewed_at','updated_at'))
                     OR (TABLE_NAME = 'worker_profiles' AND COLUMN_NAME IN ('education_level','education_institution','resume_file_path','work_history_json','references_json','tools_declared_json','safety_pledge_agreed_at','resume_completed_at'))
                   )
                ) AS col_count,
                (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
                 WHERE TABLE_SCHEMA = :db2
                   AND TABLE_NAME = 'worker_services'
                   AND CONSTRAINT_NAME = 'fk_ws_cert'
                ) AS fk_count
        ");
        $stmt->execute(['db1' => $dbName, 'db2' => $dbName]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $ready = ($row && (int)$row['col_count'] === 33 && (int)$row['fk_count'] === 1);
    } catch (Throwable) {
        $ready = false;
    }

    $cache[$dbName] = $ready;
    return $ready;
}

function profileText(array $input, string $key, int $limit, bool $required = false): string {
    $value = $input[$key] ?? '';
    if (!is_string($value)) throw new DomainException('Invalid ' . str_replace('_', ' ', $key) . '.');
    $value = trim($value);
    if (($required && $value === '') || mb_strlen($value) > $limit) throw new DomainException('Check the ' . str_replace('_', ' ', $key) . ' field.');
    return $value;
}

/** All related writes use user -> profile -> submission ordering. */
function lockProfileOwner(PDO $pdo, int $userId): array {
    $q=$pdo->prepare("SELECT * FROM users WHERE id=? AND role='worker' AND is_active=1 FOR UPDATE"); $q->execute([$userId]); $user=$q->fetch();
    if (!$user) throw new DomainException('An active worker account is required.');
    $q=$pdo->prepare('SELECT * FROM worker_profiles WHERE user_id=? FOR UPDATE'); $q->execute([$userId]); $profile=$q->fetch();
    if (!$profile) throw new DomainException('Your worker profile is unavailable. Please contact support.');
    return [$user,$profile];
}

function workerProfileRevision(PDO $pdo, array $user, array $profile): string {
    $q=$pdo->prepare('SELECT category_id,hourly_rate FROM worker_services WHERE worker_id=? ORDER BY category_id'); $q->execute([$profile['id']]);
    $services=$q->fetchAll(PDO::FETCH_ASSOC);
    $q=$pdo->prepare("SELECT id,status FROM portfolio_images WHERE worker_id=? ORDER BY id"); $q->execute([$profile['id']]);
    $fields=[];
    foreach (['id','name','phone','address','password','is_verified'] as $key) $fields['user_'.$key]=$user[$key]??null;
    foreach (['id','bio','hourly_rate','minimum_billable_hours','service_radius_km','experience_years','certifications','service_lat','service_lng','accepts_advance_booking'] as $key) $fields[$key]=$profile[$key]??null;
    return hash('sha256',json_encode([$fields,$services,$q->fetchAll()],JSON_THROW_ON_ERROR));
}

function profilePortfolioFiles(array $uploads): array {
    $files=$uploads['portfolio_images']??null;
    if ($files===null) return [];
    if (!is_array($files) || !is_array($files['error']??null)) throw new DomainException('Invalid portfolio upload.');
    $result=[];
    foreach ($files['error'] as $i=>$error) {
        if ($error===UPLOAD_ERR_NO_FILE) continue;
        $one=[]; foreach (['name','tmp_name','error','size','type'] as $key) $one[$key]=$files[$key][$i]??null;
        inspectSecureUpload($one,['image/jpeg','image/png','image/webp']); $result[]=$one;
    }
    return $result;
}

/** Exact content+metadata retries preserve pending/approved submissions and history. */
function matchingProfileUpload(PDO $pdo, string $table, int $workerId, string $hash, array $metadata=[]): ?int {
    if (!in_array($table,['portfolio_images','worker_verifications','worker_certifications'],true)) throw new LogicException('Invalid submission table.');
    $q=$pdo->prepare("SELECT * FROM $table WHERE worker_id=? AND status IN ('pending','approved') ORDER BY id"); $q->execute([$workerId]);
    foreach ($q->fetchAll() as $row) {
        foreach ($metadata as $key=>$value) if ((string)($row[$key]??'')!==(string)($value??'')) continue 2;
        try {$path=profileUploadFile($row['file_path']);} catch (DomainException $e) {continue;}
        if (hash_equals($hash,hash_file('sha256',$path))) return (int)$row['id'];
    }
    return null;
}

function saveWorkerProfile(PDO $pdo, int $userId, array $input, array $uploads=[]): array {
    $recovery=null; $pdo->beginTransaction();
    try {
        [$user,$profile]=lockProfileOwner($pdo,$userId);
        $revision=profileText($input,'profile_revision',64,true);
        if (!hash_equals(workerProfileRevision($pdo,$user,$profile),$revision)) throw new DomainException('Your profile changed in another request. Reload this page before saving again.');
        $name=profileText($input,'name',100,true);
        if (!preg_match('/^[A-Za-zÀ-ÖØ-öø-ÿ\'’.-]+(?:\s+[A-Za-zÀ-ÖØ-öø-ÿ\'’.-]+)+$/u',$name)) throw new DomainException('Please enter your full name (first and last name).');
        $phone=profileText($input,'phone',20); $address=profileText($input,'address',65535);
        $bio=profileText($input,'bio',65535); $certifications=profileText($input,'certifications',65535);
        // TEXT limits are bytes, not characters.
        foreach ([$address,$bio,$certifications] as $text) if(strlen($text)>65535) throw new DomainException('Profile text is too long.');
        $numeric=validateWorkerNumericFields($input);
        $minimum=BookingPricing::minimumDuration($input['minimum_billable_hours']??$profile['minimum_billable_hours']);
        $lat=profileText($input,'service_lat',30); $lng=profileText($input,'service_lng',30);
        if (($lat==='')!==($lng==='')) throw new DomainException('Enter both saved service-location coordinates, or leave both blank.');
        foreach ([$lat,$lng] as $coordinate) if ($coordinate!=='' && !preg_match('/^-?\d+(?:\.\d+)?$/D',$coordinate)) throw new DomainException('Invalid saved service-location coordinates.');
        $lat=$lat===''?null:(float)$lat; $lng=$lng===''?null:(float)$lng;
        if ($lat!==null && (!is_finite($lat)||!is_finite($lng)||$lat < -90||$lat > 90||$lng < -180||$lng > 180||!isWithinBacolodBoundary($lat,$lng))) throw new DomainException('Your saved service location must be within Bacolod City.');
        $preserveLegacyServices = BookingPricing::specificQuoteEnabled($pdo) && !isset($input['services']);
        $selected=[];
        $rates=[];
        $rate=(float)($profile['hourly_rate'] ?? 0.0);
        if (!$preserveLegacyServices) {
            $selected=$input['services']??[];
            if (!is_array($selected)) throw new DomainException('Invalid service selection.');
            $selected=array_values(array_unique(array_map(fn($id)=>validatedInteger($id,'Service',1,PHP_INT_MAX),$selected)));
            $primary=profileText($input,'primary_skill',20);
            if ($primary!=='') { $primary=validatedInteger($primary,'Primary skill',1,PHP_INT_MAX); if(!in_array($primary,$selected,true))$selected[]=$primary; }
            $categories=$pdo->query('SELECT * FROM categories WHERE is_active=1 ORDER BY id FOR UPDATE')->fetchAll();
            $allowed=array_map('intval',array_column($categories,'id'));
            if (array_diff($selected,$allowed)) throw new DomainException('One of the selected services is unavailable. Please reload and select an active service.');
            $rawRates=$input['service_rates']??[];
            if (!is_array($rawRates)) throw new DomainException('Invalid service rates.');
            $categoryMap=[]; foreach ($categories as $category) $categoryMap[(int)$category['id']]=$category;
            foreach ($selected as $id) {
                $rates[$id]=validatedDecimal($rawRates[$id]??null,'Hourly rate for '.$categoryMap[$id]['name'],0.01,99999999.99);
                if (!(int)$user['is_verified']) {
                    $min=(float)$categoryMap[$id]['suggested_min_rate'];
                    $max=(float)$categoryMap[$id]['suggested_max_rate'];
                    if (($min>0 && $rates[$id]<$min) || ($max>0 && $rates[$id]>$max) || $rates[$id]>NONVERIFIED_MAX_HOURLY_RATE)
                        throw new DomainException('The hourly rate for '.$categoryMap[$id]['name'].' is outside the allowed range.');
                }
            }
            $rate=$rates ? min($rates) : 0.0; // Compatibility field; service rows set booking prices.
        }
        $current=profileText($input,'current_password',4096); $password=profileText($input,'new_password',4096); $confirm=profileText($input,'confirm_password',4096);
        // Password bytes are significant; do not trim them.
        $current=$input['current_password']??''; $password=$input['new_password']??''; $confirm=$input['confirm_password']??'';
        if ($password!=='') {
            if (!$current) throw new DomainException('Please enter your current password to set a new one.');
            if ($password!==$confirm) throw new DomainException('New passwords do not match.');
            if (($pwdErr=newPasswordError($password))!==null) throw new DomainException($pwdErr);
            if (!password_verify($current,$user['password'])) throw new DomainException('Current password is incorrect.');
        }
        $portfolio=profilePortfolioFiles($uploads); // Validate the whole batch before any move/write.
        $pdo->prepare('UPDATE users SET name=?,phone=?,address=? WHERE id=?')->execute([$name,$phone,$address,$userId]);

        $schemaReady = workerEligibilitySchemaReady($pdo);
        if ($schemaReady) {
            // Enhanced Worker Resume & Skills Profile Fields (Phase 4A)
            $workHistory = isset($input['work_history']) ? trim((string)$input['work_history']) : '';
            $workHistoryJson = $workHistory !== '' ? json_encode([['description' => $workHistory]], JSON_UNESCAPED_UNICODE) : ($profile['work_history_json'] ?? null);

            $toolsDeclared = isset($input['tools_declared']) ? trim((string)$input['tools_declared']) : '';
            $toolsDeclaredJson = $toolsDeclared !== '' ? json_encode(array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $toolsDeclared)))), JSON_UNESCAPED_UNICODE) : ($profile['tools_declared_json'] ?? null);

            $agreeSafetyPledge = !empty($input['agree_safety_pledge']);
            $safetyPledgeAgreedAt = $agreeSafetyPledge ? ($profile['safety_pledge_agreed_at'] ?: date('Y-m-d H:i:s')) : ($profile['safety_pledge_agreed_at'] ?? null);

            $isProfileComplete = ($bio !== '') && ($numeric['experience_years'] >= 0) && (!empty($safetyPledgeAgreedAt));
            $resumeCompletedAt = $isProfileComplete ? ($profile['resume_completed_at'] ?: date('Y-m-d H:i:s')) : null;

            $resumeFilePath = $profile['resume_file_path'] ?? null;
            if (!empty($uploads['resume_pdf']) && is_array($uploads['resume_pdf']) && ($uploads['resume_pdf']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $recovery = $recovery ?? new ProfileUploadRecovery('resume', $userId);
                $path = $recovery->save($uploads['resume_pdf'], 'resumes', ['application/pdf']);
                profileUploadFile($path, 'resumes');
                $resumeFilePath = $path;
            }

            $pdo->prepare('UPDATE worker_profiles SET bio=?,hourly_rate=?,minimum_billable_hours=?,service_radius_km=?,experience_years=?,certifications=?,service_lat=?,service_lng=?,accepts_advance_booking=?,work_history_json=?,tools_declared_json=?,safety_pledge_agreed_at=?,resume_completed_at=?,resume_file_path=? WHERE id=?')
                ->execute([$bio,$rate,$minimum,$numeric['service_radius_km'],$numeric['experience_years'],$certifications,$lat,$lng,isset($input['accepts_advance_booking'])?1:0,$workHistoryJson,$toolsDeclaredJson,$safetyPledgeAgreedAt,$resumeCompletedAt,$resumeFilePath,$profile['id']]);

            if ($password!=='') {
                $user['password']=password_hash($password,PASSWORD_DEFAULT);
                $pdo->prepare('UPDATE users SET password=? WHERE id=?')->execute([$user['password'],$userId]);
            }

            if (!$preserveLegacyServices) {
                // Manage worker_services with category-level eligibility and skills declaration (Phase 4A)
                $q=$pdo->prepare('SELECT * FROM worker_services WHERE worker_id=?'); $q->execute([$profile['id']]);
                $existingRows = $q->fetchAll(PDO::FETCH_ASSOC);
                $existingMap = [];
                foreach ($existingRows as $er) { $existingMap[(int)$er['category_id']] = $er; }
                $existing = array_keys($existingMap);

                // Delete unselected categories
                foreach (array_diff($existing, $selected) as $id) {
                    $pdo->prepare('DELETE FROM worker_services WHERE worker_id=? AND category_id=?')->execute([$profile['id'], $id]);
                }

            // Save selected categories with declared skills, tools, safety pledges, and evaluate eligibility
            $upsertUpdate = $pdo->prepare('UPDATE worker_services SET hourly_rate=?, declared_skills=?, declared_tools=?, safety_pledged_at=?, approved_cert_id=?, status=? WHERE worker_id=? AND category_id=?');
            $upsertInsert = $pdo->prepare('INSERT INTO worker_services(worker_id,category_id,hourly_rate,declared_skills,declared_tools,safety_pledged_at,approved_cert_id,status) VALUES (?,?,?,?,?,?,?,?)');

            // Prepare certificate check statement for restricted categories
            $certCheckStmt = $pdo->prepare('SELECT id, status, credential_type, regulatory_scope, supervision_status, environmental_clearance_status, expiry_date, requires_expiry_date FROM worker_certifications WHERE id=? AND worker_id=? AND category_id=?');
            $anyPendingCertStmt = $pdo->prepare('SELECT id FROM worker_certifications WHERE worker_id=? AND category_id=? AND status="pending" LIMIT 1');

            foreach ($selected as $id) {
                $exRow = $existingMap[$id] ?? null;

                $catSkills = isset($input['category_skills'][$id]) ? trim((string)$input['category_skills'][$id]) : '';
                if ($catSkills === '' && $exRow && !empty($exRow['declared_skills'])) {
                    $catSkills = $exRow['declared_skills'];
                }

                $catTools = isset($input['category_tools'][$id]) ? trim((string)$input['category_tools'][$id]) : '';
                if ($catTools === '' && $exRow && !empty($exRow['declared_tools'])) {
                    $catTools = $exRow['declared_tools'];
                }

                $catSafetyPledged = !empty($input['category_safety'][$id]);
                $catSafetyTimestamp = $catSafetyPledged ? ($exRow['safety_pledged_at'] ?? date('Y-m-d H:i:s')) : ($exRow['safety_pledged_at'] ?? null);

                $catCertId = !empty($input['category_cert'][$id]) ? (int)$input['category_cert'][$id] : (!empty($exRow['approved_cert_id']) ? (int)$exRow['approved_cert_id'] : null);
                if ($catCertId !== null) {
                    $certCheckStmt->execute([$catCertId, $profile['id'], $id]);
                    if (!$certCheckStmt->fetch(PDO::FETCH_ASSOC)) {
                        $catCertId = null; // Unverified or mismatched certificate link
                    }
                }

                // Determine Simple Category Status (Eligible, Pending Review, Incomplete)
                $isRestricted = in_array((int)$id, [1, 2, 6], true); // Plumbing, Electrical, HVAC
                $status = 'incomplete';

                if (!$isRestricted) {
                    // Tier A: General Services (Cleaning, Carpentry, Painting, Gardening, Moving)
                    $hasActiveAccount = ((int)$user['is_active'] === 1);
                    $hasVerifiedEmail = !empty($user['email_verified_at']);
                    $hasVerifiedIdentity = ((int)$user['is_verified'] === 1);
                    $hasProfile = ($bio !== '') && ($numeric['experience_years'] >= 0) && (!empty($safetyPledgeAgreedAt));
                    $hasSkillsAndTools = ($catSkills !== '') && ($catTools !== '');
                    $hasSafetyPledge = !empty($catSafetyTimestamp);

                    if ($hasActiveAccount && $hasVerifiedEmail && $hasVerifiedIdentity && $hasProfile && $hasSkillsAndTools && $hasSafetyPledge) {
                        $status = 'eligible';
                    } else {
                        $status = 'incomplete';
                    }
                } else {
                    // Tier B: Restricted Services (Plumbing, Electrical, HVAC)
                    // Never auto-approved. Requires administrator review of statutory trade credentials.
                    $hasApprovedCert = false;
                    if ($catCertId > 0) {
                        $certCheckStmt->execute([$catCertId, $profile['id'], $id]);
                        $certData = $certCheckStmt->fetch(PDO::FETCH_ASSOC);
                        if ($certData && ($certData['status'] ?? '') === 'approved') {
                            $hasApprovedCert = true;
                        }
                    }

                    $hasActiveAccount = ((int)$user['is_active'] === 1);
                    $hasVerifiedEmail = !empty($user['email_verified_at']);
                    $hasVerifiedIdentity = ((int)$user['is_verified'] === 1);
                    $hasProfile = ($bio !== '') && ($numeric['experience_years'] >= 0) && (!empty($safetyPledgeAgreedAt));
                    $hasSkillsAndTools = ($catSkills !== '') && ($catTools !== '');
                    $hasSafetyPledge = !empty($catSafetyTimestamp);

                    if ($hasApprovedCert && $hasActiveAccount && $hasVerifiedEmail && $hasVerifiedIdentity && $hasProfile && $hasSkillsAndTools && $hasSafetyPledge) {
                        $status = 'eligible';
                    } else {
                        // Check if worker has a pending trade certificate awaiting admin review
                        $anyPendingCertStmt->execute([$profile['id'], $id]);
                        if ($anyPendingCertStmt->fetchColumn()) {
                            $status = 'pending_review';
                        } else {
                            $status = 'incomplete';
                        }
                    }
                }

                if ($exRow) {
                    $upsertUpdate->execute([$rates[$id], $catSkills, $catTools, $catSafetyTimestamp, $catCertId, $status, $profile['id'], $id]);
                } else {
                    $upsertInsert->execute([$profile['id'], $id, $rates[$id], $catSkills, $catTools, $catSafetyTimestamp, $catCertId, $status]);
                }
            }
            }
        } else {
            // Safe baseline fallback for unmigrated database (skilledworkers)
            $pdo->prepare('UPDATE worker_profiles SET bio=?,hourly_rate=?,minimum_billable_hours=?,service_radius_km=?,experience_years=?,certifications=?,service_lat=?,service_lng=?,accepts_advance_booking=? WHERE id=?')
                ->execute([$bio,$rate,$minimum,$numeric['service_radius_km'],$numeric['experience_years'],$certifications,$lat,$lng,isset($input['accepts_advance_booking'])?1:0,$profile['id']]);

            if ($password!=='') {
                $user['password']=password_hash($password,PASSWORD_DEFAULT);
                $pdo->prepare('UPDATE users SET password=? WHERE id=?')->execute([$user['password'],$userId]);
            }

            if (!$preserveLegacyServices) {
                $q=$pdo->prepare('SELECT category_id FROM worker_services WHERE worker_id=?'); $q->execute([$profile['id']]); $existing=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
                foreach (array_diff($existing,$selected) as $id) $pdo->prepare('DELETE FROM worker_services WHERE worker_id=? AND category_id=?')->execute([$profile['id'],$id]);
                foreach ($selected as $id) {
                    if (in_array($id,$existing,true)) $pdo->prepare('UPDATE worker_services SET hourly_rate=? WHERE worker_id=? AND category_id=?')->execute([$rates[$id],$profile['id'],$id]);
                    else $pdo->prepare('INSERT INTO worker_services(worker_id,category_id,hourly_rate) VALUES (?,?,?)')->execute([$profile['id'],$id,$rates[$id]]);
                }
            }
        }
        foreach ($portfolio as $file) {
            $hash=hash_file('sha256',$file['tmp_name']);
            if (matchingProfileUpload($pdo,'portfolio_images',(int)$profile['id'],$hash)!==null) continue;
            $recovery=$recovery??new ProfileUploadRecovery('portfolio',$userId);
            $path=$recovery->save($file,'portfolio',['image/jpeg','image/png','image/webp']); profileUploadFile($path,'portfolio');
            $pdo->prepare("INSERT INTO portfolio_images(worker_id,file_path,status) VALUES (?,?,'pending')")->execute([$profile['id'],$path]);
        }
        $pdo->commit(); if($recovery)$recovery->finish('committed');
        return ['password_changed'=>$password!=='','credential_stamp'=>hash('sha256',$user['password'])];
    } catch(Throwable $e) {if($pdo->inTransaction())$pdo->rollBack();if($recovery)$recovery->finish('rolled_back_retained');throw $e;}
}

function submitWorkerDocument(PDO $pdo, int $userId, string $type, array $input, array $file): int {
    if (!in_array($type,['verification','certification'],true)) throw new DomainException('Invalid upload request.');
    $recovery=null; $pdo->beginTransaction();
    try {
        [$user,$profile]=lockProfileOwner($pdo,$userId); $metadata=[];
        if ($type==='verification') {
            $identityColumns=workerIdentityColumnCount($pdo);
            if ($identityColumns > 0 && !workerIdentitySchemaReady($pdo)) throw new DomainException('Identity review is unavailable until the database upgrade is repaired.');
            if ($identityColumns === 3 && !(int)$user['is_verified']) throw new DomainException('Submit a complete government ID and selfie set for identity review.');
            if ($identityColumns === 3) {
                $q=$pdo->prepare('SELECT id FROM worker_verifications WHERE worker_id=? AND submission_group IS NOT NULL LIMIT 1 FOR UPDATE');
                $q->execute([$profile['id']]);
                if ($q->fetchColumn()) throw new DomainException('Submit a complete ID and selfie set for identity review.');
            }
            $metadata['document_type']=profileText($input,'document_type',50,true);
        }
        else {
            $credentialNames=['prc_license'=>'PRC License','tesda_nc2'=>'TESDA NC II','tesda_nc3'=>'TESDA NC III','denr_emb_clearance'=>'DENR EMB Clearance','contractor_license'=>'Contractor License','other_unclassified'=>'Supporting Document'];
            $submittedType=profileText($input,'credential_type',50);
            $metadata=['cert_name'=>profileText($input,'cert_name',150) ?: ($credentialNames[$submittedType] ?? 'Supporting Document'),'issuing_body'=>profileText($input,'issuing_body',150)?:null];
            $category=profileText($input,'category_id',20); $category=$category===''?null:validatedInteger($category,'Related skill',1,PHP_INT_MAX);
            if ($category!==null) {$q=$pdo->prepare('SELECT id FROM categories WHERE id=? AND is_active=1 FOR UPDATE');$q->execute([$category]);if(!$q->fetchColumn())throw new DomainException('Select an active related skill.');}
            $metadata['category_id']=$category;
        }
        $schemaReady = workerEligibilitySchemaReady($pdo);
        if ($type==='certification' && $schemaReady) {
                $credType = profileText($input, 'credential_type', 50) ?: 'other_unclassified';
                if (!in_array($credType, ['prc_license','tesda_nc2','tesda_nc3','denr_emb_clearance','contractor_license','other_unclassified'], true)) throw new DomainException('Choose a valid credential type.');
                $metadata['credential_type'] = $credType;
                $regScope = profileText($input, 'regulatory_scope', 100) ?: null;
                $certNum  = profileText($input, 'certificate_number', 100) ?: null;
                $supLic   = profileText($input, 'supervising_license_number', 100) ?: null;
                $accEnt   = profileText($input, 'accredited_entity_name', 150) ?: null;
                $reqExp   = !empty($input['requires_expiry_date']) ? 1 : 0;
                $expDate  = !empty($input['expiry_date']) ? trim((string)$input['expiry_date']) : null;
                $issuedDate = !empty($input['issued_date']) ? trim((string)$input['issued_date']) : null;
                foreach ([$issuedDate,$expDate] as $credentialDate) {
                    if ($credentialDate === null) continue;
                    $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $credentialDate);
                    if (!$parsedDate || $parsedDate->format('Y-m-d') !== $credentialDate) throw new DomainException('Enter a valid credential issue or expiry date.');
                }
                if ($issuedDate !== null && $expDate !== null && $expDate < $issuedDate) throw new DomainException('Credential expiry must not precede its issue date.');
        }
        $checked=inspectSecureUpload($file,['image/jpeg','image/png','application/pdf']);
        $table=$type==='verification'?'worker_verifications':'worker_certifications';
        $existing=matchingProfileUpload($pdo,$table,(int)$profile['id'],$checked['hash'],$metadata);
        if($existing!==null){$pdo->commit();return $existing;}
        // Older category uploads committed the file, then failed during service matching.
        // A retry can complete that worker's unlinked pending record without copying the file.
        if ($type==='certification' && $schemaReady && in_array($credType,['tesda_nc2','tesda_nc3'],true)
            && $metadata['issuing_body']==='TESDA' && $metadata['cert_name']!==$credentialNames[$credType]
            && $category!==null && (new WorkerSpecificServiceManagement($pdo))->ready()) {
            $legacy = matchingProfileUpload($pdo,$table,(int)$profile['id'],$checked['hash'],[
                'category_id'=>$category,'credential_type'=>$credType,'cert_name'=>$credentialNames[$credType],
                'issuing_body'=>null,'status'=>'pending'
            ]);
            if ($legacy!==null) {
                $repair=$pdo->prepare("UPDATE worker_certifications SET cert_name=?,issuing_body='TESDA'
                    WHERE id=? AND worker_id=? AND status='pending' AND reviewed_by IS NULL
                    AND NOT EXISTS (SELECT 1 FROM worker_specific_service_credentials WHERE certification_id=?)");
                $repair->execute([$metadata['cert_name'],$legacy,$profile['id'],$legacy]);
                if ($repair->rowCount()===1) {
                    $pdo->commit();
                    return $legacy;
                }
            }
        }
        $recovery=new ProfileUploadRecovery($type,$userId); $directory=$type==='verification'?'verifications':'certifications';
        $path=$recovery->save($file,$directory,['image/jpeg','image/png','application/pdf']);profileUploadFile($path,$directory);
        if ($type === 'verification') {
            $pdo->prepare("INSERT INTO worker_verifications(worker_id,document_type,file_path,status) VALUES (?,?,?,'pending')")->execute([$profile['id'],$metadata['document_type'],$path]);
            $id=(int)$pdo->lastInsertId();
        } else {
            $schemaReady = function_exists('workerEligibilitySchemaReady') && workerEligibilitySchemaReady($pdo);
            if ($schemaReady) {
                $pdo->prepare("INSERT INTO worker_certifications(worker_id,category_id,cert_name,issuing_body,credential_type,regulatory_scope,certificate_number,supervising_license_number,accredited_entity_name,requires_expiry_date,expiry_date,issued_date,file_path,status) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,'pending')")
                    ->execute([$profile['id'],$metadata['category_id'],$metadata['cert_name'],$metadata['issuing_body'],$credType,$regScope,$certNum,$supLic,$accEnt,$reqExp,$expDate,$issuedDate,$path]);
                $id=(int)$pdo->lastInsertId();
                if ($metadata['category_id'] !== null) {
                    $catId = (int)$metadata['category_id'];
                    $pdo->prepare("UPDATE worker_services SET status = 'pending_review' WHERE worker_id = ? AND category_id = ? AND status = 'incomplete'")
                        ->execute([$profile['id'], $catId]);
                }
            } else {
                $pdo->prepare("INSERT INTO worker_certifications(worker_id,category_id,cert_name,issuing_body,file_path,status) VALUES (?,?,?,?,?,'pending')")->execute([$profile['id'],$metadata['category_id'],$metadata['cert_name'],$metadata['issuing_body'],$path]);
                $id=(int)$pdo->lastInsertId();
            }
        }
        $pdo->commit();$recovery->finish('committed');return $id;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();if($recovery){$recovery->cleanupRolledBackCredentialFiles($pdo);$recovery->finish('rolled_back_retained');}throw $e;}
}

function submitWorkerIdentityEvidence(PDO $pdo, int $userId, array $input, array $files): int {
    if (!workerIdentitySchemaReady($pdo)) throw new DomainException('Identity evidence registration is unavailable until the database upgrade is installed.');
    $type=profileText($input,'identity_type',50,true);$kinds=workerIdentityKinds($type);
    $mode=profileText($input,'capture_mode',20,true);
    if (!in_array($mode,['camera','manual'],true)) throw new DomainException('Choose camera capture or manual upload fallback.');
    $checked=[];
    foreach ($kinds as $kind) $checked[$kind]=inspectSecureUpload($files['identity_'.$kind]??[],['image/jpeg','image/png']);

    // Validate pre-submission checks
    $precheckResults = $_SESSION['identity_precheck_results'] ?? [];
    $frontPrecheck = $precheckResults['front'] ?? null;
    if ($frontPrecheck === null) {
        throw new DomainException('Please complete automated ID validation before submitting.');
    }
    if (time() > ($frontPrecheck['expires_at'] ?? 0)) {
        throw new DomainException('Your ID check has expired. Please verify your photo again.');
    }
    if (!hash_equals($frontPrecheck['sha256'] ?? '', $checked['front']['hash'])) {
        throw new DomainException('The submitted ID photo does not match the checked photo. Please re-check your photo before submitting.');
    }
    if (($frontPrecheck['document_type'] ?? '') !== $type) {
        throw new DomainException('The selected document type changed after photo checking. Please re-check your photo.');
    }
    if (($frontPrecheck['worker_id'] ?? null) !== $userId || !empty($frontPrecheck['registration_precheck'])) {
        throw new DomainException('This ID check belongs to a different worker session. Please re-check your photo.');
    }
    if (!empty($_SESSION['user_id']) && ($frontPrecheck['registered_name'] ?? '') !== (getCurrentUser()['name'] ?? '')) {
        throw new DomainException('Your registered name changed. Please re-check your ID photo.');
    }
    if (empty($frontPrecheck['can_submit'])) {
        throw new DomainException('Your ID photo did not pass pre-submission validation. Please review the errors or retake the photo.');
    }

    if (in_array('back', $kinds, true) || isset($checked['back'])) {
        $backPrecheck = $precheckResults['back'] ?? null;
        if ($backPrecheck === null) {
            throw new DomainException('Please complete automated validation for the back of your ID before submitting.');
        }
        if (time() > ($backPrecheck['expires_at'] ?? 0)) {
            throw new DomainException('The validation for the back of your ID has expired. Please verify again.');
        }
        if (!hash_equals($backPrecheck['sha256'] ?? '', $checked['back']['hash'])) {
            throw new DomainException('The submitted back ID photo does not match the checked photo.');
        }
        if (($backPrecheck['document_type'] ?? '') !== $type) {
            throw new DomainException('The selected document type changed after back photo checking.');
        }
        if (($backPrecheck['worker_id'] ?? null) !== $userId || !empty($backPrecheck['registration_precheck'])) {
            throw new DomainException('The back ID check belongs to a different worker session.');
        }
        if (empty($backPrecheck['can_submit'])) {
            throw new DomainException('The back of your ID did not pass pre-submission validation.');
        }
    }

    $recovery=null;$pdo->beginTransaction();
    try {
        [$user,$profile]=lockProfileOwner($pdo,$userId);
        $q=$pdo->prepare("SELECT id,submission_group,evidence_kind,file_path FROM worker_verifications
            WHERE worker_id=? AND submission_group IS NOT NULL AND status='pending' ORDER BY id FOR UPDATE");
        $q->execute([$profile['id']]); $pending=$q->fetchAll(PDO::FETCH_ASSOC);
        $oldGroup=null;
        if ($pending) {
            $oldGroup=$pending[0]['submission_group'];
            foreach ($pending as $row) if ($row['submission_group']!==$oldGroup)
                throw new DomainException('Multiple identity submissions need administrator review.');
            if ((int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='worker_identity_prechecks'")->fetchColumn()!==1)
                throw new DomainException('Automatic correction is unavailable. Your current submission remains available for administrator review.');
            $q=$pdo->prepare('SELECT status,ocr_results FROM worker_identity_prechecks WHERE worker_id=? AND submission_group=? FOR UPDATE');
            $q->execute([$profile['id'],$oldGroup]); $precheck=$q->fetch(PDO::FETCH_ASSOC);
            $rounds=workerIdentityCorrectionRounds($pdo,(int)$profile['id']);
            if (!$precheck || !workerIdentityCanReplace($precheck,$rounds))
                throw new DomainException('Your identity submission is awaiting administrator review.');
            $same=0;
            foreach ($pending as $row) {
                $kind=$row['evidence_kind'];
                if (!isset($checked[$kind])) continue;
                try { $oldFile=profileUploadFile($row['file_path'],'verifications'); }
                catch (DomainException $error) { continue; }
                if (hash_equals($checked[$kind]['hash'],hash_file('sha256',$oldFile))) ++$same;
            }
            if ($same===count($kinds)) throw new DomainException('These are the same photos. Please retake your ID and selfie before resubmitting.');
        }
        $recovery=new ProfileUploadRecovery('worker_identity_resubmission',$userId);
        $group=bin2hex(random_bytes(16));$firstId=0;
        $insert=$pdo->prepare("INSERT INTO worker_verifications(worker_id,document_type,file_path,submission_group,evidence_kind,capture_method,status) VALUES (?,?,?,?,?,?,'pending')");
        foreach ($kinds as $kind) {
            $path=$recovery->save($files['identity_'.$kind],'verifications',['image/jpeg','image/png']);
            profileUploadFile($path,'verifications');
            $insert->execute([$profile['id'],$type,$path,$group,$kind,$mode==='camera'?'camera_claimed':'manual_upload']);
            if (!$firstId) $firstId=(int)$pdo->lastInsertId();
        }

        $precheckReady = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='worker_identity_prechecks'")->fetchColumn() === 1;
        if ($precheckReady && $frontPrecheck !== null) {
            $qualityResults = ['front' => ['status' => $frontPrecheck['quality_status'] ?? 'pass', 'reasons' => $frontPrecheck['quality_reasons'] ?? []]];
            $ocrImages = ['front' => ['status' => 'ok', 'text' => $frontPrecheck['ocr_text'] ?? '']];
            $isManualReview = !empty($frontPrecheck['manual_review_available']);
            $assessment = [
                'version' => 1,
                'recommendation' => $isManualReview ? 'needs_manual_review' : 'prechecks_passed',
                'reasons' => $isManualReview ? ['manual_review_inconclusive_allowed'] : ['preliminary_checks_clear'],
                'name' => [
                    'status' => $frontPrecheck['name_status'] ?? 'match',
                    'candidate' => $frontPrecheck['extracted_candidate'] ?? null,
                    'reason' => ($frontPrecheck['name_status'] ?? '') === 'match' ? 'name_components_agree' : 'name_variation_or_ocr_uncertainty'
                ],
                'document_type' => [
                    'status' => $frontPrecheck['doc_type_status'] ?? 'match',
                    'detected' => $frontPrecheck['document_type'] ?? $type,
                    'reason' => 'document_type_verified'
                ],
                'duplicate' => ['possible_duplicate' => false, 'signals' => [], 'scan_complete' => true],
                'image_quality' => $qualityResults
            ];
            $ocrPayload = [
                'engine' => 'tesseract',
                'language' => 'eng',
                'images' => $ocrImages,
                'automated_checks' => $assessment
            ];
            $pInsert = $pdo->prepare("INSERT INTO worker_identity_prechecks(worker_id,submission_group,status,image_quality_results,ocr_results,name_comparison,possible_duplicate,authenticity_status,recommendation,created_at,updated_at)
                VALUES (?,?,'ready_for_review',?,?,?,0,'not_checked','review',NOW(),NOW())
                ON DUPLICATE KEY UPDATE status='ready_for_review', image_quality_results=VALUES(image_quality_results), ocr_results=VALUES(ocr_results), name_comparison=VALUES(name_comparison), updated_at=NOW()");
            $pInsert->execute([
                $profile['id'],
                $group,
                json_encode($qualityResults, JSON_THROW_ON_ERROR),
                json_encode($ocrPayload, JSON_THROW_ON_ERROR),
                $frontPrecheck['name_status'] ?? 'match'
            ]);
        }
        if ($oldGroup!==null) {
            $archive=$pdo->prepare("UPDATE worker_verifications SET status='archived'
                WHERE worker_id=? AND submission_group=? AND status='pending'");
            $archive->execute([$profile['id'],$oldGroup]);
            if ($archive->rowCount()!==count($pending)) throw new DomainException('Identity submission changed during replacement.');
            // This is an audit event marker, not a new precheck or moderation state.
            $pdo->prepare("INSERT INTO worker_identity_precheck_events(precheck_id,old_status,new_status)
                SELECT id,status,'worker_replaced' FROM worker_identity_prechecks WHERE worker_id=? AND submission_group=?")
                ->execute([$profile['id'],$oldGroup]);
            $pdo->prepare("INSERT INTO notifications(user_id,title,message,type)
                VALUES (?,'Identity Photos Updated','Your replacement ID and selfie were received for screening. The earlier submission remains in your private history.','info')")
                ->execute([$userId]);
        }
        $pdo->commit();
        unset($_SESSION['identity_precheck_results']);
        $recovery->finish('committed');
        return $firstId;
    } catch(Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($recovery) {
            $recovery->cleanupRolledBackIdentityFiles($pdo);
            $recovery->finish('rolled_back_retained');
        }
        throw $exception;
    }
}

function archiveWorkerPortfolio(PDO $pdo,int $userId,int $id): void {
    $pdo->beginTransaction();
    try {[$user,$profile]=lockProfileOwner($pdo,$userId);
        $q=$pdo->prepare('SELECT status FROM portfolio_images WHERE id=? AND worker_id=? FOR UPDATE');$q->execute([$id,$profile['id']]);
        if(!$q->fetchColumn())throw new DomainException('This portfolio image is unavailable.');
        $pdo->prepare("UPDATE portfolio_images SET status='archived' WHERE id=? AND worker_id=?")->execute([$id,$profile['id']]);$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function moderateWorkerSubmission(PDO $pdo,int $adminId,string $type,int $id,string $action,string $notes,array $extra=[]): void {
    $tables=['verification'=>'worker_verifications','certification'=>'worker_certifications','portfolio'=>'portfolio_images'];
    if(!isset($tables[$type])||!in_array($action,['approve','reject','resubmit'],true)||($action==='resubmit'&&!in_array($type,['verification','certification'],true))||$id<1||($action!=='approve'&&trim($notes)==='')||strlen($notes)>65535)throw new DomainException('Invalid moderation request. A reason is required for rejection or resubmission.');
    $table=$tables[$type];
    $q=$pdo->prepare("SELECT wp.user_id FROM $table x JOIN worker_profiles wp ON wp.id=x.worker_id WHERE x.id=?");$q->execute([$id]);$owner=(int)$q->fetchColumn();
    if(!$owner)throw new DomainException('This submission is unavailable.');
    $pdo->beginTransaction();
    try {
        // Recheck the active reviewer without changing audit authorization conventions.
        $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND is_active=1");$q->execute([$adminId]);
        if(!$q->fetchColumn()||!hasRole(ROLE_ADMIN)||(int)($_SESSION['user_id']??0)!==$adminId)throw new DomainException('Administrator access is required.');
        [$user,$profile]=lockProfileOwner($pdo,$owner);
        $q=$pdo->prepare("SELECT * FROM $table WHERE id=? AND worker_id=? FOR UPDATE");$q->execute([$id,$profile['id']]);$target=$q->fetch();
        if(!$target||$target['status']!=='pending')throw new DomainException('This submission is no longer pending and cannot be changed.');
        if ($type==='verification' && workerIdentityColumnCount($pdo)>0 && !workerIdentitySchemaReady($pdo))
            throw new DomainException('Identity review is unavailable until the database upgrade is repaired.');
        $grouped=$type==='verification' && !empty($target['submission_group']);
        if ($action==='resubmit' && $type==='verification' && !$grouped) throw new DomainException('Resubmission requests require a grouped identity submission.');
        if ($type==='verification' && !$grouped && $action==='approve' && workerIdentityColumnCount($pdo)===3
            && !(int)$user['is_verified']) throw new DomainException('Review a complete ID and selfie submission before approving this worker.');
        $groupRows=[];
        if ($grouped) {
            $q=$pdo->prepare('SELECT * FROM worker_verifications WHERE worker_id=? AND submission_group=? ORDER BY id FOR UPDATE');
            $q->execute([$profile['id'],$target['submission_group']]);$groupRows=$q->fetchAll();
            $latest=$pdo->prepare('SELECT submission_group FROM worker_verifications WHERE worker_id=? AND submission_group IS NOT NULL ORDER BY id DESC LIMIT 1');
            $latest->execute([$profile['id']]);
            if ($latest->fetchColumn()!==$target['submission_group'])
                throw new DomainException('This identity submission was superseded by a newer submission.');
            workerIdentityKinds($target['document_type']);$found=[];
            foreach ($groupRows as $row) {
                if ($row['status']!=='pending' || $row['document_type']!==$target['document_type'] || !in_array($row['evidence_kind'],['front','back','selfie'],true)
                    || isset($found[$row['evidence_kind']]) || !in_array($row['capture_method'],['camera_claimed','manual_upload'],true))
                    throw new DomainException('This identity submission is incomplete or already reviewed.');
                $found[$row['evidence_kind']]=$row;
            }
            if (!isset($found['front'], $found['selfie']) || count($found)!==count($groupRows)) throw new DomainException('This identity submission is incomplete.');
            if ($action==='approve') foreach ($groupRows as $row) profileUploadFile($row['file_path'],'verifications');
        } elseif($action==='approve')profileUploadFile($target['file_path'],$type==='verification'?'verifications':($type==='certification'?'certifications':'portfolio'));
        $status=$action==='approve'?'approved':'rejected';$notes=trim($notes);$verified=(int)$user['is_verified'];
        if ($grouped) {
            $update=$pdo->prepare("UPDATE worker_verifications SET status=?,admin_notes=?,reviewed_by=?,reviewed_at=NOW() WHERE worker_id=? AND submission_group=? AND status='pending'");
            $update->execute([$status,$notes!==''?$notes:null,$adminId,$profile['id'],$target['submission_group']]);
            if ($update->rowCount()!==count($groupRows)) throw new DomainException('This identity submission changed during review.');
        } else {
            $schemaReady = workerEligibilitySchemaReady($pdo);
            if ($type === 'certification' && $schemaReady) {
                $supervisionStatus = !empty($extra['verify_supervision']) ? 'verified' : ($target['supervision_status'] ?? 'not_required');
                $envStatus = !empty($extra['verify_environmental']) ? 'verified' : ($target['environmental_clearance_status'] ?? 'not_required');

                if ($action === 'approve') {
                    $certName=profileText($extra,'cert_name',150) ?: (string)$target['cert_name'];
                    $issuer=profileText($extra,'issuing_body',150) ?: (string)($target['issuing_body']??'');
                    $scope=profileText($extra,'regulatory_scope',100) ?: (string)($target['regulatory_scope']??'');
                    $certNum=profileText($extra,'certificate_number',100) ?: (string)($target['certificate_number']??'');
                    $issued=profileText($extra,'issued_date',10) ?: (string)($target['issued_date']??'');
                    $expires=profileText($extra,'expiry_date',10) ?: (string)($target['expiry_date']??'');
                    $requiresExpiry=in_array($target['credential_type'],['tesda_nc2','tesda_nc3','prc_license','denr_emb_clearance','contractor_license'],true) || !empty($extra['requires_expiry_date']) || !empty($target['requires_expiry_date']) ? 1 : 0;
                    foreach ([$issued,$expires] as $date) if ($date !== '') { $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date); if (!$parsed || $parsed->format('Y-m-d') !== $date) throw new DomainException('Enter valid credential dates.'); }
                    if ($issued !== '' && $issued > date('Y-m-d')) throw new DomainException('Credential issue date cannot be in the future.');
                    if ($expires !== '' && ($expires < date('Y-m-d') || ($issued !== '' && $expires < $issued))) throw new DomainException('Credential has expired or its dates are inconsistent.');
                    if ($requiresExpiry && $expires === '') throw new DomainException('Enter the expiry date shown on the document.');
                    if (in_array($target['credential_type'],['tesda_nc2','tesda_nc3','prc_license'],true) && ($issuer === '' || $scope === '')) throw new DomainException('Enter the issuing body and trade scope before approval.');
                    $update = $pdo->prepare("UPDATE worker_certifications SET status='approved', cert_name=?, issuing_body=?, regulatory_scope=?, certificate_number=?, issued_date=?, expiry_date=?, requires_expiry_date=?, admin_notes=?, supervision_status=?, environmental_clearance_status=?, reviewed_by=?, reviewed_at=NOW() WHERE id=? AND status='pending'");
                    $update->execute([$certName,$issuer?:null,$scope?:null,$certNum?:null,$issued?:null,$expires?:null,$requiresExpiry,$notes !== '' ? $notes : null, $supervisionStatus, $envStatus, $adminId, $id]);
                } else {
                    $rejectionReason = $notes !== '' ? $notes : null;
                    $update = $pdo->prepare("UPDATE worker_certifications SET status='rejected', rejection_reason=?, admin_notes=?, reviewed_by=?, reviewed_at=NOW() WHERE id=? AND status='pending'");
                    $update->execute([$rejectionReason, $notes !== '' ? $notes : null, $adminId, $id]);
                }
            } else {
                $update=$pdo->prepare("UPDATE $table SET status=?,admin_notes=?,reviewed_by=?,reviewed_at=NOW() WHERE id=? AND status='pending'");
                $update->execute([$status,$notes!==''?$notes:null,$adminId,$id]);
            }
            if($update->rowCount()!==1)throw new DomainException('This submission is no longer pending and cannot be changed.');
        }

        // Service-Based Category Eligibility Sync (Phase 4B)
        $schemaReady = workerEligibilitySchemaReady($pdo);
        if ($type === 'certification' && $schemaReady && !empty($target['category_id'])) {
            $catId = (int)$target['category_id'];
            require_once __DIR__ . '/classes/WorkerCategoryEligibilityService.php';
            $eligibilityService = new WorkerCategoryEligibilityService($pdo);

            if ($action === 'approve') {
                // Link this approved credential to worker_services if worker enrolled in this category
                $pdo->prepare("UPDATE worker_services SET approved_cert_id = ? WHERE worker_id = ? AND category_id = ?")
                    ->execute([$id, $profile['id'], $catId]);

                // Evaluate category eligibility with evaluatingTransition = true
                $eval = $eligibilityService->evaluateCategoryEligibility((int)$profile['id'], $catId, null, true);
                $newServiceStatus = $eval['eligible'] ? 'eligible' : $eval['state'];

                $pdo->prepare("UPDATE worker_services SET status = ?, reviewed_by = ?, reviewed_at = NOW() WHERE worker_id = ? AND category_id = ?")
                    ->execute([$newServiceStatus, $adminId, $profile['id'], $catId]);
            } elseif ($action === 'reject') {
                $hasOtherApproved = (int)$pdo->query("SELECT COUNT(*) FROM worker_certifications WHERE worker_id = {$profile['id']} AND category_id = {$catId} AND status = 'approved' AND id != {$id}")->fetchColumn() > 0;
                if (!$hasOtherApproved) {
                    $pdo->prepare("UPDATE worker_services SET status = 'not_eligible', approved_cert_id = NULL, admin_notes = CONCAT(COALESCE(admin_notes, ''), '\n[Trade Credential Rejected: ', ?, ']'), reviewed_by = ?, reviewed_at = NOW() WHERE worker_id = ? AND category_id = ?")
                        ->execute([$notes, $adminId, $profile['id'], $catId]);
                }
            } elseif ($action === 'resubmit') {
                $pdo->prepare("UPDATE worker_services SET status = 'correction_needed', admin_notes = CONCAT(COALESCE(admin_notes, ''), '\n[Correction Requested: ', ?, ']'), reviewed_by = ?, reviewed_at = NOW() WHERE worker_id = ? AND category_id = ?")
                    ->execute([$notes, $adminId, $profile['id'], $catId]);
            }
        }

        if($type==='verification') {
            // Legacy approvals and previously verified workers remain grandfathered.
            $verified=($verified || $status==='approved') ? 1 : 0;
            if ($status==='approved') {
                $approvedPath=$grouped ? $found['front']['file_path'] : $target['file_path'];
                $pdo->prepare('UPDATE users SET is_verified=1 WHERE id=?')->execute([$owner]);
                $pdo->prepare('UPDATE worker_profiles SET id_document=? WHERE id=?')->execute([$approvedPath,$profile['id']]);
            }
        }
        recordAdminAudit($pdo,$adminId,$action==='resubmit'?$type.'.resubmission_requested':$type.'.'.$status,$type==='portfolio'?'portfolio_image':$type,$id,$notes!==''?$notes:null,['status'=>$target['status'],'is_verified'=>(int)$user['is_verified'],'admin_notes'=>$target['admin_notes']],['status'=>$status,'is_verified'=>$verified,'admin_notes'=>$notes!==''?$notes:null]);
        $title = match($action) {
            'resubmit' => ($type === 'certification' ? 'Trade Credential Correction Requested' : 'Identity Resubmission Requested'),
            'approve'  => ($type === 'certification' ? 'Trade Credential Approved' : ($type === 'verification' ? 'Identity Approved' : 'Portfolio Approved')),
            'reject'   => ($type === 'certification' ? 'Trade Credential Rejected' : ($type === 'verification' ? 'Identity Rejected' : 'Portfolio Rejected')),
            default    => ucfirst($type) . ' Update'
        };
        $message = match($action) {
            'resubmit' => ($type === 'certification' ? 'Correction requested for your trade credential. Reason: ' . $notes : 'Please resubmit your government ID and selfie for identity review. Reason: ' . $notes),
            'approve'  => ($type === 'certification' ? 'Your trade credential was verified and approved by an administrator.' : ($type === 'verification' ? 'Your identity submission was approved. Your worker account is verified.' : 'Your portfolio image was approved and is now visible to customers.')),
            'reject'   => 'Your ' . $type . ' submission was not approved. Reason: ' . $notes,
            default    => 'Your ' . $type . ' submission status changed.'
        };
        $pdo->prepare('INSERT INTO notifications(user_id,title,message,type) VALUES (?,?,?,?)')->execute([$owner,$title,$message,$type==='portfolio'?'portfolio':'info']);
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
