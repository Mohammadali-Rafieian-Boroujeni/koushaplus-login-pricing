/* خرید اعتباری: amount stepper with live guarantee and words, field checks as the
   colleague types, "read to the end" before signing, and the SMS signing code. */
(function () {
	'use strict';
	if (typeof KPCredit === 'undefined') { return; }

	var FA = '۰۱۲۳۴۵۶۷۸۹', AR = '٠١٢٣٤٥٦٧٨٩';
	function en(s) {
		return String(s == null ? '' : s).replace(/[۰-۹٠-٩]/g, function (d) { var i = FA.indexOf(d); return String(i > -1 ? i : AR.indexOf(d)); });
	}
	function fa(s) { return String(s).replace(/\d/g, function (d) { return FA[d]; }); }
	function digits(s) { return en(s).replace(/\D/g, ''); }
	function group(n) { return Math.round(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
	function money(n) { return fa(group(n).replace(/,/g, '٬')) + ' ' + KPCredit.currency; }

	/* Persian words — same rules as KP_Credit::words(). */
	var ONES = ['', 'یک', 'دو', 'سه', 'چهار', 'پنج', 'شش', 'هفت', 'هشت', 'نه'];
	var TEENS = ['ده', 'یازده', 'دوازده', 'سیزده', 'چهارده', 'پانزده', 'شانزده', 'هفده', 'هجده', 'نوزده'];
	var TENS = ['', '', 'بیست', 'سی', 'چهل', 'پنجاه', 'شصت', 'هفتاد', 'هشتاد', 'نود'];
	var HUND = ['', 'یکصد', 'دویست', 'سیصد', 'چهارصد', 'پانصد', 'ششصد', 'هفتصد', 'هشتصد', 'نهصد'];
	var SCALE = ['', 'هزار', 'میلیون', 'میلیارد', 'هزار میلیارد'];
	function three(x) {
		var p = [];
		if (x >= 100) { p.push(HUND[Math.floor(x / 100)]); x %= 100; }
		if (x >= 20) { p.push(TENS[Math.floor(x / 10)]); x %= 10; if (x) { p.push(ONES[x]); } }
		else if (x >= 10) { p.push(TEENS[x - 10]); }
		else if (x > 0) { p.push(ONES[x]); }
		return p.join(' و ');
	}
	function words(n) {
		n = Math.floor(n);
		if (!n) { return 'صفر'; }
		var parts = [], i = 0;
		while (n > 0 && i < SCALE.length) {
			var c = n % 1000;
			if (c) { parts.unshift((three(c) + ' ' + SCALE[i]).trim()); }
			n = Math.floor(n / 1000); i++;
		}
		return parts.join(' و ');
	}

	/* ---------- validators (mirror the PHP ones) ---------- */
	function validSheba(raw) {
		var s = en(raw).replace(/[\s-]/g, '').toUpperCase();
		if (/^\d{24}$/.test(s)) { s = 'IR' + s; }
		if (!/^IR\d{24}$/.test(s)) { return ''; }
		var num = s.slice(4) + '1827' + s.slice(2, 4), mod = 0;
		for (var i = 0; i < num.length; i += 7) { mod = parseInt(String(mod) + num.slice(i, i + 7), 10) % 97; }
		return mod === 1 ? s : '';
	}
	function validNid(raw, only10) {
		var id = digits(raw);
		if (id.length === 11 && !only10) { return true; }
		if (id.length !== 10 || /^(\d)\1{9}$/.test(id)) { return false; }
		var sum = 0;
		for (var i = 0; i < 9; i++) { sum += +id[i] * (10 - i); }
		var r = sum % 11, c = +id[9];
		return (r < 2 && c === r) || (r >= 2 && c === 11 - r);
	}
	function validMobile(raw) {
		var m = digits(raw);
		if (m.indexOf('0098') === 0) { m = '0' + m.slice(4); } else if (m.indexOf('98') === 0 && m.length === 12) { m = '0' + m.slice(2); } else if (m.length === 10 && m[0] === '9') { m = '0' + m; }
		return /^09\d{9}$/.test(m);
	}
	function validJdate(raw) {
		var m = en(raw).trim().match(/^(1[34]\d{2})[\/\-.](\d{1,2})[\/\-.](\d{1,2})$/);
		return !!m && +m[2] >= 1 && +m[2] <= 12 && +m[3] >= 1 && +m[3] <= (+m[2] <= 6 ? 31 : 30);
	}

	var checks = {
		mobile: function (v) { return validMobile(v) ? '' : 'شمارهٔ همراه ۱۱ رقمی با ۰۹'; },
		nid10: function (v) { return validNid(v, true) ? '' : 'کد ملی ۱۰ رقمی درست نیست'; },
		nid: function (v) { return validNid(v, false) ? '' : 'کد / شناسهٔ ملی درست نیست'; },
		license: function (v) { return /^[0-9A-Za-z\/\-]{5,24}$/.test(en(v).trim()) ? '' : 'دست‌کم ۵ نویسه (رقم، حرف لاتین، - یا /)'; },
		sayad: function (v) { return digits(v).length === 16 ? '' : 'شناسهٔ صیادی ۱۶ رقم است'; },
		sheba: function (v) {
			var s = validSheba(v);
			if (!s) { return 'شبا: IR و ۲۴ رقم'; }
			var b = KPCredit.banks[s.slice(4, 7)];
			return b ? { ok: '✓ بانک ' + b } : '';
		},
		jdate: function (v) { return validJdate(v) ? '' : 'به شکل ۱۴۰۵/۱۲/۲۹'; }
	};

	function mark(input) {
		var key = input.getAttribute('data-v'), p = input.closest('.kp-f');
		if (!key || !p) { return true; }
		var msg = p.querySelector('.kp-f__msg');
		if (!p.dataset.help && msg) { p.dataset.help = msg.textContent; }
		if (!input.value.trim()) { p.classList.remove('is-ok', 'is-bad'); if (msg) { msg.textContent = p.dataset.help || ''; } return false; }
		var r = checks[key](input.value);
		var ok = r === '' || (r && r.ok);
		p.classList.toggle('is-ok', !!ok);
		p.classList.toggle('is-bad', !ok);
		input.setAttribute('aria-invalid', ok ? 'false' : 'true');
		if (msg) { msg.textContent = ok ? (r && r.ok ? r.ok : (p.dataset.help || '')) : r; }
		return !!ok;
	}

	/* ---------- form ---------- */
	var form = document.querySelector('.kp-credit-form');
	if (form) {
		form.querySelectorAll('input[data-v]').forEach(function (inp) {
			inp.addEventListener('input', function () {
				if (inp.dataset.v === 'sayad') {
					var d = digits(inp.value).slice(0, 16);
					inp.value = d.replace(/(\d{4})(?=\d)/g, '$1 ');
				} else if (inp.dataset.v === 'jdate') {
					inp.value = en(inp.value);
				} else if (inp.dataset.v !== 'license' && inp.dataset.v !== 'sheba') {
					inp.value = en(inp.value).replace(/[^\d+]/g, '');
				}
				if (inp.closest('.kp-f').classList.contains('is-bad')) { mark(inp); }
			});
			inp.addEventListener('blur', function () { mark(inp); });
		});

		/* amount */
		var box = form.querySelector('.kp-amount'), amt = form.querySelector('#kp-cr-amount');
		var min = +box.dataset.min, step = +box.dataset.step, max = +box.dataset.max, ratio = +box.dataset.ratio || KPCredit.ratio;
		function value() { return +digits(amt.value) || 0; }
		function render(v) {
			var g = Math.ceil(v * ratio), bad = v < min || (max > 0 && v > max);
			form.querySelectorAll('[data-out=amount]').forEach(function (el) { el.textContent = money(v); });
			form.querySelectorAll('[data-out=guarantee]').forEach(function (el) { el.textContent = money(g); });
			form.querySelector('#kp-amount-words').textContent = v ? words(v) + ' ' + KPCredit.currency : '';
			amt.closest('.kp-amount__field').classList.toggle('is-bad', bad);
			box.querySelectorAll('.kp-chip-btn').forEach(function (b) { b.classList.toggle('is-active', +b.dataset.value === v); });
			box.querySelector('[data-delta="-1"]').disabled = v - step < min;
			box.querySelector('[data-delta="1"]').disabled = max > 0 && v + step > max;
		}
		function set(v) {
			v = Math.max(min, max > 0 ? Math.min(max, v) : v);
			amt.value = group(v);
			render(v);
		}
		box.querySelectorAll('.kp-amount__btn').forEach(function (b) {
			b.addEventListener('click', function () {
				var v = value(), d = +b.dataset.delta;
				// Snap to the step grid so "+" from an odd amount lands on a round number.
				set(d > 0 ? Math.floor(v / step) * step + step : Math.ceil(v / step) * step - step);
			});
		});
		box.querySelectorAll('.kp-chip-btn').forEach(function (b) { b.addEventListener('click', function () { set(+b.dataset.value); }); });
		amt.addEventListener('input', function () {
			var v = value();
			var pos = amt.value.length - amt.selectionStart;
			amt.value = v ? group(v) : '';
			try { amt.setSelectionRange(amt.value.length - pos, amt.value.length - pos); } catch (e) { /* not focusable */ }
			render(v);
		});
		amt.addEventListener('blur', function () { if (value() < min) { set(min); } });
		render(value());

		form.addEventListener('submit', function (e) {
			var first = null;
			form.querySelectorAll('input[required], textarea[required]').forEach(function (inp) {
				var ok = inp.getAttribute('data-v') ? mark(inp) : inp.value.trim().length >= (inp.tagName === 'TEXTAREA' ? 10 : 2);
				if (!inp.getAttribute('data-v')) { inp.closest('.kp-f') && inp.closest('.kp-f').classList.toggle('is-bad', !ok); }
				if (!ok && !first) { first = inp; }
			});
			var v = value();
			if (v < min || (max > 0 && v > max)) { first = first || amt; }
			if (first) { e.preventDefault(); first.focus(); first.scrollIntoView({ behavior: 'smooth', block: 'center' }); return; }
			form.querySelector('button[type=submit]').disabled = true;
		});
	}

	/* ---------- sign ---------- */
	var sign = document.querySelector('.kp-sign');
	if (sign) {
		var doc = document.querySelector('.kp-contract'), hint = document.querySelector('.kp-contract__hint');
		var checksBox = sign.querySelector('.kp-sign__checks'), submit = sign.querySelector('button[type=submit]');
		var nameIn = sign.querySelector('#kp-sign-name'), codeIn = sign.querySelector('#kp-sign-code');
		var needOtp = sign.dataset.otp === '1';
		function norm(s) { return String(s).replace(/ي/g, 'ی').replace(/ك/g, 'ک').replace(/ة/g, 'ه').replace(/[\s‌]+/g, ' ').trim(); }
		function unlock() {
			checksBox.disabled = false;
			doc.classList.add('is-read');
			hint.textContent = '✓ متن قرارداد را تا انتها دیدید. اکنون بندها را تأیید و امضا کنید.';
			hint.classList.add('is-ok');
		}
		function atEnd() { return doc.scrollTop + doc.clientHeight >= doc.scrollHeight - 24; }
		doc.addEventListener('scroll', function () { if (checksBox.disabled && atEnd()) { unlock(); } });
		if (atEnd()) { unlock(); }

		function ready() {
			var all = Array.prototype.every.call(sign.querySelectorAll('input[type=checkbox]'), function (c) { return c.checked; });
			var nameOk = norm(nameIn.value) === nameIn.dataset.expect;
			var np = nameIn.closest('.kp-f');
			np.classList.toggle('is-ok', nameOk);
			np.classList.toggle('is-bad', !!nameIn.value && !nameOk);
			np.querySelector('.kp-f__msg').textContent = nameIn.value && !nameOk ? 'دقیقاً: ' + nameIn.dataset.expect : '';
			var codeOk = !needOtp || digits(codeIn.value).length >= 4;
			submit.disabled = !(all && nameOk && codeOk && !checksBox.disabled);
		}
		sign.addEventListener('input', ready);
		sign.addEventListener('change', ready);
		sign.addEventListener('submit', function (e) {
			ready();
			if (submit.disabled) { e.preventDefault(); return; }
			setTimeout(function () { submit.disabled = true; submit.textContent = '⏳ در حال ثبت…'; }, 0);
		});

		if (needOtp) {
			var send = sign.querySelector('.kp-otp__send'), omsg = codeIn.closest('.kp-f').querySelector('.kp-f__msg'), timer = null;
			codeIn.addEventListener('input', function () { codeIn.value = digits(codeIn.value).slice(0, 8); });
			function countdown(s) {
				clearInterval(timer);
				send.disabled = true;
				timer = setInterval(function () {
					s--;
					send.textContent = s > 0 ? 'ارسال دوباره (' + fa(s) + ')' : 'ارسال دوباره';
					if (s <= 0) { clearInterval(timer); send.disabled = false; }
				}, 1000);
			}
			send.addEventListener('click', function () {
				send.disabled = true;
				omsg.textContent = 'در حال ارسال…';
				var fd = new FormData();
				fd.append('action', 'kp_credit_otp');
				fd.append('nonce', KPCredit.nonce);
				fetch(KPCredit.ajax, { method: 'POST', body: fd, credentials: 'same-origin' })
					.then(function (r) { return r.json(); })
					.then(function (j) {
						if (j.success) {
							omsg.textContent = '✓ کد به ' + fa(j.data.mobile) + ' فرستاده شد.';
							codeIn.closest('.kp-f').classList.add('is-ok');
							codeIn.focus();
							countdown(j.data.wait || 60);
						} else {
							omsg.textContent = (j.data && j.data.message) || 'ارسال نشد.';
							if (j.data && j.data.wait) { countdown(j.data.wait); } else { send.disabled = false; }
						}
					})
					.catch(function () { omsg.textContent = 'ارتباط برقرار نشد.'; send.disabled = false; });
			});
		}
		var pr = sign.querySelector('.kp-print');
		if (pr) {
			pr.addEventListener('click', function () {
				var w = window.open('', '_blank');
				if (!w) { return; }
				w.document.write('<!doctype html><html dir="rtl" lang="fa"><head><meta charset="utf-8"><title>پیش‌نویس قرارداد</title><style>body{font-family:Vazirmatn,Tahoma,sans-serif;line-height:2;max-width:780px;margin:24px auto;padding:0 16px}h4{text-align:center}h5{margin:18px 0 4px;border-bottom:1px solid #ddd}p{text-align:justify;margin:0 0 6px;font-size:14px}.wm{position:fixed;top:40%;left:0;right:0;text-align:center;font-size:72px;color:rgba(0,0,0,.06);transform:rotate(-20deg)}</style></head><body><div class="wm">پیش‌نویس</div>' + doc.innerHTML + '</body></html>');
				w.document.close();
				w.focus();
				w.print();
			});
		}
	}

	/* copy buttons (payee name / national ID) */
	document.querySelectorAll('.kp-credit .kp-copy__btn').forEach(function (b) {
		b.addEventListener('click', function () {
			var t = b.getAttribute('data-copy');
			var done = function () { var o = b.textContent; b.textContent = '✓ کپی شد'; setTimeout(function () { b.textContent = o; }, 1500); };
			if (navigator.clipboard) { navigator.clipboard.writeText(t).then(done); } else { var i = document.createElement('input'); i.value = t; document.body.appendChild(i); i.select(); document.execCommand('copy'); i.remove(); done(); }
		});
	});
})();
