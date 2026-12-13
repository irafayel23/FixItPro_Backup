<?php
require_once __DIR__ . '/includes/auth.php';
redirectIfLoggedIn();

$pdo = getDB();
require_once __DIR__ . '/includes/classes/SpecificQuoteReviewService.php';
$pubRev = SpecificQuoteReviewService::publishedWorkerReviewSql($pdo);
$pubRevR = SpecificQuoteReviewService::publishedWorkerReviewSql($pdo, 'r');
$specificCutover = BookingPricing::specificQuoteEnabled($pdo);
$bookingEntryPath = $specificCutover ? '/customer/discover.php' : '/customer/book.php';
$categories = $pdo->query('SELECT * FROM categories WHERE is_active=1 ORDER BY id')->fetchAll();
$services = $pdo->query('SELECT s.id,s.name,s.category_id FROM service_catalog s JOIN categories c ON c.id=s.category_id WHERE s.is_active=1 AND s.available_for_new_bookings=1 AND c.is_active=1 ORDER BY c.id,s.name')->fetchAll();
$stats = ['categories'=>count($categories),'services'=>count($services),'coverage'=>'Bacolod City'];

require_once __DIR__ . '/includes/classes/WorkerSpecificServiceManagement.php';
$specificMgr = new WorkerSpecificServiceManagement($pdo);
$rawFeatured = $specificMgr->ready() ? $pdo->query("SELECT u.id,wp.id AS profile_id,u.name,u.avatar,wp.bio,wp.is_available,wp.accepts_advance_booking,
    COALESCE((SELECT ROUND(AVG(r.rating),1) FROM reviews r WHERE r.worker_id=u.id AND {$pubRevR}),wp.avg_rating) AS avg_rating,
    (SELECT COUNT(*) FROM reviews WHERE worker_id=u.id AND {$pubRev}) AS review_count
    FROM users u JOIN worker_profiles wp ON wp.user_id=u.id
    WHERE u.role='worker' AND u.is_active=1 AND u.is_verified=1 AND u.email_verified_at IS NOT NULL
      AND (wp.is_available=1 OR COALESCE(wp.accepts_advance_booking,1)=1)
      AND EXISTS(SELECT 1 FROM worker_specific_services ws WHERE ws.worker_id=wp.id AND ws.approval_status='approved' AND ws.is_active=1)
    ORDER BY review_count DESC,avg_rating DESC,u.id LIMIT 30")->fetchAll(PDO::FETCH_ASSOC) : [];
$featuredWorkers=[];
$svcLookup=$specificMgr->ready()?$pdo->prepare("SELECT sc.id,sc.name,sc.reference_price_unit,ws.starting_price FROM worker_specific_services ws JOIN service_catalog sc ON sc.id=ws.service_id AND sc.is_active=1 AND sc.available_for_new_bookings=1 JOIN categories c ON c.id=sc.category_id AND c.is_active=1 WHERE ws.worker_id=? AND ws.approval_status='approved' AND ws.is_active=1 ORDER BY sc.name"):null;
foreach($rawFeatured as $candidate){
    $svcLookup->execute([(int)$candidate['profile_id']]);$eligible=[];
    foreach($svcLookup->fetchAll(PDO::FETCH_ASSOC) as $service)if($specificMgr->eligibility((int)$candidate['profile_id'],(int)$service['id'],true)['eligible'])$eligible[]=$service;
    if(!$eligible)continue;
    $candidate['services_names']=implode(', ',array_column($eligible,'name'));
    $candidate['eligible_services']=$eligible;
    $candidate['default_service_id']=(int)$eligible[0]['id'];
    $featuredWorkers[]=$candidate;
    if(count($featuredWorkers)>=6)break;
}
$categoryDescriptions=[
 'Plumbing'=>'Plumbing repairs, declogging, leak repairs and toilet installation.',
 'Electrical'=>'Electrical repairs, wiring, outlets, switches and lighting installation.',
 'House Cleaning'=>'General and deep cleaning for residential spaces.',
 'Carpentry'=>'Carpentry repairs, doors, windows, ceilings and furniture assembly.',
 'Painting'=>'Interior painting, exterior painting and waterproofing.',
 'Refrigeration & Air Conditioning'=>'Aircon cleaning, repair, installation and refrigerator repair.',
 'Gardening'=>'Garden and lawn maintenance and full yard cleanup.',
 'Moving'=>'Moving assistance, packing and unpacking services.',
];

$demoModeSetting = $_SERVER['FIXITPRO_DEMO_MODE'] ?? getenv('FIXITPRO_DEMO_MODE');
$isDemoMode = filter_var($demoModeSetting, FILTER_VALIDATE_BOOLEAN);

$pageTitle       = 'Find Skilled Workers';
$pageDescription = 'Discover qualified local workers through location-based recommendations, compare your options, and request a quotation for your household service needs.';
include __DIR__ . '/includes/header.php';
?>

<!-- ── Hero ─────────────────────────────────────────────────── -->
<main class="landing-page" id="main-content" tabindex="-1">
<section class="hero" id="home">
  <div class="hero-bg">
    <div class="hero-orb hero-orb-1"></div>
    <div class="hero-orb hero-orb-2"></div>
    <div class="hero-orb hero-orb-3"></div>
  </div>
  <div class="container">
    <div class="hero-layout">
      <div class="hero-content animate-up">
        <div class="service-area"><?= svgIcon('pin', 16) ?> Bacolod City</div>
        <h1>Find a <span>skilled worker</span> near you</h1>
        <p class="hero-sub">Choose a home service, compare local workers and book a time that works for you.</p>
        <form class="search-bar" action="<?= BASE_URL . $bookingEntryPath ?>" method="GET" id="heroSearchForm" onsubmit="return validateHeroSearch(this)">
          <label class="sr-only" for="heroServiceSelect">Select a service</label>
          <select name="<?= $specificCutover ? 'services' : 'category' ?>" id="heroServiceSelect" class="form-control">
            <option value="">All services</option>
            <?php if ($specificCutover): foreach ($categories as $cat): ?>
              <optgroup label="<?= e($cat['name']) ?>">
              <?php foreach ($services as $service): if ((int)$service['category_id'] !== (int)$cat['id']) continue; ?>
                <option value="<?= (int)$service['id'] ?>"><?= e($service['name']) ?></option>
              <?php endforeach; ?>
              </optgroup>
            <?php endforeach; else: foreach ($categories as $cat): ?>
              <option value="<?= (int)$cat['id'] ?>"><?= e($cat['name']) ?></option>
            <?php endforeach; endif; ?>
          </select>
          <button type="submit" class="btn btn-primary" id="btnHeroSearch" style="display:inline-flex;align-items:center;gap:6px;" aria-label="Find Workers">
            <?= svgIcon('search', 16) ?> Find Workers
          </button>
        </form>
        <p class="search-hint">Sign in to check availability and request a booking.</p>
        <div class="service-links">
          <a href="#featured-workers"><?= svgIcon('user', 16) ?> Browse workers</a>
          <a href="<?= BASE_URL ?>/register.php?role=worker"><?= svgIcon('wrench', 16) ?> Become a worker</a>
        </div>
        <div class="hero-stats">
          <?php if ($isDemoMode): ?>
          <div class="stat-item"><span class="stat-label">Sample marketplace data</span></div>
          <?php else: ?>
          <div class="stat-item"><span class="stat-num"><?= (int)$stats['categories'] ?></span><span class="stat-label">Service Categories</span></div>
          <div class="stat-item"><span class="stat-num"><?= (int)$stats['services'] ?></span><span class="stat-label">Specific Services</span></div>
          <?php endif; ?>
        </div>

      </div>

      <figure class="hero-visual">
        <img class="hero-platform-illustration" src="<?= BASE_URL ?>/assets/images/bacolod-service-network.webp" width="1536" height="1024" alt="Illustration of a customer connected with skilled workers across a conceptual Bacolod City service network." fetchpriority="high" decoding="async">
        <figcaption class="sr-only">Conceptual service network illustration; it does not show an exact city boundary or live Worker locations.</figcaption>
        <ul class="hero-highlights" aria-label="Platform capabilities">
          <li><?= svgIcon('pin', 22) ?><span>Local services</span></li>
          <li><?= svgIcon('zap', 22) ?><span>Flexible dates</span></li>
          <li><?= svgIcon('checkmark', 22) ?><span>Verified workers</span></li>
        </ul>
      </figure>
    </div>
  </div>
</section>

<!-- ── Services ─────────────────────────────────────────────── -->
<section class="section" id="services" style="background:var(--bg-secondary)">
  <div class="container">
    <div class="section-header" data-animate>
      <h2>Explore Home Services</h2>
      <p>Choose a service category, then compare eligible workers and appointment times after sign-in.</p>
    </div>
    <div class="category-grid">
      <?php foreach ($categories as $cat): ?>
      <?php $categoryServiceIds=array_map(static fn($service)=>(int)$service['id'],array_values(array_filter($services,static fn($service)=>(int)$service['category_id']===(int)$cat['id']))); ?>
      <a href="<?= BASE_URL . $bookingEntryPath ?>?<?= $specificCutover ? 'services=' . e(implode(',', $categoryServiceIds)) : 'category=' . (int)$cat['id'] ?>" class="category-card" data-animate>
        <div class="category-icon"><?= getCategoryIconSvg($cat['icon'] ?? '', 32, '', $cat['name'] ?? '') ?></div>
        <h4><?= e($cat['name']) ?></h4>
        <p><?= e($categoryDescriptions[$cat['name']] ?? $cat['description'] ?? '') ?></p>
      </a>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- ── Featured Workers ─────────────────────────────────────── -->
<section class="section" id="featured-workers">
  <div class="container">
    <div class="section-header" data-animate>
      <h2>Meet Verified Skilled Workers</h2>
      <p>Compare local worker profiles in Bacolod City. Check service eligibility and appointment availability before requesting a booking.</p>
    </div>
    
    <div class="worker-card-grid" id="featuredWorkerGrid">
      <?php if (!empty($featuredWorkers)): ?>
        <?php foreach ($featuredWorkers as $fw): ?>
        <?php
        $fwAvatar = null;
        if (!empty($fw['avatar'])) {
            $av = $fw['avatar'];
            if (str_starts_with($av, 'http://') || str_starts_with($av, 'https://')) {
                $fwAvatar = $av;
            } elseif (str_starts_with($av, 'assets/')) {
                $fwAvatar = BASE_URL . '/' . $av;
            } else {
                $fwAvatar = BASE_URL . '/assets/uploads/avatars/' . $av;
            }
        }
        ?>
        <div class="worker-explore-card" data-animate>
          <div style="display:flex;align-items:center;gap:1rem;margin-bottom:1rem;">
            <div class="text-xl" style="width:52px;height:52px;border-radius:50%;background:var(--color-primary);color:#fff;font-weight:700;display:flex;align-items:center;justify-content:center;flex-shrink:0;overflow:hidden;border:1px solid var(--border);">
              <?php if ($fwAvatar): ?>
              <img src="<?= e($fwAvatar) ?>" alt="<?= e($fw['name']) ?>" width="52" height="52" loading="lazy" decoding="async" style="width:100%;height:100%;object-fit:cover;">
              <?php else: ?>
              <?= strtoupper(substr($fw['name'], 0, 1)) ?>
              <?php endif; ?>
            </div>
            <div style="flex:1;min-width:0;">
              <h4 class="text-lg" style="margin:0;display:flex;align-items:center;gap:6px;">
                <?= e($fw['name']) ?>
                <span class="badge badge-success text-xs" title="Verified Pro" style="padding:2px 6px;"><?= svgIcon('checkmark', 12) ?> Verified</span>
              </h4>
              <div class="text-sm" style="color:var(--text-muted);display:flex;align-items:center;gap:6px;margin-top:2px;">
                <?php if ((int)($fw['review_count'] ?? 0) > 0): ?>
                  <span class="worker-rating-text" style="display:flex;align-items:center;gap:3px;">
                    <?= svgIcon('star', 13) ?> <?= number_format($fw['avg_rating'], 1) ?>
                  </span>
                  <span>•</span>
                  <span><?= (int)$fw['review_count'] ?> <?= (int)$fw['review_count'] === 1 ? 'review' : 'reviews' ?></span>
                <?php else: ?>
                  <span>No reviews yet</span>
                <?php endif; ?>
                <span>•</span>
                <span style="color:var(--color-success);font-weight:500;">Bacolod City</span>
              </div>
            </div>
          </div>

          <p style="font-size:0.88rem;color:var(--text-secondary);line-height:1.5;margin-bottom:1rem;flex:1;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;">
            <?= e($fw['bio'] ?: 'No profile introduction has been added yet.') ?>
          </p>

          <div style="display:flex;flex-wrap:wrap;gap:0.35rem;margin-bottom:1.25rem;">
            <?php $workerServiceNames = array_values(array_filter(array_map('trim', explode(',', $fw['services_names'] ?? '')))); ?>
            <?php foreach (array_slice($workerServiceNames, 0, 3) as $sName): ?>
            <span class="badge badge-neutral" style="font-size:0.75rem;padding:0.25rem 0.6rem;"><?= e($sName) ?></span>
            <?php endforeach; ?>
            <?php if (count($workerServiceNames) > 3): ?><span class="badge badge-neutral" aria-label="<?= count($workerServiceNames) - 3 ?> additional approved services">+<?= count($workerServiceNames) - 3 ?> more</span><?php endif; ?>
          </div>
          <?php if (!empty($fw['eligible_services'])): ?>
          <div class="landing-starting-prices" aria-label="Eligible service starting prices">
            <?php foreach (array_slice($fw['eligible_services'], 0, 2) as $startingService): ?>
              <span>Starting Price: ₱<?= number_format((float)$startingService['starting_price'], 2) ?> / <?= e($startingService['reference_price_unit']) ?></span>
            <?php endforeach; ?>
            <small>Final charges are agreed in your itemized quotation.</small>
          </div>
          <?php endif; ?>

          <div class="worker-card-footer" style="display:flex;align-items:center;justify-content:space-between;padding-top:1rem;border-top:1px solid var(--border);">
            <div>
              <span class="text-xs" style="color:var(--text-muted);text-transform:uppercase;">Pricing</span>
              <div style="font-weight:600;color:var(--text-primary);font-size:0.95rem;">Personalized itemized quotation</div>
            </div>
            <div class="worker-card-actions" style="display:flex;gap:0.5rem;">
              <a href="<?= BASE_URL ?>/customer/worker_profile.php?id=<?= $fw['id'] ?>" class="btn btn-ghost btn-sm">View Profile</a>
              <a href="<?= BASE_URL . $bookingEntryPath ?>?worker_id=<?= (int)$fw['id'] ?><?= !empty($fw['default_service_id']) ? ($specificCutover ? '&services=' : '&service=') . (int)$fw['default_service_id'] : '' ?>" class="btn btn-primary btn-sm">Book Worker</a>
            </div>
          </div>
        </div>
        <?php endforeach; ?>
      <?php else: ?>
        <div class="worker-card-empty"><p>No featured Workers are available right now. You can still explore services and request a quotation.</p><a class="btn btn-outline" href="<?= BASE_URL . $bookingEntryPath ?>">Explore Services</a></div>
      <?php endif; ?>
    </div>
    <?php if (count($featuredWorkers) > 3): ?>
    <button class="btn btn-outline landing-workers-more" type="button" id="featuredWorkersMore" aria-controls="featuredWorkerGrid" aria-expanded="false" hidden>
      Show all <?= count($featuredWorkers) ?> workers
    </button>
    <?php endif; ?>
  </div>
</section>

<!-- ── How It Works ─────────────────────────────────────────── -->
<section class="section" id="how-it-works">
  <div class="container">
    <div class="section-header" data-animate>
      <h2>How It Works</h2>
      <p>Find a qualified worker, agree on a quotation, and complete your service.</p>
    </div>
    <div class="steps-grid">
      <div class="step-card card" data-animate>
        <div class="step-num">1</div>
        <h3>Find a Worker</h3>
        <p>Select your services, confirm your location and preferred schedule, and compare eligible workers.</p>
        <span class="step-arrow">→</span>
      </div>
      <div class="step-card card" data-animate>
        <div class="step-num">2</div>
        <h3>Request &amp; Approve</h3>
        <p>Request a quotation. Review and approve the agreed scope, price and appointment.</p>
        <span class="step-arrow">→</span>
      </div>
      <div class="step-card card" data-animate>
        <div class="step-num">3</div>
        <h3>Get It Done</h3>
        <p>Confirm arrival and service completion, pay directly in cash, and exchange reviews.</p>
      </div>
    </div>
  </div>
</section>

<!-- ── Why Choose Us ────────────────────────────────────────── -->
<section class="section" id="about" style="background:var(--bg-secondary)">
  <div class="container">
    <div class="about-split-grid">
      <div data-animate>
        <h2 style="margin-bottom:1.5rem">Built Around Trust &amp; Reliability</h2>
      </div>
      <div class="features-grid landing-trust-grid" data-animate>
        <?php $trustFeatures=[['pin','Geofencing Technology','Location-based service coverage within Bacolod City helps customers discover eligible local workers.'],['zap','Smart Matching (DSS)','Compare eligible workers based on customer ratings, geographical proximity and schedule availability.'],['checkmark','Verified Workers','Worker identity documents and service-specific qualifications are reviewed by administrators.'],['star','Transparent Pricing','Review itemized labor and material charges before approving your service quotation.'],['calendar','Flexible Scheduling','Request a preferred appointment and agree on alternative schedules when necessary.'],['pin','GPS-Assisted Arrival','View Worker location updates during authorized travel until mutual arrival confirmation.'],['message','Direct Communication','Coordinate your service through built-in Chat.'],['checkmark','Two-Way Fairness','Independent confirmations help protect both parties during arrival, completion and cash acknowledgment.'],['star','Two-Way Ratings & Reviews','Customers and Workers independently review their service experience.']]; foreach($trustFeatures as [$icon,$title,$description]): ?>
        <article class="feature-item<?= in_array($title,['Geofencing Technology','Smart Matching (DSS)'],true)?' is-primary':'' ?>"><div class="feature-icon"><?= svgIcon($icon,20,'icon-md') ?></div><div><h3><?= e($title) ?></h3><p><?= e($description) ?></p></div></article>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</section>

<!-- ── CTA ───────────────────────────────────────────────────── -->
<section class="cta-section">
  <div class="container">
    <div class="cta-content">
      <h2>Ready to Get Started?</h2>
      <p>Find qualified workers for your home service needs in Bacolod City. Compare services, request a quotation and book at a schedule that suits you.</p>
      <div class="cta-actions">
        <a href="<?= BASE_URL . $bookingEntryPath ?>" class="btn btn-primary btn-lg">Book a Service</a>
        <a href="<?= BASE_URL ?>/register.php?role=worker" class="btn btn-outline btn-lg">Become a Worker</a>
      </div>
    </div>
  </div>
</section>

</main>

<script>
const featuredWorkerGrid = document.getElementById('featuredWorkerGrid');
const featuredWorkersMore = document.getElementById('featuredWorkersMore');
if (featuredWorkerGrid && featuredWorkersMore) {
    featuredWorkerGrid.dataset.enhanced = 'true';
    featuredWorkersMore.hidden = false;
    featuredWorkersMore.addEventListener('click', function () {
        const expanded = this.getAttribute('aria-expanded') !== 'true';
        this.setAttribute('aria-expanded', String(expanded));
        featuredWorkerGrid.dataset.expanded = String(expanded);
        this.textContent = expanded ? 'Show fewer workers' : 'Show all <?= count($featuredWorkers) ?> workers';
    });
}
function validateHeroSearch(form) {
    const btn = document.getElementById('btnHeroSearch');
    if (btn) {
        btn.innerHTML = '<?= addslashes(svgIcon('hourglass', 16)) ?> Continuing to sign in...';
        btn.setAttribute('aria-busy', 'true');
        btn.disabled = true;
    }
    return true;
}
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
