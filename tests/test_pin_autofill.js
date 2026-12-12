const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const {setTimeout: delay} = require('node:timers/promises');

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
