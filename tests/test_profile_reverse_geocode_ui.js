const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');
const { contains } = require('../assets/js/service_area.js');

function getProfileShellScript() {
    const root = path.join(__dirname, '..');
    const profile = fs.readFileSync(path.join(root, 'customer/profile.php'), 'utf8');
    const inline = profile.match(/<script type="application\/x-fixitpro-shell-page">([\s\S]*?)<\/script>/);
    assert.ok(inline, 'The profile shell-page script should exist.');

    const boundary = JSON.parse(fs.readFileSync(path.join(root, 'assets/data/bacolod-boundary.geojson'), 'utf8'))
        .features[0].geometry.coordinates[0].map(([lng, lat]) => [lat, lng]);
    const land = JSON.parse(fs.readFileSync(path.join(root, 'assets/data/bacolod-land.geojson'), 'utf8'));
    const config = fs.readFileSync(path.join(root, 'includes/config.php'), 'utf8')
        .split('function getBacolodBarangayCoordinates(): array {')[1].split('\n}')[0];
    const barangays = Object.fromEntries([...config.matchAll(/'([^']+)'\s*=>\s*\[([\d.]+),\s*([\d.]+)\]/g)]
        .map(([, name, lat, lng]) => [name, [Number(lat), Number(lng)]]));

    return inline[1]
        .replace(/const hasPrivateGeocoder = .*?;/, 'const hasPrivateGeocoder = true;')
        .replace('<?= json_encode(getBacolodBoundaryPolygon(), JSON_UNESCAPED_SLASHES) ?>', JSON.stringify(boundary))
        .replace('<?= json_encode(getBacolodLandDisplay(), JSON_UNESCAPED_SLASHES) ?>', JSON.stringify(land))
        .replace('<?= json_encode(getBacolodBarangayCoordinates(), JSON_UNESCAPED_SLASHES) ?>', JSON.stringify(barangays))
        .replace("<?= json_encode(BASE_URL . '/api/reverse_geocode.php', JSON_UNESCAPED_SLASHES) ?>", JSON.stringify('/api/reverse_geocode.php'));
}

function makeProfileMap() {
    const elements = {};
    function makeElement({ value = '', checked = false, id = '' } = {}) {
        const listeners = {};
        const element = {
            id,
            value,
            checked,
            disabled: false,
            dataset: {},
            textContent: '',
            className: '',
            addEventListener(name, callback) {
                listeners[name] = callback;
            },
            dispatch(name, event = {}) {
                listeners[name]?.(event);
            },
        };
        return element;
    }

    elements.customerProfileMap = makeElement({ id: 'customerProfileMap' });
    elements.customerUseLocation = makeElement();
    elements.customerProfilePinStatus = makeElement();
    elements.default_lat = makeElement({ value: '10.67650000' });
    elements.default_lng = makeElement({ value: '122.95090000' });
    elements.customerProfileGeocodeStatus = makeElement();
    elements.customerProfileMapTileNotice = makeElement();
    elements.address_confirmed = makeElement({ checked: true });
    elements.default_house = makeElement({ value: 'Block 2 Lot 5' });
    elements.address = makeElement({ value: 'Manual Street Name' });
    elements.default_barangay = makeElement({ value: 'Alijis' });

    const reverse = { lookups: [], cancels: 0, destroyed: false };
    const controller = {
        lookup(lat, lng) {
            reverse.lookups.push([lat, lng]);
        },
        cancel() {
            reverse.cancels++;
        },
        destroy() {
            reverse.destroyed = true;
        },
    };
    const map = {
        handlers: {},
        view: null,
        marker: null,
        removed: false,
        setView(coordinates, zoom) {
            this.view = { coordinates, zoom };
            return this;
        },
        fitBounds() {},
        on(name, callback) {
            this.handlers[name] = callback;
        },
        removeLayer(layer) {
            if (this.marker === layer) this.marker = null;
        },
        remove() {
            this.removed = true;
        },
    };
    const L = {
        map() {
            return map;
        },
        tileLayer() {
            return { addTo() {} };
        },
        marker(coordinates) {
            const marker = {
                point: coordinates,
                handlers: {},
                addTo() {
                    map.marker = this;
                    return this;
                },
                setLatLng(point) {
                    this.point = point;
                    return this;
                },
                getLatLng() {
                    return { lat: this.point[0], lng: this.point[1] };
                },
                on(name, callback) {
                    this.handlers[name] = callback;
                    return this;
                },
                off(name) {
                    delete this.handlers[name];
                    return this;
                },
            };
            return marker;
        },
    };
    const window = {
        FixItServiceArea: { contains, addLandOverlay: () => null },
        FixItProfileAddressLookup: { create: () => controller },
    };
    const document = {
        getElementById(id) {
            return elements[id] || null;
        },
        querySelector() {
            return { value: 'synthetic-test-token' };
        },
    };

    vm.runInNewContext(getProfileShellScript(), { window, document, L, Number });
    return { elements, map, reverse, window };
}

global.window = {};
require('../assets/js/profile_address_lookup.js');
const { create } = global.window.FixItProfileAddressLookup;

function makeField(value = '', options = []) {
    const listeners = {};
    return {
        value,
        options,
        dataset: {},
        textContent: '',
        attributes: {},
        addEventListener(name, callback) {
            listeners[name] = callback;
        },
        setAttribute(name, value) {
            this.attributes[name] = value;
        },
        dispatch(name) {
            listeners[name]?.();
        },
    };
}

function makeLookup(fetchImpl, overrides = {}) {
    global.fetch = fetchImpl;
    const fields = {
        csrfToken: 'synthetic-test-token',
        houseInput: makeField(''),
        streetInput: makeField(''),
        barangaySelect: makeField('', [
            { value: '', textContent: 'Choose a Bacolod barangay' },
            { value: 'Barangay 1', textContent: 'Barangay 1' },
            { value: 'Alijis', textContent: 'Alijis' },
        ]),
        status: makeField(''),
    };
    const actualFields = { ...fields, ...overrides };
    const controller = create({
        endpoint: '/api/reverse_geocode.php',
        debounceMs: 5,
        ...actualFields,
    });
    return { ...actualFields, controller };
}

const successfulPayload = {
    success: true,
    city: 'Bacolod City',
    city_verified: true,
    address: {
        house_number: '12',
        road: 'Synthetic Test Road',
        purok: 'Purok 4',
        suburb: 'Barangay 1',
    },
};

test('debounces pin changes and fills only provider-returned address parts', async () => {
    const requests = [];
    const lookup = makeLookup(async (url, options) => {
        requests.push({ url, options });
        return { ok: true, json: async () => successfulPayload };
    });

    lookup.controller.lookup(10.67, 122.95);
    lookup.controller.lookup(10.6765, 122.9509);
    await new Promise(resolve => setTimeout(resolve, 20));

    assert.equal(requests.length, 1);
    assert.equal(requests[0].url, '/api/reverse_geocode.php');
    assert.equal(requests[0].options.method, 'POST');
    assert.equal(requests[0].options.headers['X-CSRF-Token'], 'synthetic-test-token');
    assert.equal(new URLSearchParams(requests[0].options.body).get('lat'), '10.6765');
    assert.equal(new URLSearchParams(requests[0].options.body).get('lng'), '122.9509');
    assert.equal(lookup.houseInput.value, '12');
    assert.equal(lookup.streetInput.value, 'Synthetic Test Road, Purok 4');
    assert.equal(lookup.barangaySelect.value, 'Barangay 1');
    assert.equal(lookup.status.attributes['aria-busy'], 'false');
    assert.match(lookup.status.textContent, /Review or correct/);
    lookup.controller.destroy();
});

test('updates a saved barangay from the exact returned map component', async () => {
    const lookup = makeLookup(async () => ({ ok: true, json: async () => successfulPayload }), {
        barangaySelect: makeField('Alijis', [
            { value: 'Alijis', textContent: 'Alijis' },
            { value: 'Barangay 1', textContent: 'Barangay 1' },
        ]),
    });
    lookup.controller.lookup(10.6765, 122.9509);
    await new Promise(resolve => setTimeout(resolve, 20));

    assert.equal(lookup.barangaySelect.value, 'Barangay 1');
    lookup.controller.destroy();
});

test('announces the address lookup loading state until the response arrives', async () => {
    let resolveResponse;
    const lookup = makeLookup(() => new Promise(resolve => { resolveResponse = resolve; }));
    lookup.controller.lookup(10.6765, 122.9509);
    await new Promise(resolve => setTimeout(resolve, 10));

    assert.equal(lookup.status.dataset.state, 'loading');
    assert.equal(lookup.status.attributes['aria-busy'], 'true');
    assert.match(lookup.status.textContent, /privately looking up/);

    resolveResponse({ ok: true, json: async () => successfulPayload });
    await new Promise(resolve => setTimeout(resolve, 5));
    assert.equal(lookup.status.attributes['aria-busy'], 'false');
    lookup.controller.destroy();
});

test('does not overwrite existing or manually edited address fields', async () => {
    const lookup = makeLookup(async () => ({ ok: true, json: async () => successfulPayload }));
    lookup.houseInput.value = 'Block 2 Lot 5';
    lookup.streetInput.value = 'My manually entered street';
    lookup.streetInput.dispatch('input');
    lookup.barangaySelect.value = 'Alijis';
    lookup.barangaySelect.dispatch('change');
    lookup.controller.lookup(10.6765, 122.9509);
    await new Promise(resolve => setTimeout(resolve, 20));

    assert.equal(lookup.houseInput.value, 'Block 2 Lot 5');
    assert.equal(lookup.streetInput.value, 'My manually entered street');
    assert.equal(lookup.barangaySelect.value, 'Alijis');
    lookup.controller.destroy();
});

test('reports disabled and failed lookup responses without filling fields', async () => {
    for (const payload of [
        { success: false, message: 'Private address lookup is not configured.' },
        { success: false, message: 'The provider could not be reached.' },
    ]) {
        const lookup = makeLookup(async () => ({ ok: false, json: async () => payload }));
        lookup.controller.lookup(10.6765, 122.9509);
        await new Promise(resolve => setTimeout(resolve, 20));
        assert.equal(lookup.houseInput.value, '');
        assert.equal(lookup.streetInput.value, '');
        assert.equal(lookup.barangaySelect.value, '');
        assert.equal(lookup.status.dataset.state, 'error');
        assert.equal(lookup.status.textContent, payload.message);
        lookup.controller.destroy();
    }
});

test('ignores stale requests after a newer pin lookup starts', async () => {
    let resolveFirst;
    let calls = 0;
    const lookup = makeLookup(() => {
        calls++;
        if (calls === 1) return new Promise(resolve => { resolveFirst = resolve; });
        return Promise.resolve({ ok: true, json: async () => ({ ...successfulPayload, address: { road: 'Latest Pin Road' } }) });
    });

    lookup.controller.lookup(10.67, 122.95);
    await new Promise(resolve => setTimeout(resolve, 10));
    lookup.controller.lookup(10.6765, 122.9509);
    await new Promise(resolve => setTimeout(resolve, 10));
    resolveFirst({ ok: true, json: async () => ({ ...successfulPayload, address: { road: 'Stale Road' } }) });
    await new Promise(resolve => setTimeout(resolve, 5));

    assert.equal(lookup.streetInput.value, 'Latest Pin Road');
    lookup.controller.destroy();
});

test('profile map clicks and drag completion feed the same lookup path', () => {
    const source = fs.readFileSync(path.join(__dirname, '../customer/profile.php'), 'utf8');
    assert.match(source, /if \(!preserveConfirmation && !skipReverseLookup\) addressLookup\?\.lookup\(lat, lng\)/);
    assert.match(source, /map\.on\('click', event =>/);
    assert.match(source, /marker\.on\('dragend', onMarkerDrag\)/);
});

test('barangay selection uses local boundary-checked coordinates without wiping typed addresses', () => {
    const source = fs.readFileSync(path.join(__dirname, '../customer/profile.php'), 'utf8');
    assert.match(source, /getBacolodBarangayCoordinates\(\)/);
    assert.match(source, /window\.FixItServiceArea\.contains\(center\[0\], center\[1\], polygon\)/);
    assert.match(source, /map\.setView\(center, 15\)/);
    assert.match(source, /setPin\(center\[0\], center\[1\], false, true,/);
    assert.match(source, /The current pin was kept/);
    assert.doesNotMatch(source, /\['default_house', 'address', 'default_barangay'\]\.forEach/);
    assert.match(source, /map\.on\('click', event => \{\s*addressLookup\?\.cancel\(\)/);
    assert.match(source, /addressLookup\?\.destroy\(\)/);
    assert.doesNotMatch(source, /nominatim\.openstreetmap\.org\/search/i);
});

test('customer GPS uses the pin lookup and preserves it on an out-of-city fix', () => {
    const {elements, map, window, reverse} = makeProfileMap();
    let point = [10.6702,122.9463,15];
    window.FixItPinAutofill = {locate(button, current, apply) { if (current()) apply(...point); }};
    elements.customerUseLocation.dispatch('click');
    assert.equal(map.view.zoom,17);
    assert.equal(elements.default_lat.value,'10.67020000');
    assert.equal(elements.address_confirmed.checked,false);
    assert.deepEqual(reverse.lookups,[[10.6702,122.9463]]);
    point = [14.5995,120.9842,25];
    elements.customerUseLocation.dispatch('click');
    assert.equal(elements.default_lat.value,'10.67020000');
    assert.equal(reverse.lookups.length,1);
    assert.match(elements.customerProfilePinStatus.textContent,/outside Bacolod/);
});

test('profile map behavior keeps manual text and centers a selected barangay locally', () => {
    const profile = makeProfileMap();
    const { elements, map, reverse } = profile;
    const { default_house: house, address, default_barangay: barangay, default_lat: lat, default_lng: lng, address_confirmed: confirmation } = elements;

    house.dispatch('input');
    address.dispatch('input');
    assert.equal(lat.value, '10.67650000');
    assert.equal(lng.value, '122.95090000');
    assert.ok(map.marker, 'Manual address edits should retain the existing marker.');
    assert.equal(confirmation.checked, false);

    barangay.value = 'Barangay 1';
    barangay.dispatch('change');
    assert.equal(map.view.coordinates[0], 10.68);
    assert.equal(map.view.coordinates[1], 122.948);
    assert.equal(map.view.zoom, 15);
    assert.equal(lat.value, '10.68000000');
    assert.equal(lng.value, '122.94800000');
    assert.equal(house.value, 'Block 2 Lot 5');
    assert.equal(address.value, 'Manual Street Name');
    assert.equal(confirmation.checked, false);
    assert.equal(reverse.lookups.length, 0, 'Local barangay centering must not call a geocoder.');
    assert.match(elements.customerProfileGeocodeStatus.textContent, /approximate local reference point/);
    assert.equal(typeof map.marker.handlers.dragend, 'function');
});

test('map clicks and drags use the private reverse lookup and reject outside locations', () => {
    const profile = makeProfileMap();
    const { elements, map, reverse, window } = profile;
    const { default_lat: lat, default_lng: lng, address_confirmed: confirmation } = elements;

    map.handlers.click({ latlng: { lat: 10.68, lng: 122.948 } });
    assert.equal(lat.value, '10.68000000');
    assert.equal(lng.value, '122.94800000');
    assert.equal(reverse.lookups.length, 1);
    assert.equal(confirmation.checked, false);

    map.marker.setLatLng([10.679, 122.948]);
    map.marker.handlers.dragend();
    assert.equal(lat.value, '10.67900000');
    assert.equal(lng.value, '122.94800000');
    assert.equal(reverse.lookups.length, 2);

    map.marker.setLatLng([10.9, 123.5]);
    map.marker.handlers.dragend();
    assert.equal(lat.value, '10.67900000');
    assert.equal(lng.value, '122.94800000');
    assert.equal(map.marker.point[0], 10.679);
    assert.equal(reverse.lookups.length, 2, 'An outside drag must not be reverse-geocoded.');
    assert.match(elements.customerProfileGeocodeStatus.textContent, /left Bacolod City/);

    map.handlers.click({ latlng: { lat: 10.9, lng: 123.5 } });
    assert.equal(lat.value, '');
    assert.equal(lng.value, '');
    assert.equal(reverse.lookups.length, 2, 'An outside map click must not be reverse-geocoded.');
    assert.match(elements.customerProfileGeocodeStatus.textContent, /outside Bacolod City/);

    window.FixItShellPage.unmount();
    assert.equal(reverse.destroyed, true);
    assert.equal(map.removed, true);
});
