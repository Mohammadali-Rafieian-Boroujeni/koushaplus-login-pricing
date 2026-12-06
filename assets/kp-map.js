/* Store location picker (Leaflet). Used on the checkout and in "فروشگاه من". */
(function () {
	'use strict';
	if (typeof L === 'undefined') { return; }

	function setup(box) {
		if (box.getAttribute('data-ready')) { return; }
		box.setAttribute('data-ready', '1');
		var el = box.querySelector('.kp-map');
		var inLat = box.querySelector('.kp-lat');
		var inLng = box.querySelector('.kp-lng');
		var status = box.querySelector('.kp-map-status');
		var has = inLat.value !== '' && !isNaN(parseFloat(inLat.value));
		var start = has ? [parseFloat(inLat.value), parseFloat(inLng.value)] : [KPMap.lat, KPMap.lng];

		var map = L.map(el, { scrollWheelZoom: false, tap: true }).setView(start, has ? 17 : 12);
		L.tileLayer(KPMap.tiles, { maxZoom: 19, attribution: '&copy; OpenStreetMap' }).addTo(map);
		var marker = null;

		function put(latlng, msg) {
			if (!marker) {
				marker = L.marker(latlng, { draggable: true, autoPan: true }).addTo(map);
				marker.on('dragend', function () { put(marker.getLatLng(), 'محل به‌روز شد.'); });
			} else {
				marker.setLatLng(latlng);
			}
			inLat.value = latlng.lat.toFixed(6);
			inLng.value = latlng.lng.toFixed(6);
			status.textContent = msg || 'محل انتخاب شد ✓';
			box.classList.add('is-set');
			// Remember the point for the store locator and tell it the location changed.
			try { localStorage.setItem('kp_loc', JSON.stringify({ lat: latlng.lat, lng: latlng.lng })); } catch (e) {}
			document.dispatchEvent(new CustomEvent('kp:location', { detail: { lat: latlng.lat, lng: latlng.lng } }));
		}
		if (has) { put(L.latLng(start[0], start[1]), 'محل ذخیره‌شدهٔ فروشگاه شما.'); }

		map.on('click', function (e) { put(e.latlng); });
		// Wheel zoom only after the user engages with the map, so the page still scrolls.
		map.on('focus click', function () { map.scrollWheelZoom.enable(); });
		map.on('blur', function () { map.scrollWheelZoom.disable(); });

		var btn = box.querySelector('.kp-map-locate');
		btn.addEventListener('click', function () {
			if (!navigator.geolocation) { status.textContent = 'مرورگر شما موقعیت‌یابی ندارد.'; return; }
			status.textContent = 'در حال یافتن موقعیت…';
			btn.disabled = true;
			navigator.geolocation.getCurrentPosition(function (p) {
				btn.disabled = false;
				var ll = L.latLng(p.coords.latitude, p.coords.longitude);
				map.setView(ll, 18);
				put(ll, p.coords.accuracy > 100 ? 'موقعیت تقریبی یافت شد؛ نشانگر را دقیق روی فروشگاه بکشید.' : 'موقعیت شما یافت شد ✓');
			}, function () {
				btn.disabled = false;
				status.textContent = 'دسترسی به موقعیت داده نشد. روی نقشه بزنید.';
			}, { enableHighAccuracy: true, timeout: 12000, maximumAge: 60000 });
		});

		// Containers that start hidden or resize (checkout columns) need a re-measure.
		setTimeout(function () { map.invalidateSize(); }, 300);
		if (window.ResizeObserver) { new ResizeObserver(function () { map.invalidateSize(); }).observe(el); }
	}

	function run() { document.querySelectorAll('.kp-map-field').forEach(setup); }
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', run); } else { run(); }
	if (window.jQuery) { jQuery(document.body).on('updated_checkout', run); }
})();
