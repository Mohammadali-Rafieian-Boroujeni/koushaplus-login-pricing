/* Koushaplus app: install prompt, alert center, notifications. No dependencies. */
(function () {
	'use strict';
	var C = window.kpApp;
	var root = document.querySelector('.kp-app');
	if (!C || !root) return;

	var $ = function (s, el) { return (el || root).querySelector(s); };
	var store = {
		get: function (k, d) { try { var v = localStorage.getItem('kpApp.' + k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } },
		set: function (k, v) { try { localStorage.setItem('kpApp.' + k, JSON.stringify(v)); } catch (e) {} }
	};
	var standalone = (window.matchMedia && matchMedia('(display-mode: standalone)').matches) || navigator.standalone === true;
	var ios = /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
	var deferred = null, reg = null;
	var sheet = $('.kp-app-install'), bell = $('.kp-app-bell'), panel = $('.kp-app-panel');
	var card = document.querySelector('.kp-app-card');

	root.hidden = false;
	if (C.color) root.style.setProperty('--kpa', C.color);
	if (!C.colleague) [].forEach.call(root.querySelectorAll('[data-kp-for="colleague"]'), function (x) { x.remove(); });
	if (!C.marketer) [].forEach.call(root.querySelectorAll('[data-kp-for="marketer"]'), function (x) { x.remove(); });

	function toast(msg) {
		var t = $('.kp-app-toast');
		t.textContent = msg;
		t.hidden = false;
		clearTimeout(toast.t);
		toast.t = setTimeout(function () { t.hidden = true; }, 3500);
	}

	/* ---------- service worker ---------- */
	if ('serviceWorker' in navigator) {
		navigator.serviceWorker.register(C.sw, { scope: C.scope }).then(function (r) {
			reg = r;
			return navigator.serviceWorker.ready;
		}).then(function (r) {
			reg = r;
			if (C.bell && notifyOn()) ping();
		}).catch(function () {});
	}

	function notifyOn() { return 'Notification' in window && Notification.permission === 'granted'; }
	function ping() { if (reg && reg.active) reg.active.postMessage('kp-alerts'); }

	/* ---------- install prompt ---------- */
	var canInstall = function () { return !standalone && (deferred || ios); };

	function openSheet() {
		if (!canInstall()) return;
		$('.kp-app-install__ios').hidden = !(ios && !deferred);
		$('[data-kp-app="install"]').hidden = !deferred;
		$('.kp-app-install__perks').hidden = ios && !deferred;
		sheet.hidden = false;
		requestAnimationFrame(function () { sheet.classList.add('is-open'); });
		closePanel();
	}
	function closeSheet(snooze) {
		sheet.classList.remove('is-open');
		setTimeout(function () { sheet.hidden = true; }, 250);
		if (snooze) store.set('snooze', Date.now() + C.snooze * 86400000);
	}
	function maybePrompt() {
		if (!C.prompt || !canInstall() || store.get('snooze', 0) > Date.now()) return;
		if (store.get('views', 0) < C.after) return;
		setTimeout(openSheet, 1500);
	}

	store.set('views', store.get('views', 0) + 1);
	window.addEventListener('beforeinstallprompt', function (e) {
		e.preventDefault();
		deferred = e;
		syncCard();
		maybePrompt();
	});
	window.addEventListener('appinstalled', function () {
		deferred = null;
		closeSheet(false);
		syncCard();
		toast('اپ ' + C.name + ' نصب شد. از صفحهٔ گوشی بازش کنید.');
	});
	if (ios) maybePrompt();

	function syncCard() {
		if (!card) return;
		var state = card.querySelector('[data-kp-app-state]'), btn = card.querySelector('[data-kp-app="open-install"]');
		if (standalone) {
			state.textContent = notifyOn() ? '✅ اپ نصب است و اعلان‌ها روشن هستند.' : '✅ اپ نصب است. اعلان‌ها را روشن کنید تا هشدارها روی صفحهٔ گوشی بیایند.';
			btn.textContent = 'روشن کردن اعلان';
			btn.dataset.kpApp = 'notify';
			btn.hidden = notifyOn() || !('Notification' in window);
			card.hidden = false;
		} else {
			card.hidden = !canInstall();
		}
	}
	syncCard();

	/* ---------- alerts ---------- */
	var data = { alerts: [], unread: 0 };

	function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }

	function draw() {
		var n = $('.kp-app-bell__n');
		n.hidden = !data.unread;
		n.textContent = data.unread > 9 ? '۹+' : String(data.unread).replace(/\d/g, function (d) { return '۰۱۲۳۴۵۶۷۸۹'[d]; });
		bell.hidden = !(data.alerts.length || standalone);
		bell.classList.toggle('has-new', data.unread > 0);
		bell.setAttribute('aria-label', data.unread ? 'هشدارها، ' + data.unread + ' تازه' : 'هشدارها');
		var list = $('.kp-app-list');
		list.innerHTML = data.alerts.map(function (a) {
			var body = '<span class="kp-app-item__icon" aria-hidden="true">' + esc(a.icon) + '</span><span class="kp-app-item__body"><b>' + esc(a.title) + '</b>' + (a.text ? '<span>' + esc(a.text) + '</span>' : '') + '</span>' + (a.new ? '<i class="kp-app-item__dot" aria-label="تازه"></i>' : '');
			return '<li class="kp-app-item kp-app-item--' + esc(a.level) + '">' + (a.url ? '<a href="' + esc(a.url) + '">' + body + '</a>' : '<div>' + body + '</div>') + '</li>';
		}).join('');
		$('.kp-app-empty').hidden = data.alerts.length > 0;
		$('.kp-app-notify').hidden = !('Notification' in window) || Notification.permission !== 'default' || (ios && !standalone);
		if (navigator.setAppBadge) { data.unread ? navigator.setAppBadge(data.unread).catch(function () {}) : navigator.clearAppBadge().catch(function () {}); }
	}

	function load() {
		return fetch(C.ajax + '?action=kp_app_alerts', { credentials: 'same-origin', cache: 'no-store' })
			.then(function (r) { return r.json(); })
			.then(function (j) { if (j && j.success) { data = j.data; draw(); } })
			.catch(function () {});
	}

	function markSeen() {
		if (!data.unread) return;
		var f = new FormData();
		f.append('action', 'kp_app_seen');
		f.append('nonce', C.nonce);
		fetch(C.ajax, { method: 'POST', body: f, credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (j) {
				if (j && j.success) {
					data.unread = 0; // keep the «new» dots on screen until the panel is closed
					draw();
				}
			}).catch(function () {});
	}

	function openPanel() {
		closeSheet(false);
		panel.hidden = false;
		bell.setAttribute('aria-expanded', 'true');
		requestAnimationFrame(function () { panel.classList.add('is-open'); });
		markSeen();
	}
	function closePanel() {
		if (panel.hidden) return;
		panel.classList.remove('is-open');
		bell.setAttribute('aria-expanded', 'false');
		setTimeout(function () { panel.hidden = true; }, 200);
		data.alerts.forEach(function (a) { a.new = false; });
	}

	function askNotify() {
		if (!('Notification' in window)) return;
		Notification.requestPermission().then(function (p) {
			if (p !== 'granted') { toast('اعلان روشن نشد. می‌توانید بعداً از تنظیمات مرورگر روشنش کنید.'); return; }
			toast('اعلان‌ها روشن شد.');
			if (reg && reg.periodicSync) reg.periodicSync.register('kp-alerts', { minInterval: 6 * 3600 * 1000 }).catch(function () {});
			ping();
			draw();
			syncCard();
		});
	}

	if (C.bell) {
		load();
		setInterval(function () {
			if (document.visibilityState === 'visible') { load(); if (notifyOn()) ping(); }
		}, 10 * 60 * 1000);
	}

	/* ---------- clicks ---------- */
	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-kp-app]');
		if (!b) {
			if (!panel.hidden && !e.target.closest('.kp-app-panel')) closePanel();
			return;
		}
		var a = b.dataset.kpApp;
		if (a === 'install' && deferred) {
			deferred.prompt();
			deferred.userChoice.then(function (c) { if (c.outcome !== 'accepted') closeSheet(true); deferred = null; syncCard(); });
		} else if (a === 'later') {
			closeSheet(true);
		} else if (a === 'open-install') {
			openSheet();
		} else if (a === 'bell') {
			panel.hidden ? openPanel() : closePanel();
		} else if (a === 'close') {
			closePanel();
		} else if (a === 'notify') {
			askNotify();
		}
	});
	document.addEventListener('keydown', function (e) {
		if (e.key === 'Escape') { closePanel(); if (!sheet.hidden) closeSheet(true); }
	});
})();
