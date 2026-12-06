/* Re-render the checkout when the colleague switches between cash and cheque. */
jQuery(function ($) {
	$(document.body).on('change', 'input[name="kp_settlement_mode"]', function () {
		$(document.body).trigger('update_checkout');
	});
});
