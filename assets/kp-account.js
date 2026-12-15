/* My Account: cheque inquiry, image upload, small helpers. */
(function () {
	'use strict';
	var FA = '۰۱۲۳۴۵۶۷۸۹', AR = '٠١٢٣٤٥٦٧٨٩';
	function en(s) {
		return String(s || '').replace(/[۰-۹٠-٩]/g, function (d) { var i = FA.indexOf(d); return String(i > -1 ? i : AR.indexOf(d)); });
	}
	function esc(s) {
		var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML;
	}

	// Cheque image: upload as soon as a file is chosen.
	document.querySelectorAll('.kp-upload input[type=file]').forEach(function (inp) {
		inp.addEventListener('change', function () {
			if (!inp.files.length) { return; }
			if (inp.files[0].size > 5 * 1024 * 1024) { alert('حجم پرونده بیش از ۵ مگابایت است.'); inp.value = ''; return; }
			inp.closest('label').firstChild.textContent = '⏳ در حال بارگذاری… ';
			inp.form.submit();
		});
	});

	// Marketer panel: copy code / link, native share where the phone supports it.
	document.querySelectorAll('.kp-mkt [data-copy]').forEach(function (b) {
		b.addEventListener('click', function () {
			var t = b.getAttribute('data-copy'), old = b.textContent;
			var done = function () { b.textContent = '✓ کپی شد'; setTimeout(function () { b.textContent = old; }, 1500); };
			if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(t).then(done); return; }
			var i = document.createElement('textarea'); i.value = t; document.body.appendChild(i); i.select();
			try { document.execCommand('copy'); done(); } catch (e) { /* ignore */ } i.remove();
		});
	});
	var share = document.querySelector('.kp-mkt-native');
	if (share && navigator.share) {
		share.hidden = false;
		share.addEventListener('click', function () {
			navigator.share({ text: share.getAttribute('data-text'), url: share.getAttribute('data-url') }).catch(function () {});
		});
	}
	var link = document.getElementById('kp-mkt-link');
	if (link) { link.addEventListener('focus', function () { link.select(); }); }

	// Marketer panel: quick jump bar built from the sections actually shown.
	var nav = document.querySelector('.kp-mkt-nav');
	if (nav) {
		var secs = nav.parentNode.querySelectorAll(':scope > [id][data-nav]');
		if (secs.length > 2) {
			secs.forEach(function (s) {
				var a = document.createElement('a');
				a.href = '#' + s.id; a.textContent = s.getAttribute('data-nav'); a.className = 'kp-mkt-nav__item';
				nav.appendChild(a);
			});
			nav.hidden = false;
		}
	}

	// Wallet top-up: chips, thousands separators, amount in words, min/max check.
	var top = document.querySelector('.kp-topup');
	if (top) {
		var ONES = ['', 'یک', 'دو', 'سه', 'چهار', 'پنج', 'شش', 'هفت', 'هشت', 'نه'], TEENS = ['ده', 'یازده', 'دوازده', 'سیزده', 'چهارده', 'پانزده', 'شانزده', 'هفده', 'هجده', 'نوزده'],
			TENS = ['', '', 'بیست', 'سی', 'چهل', 'پنجاه', 'شصت', 'هفتاد', 'هشتاد', 'نود'], HUND = ['', 'یکصد', 'دویست', 'سیصد', 'چهارصد', 'پانصد', 'ششصد', 'هفتصد', 'هشتصد', 'نهصد'], SC = ['', 'هزار', 'میلیون', 'میلیارد', 'هزار میلیارد'];
		var three = function (x) { var p = []; if (x >= 100) { p.push(HUND[Math.floor(x / 100)]); x %= 100; } if (x >= 20) { p.push(TENS[Math.floor(x / 10)]); x %= 10; if (x) { p.push(ONES[x]); } } else if (x >= 10) { p.push(TEENS[x - 10]); } else if (x) { p.push(ONES[x]); } return p.join(' و '); };
		var words = function (n) { n = Math.floor(n); if (!n) { return ''; } var out = [], i = 0; while (n > 0 && i < SC.length) { var c = n % 1000; if (c) { out.unshift((three(c) + ' ' + SC[i]).trim()); } n = Math.floor(n / 1000); i++; } return out.join(' و '); };
		var amt = top.querySelector('[name=kp_amount]'), w = top.querySelector('.kp-topup__words');
		var min = +top.dataset.min, max = +top.dataset.max, cur = top.dataset.currency;
		var val = function () { return +en(amt.value).replace(/\D/g, '') || 0; };
		var render = function () {
			var v = val();
			amt.value = v ? v.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ',') : '';
			var bad = v && (v < min || (max && v > max));
			amt.closest('.kp-amount__field').classList.toggle('is-bad', !!bad);
			w.textContent = v ? words(v) + ' ' + cur + (bad ? ' — خارج از بازهٔ مجاز' : '') : '';
			top.querySelectorAll('.kp-chip-btn').forEach(function (b) { b.classList.toggle('is-active', +b.dataset.value === v); });
		};
		amt.addEventListener('input', render);
		top.querySelectorAll('.kp-chip-btn').forEach(function (b) { b.addEventListener('click', function () { amt.value = b.dataset.value; render(); amt.focus(); }); });
		top.addEventListener('submit', function (e) {
			var v = val();
			if (!v || v < min || (max && v > max)) { e.preventDefault(); render(); amt.focus(); return; }
			top.querySelector('button[type=submit]').disabled = true;
			top.querySelector('button[type=submit]').textContent = '⏳ انتقال به درگاه…';
		});
	}

	// Sayad inquiry.
	var form = document.querySelector('.kp-inquiry');
	if (!form) { return; }
	var out = document.querySelector('.kp-inquiry__result');
	var sayad = form.querySelector('[name=sayad]');

	sayad.addEventListener('input', function () {
		var d = en(sayad.value).replace(/\D/g, '').slice(0, 16);
		sayad.value = d.replace(/(\d{4})(?=\d)/g, '$1 ');
	});

	form.addEventListener('submit', function (e) {
		e.preventDefault();
		var s = en(sayad.value).replace(/\D/g, '');
		if (s.length !== 16) { out.innerHTML = '<div class="kp-alert kp-alert--danger">شناسهٔ صیادی باید ۱۶ رقم باشد.</div>'; return; }
		var btn = form.querySelector('button');
		btn.disabled = true;
		out.innerHTML = '<div class="kp-muted">در حال استعلام…</div>';
		var fd = new FormData();
		fd.append('action', 'kp_cheque_inquiry');
		fd.append('nonce', KPAcc.nonce);
		fd.append('sayad', s);
		fd.append('nid', en(form.querySelector('[name=nid]').value));
		fetch(KPAcc.ajax, { method: 'POST', body: fd, credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (j) {
				btn.disabled = false;
				if (!j.success) { out.innerHTML = '<div class="kp-alert kp-alert--danger">' + esc(j.data && j.data.message) + '</div>'; return; }
				var d = j.data, h = '<div class="kp-alert kp-alert--ok">✓ شناسهٔ صیادی از نظر ساختار درست است.</div>';
				if (d.remote && d.remote.color) {
					h += '<div class="kp-inq-color kp-inq-color--' + esc(d.remote.color) + '"><span class="kp-swatch kp-swatch--' + esc(d.remote.color) + '"></span><div><b>وضعیت اعتباری صادرکننده: ' + esc(d.remote.label) + '</b><br><small>' + esc(d.remote.hint) + '</small>' + (d.remote.message ? '<br><small>' + esc(d.remote.message) + '</small>' : '') + '</div></div>';
				} else if (d.remote_error) {
					h += '<div class="kp-alert kp-alert--warn">' + esc(d.remote_error) + '</div>';
				} else if (d.remote) {
					h += '<div class="kp-alert kp-alert--warn">سرویس استعلام رنگی برنگرداند. ' + esc(d.remote.message || '') + '</div>';
				} else if (!d.provider) {
					h += '<div class="kp-muted">برای دیدن رنگ اعتباری صادرکننده، از بخش «استعلام چک صیادی» اپ بانک خود استفاده کنید.</div>';
				}
				if (d.local) {
					h += '<div class="kp-card kp-card--inner"><b>این چک در سیستم ما ثبت شده است</b><ul class="kp-kv">'
						+ '<li><span>وضعیت</span><span class="kp-badge kp-badge--' + esc(d.local.key) + '">' + esc(d.local.status) + '</span></li>'
						+ '<li><span>مبلغ</span><span>' + esc(d.local.amount) + '</span></li>'
						+ '<li><span>سررسید</span><span>' + esc(d.local.due) + '</span></li>'
						+ '<li><span>بانک</span><span>' + esc(d.local.bank) + '</span></li></ul></div>';
				}
				out.innerHTML = h;
			})
			.catch(function () { btn.disabled = false; out.innerHTML = '<div class="kp-alert kp-alert--danger">ارتباط برقرار نشد. دوباره بیازمایید.</div>'; });
	});
})();
