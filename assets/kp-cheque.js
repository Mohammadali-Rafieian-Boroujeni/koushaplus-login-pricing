/* Cheque entry on the checkout: rows survive WooCommerce's checkout refreshes,
   validate as the colleague types, and show sum + weighted due (رأس) live. */
(function ($) {
	'use strict';

	var FA = '۰۱۲۳۴۵۶۷۸۹', AR = '٠١٢٣٤٥٦٧٨٩';
	function en(s) {
		return String(s == null ? '' : s).replace(/[۰-۹٠-٩]/g, function (d) {
			var i = FA.indexOf(d); return String(i > -1 ? i : AR.indexOf(d));
		});
	}
	function fa(s) { return String(s).replace(/\d/g, function (d) { return FA[d]; }); }
	function digits(s) { return en(s).replace(/\D/g, ''); }
	function money(n) { return fa(Math.round(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '٬')); }

	function validSheba(raw) {
		var s = en(raw).replace(/[\s-]/g, '').toUpperCase();
		if (/^\d{24}$/.test(s)) { s = 'IR' + s; }
		if (!/^IR\d{24}$/.test(s)) { return ''; }
		var num = s.slice(4) + '1827' + s.slice(2, 4), mod = 0;
		for (var i = 0; i < num.length; i += 7) { mod = parseInt(String(mod) + num.slice(i, i + 7), 10) % 97; }
		return mod === 1 ? s : '';
	}
	function validNid(raw) {
		var id = digits(raw);
		if (id.length === 11) { return true; }
		if (id.length !== 10 || /^(\d)\1{9}$/.test(id)) { return false; }
		var sum = 0;
		for (var i = 0; i < 9; i++) { sum += +id[i] * (10 - i); }
		var r = sum % 11, c = +id[9];
		return (r < 2 && c === r) || (r >= 2 && c === 11 - r);
	}
	function j2g(jy, jm, jd) {
		var gy;
		if (jy > 979) { gy = 1600; jy -= 979; } else { gy = 621; }
		var days = 365 * jy + Math.floor(jy / 33) * 8 + Math.floor(((jy % 33) + 3) / 4) + 78 + jd + (jm < 7 ? (jm - 1) * 31 : (jm - 7) * 30 + 186);
		gy += 400 * Math.floor(days / 146097); days %= 146097;
		if (days > 36524) { gy += 100 * Math.floor(--days / 36524); days %= 36524; if (days >= 365) { days++; } }
		gy += 4 * Math.floor(days / 1461); days %= 1461;
		if (days > 365) { gy += Math.floor((days - 1) / 365); days = (days - 1) % 365; }
		var gd = days + 1, leap = (gy % 4 === 0 && gy % 100 !== 0) || gy % 400 === 0;
		var sal = [0, 31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31], gm;
		for (gm = 1; gm <= 12 && gd > sal[gm]; gm++) { gd -= sal[gm]; }
		return Date.UTC(gy, gm - 1, gd);
	}
	function parseJ(s) {
		var m = en(s).trim().match(/^(1[34]\d{2})[\/\-.](\d{1,2})[\/\-.](\d{1,2})$/);
		if (!m) { return null; }
		var jm = +m[2], jd = +m[3];
		if (jm < 1 || jm > 12 || jd < 1 || jd > (jm <= 6 ? 31 : 30)) { return null; }
		var t = j2g(+m[1], jm, jd);
		// 30 Esfand exists only in a leap year: otherwise it lands on 1 Farvardin.
		if (jm === 12 && jd === 30 && t === j2g(+m[1] + 1, 1, 1)) { return null; }
		return t;
	}
	var DAY = 86400000;

	var state = { rows: null, total: 0 };
	try {
		var saved = JSON.parse(sessionStorage.getItem('kp_cheques') || 'null');
		if (saved && saved.rows) { state.rows = saved.rows; state.total = saved.total || 0; }
	} catch (e) { state.rows = null; }
	function persist() { try { sessionStorage.setItem('kp_cheques', JSON.stringify({ rows: state.rows, total: state.total })); } catch (e) {} }

	var FIELDS = [
		['sayad_id', 'شناسهٔ صیادی (۱۶ رقم)', 'numeric', '1234567890123456', 'ltr'],
		['sheba', 'شمارهٔ شبا', 'text', 'IR000000000000000000000000', 'ltr'],
		['holder', 'نام صاحب حساب', 'text', '', 'rtl'],
		['holder_nid', 'کد ملی / شناسهٔ ملی صاحب حساب', 'numeric', '', 'ltr'],
		['amount', 'مبلغ چک', 'numeric', '', 'ltr'],
		['due', 'تاریخ سررسید', 'text', '۱۴۰۵/۰۸/۲۵', 'ltr'],
		['bank', 'بانک', 'text', 'از روی شبا پر می‌شود', 'rtl'],
		['serial', 'سری و سریال (اختیاری)', 'text', '', 'ltr']
	];

	function check(key, v, cfg) {
		switch (key) {
			case 'sayad_id': return digits(v).length === 16 ? '' : 'باید ۱۶ رقم باشد';
			case 'sheba': return validSheba(v) ? '' : 'شبا با IR و ۲۴ رقم';
			case 'holder': return String(v).trim().length >= 3 ? '' : 'نام را بنویسید';
			case 'holder_nid': return validNid(v) ? '' : 'کد ملی درست نیست';
			case 'amount': return +digits(v) > 0 ? '' : 'مبلغ را بنویسید';
			case 'due':
				var t = parseJ(v), today = parseJ(cfg.today);
				if (t === null) { return 'مانند ۱۴۰۵/۰۸/۲۵'; }
				return t < today ? 'تاریخ گذشته است' : '';
			default: return '';
		}
	}

	function bankFrom(sheba, cfg) {
		var s = validSheba(sheba);
		return s && cfg.banks[s.substr(4, 3)] ? cfg.banks[s.substr(4, 3)] : '';
	}

	function render($box) {
		var cfg = $box.data('config');
		if (typeof cfg === 'string') { cfg = JSON.parse(cfg); }
		$box.data('cfg', cfg);
		var fresh = { sayad_id: '', sheba: '', holder: '', holder_nid: '', amount: String(Math.round(cfg.total)), due: cfg.due, bank: '', serial: '' };
		if (!state.rows || !state.rows.length) {
			state.rows = cfg.draft && cfg.draft.length ? cfg.draft : [fresh];
		}
		// Order total changed (discount, cart edit): one cheque follows it; several are re-split by the colleague.
		if (state.total && state.total !== cfg.total) {
			if (state.rows.length === 1) { state.rows[0].amount = String(Math.round(cfg.total)); }
		}
		state.total = cfg.total;

		var $rows = $box.find('.kp-cheques__rows').empty();
		state.rows.forEach(function (r, i) {
			var $r = $('<fieldset class="kp-cheque-row"/>').attr('data-i', i);
			$r.append('<legend>چک ' + fa(i + 1) + (state.rows.length > 1 ? ' <button type="button" class="kp-cheque-row__del" aria-label="حذف این چک">✕</button>' : '') + '</legend>');
			var $g = $('<div class="kp-cheque-row__grid"/>');
			FIELDS.forEach(function (f) {
				var id = 'kp_c_' + i + '_' + f[0];
				var val = r[f[0]] || '';
				if (f[0] === 'amount' && val) { val = money(digits(val)); }
				var $p = $('<p class="kp-f kp-f--' + f[0] + '"/>');
				$p.append($('<label/>').attr('for', id).text(f[1]));
				var $in = $('<input type="text" class="input-text"/>').attr({
					id: id, name: 'kp_cheques[' + i + '][' + f[0] + ']', inputmode: f[2], placeholder: f[3], dir: f[4], autocomplete: 'off'
				}).val(val).attr('data-key', f[0]);
				$p.append($in).append('<small class="kp-f__msg"></small>');
				if (f[0] === 'due') {
					$p.append($('<button type="button" class="kp-link kp-due-max"/>').text('سررسید مجاز (' + fa(cfg.due) + ')'));
				}
				$g.append($p);
			});
			$r.append($g);
			$rows.append($r);
		});
		$box.find('.kp-cheques__add').toggle(state.rows.length < cfg.max);
		$box.find('.kp-cheque-row input').each(function () { mark($(this), cfg, true); });
		summary($box);
		persist();
	}

	function mark($in, cfg, quiet) {
		var key = $in.data('key'), msg = check(key, $in.val(), cfg);
		var $p = $in.closest('.kp-f');
		if (quiet && !$in.val()) { $p.removeClass('is-ok is-bad').find('.kp-f__msg').text(''); return; }
		$p.toggleClass('is-ok', !msg && !!$in.val()).toggleClass('is-bad', !!msg).find('.kp-f__msg').text(msg);
	}

	function summary($box) {
		var cfg = $box.data('cfg'), sum = 0, w = 0, today = parseJ(cfg.today), allowed = (parseJ(cfg.due) - today) / DAY;
		state.rows.forEach(function (r) {
			var a = +digits(r.amount), t = parseJ(r.due);
			sum += a;
			if (t !== null) { w += a * (t - today) / DAY; }
		});
		var diff = Math.round(cfg.total) - sum, html = '';
		if (diff === 0) { html += '<span class="kp-ok">✓ جمع چک‌ها برابر مبلغ سپارش است.</span>'; }
		else if (diff > 0) { html += '<span class="kp-bad">' + money(diff) + ' ' + cfg.symbol + ' مانده تا مبلغ سپارش</span>'; }
		else { html += '<span class="kp-bad">' + money(-diff) + ' ' + cfg.symbol + ' بیشتر از مبلغ سپارش</span>'; }
		if (sum > 0) {
			var avg = Math.round(w / sum);
			html += avg > allowed + 0.5
				? '<span class="kp-bad">رأس چک‌ها ' + fa(avg) + ' روز است؛ بیشینه ' + fa(Math.round(allowed)) + ' روز.</span>'
				: '<span class="kp-ok">رأس چک‌ها: ' + fa(avg) + ' روز (مجاز تا ' + fa(Math.round(allowed)) + ' روز)</span>';
		}
		if (state.rows.length > 1) { html += '<button type="button" class="kp-link kp-split">تقسیم مساوی مبلغ</button>'; }
		$box.find('.kp-cheques__sum').html(html);
	}

	function init() {
		$('.kp-cheques').each(function () { render($(this)); });
	}

	$(document.body).on('updated_checkout', init);
	$(init);

	$(document.body).on('input change', '.kp-cheque-row input', function () {
		var $in = $(this), $box = $in.closest('.kp-cheques'), cfg = $box.data('cfg');
		var i = +$in.closest('.kp-cheque-row').data('i'), key = $in.data('key'), v = $in.val();
		if (key === 'sayad_id' || key === 'holder_nid') { v = digits(v); $in.val(v); }
		if (key === 'amount') { v = digits(v); }
		if (key === 'sheba') {
			var b = bankFrom(v, cfg);
			if (b) { state.rows[i].bank = b; $in.closest('.kp-cheque-row').find('[data-key="bank"]').val(b); }
		}
		state.rows[i][key] = key === 'due' ? en(v) : v;
		if (key === 'due' && en(v) !== v) { $in.val(en(v)); }
		mark($in, cfg, false);
		summary($box);
		persist();
	});

	$(document.body).on('click', '.kp-cheques__add', function () {
		var $box = $(this).closest('.kp-cheques'), cfg = $box.data('cfg'), sum = 0;
		state.rows.forEach(function (r) { sum += +digits(r.amount); });
		var last = state.rows[state.rows.length - 1] || {};
		state.rows.push({ sayad_id: '', sheba: last.sheba || '', holder: last.holder || '', holder_nid: last.holder_nid || '', bank: last.bank || '', amount: String(Math.max(0, Math.round(cfg.total) - sum)), due: cfg.due, serial: '' });
		render($box);
		$box.find('.kp-cheque-row').last().find('input').first().trigger('focus');
	});

	$(document.body).on('click', '.kp-cheque-row__del', function () {
		var $box = $(this).closest('.kp-cheques');
		state.rows.splice(+$(this).closest('.kp-cheque-row').data('i'), 1);
		render($box);
	});

	$(document.body).on('click', '.kp-split', function () {
		var $box = $(this).closest('.kp-cheques'), cfg = $box.data('cfg'), n = state.rows.length;
		var total = Math.round(cfg.total), part = Math.floor(total / n);
		state.rows.forEach(function (r, i) { r.amount = String(i === n - 1 ? total - part * (n - 1) : part); });
		render($box);
	});

	$(document.body).on('click', '.kp-due-max', function () {
		var $box = $(this).closest('.kp-cheques');
		$(this).siblings('input').val($box.data('cfg').due).trigger('change');
	});

	$(document.body).on('click', '.kp-copy__btn', function () {
		var $b = $(this), t = $b.data('copy');
		var done = function () { $b.text('کپی شد ✓'); setTimeout(function () { $b.text('کپی'); }, 1500); };
		if (navigator.clipboard) { navigator.clipboard.writeText(String(t)).then(done); } else { done(); }
	});

	// Thousands separators only once the colleague leaves the field (no caret jumps while typing).
	$(document.body).on('blur', '.kp-f--amount input', function () {
		var d = digits(this.value);
		this.value = d ? money(d) : '';
	});

	// Order placed: forget the draft.
	$('form.checkout').on('checkout_place_order_success', function () { try { sessionStorage.removeItem('kp_cheques'); } catch (e) {} });
})(jQuery);
