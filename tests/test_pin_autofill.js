const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const {setTimeout: delay} = require('node:timers/promises');

function locationFixture(getCurrentPosition, watch = {}) {
    const window = {};
    const navigator = {geolocation:{getCurrentPosition,...watch}};
    vm.runInNewContext(fs.readFileSync(require.resolve('../assets/js/pin_autofill.js'), 'utf8'),
        {window, navigator, setTimeout, clearTimeout});
    const button = {
        childNodes:['Use current location'], setAttribute() {}, removeAttribute() {},
        replaceChildren(...items) { this.textContent = items.join(''); }
    };
    const results = [];
    return {button, results, run: (current = () => true, inServiceArea) =>
        window.FixItPinAutofill.locate(button, current, (...coords) => results.push(coords), msg => results.push(msg), inServiceArea)};
}

test('a coarse outside reading retries with fresh GPS and can resolve inside Bacolod', async () => {
    const {contains} = require('../assets/js/service_area.js');
    const polygon = JSON.parse(fs.readFileSync(require.resolve('../assets/data/bacolod-boundary.geojson'), 'utf8'))
        .features[0].geometry.coordinates[0].map(([lng, lat]) => [lat, lng]);
    const cleared = [];
    const f = locationFixture(ok => ok({coords:{latitude:10.736,longitude:122.971,accuracy:3900}}), {
        watchPosition(ok, fail, options) {
            assert.equal(options.enableHighAccuracy,true);
            assert.equal(options.maximumAge,0);
            queueMicrotask(() => ok({coords:{latitude:10.68068,longitude:122.96273,accuracy:24}}));
            return 12;
        },
        clearWatch(id) { cleared.push(id); }
    });
    await f.run(undefined, (lat, lng) => contains(lat, lng, polygon));
    assert.deepEqual(f.results,[[10.68068,122.96273,24]]);
    assert.deepEqual(cleared,[12]);
});

test('an imprecise inside reading also requests a better fix without discarding it if retry is unavailable', async () => {
    const modes = [];
    const f = locationFixture((ok, fail, options) => {
        modes.push(options.maximumAge);
        if (modes.length === 1) ok({coords:{latitude:10.6765,longitude:122.9509,accuracy:500}});
        else fail({code:2});
    });
    await f.run(undefined, () => true);
    assert.deepEqual(modes,[0,0]);
    assert.deepEqual(f.results,[[10.6765,122.9509,500]]);
});

test('GPS timeout retries once and returns the device coordinates', async () => {
    const modes = [];
    const f = locationFixture((ok, fail, options) => {
        modes.push(options.enableHighAccuracy);
        if (options.enableHighAccuracy) fail({code:3});
        else ok({coords:{latitude:10.6765,longitude:122.9509,accuracy:45}});
    });
    await f.run();
    assert.deepEqual(modes,[true,false]);
    assert.deepEqual(f.results,[[10.6765,122.9509,45]]);
    assert.equal(f.button.disabled,false);
    assert.equal(f.button.textContent,'Use current location');
});

test('denied permission does not retry or overwrite the pin', async () => {
    let attempts = 0;
    const f = locationFixture((ok, fail) => { attempts++; fail({code:1}); });
    await f.run();
    assert.equal(attempts,1);
    assert.match(f.results[0],/Allow location/);
    assert.equal(f.button.disabled,false);
});

test('a manually moved pin wins over delayed GPS', async () => {
    let resolve, current = true;
    const f = locationFixture(ok => { resolve = ok; });
    const done = f.run(() => current);
    current = false;
    resolve({coords:{latitude:10.6765,longitude:122.9509}});
    await done;
    assert.deepEqual(f.results,[]);
    assert.equal(f.button.disabled,false);
});

function mount(fetch) {
    const window = {};
    const document = {querySelector: () => null};
    vm.runInNewContext(fs.readFileSync(require.resolve('../assets/js/pin_autofill.js'), 'utf8'),
        {window, document, fetch, AbortController, setTimeout, clearTimeout});
    const field = () => Object.assign(new EventTarget(), {value: 'Old address'});
    const barangaySelect = Object.assign(field(), {
        options: ['Barangay 8','Barangay 12'].map(value => ({value})), closest: () => null
    });
    const fields = {streetInput:field(), houseInput:field(), addressInput:field(), landmarkInput:field(), barangaySelect};
    const lookup = window.FixItPinAutofill.create({
        ...fields, debounceMs:0, barangayCoordinates:{'Barangay 8':[10.6765,122.9509]}
    });
    return {...lookup,...fields};
}

test('local pin matching uses the latest coordinates and a fixed citywide URL', async () => {
    const urls = [];
    const form = mount(async url => {
        urls.push(url);
        return {ok:true, json:async () => require('../assets/data/bacolod-streets.json')};
    });
    form.lookup(10.6765,122.9509);
    form.lookup(10.6702,122.9463);
    await delay(30);
    assert.equal(form.streetInput.value,'Jose Rizal Street');
    assert.equal(form.barangaySelect.value,'Barangay 12');
    assert.equal(form.houseInput.value,'');
    assert.match(form.addressInput.value,/Jose Rizal Street, Barangay 12, Bacolod City/);
    assert.match(form.landmarkInput.value,/^Near /);
    form.lookup(10.6765,122.9509);
    await delay(30);
    assert.equal(form.streetInput.value,'Gatuslao Street');
    assert.deepEqual(urls,['/assets/data/bacolod-streets.json']);
    form.destroy();
});

test('manual edits during lookup survive a delayed response', async () => {
    let resolve;
    const form = mount(() => new Promise(done => {resolve=done;}));
    form.lookup(10.6765,122.9509);
    await delay(10);
    form.streetInput.value='My corrected street';
    form.streetInput.dispatchEvent(new Event('input'));
    resolve({ok:true,json:async () => require('../assets/data/bacolod-streets.json')});
    await delay(10);
    assert.equal(form.streetInput.value,'My corrected street');
    form.destroy();
});

test('missing map data leaves no stale street or invented house number', async () => {
    const form = mount(async () => ({ok:false}));
    form.lookup(10.6765,122.9509);
    await delay(20);
    assert.equal(form.barangaySelect.value,'Barangay 8');
    for (const field of [form.streetInput,form.houseInput,form.landmarkInput]) assert.equal(field.value,'');
    form.destroy();
});
