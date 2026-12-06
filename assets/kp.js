(function () {
	'use strict';

	var FA = '۰۱۲۳۴۵۶۷۸۹', AR = '٠١٢٣٤٥٦٧٨٩';
	function en(s) {
		return String(s).replace(/[۰-۹٠-٩]/g, function (d) {
			var i = FA.indexOf(d);
			return i > -1 ? i : AR.indexOf(d);
		});
	}

	function post(data) {
		var fd = new FormData();
		Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
		return fetch(KP.ajax_url, { method: 'POST', body: fd, credentials: 'same-origin' })
			.then(function (r) { return r.json(); });
	}

	document.querySelectorAll('.kp-login[data-redirect]').forEach(function (root) {
		var msg = root.querySelector('.kp-msg');
		var fMobile = root.querySelector('.kp-step--mobile');
		var fCode = root.querySelector('.kp-step--code');
		var resend = root.querySelector('.kp-resend');
		var show = root.querySelector('.kp-mobile-show');
		var mobile = '', timer = null;

		function say(text, ok) {
			msg.textContent = text || '';
			msg.hidden = !text;
			msg.className = 'kp-msg' + (ok ? ' kp-ok' : '');
		}
		function busy(form, on) {
			form.querySelectorAll('button').forEach(function (b) { b.disabled = on; });
		}
		function countdown(sec) {
			clearInterval(timer);
			resend.disabled = true;
			(function tick() {
				resend.textContent = sec > 0 ? 'ارسال دوباره (' + String(sec).replace(/\d/g, function (d) { return FA[d]; }) + ')' : 'ارسال دوباره';
				if (sec <= 0) { resend.disabled = false; return; }
				sec--; timer = setTimeout(tick, 1000);
			})();
		}
		function send(form) {
			say('');
			busy(form, true);
			post({ action: 'kp_send_otp', mobile: mobile }).then(function (j) {
				if (!j.success) {
					say(j.data && j.data.message ? j.data.message : 'خطا رخ داد.');
					busy(form, false);
					return;
				}
				mobile = j.data.mobile;
				show.textContent = mobile;
				fMobile.hidden = true;
				fCode.hidden = false;
				busy(form, false);
				countdown(j.data.wait || 60);
				fCode.querySelector('input').focus();
			}).catch(function () { say('ارتباط با کارساز برقرار نشد.'); busy(form, false); });
		}

		fMobile.addEventListener('submit', function (e) {
			e.preventDefault();
			mobile = en(fMobile.mobile.value).replace(/\D/g, '');
			if (!/^(0|98|0098|\+98)?9\d{9}$/.test(mobile)) { say('شمارهٔ موبایل درست نیست.'); return; }
			send(fMobile);
		});

		fCode.addEventListener('submit', function (e) {
			e.preventDefault();
			var code = en(fCode.code.value).replace(/\D/g, '');
			if (!code) { say('کد را بنویسید.'); return; }
			say('');
			busy(fCode, true);
			var coll = fMobile.querySelector('input[name="colleague"]');
			var mkt = fMobile.querySelector('input[name="mkt"]');
			post({ action: 'kp_verify_otp', mobile: mobile, code: code, redirect: root.getAttribute('data-redirect') || '', colleague: coll && coll.checked ? 1 : 0, mkt: mkt ? en(mkt.value).trim() : '' })
				.then(function (j) {
					if (j.success) { say('ورود انجام شد…', true); window.location.href = j.data.redirect; return; }
					say(j.data && j.data.message ? j.data.message : 'خطا رخ داد.');
					busy(fCode, false);
					countdown(0);
				}).catch(function () { say('ارتباط با کارساز برقرار نشد.'); busy(fCode, false); });
		});

		resend.addEventListener('click', function () { send(fCode); });

		// Code box: Latin digits only, submit by itself once the code is complete.
		var len = +root.getAttribute('data-len') || 0, codeIn = fCode.querySelector('input[name="code"]');
		codeIn.addEventListener('input', function () {
			codeIn.value = en(codeIn.value).replace(/\D/g, '').slice(0, len || 8);
			if (len && codeIn.value.length === len && !fCode.querySelector('button[type=submit]').disabled) {
				fCode.requestSubmit ? fCode.requestSubmit() : fCode.dispatchEvent(new Event('submit', { cancelable: true }));
			}
		});
		fMobile.mobile.addEventListener('input', function () { fMobile.mobile.value = en(fMobile.mobile.value).replace(/[^\d+]/g, ''); });
		// Android Chrome: read the code straight from the SMS when the message carries the origin-bound line.
		if ('OTPCredential' in window) {
			new MutationObserver(function () {
				if (fCode.hidden || root.dataset.otpListening) { return; }
				root.dataset.otpListening = '1';
				var ac = new AbortController();
				fMobile.addEventListener('submit', function () { ac.abort(); }, { once: true });
				navigator.credentials.get({ otp: { transport: ['sms'] }, signal: ac.signal }).then(function (c) {
					if (c && c.code) { codeIn.value = c.code; codeIn.dispatchEvent(new Event('input')); }
				}).catch(function () {}).then(function () { delete root.dataset.otpListening; });
			}).observe(fCode, { attributes: true, attributeFilter: ['hidden'] });
		}
		root.querySelector('.kp-edit').addEventListener('click', function (e) {
			e.preventDefault();
			clearTimeout(timer);
			fCode.hidden = true;
			fMobile.hidden = false;
			say('');
		});
	});
})();
