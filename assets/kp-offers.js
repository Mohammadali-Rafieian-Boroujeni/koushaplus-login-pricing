/* Gifts: item choice on the cart / checkout, and the live gift count on the product page. */
jQuery(function ($) {
	var FA = '۰۱۲۳۴۵۶۷۸۹';
	function fa(n) { return String(n).replace(/\d/g, function (d) { return FA[d]; }); }

	// Under a cart item: "تغییر هدیه" opens that product's own chooser.
	$(document.body).on('click', '.kp-line-gift__toggle', function () {
		var $b = $(this), $panel = $b.closest('.kp-line-gift').find('.kp-alloc').first(), open = $panel.prop('hidden');
		$panel.prop('hidden', !open);
		$b.attr('aria-expanded', open ? 'true' : 'false').text(open ? 'بستن' : 'تغییر هدیه');
		if (open) { allocSum($panel); $panel.find('input').first().trigger('focus'); }
	});

	// "Choose your gifts": split N gift units over eligible items.
	function refresh() {
		if ($('form.woocommerce-checkout').length) { $(document.body).trigger('update_checkout'); } else { window.location.reload(); }
	}
	function money(v) { return fa(Math.round(v).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '٬')) + ' ' + (KPOffer.symbol || ''); }
	function qty(el) { return Math.max(0, parseInt(String(el.value).replace(/[۰-۹]/g, function (d) { return FA.indexOf(d); }), 10) || 0); }
	function allocSum($box) {
		var n = +$box.data('n'), budget = +$box.data('budget'), sum = 0, value = 0;
		$box.find('input[data-id]').each(function () { var q = qty(this); sum += q; value += q * (+$(this).data('price')); });
		var left = n - sum, over = value - budget, msg = [];
		msg.push(left === 0 ? '<span class="kp-ok">✓ ' + fa(n) + ' از ' + fa(n) + ' هدیه چیده شد</span>'
			: (left > 0 ? '<span class="kp-bad">' + fa(left) + ' هدیهٔ دیگر را برگزینید</span>' : '<span class="kp-bad">' + fa(-left) + ' عدد بیشتر از سهم شما (' + fa(n) + ')</span>'));
		msg.push(over > 0.01
			? '<span class="kp-bad">ارزش هدیه‌ها ' + money(value) + ' است و ' + money(over) + ' از سقف ' + money(budget) + ' بیشتر است؛ کالای ارزان‌تری بردارید.</span>'
			: '<span class="kp-muted">ارزش هدیه‌ها: ' + money(value) + ' از سقف ' + money(budget) + '</span>');
		$box.find('.kp-alloc__sum').html(msg.join('<br>'));
		$box.find('.kp-alloc__save').prop('disabled', left !== 0 || over > 0.01);
	}
	$('.kp-alloc').each(function () { allocSum($(this)); });
	$(document.body).on('input change', '.kp-alloc input[data-id]', function () { allocSum($(this).closest('.kp-alloc')); });
	$(document.body).on('click', '.kp-alloc__minus', function () {
		var $in = $(this).siblings('input');
		$in.val(Math.max(0, qty($in[0]) - 1));
		allocSum($(this).closest('.kp-alloc'));
	});
	// "+" never locks: when every gift is already placed, take one from another item
	// (the one holding the most; on a tie the dearest, which frees the most value).
	$(document.body).on('click', '.kp-alloc__plus', function () {
		var $box = $(this).closest('.kp-alloc'), $in = $(this).siblings('input'), n = +$box.data('n'), sum = 0;
		$box.find('input[data-id]').each(function () { sum += qty(this); });
		if (sum >= n) {
			var donor = null;
			$box.find('input[data-id]').not($in).each(function () {
				var q = qty(this);
				if (q > 0 && (!donor || q > qty(donor) || (q === qty(donor) && +$(this).data('price') > +$(donor).data('price')))) { donor = this; }
			});
			if (!donor) { return; }
			donor.value = qty(donor) - 1;
		}
		$in.val(qty($in[0]) + 1);
		allocSum($box);
	});
	$(document.body).on('click', '.kp-alloc__clear', function () {
		var $box = $(this).closest('.kp-alloc');
		$box.find('input[data-id]').val(0);
		allocSum($box);
	});
	$(document.body).on('click', '.kp-alloc__save', function () {
		var $box = $(this).closest('.kp-alloc'), alloc = {};
		$box.find('input[data-id]').each(function () { var q = parseInt(this.value, 10) || 0; if (q > 0) { alloc[$(this).data('id')] = q; } });
		$(this).prop('disabled', true).text('در حال ثبت…');
		$.post(KPOffer.ajax, { action: 'kp_gift_alloc', nonce: KPOffer.nonce, rule: $box.data('rule'), alloc: JSON.stringify(alloc) }).always(refresh);
	});
	$(document.body).on('click', '.kp-alloc__reset', function () {
		$.post(KPOffer.ajax, { action: 'kp_gift_alloc', nonce: KPOffer.nonce, rule: $(this).closest('.kp-alloc').data('rule'), reset: 1 }).always(refresh);
	});
	// Checkout re-renders the box: recount after each refresh.
	$(document.body).on('updated_checkout updated_wc_div updated_cart_totals', function () { $('.kp-alloc').each(function () { allocSum($(this)); }); });

	// Same rules as KP_Offers::free_for().
	function freeFor(q, tiers, repeat) {
		if (q <= 0 || !tiers.length) { return 0; }
		function best(x) { var f = 0; tiers.forEach(function (t) { if (x >= t[0]) { f = t[1]; } }); return f; }
		if (!repeat) { return best(q); }
		var top = tiers[tiers.length - 1];
		return Math.floor(q / top[0]) * top[1] + best(q % top[0]);
	}

	var $live = $('.kp-gift-live');
	if (!$live.length) { return; }
	var tiers = $live.data('tiers') || [], repeat = +$live.data('repeat') === 1, inCart = +$live.data('incart') || 0;

	function update() {
		var add = parseInt($('form.cart input.qty').first().val(), 10) || 1;
		var total = inCart + add, gifts = freeFor(total, tiers, repeat), now = freeFor(inCart, tiers, repeat);
		var txt = 'با افزودن ' + fa(add) + ' عدد' + (inCart ? ' (در مجموع ' + fa(total) + ' عدد)' : '') + ': ';
		txt += gifts > 0 ? '<b>' + fa(gifts) + ' هدیه</b>' + (now ? ' (' + fa(gifts - now) + ' هدیهٔ تازه)' : '') : 'هنوز هدیه ندارد';
		// Next step up.
		for (var k = 1; k <= tiers[tiers.length - 1][0]; k++) {
			if (freeFor(total + k, tiers, repeat) > gifts) {
				txt += ' — ' + fa(k) + ' عدد بیشتر = ' + fa(freeFor(total + k, tiers, repeat)) + ' هدیه';
				break;
			}
		}
		$live.html(txt);
	}
	$(document.body).on('input change', 'form.cart input.qty', update);
	$(document.body).on('click', 'form.cart .plus, form.cart .minus', function () { setTimeout(update, 0); });
	update();
});
