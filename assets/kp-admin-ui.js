/* Koushaplus admin UI: turns the long settings form into tabs (one form, so saving is
   unchanged), remembers the open tab, and opens a tab from #kp-tab-xxx links. */
(function () {
	'use strict';
	var form = document.querySelector('.kp-settings-form');
	if (!form) { return; }
	var wrap = form.closest('.kp-settings');
	var heads = form.querySelectorAll('h2[data-tab]');
	if (!heads.length) { return; }

	var panels = {}, order = [], labels = {};
	function panel(key) {
		if (!panels[key]) {
			var p = document.createElement('section');
			p.className = 'kp-tab-panel';
			p.id = 'kp-tab-' + key;
			p.setAttribute('role', 'tabpanel');
			panels[key] = p;
			order.push(key);
		}
		return panels[key];
	}
	// Move each heading and everything up to the next heading into its tab's panel.
	var nodes = [].slice.call(form.childNodes), current = null;
	nodes.forEach(function (n) {
		if (n.nodeType === 1 && n.matches('h2[data-tab]')) {
			current = n.getAttribute('data-tab');
			if (n.getAttribute('data-label')) { labels[current] = n.getAttribute('data-label'); }
		}
		if (current && !(n.nodeType === 1 && n.matches('p.submit'))) { panel(current).appendChild(n); }
	});
	var submit = form.querySelector('p.submit');
	var nav = document.createElement('nav');
	nav.className = 'kp-tabs-nav';
	nav.setAttribute('role', 'tablist');
	order.forEach(function (k) {
		var b = document.createElement('button');
		b.type = 'button';
		b.className = 'kp-tabs-nav__item';
		b.setAttribute('role', 'tab');
		b.dataset.tab = k;
		b.textContent = labels[k] || k;
		nav.appendChild(b);
		form.insertBefore(panels[k], submit);
	});
	form.insertBefore(nav, form.querySelector('.kp-tab-panel'));
	if (submit) { submit.classList.add('kp-savebar'); }

	// Extras outside the form (test SMS...) join their tab visually.
	document.querySelectorAll('.kp-settings-extra[data-tab]').forEach(function (x) {
		var k = x.getAttribute('data-tab');
		if (panels[k]) { x.dataset.extra = k; }
	});

	function show(k) {
		if (!panels[k]) { k = order[0]; }
		order.forEach(function (o) {
			var on = o === k;
			panels[o].hidden = !on;
			var b = nav.querySelector('[data-tab="' + o + '"]');
			b.classList.toggle('is-active', on);
			b.setAttribute('aria-selected', on ? 'true' : 'false');
		});
		document.querySelectorAll('.kp-settings-extra[data-extra]').forEach(function (x) { x.hidden = x.dataset.extra !== k; });
		try { sessionStorage.setItem('kp_settings_tab', k); } catch (e) { /* private mode */ }
		if (history.replaceState) { history.replaceState(null, '', '#kp-tab-' + k); }
	}
	nav.addEventListener('click', function (e) {
		var b = e.target.closest('[data-tab]');
		if (b) { show(b.dataset.tab); }
	});
	var fromHash = (location.hash.match(/^#kp-tab-([\w-]+)/) || [])[1];
	var saved = null;
	try { saved = sessionStorage.getItem('kp_settings_tab'); } catch (e) { /* ignore */ }
	show(fromHash || saved || order[0]);
	wrap.classList.add('is-tabbed');

	// Unsaved-changes hint on the save bar.
	form.addEventListener('input', function () { if (submit) { submit.classList.add('is-dirty'); } }, { once: true });
})();
