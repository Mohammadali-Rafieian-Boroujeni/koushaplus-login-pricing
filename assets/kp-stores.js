/* Store locator: nearby stores on the product page and under the checkout map. */
(function () {
	'use strict';
	if (typeof KPStores === 'undefined') { return; }

	function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
	function saved() { try { return JSON.parse(localStorage.getItem('kp_loc') || 'null'); } catch (e) { return null; } }
	function remember(p) { try { localStorage.setItem('kp_loc', JSON.stringify(p)); } catch (e) {} }

	function fetchNear(p) {
		return fetch(KPStores.ajax + '?action=kp_nearby&lat=' + encodeURIComponent(p.lat) + '&lng=' + encodeURIComponent(p.lng), { credentials: 'same-origin' })
			.then(function (r) { return r.json(); });
	}

	function render(box, stores, pickup) {
		var list = box.querySelector('.kp-nearby__list');
		if (!stores.length) {
			list.innerHTML = '<p class="kp-muted">در شعاع ' + esc(KPStores.radius) + ' کیلومتری شما فروشگاهی نیافتیم؛ سپارش برایتان ارسال می‌شود.</p>';
			return;
		}
		var h = (box.getAttribute('data-context') === 'checkout' ? '<p class="kp-nearby__title">🏪 فروشگاه‌های ما نزدیک محل شما</p>' : '') + '<ul class="kp-stores">';
		stores.forEach(function (s, i) {
			h += '<li class="kp-store">';
			if (pickup) {
				h += '<label class="kp-store__pick"><input type="radio" name="kp_pickup_store" value="' + esc(s.id) + '"> تحویل حضوری از این فروشگاه</label>';
			}
			h += '<b>' + esc(s.name) + '</b> <span class="kp-chip">' + esc(s.km_fa) + ' کیلومتر</span> <small class="kp-muted">' + esc(s.kind) + '</small>'
				+ (s.address ? '<div class="kp-muted">' + esc(s.address) + '</div>' : '')
				+ (s.hours ? '<div class="kp-muted">🕘 ' + esc(s.hours) + '</div>' : '')
				+ '<div class="kp-store__links">'
				+ (s.phone ? '<a href="tel:' + esc(s.phone) + '">📞 تماس</a>' : '')
				+ '<a target="_blank" rel="noopener" href="' + esc(s.nav.neshan) + '">نشان</a>'
				+ '<a target="_blank" rel="noopener" href="' + esc(s.nav.balad) + '">بلد</a>'
				+ '<a target="_blank" rel="noopener" href="' + esc(s.nav.google) + '">گوگل‌مپ</a></div></li>';
		});
		h += '</ul>';
		if (pickup) { h += '<label class="kp-store__pick kp-store__none"><input type="radio" name="kp_pickup_store" value="" checked> نه، برایم ارسال شود</label>'; }
		list.innerHTML = h;
	}

	function load(box, p, pickup, mapCb) {
		var list = box.querySelector('.kp-nearby__list');
		list.innerHTML = '<p class="kp-muted">در حال یافتن فروشگاه‌های نزدیک…</p>';
		fetchNear(p).then(function (j) {
			if (!j.success) { list.innerHTML = '<p class="kp-muted">' + esc(j.data && j.data.message) + '</p>'; return; }
			render(box, j.data.stores, pickup);
			if (mapCb) { mapCb(j.data.stores); }
		}).catch(function () { list.innerHTML = '<p class="kp-muted">ارتباط برقرار نشد.</p>'; });
	}

	// ---- product page
	document.querySelectorAll('.kp-nearby[data-context="product"]').forEach(function (box) {
		var mapEl = box.querySelector('.kp-nearby__map'), map = null, layer = null, me = null;
		function showMap(p, stores) {
			if (typeof L === 'undefined') { return; }
			mapEl.hidden = false;
			if (!map) {
				map = L.map(mapEl, { scrollWheelZoom: false }).setView([p.lat, p.lng], 13);
				L.tileLayer(KPMap.tiles, { maxZoom: 19, attribution: '&copy; OpenStreetMap' }).addTo(map);
				map.on('click', function (e) { var q = { lat: e.latlng.lat, lng: e.latlng.lng }; remember(q); go(q); });
			}
			if (layer) { layer.remove(); }
			layer = L.layerGroup().addTo(map);
			if (me) { me.remove(); }
			me = L.circleMarker([p.lat, p.lng], { radius: 8, color: '#2563eb', fillOpacity: .8 }).addTo(map).bindTooltip('محل شما');
			var pts = [[p.lat, p.lng]];
			(stores || []).forEach(function (s) {
				L.marker([+s.lat, +s.lng]).addTo(layer).bindPopup('<b>' + esc(s.name) + '</b><br>' + esc(s.address));
				pts.push([+s.lat, +s.lng]);
			});
			map.fitBounds(pts, { padding: [24, 24], maxZoom: 15 });
			setTimeout(function () { map.invalidateSize(); }, 50);
		}
		function go(p) { load(box, p, false, function (stores) { showMap(p, stores); }); }

		box.querySelector('.kp-nearby__locate').addEventListener('click', function () {
			if (!navigator.geolocation) { box.querySelector('.kp-nearby__pick').click(); return; }
			var btn = this; btn.disabled = true;
			navigator.geolocation.getCurrentPosition(function (pos) {
				btn.disabled = false;
				var p = { lat: pos.coords.latitude, lng: pos.coords.longitude };
				remember(p); go(p);
			}, function () {
				btn.disabled = false;
				box.querySelector('.kp-nearby__list').innerHTML = '<p class="kp-muted">دسترسی به موقعیت داده نشد؛ روی نقشه محل خود را بزنید.</p>';
				showMap({ lat: KPMap.lat, lng: KPMap.lng }, []);
			}, { enableHighAccuracy: true, timeout: 12000, maximumAge: 300000 });
		});
		box.querySelector('.kp-nearby__pick').addEventListener('click', function () {
			var p = saved() || { lat: KPMap.lat, lng: KPMap.lng };
			showMap(p, []);
			box.querySelector('.kp-nearby__list').innerHTML = '<p class="kp-muted">روی نقشه محل خود را بزنید.</p>';
		});
		var p0 = saved();
		if (p0) { go(p0); }
	});

	// ---- checkout: follow the store-location picker
	var cbox = document.querySelector('.kp-nearby[data-context="checkout"]');
	if (cbox) {
		var timer = null;
		var onLoc = function (p) { clearTimeout(timer); timer = setTimeout(function () { load(cbox, p, +KPStores.pickup === 1); }, 300); };
		document.addEventListener('kp:location', function (e) { onLoc(e.detail); });
		var lat = document.querySelector('.kp-map-field .kp-lat'), lng = document.querySelector('.kp-map-field .kp-lng');
		if (lat && lat.value) { onLoc({ lat: lat.value, lng: lng.value }); }
	}
})();
