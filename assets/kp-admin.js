/* Wholesale price in WooCommerce quick edit. */
jQuery(function ($) {
	if (typeof inlineEditPost === 'undefined') { return; }
	var original = inlineEditPost.edit;

	inlineEditPost.edit = function (id) {
		original.apply(this, arguments);

		var postId = 0;
		if (typeof id === 'object') { postId = parseInt(this.getId(id), 10); }
		if (!postId) { return; }

		var $data = $('#kp_wholesale_' + postId);
		var $row  = $('#edit-' + postId);
		var $wrap = $row.find('.kp-quick-edit');
		var type  = $data.data('type');

		$row.find('input.kp_wholesale_price').val($data.attr('data-value') || '');
		// Variable and grouped products carry their prices on the variations / children.
		$wrap.toggle(type !== 'variable' && type !== 'grouped');

		var $s = $('#kp_settle_' + postId);
		$row.find('input.kp_settlement_days').val($s.attr('data-days') || '');
		$row.find('.kp-quick-settle').toggle($s.data('type') !== 'grouped');
	};
});

/* Bulk edit: show the price box only when "change to" is chosen. */
jQuery(function ($) {
	$(document).on('change', '.kp-bulk-mode', function () {
		var $input = $(this).closest('.kp-bulk-edit').find('.kp-bulk-input');
		$input.toggle($(this).val() === 'set');
		if ($(this).val() !== 'set') { $input.find('input').val(''); }
	});
});
