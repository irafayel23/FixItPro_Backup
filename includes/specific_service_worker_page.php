<?php
$wp = getCurrentWorkerProfile();
if (!$wp) {
    echo '<p>Worker profile unavailable.</p>';
    return;
}

$workerId = (int)$wp['id'];
$statement = $pdo->prepare('SELECT * FROM worker_specific_services WHERE worker_id=?');
$statement->execute([$workerId]);
$apps = [];
foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $application) {
    $apps[(int)$application['service_id']] = $application;
}

$statement = $pdo->prepare("SELECT wc.id,wc.cert_name,wc.status,wc.category_id,wc.credential_type,wc.issuing_body,wc.regulatory_scope,c.name AS category_name,wc.expiry_date
    FROM worker_certifications wc
    LEFT JOIN categories c ON c.id=wc.category_id
    WHERE wc.worker_id=? AND wc.status<>'archived'
    ORDER BY wc.status='approved' DESC,wc.id DESC");
$statement->execute([$workerId]);
$certs = $statement->fetchAll(PDO::FETCH_ASSOC);
$categories = $pdo->query('SELECT * FROM categories ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$categoriesById = [];
$categoriesMap = [];
foreach ($categories as $category) {
    $categoryId = (int)$category['id'];
    $categoriesById[$categoryId] = $category;
    if ((int)$category['is_active'] === 1) {
        $categoriesMap[$categoryId] = (string)$category['name'];
    }
}

$statement = $pdo->prepare("SELECT s.*,c.name AS category_name,c.icon AS category_icon
    FROM service_catalog s
    JOIN categories c ON c.id=s.category_id
    WHERE (c.is_active=1 AND s.is_active=1 AND s.available_for_new_bookings=1)
      OR EXISTS (SELECT 1 FROM worker_specific_services ws WHERE ws.worker_id=? AND ws.service_id=s.id)
    ORDER BY c.id,s.id");
$statement->execute([$workerId]);
$allCatalogServices = $statement->fetchAll(PDO::FETCH_ASSOC);
$displayCategoriesMap = $categoriesMap;
foreach ($allCatalogServices as $service) {
    $serviceId = (int)$service['id'];
    $categoryId = (int)$service['category_id'];
    if (isset($apps[$serviceId]) && !isset($displayCategoriesMap[$categoryId])) {
        $displayCategoriesMap[$categoryId] = (string)$service['category_name'];
    }
}

$certsByCategory = [];
foreach ($certs as $certItem) {
    $cCatId = (int)($certItem['category_id'] ?? 0);
    $certsByCategory[$cCatId][] = $certItem;
}
$credentialTypeLabels = [
    'tesda_nc2' => 'TESDA NC II',
    'tesda_nc3' => 'TESDA NC III',
    'prc_license' => 'PRC License',
    'denr_emb_clearance' => 'DENR EMB Clearance',
    'other_unclassified' => 'Other Work / Training Certificate',
];
$categoryCredentialMeta = [];
foreach ($categoriesMap as $catId => $catName) {
    if (in_array((int)$catId, [1, 2], true)) {
        $allowed = ['tesda_nc2', 'tesda_nc3', 'prc_license'];
        $reqText = 'Requires verified TESDA ' . $catName . ' NC II/III (or applicable PRC license). Self-declarations and unrelated trades are not accepted.';
    } elseif ((int)$catId === 6) {
        $allowed = ['tesda_nc2', 'tesda_nc3', 'denr_emb_clearance'];
        $reqText = 'Requires verified TESDA RAC Servicing NC II/III (and DENR EMB clearance where applicable).';
    } else {
        $allowed = ['tesda_nc2', 'tesda_nc3', 'other_unclassified'];
        $reqText = 'Upload TESDA NC II/III for technical services, or work/training certificates for practical-experience services.';
    }
    $categoryCredentialMeta[(int)$catId] = [
        'name' => $catName,
        'allowed' => $allowed,
        'requirement' => $reqText,
    ];
}
$eligibilitySchemaReady = workerEligibilitySchemaReady($pdo);

$policies = [
    'practical_experience' => 'Verified relevant experience, portfolio, references or training. TESDA certification is optional.',
    'technical_competency' => 'Relevant certification or equivalent documented technical competency where permitted. A self-declaration alone is insufficient.',
    'professional_authorization' => 'Applicable professional authorization and technical competency. Restricted pending external legal validation.',
];
$policyLabel = static function (array $service) use ($policies): string {
    $tradePolicy = WorkerSpecificServiceManagement::regulatedCompetencyPolicy($service);
    if ($tradePolicy !== null && ($service['qualification_class'] ?? '') === 'technical_competency') {
        return 'Requires verified TESDA ' . $tradePolicy['label'] . '. Self-declarations and unrelated trades are not accepted.';
    }
    return $policies[$service['qualification_class'] ?? ''] ?? '';
};
$referenceLabel = static function (array $service): string {
    if ($service['reference_status'] === 'pending_reference' || $service['reference_price_lower'] === null || $service['reference_price_upper'] === null) {
        return 'Starting Price unavailable — administrator range pending';
    }
    return '₱' . number_format((float)$service['reference_price_lower'], 2) . '–₱' . number_format((float)$service['reference_price_upper'], 2) . ' / ' . $service['reference_price_unit'];
};
$credentialIdsForService = static function (array $service) use ($certs): array {
    $ids = [];
    foreach ($certs as $credential) {
        if (WorkerSpecificServiceManagement::canAttachCredential($service, $credential)) {
            $ids[] = (int)$credential['id'];
        }
    }
    return $ids;
};

$serviceCredentialIds = [];
$wCounts = ['active' => 0, 'pending' => 0, 'attention' => 0, 'unapplied' => 0];
$categoryApplicationCounts = [];
$wEligCache = [];
foreach ($categoriesMap as $categoryId => $_categoryName) {
    $categoryApplicationCounts[$categoryId] = ['approved' => 0, 'pending' => 0, 'attention' => 0];
}
foreach ($allCatalogServices as $service) {
    $serviceId = (int)$service['id'];
    $categoryId = (int)$service['category_id'];
    $serviceCredentialIds[$serviceId] = $credentialIdsForService($service);
    $application = $apps[$serviceId] ?? null;
    if (!$application) {
        if ((int)$service['is_active'] === 1 && (int)$service['available_for_new_bookings'] === 1) {
            $wCounts['unapplied']++;
        }
        continue;
    }

    $eligibility = $manager->eligibility($workerId, $serviceId, true);
    $wEligCache[$serviceId] = $eligibility;
    if ($application['approval_status'] === 'pending_review') {
        $wCounts['pending']++;
        if (isset($categoryApplicationCounts[$categoryId])) {
            $categoryApplicationCounts[$categoryId]['pending']++;
        }
    } elseif ($application['approval_status'] === 'approved') {
        if ((int)$application['is_active'] === 1 && $eligibility['eligible']) {
            $wCounts['active']++;
        } else {
            $wCounts['attention']++;
        }
        if (isset($categoryApplicationCounts[$categoryId])) {
            $categoryApplicationCounts[$categoryId]['approved']++;
        }
    } else {
        $wCounts['attention']++;
        if (isset($categoryApplicationCounts[$categoryId])) {
            $categoryApplicationCounts[$categoryId]['attention']++;
        }
    }
}
$currentAppliedCount = count($apps);
$certSummary = ['approved' => 0, 'pending' => 0, 'rejected' => 0];
foreach ($certs as $credential) {
    $status = (string)($credential['status'] ?? 'pending');
    if (isset($certSummary[$status])) {
        $certSummary[$status]++;
    }
}

$categoryRequirements = [];
foreach ($categoriesMap as $categoryId => $categoryName) {
    $categoryServices = array_values(array_filter(
        $allCatalogServices,
        static fn(array $service): bool => (int)$service['category_id'] === (int)$categoryId
    ));
    $qualificationRequirements = [];
    $serviceScopes = [];
    foreach ($categoryServices as $service) {
        $qualification = $policyLabel($service);
        if ($qualification !== '' && !in_array($qualification, $qualificationRequirements, true)) {
            $qualificationRequirements[] = $qualification;
        }
        if (trim((string)$service['scope_limitations']) !== '') {
            $serviceScopes[] = ['name' => (string)$service['name'], 'scope' => (string)$service['scope_limitations']];
        }
    }
    $category = $categoriesById[$categoryId] ?? [];
    $categoryRequirements[$categoryId] = [
        'name' => $categoryName,
        'qualifications' => $qualificationRequirements,
        'permitted' => trim((string)($category['permitted_scope'] ?? '')),
        'excluded' => trim((string)($category['excluded_scope'] ?? '')),
        'serviceScopes' => $serviceScopes,
    ];
}

$appliedServicesByCategory = [];
foreach ($displayCategoriesMap as $categoryId => $_categoryName) {
    $appliedServicesByCategory[$categoryId] = [];
}
foreach ($allCatalogServices as $service) {
    $serviceId = (int)$service['id'];
    $categoryId = (int)$service['category_id'];
    if (isset($apps[$serviceId]) && isset($appliedServicesByCategory[$categoryId])) {
        $appliedServicesByCategory[$categoryId][] = $service;
    }
}

?>
<style>
#serviceDirectory{display:flex;flex-direction:column;gap:1rem}
#serviceDirectory [hidden],#serviceApplicationBuilder [hidden]{display:none!important}
.spec-builder-card{padding:1.25rem;margin:0;border:1px solid var(--border)}
.service-wizard-header{display:flex;align-items:flex-start;justify-content:space-between;gap:1rem;flex-wrap:wrap;margin-bottom:1rem}
.service-wizard-header h2{margin:0 0 .25rem;font-family:var(--font-display,'Wix Madefor Display',sans-serif);font-size:1.22rem;letter-spacing:-.02em}
.service-wizard-header p{margin:0;color:var(--text-secondary);font-size:.9rem}
.service-wizard-step{padding:.2rem 0}
.service-wizard-step h3{margin:0 0 .35rem;font-family:var(--font-display,'Wix Madefor Display',sans-serif);font-size:1.08rem}
.service-category-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:.75rem;margin-top:.85rem}
.wizard-category-card{display:flex;flex-direction:column;align-items:flex-start;gap:.45rem;min-height:112px;padding:.95rem;text-align:left;background:var(--bg-card);border:1px solid var(--border);border-radius:var(--radius-md);color:var(--text-primary);cursor:pointer;transition:border-color .15s ease,background-color .15s ease,transform .15s ease}
@media (hover:hover) and (pointer:fine){.wizard-category-card:hover{border-color:var(--color-primary);transform:translateY(-1px)}}
.wizard-category-card:focus-visible{border-color:var(--color-primary);outline:2px solid var(--color-primary);outline-offset:2px}
.wizard-category-card[aria-pressed="true"]{border:2px solid var(--color-primary);background:var(--color-primary-subtle)}
.wizard-category-name{font-family:var(--font-display,'Wix Madefor Display',sans-serif);font-weight:700;font-size:.96rem;line-height:1.35}
.wizard-category-counts{font-size:.77rem;line-height:1.45;color:var(--text-secondary);font-variant-numeric:tabular-nums}
.service-wizard-progress{display:flex;gap:.45rem;margin:.5rem 0 1rem}
.service-wizard-progress span{flex:1;padding:.45rem .6rem;border-bottom:2px solid var(--border);font-size:.78rem;color:var(--text-muted)}
.service-wizard-progress span[aria-current="step"]{border-color:var(--color-primary);color:var(--color-primary-text);font-weight:700}
.wizard-requirements{padding:1rem;border:1px solid var(--border);border-radius:var(--radius-md);background:var(--bg-secondary);margin-bottom:1rem}
.wizard-requirements h3{margin:0 0 .65rem;font-size:1.05rem}
.wizard-requirement-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:.8rem}
.wizard-requirement-item{min-width:0;padding:.75rem;border:1px solid var(--border);border-radius:var(--radius-sm);background:var(--bg-card)}
.wizard-requirement-item strong{display:block;margin-bottom:.3rem;font-size:.83rem}
.wizard-requirement-item p,.wizard-requirement-item ul{margin:0;color:var(--text-secondary);font-size:.83rem;line-height:1.5}
.wizard-requirement-item ul{padding-left:1.1rem}
.wizard-service-list{display:grid;gap:.55rem}
.wizard-service-choice{display:flex;align-items:flex-start;gap:.65rem;min-width:0;padding:.8rem;border:1px solid var(--border);border-radius:var(--radius-md);background:var(--bg-card);cursor:pointer}
.wizard-service-choice:has(input:checked){border-color:var(--color-primary);background:var(--color-primary-subtle)}
.wizard-service-choice input{flex:0 0 auto;margin-top:.2rem}
.wizard-service-choice strong{display:block;overflow-wrap:anywhere}
.wizard-service-choice small{display:block;margin-top:.2rem;color:var(--text-secondary);line-height:1.45}
.wizard-service-choice .badge{margin-top:.4rem;display:inline-flex}
.wizard-selected-services{display:grid;gap:.7rem}
.wizard-service-detail{border:1px solid var(--border);border-radius:var(--radius-md);background:var(--bg-card);overflow:hidden}
.wizard-service-detail>summary{display:flex;align-items:center;justify-content:space-between;gap:.6rem;flex-wrap:wrap;padding:.8rem;cursor:pointer;font-weight:700}
.wizard-service-detail-body{padding:.85rem;border-top:1px solid var(--border)}
.wizard-service-detail-body p{margin:.25rem 0 .7rem;color:var(--text-secondary);font-size:.84rem;line-height:1.5}
.wizard-service-detail-body .form-group{margin-bottom:.75rem}
.wizard-price-range{font-size:.82rem!important;color:var(--text-secondary)!important;font-variant-numeric:tabular-nums}
.wizard-credential-list{display:grid;gap:.4rem;max-height:220px;overflow:auto;padding:.6rem;border:1px solid var(--border);border-radius:var(--radius-sm);background:var(--bg-secondary)}
.wizard-credential-option{display:flex;align-items:flex-start;gap:.5rem;padding:.45rem;border-radius:var(--radius-sm);cursor:pointer}
.wizard-credential-option span{min-width:0;overflow-wrap:anywhere;font-size:.85rem}
.wizard-credential-option small{display:block;color:var(--text-muted);font-size:.75rem;font-variant-numeric:tabular-nums}
.service-wizard-actions{display:flex;align-items:center;justify-content:space-between;gap:.6rem;padding-top:.85rem;margin-top:1rem;border-top:1px solid var(--border);background:var(--bg-card)}
.service-wizard-action-group{display:flex;gap:.5rem}
.service-wizard-actions .btn{min-height:44px}
.spec-service-filter{display:flex;align-items:center;gap:.65rem;flex-wrap:wrap;padding:.85rem 1rem;border:1px solid var(--border);border-radius:var(--radius-md);background:var(--bg-card)}
.spec-service-filter input{flex:1 1 220px;min-width:0}
.spec-service-filter-buttons{display:flex;flex-wrap:wrap;gap:.35rem}
.spec-svc-category{min-width:0}
.spec-svc-cat-heading{margin:.5rem 0 .6rem;font-family:var(--font-display,'Wix Madefor Display',sans-serif);font-size:1.08rem}
.spec-applied-service{margin-bottom:.55rem;padding:.9rem 1.05rem;font-variant-numeric:tabular-nums}
.spec-applied-service>summary{display:flex;align-items:center;justify-content:space-between;gap:.75rem;flex-wrap:wrap;cursor:pointer}
.spec-applied-service .spec-service-actions{display:flex;align-items:flex-end;gap:.5rem;flex-wrap:wrap;margin-top:.65rem}
.spec-applied-service .spec-price-only-form{display:flex;align-items:flex-end;gap:.5rem;flex-wrap:wrap}
.spec-applied-service .spec-price-only-form label{font-size:.82rem}
.spec-svc-empty{padding:1rem;border:1px dashed var(--border);border-radius:var(--radius-md);color:var(--text-secondary)}
@media(max-width:900px){.service-category-grid{grid-template-columns:repeat(3,minmax(0,1fr))}}
@media(max-width:767px){
  .service-category-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:.55rem}
  .wizard-category-card{min-height:104px;padding:.75rem}
  .wizard-requirement-grid{grid-template-columns:1fr}
  .service-wizard-actions{position:fixed;left:0;right:0;bottom:calc(64px + env(safe-area-inset-bottom,0px));z-index:1001;padding:.65rem 1rem;background:var(--bg-card);box-shadow:0 -8px 24px rgba(15,23,42,.14);border-top:1px solid var(--border)}
  .service-wizard-actions .btn{min-height:44px}
  body.service-wizard-open{padding-bottom:calc(158px + env(safe-area-inset-bottom,0px))!important}
}
@media(max-width:390px){
  .spec-service-filter-buttons{width:100%}
  .spec-service-filter-buttons .btn{flex:1 1 auto}
  .service-wizard-actions{padding-left:.65rem;padding-right:.65rem}
  .service-wizard-actions .btn{padding:.55rem .65rem;font-size:.84rem}
}
</style>

<section class="card" style="padding:1rem;margin-bottom:1rem;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:.75rem;" aria-label="Service application readiness">
  <div style="display:flex;flex-wrap:wrap;gap:.5rem;align-items:center;">
    <span class="badge badge-success"><?= $wCounts['active'] ?> Active &amp; Bookable</span>
    <span class="badge badge-warning"><?= $wCounts['pending'] ?> Pending Review</span>
    <span class="badge badge-danger"><?= $wCounts['attention'] ?> Needs Action</span>
    <span class="badge badge-neutral"><?= $wCounts['unapplied'] ?> Available to apply</span>
    <span style="color:var(--text-muted);font-size:.82rem;">· Credentials: <?= $certSummary['approved'] ?> approved, <?= $certSummary['pending'] ?> pending</span>
  </div>
  <button type="button" class="btn btn-outline btn-sm" onclick="const d=document.getElementById('category-credentials');if(d){d.open=true;d.scrollIntoView({behavior:'smooth',block:'start'});}">Manage Category Credentials</button>
</section>

<details class="card p6-disclosure" id="category-credentials" style="margin-bottom:1rem;">
  <summary style="font-weight:700;">Category Trade Credentials <span class="badge badge-neutral tabular-nums" id="totalCategoryCredCount" style="margin-left:.4rem;"><?= count($certs) ?> uploaded</span></summary>
  <p class="form-text" style="margin:.45rem 0 .85rem;">Upload supporting trade credentials directly for each service category below. Each category only accepts its designated credential types and immediately unlocks them inside your service applications.</p>
  <div class="form-grid-2" style="gap:.85rem;">
    <?php foreach ($categoryCredentialMeta as $catId => $meta):
      $catCerts = $certsByCategory[$catId] ?? [];
    ?>
    <article class="card" data-cat-cred-card="<?= (int)$catId ?>" style="padding:.85rem;background:var(--bg-secondary);border:1px solid var(--border);margin:0;">
      <div style="display:flex;align-items:center;justify-content:space-between;gap:.5rem;margin-bottom:.35rem;">
        <strong style="font-size:.95rem;color:var(--text-primary);"><?= e($meta['name']) ?></strong>
        <span class="badge <?= $catCerts ? 'badge-success' : 'badge-neutral' ?> tabular-nums" data-cat-cred-badge="<?= (int)$catId ?>"><?= count($catCerts) ?> uploaded</span>
      </div>
      <p class="form-text" style="margin:0 0 .6rem;font-size:.78rem;line-height:1.4;"><?= e($meta['requirement']) ?></p>
      <div data-cat-cred-list="<?= (int)$catId ?>" style="display:flex;flex-direction:column;gap:.35rem;margin-bottom:.65rem;">
        <?php if (!$catCerts): ?>
        <p class="form-text" data-cat-cred-empty style="margin:0;font-size:.78rem;">No credentials uploaded for <?= e($meta['name']) ?> yet.</p>
        <?php else: foreach ($catCerts as $cc): ?>
        <div data-cert-row="<?= (int)$cc['id'] ?>" style="display:flex;align-items:center;justify-content:space-between;gap:.5rem;padding:.4rem .55rem;border-radius:8px;background:var(--bg-card);border:1px solid var(--border);font-size:.8rem;">
          <a href="<?= e(BASE_URL . '/api/serve_document.php?type=certification&id=' . (int)$cc['id']) ?>" target="_blank" style="font-weight:600;color:var(--text-primary);text-decoration:none;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= e($cc['cert_name']) ?></a>
          <span class="badge <?= $cc['status']==='approved'?'badge-success':($cc['status']==='rejected'?'badge-danger':'badge-warning') ?>"><?= e(ucfirst($cc['status'])) ?></span>
        </div>
        <?php endforeach; endif; ?>
      </div>
      <details class="p6-disclosure" style="padding:.45rem .6rem;background:var(--bg-card);">
        <summary style="font-size:.82rem;font-weight:700;min-height:32px;">+ Upload for <?= e($meta['name']) ?></summary>
        <form class="js-cat-cred-form" method="post" enctype="multipart/form-data" action="<?= e(BASE_URL) ?>/api/worker_credentials.php" data-category-id="<?= (int)$catId ?>" style="display:grid;gap:.5rem;margin-top:.55rem;">
          <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
          <input type="hidden" name="category_id" value="<?= (int)$catId ?>">
          <?php if ($eligibilitySchemaReady): ?>
          <div>
            <label for="cat_cred_type_<?= (int)$catId ?>" style="font-size:.78rem;font-weight:600;display:block;margin-bottom:.2rem;">Designated Credential Type *</label>
            <select id="cat_cred_type_<?= (int)$catId ?>" name="credential_type" class="form-control" required>
              <option value="">Choose a credential</option>
              <?php foreach ($meta['allowed'] as $typeKey): ?>
              <option value="<?= e($typeKey) ?>"><?= e($credentialTypeLabels[$typeKey] ?? $typeKey) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <?php endif; ?>
          <div>
            <label style="display:block;margin-bottom:.5rem;">Certificate title (required for trade-specific TESDA certificates)
              <input name="cert_name" class="form-control" maxlength="150" placeholder="Qualification as printed on the document">
            </label>
            <label for="cat_cred_file_<?= (int)$catId ?>" style="font-size:.78rem;font-weight:600;display:block;margin-bottom:.2rem;">Certificate File (JPG, PNG, PDF · max 5MB) *</label>
            <input id="cat_cred_file_<?= (int)$catId ?>" type="file" name="certificate" class="form-control" accept="image/jpeg,image/png,application/pdf" required>
          </div>
          <p class="form-error js-cat-cred-error" hidden style="margin:0;font-size:.78rem;color:var(--color-danger);"></p>
          <button type="submit" class="btn btn-primary btn-sm">Upload Credential</button>
        </form>
      </details>
    </article>
    <?php endforeach; ?>
  </div>
</details>

<div style="display:flex;align-items:center;justify-content:space-between;gap:.75rem;flex-wrap:wrap;margin:1.25rem 0 .75rem;">
  <div>
    <h2 style="margin:0;font-size:1.18rem;">My Services</h2>
    <p style="margin:.2rem 0 0;color:var(--text-muted);font-size:.86rem;">Your approved, pending, and needs-revision services. Apply for additional services when you're ready.</p>
  </div>
  <button type="button" class="btn btn-primary" id="openServiceBuilder">+ Apply for Services</button>
</div>

<div id="serviceDirectory">
  <section class="card spec-builder-card" id="serviceApplicationBuilder" aria-labelledby="multiAppBuilderTitle" hidden>
    <div class="service-wizard-header">
      <div>
        <h2 id="multiAppBuilderTitle">Apply for services</h2>
        <p>Choose a category, review its requirements, then add service-specific prices and evidence.</p>
        <p id="wizardDraftStatus" class="form-text" role="status" hidden></p>
      </div>
      <span class="badge badge-neutral" id="builderSelectedCount" aria-live="polite">0 services selected</span>
    </div>
    <div class="service-wizard-progress" aria-label="Application steps">
      <span data-wizard-progress="1" aria-current="step">1 · Category</span>
      <span data-wizard-progress="2">2 · Services</span>
      <span data-wizard-progress="3">3 · Rates &amp; evidence</span>
    </div>

    <form method="post" id="multiServiceBuilderForm">
      <input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>">
      <input type="hidden" name="service_action" value="batch_submit">

      <div class="service-wizard-step" id="wizardStep1" data-wizard-step="1">
        <h3>Choose a category</h3>
        <p class="form-text" style="margin:0;">Approved and pending counts show your existing applications in each category.</p>
        <div class="service-category-grid" id="wizardCategoryGrid">
          <?php foreach ($categoriesMap as $categoryId => $categoryName):
            $counts = $categoryApplicationCounts[$categoryId] ?? ['approved' => 0, 'pending' => 0, 'attention' => 0];
          ?>
          <button type="button" class="wizard-category-card" data-wizard-category="<?= (int)$categoryId ?>" aria-pressed="false">
            <span class="wizard-category-name"><?= e($categoryName) ?></span>
            <span class="wizard-category-counts">
              <?= (int)$counts['approved'] ?> approved · <?= (int)$counts['pending'] ?> pending
              <?php if ($counts['attention'] > 0): ?> · <?= (int)$counts['attention'] ?> needs revision<?php endif ?>
            </span>
          </button>
          <?php endforeach ?>
        </div>
        <p id="wizardStep1Message" class="form-text" role="status" aria-live="polite"></p>
      </div>

      <div class="service-wizard-step" id="wizardStep2" data-wizard-step="2" hidden>
        <div class="wizard-requirements" id="wizardRequirementCard" aria-live="polite">
          <h3 id="wizardRequirementTitle"></h3>
          <div class="wizard-requirement-grid">
            <div class="wizard-requirement-item">
              <strong>Required licenses, certificates or trade proof</strong>
              <ul id="wizardQualificationRequirements"></ul>
            </div>
            <div class="wizard-requirement-item">
              <strong>Tools and work evidence</strong>
              <p>For each service, describe relevant work and the tools or equipment you use. Add supporting documents in the next step; a self-declaration alone does not establish a qualification.</p>
            </div>
            <div class="wizard-requirement-item">
              <strong>Permitted work</strong>
              <p id="wizardPermittedScope"></p>
            </div>
            <div class="wizard-requirement-item">
              <strong>Statutory and service scope restrictions</strong>
              <p id="wizardExcludedScope"></p>
              <ul id="wizardServiceScopes"></ul>
            </div>
          </div>
        </div>
        <h3 id="wizardServiceListTitle">Available services</h3>
        <p class="form-text" style="margin:.2rem 0 .65rem;">Select one or more unapplied services in this category. Every service is reviewed separately.</p>
        <div class="wizard-service-list" id="builderServiceList">
          <?php foreach ($allCatalogServices as $service):
            $serviceId = (int)$service['id'];
            if (isset($apps[$serviceId]) || (int)$service['is_active'] !== 1 || (int)$service['available_for_new_bookings'] !== 1) {
                continue;
            }
            $isRegulated = WorkerSpecificServiceManagement::isServiceRestrictedForRollout($pdo, $service);
            $rangePending = $service['reference_status'] === 'pending_reference'
                || $service['reference_price_lower'] === null
                || $service['reference_price_upper'] === null;
            $disabled = $isRegulated || $rangePending;
            $disabledReason = $isRegulated
                ? 'Professional authorization review is still required'
                : ($rangePending ? 'Approved labor range is not configured yet' : '');
            $credentialIds = $serviceCredentialIds[$serviceId] ?? [];
          ?>
          <label class="wizard-service-choice" data-builder-cat="<?= (int)$service['category_id'] ?>">
            <input type="checkbox" class="builder-svc-check" name="service_ids[]" value="<?= $serviceId ?>"
              data-sid="<?= $serviceId ?>"
              data-cat-id="<?= (int)$service['category_id'] ?>"
              data-credential-ids="<?= e(json_encode($credentialIds, JSON_THROW_ON_ERROR)) ?>"
              <?= $disabled ? 'disabled' : '' ?>>
            <span style="flex:1;min-width:0;">
              <strong><?= e($service['name']) ?></strong>
              <small><?= e($service['description']) ?></small>
              <span class="badge <?= $isRegulated ? 'badge-warning' : 'badge-neutral' ?>"><?= e($policyLabel($service)) ?></span>
              <?php if ($service['scope_limitations'] !== ''): ?><small><strong>Scope:</strong> <?= e($service['scope_limitations']) ?></small><?php endif ?>
              <?php if ($disabledReason !== ''): ?><small class="form-text"><?= e($disabledReason) ?>. <?= e($referenceLabel($service)) ?></small><?php endif ?>
            </span>
          </label>
          <?php endforeach ?>
        </div>
        <p id="wizardStep2Message" class="form-text" role="status" aria-live="polite"></p>
      </div>

      <div class="service-wizard-step" id="wizardStep3" data-wizard-step="3" hidden>
        <h3>Set rates and provide evidence</h3>
        <p class="form-text" style="margin:.2rem 0 .75rem;">Set a starting price inside each approved labor range, then describe your evidence for each selected service.</p>
        <fieldset style="margin:0 0 1rem;">
          <legend style="font-size:.92rem;font-weight:700;">Supporting credentials and certificates</legend>
          <p class="form-text" style="margin:.15rem 0 .55rem;">Select existing credentials for this category below, or upload a new one right here without losing your progress.</p>
          <div class="wizard-credential-list" id="builderSharedCredentialList">
            <?php foreach ($certs as $credential): ?>
            <label class="wizard-credential-option" data-credential-id="<?= (int)$credential['id'] ?>" hidden>
              <input type="checkbox" name="shared_credentials[]" value="<?= (int)$credential['id'] ?>">
              <span>
                <strong><?= e($credential['cert_name']) ?></strong>
                <small><?= e($credential['category_name'] ?: 'General / Any category') ?> · <?= e(ucfirst($credential['status'])) ?><?= $credential['expiry_date'] ? ' · Exp: ' . e($credential['expiry_date']) : '' ?></small>
              </span>
            </label>
            <?php endforeach ?>
          </div>
          <p id="wizardCredentialEmpty" class="form-text" role="status" hidden>No uploaded document matches the selected service requirements yet. Use the upload box below to add one now.</p>
          <details class="p6-disclosure" id="wizardInlineUploadPanel" style="margin-top:.65rem;background:var(--bg-secondary);">
            <summary style="font-size:.86rem;font-weight:700;">+ Upload credential for <span id="wizardUploadCatName">this category</span></summary>
            <p id="wizardUploadCatReq" class="form-text" style="margin:.35rem 0 .6rem;font-size:.8rem;"></p>
            <div class="form-grid-2" style="gap:.6rem;align-items:end;">
              <?php if ($eligibilitySchemaReady): ?>
              <div>
                <label for="wizardUploadType" style="font-size:.8rem;font-weight:600;display:block;margin-bottom:.2rem;">Designated Credential Type *</label>
                <select id="wizardUploadType" class="form-control">
                  <option value="">Choose a credential</option>
                </select>
              </div>
              <?php endif; ?>
              <div>
                <label for="wizardCertificateTitle">Certificate title (required for trade-specific TESDA certificates)</label>
                <input id="wizardCertificateTitle" class="form-control" maxlength="150" placeholder="Qualification as printed on the document">
                <label for="wizardUploadFile" style="font-size:.8rem;font-weight:600;display:block;margin-bottom:.2rem;">Certificate File (JPG, PNG, PDF · max 5MB) *</label>
                <input id="wizardUploadFile" type="file" class="form-control" accept="image/jpeg,image/png,application/pdf">
              </div>
            </div>
            <p id="wizardUploadError" class="form-text" role="alert" hidden style="color:var(--color-danger);margin:.45rem 0 0;"></p>
            <div style="display:flex;justify-content:flex-end;margin-top:.65rem;">
              <button type="button" class="btn btn-primary btn-sm" id="wizardUploadBtn">Upload &amp; Attach Now</button>
            </div>
          </details>
          <div id="builderCredentialAssignments" hidden></div>
        </fieldset>
        <div class="wizard-selected-services" id="builderSelectedServices" aria-live="polite"></div>
        <p id="wizardCredentialValidation" class="alert alert-warning" role="alert" hidden></p>
      </div>

      <div class="service-wizard-actions" id="serviceWizardActions">
        <div class="service-wizard-action-group">
          <button type="button" class="btn btn-ghost" id="wizardClose">Close</button>
          <button type="button" class="btn btn-ghost" id="wizardBack" hidden>Back</button>
        </div>
        <div class="service-wizard-action-group">
          <button type="button" class="btn btn-primary" id="wizardNext">Next</button>
          <button type="submit" class="btn btn-primary" id="btnBatchSubmit" hidden>Submit Application</button>
        </div>
      </div>
    </form>

    <?php foreach ($allCatalogServices as $service):
      $serviceId = (int)$service['id'];
      if (isset($apps[$serviceId]) || (int)$service['is_active'] !== 1 || (int)$service['available_for_new_bookings'] !== 1) {
          continue;
      }
    ?>
    <template id="builderEvidenceTemplate-<?= $serviceId ?>">
      <details class="wizard-service-detail" data-sid="<?= $serviceId ?>">
        <summary>
          <span><?= e($service['name']) ?></span>
          <span class="badge badge-neutral"><?= e($referenceLabel($service)) ?></span>
        </summary>
        <div class="wizard-service-detail-body">
          <div class="form-group">
            <label for="builderPrice-<?= $serviceId ?>">Starting price (₱ / <?= e($service['reference_price_unit']) ?>)</label>
            <input class="form-control wizard-price-input" id="builderPrice-<?= $serviceId ?>" name="starting_prices[<?= $serviceId ?>]" type="number" inputmode="decimal" step="0.01" min="<?= e((string)$service['reference_price_lower']) ?>" max="<?= e((string)$service['reference_price_upper']) ?>" required placeholder="Enter a price within the approved range">
            <input type="hidden" name="starting_price_units[<?= $serviceId ?>]" value="<?= e((string)$service['reference_price_unit']) ?>">
            <p class="wizard-price-range">Approved Labor Range: ₱<?= number_format((float)$service['reference_price_lower'], 2) ?>–₱<?= number_format((float)$service['reference_price_upper'], 2) ?> / <?= e($service['reference_price_unit']) ?>. This is a mandatory bound for your starting price.</p>
          </div>
          <details class="wizard-evidence-accordion">
            <summary>Qualification and work evidence</summary>
            <div style="padding:.65rem 0 .2rem;">
              <p><strong>Requirement:</strong> <?= e($policyLabel($service)) ?></p>
              <p><strong>Service:</strong> <?= e($service['description']) ?></p>
              <p><strong>Scope restrictions:</strong> <?= e($service['scope_limitations']) ?></p>
              <div class="form-group" style="margin:0;">
                <label for="builderEvidenceSummary-<?= $serviceId ?>">Describe relevant work, tools and evidence</label>
                <textarea class="form-control" id="builderEvidenceSummary-<?= $serviceId ?>" name="evidence_summaries[<?= $serviceId ?>]" rows="3" maxlength="2000" required placeholder="Describe related work and the tools or equipment you use."></textarea>
                <small class="form-text">Your selected supporting documents will be linked only when they match this service.</small>
              </div>
              <p class="wizard-service-credential-error form-text" role="status" aria-live="polite"></p>
            </div>
          </details>
        </div>
      </details>
    </template>
    <?php endforeach ?>
  </section>

  <div class="spec-service-filter" aria-label="Filter your service applications">
    <label for="specSvcFilterInput" class="sr-only">Search your services</label>
    <input type="search" id="specSvcFilterInput" class="form-control" placeholder="Search your services or categories..." autocomplete="off">
    <div class="spec-service-filter-buttons" role="group" aria-label="Filter by service status">
      <button type="button" class="btn btn-sm btn-primary spec-svc-filter-btn" data-filter="all">All (<?= $currentAppliedCount ?>)</button>
      <button type="button" class="btn btn-sm btn-ghost spec-svc-filter-btn" data-filter="active">Approved</button>
      <button type="button" class="btn btn-sm btn-ghost spec-svc-filter-btn" data-filter="pending">Pending</button>
      <button type="button" class="btn btn-sm btn-ghost spec-svc-filter-btn" data-filter="attention">Needs Revision</button>
    </div>
  </div>

  <?php if ($currentAppliedCount === 0): ?>
  <p class="spec-svc-empty">You haven't applied for any specific services yet. Choose <strong>Apply for Services</strong> to get started.</p>
  <?php endif ?>

  <?php $focusSid = (int)($_GET['service'] ?? 0); ?>
  <?php foreach ($displayCategoriesMap as $categoryId => $categoryName): ?>
    <?php if (empty($appliedServicesByCategory[$categoryId])) continue; ?>
    <section class="spec-svc-category" data-spec-category="<?= (int)$categoryId ?>">
      <h2 class="spec-svc-cat-heading"><?= e($categoryName) ?></h2>
      <?php foreach ($appliedServicesByCategory[$categoryId] as $service):
        $serviceId = (int)$service['id'];
        $application = $apps[$serviceId];
        $eligibility = $wEligCache[$serviceId] ?? ['eligible' => false, 'reason' => 'Review your service eligibility.'];
        $applicationStatus = (string)$application['approval_status'];
        $catalogAvailable = (int)$service['is_active'] === 1 && (int)$service['available_for_new_bookings'] === 1;
        $isActive = $applicationStatus === 'approved' && (int)($application['is_active'] ?? 0) === 1;
        $isRuntimeEligible = $isActive && !empty($eligibility['eligible']);
        $filterState = $applicationStatus === 'pending_review' ? 'pending' : ($isRuntimeEligible ? 'active' : 'attention');
        $badgeClass = $applicationStatus === 'approved'
            ? ($isRuntimeEligible ? 'badge-success' : ($isActive ? 'badge-warning' : 'badge-neutral'))
            : ($applicationStatus === 'pending_review' ? 'badge-warning' : 'badge-danger');
        $badgeText = $applicationStatus === 'approved'
            ? ($isActive ? ($isRuntimeEligible ? 'Approved · Active' : 'Approved · Needs Action') : 'Approved · Inactive')
            : ($applicationStatus === 'pending_review' ? 'Pending Review' : 'Needs Revision');
      ?>
      <details class="card spec-applied-service" id="service-<?= $serviceId ?>" data-spec-status="<?= e($filterState) ?>" data-spec-text="<?= e(strtolower($service['name'] . ' ' . $categoryName . ' ' . $badgeText)) ?>"<?= $focusSid === $serviceId ? ' open' : '' ?>>
        <summary>
          <strong><?= e($service['name']) ?></strong>
          <span style="display:inline-flex;align-items:center;gap:.5rem;flex-wrap:wrap;">
            <?php if ($application['starting_price'] !== null): ?><span style="font-size:.85rem;color:var(--text-secondary);">₱<?= number_format((float)$application['starting_price'], 2) ?> / <?= e($application['starting_price_unit']) ?></span><?php endif ?>
            <span class="badge <?= $badgeClass ?>"><?= e($badgeText) ?></span>
          </span>
        </summary>
        <div style="margin-top:.75rem;font-size:.9rem;">
          <p style="margin:0 0 .35rem;"><?= e($service['description']) ?></p>
          <p style="margin:0 0 .35rem;"><strong>Scope:</strong> <?= e($service['scope_limitations']) ?></p>
          <p style="margin:0 0 .35rem;"><strong>Requirement:</strong> <?= e($policyLabel($service)) ?></p>
          <p style="margin:0 0 .65rem;color:var(--text-secondary);"><?= e($referenceLabel($service)) ?>. Starting prices must remain within the approved labor range.</p>
          <div class="alert <?= $isRuntimeEligible ? 'alert-success' : 'alert-warning' ?>" style="margin:.5rem 0;">
            <?= e((string)$eligibility['reason']) ?>
            <?php if (!empty($application['review_notes'])): ?><br><small><strong>Reviewer note:</strong> <?= e($application['review_notes']) ?></small><?php endif ?>
          </div>
          <div class="spec-service-actions">
            <?php if ($applicationStatus !== 'pending_review' && $catalogAvailable): ?>
            <button type="button" class="btn btn-primary btn-sm js-open-spec-edit"
              data-sid="<?= $serviceId ?>"
              data-name="<?= e($service['name']) ?>"
              data-policy="<?= e($policyLabel($service)) ?>"
              data-credential-ids="<?= e(json_encode($serviceCredentialIds[$serviceId] ?? [], JSON_THROW_ON_ERROR)) ?>"
              data-price="<?= e((string)($application['starting_price'] ?? '')) ?>"
              data-unit="<?= e((string)($service['reference_price_unit'] ?? 'Job')) ?>"
              data-min="<?= e((string)($service['reference_price_lower'] ?? '')) ?>"
              data-max="<?= e((string)($service['reference_price_upper'] ?? '')) ?>"
              data-approved="<?= $applicationStatus === 'approved' ? '1' : '0' ?>"
              data-applied="1"
              data-summary="<?= e((string)($application['evidence_summary'] ?? '')) ?>">
              <?= $applicationStatus === 'approved' ? 'Update qualification evidence' : 'Edit application' ?>
            </button>
            <?php else: ?>
            <span class="badge <?= $applicationStatus === 'pending_review' ? 'badge-warning' : 'badge-neutral' ?>"><?= $applicationStatus === 'pending_review' ? 'Application awaiting administrator review' : 'Catalog unavailable for changes' ?></span>
            <?php endif ?>

            <?php if ($applicationStatus === 'approved' && $catalogAvailable && $service['reference_status'] !== 'pending_reference' && $service['reference_price_lower'] !== null && $service['reference_price_upper'] !== null): ?>
            <form method="post" class="spec-price-only-form">
              <input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>">
              <input type="hidden" name="service_id" value="<?= $serviceId ?>">
              <input type="hidden" name="service_action" value="price_only">
              <label>Starting Price (₱ / <?= e($service['reference_price_unit']) ?>)
                <input class="form-control" type="number" name="starting_price" inputmode="decimal" step="0.01" min="<?= e((string)$service['reference_price_lower']) ?>" max="<?= e((string)$service['reference_price_upper']) ?>" value="<?= e((string)$application['starting_price']) ?>" required style="max-width:9rem;">
              </label>
              <button class="btn btn-secondary btn-sm" type="submit">Save price</button>
            </form>
            <?php endif ?>

            <?php if ($applicationStatus === 'approved' && ((int)$application['is_active'] === 1 || $catalogAvailable)): ?>
            <form method="post" style="display:inline;">
              <input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>">
              <input type="hidden" name="service_id" value="<?= $serviceId ?>">
              <input type="hidden" name="service_action" value="activation">
              <input type="hidden" name="active" value="<?= $application['is_active'] ? '0' : '1' ?>">
              <button class="btn <?= $application['is_active'] ? 'btn-outline' : 'btn-secondary' ?> btn-sm" type="submit"><?= $application['is_active'] ? 'Deactivate' : 'Activate' ?> Service</button>
            </form>
            <?php endif ?>
          </div>
        </div>
      </details>
      <?php endforeach ?>
    </section>
  <?php endforeach ?>
</div>

<div class="spec-modal-backdrop" id="specEditModal" hidden role="dialog" aria-modal="true" aria-labelledby="specEditModalTitle">
  <div class="spec-modal-card">
    <div style="display:flex;align-items:center;justify-content:space-between;gap:.75rem;margin-bottom:.85rem;">
      <h3 id="specEditModalTitle" style="margin:0;font-size:1.12rem;">Edit Service Application</h3>
      <button type="button" class="btn btn-ghost btn-sm" id="specEditCloseBtn" aria-label="Close modal">✕</button>
    </div>
    <form method="post" id="specContextualEditForm">
      <input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>">
      <input type="hidden" name="service_action" value="submit">
      <input type="hidden" name="service_id" id="ctxEditSid" value="">
      <div class="form-group">
        <label for="ctxEditPrice">Starting price (PHP)</label>
        <input class="form-control" id="ctxEditPrice" name="starting_price" type="number" inputmode="decimal" step="0.01" required>
      </div>
      <div class="form-group">
        <label for="ctxEditUnit">Price unit</label>
        <input class="form-control" id="ctxEditUnit" name="starting_price_unit" maxlength="80" required readonly>
      </div>
      <div class="form-group">
        <label for="ctxEditSummary">Describe your relevant evidence</label>
        <textarea class="form-control" id="ctxEditSummary" name="evidence_summary" rows="3" maxlength="2000" required></textarea>
      </div>
      <p id="ctxEditRequirement" class="form-text" style="margin:0 0 .65rem;"></p>
      <fieldset style="margin-bottom:.85rem;">
        <legend style="font-size:.9rem;font-weight:600;">Supporting documents for this service</legend>
        <div id="ctxEditCreds" style="display:grid;gap:.35rem;">
          <?php foreach ($certs as $credential): ?>
          <label class="ctx-cred-option" data-credential-id="<?= (int)$credential['id'] ?>" style="display:flex;align-items:center;gap:.45rem;font-size:.88rem;">
            <input type="checkbox" name="credentials[]" value="<?= (int)$credential['id'] ?>">
            <span><?= e($credential['cert_name'] . ' — ' . $credential['status']) ?></span>
          </label>
          <?php endforeach ?>
        </div>
        <p id="ctxEditNoCredentials" class="form-text" hidden>No uploaded document currently matches this service. <a href="#category-credentials" onclick="document.getElementById('specEditModal').hidden=true;const d=document.getElementById('category-credentials');if(d)d.open=true;">Upload supporting evidence in Category Trade Credentials</a>.</p>
      </fieldset>
      <p style="font-size:.82rem;color:var(--text-muted);margin:0 0 .85rem;">Changing qualification evidence requires a fresh review and deactivates this service until approved. Use Save price on the service card for a price-only change.</p>
      <div style="display:flex;justify-content:flex-end;gap:.5rem;">
        <button type="button" class="btn btn-ghost" id="specEditCancelBtn" style="border:1px solid var(--border);">Cancel</button>
        <button class="btn btn-primary" type="submit">Submit for service review</button>
      </div>
    </form>
  </div>
</div>

<script>
(() => {
  const credentialsPanel = document.getElementById('category-credentials');
  if (credentialsPanel && window.location.hash === '#category-credentials') {
    credentialsPanel.open = true;
    const category = new URLSearchParams(window.location.search).get('category');
    const target = Array.from(credentialsPanel.querySelectorAll('.js-cat-cred-form'))
      .find(form => form.dataset.categoryId === category)?.closest('details');
    if (target) target.open = true;
    (target || credentialsPanel).scrollIntoView({block:'start'});
  }
  const builder = document.getElementById('serviceApplicationBuilder');
  const builderForm = document.getElementById('multiServiceBuilderForm');
  if (!builder || !builderForm) return;

  const stepPanels = Array.from(builder.querySelectorAll('[data-wizard-step]'));
  const progressItems = Array.from(builder.querySelectorAll('[data-wizard-progress]'));
  const categoryCards = Array.from(builder.querySelectorAll('.wizard-category-card'));
  const serviceChecks = Array.from(builder.querySelectorAll('.builder-svc-check'));
  const serviceList = document.getElementById('builderServiceList');
  const selectedServices = document.getElementById('builderSelectedServices');
  const credentialOptions = Array.from(builder.querySelectorAll('.wizard-credential-option'));
  const credentialAssignments = document.getElementById('builderCredentialAssignments');
  const emptyCredentialMessage = document.getElementById('wizardCredentialEmpty');
  const credentialValidation = document.getElementById('wizardCredentialValidation');
  const countBadge = document.getElementById('builderSelectedCount');
  const draftKey = 'fixitpro-service-application-draft-<?= $workerId ?>';
  const requirementData = <?= json_encode($categoryRequirements, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;
  const categoryCredentialMeta = <?= json_encode($categoryCredentialMeta, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;
  const credentialTypeLabels = <?= json_encode($credentialTypeLabels, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;
  const credentialUploadUrl = <?= json_encode(BASE_URL . '/api/worker_credentials.php', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;
  const csrfTokenValue = <?= json_encode(csrf(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;
  const sharedCredentialList = document.getElementById('builderSharedCredentialList');
  const wizardUploadCatName = document.getElementById('wizardUploadCatName');
  const wizardUploadCatReq = document.getElementById('wizardUploadCatReq');
  const wizardUploadType = document.getElementById('wizardUploadType');
  const wizardUploadFile = document.getElementById('wizardUploadFile');
  const wizardUploadError = document.getElementById('wizardUploadError');
  const wizardUploadBtn = document.getElementById('wizardUploadBtn');
  const wizardInlineUploadPanel = document.getElementById('wizardInlineUploadPanel');
  const completedServiceIds = <?= json_encode($batchSuccessfulIds, JSON_THROW_ON_ERROR) ?>.map(String);
  let currentStep = 1;
  let activeCategoryId = '';
  let categoryDrafts = {};
  let filterStatus = 'all';
  let filterQuery = '';

  const selectedChecks = () => serviceChecks.filter(check => check.checked);
  const selectedCredentialIds = () => credentialOptions
    .filter(option => !option.hidden && option.querySelector('input')?.checked)
    .map(option => option.dataset.credentialId);

  function showStep(step) {
    currentStep = step;
    stepPanels.forEach(panel => { panel.hidden = panel.dataset.wizardStep !== String(step); });
    progressItems.forEach(item => {
      if (item.dataset.wizardProgress === String(step)) item.setAttribute('aria-current', 'step');
      else item.removeAttribute('aria-current');
    });
    document.getElementById('wizardClose').hidden = step !== 1;
    document.getElementById('wizardBack').hidden = step === 1;
    document.getElementById('wizardNext').hidden = step === 3;
    document.getElementById('btnBatchSubmit').hidden = step !== 3;
    if (step === 1) document.getElementById('wizardNext').disabled = !activeCategoryId;
  }

  function readCategoryRequirements(categoryId) {
    const data = requirementData[categoryId];
    if (!data) return;
    document.getElementById('wizardRequirementTitle').textContent = data.name + ' requirements';
    const qualificationList = document.getElementById('wizardQualificationRequirements');
    qualificationList.replaceChildren();
    const qualifications = data.qualifications.length ? data.qualifications : ['No additional category-level license is specified; review each service card for its exact qualification prompt.'];
    qualifications.forEach(text => {
      const item = document.createElement('li');
      item.textContent = text;
      qualificationList.appendChild(item);
    });
    document.getElementById('wizardPermittedScope').textContent = data.permitted || 'Review each service description for the work included in its approved catalog scope.';
    document.getElementById('wizardExcludedScope').textContent = data.excluded || 'Do not offer work outside the listed service scope or any applicable legal authorization.';
    const serviceScopeList = document.getElementById('wizardServiceScopes');
    serviceScopeList.replaceChildren();
    data.serviceScopes.forEach(item => {
      const listItem = document.createElement('li');
      const name = document.createElement('strong');
      name.textContent = item.name + ': ';
      listItem.append(name, document.createTextNode(item.scope));
      serviceScopeList.appendChild(listItem);
    });
  }

  function collectDraft() {
    const prices = {};
    const summaries = {};
    selectedServices.querySelectorAll('.wizard-service-detail').forEach(detail => {
      const serviceId = detail.dataset.sid;
      prices[serviceId] = detail.querySelector('.wizard-price-input')?.value || '';
      summaries[serviceId] = detail.querySelector('textarea[name^="evidence_summaries"]')?.value || '';
    });
    return {
      ids: selectedChecks().map(check => check.value),
      prices,
      summaries,
      credentials: selectedCredentialIds(),
    };
  }

  function reportDraftStorageFailure(message, error) {
    console.error(message, error);
    const status = document.getElementById('wizardDraftStatus');
    if (status) {
      status.hidden = false;
      status.textContent = 'This browser could not save your application draft. Keep this page open until you submit.';
    }
  }

  function saveDraft() {
    if (!activeCategoryId || builder.hidden) return;
    categoryDrafts[activeCategoryId] = collectDraft();
    try {
      localStorage.setItem(draftKey, JSON.stringify({version: 3, categories: categoryDrafts}));
    } catch (error) {
      reportDraftStorageFailure('Unable to save the service application draft.', error);
    }
  }

  function syncCredentialAssignments() {
    credentialAssignments.replaceChildren();
    const selected = selectedChecks();
    const eligibleUnion = new Set();
    selected.forEach(check => {
      JSON.parse(check.dataset.credentialIds || '[]').forEach(id => eligibleUnion.add(String(id)));
    });
    credentialOptions.forEach(option => {
      const id = option.dataset.credentialId || '';
      const input = option.querySelector('input');
      const visible = eligibleUnion.has(id);
      option.hidden = !visible;
      if (input) {
        input.disabled = !visible;
        if (!visible) input.checked = false;
      }
    });
    const chosenIds = new Set(selectedCredentialIds());

    let everyServiceHasCredential = selected.length > 0;
    selected.forEach(check => {
      const serviceId = check.dataset.sid;
      const eligibleIds = new Set(JSON.parse(check.dataset.credentialIds || '[]').map(String));
      const matchingIds = Array.from(chosenIds).filter(id => eligibleIds.has(id));
      const detail = selectedServices.querySelector(`.wizard-service-detail[data-sid="${serviceId}"]`);
      const error = detail?.querySelector('.wizard-service-credential-error');
      if (error) error.textContent = matchingIds.length ? '' : 'Select at least one matching credential above for this service.';
      if (!matchingIds.length) everyServiceHasCredential = false;
      matchingIds.forEach(id => {
        const hiddenInput = document.createElement('input');
        hiddenInput.type = 'hidden';
        hiddenInput.name = `credentials[${serviceId}][]`;
        hiddenInput.value = id;
        credentialAssignments.appendChild(hiddenInput);
      });
    });

    const hasMatchingCredential = eligibleUnion.size > 0;
    if (emptyCredentialMessage) emptyCredentialMessage.hidden = hasMatchingCredential || credentialOptions.length === 0;
    const submitButton = document.getElementById('btnBatchSubmit');
    submitButton.disabled = selected.length === 0 || !everyServiceHasCredential;
    if (credentialValidation) {
      credentialValidation.hidden = selected.length === 0 || everyServiceHasCredential;
      credentialValidation.textContent = hasMatchingCredential
        ? 'Select at least one matching credential for each selected service.'
        : 'No uploaded credential matches the selected services. Upload supporting evidence before submitting.';
    }
  }

  function syncSelectedServices() {
    const draft = categoryDrafts[activeCategoryId] || {};
    const selected = selectedChecks();
    if (countBadge) countBadge.textContent = selected.length + ' service' + (selected.length === 1 ? '' : 's') + ' selected';
    selectedServices.replaceChildren();
    selected.forEach(check => {
      const template = document.getElementById('builderEvidenceTemplate-' + check.dataset.sid);
      const detail = template?.content?.firstElementChild?.cloneNode(true);
      if (!detail) return;
      const savedPrice = draft.prices?.[check.dataset.sid];
      const savedSummary = draft.summaries?.[check.dataset.sid];
      if (typeof savedPrice === 'string') detail.querySelector('.wizard-price-input').value = savedPrice;
      if (typeof savedSummary === 'string') detail.querySelector('textarea[name^="evidence_summaries"]').value = savedSummary;
      selectedServices.appendChild(detail);
    });
    credentialOptions.forEach(option => {
      const input = option.querySelector('input');
      if (input) input.checked = Array.isArray(draft.credentials) && draft.credentials.map(String).includes(option.dataset.credentialId);
    });
    syncCredentialAssignments();
  }

  function restoreCategoryDraft(categoryId) {
    serviceChecks.forEach(check => { check.checked = false; });
    const draft = categoryDrafts[categoryId] || {};
    const ids = new Set(Array.isArray(draft.ids) ? draft.ids.map(String) : []);
    serviceChecks.forEach(check => {
      if (check.dataset.catId === categoryId && !check.disabled && ids.has(check.value)) check.checked = true;
    });
    syncSelectedServices();
  }

  function chooseCategory(categoryId) {
    if (activeCategoryId && activeCategoryId !== categoryId) saveDraft();
    activeCategoryId = categoryId;
    categoryCards.forEach(card => card.setAttribute('aria-pressed', card.dataset.wizardCategory === categoryId ? 'true' : 'false'));
    document.getElementById('wizardNext').disabled = !categoryId;
  }

  function certificateHint(categoryId) {
    return ({1:'Plumbing NC II',2:'Electrical Installation and Maintenance NC II',6:'RAC Servicing NC II'})[categoryId] || 'Qualification as printed on the document';
  }

  function syncWizardUploadForCategory(categoryId) {
    const meta = categoryCredentialMeta[String(categoryId)] || categoryCredentialMeta[Number(categoryId)] || null;
    document.getElementById('wizardCertificateTitle').value = '';
    document.getElementById('wizardCertificateTitle').placeholder = certificateHint(categoryId);
    wizardUploadFile.value = '';
    if (wizardUploadCatName) wizardUploadCatName.textContent = meta ? meta.name : 'this category';
    if (wizardUploadCatReq) wizardUploadCatReq.textContent = meta ? meta.requirement : '';
    if (wizardUploadType && meta) {
      wizardUploadType.innerHTML = '<option value="">Choose a credential</option>';
      (meta.allowed || []).forEach(typeKey => {
        const opt = document.createElement('option');
        opt.value = typeKey;
        opt.textContent = credentialTypeLabels[typeKey] || typeKey;
        wizardUploadType.appendChild(opt);
      });
    }
    if (wizardUploadError) { wizardUploadError.hidden = true; wizardUploadError.textContent = ''; }
  }

  function registerUploadedCredential(cred, matchingServiceIds, autoCheck) {
    const idStr = String(cred.id);
    const matchSet = new Set((matchingServiceIds || []).map(String));
    serviceChecks.forEach(check => {
      if (matchSet.has(String(check.dataset.sid || check.value))) {
        const list = JSON.parse(check.dataset.credentialIds || '[]').map(String);
        if (!list.includes(idStr)) {
          list.push(idStr);
          check.dataset.credentialIds = JSON.stringify(list);
        }
      }
    });
    const existing = sharedCredentialList?.querySelector(`[data-credential-id="${idStr}"]`);
    if (existing) {
      if (autoCheck) existing.querySelector('input').checked = true;
      existing.querySelector('strong').textContent = cred.cert_name;
    }
    if (sharedCredentialList && !existing) {
      const label = document.createElement('label');
      label.className = 'wizard-credential-option';
      label.dataset.credentialId = idStr;
      const input = document.createElement('input');
      input.type = 'checkbox';
      input.name = 'shared_credentials[]';
      input.value = idStr;
      if (autoCheck) input.checked = true;
      const span = document.createElement('span');
      const strong = document.createElement('strong');
      strong.textContent = cred.cert_name || 'Credential';
      const small = document.createElement('small');
      const statusText = (cred.status || 'pending').charAt(0).toUpperCase() + (cred.status || 'pending').slice(1);
      small.textContent = (cred.category_name || 'General') + ' · ' + statusText + (cred.expiry_date ? ' · Exp: ' + cred.expiry_date : '');
      span.append(strong, small);
      label.append(input, span);
      sharedCredentialList.prepend(label);
      credentialOptions.push(label);
    }
    const catList = document.querySelector(`[data-cat-cred-list="${cred.category_id}"]`);
    const previousRow = catList?.querySelector(`[data-cert-row="${idStr}"]`);
    if (previousRow) {
      previousRow.querySelector('a').textContent = cred.cert_name;
      syncCredentialAssignments();
      saveDraft();
      return;
    }
    if (catList) {
      catList.querySelector('[data-cat-cred-empty]')?.remove();
      const row = document.createElement('div');
      row.dataset.certRow = idStr;
      row.style.cssText = 'display:flex;align-items:center;justify-content:space-between;gap:.5rem;padding:.4rem .55rem;border-radius:8px;background:var(--bg-card);border:1px solid var(--border);font-size:.8rem;';
      const link = document.createElement('a');
      link.href = cred.view_url || '#';
      link.target = '_blank';
      link.style.cssText = 'font-weight:600;color:var(--text-primary);text-decoration:none;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;';
      link.textContent = cred.cert_name || 'Credential';
      const badge = document.createElement('span');
      badge.className = 'badge badge-warning';
      badge.textContent = cred.status === 'approved' ? 'Approved' : 'Pending';
      row.append(link, badge);
      catList.prepend(row);
    }
    const catBadge = document.querySelector(`[data-cat-cred-badge="${cred.category_id}"]`);
    if (catBadge) {
      const nextCount = (parseInt(catBadge.textContent, 10) || 0) + 1;
      catBadge.textContent = nextCount + ' uploaded';
      catBadge.className = 'badge badge-success tabular-nums';
    }
    const totalBadge = document.getElementById('totalCategoryCredCount');
    if (totalBadge) {
      const nextTotal = (parseInt(totalBadge.textContent, 10) || 0) + 1;
      totalBadge.textContent = nextTotal + ' uploaded';
    }
    syncCredentialAssignments();
    saveDraft();
  }

  async function uploadCategoryCredential({ categoryId, credentialType, titleInput, fileInput, errorEl, submitBtn, autoCheck }) {
    if (errorEl) { errorEl.hidden = true; errorEl.textContent = ''; }
    if (!categoryId) {
      if (errorEl) { errorEl.textContent = 'Please select a category first.'; errorEl.hidden = false; }
      return false;
    }
    if (credentialType !== null && !credentialType) {
      if (errorEl) { errorEl.textContent = 'Please choose a designated credential type for this category.'; errorEl.hidden = false; }
      return false;
    }
    if (['1','2','6'].includes(String(categoryId)) && credentialType?.startsWith('tesda_') && !titleInput.value.trim()) {
      errorEl.textContent = 'Enter the qualification title printed on the TESDA certificate.';
      errorEl.hidden = false;
      titleInput.focus();
      return false;
    }
    if (!fileInput || !fileInput.files || !fileInput.files.length) {
      if (errorEl) { errorEl.textContent = 'Please choose a JPG, PNG, or PDF certificate file.'; errorEl.hidden = false; }
      return false;
    }
    if (fileInput.files[0].size > 5 * 1024 * 1024) {
      errorEl.textContent = 'Choose a file of 5 MB or less.';
      errorEl.hidden = false;
      return false;
    }
    const origText = submitBtn ? submitBtn.textContent : '';
    if (submitBtn) { submitBtn.disabled = true; submitBtn.textContent = 'Uploading…'; }
    try {
      const fd = new FormData();
      fd.append('csrf_token', csrfTokenValue);
      fd.append('category_id', String(categoryId));
      if (credentialType) fd.append('credential_type', credentialType);
      fd.append('cert_name', titleInput.value.trim());
      fd.append('certificate', fileInput.files[0]);
      const resp = await fetch(credentialUploadUrl, { method: 'POST', body: fd, credentials: 'same-origin' });
      const data = await resp.json().catch(() => ({error: 'Upload response unavailable. Refresh and check your credentials before retrying.'}));
      if (!resp.ok || !data.success || !data.credential) {
        throw new Error(data.error || 'Could not upload credential.');
      }
      registerUploadedCredential(data.credential, data.matching_service_ids || [], autoCheck);
      fileInput.value = '';
      titleInput.value = '';
      if (typeof window.FixItToast?.show === 'function') {
        window.FixItToast.show({ type: 'success', title: 'Credential uploaded', message: data.message || 'Ready to attach to your application.' });
      }
      return true;
    } catch (err) {
      if (errorEl) { errorEl.textContent = err.message || 'Upload failed. Please try again.'; errorEl.hidden = false; }
      return false;
    } finally {
      if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = origText; }
    }
  }

  wizardUploadBtn?.addEventListener('click', async () => {
    const ok = await uploadCategoryCredential({
      categoryId: activeCategoryId,
      credentialType: wizardUploadType ? wizardUploadType.value : null,
      titleInput: document.getElementById('wizardCertificateTitle'),
      fileInput: wizardUploadFile,
      errorEl: wizardUploadError,
      submitBtn: wizardUploadBtn,
      autoCheck: true,
    });
    if (ok && wizardInlineUploadPanel) wizardInlineUploadPanel.open = false;
  });

  document.querySelectorAll('.js-cat-cred-form').forEach(form => {
    form.querySelector('input[name="cert_name"]').placeholder = certificateHint(form.dataset.categoryId);
    form.addEventListener('submit', async event => {
      event.preventDefault();
      const catId = form.dataset.categoryId || '';
      const typeSelect = form.querySelector('select[name="credential_type"]');
      const fileInput = form.querySelector('input[type="file"]');
      const errEl = form.querySelector('.js-cat-cred-error');
      const btn = form.querySelector('button[type="submit"]');
      const ok = await uploadCategoryCredential({
        categoryId: catId,
        credentialType: typeSelect ? typeSelect.value : null,
        titleInput: form.querySelector('input[name="cert_name"]'),
        fileInput,
        errorEl: errEl,
        submitBtn: btn,
        autoCheck: String(catId) === String(activeCategoryId),
      });
      if (ok) {
        if (typeSelect) typeSelect.value = '';
        const det = form.closest('details');
        if (det) det.open = false;
      }
    });
  });

  function applyServiceCategory() {
    serviceList.querySelectorAll('[data-builder-cat]').forEach(label => {
      label.hidden = label.dataset.builderCat !== activeCategoryId;
    });
    syncWizardUploadForCategory(activeCategoryId);
    readCategoryRequirements(activeCategoryId);
    restoreCategoryDraft(activeCategoryId);
    const hasServices = Array.from(serviceList.querySelectorAll('[data-builder-cat]')).some(label => label.dataset.builderCat === activeCategoryId);
    document.getElementById('wizardStep2Message').textContent = hasServices
      ? ''
      : 'There are no unapplied services available in this category right now.';
  }

  function openBuilder() {
    builder.hidden = false;
    document.body.classList.add('service-wizard-open');
    showStep(1);
    builder.scrollIntoView({behavior: 'smooth', block: 'start'});
    categoryCards[0]?.focus({preventScroll: true});
  }

  function closeBuilder() {
    saveDraft();
    builder.hidden = true;
    document.body.classList.remove('service-wizard-open');
  }

  function normalizeDraft(value) {
    const source = value && typeof value === 'object' && !Array.isArray(value) ? value : {};
    const prices = {};
    const summaries = {};
    const credentials = new Set(Array.isArray(source.credentials) ? source.credentials.map(String).filter(id => /^\d+$/.test(id)) : []);
    const sourcePrices = source.prices && typeof source.prices === 'object' && !Array.isArray(source.prices) ? source.prices : {};
    Object.keys(sourcePrices).forEach(id => {
      if (/^\d+$/.test(id) && typeof sourcePrices[id] === 'string') prices[id] = sourcePrices[id];
    });
    const sourceSummaries = source.summaries && typeof source.summaries === 'object' && !Array.isArray(source.summaries) ? source.summaries : {};
    Object.keys(sourceSummaries).forEach(id => {
      if (/^\d+$/.test(id) && typeof sourceSummaries[id] === 'string') summaries[id] = sourceSummaries[id];
    });
    const perService = source.perService && typeof source.perService === 'object' && !Array.isArray(source.perService) ? source.perService : {};
    Object.keys(perService).forEach(id => {
      const item = perService[id];
      if (!/^\d+$/.test(id) || !item || typeof item !== 'object') return;
      if (typeof item.summary === 'string') summaries[id] = item.summary;
      if (Array.isArray(item.credentials)) item.credentials.map(String).filter(credentialId => /^\d+$/.test(credentialId)).forEach(credentialId => credentials.add(credentialId));
    });
    return {
      ids: Array.isArray(source.ids) ? source.ids.map(String).filter(id => /^\d+$/.test(id)) : [],
      prices,
      summaries,
      credentials: Array.from(credentials),
    };
  }

  try {
    const stored = JSON.parse(localStorage.getItem(draftKey) || 'null');
    if (stored?.categories && typeof stored.categories === 'object' && !Array.isArray(stored.categories)) {
      Object.keys(stored.categories).forEach(categoryId => {
        if (requirementData[categoryId]) categoryDrafts[categoryId] = normalizeDraft(stored.categories[categoryId]);
      });
    } else if (stored && Array.isArray(stored.ids)) {
      stored.ids.forEach(id => {
        const check = serviceChecks.find(item => item.value === String(id));
        if (!check) return;
        const categoryId = check.dataset.catId;
        const draft = categoryDrafts[categoryId] || normalizeDraft({});
        const serviceId = check.value;
        if (!draft.ids.includes(serviceId)) draft.ids.push(serviceId);
        if (stored.prices && typeof stored.prices[serviceId] === 'string') draft.prices[serviceId] = stored.prices[serviceId];
        const oldEvidence = stored.perService && stored.perService[serviceId];
        if (oldEvidence && typeof oldEvidence === 'object') {
          if (typeof oldEvidence.summary === 'string') draft.summaries[serviceId] = oldEvidence.summary;
          if (Array.isArray(oldEvidence.credentials)) oldEvidence.credentials.map(String).filter(credentialId => /^\d+$/.test(credentialId)).forEach(credentialId => {
            if (!draft.credentials.includes(credentialId)) draft.credentials.push(credentialId);
          });
        }
        categoryDrafts[categoryId] = draft;
      });
    }
  } catch (error) {
    reportDraftStorageFailure('Unable to read the saved service application draft.', error);
    categoryDrafts = {};
  }
  completedServiceIds.forEach(serviceId => {
    Object.values(categoryDrafts).forEach(draft => {
      draft.ids = (draft.ids || []).filter(id => String(id) !== serviceId);
      if (draft.prices) delete draft.prices[serviceId];
      if (draft.summaries) delete draft.summaries[serviceId];
    });
  });
  <?php if (($_GET['submitted'] ?? '') === '1' && filter_var($_GET['category'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])): ?>
  delete categoryDrafts['<?= (int)$_GET['category'] ?>'];
  <?php endif ?>
  try {
    localStorage.setItem(draftKey, JSON.stringify({version: 3, categories: categoryDrafts}));
  } catch (error) {
    reportDraftStorageFailure('Unable to update the service application draft.', error);
  }

  document.getElementById('openServiceBuilder')?.addEventListener('click', openBuilder);
  document.getElementById('wizardClose')?.addEventListener('click', closeBuilder);
  document.getElementById('wizardBack')?.addEventListener('click', () => {
    if (currentStep === 2) showStep(1);
    else if (currentStep === 3) showStep(2);
  });
  categoryCards.forEach(card => card.addEventListener('click', () => chooseCategory(card.dataset.wizardCategory || '')));
  document.getElementById('wizardNext')?.addEventListener('click', () => {
    if (currentStep === 1) {
      if (!activeCategoryId) {
        document.getElementById('wizardStep1Message').textContent = 'Choose a category to continue.';
        return;
      }
      applyServiceCategory();
      showStep(2);
      return;
    }
    if (currentStep === 2) {
      if (!selectedChecks().length) {
        document.getElementById('wizardStep2Message').textContent = 'Select at least one available service to continue.';
        return;
      }
      syncSelectedServices();
      showStep(3);
    }
  });
  serviceChecks.forEach(check => check.addEventListener('change', () => {
    syncSelectedServices();
    saveDraft();
  }));
  builderForm.addEventListener('input', event => {
    if (event.target.matches('.wizard-price-input, textarea, input[name="shared_credentials[]"]')) {
      syncCredentialAssignments();
      saveDraft();
    }
  });
  builderForm.addEventListener('change', event => {
    if (event.target.matches('.wizard-price-input, textarea, input[name="shared_credentials[]"]')) {
      syncCredentialAssignments();
      saveDraft();
    }
  });
  builderForm.addEventListener('submit', event => {
    syncCredentialAssignments();
    if (selectedChecks().length === 0 || document.getElementById('btnBatchSubmit').disabled) {
      event.preventDefault();
      showStep(3);
      credentialValidation.hidden = false;
      credentialValidation.scrollIntoView({behavior: 'smooth', block: 'center'});
    }
  });

  const modal = document.getElementById('specEditModal');
  const modalTitle = document.getElementById('specEditModalTitle');
  const ctxSid = document.getElementById('ctxEditSid');
  const ctxPrice = document.getElementById('ctxEditPrice');
  const ctxUnit = document.getElementById('ctxEditUnit');
  const ctxSummary = document.getElementById('ctxEditSummary');
  const ctxRequirement = document.getElementById('ctxEditRequirement');
  const ctxNoCredentials = document.getElementById('ctxEditNoCredentials');
  function closeModal() { if (modal) modal.hidden = true; }
  document.getElementById('specEditCloseBtn')?.addEventListener('click', closeModal);
  document.getElementById('specEditCancelBtn')?.addEventListener('click', closeModal);
  modal?.addEventListener('click', event => { if (event.target === modal) closeModal(); });
  document.querySelectorAll('.js-open-spec-edit').forEach(button => {
    button.addEventListener('click', () => {
      if (button.dataset.applied !== '1') {
        openBuilder();
        return;
      }
      if (modalTitle) modalTitle.textContent = 'Edit: ' + (button.dataset.name || 'Service Application');
      if (ctxSid) ctxSid.value = button.dataset.sid || '';
      if (ctxPrice) {
        ctxPrice.value = button.dataset.price || '';
        ctxPrice.readOnly = button.dataset.approved === '1';
        ctxPrice.min = button.dataset.min || '0.01';
        ctxPrice.max = button.dataset.max || '';
      }
      if (ctxUnit) ctxUnit.value = button.dataset.unit || 'Job';
      if (ctxSummary) ctxSummary.value = button.dataset.summary || '';
      if (ctxRequirement) ctxRequirement.textContent = button.dataset.policy || '';
      const allowedCredentialIds = new Set(JSON.parse(button.dataset.credentialIds || '[]').map(String));
      document.querySelectorAll('#ctxEditCreds .ctx-cred-option').forEach(option => {
        const allowed = allowedCredentialIds.has(option.dataset.credentialId || '');
        option.hidden = !allowed;
        const checkbox = option.querySelector('input[type="checkbox"]');
        if (checkbox) {
          checkbox.disabled = !allowed;
          checkbox.checked = false;
        }
      });
      if (ctxNoCredentials) ctxNoCredentials.hidden = allowedCredentialIds.size > 0;
      if (modal) modal.hidden = false;
      ctxPrice?.focus();
    });
  });

  const searchInput = document.getElementById('specSvcFilterInput');
  const filterButtons = Array.from(document.querySelectorAll('.spec-svc-filter-btn'));
  function applyFilters() {
    document.querySelectorAll('.spec-applied-service').forEach(card => {
      const statusMatch = filterStatus === 'all' || card.dataset.specStatus === filterStatus;
      const textMatch = !filterQuery || (card.dataset.specText || '').includes(filterQuery);
      card.hidden = !(statusMatch && textMatch);
    });
    document.querySelectorAll('.spec-svc-category').forEach(category => {
      category.hidden = !Array.from(category.querySelectorAll('.spec-applied-service')).some(card => !card.hidden);
    });
  }
  filterButtons.forEach(button => button.addEventListener('click', () => {
    filterStatus = button.dataset.filter || 'all';
    filterButtons.forEach(item => {
      const active = item === button;
      item.classList.toggle('btn-primary', active);
      item.classList.toggle('btn-ghost', !active);
    });
    applyFilters();
  }));
  searchInput?.addEventListener('input', () => {
    filterQuery = (searchInput.value || '').trim().toLowerCase();
    applyFilters();
  });
  showStep(1);
})();
</script>
