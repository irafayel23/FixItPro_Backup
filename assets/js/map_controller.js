/**
 * FixItPro — Shared Leaflet Map Controller (Phase 6)
 * Handles spiderfying overlapping pins, card-to-marker sync, and tile fallback notices.
 */
window.FixItMap = (function () {
  function workerPortrait(worker) {
    const frame = document.createElement('span');
    frame.className = 'worker-portrait';
    const initials = document.createElement('span');
    initials.className = 'worker-portrait-initials';
    initials.textContent = String(worker.name || '').trim().split(/\s+/).slice(0, 2).map(part => part.charAt(0)).join('').toLocaleUpperCase() || 'W';
    frame.append(initials);
    if (worker.avatar) {
      try {
        const url = new URL(worker.avatar, location.href);
        if (['http:', 'https:'].includes(url.protocol)) {
          const photo = document.createElement('img');
          photo.alt = ''; photo.referrerPolicy = 'no-referrer';
          photo.addEventListener('error', () => photo.remove(), { once: true });
          photo.src = url.href; frame.append(photo);
        }
      } catch { /* Keep the worker icon when the public photo URL is invalid. */ }
    }
    return frame;
  }
  function workerPhotoIcon(worker) {
    const pin = document.createElement('span');
    pin.className = 'worker-map-pin ' + (worker.is_available ? 'is-online' : 'is-advance');
    pin.append(workerPortrait(worker));
    const status = document.createElement('span');
    status.className = 'worker-map-pin-status';
    status.setAttribute('aria-hidden', 'true');
    pin.append(status);
    return L.divIcon({ html: pin, className: 'worker-photo-pin',
      iconSize: [52, 62], iconAnchor: [26, 60], popupAnchor: [0, -55] });
  }
  function spiderfyItems(items, latKey = 'lat', lngKey = 'lng', map = null) {
    const groups = new Map();
    items.forEach(item => {
      if (item[latKey] === null || item[latKey] === '' || item[lngKey] === null || item[lngKey] === '') return;
      const lat = Number(item[latKey]);
      const lng = Number(item[lngKey]);
      if (!Number.isFinite(lat) || !Number.isFinite(lng) || Math.abs(lat) > 90 || Math.abs(lng) > 180) return;
      const key = lat.toFixed(4) + ',' + lng.toFixed(4);
      if (!groups.has(key)) groups.set(key, []);
      groups.get(key).push({ item, lat, lng });
    });

    const out = [];
    groups.forEach(group => {
      if (group.length === 1) {
        out.push({ item: group[0].item, lat: group[0].lat, lng: group[0].lng, clustered: false });
        return;
      }
      const radius = 0.00045;
      group.forEach((entry, idx) => {
        const angle = (2 * Math.PI * idx) / group.length;
        const anchor = map?.latLngToLayerPoint([entry.lat, entry.lng]);
        const pixels = Math.max(32, group.length * 48 / (2 * Math.PI));
        const displayed = anchor ? map.layerPointToLatLng([anchor.x + pixels * Math.cos(angle), anchor.y + pixels * Math.sin(angle)]) : null;
        out.push({
          item: entry.item,
          lat: displayed ? displayed.lat : entry.lat + radius * Math.cos(angle),
          lng: displayed ? displayed.lng : entry.lng + radius * Math.sin(angle),
          clustered: true,
        });
      });
    });
    return out;
  }

  function attachTileLayer(map, mapElId, noticeEl) {
    if (!map || typeof L === 'undefined') return null;
    const layer = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
      attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors',
      maxZoom: 19,
    }).addTo(map);
    let failed = false;
    let roads, pending = false, removed = false;
    const element = document.getElementById(mapElId);
    const observer = window.ResizeObserver && element && new ResizeObserver(() => {
      if (element.clientWidth && element.clientHeight) map.invalidateSize({pan: false});
    });
    observer?.observe(element);
    map.once?.('unload', () => { removed = true; observer?.disconnect(); });
    async function showLocalRoads() {
      if (pending || roads || !window.FixItPinAutofill?.loadIndex) return;
      pending = true;
      try {
        const data = await window.FixItPinAutofill.loadIndex();
        if (removed || !failed) return;
        const lines = data.roads.filter(row => row.length >= 5).map(row => {
          const points = [];
          for (let i = 1; i < row.length - 1; i += 2) points.push([row[i+1], row[i]]);
          return points;
        });
        roads = L.polyline(lines, {interactive:false, weight:2, color:'#64748b', opacity:.85}).addTo(map);
        const warning = noticeEl?.querySelector('.map-tile-notice');
        if (warning) warning.textContent = 'Some map tiles are unavailable. Showing local street outlines. Tap to place your pin.';
      } catch { /* Keep the manual pin and address fields usable without street data. */ }
      finally { pending = false; }
    }
    layer.on('loading', () => { failed = false; });
    layer.on('load', () => {
      if (!failed && roads) { roads.remove(); roads = null; }
      document.getElementById(mapElId)?.classList.remove('skeleton');
      if (!failed && noticeEl?.dataset.tileWarned === '1') {
        noticeEl.querySelector('.map-tile-notice')?.remove();
        delete noticeEl.dataset.tileWarned;
      }
    });
    layer.on('tileerror', () => {
      failed = true;
      document.getElementById(mapElId)?.classList.remove('skeleton');
      if (noticeEl && !noticeEl.dataset.tileWarned) {
        noticeEl.dataset.tileWarned = '1';
        const warning = document.createElement('p');
        warning.className = 'map-tile-notice';
        warning.textContent = window.FixItPinAutofill
          ? 'Map tiles could not load. Check your connection or use current location.'
          : 'Map tiles could not load. Worker list and distance information remain available.';
        noticeEl.append(warning);
      }
      showLocalRoads();
    });
    return layer;
  }

  function bindCardMarkerSync(listEl, markerById, map) {
    if (!listEl) return () => {};
    const cleanups = [];
    const cards = listEl.querySelectorAll('[data-worker-card-id]');
    cards.forEach(card => {
      const wid = Number(card.getAttribute('data-worker-card-id'));
      const marker = markerById.get(wid);
      if (!marker) return;
      const activate = () => {
        listEl.querySelectorAll('.is-map-active').forEach(el => el.classList.remove('is-map-active'));
        card.classList.add('is-map-active');
        if (typeof marker.setRadius === 'function') marker.setRadius(11);
        marker.getElement?.()?.classList.add('is-selected');
        if (map) map.panTo(marker.getLatLng(), { animate: !window.matchMedia('(prefers-reduced-motion: reduce)').matches });
      };
      const deactivate = () => {
        card.classList.remove('is-map-active');
        if (typeof marker.setRadius === 'function') marker.setRadius(8);
        marker.getElement?.()?.classList.remove('is-selected');
      };
      card.addEventListener('mouseenter', activate);
      card.addEventListener('focusin', activate);
      card.addEventListener('mouseleave', deactivate);
      card.addEventListener('focusout', deactivate);
      const selectCard = () => {
        listEl.querySelectorAll('.is-map-active').forEach(el => el.classList.remove('is-map-active'));
        card.classList.add('is-map-active');
        card.scrollIntoView({ block: 'nearest', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
      };
      marker.on('click', selectCard);
      cleanups.push(() => {
        card.removeEventListener('mouseenter', activate);
        card.removeEventListener('focusin', activate);
        card.removeEventListener('mouseleave', deactivate);
        card.removeEventListener('focusout', deactivate);
        marker.off('click', selectCard);
      });
    });
    return () => cleanups.forEach(cleanup => cleanup());
  }

  const markerFrames = new WeakMap();
  function animateMarkerTo(marker, targetLat, targetLng, durationMs = 750, onStep = null) {
    if (!marker || !Number.isFinite(targetLat) || !Number.isFinite(targetLng)) return;
    const prevFrame = markerFrames.get(marker);
    if (prevFrame) cancelAnimationFrame(prevFrame);

    if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      marker.setLatLng([targetLat, targetLng]);
      if (typeof onStep === 'function') onStep(targetLat, targetLng);
      return;
    }

    const start = marker.getLatLng();
    const startLat = start.lat;
    const startLng = start.lng;
    const duration = Math.max(250, Math.min(1200, Number(durationMs) || 750));
    const startedAt = performance.now();

    function tick(now) {
      const progress = Math.min((now - startedAt) / duration, 1);
      const eased = 1 - Math.pow(1 - progress, 3); // cubic ease-out
      const lat = startLat + (targetLat - startLat) * eased;
      const lng = startLng + (targetLng - startLng) * eased;
      marker.setLatLng([lat, lng]);
      if (typeof onStep === 'function') onStep(lat, lng);
      if (progress < 1) {
        markerFrames.set(marker, requestAnimationFrame(tick));
      } else {
        markerFrames.delete(marker);
      }
    }
    markerFrames.set(marker, requestAnimationFrame(tick));
  }

  function pinIcon(color = '#EA580C') {
    if (typeof L === 'undefined') return null;
    const svgNS = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(svgNS, 'svg');
    svg.setAttribute('width', '28');
    svg.setAttribute('height', '36');
    svg.setAttribute('viewBox', '0 0 28 36');
    const path = document.createElementNS(svgNS, 'path');
    path.setAttribute('d', 'M14 1C7.4 1 2 6.4 2 13c0 8.9 12 21 12 21s12-12.1 12-21C26 6.4 20.6 1 14 1z');
    path.setAttribute('fill', color || '#EA580C');
    path.setAttribute('stroke', '#ffffff');
    path.setAttribute('stroke-width', '2');
    const circle = document.createElementNS(svgNS, 'circle');
    circle.setAttribute('cx', '14');
    circle.setAttribute('cy', '13');
    circle.setAttribute('r', '4.5');
    circle.setAttribute('fill', '#ffffff');
    svg.append(path, circle);
    const xml = new XMLSerializer().serializeToString(svg);
    return L.icon({
      iconUrl: 'data:image/svg+xml;charset=UTF-8,' + encodeURIComponent(xml),
      iconSize: [28, 36],
      iconAnchor: [14, 35],
      popupAnchor: [0, -30],
    });
  }
  return { spiderfyItems, attachTileLayer, bindCardMarkerSync, workerPortrait, workerPhotoIcon, pinIcon, animateMarkerTo };
})();
