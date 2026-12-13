'use strict';
const assert = require('node:assert/strict');
const path = require('node:path');

global.window = global;
global.matchMedia = () => ({matches: true});
const mapElement = {classList: {remove() {}}};
global.document = {
  getElementById: () => mapElement,
  createElement: () => ({className: '', textContent: ''}),
};
const tileEvents = new Map();
global.L = {
  tileLayer: () => ({
    addTo() { return this; },
    on(name, handler) { tileEvents.set(name, handler); return this; },
  }),
};
require(path.join(__dirname, '../assets/js/map_controller.js'));

const pins = FixItMap.spiderfyItems([
  {id: 1, lat: '10.6765', lng: '122.9509'},
  {id: 2, lat: null, lng: '122.9509'},
  {id: 3, lat: 91, lng: 0},
  {id: 4, lat: '10.6765', lng: '122.9509'},
]);
assert.deepEqual(pins.map(pin => pin.item.id).sort(), [1, 4]);
assert.notEqual(pins[0].lat, pins[1].lat);

const children = [];
const notice = {
  dataset: {},
  append(child) { children.push(child); },
  querySelector(selector) { return selector === '.map-tile-notice' ? children.find(child => child.className === 'map-tile-notice') : null; },
};
FixItMap.attachTileLayer({}, 'map', notice);
tileEvents.get('tileerror')();
tileEvents.get('tileerror')();
assert.equal(children.length, 1);
assert.match(children[0].textContent, /Worker list/);
tileEvents.get('load')();
assert.equal(notice.dataset.tileWarned, '1', 'Completed requests must not hide tile failures');

const listeners = new Map();
const card = {
  classList: {add() {}, remove() {}},
  getAttribute: () => '5',
  addEventListener(name, handler) { listeners.set(name, handler); },
  removeEventListener(name) { listeners.delete(name); },
};
const list = {querySelectorAll: selector => selector === '[data-worker-card-id]' ? [card] : []};
const markerEvents = new Map();
const marker = {
  on(name, handler) { markerEvents.set(name, handler); },
  off(name) { markerEvents.delete(name); },
  getLatLng: () => ({lat: 10.6, lng: 122.9}),
};
const cleanup = FixItMap.bindCardMarkerSync(list, new Map([[5, marker]]), null);
assert.equal(listeners.size, 4);
assert.equal(markerEvents.size, 1);
cleanup();
assert.equal(listeners.size, 0);
assert.equal(markerEvents.size, 0);
console.log('Map controller checks passed');

require('node:test')('failed tiles use local roads until the base map recovers', async () => {
  const data = require('../assets/data/bacolod-streets.json');
  global.FixItPinAutofill = {loadIndex: async () => data};
  let paths, removed = false;
  L.polyline = (lines, options) => {
    paths = lines;
    assert.equal(options.interactive, false);
    return {addTo: () => ({remove() { removed = true; }})};
  };
  FixItMap.attachTileLayer({}, 'map', null);
  tileEvents.get('tileerror')();
  await Promise.resolve();
  assert.deepEqual(paths[0][0], [data.roads[0][2], data.roads[0][1]]);
  tileEvents.get('loading')();
  tileEvents.get('load')();
  assert.equal(removed, true);
});
