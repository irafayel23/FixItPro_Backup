(function () {
    'use strict';

    const DEFAULT_DEBOUNCE_MS = 350;
    const FETCH_TIMEOUT_MS = 12000;

    // One user-initiated fix. Never let a late GPS result replace a newer pin or edit.
    async function locate(button, isCurrent, apply, report) {
        if (button.disabled) return;
        if (window.isSecureContext === false || !navigator.geolocation?.getCurrentPosition) {
            report('Open FixItPro over HTTPS in your browser, or tap the map to place the pin.');
            return;
        }
        const original = Array.from(button.childNodes);
        button.disabled = true;
        button.textContent = 'Locating…';
        button.setAttribute('aria-busy', 'true');
        const fix = high => new Promise((resolve, reject) => {
            const timeout = setTimeout(() => reject({code: 3}), high ? 15000 : 9000);
            try {
                navigator.geolocation.getCurrentPosition(
                    pos => { clearTimeout(timeout); resolve(pos.coords); },
                    err => { clearTimeout(timeout); reject(err); },
                    {enableHighAccuracy: high, timeout: high ? 12000 : 7000, maximumAge: high ? 0 : 30000}
                );
            } catch (error) { clearTimeout(timeout); reject(error); }
        });
        let coords;
        try {
            try { coords = await fix(true); }
            catch (error) {
                if (![2, 3].includes(error?.code) || !isCurrent()) throw error;
                button.textContent = 'Retrying location…';
                coords = await fix(false);
            }
        } catch (error) {
            if (isCurrent()) report(error?.code === 1 || error?.name === 'SecurityError'
                ? 'Allow location for this site in browser settings and turn on device location, or tap the map.'
                : 'Location unavailable. Turn on device location and try again, or tap the map.');
            return;
        } finally {
            button.replaceChildren(...original);
            button.disabled = false;
            button.removeAttribute('aria-busy');
        }
        if (!isCurrent()) return;
        if (!Number.isFinite(coords?.latitude) || !Number.isFinite(coords?.longitude)) {
            report('No valid location received. Tap the map to place the pin.');
            return;
        }
        apply(coords.latitude, coords.longitude, coords.accuracy);
    }
    function normalizeBarangay(value) {
        return String(value || '')
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .replace(/\b(poblacion|bacolod|city|negros\s+occidental)\b/gi, '')
            .replace(/^\s*(barangay|brgy\.?)\s*/i, '')
            .toLowerCase()
            .replace(/[^a-z0-9]/g, '');
    }

    function haversineKm(lat1, lng1, lat2, lng2) {
        const dLat = (lat2 - lat1) * Math.PI / 180;
        const dLng = (lng2 - lng1) * Math.PI / 180;
        const a = Math.sin(dLat / 2) ** 2
            + Math.cos(lat1 * Math.PI / 180) * Math.cos(lat2 * Math.PI / 180) * Math.sin(dLng / 2) ** 2;
        return 6371 * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(Math.max(0, 1 - a)));
    }

    function nearestBarangay(lat, lng, select, barangayCoordinates) {
        if (!Number.isFinite(lat) || !Number.isFinite(lng)) return null;
        let bestName = null;
        let bestDist = Infinity;

        if (barangayCoordinates && typeof barangayCoordinates === 'object') {
            for (const [name, coords] of Object.entries(barangayCoordinates)) {
                if (!Array.isArray(coords) || coords.length !== 2) continue;
                const bLat = Number(coords[0]);
                const bLng = Number(coords[1]);
                if (!Number.isFinite(bLat) || !Number.isFinite(bLng)) continue;
                const dist = haversineKm(lat, lng, bLat, bLng);
                if (dist < bestDist) {
                    bestDist = dist;
                    bestName = name;
                }
            }
        }

        if (!bestName && select) {
            for (const opt of Array.from(select.options || [])) {
                const bLat = Number(opt.dataset?.lat);
                const bLng = Number(opt.dataset?.lng);
                if (!opt.value || !Number.isFinite(bLat) || !Number.isFinite(bLng)) continue;
                const dist = haversineKm(lat, lng, bLat, bLng);
                if (dist < bestDist) {
                    bestDist = dist;
                    bestName = opt.value;
                }
            }
        }

        return bestName;
    }

    function syncComboboxDisplay(select) {
        if (!select) return;
        const selectedOption = select.options && select.selectedIndex >= 0 ? select.options[select.selectedIndex] : (select.options ? select.options[0] : null);

        const combobox = select.closest('.fx-combobox');
        if (combobox) {
            const trigger = combobox.querySelector('.fx-combobox-trigger');
            const triggerLabel = combobox.querySelector('.fx-combobox-trigger-label');
            if (triggerLabel) {
                triggerLabel.textContent = selectedOption ? selectedOption.textContent.trim() : 'Select an option';
            }
            if (trigger) {
                trigger.classList.toggle('is-placeholder', !select.value);
            }
        }

        const wrap = select.closest('.fx-combo-wrap');
        const input = wrap ? wrap.querySelector('.fx-combo-input') : null;
        if (input) {
            input.value = selectedOption && selectedOption.value ? selectedOption.textContent.trim() : '';
        }

        if (select.id === 'step2Barangay' || select.name === 'barangay') {
            const locChip = typeof document !== 'undefined' ? document.querySelector('#fxSummaryLocationChip span') : null;
            if (locChip) {
                const brgyVal = select.value ? select.value.trim() : '';
                locChip.textContent = brgyVal ? `${brgyVal}, Bacolod` : 'Bacolod City';
            }
        }
    }

    function setSelectSilently(select, value) {
        if (!select || !value) return false;
        const options = Array.from(select.options || []);
        let opt = options.find(o => o.value === value);
        if (!opt) {
            const normTarget = normalizeBarangay(value);
            if (normTarget) {
                opt = options.find(o => o.value && normalizeBarangay(o.value) === normTarget);
            }
        }
        if (!opt) return false;
        select.value = opt.value;
        syncComboboxDisplay(select);
        return true;
    }

    // Only the citywide index is downloaded. All point matching stays on the device.
    let cityIndex;
    function loadIndex() {
        const base = document.querySelector('meta[name="base-url"]')?.content || '';
        if (!cityIndex) {
            const controller = new AbortController();
            const timeout = setTimeout(() => controller.abort(), FETCH_TIMEOUT_MS);
            cityIndex = fetch(base + '/assets/data/bacolod-streets.json', {signal: controller.signal})
                .then(response => {
                    if (!response.ok) throw new Error('Street index unavailable');
                    return response.json();
                })
                .catch(error => { cityIndex = null; throw error; })
                .finally(() => clearTimeout(timeout));
        }
        return cityIndex;
    }

    // Project the pin onto each nearby line segment in local metres. Points use
    // a single coordinate pair. Entries use GeoJSON longitude, latitude order.
    function closestName(entries, lat, lng, radius) {
        const scaleX = 111320 * Math.cos(lat * Math.PI / 180);
        let best = radius * radius;
        let name = '';
        for (const row of entries) {
            let x = (row[1] - lng) * scaleX;
            let y = (row[2] - lat) * 110600;
            for (let i = 1; i < row.length; i += 2) {
                const bx = (row[i] - lng) * scaleX;
                const by = (row[i+1] - lat) * 110600;
                const dx = bx - x, dy = by - y;
                const length2 = dx*dx + dy*dy;
                const t = length2 ? Math.max(0, Math.min(1, -(x*dx + y*dy)/length2)) : 0;
                const distance2 = (x + t*dx)**2 + (y + t*dy)**2;
                if (distance2 < best) {
                    best = distance2;
                    name = row[0];
                }
                x = bx;
                y = by;
            }
        }
        return name;
    }

    function create(config = {}) {
        const {barangaySelect, streetInput, landmarkInput, addressInput, houseInput, statusEl,
            barangayCoordinates, onFilled, debounceMs = DEFAULT_DEBOUNCE_MS} = config;
        let sequence = 0;
        let timer;
        function status(state, message) {
            if (!statusEl) return;
            statusEl.dataset.state = state;
            statusEl.textContent = message;
        }
        function cancel() {
            sequence++;
            clearTimeout(timer);
            if (statusEl?.dataset.state === 'loading') status('idle', '');
        }
        const fields = [barangaySelect, streetInput, landmarkInput, addressInput, houseInput];
        for (const field of fields) {
            field?.addEventListener('input', cancel);
        }
        function lookup(lat, lng) {
            cancel();
            lat = Number(lat);
            lng = Number(lng);
            if (!Number.isFinite(lat) || !Number.isFinite(lng)) return;
            const request = sequence;
            for (const field of [streetInput, landmarkInput, addressInput, houseInput]) {
                if (field) field.value = '';
            }
            if (barangaySelect) {
                barangaySelect.value = '';
                syncComboboxDisplay(barangaySelect);
            }
            status('loading', 'Finding the address at this pin…');
            timer = setTimeout(async () => {
                const data = await loadIndex().catch(() => null);
                if (sequence !== request) return;
                const coords = data ? {...barangayCoordinates, ...data.places} : barangayCoordinates;
                const suggestion = nearestBarangay(lat, lng, barangaySelect, coords);
                const barangay = setSelectSilently(barangaySelect, suggestion) ? barangaySelect.value : '';
                const street = data ? closestName(data.roads, lat, lng, 100) : '';
                const nearby = data ? closestName(data.landmarks, lat, lng, 80) : '';
                const landmark = nearby ? 'Near ' + nearby : '';
                if (streetInput) streetInput.value = street;
                if (landmarkInput) landmarkInput.value = landmark;
                if (addressInput) addressInput.value = [street, barangay, 'Bacolod City'].filter(Boolean).join(', ');
                status('idle', street
                    ? 'Suggested from nearby map features. Verify the street and barangay and add any missing details.'
                    : 'Street unavailable here. Check the nearest barangay and enter the street manually.');
                onFilled?.({street, barangay, landmark});
            }, debounceMs);
        }
        function destroy() {
            cancel();
            for (const field of fields) field?.removeEventListener('input', cancel);
        }
        return {lookup, cancel, destroy};
    }

    window.FixItPinAutofill = {create, locate, loadIndex, syncSelectDisplay: syncComboboxDisplay};
})();
