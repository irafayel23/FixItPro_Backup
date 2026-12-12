// ── FixItPro Customer Booking JavaScript ──────────────────────────
// Refactored for standardized bookingToast UX and robust map/DSS integration.
// PHP-injected config is expected on window.BOOKING_CONFIG:
//   { baseUrl, categories, preselectedWorker, preselectedCategory, bacolodPolygon, customerLat, customerLng, svgIcons }

// ── Fallback Toast Notification Adapter ─────────────────────────
const bookingToast = window.FixItToast || {
    show(opts = {}) {
        if (window.FixItToast) return window.FixItToast.show(opts);
        const msg = opts.message || opts.text || (typeof opts === 'string' ? opts : '');
        const title = opts.title || '';
        const type = opts.type || 'warning';
        if (window.SW && window.SW.toast) {
            window.SW.toast(msg, type, title);
        } else if (typeof SwalToast !== 'undefined') {
            SwalToast.fire({ icon: type === 'danger' ? 'error' : type, title: (title ? title + ': ' : '') + msg });
        } else {
            console.warn('[bookingToast]', title, msg);
        }
    },
    warning(title, message, duration = 4500) {
        return this.show({ title, message, type: 'warning', duration });
    },
    error(title, message, duration = 4500) {
        return this.show({ title, message, type: 'error', duration });
    },
    success(title, message, duration = 4500) {
        return this.show({ title, message, type: 'success', duration });
    },
    info(title, message, duration = 4500) {
        return this.show({ title, message, type: 'info', duration });
    }
};

// ── State Management ─────────────────────────────────────────────
const BACOLOD_LAT = 10.6765;
const BACOLOD_LNG = 122.9509;

let currentStep = 1;
let selectedWorker = null;
let selectedServiceId = null;
let customerLat = null;
let customerLng = null;
let hasCustomCustomerPin = false;

let workersData = [];
let workerMarkers = [];
let map = null;
let customerMarker = null;
let isSubmitting = false;

let bookingPinLookup;
function invalidateAddressLookup() {
    bookingPinLookup?.cancel();
    const status = document.getElementById('bookingGeocodeStatus');
    if (status) status.textContent = 'Select the exact map pin, then confirm the destination yourself.';
}
let calViewDate = new Date();
let selectedDateStr = '';
let selectedSlotDatetime = '';
let jobPhotoDataUrl = null;

// Backward-compatible global state bridge for any legacy HTML onclick handlers
const GS = {
    get currentStep() { return { value: currentStep }; },
    get selectedWorker() { return { value: selectedWorker }; },
    get selectedServiceId() { return { value: selectedServiceId }; },
    get serviceOptions() { return { value: getCategoriesList() }; },
    get customerLat() { return { value: customerLat }; },
    get customerLng() { return { value: customerLng }; },
    get hasCustomCustomerPin() { return { value: hasCustomCustomerPin }; },
};

// ── Helper Resolvers ─────────────────────────────────────────────
function unwrap(val, fallback = null) {
    if (val && typeof val === 'object' && 'value' in val) {
        return val.value !== null && val.value !== undefined ? val.value : fallback;
    }
    return val !== null && val !== undefined ? val : fallback;
}

function getCategoriesList() {
    if (window.BOOKING_CONFIG && Array.isArray(window.BOOKING_CONFIG.categories)) {
        return window.BOOKING_CONFIG.categories;
    }
    const select = document.getElementById('filterCategory');
    if (!select) return [];
    const list = [];
    for (let i = 0; i < select.options.length; i++) {
        const opt = select.options[i];
        if (opt.value) {
            list.push({ id: Number(opt.value), name: opt.textContent.trim() });
        }
    }
    return list;
}

function getSelectedWorker(override = null) {
    const candidate = unwrap(override, selectedWorker);
    if (candidate && typeof candidate === 'object' && candidate.id) {
        return candidate;
    }
    if (selectedWorker && selectedWorker.id) {
        return selectedWorker;
    }
    const postWorkerId = document.getElementById('postWorkerId')?.value;
    if (postWorkerId && workersData.length > 0) {
        const found = workersData.find(w => Number(w.id) === Number(postWorkerId));
        if (found) {
            selectedWorker = found;
            return found;
        }
    }

    return null;
}

function getSelectedService(override = null) {
    const categories = getCategoriesList();
    const catId = Number(unwrap(override, selectedServiceId || document.getElementById('filterCategory')?.value || document.getElementById('inputCategory')?.value || 0));
    if (catId) {
        return categories.find(c => Number(c.id) === catId) || { id: catId, name: 'Selected Service' };
    }
    return null;
}

function escapeWorkerMapText(value) {
    return String(value ?? '').replace(/[&<>"']/g, character => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    })[character]);
}

function getWorkerRatingDisplay(worker) {
    const reviewCount = Number(worker.review_count);
    const rawRating = worker.avg_rating ?? worker.rating;
    const rating = rawRating === null || rawRating === undefined || rawRating === ''
        ? NaN
        : Number(rawRating);
    const hasReviews = Number.isFinite(reviewCount) && reviewCount > 0;

    return {
        hasReviews: hasReviews && Number.isFinite(rating),
        reviewCount: hasReviews ? Math.floor(reviewCount) : 0,
        label: !hasReviews ? 'No reviews' : (Number.isFinite(rating) ? rating.toFixed(1) : 'Rating unavailable')
    };
}

function isWithinBacolodPolygon(lat, lng, bacolodPolygon) {
    const poly = bacolodPolygon || window.BOOKING_CONFIG?.bacolodPolygon;
    return window.FixItServiceArea?.contains(lat, lng, poly) === true;
}

// Reuse the existing disclosure for cards, map selections and the preselected banner.
function renderDssBreakdown(worker) {
    const sb = worker.score_breakdown || {}, points = sb.points || {}, weights = sb.weights || {};
    const number = (value, digits = 1) => typeof value === 'number' && Number.isFinite(value) ? value.toFixed(digits) : 'Unavailable';
    const explanation = value => escapeWorkerMapText(typeof value === 'string' && value ? value : 'Explanation unavailable. Refresh the search to check current data.');
    const rows = [['Rating', 'rating', sb.rating_explanation], ['Distance', 'proximity', sb.distance_explanation], ['Availability', 'availability', sb.availability_explanation]];
    return `<section class="dss-rank-popover" id="dssPopover_${Number(worker.id)}" hidden style="display:none" role="region" tabindex="-1" aria-labelledby="dssTitle_${Number(worker.id)}">
      <div class="dss-detail-heading"><strong id="dssTitle_${Number(worker.id)}">Ranking score: ${number(sb.match_pct, 0)} / 100</strong>
      <button type="button" class="btn btn-ghost btn-sm" aria-label="Close ranking explanation" onclick="closeAllRankPopovers(event, true)">×</button></div>
      ${rows.map(([label, key, text]) => `<div class="dss-factor"><div class="dss-factor-values"><strong>${label}</strong><span>+${number(points[key])} points (${number(weights[key], 0)}%)</span></div><p>${explanation(text)}</p></div>`).join('')}
      <p class="dss-score-note">${explanation(sb.score_explanation)}</p>
    </section>`;
}

// Load the map independently so worker discovery still works if map assets fail.
async function initializeBookingMap() {
    const mapCard = document.getElementById('bookingMap')?.closest('.map-card-wrapper');
    if (!mapCard) return;
    const notice = document.getElementById('bookingMapNotice');
    if (notice) notice.textContent = 'Loading map…';
    try {
        const land = await loadBookingMapAssets();
        initBookingMap(land);
        if (notice) notice.textContent = '';
        // If results arrived before the map, refresh them to populate its pins.
        // An in-flight search will already render its pins when it completes.
        if (discoveryState === 'ready' && workersData.length) fetchWorkersViaDSS();
    } catch {
        mapCard.hidden = true;
        if (notice) notice.textContent = 'Map unavailable. You can still choose a worker and enter your address in Step 2.';
    }
}

// ── Stepper Navigation ───────────────────────────────────────────
function goToStep(step) {
    if (isSubmitting) return;
    currentStep = step;

    // Update Indicators & Panes (3-Step Guided Workflow)
    for (let i = 1; i <= 3; i++) {
        const ind = document.getElementById('stepInd' + i);
        const pane = document.getElementById('step' + i + 'Pane');
        if (ind) {
            if (i < step) {
                ind.className = 'step-indicator completed';
            } else if (i === step) {
                ind.className = 'step-indicator active';
                ind.setAttribute('aria-current', 'step');
            } else {
                ind.className = 'step-indicator';
            }
            if (i !== step) ind.removeAttribute('aria-current');
        }
        if (pane) pane.classList.toggle('active', i === step);
    }

    const paneHeading = document.getElementById('bookingStepHeading' + step);
    if (paneHeading) {
        paneHeading.setAttribute('tabindex', '-1');
        paneHeading.focus();
    }

    const conn1 = document.getElementById('stepConn1');
    if (conn1) conn1.classList.toggle('completed', step > 1);
    const conn2 = document.getElementById('stepConn2');
    if (conn2) conn2.classList.toggle('completed', step > 2);

    if (step === 1 && map) {
        requestAnimationFrame(() => {
            map.invalidateSize();
        });
        setTimeout(() => {
            if (map) map.invalidateSize();
        }, 150);
    } else if (step === 2) {
        updateLiveSummary();
    } else if (step === 3) {
        populateStep3Review();
        updateCostBreakdown();
    }

    if (window.innerWidth <= 768) {
        const activePane = document.getElementById('step' + step + 'Pane');
        if (activePane) {
            const stepper = document.querySelector('.booking-stepper');
            const targetTop = stepper ? stepper.offsetTop - 12 : activePane.offsetTop - 60;
            window.scrollTo({
                top: Math.max(0, targetTop),
                behavior: prefersReducedMotion() ? 'auto' : 'smooth'
            });
        }
    }
}

function canGoToStep(targetStep) {
    if (targetStep === 1) return true;
    if (targetStep === 2) return getSelectedWorker() !== null;
    if (targetStep === 3) return getSelectedWorker() !== null && validateStep2(false);
    return false;
}

function prefersReducedMotion() {
    return typeof window.matchMedia === 'function'
        && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

function clearPreselectedWorker() {
    if (window.BOOKING_CONFIG) window.BOOKING_CONFIG.preselectedWorker = null;
    clearSlotSelection();
    selectedWorker = null;
    const postWorker = document.getElementById('postWorkerId');
    if (postWorker) postWorker.value = '';
    syncBookingSelectionUrl();
    const banner = document.getElementById('preselectedWorkerBanner');
    if (banner) banner.style.display = 'none';
    document.querySelectorAll('.worker-item-card, .step1-worker-card').forEach(el => el.classList.remove('selected'));
}

function confirmPreselectedWorker() {
    const worker = getSelectedWorker();
    if (worker) {
        selectWorker(worker);
    }
}

function updateSelectedServiceSummary() {
    const service = getSelectedService();
    const name = document.getElementById('selectedServiceName');
    const price = document.getElementById('selectedServicePrice');
    const hidden = document.getElementById('inputCategory');
    const alertBox = document.getElementById('serviceSelectionAlert');
    const filterHint = document.getElementById('filterServiceHint');
    const worker = getSelectedWorker();

    if (hidden) hidden.value = service ? service.id : '';
    if (name) name.textContent = service ? service.name : 'Choose a service from search';
    if (price) {
        price.textContent = worker && service
            ? `Worker's listed rate for ${service.name}: ₱${Number(worker.hourly_rate || 0).toFixed(2)} / hour`
            : 'Worker rate shown after selecting an eligible worker';
    }
    if (alertBox) alertBox.style.display = service ? 'none' : 'block';
    if (filterHint) filterHint.style.display = service ? 'none' : 'inline-block';

    return service;
}

function changeSelectedService() {
    clearPreselectedWorker();
    syncBookingSelectionUrl();
    document.querySelectorAll('.step1-worker-card, .worker-item-card').forEach(card => card.classList.remove('selected'));
    goToStep(1);
    updateSelectedServiceSummary();
    const categoryFilter = document.getElementById('filterCategory');
    if (categoryFilter) categoryFilter.focus();
}

function clearSlotSelection() {
    selectedSlotDatetime = '';
    const hidden = document.getElementById('inputScheduledAt');
    if (hidden) hidden.value = '';
    document.querySelectorAll('.slot-btn').forEach(b => {
        b.classList.remove('active');
        b.setAttribute('aria-checked', 'false');
    });
    syncSlotRadioState();
    const sumBox = document.getElementById('selectedSlotSummary');
    if (sumBox) sumBox.style.display = 'none';
}

function syncSlotRadioState(container = document.getElementById('slotsContainer')) {
    if (!container) return;
    const radios = Array.from(container.querySelectorAll('.slot-btn'));
    if (!radios.length) {
        container.removeAttribute('role');
        container.removeAttribute('aria-label');
        return;
    }

    container.setAttribute('role', 'radiogroup');
    container.setAttribute('aria-label', 'Available appointment times');
    const enabledRadios = radios.filter(radio => !radio.disabled);
    const selected = enabledRadios.find(radio => radio.getAttribute('aria-checked') === 'true');
    const tabStop = selected || enabledRadios[0];
    radios.forEach(radio => {
        radio.setAttribute('aria-checked', String(radio === selected));
        radio.tabIndex = radio === tabStop ? 0 : -1;
    });
}

function selectWorker(workerObj) {
    const service = updateSelectedServiceSummary();
    if (!service) {
        bookingFieldError('filterCategory', 'Choose the service you need before choosing a worker.');
        return;
    }
    const offeredServiceIds = (workerObj.all_skills || []).map(skill => Number(skill.id));
    if (offeredServiceIds.length > 0 && !offeredServiceIds.includes(Number(service.id))) {
        bookingFieldError('filterCategory', `This worker does not offer ${service.name}. Choose another service or pick another worker below.`);
        return;
    }

    if (Number(selectedWorker?.id) !== Number(workerObj.id)) clearSlotSelection();
    const selectedSkill = (workerObj.all_skills || []).find(skill => Number(skill.id) === Number(service.id));
    if (selectedSkill) workerObj.hourly_rate = Number(selectedSkill.hourly_rate);
    selectedWorker = workerObj;
    const postWorker = document.getElementById('postWorkerId');
    if (postWorker) postWorker.value = workerObj.id;

    syncBookingSelectionUrl(workerObj.id);
    document.querySelectorAll('.step1-worker-card, .worker-item-card').forEach(el => {
        el.classList.toggle('selected', Number(el.dataset.workerId) === Number(workerObj.id));
    });
    updateStep2WorkerUI(workerObj);
    updateScheduledAtHiddenInput();
    validateStep1AndProceed();
}

function syncBookingSelectionUrl(workerId = null) {
    const url = new URL(window.location.href);
    const catId = document.getElementById('filterCategory')?.value || selectedServiceId;
    if (catId) url.searchParams.set('category', catId);
    else url.searchParams.delete('category');
    if (workerId) url.searchParams.set('worker_id', workerId);
    else url.searchParams.delete('worker_id');
    window.history.replaceState({}, '', url.pathname + url.search + url.hash);
}

function updateStep2WorkerUI(worker) {
    if (!worker) return;
    const avatarEl = document.getElementById('step2WorkerAvatar');
    if (avatarEl) {
        if (worker.avatar || worker.avatar_url) {
            const avatarSrc = worker.avatar_url || worker.avatar;
            avatarEl.innerHTML = `<img src="${avatarSrc}" alt="${worker.name}" style="width:100%;height:100%;border-radius:50%;object-fit:cover;">`;
            avatarEl.style.background = 'transparent';
        } else {
            avatarEl.textContent = worker.name.charAt(0).toUpperCase();
            avatarEl.style.background = 'var(--color-primary)';
        }
    }
    const nameEl = document.getElementById('step2WorkerName');
    if (nameEl) nameEl.textContent = worker.name;

    const workerStatus = document.getElementById('step2WorkerStatus');
    if (workerStatus) {
        const locationLabel = worker.location_type === 'saved' ? 'Saved service-area location' : 'Service location not set';
        workerStatus.textContent = `${worker.status_label || 'Availability verified'} · ${locationLabel}`;
    }
    const metaEl = document.getElementById('step2WorkerMeta');
    if (metaEl) {
        const rating = getWorkerRatingDisplay(worker);
        const ratingHtml = rating.hasReviews
            ? `<svg width="12" height="12" fill="#F59E0B" viewBox="0 0 24 24" style="vertical-align:middle;display:inline-block;"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg> ${rating.label} (${rating.reviewCount} ${rating.reviewCount === 1 ? 'review' : 'reviews'})`
            : rating.label;
        metaEl.innerHTML = `₱${Number(worker.hourly_rate || 0).toFixed(2)}/hr · ${ratingHtml}`;
    }

    const termsRate = document.getElementById('termsHourlyRate');
    if (termsRate) termsRate.textContent = `₱${Number(worker.hourly_rate || 0).toFixed(2)} / hour`;
    const termsMinimum = document.getElementById('termsMinimumHours');
    if (termsMinimum) termsMinimum.textContent = Number(worker.minimum_billable_hours ?? 1).toFixed(1);

    updateSelectedServiceSummary();
}

// ── Validation for Step 1 -> 2 ───────────────────────────────────
function bookingFieldError(id, message) {
    const field = document.getElementById(id);
    if (!field) return false;
    const step = Number(field.closest('.booking-step-pane')?.id.match(/\d/)?.[0]);
    if (step && step !== currentStep) goToStep(step);
    const errorId = id + 'Error';
    let error = document.getElementById(errorId);
    if (!error) {
        error = document.createElement('p');
        error.id = errorId;
        error.className = 'form-error booking-field-error';
        error.setAttribute('role', 'alert');
        (field.closest('label') || field).after(error);
        const existingDescription = field.getAttribute('aria-describedby');
        field.setAttribute('aria-describedby', [existingDescription, errorId].filter(Boolean).join(' '));
    }
    error.textContent = message;
    field.setAttribute('aria-invalid', 'true');
    if (!field.matches('input,select,textarea,button,a,[tabindex]')) field.tabIndex = -1;
    field.focus();
    return false;
}

function clearBookingFieldError(field) {
    if (!field) return;
    const error = document.getElementById(field.id + 'Error');
    if (!error) return;
    error.textContent = '';
    field.removeAttribute('aria-invalid');
}

function validateBookingSelection(showAlert = true) {
    const invalid = (id, message) => showAlert ? bookingFieldError(id, message) : false;
    if (!getSelectedService()) return invalid('filterCategory', 'Choose the service you need.');
    const date = document.getElementById('filterBookingDate');
    if (!date?.value || !date.validity.valid) return invalid('filterBookingDate', 'Choose a date within the range shown.');
    const dt = getSelectedScheduleDatetime();
    if (!dt) return invalid('filterBookingSlot', 'Choose a start time to check which workers can take the appointment.');
    if (new Date(dt.replace(' ', 'T') + '+08:00').getTime() <= Date.now()) {
        return invalid('filterBookingSlot', 'This start time has passed in Bacolod City. Choose a later time.');
    }
    const worker = getSelectedWorker();
    if (!worker) return invalid('bookingStepHeading1', 'Choose a worker from the results below.');
    if (discoveryState === 'ready' && !workersData.some(w => Number(w.id) === Number(worker.id))) {
        return invalid('filterBookingSlot', 'This worker doesn’t match the date, time or duration selected. Try another time or choose a worker from the results.');
    }
    if (discoveryState === 'loading') return invalid('filterBookingSlot', 'Availability is being checked. Try continuing when the results are ready.');
    if (discoveryState === 'failed') return invalid('filterBookingSlot', 'Availability could not be checked. Use Retry search below before continuing.');
    return true;
}

function validateStep1AndProceed(showAlert = true) {
    if (!validateBookingSelection(showAlert)) return false;
    updateStep2WorkerUI(getSelectedWorker());
    updateScheduledAtHiddenInput();
    goToStep(2);
    return true;
}

// ── Job Photo Upload Preview & Clear ─────────────────────────────
function handleJobPhotoSelected(input) {
    const file = input.files && input.files[0];
    const previewContainer = document.getElementById('jobPhotoPreviewContainer');
    const photoButton = document.getElementById('jobPhotoDropzone');
    const previewImg = document.getElementById('jobPhotoPreviewImg');
    const fileNameEl = document.getElementById('jobPhotoFileName');
    const fileSizeEl = document.getElementById('jobPhotoFileSize');

    if (!file) return;

    // Validate size (max 5MB)
    if (file.size > 5 * 1024 * 1024) {
        bookingFieldError('jobPhotoDropzone', 'Choose a photo no larger than 5 MB.');
        input.value = '';
        return;
    }

    // Validate type
    const validTypes = ['image/jpeg', 'image/png', 'image/webp'];
    if (!validTypes.includes(file.type)) {
        bookingFieldError('jobPhotoDropzone', 'Choose a JPG, PNG or WebP photo.');
        input.value = '';
        return;
    }

    const reader = new FileReader();
    reader.onload = function (e) {
        jobPhotoDataUrl = e.target.result;
        if (previewImg) previewImg.src = jobPhotoDataUrl;
        if (fileNameEl) fileNameEl.textContent = file.name;
        if (fileSizeEl) fileSizeEl.textContent = (file.size / (1024 * 1024)).toFixed(2) + ' MB';
        clearBookingFieldError(photoButton);
        if (previewContainer) previewContainer.style.display = 'flex';
    };
    reader.readAsDataURL(file);
}

function clearJobPhoto(e) {
    if (e) e.stopPropagation();
    const input = document.getElementById('inputJobPhoto');
    const previewContainer = document.getElementById('jobPhotoPreviewContainer');
    const photoButton = document.getElementById('jobPhotoDropzone');
    const previewImg = document.getElementById('jobPhotoPreviewImg');

    if (input) input.value = '';
    jobPhotoDataUrl = null;
    if (previewImg) previewImg.src = "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 1 1'/%3E";
    if (previewContainer) previewContainer.style.display = 'none';
    photoButton?.focus();
}

// ── Live Summary & Hidden Field Sync ────────────────────────────
function updateLiveSummary() {
    const worker = getSelectedWorker();
    if (!worker) return;

    // Worker Name
    const sumWorker = document.getElementById('sumWorkerName');
    if (sumWorker) {
        sumWorker.innerHTML = `${worker.name} ${worker.is_verified ? '<span style="color:var(--color-success);font-size:0.75rem;display:inline-flex;align-items:center;"><svg width="12" height="12" fill="currentColor" viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg></span>' : ''}`;
    }

    // Category
    const service = getSelectedService();
    const sumCat = document.getElementById('sumCategory');
    if (sumCat) {
        sumCat.textContent = service ? service.name : 'Select a service';
    }

    // Rate
    const sumRate = document.getElementById('sumRate');
    if (sumRate) {
        sumRate.textContent = `₱${Number(worker.hourly_rate || 0).toFixed(2)} / hr`;
    }

    // Schedule
    const schedRaw = document.getElementById('inputScheduledAt')?.value;
    const sumSched = document.getElementById('sumSchedule');
    if (sumSched) {
        if (schedRaw) {
            const d = new Date(schedRaw);
            if (!isNaN(d.getTime())) {
                sumSched.textContent = d.toLocaleString('en-US', {
                    weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true
                });
            } else {
                sumSched.textContent = schedRaw;
            }
        } else {
            sumSched.textContent = 'Please pick a slot above';
        }
    }

    // Hidden Form Inputs
    const postWorker = document.getElementById('postWorkerId');
    if (postWorker) postWorker.value = worker.id;

    const postLat = document.getElementById('postLat');
    const postLng = document.getElementById('postLng');
    if (postLat) postLat.value = hasCustomCustomerPin && customerLat ? customerLat : '';
    if (postLng) postLng.value = hasCustomCustomerPin && customerLng ? customerLng : '';
}

// ── Job Description Word Counter & Validation ───────────────────
const BOOKING_MIN_DESCRIPTION_WORDS = 5;

function countDescriptionWords(text) {
    if (!text || !text.trim()) return 0;
    const matches = text.match(/[\p{L}\p{N}]+(?:['’\-][\p{L}\p{N}]+)*/gu);
    return matches ? matches.length : 0;
}

function updateJobDescriptionWordCount() {
    const input = document.getElementById('inputJobDescription');
    const badge = document.getElementById('jobDescWordBadge');
    const progressBar = document.getElementById('jobDescProgressBar');
    const remainingText = document.getElementById('jobDescRemainingWords');
    const statusIndicator = document.getElementById('jobDescStatusIndicator');
    if (!input || !badge) return;

    const count = countDescriptionWords(input.value);
    badge.textContent = `${count}/${BOOKING_MIN_DESCRIPTION_WORDS} words`;

    const pct = Math.min(100, Math.round((count / BOOKING_MIN_DESCRIPTION_WORDS) * 100));
    if (progressBar) {
        progressBar.style.width = `${pct}%`;
        if (count >= BOOKING_MIN_DESCRIPTION_WORDS) {
            progressBar.classList.add('is-valid');
        } else {
            progressBar.classList.remove('is-valid');
        }
    }

    if (count >= BOOKING_MIN_DESCRIPTION_WORDS) {
        badge.classList.add('is-valid');
        if (remainingText) remainingText.style.display = 'none';
        if (statusIndicator) statusIndicator.style.display = 'inline-flex';
    } else {
        const needed = BOOKING_MIN_DESCRIPTION_WORDS - count;
        badge.classList.remove('is-valid');
        if (remainingText) {
            remainingText.style.display = 'inline';
            remainingText.textContent = `${needed} more word${needed === 1 ? '' : 's'} required`;
        }
        if (statusIndicator) statusIndicator.style.display = 'none';
    }
}

function initJobDescriptionWordCounter() {
    const input = document.getElementById('inputJobDescription');
    if (!input) return;
    ['input', 'keyup', 'paste', 'change'].forEach(evt => {
        input.addEventListener(evt, updateJobDescriptionWordCount);
    });
    updateJobDescriptionWordCount();
}

// ── Validation for Final Submission ──────────────────────────────
function haversineDistanceKm(lat1, lon1, lat2, lon2) {
    const R = 6371;
    const dLat = (lat2 - lat1) * Math.PI / 180;
    const dLon = (lon2 - lon1) * Math.PI / 180;
    const a = Math.sin(dLat / 2) * Math.sin(dLat / 2) +
        Math.cos(lat1 * Math.PI / 180) * Math.cos(lat2 * Math.PI / 180) *
        Math.sin(dLon / 2) * Math.sin(dLon / 2);
    const c = 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
    return R * c;
}

function validateStep2(showAlert = true) {
    if (!validateBookingSelection(showAlert)) return false;
    const invalid = (id, message) => showAlert ? bookingFieldError(id, message) : false;
    const desc = (document.getElementById('inputJobDescription')?.value || '').trim();
    const wordCount = countDescriptionWords(desc);
    if (wordCount < BOOKING_MIN_DESCRIPTION_WORDS) {
        const needed = BOOKING_MIN_DESCRIPTION_WORDS - wordCount;
        const msg = wordCount === 0
            ? `Please provide a detailed job description of at least ${BOOKING_MIN_DESCRIPTION_WORDS} words.`
            : `Please add at least ${needed} more word${needed === 1 ? '' : 's'} to your job description (minimum ${BOOKING_MIN_DESCRIPTION_WORDS} words).`;
        return invalid('inputJobDescription', msg);
    }
    const street = (document.getElementById('inputStreet')?.value || '').trim();
    if (!street || street.length < 8) {
        return invalid('inputStreet', 'Enter a more specific street address (at least 8 characters, e.g., house number and street or subdivision).');
    }
    const streetWords = street.split(/\s+/).filter(Boolean);
    if (streetWords.length < 2) {
        return invalid('inputStreet', 'Enter a complete street address including street name and house/purok number.');
    }
    if (/(.)\1{4,}/.test(street)) {
        return invalid('inputStreet', 'Enter a valid street address.');
    }
    const placeholders = ['test', 'asdf', 'none', 'n/a', 'na', 'fake', 'unknown', 'sample', 'xxx', 'qwerty', 'nowhere'];
    const cleanStreet = street.toLowerCase().replace(/[^a-z0-9]/g, '');
    if (placeholders.includes(cleanStreet)) {
        return invalid('inputStreet', 'Enter a valid street address instead of a placeholder.');
    }

    const barangay = document.getElementById('inputBarangay')?.value;
    if (!barangay) return invalid('inputBarangay', 'Choose the barangay where the work will take place.');

    const rawLat = document.getElementById('postLat')?.value?.trim();
    const rawLng = document.getElementById('postLng')?.value?.trim();
    const lat = Number(rawLat);
    const lng = Number(rawLng);
    if (!rawLat || !rawLng || !Number.isFinite(lat) || !Number.isFinite(lng)
        || !isWithinBacolodPolygon(lat, lng)) {
        return invalid('destination', 'A confirmed map pin within Bacolod City is required for your booking address.');
    }
    clearBookingFieldError(document.getElementById('destination'));
    if (document.getElementById('destination')?.disabled) {
        return invalid('destination', 'The precise address result is too far from the pin. Correct the address or move the pin.');
    }

    if (window.BOOKING_CONFIG?.barangayCoords?.[barangay]) {
        const [cLat, cLng] = window.BOOKING_CONFIG.barangayCoords[barangay];
        const distKm = haversineDistanceKm(lat, lng, cLat, cLng);
        const expansive = ['Alangilan', 'Granada', 'Cabug', 'Felisa', 'Handumanan', 'Mansilingan', 'Punta Taytay', 'Vista Alegre', 'Sum-ag', 'Pahanocoy', 'Tangub'];
        const maxRadius = expansive.includes(barangay) ? 6.5 : 3.5;
        if (distKm > maxRadius) {
            const rounded = Math.round(distKm * 10) / 10;
            return invalid('inputBarangay', `The pinned location is ${rounded} km away from ${barangay}'s center. Please place your pin within ${barangay} or select the matching barangay.`);
        }
    }

    if (!document.getElementById('destination')?.checked) {
        return invalid('destination', 'Please confirm that the map pin is the exact service destination.');
    }

    updateScheduledAtHiddenInput();
    return true;
}

function validateStep2AndProceed(showAlert = true) {
    if (!validateStep2(showAlert)) {
        return false;
    }
    goToStep(3);
    return true;
}

function populateStep3Review() {
    const worker = getSelectedWorker();
    const service = getSelectedService();

    // Worker card
    const nameEl = document.getElementById('step3WorkerName');
    if (nameEl && worker) {
        nameEl.textContent = worker.name;
    }

    const avatarEl = document.getElementById('step3WorkerAvatar');
    if (avatarEl && worker) {
        if (worker.avatar) {
            avatarEl.innerHTML = `<img src="${worker.avatar}" alt="${escapeWorkerMapText(worker.name)}" style="width:100%;height:100%;object-fit:cover;">`;
        } else {
            avatarEl.textContent = (worker.name || 'W').charAt(0).toUpperCase();
        }
    }

    const svcEl = document.getElementById('step3ServiceBadge');
    if (svcEl) {
        svcEl.textContent = service ? service.name : 'Home Service';
    }

    const rateEl = document.getElementById('step3WorkerRateDisplay');
    if (rateEl && worker) {
        rateEl.textContent = `₱${Number(worker.hourly_rate || 0).toFixed(2)} / hr · Cash upon completion`;
    }

    // Appointment schedule
    const schedRaw = document.getElementById('inputScheduledAt')?.value;
    const schedEl = document.getElementById('step3ReviewSchedule');
    if (schedEl) {
        if (schedRaw) {
            const d = new Date(schedRaw);
            if (!isNaN(d.getTime())) {
                schedEl.textContent = d.toLocaleString('en-US', {
                    weekday: 'short', month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true
                });
            } else {
                schedEl.textContent = schedRaw;
            }
        } else {
            schedEl.textContent = 'Not selected';
        }
    }

    // Service address
    const street = (document.getElementById('inputStreet')?.value || '').trim();
    const brgy = (document.getElementById('inputBarangay')?.value || '').trim();
    const house = (document.getElementById('inputHouse')?.value || '').trim();
    const addrEl = document.getElementById('step3ReviewAddress');
    if (addrEl) {
        addrEl.textContent = [house, street, brgy, 'Bacolod City', 'Negros Occidental', 'Philippines'].filter(Boolean).join(', ');
    }

    // Description
    const desc = (document.getElementById('inputJobDescription')?.value || '').trim();
    const descEl = document.getElementById('step3ReviewDesc');
    if (descEl) {
        descEl.textContent = desc || '—';
    }

    // Optional Photo preview
    const photoWrapper = document.getElementById('step3PhotoPreviewWrapper');
    const photoImg = document.getElementById('step3ReviewPhoto');
    const photoInput = document.getElementById('inputJobPhoto');
    if (photoWrapper && photoImg) {
        if (photoInput && photoInput.files && photoInput.files[0]) {
            const reader = new FileReader();
            reader.onload = function (e) {
                photoImg.src = e.target.result;
                photoWrapper.style.display = 'block';
            };
            reader.readAsDataURL(photoInput.files[0]);
        } else {
            photoWrapper.style.display = 'none';
        }
    }
}

function updateCostBreakdown() {
    const worker = getSelectedWorker();
    const hourlyRate = worker ? Number(worker.hourly_rate || 0) : 0;
    const durationSelect = document.getElementById('estimatedDurationSelect');
    const duration = durationSelect ? Number(durationSelect.value || 2) : 2;
    const minHours = Number(worker?.minimum_billable_hours ?? 1);
    const termsMinimum = document.getElementById('termsMinimumHours');
    if (termsMinimum) termsMinimum.textContent = minHours.toFixed(1);
    const termsRate = document.getElementById('termsHourlyRate');
    if (termsRate) termsRate.textContent = `₱${hourlyRate.toFixed(2)} / hour`;
    const rateCents = Math.round(hourlyRate * 100);
    const minCharge = Math.round(rateCents * minHours) / 100;
    const laborCost = Math.round(rateCents * Math.max(duration, minHours)) / 100;

    const costWorkerRate = document.getElementById('costWorkerRate');
    if (costWorkerRate) costWorkerRate.textContent = `₱${hourlyRate.toFixed(2)} / hr`;

    const costMinChargeNotice = document.getElementById('costMinChargeNotice');
    if (costMinChargeNotice) {
        costMinChargeNotice.textContent = `${minHours.toFixed(1)} hrs minimum billing (₱${minCharge.toFixed(2)} min)`;
    }

    const calcRowRate = document.getElementById('calcRowRate');
    if (calcRowRate) calcRowRate.textContent = `₱${hourlyRate.toFixed(2)} / hr`;

    const calcRowDuration = document.getElementById('calcRowDuration');
    if (calcRowDuration) {
        calcRowDuration.textContent = `${duration} hour${duration > 1 ? 's' : ''}`;
    }

    const calcMinTag = document.getElementById('calcMinTag');
    if (calcMinTag) {
        calcMinTag.textContent = `${minHours} hr Minimum Applied`;
        calcMinTag.style.display = (duration < minHours) ? 'inline-block' : 'none';
    }

    const calcRowLabor = document.getElementById('calcRowLabor');
    if (calcRowLabor) calcRowLabor.textContent = `₱${laborCost.toFixed(2)}`;

    const calcRowTotal = document.getElementById('calcRowTotal');
    if (calcRowTotal) calcRowTotal.textContent = `₱${laborCost.toFixed(2)}`;
}

// ── Map & DSS Logic ──────────────────────────────────────────────
function loadBookingMapAssets() {
    const baseUrl = window.BOOKING_CONFIG?.baseUrl || '';
    const stylesheet = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css';
    const script = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js';
    const loadAsset = (tag, url) => new Promise((resolve, reject) => {
        const key = tag === 'link' ? 'href' : 'src';
        if (document.querySelector(`${tag}[data-booking-map-ready][${key}="${url}"]`)) return resolve();
        const element = document.createElement(tag);
        if (tag === 'link') element.rel = 'stylesheet';
        element[key] = url;
        const fail = () => { clearTimeout(timer); element.remove(); reject(new Error('Map asset unavailable.')); };
        const timer = setTimeout(fail, 10000);
        element.onerror = fail;
        element.onload = () => { clearTimeout(timer); element.dataset.bookingMapReady = '1'; resolve(); };
        document.head.append(element);
    });
    const overlayRequest = new AbortController();
    const timeout = setTimeout(() => overlayRequest.abort(), 10000);
    const overlay = fetch(baseUrl + '/assets/data/bacolod-land.geojson', { signal: overlayRequest.signal })
        .then(response => {
            if (!response.ok) throw new Error('Map overlay unavailable.');
            return response.json();
        }).finally(() => clearTimeout(timeout));
    // Let all attempts settle before permitting a retry, so a slow CDN response
    // cannot install a second copy of Leaflet or its stylesheet.
    return Promise.allSettled([
        loadAsset('link', stylesheet),
        typeof L === 'undefined' ? loadAsset('script', script) : Promise.resolve(),
        overlay,
    ]).then(results => {
        if (results.some(result => result.status === 'rejected')) throw new Error('Map assets unavailable.');
        return results[2].value;
    });
}

function initBookingMap(land) {
    const mapEl = document.getElementById('bookingMap');
    if (!mapEl || map || typeof L === 'undefined') throw new Error('Map initialization unavailable.');

    const cfg = window.BOOKING_CONFIG || {};
    const bacolodPolygon = cfg.bacolodPolygon || [];
    const initLat = customerLat || BACOLOD_LAT;
    const initLng = customerLng || BACOLOD_LNG;

    try {
        const isCoarsePointer = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
        map = L.map('bookingMap', {
            zoomControl: true,
            scrollWheelZoom: false,
            dragging: !isCoarsePointer,
            touchZoom: !isCoarsePointer
        }).setView([initLat, initLng], 13);

        const expandBookingMapBtn = document.getElementById('btnExpandBookingMap');
        if (expandBookingMapBtn && !expandBookingMapBtn.dataset.expandBound) {
            expandBookingMapBtn.dataset.expandBound = '1';
            expandBookingMapBtn.addEventListener('click', function () {
                const wrap = mapEl.closest('.map-card-wrapper');
                if (!wrap) return;
                const expanded = wrap.classList.toggle('is-map-expanded');
                expandBookingMapBtn.setAttribute('aria-expanded', String(expanded));
                expandBookingMapBtn.textContent = expanded ? 'Collapse Map' : 'Expand Map';
                if (expanded) {
                    map.dragging.enable();
                    map.touchZoom.enable();
                } else if (isCoarsePointer) {
                    map.dragging.disable();
                    map.touchZoom.disable();
                }
                setTimeout(() => { if (map) map.invalidateSize(); }, 120);
            });
        }

        if (window.FixItMap) {
            window.FixItMap.attachTileLayer(map, 'bookingMap', null);
        } else {
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors',
                maxZoom: 19
            }).addTo(map);
        }

        const landOverlay = window.FixItServiceArea.addLandOverlay(map, land);
        if (landOverlay) map.fitBounds(landOverlay.getBounds(), { padding: [20, 20] });

        map.on('click', function (e) {
            const lat = e.latlng.lat;
            const lng = e.latlng.lng;
            if (!isWithinBacolodPolygon(lat, lng, bacolodPolygon)) {
                bookingToast.warning('Outside Service Zone', 'The clicked location is outside the Bacolod City service boundary. FixItPro services are only available within Bacolod City.');
                return;
            }
            setCustomerLocation(lat, lng);
        });

        // GPS Crosshair Control
        const GpsControl = L.Control.extend({
            options: { position: 'topleft' },
            onAdd: function () {
                const container = L.DomUtil.create('div', 'leaflet-bar');
                const btn = L.DomUtil.create('a', 'leaflet-control-gps', container);
                btn.href = '#';
                btn.title = 'Center on My Current Location';
                btn.setAttribute('role', 'button');
                btn.setAttribute('aria-label', 'Locate Me');
                btn.innerHTML = `<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="7"/><line x1="12" y1="2" x2="12" y2="5"/><line x1="12" y1="19" x2="12" y2="22"/><line x1="2" y1="12" x2="5" y2="12"/><line x1="19" y1="12" x2="22" y2="12"/></svg>`;
                L.DomEvent.disableClickPropagation(btn);
                btn.onclick = function (e) {
                    e.preventDefault();
                    locateCustomerGps();
                };
                return container;
            }
        });
        map.addControl(new GpsControl());

        window.addEventListener('resize', () => {
            if (map) map.invalidateSize();
        }, { passive: true });

        setTimeout(() => {
            if (map) map.invalidateSize();
        }, 200);

        if (customerLat && customerLng) {
            setCustomerLocation(customerLat, customerLng, true);
        }
    } catch (err) {
        console.error('Error initializing Leaflet map:', err);
        map?.remove();
        map = null;
        throw err;
    }
}

function locateCustomerGps() {
    if (!window.isSecureContext || !navigator.geolocation) {
        bookingToast.warning('Location access unavailable', 'Open the site over HTTPS to use GPS, or enter your street and barangay in Step 2.');
        return;
    }
    bookingToast.info('Locating', 'Fetching current GPS location...');
    navigator.geolocation.getCurrentPosition(
        function (pos) {
            const lat = pos.coords.latitude;
            const lng = pos.coords.longitude;
            if (!isWithinBacolodPolygon(lat, lng)) {
                bookingToast.warning('Outside Bacolod', 'Your current location is outside Bacolod City service zone. Showing Bacolod City center.');
                if (map) map.setView([BACOLOD_LAT, BACOLOD_LNG], 14);
                return;
            }
            setCustomerLocation(lat, lng);
            if (map) map.setView([lat, lng], 15);
            bookingToast.success('Location Found', 'Pinned your location in Bacolod City.');
        },
        function (err) {
            bookingToast.warning('Could not use your location', err?.code === 1
                ? 'Allow location in your browser’s site settings, or enter your street and barangay in Step 2.'
                : 'Try GPS again where you have a clear signal, pin your location on the map, or enter your address in Step 2.');
        },
        { enableHighAccuracy: true, timeout: 8000, maximumAge: 60000 }
    );
}

function fuzzyMatchBarangay(candidate) {
    if (!candidate) return null;
    const select = document.getElementById('inputBarangay');
    if (!select) return null;

    const normalize = (s) => String(s || '').toLowerCase()
        .replace(/(barangay|brgy|bgy|city|bacolod)[.\s]*/gi, '')
        .replace(/[^a-z0-9]/gi, '')
        .trim();

    const candNorm = normalize(candidate);
    if (!candNorm) return null;

    // Pass 1: Exact match after normalization
    const exactMatches = [];
    for (let i = 0; i < select.options.length; i++) {
        const val = select.options[i].value;
        if (!val) continue;
        if (candNorm === normalize(val)) {
            exactMatches.push(val);
        }
    }
    if (exactMatches.length === 1) return exactMatches[0];
    if (exactMatches.length > 1) return null;

    if (/^\d+$/.test(candNorm)) return null;
    if (candNorm.length < 4) return null;

    // Pass 2: Partial match
    const partialMatches = [];
    for (let i = 0; i < select.options.length; i++) {
        const val = select.options[i].value;
        if (!val) continue;
        const optNorm = normalize(val);
        if (optNorm.includes(candNorm) || candNorm.includes(optNorm)) {
            partialMatches.push(val);
        }
    }
    if (partialMatches.length === 1) return partialMatches[0];
    return null;
}

function showManualPinConfirmation(lookup = false) {
    const status = document.getElementById('bookingGeocodeStatus');
    const confirmation = document.getElementById('destination');
    if (status) status.textContent = 'For privacy, this address is not sent to a public lookup. Check the map pin and confirm the destination yourself.';
    if (confirmation) confirmation.disabled = false;
    if (!lookup) return;
    bookingPinLookup ??= window.FixItPinAutofill?.create({
        streetInput: document.getElementById('inputStreet'),
        houseInput: document.getElementById('inputHouse'),
        barangaySelect: document.getElementById('inputBarangay'),
        barangayCoordinates: window.BOOKING_CONFIG?.barangayCoords,
        statusEl: status,
        onFilled: () => updateLiveSummary()
    });
    bookingPinLookup?.lookup(customerLat,customerLng);
}

function setCustomerLocation(lat, lng, restore = false) {
    if (!isWithinBacolodPolygon(lat, lng)) return;
    invalidateAddressLookup();
    if (lat !== customerLat || lng !== customerLng) {
        const confirmation = document.querySelector('input[name="destination_confirmed"]');
        if (confirmation) { confirmation.checked = false; confirmation.disabled = false; }
        selectedWorker = null;
        const postWorker = document.getElementById('postWorkerId');
        if (postWorker) postWorker.value = '';
    }
    customerLat = lat;
    customerLng = lng;
    hasCustomCustomerPin = true;
    const postLat = document.getElementById('postLat');
    const postLng = document.getElementById('postLng');
    if (postLat) postLat.value = lat;
    if (postLng) postLng.value = lng;
    clearBookingFieldError(document.getElementById('destination'));

    if (!map) {
        if (!restore) {
            showManualPinConfirmation(true);
            fetchWorkersViaDSS();
        }
        return;
    }

    if (customerMarker) {
        customerMarker.setLatLng([lat, lng]);
    } else {
        const custIcon = L.divIcon({
            className: 'fixit-customer-pin-container customer-pin-icon',
            html: `
                <div class="fixit-customer-pin" title="Your Service Address (Drag to relocate)">
                    <div class="fixit-pin-pulse customer-pulse"></div>
                    <svg class="fixit-pin-shape" width="38" height="48" viewBox="0 0 38 48" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <path d="M19 46C19 46 35 29 35 18C35 8.611 27.837 1 19 1C10.163 1 3 8.611 3 18C3 29 19 46 19 46Z" fill="#0284C7" stroke="#ffffff" stroke-width="2.5"/>
                    </svg>
                    <div class="fixit-pin-avatar customer-avatar">
                        <svg width="15" height="15" fill="#0284C7" viewBox="0 0 24 24"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5a2.5 2.5 0 0 1 0-5 2.5 2.5 0 0 1 0 5z"/></svg>
                    </div>
                </div>
            `,
            iconSize: [38, 48],
            iconAnchor: [19, 46],
            popupAnchor: [0, -48]
        });
        customerMarker = L.marker([lat, lng], { icon: custIcon, draggable: true }).addTo(map);

        customerMarker.on('dragend', function (e) {
            const p = e.target.getLatLng();
            if (!isWithinBacolodPolygon(p.lat, p.lng)) {
                bookingToast.warning('Outside Service Zone', 'The dragged location is outside the Bacolod City service boundary. FixItPro services are only available within Bacolod City.');
                customerMarker.setLatLng([customerLat, customerLng]);
                return;
            }
            setCustomerLocation(p.lat, p.lng);
        });
    }
    customerMarker.bindPopup(`
        <div class="fixit-customer-popup">
            <div style="display:flex;align-items:center;gap:8px;margin-bottom:6px;">
                <span style="color:#0284C7;display:inline-flex;align-items:center;"><svg width="18" height="18" fill="currentColor" viewBox="0 0 24 24"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5a2.5 2.5 0 0 1 0-5 2.5 2.5 0 0 1 0 5z"/></svg></span>
                <strong style="font-size:0.95rem;color:var(--text-primary, #F1F5F9);">Your Service Address</strong>
            </div>
            <p style="margin:0;font-size:0.8rem;color:var(--text-muted, #94A3B8);line-height:1.4;">Bacolod City service boundary. Drag this pin or click anywhere on the map to relocate.</p>
        </div>
    `, {
        className: 'fixit-custom-leaflet-popup',
        offset: [0, -48]
    }).openPopup();

    const overlayText = document.getElementById('mapOverlayText');
    if (overlayText) {
        overlayText.textContent = 'Service address pinned in Bacolod City. Workers sorted by proximity.';
    }

    if (!restore) {
        showManualPinConfirmation(true);
        fetchWorkersViaDSS();
    }
}

function clearCustomerLocation() {
    invalidateAddressLookup();
    customerLat = null;
    customerLng = null;
    hasCustomCustomerPin = false;
    selectedWorker = null;
    const postWorker = document.getElementById('postWorkerId');
    if (postWorker) postWorker.value = '';
    const postLat = document.getElementById('postLat');
    const postLng = document.getElementById('postLng');
    if (postLat) postLat.value = '';
    if (postLng) postLng.value = '';
    if (map && customerMarker) {
        map.removeLayer(customerMarker);
        customerMarker = null;
    }
}

function onCategoryFilterChange() {
    const nextServiceId = Number(document.getElementById('filterCategory')?.value) || 0;
    if (nextServiceId !== Number(selectedServiceId)) {
        clearPreselectedWorker();
        const postWorker = document.getElementById('postWorkerId');
        if (postWorker) postWorker.value = '';
        document.querySelectorAll('.step1-worker-card, .worker-item-card').forEach(card => card.classList.remove('selected'));
    }
    selectedServiceId = nextServiceId;
    syncBookingSelectionUrl();
    updateSelectedServiceSummary();
    fetchWorkersViaDSS();
}

function onScheduleFilterChange() {
    clearSlotSelection();
    updateScheduledAtHiddenInput();
    fetchWorkersViaDSS();
}

function getSelectedScheduleDatetime() {
    const dateInput = document.getElementById('filterBookingDate')?.value;
    const slotInput = document.getElementById('filterBookingSlot')?.value;
    if (!dateInput) return null;
    if (!slotInput) return null;
    if (slotInput === 'immediate') {
        const now = new Date();
        const y = now.getFullYear();
        const m = String(now.getMonth() + 1).padStart(2, '0');
        const d = String(now.getDate()).padStart(2, '0');
        const hours = String(now.getHours()).padStart(2, '0');
        const mins = String(now.getMinutes()).padStart(2, '0');
        return `${y}-${m}-${d} ${hours}:${mins}:00`;
    }
    const slotTime = (slotInput && slotInput.length === 5) ? (slotInput + ':00') : (slotInput || '10:00:00');
    return `${dateInput} ${slotTime}`;
}

function updateScheduledAtHiddenInput() {
    const dt = getSelectedScheduleDatetime();
    const hidden = document.getElementById('inputScheduledAt');
    if (hidden) hidden.value = dt || '';

    const display = document.getElementById('step2AppointmentDisplay');
    if (display && !dt) display.textContent = 'Choose a date and time in Step 1';
    const slotSelect = document.getElementById('filterBookingSlot');
    const dateInput = document.getElementById('filterBookingDate')?.value;
    if (display && dt) {
        const d = new Date(dateInput + 'T00:00:00');
        const dateStr = d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' });
        const timeLabel = slotSelect?.value === 'immediate'
            ? 'Immediate / ASAP'
            : (slotSelect?.selectedOptions[0]?.textContent || slotSelect?.value || '10:00 AM');
        display.textContent = `${dateStr} at ${timeLabel}`;
    }
    updateLiveSummary();
}

function onSortChange() {
    fetchWorkersViaDSS();
}

let discoverySequence = 0, discoveryController = null, discoveryState = 'loading';
function changeSearchAppointment() {
    const field = document.getElementById('filterBookingDate');
    field?.scrollIntoView({ block: 'center' });
    field?.focus();
}
function clearSearchFilters() {
    document.getElementById('filterCategory').value = '';
    const date = document.getElementById('filterBookingDate');
    date.value = date.min;
    document.getElementById('filterBookingSlot').value = '';
    document.getElementById('dssSortSelect').value = 'recommended';
    for (const id of ['estimatedDurationSelect', 'searchDurationSelect']) {
        const duration = document.getElementById(id);
        if (duration) duration.value = '2';
    }
    clearSlotSelection();
    updateScheduledAtHiddenInput();
    onCategoryFilterChange();
}
function minimumLaborLabel(worker) {
    const hours = Number(worker.minimum_billable_hours ?? 1);
    const rate = Number(worker.hourly_rate);
    return `₱${(Math.round(rate * 100 * hours) / 100).toFixed(2)} minimum labor (${hours} h)`;
}

function renderSearchRecovery(container, failed) {
    container.innerHTML = '<div class="search-recovery"><h4></h4><p></p><div class="search-recovery-actions"></div></div>';
    container.querySelector('h4').textContent = failed ? 'Search could not load' : 'No workers match this appointment';
    container.querySelector('p').textContent = failed
        ? 'Your selections are saved on this page. Check your connection and try again.'
        : 'Try another date or start time, or adjust the duration if the work needs less time. You can also clear your filters to browse again.';
    const actions = container.querySelector('.search-recovery-actions');
    const add = (label, handler, primary) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn ' + (primary ? 'btn-primary' : 'btn-outline');
        button.textContent = label;
        button.addEventListener('click', handler);
        actions.append(button);
    };
    if (failed) add('Retry search', fetchWorkersViaDSS, true);
    else {
        add('Change date or time', changeSearchAppointment, true);
        add('Clear filters', clearSearchFilters, false);
    }
}
function fetchWorkersViaDSS() {
    const sequence = ++discoverySequence;
    discoveryState = 'loading';
    discoveryController?.abort();
    const controller = discoveryController = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 12000);
    const cat = document.getElementById('filterCategory')?.value || '';
    const dateVal = document.getElementById('filterBookingDate')?.value || '';
    const slotVal = document.getElementById('filterBookingSlot')?.value || '';
    const btn = document.getElementById('btnRefreshWorkers');
    const overlayText = document.getElementById('mapOverlayText');
    const listContainer = document.getElementById('workersListContainer');
    const countLabel = document.getElementById('workerCountLabel');
    const summary = document.getElementById('discoverySummary');
    if (!Number.isFinite(customerLat) || !Number.isFinite(customerLng)) {
        clearTimeout(timeout);
        discoveryState = 'idle';
        if (listContainer) { listContainer.textContent = 'Choose and pin the service destination to see nearby workers.'; listContainer.removeAttribute('aria-busy'); }
        if (countLabel) countLabel.textContent = 'Select a destination';
        workersData = [];
        if (btn) { btn.disabled = false; btn.textContent = 'Search Bacolod Workers'; }
        if (overlayText) overlayText.textContent = 'Pin the service destination first';
        return;
    }
    if (summary) summary.textContent = [
        document.getElementById('filterCategory')?.selectedOptions[0]?.textContent || 'All services',
        dateVal,
        !slotVal || slotVal === 'immediate' ? 'Any eligible time' : slotVal
    ].filter(Boolean).join(' · ');
    listContainer?.setAttribute('aria-busy', 'true');

    const hourIcon = window.BOOKING_CONFIG?.svgIcons?.hourglass14 || '';
    const searchIcon = window.BOOKING_CONFIG?.svgIcons?.search14 || '';

    if (btn) {
        btn.innerHTML = `${hourIcon} Searching...`;
        btn.disabled = true;
    }
    if (overlayText) {
        overlayText.textContent = 'Finding verified workers in Bacolod City...';
    }

    if (map) {
        workerMarkers.forEach(m => map.removeLayer(m));
    }
    workerMarkers = [];

    const sortSelect = document.getElementById('dssSortSelect');
    const sortVal = sortSelect ? sortSelect.value : 'recommended';
    const lat = customerLat || BACOLOD_LAT;
    const lng = customerLng || BACOLOD_LNG;
    const baseUrl = window.BOOKING_CONFIG?.baseUrl || '';
    // Omit an absent location so the API can disclose its unchanged city-centre reference.
    const hasServiceCoordinates = Number.isFinite(customerLat) && Number.isFinite(customerLng);
    let url = baseUrl + '/api/dss.php?view=cards&sort=' + encodeURIComponent(sortVal)
        + (cat ? '&category=' + cat : '');
    if (dateVal) url += '&date=' + encodeURIComponent(dateVal);
    if (slotVal) url += '&slot=' + encodeURIComponent(slotVal);

    url += '&duration_hours=' + encodeURIComponent(document.getElementById('estimatedDurationSelect')?.value || '2');
    if (listContainer) listContainer.textContent = 'Checking eligible workers...';
    if (countLabel) countLabel.textContent = 'Checking availability...';
    workersData = [];
    const request = { signal: controller.signal };
    if (hasServiceCoordinates) {
        request.method = 'POST';
        request.body = new URLSearchParams({ lat, lng });
    }
    fetch(url, request)
        .then(async res => { const data = await res.json(); if (!res.ok) throw new Error(data.error || 'Unable to load workers.'); return data; })
        .then(data => {
            if (sequence !== discoverySequence) return;
            if (btn) {
                btn.innerHTML = `${searchIcon} Search Bacolod Workers`;
                btn.disabled = false;
            }

            if (data.error) throw new Error(data.error);

            const workers = Array.isArray(data) ? data : (data.workers || []);
            workersData = workers;
            discoveryState = 'ready';
            const worker = getSelectedWorker();
            const match = worker && workers.find(w => Number(w.id) === Number(worker.id));
            const feedback = document.getElementById('bookingSearchFeedback');
            if (feedback) feedback.textContent = worker && !match
                ? `${worker.name} doesn’t match this search. Try another date, time or duration, or choose another worker.`
                : '';
            if (match) {
                selectedWorker = match;
                updateStep2WorkerUI(match);
            }
            if (document.getElementById('filterBookingSlotError')?.textContent.startsWith('Availability is being checked.')) {
                clearBookingFieldError(document.getElementById('filterBookingSlot'));
            }
            if (countLabel) {
                countLabel.textContent = `${workers.length} eligible worker${workers.length === 1 ? '' : 's'}`;
            }
            if (overlayText) {
                overlayText.textContent = `${workers.length} eligible worker${workers.length === 1 ? '' : 's'} in Bacolod City`;
            }

            if (!listContainer) return;
            listContainer.innerHTML = '';

            if (workers.length === 0) {
                renderSearchRecovery(listContainer, false);
                return;
            }

            const bounds = [];
            if (customerMarker) {
                bounds.push([customerLat || BACOLOD_LAT, customerLng || BACOLOD_LNG]);
            }

            // Radial separation for identical coords
            const coordGroups = {};
            workers.forEach(w => {
                if (w.lat && w.lng) {
                    const key = `${Number(w.lat).toFixed(4)},${Number(w.lng).toFixed(4)}`;
                    if (!coordGroups[key]) coordGroups[key] = [];
                    coordGroups[key].push(w);
                }
            });

            workers.forEach((w, idx) => {
                const ratingDisplay = getWorkerRatingDisplay(w);
                const presenceClass = w.can_book_immediate ? 'online' : (w.is_busy ? 'busy' : 'offline');
                const disp = {
                    presenceClass,
                    presenceText: w.status_label || 'Check schedule',
                    labelClass: presenceClass,
                    statusLabel: w.can_book_immediate
                        ? 'Online · Check appointment schedule'
                        : (w.accepts_advance_booking ? 'Advance Booking Available' : (w.status_label || 'Offline · Check Schedule')),
                    disclaimer: 'Check availability for your selected appointment.'
                };
                const currentSel = getSelectedWorker();
                const isSelected = currentSel && Number(currentSel.id) === Number(w.id);
                const isTopMatch = idx === 0 && sortVal === 'recommended';

                const avatarImg = w.avatar
                    ? `<img src="${w.avatar}" alt="${w.name}" style="width:38px;height:38px;border-radius:50%;object-fit:cover;">`
                    : `<div style="width:38px;height:38px;border-radius:50%;background:var(--color-primary);color:#fff;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:1rem;">${w.name.charAt(0)}</div>`;

                let marker = null;
                if (map && w.lat && w.lng) {
                    let markerLat = Number(w.lat);
                    let markerLng = Number(w.lng);
                    const coordKey = `${markerLat.toFixed(4)},${markerLng.toFixed(4)}`;
                    const group = coordGroups[coordKey] || [];
                    if (group.length > 1) {
                        const groupIdx = group.indexOf(w);
                        const angle = (2 * Math.PI * groupIdx) / group.length;
                        const offsetRadius = 0.00035;
                        markerLat += offsetRadius * Math.sin(angle);
                        markerLng += offsetRadius * Math.cos(angle);
                    }

                    const markerColor = w.can_book_immediate ? '#10B981' : (w.accepts_advance_booking ? '#F59E0B' : '#64748B');
                    const statusClass = w.can_book_immediate ? 'status-online' : (w.accepts_advance_booking ? 'status-advance' : 'status-offline');
                    const initial = w.name ? escapeWorkerMapText(w.name.charAt(0).toUpperCase()) : 'W';
                    const pinAvatarHtml = w.avatar
                        ? `<img src="${w.avatar}" alt="${escapeWorkerMapText(w.name)}" class="fixit-pin-avatar-img">`
                        : `<span class="fixit-pin-avatar-initial">${initial}</span>`;

                    const pinHtml = `
                        <div class="fixit-worker-pin ${statusClass} ${isSelected ? 'is-selected' : ''}" data-worker-id="${w.id}" title="${escapeWorkerMapText(w.name)} (${escapeWorkerMapText(w.status_label || 'Availability verified')})">
                            ${w.can_book_immediate ? '<div class="fixit-pin-pulse"></div>' : ''}
                            <svg class="fixit-pin-shape" width="38" height="48" viewBox="0 0 38 48" fill="none" xmlns="http://www.w3.org/2000/svg">
                                <path d="M19 46C19 46 35 29 35 18C35 8.611 27.837 1 19 1C10.163 1 3 8.611 3 18C3 29 19 46 19 46Z" fill="${markerColor}" stroke="#ffffff" stroke-width="2.5"/>
                            </svg>
                            <div class="fixit-pin-avatar">
                                ${pinAvatarHtml}
                            </div>
                            <span class="fixit-pin-dot ${statusClass}"></span>
                        </div>
                    `;

                    marker = L.marker([markerLat, markerLng], {
                        icon: L.divIcon({
                            className: 'fixit-worker-pin-container worker-availability-marker',
                            html: pinHtml,
                            iconSize: [38, 48],
                            iconAnchor: [19, 46],
                            popupAnchor: [0, -48]
                        })
                    }).addTo(map);
                    marker._workerId = w.id;

                    const filterCatVal = document.getElementById('filterCategory')?.value || '';
                    const escapeName = escapeWorkerMapText(w.name);
                    const escapeService = escapeWorkerMapText(w.service || 'Skilled Professional');
                    const hourlyRateFormatted = Number(w.hourly_rate || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                    const distFormatted = (w.distance_km !== null && w.distance_km !== undefined)
                        ? `${Number(w.distance_km).toFixed(2)} km straight-line`
                        : 'Bacolod City';

                    const statusBadgeText = disp.statusLabel;

                    const statusBadgeClass = w.can_book_immediate ? 'badge-available' : (w.accepts_advance_booking ? 'badge-advance' : 'badge-offline');

                    const popupAvatar = w.avatar
                        ? `<img src="${w.avatar}" alt="${escapeName}" class="popup-avatar-img">`
                        : `<div class="popup-avatar-placeholder">${initial}</div>`;

                    const ratingContent = ratingDisplay.hasReviews
                        ? `<span class="popup-rating-stars"><svg width="13" height="13" fill="#F59E0B" viewBox="0 0 24 24"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg> <strong>${ratingDisplay.label}</strong> <span class="popup-review-count">(${ratingDisplay.reviewCount})</span></span>`
                        : `<span class="popup-rating-new"><svg width="12" height="12" fill="#10B981" viewBox="0 0 24 24"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg> ${ratingDisplay.label}</span>`;

                    const ctaLabel = 'Choose worker';

                    const popupScore = w.score_breakdown?.match_pct;
                    const popupHtml = `
                        <div class="fixit-rich-popup-card">
                            <div class="popup-card-header">
                                <div class="popup-avatar-wrapper">
                                    ${popupAvatar}
                                    <span class="popup-status-indicator ${disp.presenceClass}" title="${escapeWorkerMapText(disp.presenceText)}"></span>
                                </div>
                                <div class="popup-header-info">
                                    <div class="popup-name-row">
                                        <h4 class="popup-worker-name">${escapeName}</h4>
                                        ${w.is_verified ? '<span class="popup-verified-badge" title="Verified Professional"><svg width="13" height="13" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"/></svg></span>' : ''}
                                    </div>
                                    <div class="popup-service-tag">${escapeService}</div>
                                </div>
                            </div>

                            <div class="popup-card-body">
                                <div class="popup-stats-row">
                                    <div class="popup-stat-item">
                                        ${ratingContent}
                                    </div>
                                    <div class="popup-stat-item popup-rate">
                                        <span class="popup-price-label">₱${hourlyRateFormatted}</span><small>/hr</small>
                                    </div>
                                </div>

                                <div class="popup-meta-row">
                                    <span class="popup-status-pill ${statusBadgeClass}">
                                        <span class="popup-pill-dot"></span> ${escapeWorkerMapText(statusBadgeText)}
                                    </span>
                                    <span class="popup-dist-text" title="Straight-line distance from pinned address">${distFormatted}</span>
                                </div>
                            </div>

                            <p class="booking-help">Bacolod City · ${minimumLaborLabel(w)}<br><span style="font-size:0.68rem;color:var(--text-muted);display:block;margin-top:2px;">${escapeWorkerMapText(disp.disclaimer)}</span></p>
                            <p class="dss-map-score">Ranking score: ${Number.isFinite(popupScore) ? popupScore : 'Unavailable'} / 100 · Approximate straight-line distance</p>
                            <button type="button" class="btn btn-ghost btn-sm" data-dss-worker-id="${Number(w.id)}" aria-controls="dssPopover_${Number(w.id)}" aria-expanded="false" onclick="toggleRankPopover(event, ${Number(w.id)})">Why this ranking?</button>
                            <div class="popup-card-actions">
                                <a href="${baseUrl}/customer/worker_profile.php?id=${w.id}${filterCatVal ? '&category=' + encodeURIComponent(filterCatVal) : ''}" target="_blank" class="popup-btn-profile" onclick="openWorkerProfileModal('${w.id}', '${filterCatVal || ''}'); return false;">
                                    Profile
                                </a>
                                <button type="button" class="btn-worker-map-select popup-btn-select" data-worker-id="${w.id}">
                                    ${ctaLabel}
                                </button>
                            </div>
                        </div>
                    `;

                    marker.bindPopup(popupHtml, {
                        className: 'fixit-custom-leaflet-popup',
                        closeButton: true,
                        autoPan: true,
                        autoPanPadding: [35, 35],
                        maxWidth: 290,
                        minWidth: 260
                    });

                    // Interactive click & hover behavior
                    let markerHoverTimer = null;
                    marker.on('mouseover', function () {
                        clearTimeout(markerHoverTimer);
                        marker.openPopup();
                        const pinEl = marker.getElement()?.querySelector('.fixit-worker-pin');
                        if (pinEl) pinEl.classList.add('is-hovered');
                    });

                    marker.on('mouseout', function () {
                        const pinEl = marker.getElement()?.querySelector('.fixit-worker-pin');
                        if (pinEl) pinEl.classList.remove('is-hovered');
                        markerHoverTimer = setTimeout(() => {
                            const popupEl = map.getContainer().querySelector('.leaflet-popup');
                            const isHoveringPopup = popupEl && popupEl.matches(':hover');
                            const isCurrentSelected = getSelectedWorker() && Number(getSelectedWorker().id) === Number(w.id);
                            if (!isHoveringPopup && !isCurrentSelected) {
                                marker.closePopup();
                            }
                        }, 350);
                    });

                    marker.on('click', function () {
                        clearTimeout(markerHoverTimer);
                        const card = document.querySelector(`.step1-worker-card[data-worker-id="${w.id}"]`);
                        if (card) {
                            card.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                            card.classList.remove('card-flash-highlight');
                            void card.offsetWidth;
                            card.classList.add('card-flash-highlight');
                        }
                    });

                    workerMarkers.push(marker);
                    bounds.push([markerLat, markerLng]);
                }

                // Add Card to List (2-Column Financial Grid Layout)
                const item = document.createElement('div');
                item.className = 'step1-worker-card' + (isSelected ? ' selected' : '');
                item.dataset.workerId = w.id;
                item.style.cursor = 'pointer';

                item.addEventListener('mouseenter', () => {
                    if (marker && map) {
                        marker.openPopup();
                        const pinEl = marker.getElement()?.querySelector('.fixit-worker-pin');
                        if (pinEl) pinEl.classList.add('highlighted-pin');
                    }
                });

                item.addEventListener('mouseleave', () => {
                    const isCurrentSelected = getSelectedWorker() && Number(getSelectedWorker().id) === Number(w.id);
                    if (marker && !isCurrentSelected) {
                        marker.closePopup();
                    }
                    const pinEl = marker?.getElement()?.querySelector('.fixit-worker-pin');
                    if (pinEl) pinEl.classList.remove('highlighted-pin');
                });

                item.onclick = (e) => {
                    if (e.target.closest('button, a, .dss-rank-popover')) return;
                    if (marker && map) {
                        map.setView(marker.getLatLng(), 15, { animate: true });
                        marker.openPopup();
                    }
                };

                const cardAvatarHtml = `
                    <div class="worker-avatar-wrap">
                        ${w.avatar
                        ? `<img src="${w.avatar}" class="worker-avatar-thumb" alt="${escapeWorkerMapText(w.name)}">`
                        : `<div class="worker-avatar-placeholder">${w.name ? escapeWorkerMapText(w.name.charAt(0).toUpperCase()) : 'W'}</div>`
                    }
                        <span class="worker-status-dot-badge ${disp.presenceClass}" title="${escapeWorkerMapText(disp.presenceText)}"></span>
                    </div>
                `;

                const verifiedBadge = w.is_verified
                    ? `<span class="verified-pro-tag"><svg width="10" height="10" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"/></svg> Verified Pro</span>`
                    : '';

                const sb = w.score_breakdown || {};
                const pts = sb.points || {};
                const weights = sb.weights || {};
                const matchPct = sb.match_pct;

                const dssRankPopoverHtml = renderDssBreakdown(w);

                // Curate non-repetitive highlights
                const curatedChips = [];
                if (w.experience && Number(w.experience) >= 2) {
                    curatedChips.push(`<span class="worker-curated-chip"><svg width="11" height="11" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg> ${w.experience}+ yrs exp</span>`);
                }
                if (w.certifications && w.certifications.length > 0) {
                    curatedChips.push(`<span class="worker-curated-chip highlight"><svg width="11" height="11" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M6.267 3.455a3.066 3.066 0 001.745-.723 3.066 3.066 0 013.976 0 3.066 3.066 0 001.745.723 3.066 3.066 0 012.812 2.812c.051.643.304 1.254.723 1.745a3.066 3.066 0 010 3.976 3.066 3.066 0 00-.723 1.745 3.066 3.066 0 01-2.812 2.812 3.066 3.066 0 00-1.745.723 3.066 3.066 0 01-3.976 0 3.066 3.066 0 00-1.745-.723 3.066 3.066 0 01-2.812-2.812 3.066 3.066 0 00-.723-1.745 3.066 3.066 0 010-3.976 3.066 3.066 0 00.723-1.745 3.066 3.066 0 012.812-2.812zm7.44 5.252a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/></svg> Certified</span>`);
                } else if (Number(w.avg_rating || 0) >= 4.8 && Number(w.review_count || 0) >= 5) {
                    curatedChips.push(`<span class="worker-curated-chip highlight">Customer rating: ${Number(w.avg_rating).toFixed(1)} / 5</span>`);
                } else if (w.total_jobs && Number(w.total_jobs) >= 10) {
                    curatedChips.push(`<span class="worker-curated-chip highlight">⚡ Experienced</span>`);
                }

                const filterCatVal = document.getElementById('filterCategory')?.value || '';

                // 2-Column Worker Card: Main Details (Left) + Financial/CTA (Right)
                item.innerHTML = `
                    ${isTopMatch ? `<div class="worker-card-ribbon"><svg width="10" height="10" fill="currentColor" viewBox="0 0 20 20"><path d="M9.049 2.927c.3-.921 1.603-.921 1.902 0l1.07 3.292a1 1 0 00.95.69h3.462c.969 0 1.371 1.24.588 1.81l-2.8 2.034a1 1 0 00-.364 1.118l1.07 3.292c.3.921-.755 1.688-1.54 1.118l-2.8-2.034a1 1 0 00-1.175 0l-2.8 2.034c-.784.57-1.838-.197-1.539-1.118l1.07-3.292a1 1 0 00-.364-1.118L2.98 8.72c-.783-.57-.38-1.81.588-1.81h3.461a1 1 0 00.951-.69l1.07-3.292z"/></svg> First by ranking score</div>` : ''}
                    ${dssRankPopoverHtml}

                    <div class="worker-card-main-col">
                        <div class="worker-card-identity">
                            ${cardAvatarHtml}
                            <div style="flex:1;min-width:0;">
                                <div class="worker-name-group">
                                    <h4 class="worker-name-heading">${escapeWorkerMapText(w.name)}</h4>
                                    ${verifiedBadge}
                                </div>
                                <div class="worker-service-name" style="margin-top:2px;">
                                    <svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                                    ${escapeWorkerMapText(w.service || 'Skilled Professional')}
                                </div>
                                <div class="worker-meta-stats" style="margin-top:4px;">
                                    <span class="meta-stat-item meta-rating-val">
                                        ${ratingDisplay.hasReviews
                        ? `<svg width="12" height="12" fill="#F59E0B" viewBox="0 0 24 24"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>
                                               ${ratingDisplay.label} <span style="color:var(--text-muted);font-weight:normal;">(${ratingDisplay.reviewCount})</span>`
                        : ratingDisplay.label}
                                    </span>
                                    <span class="meta-stat-sep">•</span>
                                    <span class="meta-stat-item"><span>${w.total_jobs || 0} jobs</span></span>
                                </div>
                            </div>
                        </div>

                        ${curatedChips.length > 0 ? `
                            <div class="worker-curated-chips">
                                ${curatedChips.join('')}
                            </div>
                        ` : ''}

                        <div class="worker-availability-label ${disp.labelClass}" style="margin-top:2px;">
                            <span class="avail-status-dot"></span>
                            <span class="avail-status-text">${escapeWorkerMapText(disp.statusLabel)}</span>
                        </div>
                        <div class="worker-schedule-disclaimer">
                            ${escapeWorkerMapText(disp.disclaimer)}
                        </div>
                    </div>

                    <div class="worker-card-financial-col">
                        <div>
                            <div class="worker-price-group">
                                <span class="worker-hourly-rate">₱${Number(w.hourly_rate).toFixed(2)}</span>
                                <span class="worker-rate-unit">/hr</span>
                                <div class="worker-price-subtext">${minimumLaborLabel(w)}<br>Service area: Bacolod City</div>
                            </div>
                        </div>

                        <div class="worker-card-ranking">
                            <button type="button" class="dss-match-badge-btn" onclick="toggleRankPopover(event, '${w.id}')" title="View ranking explanation" aria-label="Ranking explanation for ${escapeWorkerMapText(w.name)}" data-dss-worker-id="${Number(w.id)}" aria-controls="dssPopover_${Number(w.id)}" aria-expanded="false">
                                <svg width="11" height="11" fill="currentColor" viewBox="0 0 24 24"><path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z"/></svg>
                                <span>${Number.isFinite(sb.match_pct) ? sb.match_pct : 'Unavailable'} / 100</span>
                                <span class="dss-why-text">(Why?)</span>
                            </button>
                            <span class="distance-pill" title="Straight-line distance from Bacolod location">
                                <svg width="10" height="10" fill="currentColor" viewBox="0 0 24 24"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5a2.5 2.5 0 0 1 0-5 2.5 2.5 0 0 1 0 5z"/></svg>
                                ${Number.isFinite(w.distance_km) ? w.distance_km.toFixed(1) + ' km straight-line' : 'Distance unavailable'}
                            </span>
                        </div>

                        <div class="worker-card-buttons">
                            <button type="button" class="btn-worker-card-select" data-worker-id="${w.id}">
                                Choose worker
                            </button>
                            <a href="${baseUrl}/customer/worker_profile.php?id=${w.id}${filterCatVal ? '&category=' + encodeURIComponent(filterCatVal) : ''}" target="_blank" class="btn-card-profile" onclick="event.stopPropagation(); openWorkerProfileModal('${w.id}', '${filterCatVal || ''}'); return false;">
                                View Profile
                            </a>
                        </div>
                    </div>
                `;

                // Bind selectWorker click explicitly
                const cardBtn = item.querySelector('.btn-worker-card-select');
                if (cardBtn) {
                    cardBtn.addEventListener('click', (e) => {
                        e.stopPropagation();
                        selectWorker(w);
                    });
                }

                listContainer.appendChild(item);
            });

            if (map && bounds.length > 0) {
                map.fitBounds(bounds, { padding: [40, 40], maxZoom: 14 });
            }
        })
        .catch(err => {
            if (sequence !== discoverySequence) return;
            discoveryState = 'failed';
            if (listContainer) renderSearchRecovery(listContainer, true);
            if (countLabel) countLabel.textContent = 'Availability unavailable';
            console.error('Error fetching workers:', err);
            if (btn) {
                btn.innerHTML = `${searchIcon} Search Bacolod Workers`;
                btn.disabled = false;
            }
            if (overlayText) {
                overlayText.textContent = 'Error loading workers. Please retry.';
            }
        }).finally(() => {
            clearTimeout(timeout);
            if (sequence === discoverySequence) listContainer?.setAttribute('aria-busy', 'false');
        });
}

// ── Schedule Picker ──────────────────────────────────────────────
function initSchedulePickerForWorker(worker) {
    const lbl = document.getElementById('scheduleWorkerNameLabel');
    if (lbl && worker) lbl.textContent = worker.name;

    calViewDate = new Date();
    selectedDateStr = getTodayStr();
    renderCalendar();
    selectCalendarDate(selectedDateStr);
}

function getTodayStr() {
    const d = new Date();
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
}

function getMaxDateStr() {
    const inputMax = document.getElementById('filterBookingDate')?.getAttribute('max');
    if (inputMax && /^\d{4}-\d{2}-\d{2}$/.test(inputMax)) {
        return inputMax;
    }
    return null;
}

function renderCalendar() {
    const grid = document.getElementById('calDaysGrid');
    const label = document.getElementById('calMonthYearLabel');
    if (!grid || !label) return;

    const year = calViewDate.getFullYear();
    const month = calViewDate.getMonth();
    const monthNames = ['January', 'February', 'March', 'April', 'May', 'June',
        'July', 'August', 'September', 'October', 'November', 'December'];
    label.textContent = `${monthNames[month]} ${year}`;

    grid.innerHTML = '';

    const firstDayIndex = new Date(year, month, 1).getDay();
    const totalDays = new Date(year, month + 1, 0).getDate();
    const todayStr = getTodayStr();
    const maxStr = getMaxDateStr();

    for (let i = 0; i < firstDayIndex; i++) {
        const emptyCell = document.createElement('div');
        emptyCell.className = 'cal-day-cell empty';
        grid.appendChild(emptyCell);
    }

    for (let d = 1; d <= totalDays; d++) {
        const dayStr = `${year}-${String(month + 1).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
        const cell = document.createElement('button');
        cell.type = 'button';
        cell.className = 'cal-day-cell';
        cell.textContent = d;
        cell.setAttribute('role', 'gridcell');
        cell.setAttribute('aria-label', `${monthNames[month]} ${d}, ${year}`);

        if (dayStr < todayStr || (maxStr && dayStr > maxStr)) {
            cell.classList.add('disabled');
            cell.disabled = true;
        } else {
            if (dayStr === todayStr) {
                cell.classList.add('today');
            }
            if (dayStr === selectedDateStr) {
                cell.classList.add('selected');
            }
            cell.onclick = () => selectCalendarDate(dayStr);
        }
        grid.appendChild(cell);
    }

    const now = new Date();
    const isCurrentMonth = (year === now.getFullYear() && month === now.getMonth());
    const btnPrev = document.getElementById('btnCalPrev');
    if (btnPrev) btnPrev.disabled = isCurrentMonth;
}

function changeCalendarMonth(delta) {
    calViewDate.setMonth(calViewDate.getMonth() + delta);
    renderCalendar();
}

let slotRequestSeq = 0;
let slotAbortController = null;
let slotValidationPending = false;

function bookingDurationChanged(source) {
    if (source) {
        for (const id of ['estimatedDurationSelect', 'searchDurationSelect']) {
            const input = document.getElementById(id);
            if (input && input !== source) input.value = source.value;
        }
    }
    fetchWorkersViaDSS();
    updateCostBreakdown();
    const worker = getSelectedWorker();
    if (worker && selectedDateStr) {
        fetchWorkerSlots(worker.id, selectedDateStr, window.BOOKING_CONFIG?.baseUrl || '');
    }
}

function selectCalendarDate(dateStr) {
    selectedDateStr = dateStr;
    renderCalendar();

    if (selectedSlotDatetime && !selectedSlotDatetime.startsWith(dateStr)) {
        clearSlotSelection();
    }

    const dateObj = new Date(dateStr + 'T00:00:00');
    const dateDisplay = dateObj.toLocaleDateString('en-US', {
        weekday: 'short', month: 'short', day: 'numeric', year: 'numeric'
    });
    const headerDate = document.getElementById('slotsHeaderDate');
    if (headerDate) headerDate.textContent = dateDisplay;

    const worker = getSelectedWorker();
    const baseUrl = window.BOOKING_CONFIG?.baseUrl || '';
    if (worker && worker.id) {
        fetchWorkerSlots(worker.id, dateStr, baseUrl);
    } else {
        const container = document.getElementById('slotsContainer');
        if (container) {
            container.innerHTML = '<div style="text-align:center;padding:1.5rem;color:var(--text-muted);font-size:0.85rem;">Please select a worker first to view slots.</div>';
        }
    }
}

function fetchWorkerSlots(workerId, dateStr, baseUrl) {
    const container = document.getElementById('slotsContainer');
    const countLabel = document.getElementById('slotsHeaderCount');
    if (!container) return;

    container.removeAttribute('role');
    container.removeAttribute('aria-label');
    if (slotAbortController) {
        slotAbortController.abort();
    }
    slotAbortController = new AbortController();
    const currentSeq = ++slotRequestSeq;
    slotValidationPending = true;
    const requestedDuration = document.getElementById('estimatedDurationSelect')?.value || '2';

    const hour20 = window.BOOKING_CONFIG?.svgIcons?.hourglass20 || '';
    container.innerHTML = `
        <div style="text-align:center;padding:2rem 1rem;color:var(--text-muted);font-size:0.85rem;">
            ${hour20}<br>
            <span style="display:inline-block;margin-top:6px;">Checking worker availability...</span>
        </div>
    `;
    if (countLabel) countLabel.textContent = '';

    fetch(baseUrl + '/api/worker_slots.php?worker_id=' + workerId + '&date=' + dateStr + '&duration_hours=' + encodeURIComponent(requestedDuration) + '&category=' + encodeURIComponent(getSelectedService()?.id || ''), {
        signal: slotAbortController.signal
    })
        .then(res => res.json())
        .then(data => {
            if (currentSeq !== slotRequestSeq) return;
            const activeWorker = getSelectedWorker();
            if (!activeWorker || Number(activeWorker.id) !== Number(workerId) || selectedDateStr !== dateStr) {
                return;
            }
            if (data.success) {
                activeWorker.hourly_rate = data.hourly_rate;
                activeWorker.minimum_billable_hours = data.minimum_billable_hours;
                updateCostBreakdown();
            }

            if (!data.success) {
                clearSlotSelection();
                container.innerHTML = `
                    <div style="text-align:center;padding:1.5rem;color:#EF4444;font-size:0.85rem;">
                        ${data.error || 'Failed to load schedule.'}
                        <div style="margin-top:8px;">
                            <button type="button" class="btn btn-ghost btn-sm" onclick="fetchWorkerSlots(${workerId}, '${dateStr}', '${baseUrl}')">Retry</button>
                        </div>
                    </div>
                `;
                return;
            }

            if (countLabel) {
                countLabel.textContent = `${data.available_count} of ${data.total_slots} available`;
            }

            if (!data.is_online && !data.accepts_advance_booking) {
                clearSlotSelection();
                container.innerHTML = '<div style="text-align:center;padding:1.5rem;color:var(--text-muted);font-size:.85rem">This worker is offline and has disabled advance booking. Their profile remains visible, but requests cannot be submitted.</div>';
                return;
            }

            container.innerHTML = '';

            // Verify if selectedSlotDatetime is still available among returned slots
            const isSelectedStillAvailable = data.slots && data.slots.some(s => s.datetime === selectedSlotDatetime && s.available);
            if (selectedSlotDatetime && !isSelectedStillAvailable) {
                clearSlotSelection();
                bookingToast.warning('Schedule changed', 'Choose another appointment time that fits the selected duration.');
            }

            if (!data.slots || data.slots.length === 0 || data.available_count === 0) {
                clearSlotSelection();
                const cal22 = window.BOOKING_CONFIG?.svgIcons?.calendar22 || '';
                const reasonText = (data.slots && data.slots.find(slot => slot.reason)?.reason) || 'No time slots are available for this date. Choose another date.';
                container.innerHTML = `
                    <div style="text-align:center;padding:2rem 1rem;color:var(--text-muted);font-size:0.85rem;background:var(--bg-card);border:1px dashed var(--border);border-radius:var(--radius-sm);">
                        <div style="color:var(--color-warning);margin-bottom:6px;">${cal22}</div>
                        <strong>No Open Slots on this Date</strong>
                        <p style="margin:4px 0 0;font-size:0.78rem;line-height:1.4;">
                            ${escapeWorkerMapText(reasonText)}
                        </p>
                    </div>
                `;
                return;
            }

            const clock14 = window.BOOKING_CONFIG?.svgIcons?.clock14 || '';

            data.slots.forEach(slot => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'slot-btn';
                btn.setAttribute('role', 'radio');
                btn.setAttribute('aria-label', `${slot.label} ${slot.status}`);
                const isSelected = selectedSlotDatetime === slot.datetime;
                btn.setAttribute('aria-checked', String(isSelected));
                if (isSelected) btn.classList.add('active');

                let statusPillClass = 'slot-status-pill available';
                let statusPillText = 'Available';

                if (slot.status === 'booked') {
                    statusPillClass = 'slot-status-pill booked';
                    statusPillText = 'Booked';
                    btn.disabled = true;
                } else if (slot.status === 'past') {
                    statusPillClass = 'slot-status-pill past';
                    statusPillText = 'Past';
                    btn.disabled = true;
                } else if (slot.status === 'unavailable') {
                    statusPillClass = 'slot-status-pill past';
                    statusPillText = 'Unavailable';
                    btn.disabled = true;
                }

                btn.innerHTML = `
                    <span style="display:flex;align-items:center;gap:6px;">
                        ${clock14} ${slot.label}
                    </span>
                    <span class="slot-selection-indicator" aria-hidden="true"></span>
                    <span class="${statusPillClass}">${statusPillText}</span>
                `;

                if (slot.available) {
                    btn.onclick = () => selectSlot(slot, btn);
                    btn.addEventListener('keydown', event => {
                        const backwards = event.key === 'ArrowUp' || event.key === 'ArrowLeft';
                        const forwards = event.key === 'ArrowDown' || event.key === 'ArrowRight';
                        if (!backwards && !forwards) return;

                        const enabledRadios = Array.from(container.querySelectorAll('.slot-btn:not(:disabled)'));
                        const currentIndex = enabledRadios.indexOf(btn);
                        if (currentIndex < 0 || !enabledRadios.length) return;
                        event.preventDefault();
                        const offset = backwards ? -1 : 1;
                        const nextIndex = (currentIndex + offset + enabledRadios.length) % enabledRadios.length;
                        enabledRadios[nextIndex].focus();
                        enabledRadios[nextIndex].click();
                    });
                }

                container.appendChild(btn);
            });
            syncSlotRadioState(container);
        })
        .catch(err => {
            if (err.name === 'AbortError') return;
            if (currentSeq !== slotRequestSeq) return;
            clearSlotSelection();
            container.innerHTML = `
                <div style="text-align:center;padding:1.5rem;color:#EF4444;font-size:0.85rem;">
                    Error checking schedule. <button type="button" class="btn btn-ghost btn-sm" onclick="fetchWorkerSlots(${workerId}, '${dateStr}', '${baseUrl}')">Retry</button>
                </div>
            `;
        }).finally(() => { if (currentSeq === slotRequestSeq) slotValidationPending = false; });
}

function selectSlot(slot, btnEl) {
    selectedSlotDatetime = slot.datetime;
    const hidden = document.getElementById('inputScheduledAt');
    if (hidden) hidden.value = slot.datetime.replace(' ', 'T');

    document.querySelectorAll('.slot-btn').forEach(b => {
        b.classList.remove('active');
        b.setAttribute('aria-checked', 'false');
    });
    if (btnEl) {
        btnEl.classList.add('active');
        btnEl.setAttribute('aria-checked', 'true');
    }
    syncSlotRadioState();

    const sumBox = document.getElementById('selectedSlotSummary');
    const sumText = document.getElementById('selectedSlotSummaryText');
    if (sumBox && sumText) {
        const d = new Date(slot.datetime.replace(' ', 'T'));
        const formatted = d.toLocaleDateString('en-US', {
            weekday: 'short', month: 'short', day: 'numeric', year: 'numeric'
        }) + ' at ' + slot.label;
        sumText.textContent = formatted;
        sumBox.style.display = 'flex';
    }

    const alertBox = document.getElementById('step2ValidationAlert');
    if (alertBox) alertBox.style.display = 'none';

    updateLiveSummary();
}

// ── DSS Rank Breakdown Popovers ──────────────────────────────────
let lastDssTrigger = null;
window.closeAllRankPopovers = function (e, restoreFocus = false) {
    if (e) e.stopPropagation();
    document.querySelectorAll('.dss-rank-popover').forEach(p => { p.hidden = true; p.style.display = 'none'; });
    document.querySelectorAll('[data-dss-worker-id]').forEach(b => b.setAttribute('aria-expanded', 'false'));
    if (restoreFocus && lastDssTrigger?.isConnected) lastDssTrigger.focus();
};
window.toggleRankPopover = function (e, id) {
    if (e) e.stopPropagation();
    const target = document.getElementById('dssPopover_' + Number(id));
    if (!target) { bookingToast.info('Ranking details unavailable', 'Refresh the current search or choose a valid schedule to view this worker’s ranking.'); return; }
    const wasOpen = !target.hidden;
    closeAllRankPopovers();
    if (wasOpen) return;
    lastDssTrigger = e?.currentTarget || document.querySelector('.dss-match-badge-btn[data-dss-worker-id="' + Number(id) + '"]');
    document.querySelectorAll('[data-dss-worker-id="' + Number(id) + '"]').forEach(b => b.setAttribute('aria-expanded', 'true'));
    target.hidden = false; target.style.display = 'block'; target.scrollIntoView({ block: 'nearest' }); target.focus({ preventScroll: true });
};
document.addEventListener('click', e => { if (!e.target.closest('.dss-rank-popover')) closeAllRankPopovers(); });
document.addEventListener('keydown', e => { if (e.key === 'Escape' && document.querySelector('.dss-rank-popover:not([hidden])')) { e.preventDefault(); closeAllRankPopovers(e, true); } });

// ── Duplicate Submission & Repeated Click Defense ─────────────────
function initBookingFormSubmission() {
    const form = document.getElementById('bookingMainForm');
    const submitBtn = document.getElementById('btnConfirmBook');
    const status = document.getElementById('bookingSubmitStatus');
    const historyLink = document.getElementById('bookingCheckHistory');
    if (!form || !submitBtn || !status || !historyLink) return;

    function showUnknownOutcome() {
        status.textContent = 'We haven’t received confirmation yet. Look for this worker and appointment in Booking History. If the request isn’t there yet, wait and refresh before trying again.';
        historyLink.hidden = false;
    }

    form.addEventListener('submit', e => {
        if (isSubmitting || submitBtn.disabled) {
            e.preventDefault();
            return;
        }
        if (!validateStep2()) {
            e.preventDefault();
            return;
        }
        if (currentStep !== 3) {
            e.preventDefault();
            goToStep(3);
            return;
        }
        const agreement = document.getElementById('cancellationPolicyAgreement');
        if (agreement && !agreement.checked) {
            e.preventDefault();
            bookingFieldError(agreement.id, 'Read and agree to the cancellation policy before sending the request.');
            return;
        }
        if (navigator.onLine === false) {
            e.preventDefault();
            status.textContent = 'You’re offline. Reconnect and then send the request. Your details are still here.';
            return;
        }
        isSubmitting = true;
        submitBtn.disabled = true;
        status.textContent = 'Sending your request…';
        // Navigation may be slow even if the server has committed the booking.
        setTimeout(showUnknownOutcome, 15000);
    });
    window.addEventListener('pageshow', e => {
        if (e.persisted && isSubmitting) {
            submitBtn.disabled = true;
            showUnknownOutcome();
        }
    });
}

// ── Page Initialization ──────────────────────────────────────────
function initBooking() {
    document.addEventListener('click', e => {
        const button = e.target.closest('.btn-worker-map-select');
        if (!button) return;
        const worker = workersData.find(w => Number(w.id) === Number(button.dataset.workerId));
        if (worker) selectWorker(worker);
    });
    const cfg = window.BOOKING_CONFIG || {};
    const savedAddress = cfg.savedCustomerAddress;
    const savedAddressButton = document.getElementById('useSavedBookingAddress');
    const anotherAddressButton = document.getElementById('useAnotherBookingAddress');
    const addressHint = document.getElementById('bookingAddressChoiceHint');
    const destinationConfirmation = document.getElementById('destination');
    const setAddressChoice = (usingSaved) => {
        savedAddressButton?.setAttribute('aria-pressed', usingSaved ? 'true' : 'false');
        anotherAddressButton?.setAttribute('aria-pressed', usingSaved ? 'false' : 'true');
        if (addressHint) addressHint.textContent = usingSaved
            ? 'Your saved address is prefilled. Confirm the destination for this booking or choose another one.'
            : 'Enter the destination for this booking and set its pin on the map. Your saved default address will not change.';
    };
    savedAddressButton?.addEventListener('click', () => {
        if (!savedAddress) return;
        const street = document.getElementById('inputStreet');
        const barangay = document.getElementById('inputBarangay');
        const house = document.getElementById('inputHouse');
        if (street) street.value = savedAddress.street;
        if (barangay) barangay.value = savedAddress.barangay;
        if (house) house.value = savedAddress.house || '';
        if (destinationConfirmation) destinationConfirmation.checked = false;
        setCustomerLocation(Number(savedAddress.lat), Number(savedAddress.lng), true);
        map?.setView([Number(savedAddress.lat), Number(savedAddress.lng)], 15);
        setAddressChoice(true);
        updateLiveSummary();
        showManualPinConfirmation();
        fetchWorkersViaDSS();
    });
    anotherAddressButton?.addEventListener('click', () => {
        const street = document.getElementById('inputStreet');
        const barangay = document.getElementById('inputBarangay');
        const house = document.getElementById('inputHouse');
        if (street) street.value = '';
        if (barangay) barangay.value = '';
        if (house) house.value = '';
        if (destinationConfirmation) destinationConfirmation.checked = false;
        clearCustomerLocation();
        setAddressChoice(false);
        updateLiveSummary();
        fetchWorkersViaDSS();
        street?.focus();
    });
    ['inputHouse', 'inputStreet', 'inputBarangay'].forEach(id => {
        const field = document.getElementById(id);
        field?.addEventListener(id === 'inputBarangay' ? 'change' : 'input', () => {
            invalidateAddressLookup();
            if (destinationConfirmation) destinationConfirmation.checked = false;
            if (addressHint) addressHint.textContent = 'Your address changed. Check the map pin, move it if needed, then confirm the address and pin for this booking.';
            if (savedAddressButton) setAddressChoice(false);
            clearCustomerLocation();
            fetchWorkersViaDSS();
        });
    });
    if (savedAddressButton) setAddressChoice(!cfg.restoringDraft);
    document.addEventListener('input', e => {
        if (e.target.id) clearBookingFieldError(e.target);
    });
    document.addEventListener('change', e => {
        if (e.target.id) clearBookingFieldError(e.target);
    });
    if (cfg.preselectedWorker) {
        selectedWorker = cfg.preselectedWorker;
    }
    if (cfg.preselectedCategory) {
        selectedServiceId = Number(cfg.preselectedCategory);
        const catSelect = document.getElementById('filterCategory');
        if (catSelect) catSelect.value = selectedServiceId;
    }
    const restoredLat = Number(document.getElementById('postLat')?.value);
    const restoredLng = Number(document.getElementById('postLng')?.value);
    if (isWithinBacolodPolygon(restoredLat, restoredLng)) {
        customerLat = restoredLat;
        customerLng = restoredLng;
        hasCustomCustomerPin = true;
    } else if (!cfg.restoringDraft && isWithinBacolodPolygon(Number(cfg.customerLat), Number(cfg.customerLng))) {
        customerLat = Number(cfg.customerLat);
        customerLng = Number(cfg.customerLng);
    }

    if (customerLat !== null && customerLng !== null) setCustomerLocation(customerLat, customerLng, true);
    if (customerLat !== null && customerLng !== null) showManualPinConfirmation();

    // Fetch workers via DSS immediately
    fetchWorkersViaDSS();
    initializeBookingMap();

    // Initialize schedule hidden input and display
    updateScheduledAtHiddenInput();

    // Initialize Booking Form Submission Event
    initBookingFormSubmission();

    // Initialize Service Summary & Hint
    updateSelectedServiceSummary();

    // Initialize Job Description Word Counter
    initJobDescriptionWordCounter();

    function updateBookingLiveEstimator() {
        const summaryEl = document.getElementById('bookingEstSummary');
        const rangeEl = document.getElementById('bookingEstRange');
        const metaEl = document.getElementById('bookingEstMeta');
        if (!summaryEl || !rangeEl) return;

        const catSel = document.getElementById('filterCategory');
        const dateEl = document.getElementById('filterBookingDate');
        const slotEl = document.getElementById('filterBookingSlot');
        const catText = catSel && catSel.value ? (catSel.options[catSel.selectedIndex]?.textContent?.trim() || '') : '';
        const dateText = dateEl?.value || '';
        const slotText = slotEl && slotEl.value ? (slotEl.options[slotEl.selectedIndex]?.textContent?.trim() || '') : '';
        const w = typeof getSelectedWorker === 'function' ? getSelectedWorker() : selectedWorker;

        const parts = [];
        if (catText) parts.push(catText);
        if (dateText) parts.push(dateText);
        if (slotText) parts.push(slotText);
        if (w?.name) parts.push(`Worker: ${w.name}`);

        summaryEl.textContent = parts.length
            ? parts.join(' · ')
            : 'Select a service category, date, and start time to preview your booking estimate.';

        if (w && (w.price_lower || w.price_upper)) {
            const lo = Math.round(Number(w.price_lower || 0)).toLocaleString('en-PH');
            const hi = Math.round(Number(w.price_upper || w.price_lower || 0)).toLocaleString('en-PH');
            rangeEl.textContent = `₱${lo} – ₱${hi}`;
            if (metaEl) metaEl.textContent = 'Itemized quotation confirmed before work';
        } else if (w?.name) {
            rangeEl.textContent = 'Itemized quote on review';
            if (metaEl) metaEl.textContent = 'Final scope confirmed before work begins';
        } else {
            rangeEl.textContent = catText ? 'Compare workers below' : 'Pending selection';
            if (metaEl) metaEl.textContent = 'Cash settled after completion';
        }
    }

    ['filterCategory', 'filterBookingDate', 'filterBookingSlot'].forEach(id => {
        document.getElementById(id)?.addEventListener('change', updateBookingLiveEstimator);
    });
    document.addEventListener('click', (ev) => {
        if (ev.target?.closest?.('.btn-worker-card-select, .worker-card')) {
            setTimeout(updateBookingLiveEstimator, 60);
        }
    });
    updateBookingLiveEstimator();

    // If preselected worker exists, init step 2
    if (selectedWorker) {
        updateStep2WorkerUI(selectedWorker);
    }
    const serverError = document.getElementById('globalErrorAlert');
    if (serverError?.dataset.errorField) {
        const id = serverError.dataset.errorField;
        // With no eligible worker, keep the schedule and search controls visible.
        if (getSelectedWorker() || id.startsWith('filter')) bookingFieldError(id, serverError.textContent.trim());
        else serverError.focus();
    } else if (cfg.restoringDraft && serverError) serverError.focus();
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initBooking);
} else {
    initBooking();
}

// The shared profile dialog is also used by the customer dashboard.
function openWorkerProfileModal(workerId, categoryId) {
    const wid = Number(workerId);
    const worker = workersData.find(item => Number(item.id) === wid)
        || (Number(window.BOOKING_CONFIG?.preselectedWorker?.id) === wid ? window.BOOKING_CONFIG.preselectedWorker : null);
    window.FixItWorkerProfileModal?.open(wid, worker, {
        baseUrl: window.BOOKING_CONFIG?.baseUrl || '',
        categoryId: Number(categoryId || selectedServiceId || 0),
        loadProfile: true,
        onChoose: selectWorker,
    });
}