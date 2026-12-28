<?php
defined( 'ABSPATH' ) || exit;

/**
 * فاکتور سپارش — a detailed, printable and downloadable invoice for every WooCommerce order.
 *
 *  - Customer: «فاکتور» button in My Account → Orders and on the order page (own orders only).
 *  - Manager: box on the order screen (manager copy + customer copy), printer icon in the
 *    orders list, and two bulk actions: print/download several invoices at once and an Excel
 *    (CSV) export with one row per order line.
 *  - Contents: seller and buyer, buyer type (همکار / بازاریاب / مشتری), each line with consumer
 *    price, sold price, colleague discount %, coupon discount, gift lines, settlement type and
 *    discount %, cheques, wallet, shipping, tax, refunds, the customer's savings, and the
 *    marketer (name, code, commission % and amount, status).
 *  - The consumer price of each line is frozen at checkout (_kp_retail_unit) so later price
 *    changes do not rewrite old invoices; older orders fall back to the product's current price.
 *  - Commission % / amount always show on the manager copy; on the customer copy only if the
 *    setting «invoice_commission» is on.
 * Pure helpers (pct_off, line_figures, discount_total) are unit-tested.
 */
class KP_Invoice {

	const QV       = 'kp_invoice';
	const RETAIL   = '_kp_retail_unit';   // order item meta: consumer unit price at checkout
	const BUYER    = '_kp_buyer_type';    // order meta: colleague | marketer | supervisor | customer
	const BULK     = 'kp_invoice_print';
	const BULK_CSV = 'kp_orders_csv';

	/* ---------- pure helpers (unit-tested) ---------- */

	/** Discount of $paid against $retail in percent, 2 decimals; 0 when there is none. */
	public static function pct_off( $retail, $paid ) {
		$retail = (float) $retail;
		$paid   = (float) $paid;
		if ( $retail <= 0 || $paid >= $retail ) {
			return 0.0;
		}
		return round( ( $retail - $paid ) / $retail * 100, 2 );
	}

	/**
	 * Figures for one order line.
	 * $retail_unit: consumer unit price; $subtotal: line before coupons; $total: line after coupons.
	 */
	public static function line_figures( $retail_unit, $qty, $subtotal, $total ) {
		$qty         = max( 0, (float) $qty );
		$subtotal    = (float) $subtotal;
		$total       = (float) $total;
		$unit_paid   = $qty > 0 ? $subtotal / $qty : 0.0;
		$retail_unit = (float) $retail_unit > 0 ? (float) $retail_unit : $unit_paid;
		$retail_sum  = $retail_unit * $qty;
		$coupon      = max( 0.0, $subtotal - $total );
		return array(
			'retail_unit'  => $retail_unit,
			'retail_sum'   => $retail_sum,
			'unit_paid'    => $unit_paid,
			'colleague'    => max( 0.0, $retail_sum - $subtotal ),
			'colleague_pct' => self::pct_off( $retail_unit, $unit_paid ),
			'coupon'       => $coupon,
			'coupon_pct'   => self::pct_off( $subtotal, $total ),
			'total'        => $total,
			'total_pct'    => self::pct_off( $retail_sum, $total ),
		);
	}

	/** All discounts together against the consumer price. */
	public static function discount_total( $retail_sum, $colleague, $coupon, $settlement ) {
		$sum = (float) $colleague + (float) $coupon + (float) $settlement;
		return array( 'amount' => $sum, 'pct' => (float) $retail_sum > 0 ? round( $sum / (float) $retail_sum * 100, 2 ) : 0.0 );
	}

	/* ---------- hooks ---------- */

	public static function init() {
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'snapshot_item' ), 20, 3 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'snapshot_order' ), 20 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( __CLASS__, 'snapshot_order' ), 20 );
		add_action( 'template_redirect', array( __CLASS__, 'serve' ), 1 );

		// customer
		add_filter( 'woocommerce_my_account_my_orders_actions', array( __CLASS__, 'account_action' ), 20, 2 );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'order_view_button' ), 5 );

		// manager
		add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'admin_box' ), 40 );
		add_filter( 'woocommerce_admin_order_actions', array( __CLASS__, 'list_action' ), 20, 2 );
		add_action( 'admin_head', array( __CLASS__, 'list_icon_css' ) );
		foreach ( array( 'edit-shop_order', 'woocommerce_page_wc-orders' ) as $screen ) {
			add_filter( 'bulk_actions-' . $screen, array( __CLASS__, 'bulk_actions' ), 30 );
			add_filter( 'handle_bulk_actions-' . $screen, array( __CLASS__, 'handle_bulk' ), 10, 3 );
		}
	}

	/** Freeze the consumer price of each line (the wholesale price is already the line price). */
	public static function snapshot_item( $item, $key, $values ) {
		if ( ! empty( $values['kp_offer'] ) ) {
			$item->add_meta_data( self::RETAIL, (float) $values['kp_offer_value'], true );
			return;
		}
		$product = isset( $values['data'] ) ? $values['data'] : null;
		if ( $product instanceof WC_Product ) {
			$retail = (float) $product->get_price( 'edit' ); // unfiltered = what a normal customer pays
			if ( $retail > 0 ) {
				$item->add_meta_data( self::RETAIL, $retail, true );
			}
		}
	}

	public static function snapshot_order( $order ) {
		if ( $order instanceof WC_Order && ! $order->get_meta( self::BUYER ) ) {
			$order->update_meta_data( self::BUYER, self::buyer_type_of( $order->get_customer_id() ) );
		}
	}

	public static function buyer_type_of( $uid ) {
		$u = $uid ? get_userdata( $uid ) : null;
		if ( ! $u ) {
			return 'guest';
		}
		$roles = (array) $u->roles;
		if ( in_array( KP_Spm_Invoices::ROLE, $roles, true ) ) {
			return 'supervisor';
		}
		if ( in_array( KP_Marketer::ROLE, $roles, true ) ) {
			return 'marketer';
		}
		return in_array( KP_ROLE, $roles, true ) ? 'colleague' : 'customer';
	}

	public static function buyer_label( $type ) {
		$l = array( 'colleague' => 'همکار (فروشگاه)', 'marketer' => 'بازاریاب', 'supervisor' => 'سرپرست فروش', 'customer' => 'مشتری', 'guest' => 'مهمان' );
		return isset( $l[ $type ] ) ? $l[ $type ] : '—';
	}

	/* ---------- access ---------- */

	public static function url( $order, $args = array() ) {
		$id = $order instanceof WC_Order ? $order->get_id() : (int) $order;
		return add_query_arg( array_merge( array( self::QV => $id, '_wpnonce' => wp_create_nonce( 'kp_invoice_' . $id ) ), $args ), home_url( '/' ) );
	}

	public static function is_manager() {
		return current_user_can( 'edit_shop_orders' ) || current_user_can( 'manage_woocommerce' );
	}

	public static function can_view( $order ) {
		if ( ! $order instanceof WC_Order || ! is_user_logged_in() ) {
			return false;
		}
		return self::is_manager() || ( (int) $order->get_customer_id() === get_current_user_id() );
	}

	public static function available( $order ) {
		return $order instanceof WC_Order && ! KP_Wallet::is_topup( $order ) && 'checkout-draft' !== $order->get_status();
	}

	public static function serve() {
		if ( empty( $_GET[ self::QV ] ) ) { // phpcs:ignore
			return;
		}
		$id    = absint( $_GET[ self::QV ] ); // phpcs:ignore
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : ''; // phpcs:ignore
		if ( ! is_user_logged_in() ) {
			auth_redirect();
		}
		$order = wc_get_order( $id );
		if ( ! wp_verify_nonce( $nonce, 'kp_invoice_' . $id ) || ! self::can_view( $order ) || ! self::available( $order ) ) {
			wp_die( 'این فاکتور در دسترس نیست.', 'فاکتور', array( 'response' => 403 ) );
		}
		$manager = self::is_manager() && ( empty( $_GET['copy'] ) || 'customer' !== $_GET['copy'] ); // phpcs:ignore
		self::output( array( $order ), $manager, ! empty( $_GET['dl'] ) ); // phpcs:ignore
	}

	/* ---------- buttons ---------- */

	public static function account_action( $actions, $order ) {
		if ( self::available( $order ) ) {
			$actions['kp-invoice'] = array( 'url' => self::url( $order ), 'name' => 'فاکتور' );
		}
		return $actions;
	}

	public static function order_view_button( $order ) {
		if ( ! self::available( $order ) || ! self::can_view( $order ) || is_admin() ) {
			return;
		}
		echo '<p class="kp-invoice-links"><a class="button" target="_blank" rel="noopener" href="' . esc_url( self::url( $order ) ) . '">مشاهده و چاپ فاکتور</a> <a class="button" href="' . esc_url( self::url( $order, array( 'dl' => 1 ) ) ) . '">دانلود فاکتور</a></p>';
	}

	public static function admin_box( $order ) {
		if ( ! self::available( $order ) ) {
			return;
		}
		$type = (string) $order->get_meta( self::BUYER );
		echo '<div class="form-field form-field-wide"><h3>فاکتور</h3><p>نوع خریدار: <b>' . esc_html( self::buyer_label( '' !== $type ? $type : self::buyer_type_of( $order->get_customer_id() ) ) ) . '</b></p><p>'
			. '<a class="button" target="_blank" rel="noopener" href="' . esc_url( self::url( $order ) ) . '">فاکتور کامل (نسخهٔ مدیر)</a> '
			. '<a class="button" target="_blank" rel="noopener" href="' . esc_url( self::url( $order, array( 'copy' => 'customer' ) ) ) . '">نسخهٔ مشتری</a> '
			. '<a class="button" href="' . esc_url( self::url( $order, array( 'dl' => 1 ) ) ) . '">دانلود</a></p></div>';
	}

	public static function list_action( $actions, $order ) {
		if ( self::available( $order ) ) {
			$actions['kp_invoice'] = array( 'url' => self::url( $order ), 'name' => 'فاکتور', 'action' => 'kp_invoice' );
		}
		return $actions;
	}

	public static function list_icon_css() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && in_array( $screen->id, array( 'edit-shop_order', 'woocommerce_page_wc-orders' ), true ) ) {
			echo '<style>.wc-action-button-kp_invoice::after{font-family:dashicons!important;content:"\f193"!important}</style>';
		}
	}

	public static function bulk_actions( $actions ) {
		$actions[ self::BULK ]     = 'چاپ / دانلود فاکتورها';
		$actions[ self::BULK_CSV ] = 'خروجی اکسل جزئیات سپارش‌ها';
		return $actions;
	}

	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( ! in_array( $action, array( self::BULK, self::BULK_CSV ), true ) ) {
			return $redirect;
		}
		if ( ! self::is_manager() ) {
			wp_die( 'دسترسی ندارید.' );
		}
		$orders = array_values( array_filter( array_map( 'wc_get_order', array_map( 'absint', (array) $ids ) ), array( __CLASS__, 'available' ) ) );
		if ( ! $orders ) {
			return $redirect;
		}
		if ( self::BULK_CSV === $action ) {
			self::csv( $orders );
		}
		self::output( $orders, true, false );
		return $redirect; // not reached
	}

	/* ---------- data ---------- */

	private static function plain( $amount ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' );
	}

	private static function pct( $n ) {
		return KP_Jalali::fa( rtrim( rtrim( number_format( (float) $n, 2, '.', '' ), '0' ), '.' ) ) . '٪';
	}

	/** Consumer unit price of a line: frozen at checkout, else the product's current price. */
	private static function retail_unit( $item ) {
		$v = (float) $item->get_meta( self::RETAIL );
		if ( $v > 0 ) {
			return $v;
		}
		$p = $item->get_product();
		return $p ? (float) $p->get_price( 'edit' ) : 0.0;
	}

	/** Everything shown on the invoice and in the CSV, gathered once. */
	public static function data( WC_Order $order ) {
		$items = array();
		$sum   = array( 'retail' => 0.0, 'subtotal' => 0.0, 'colleague' => 0.0, 'coupon' => 0.0, 'total' => 0.0, 'qty' => 0 );
		foreach ( $order->get_items() as $item ) {
			$gift = (bool) $item->get_meta( '_kp_offer' );
			$qty  = (int) $item->get_quantity();
			$f    = self::line_figures( self::retail_unit( $item ), $qty, $item->get_subtotal(), $item->get_total() );
			$p    = $item->get_product();
			$items[] = array_merge( $f, array(
				'name' => $item->get_name(),
				'sku'  => $p ? $p->get_sku() : '',
				'qty'  => $qty,
				'gift' => $gift,
				'tax'  => (float) $item->get_total_tax(),
			) );
			$sum['retail']    += $f['retail_sum'];
			$sum['subtotal']  += (float) $item->get_subtotal();
			$sum['colleague'] += $f['colleague'];
			$sum['coupon']    += $f['coupon'];
			$sum['total']     += $f['total'];
			$sum['qty']       += $qty;
		}

		$fees       = array();
		$settlement = 0.0;
		foreach ( $order->get_fees() as $fee ) {
			$amount = (float) $fee->get_total();
			$kind   = $fee->get_meta( '_kp_wallet' ) ? 'wallet' : ( false !== strpos( $fee->get_name(), 'تخفیف تسویه' ) ? 'settlement' : 'other' );
			if ( 'settlement' === $kind ) {
				$settlement += -$amount;
			}
			$fees[] = array( 'name' => $fee->get_name(), 'amount' => $amount, 'kind' => $kind );
		}

		$mode = (string) $order->get_meta( '_kp_settlement_mode' );
		$cid  = (int) $order->get_customer_id();
		$row  = KP_Marketer::row_for_order( $order->get_id() );
		$mid  = $row ? (int) $row->marketer_id : (int) $order->get_meta( '_kp_marketer' );
		$assigned = false;
		if ( ! $mid && $cid ) {
			$mid      = KP_Marketer::marketer_of( $cid );
			$assigned = (bool) $mid;
		}
		$buyer = (string) $order->get_meta( self::BUYER );

		return array(
			'items'      => $items,
			'sum'        => $sum,
			'fees'       => $fees,
			'coupons'    => $order->get_coupon_codes(),
			'discount'   => self::discount_total( $sum['retail'], $sum['colleague'], $sum['coupon'], $settlement ),
			'settlement' => array(
				'mode'   => $mode,
				'label'  => 'cash' === $mode ? 'نقدی' : ( 'cheque' === $mode ? 'با چک' : '' ),
				'pct'    => (float) $order->get_meta( '_kp_settlement_discount_pct' ),
				'amount' => $settlement,
				'days'   => (int) $order->get_meta( '_kp_settlement_avg_days' ),
				'due'    => (string) $order->get_meta( '_kp_cheque_due' ),
			),
			'cheques'    => KP_Cheques::for_order( $order->get_id() ),
			'wallet'     => (float) $order->get_meta( KP_Wallet::USED ),
			'savings'    => (float) $order->get_meta( '_kp_savings' ),
			'buyer_type' => '' !== $buyer ? $buyer : self::buyer_type_of( $cid ),
			'marketer'   => $mid ? array(
				'name'     => KP_Marketer::name_of( $mid ),
				'code'     => KP_Marketer::code_of( $mid ),
				'rate'     => $row ? (float) $row->rate : (float) $order->get_meta( '_kp_mkt_rate' ),
				'base'     => $row ? (float) $row->base : 0.0,
				'amount'   => $row ? (float) $row->amount : 0.0,
				'status'   => $row ? KP_Marketer::status_label( $row->status ) : '',
				'recorded' => (bool) $row,
				'assigned' => $assigned,
			) : null,
			'store'      => $order->get_meta( '_kp_pickup_store' ),
			'loc_note'   => (string) $order->get_meta( '_kp_loc_note' ),
		);
	}

	private static function date_fa( $d ) {
		return $d ? KP_Jalali::format( $d ) . ' — ' . KP_Jalali::fa( $d->date_i18n( 'H:i' ) ) : '';
	}

	/* ---------- HTML ---------- */

	private static function output( array $orders, $manager, $download ) {
		$title = count( $orders ) > 1 ? 'فاکتورهای سپارش' : 'فاکتور سپارش ' . $orders[0]->get_order_number();
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		if ( $download ) {
			header( 'Content-Disposition: attachment; filename="invoice-' . sanitize_file_name( $orders[0]->get_order_number() ) . '.html"' );
		}
		echo '<!DOCTYPE html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . esc_html( $title ) . '</title><style>' . self::css() . '</style></head><body>'; // phpcs:ignore
		if ( ! $download ) {
			echo '<div class="kpi-bar"><button type="button" onclick="window.print()">چاپ / ذخیره به‌صورت PDF</button>';
			if ( 1 === count( $orders ) ) {
				echo ' <a href="' . esc_url( add_query_arg( 'dl', 1 ) ) . '">دانلود فایل فاکتور</a>';
			}
			echo '<small>برای فایل PDF، در پنجرهٔ چاپ مقصد را «Save as PDF» بگذارید.</small></div>';
		}
		foreach ( $orders as $order ) {
			self::render( $order, $manager );
		}
		echo '</body></html>';
		exit;
	}

	private static function css() {
		return '*{box-sizing:border-box}body{font-family:Vazirmatn,Vazir,IRANSans,Tahoma,sans-serif;color:#222;background:#f3f3f3;margin:0;font-size:13px;line-height:1.7}'
			. '.kpi-bar{position:sticky;top:0;background:#263238;color:#fff;padding:10px 16px;display:flex;gap:12px;align-items:center;flex-wrap:wrap;z-index:2}'
			. '.kpi-bar button,.kpi-bar a{background:#2e7d32;color:#fff;border:0;padding:7px 14px;border-radius:4px;font:inherit;cursor:pointer;text-decoration:none}.kpi-bar small{opacity:.8}'
			. '.kpi{background:#fff;max-width:1000px;margin:18px auto;padding:26px 30px;box-shadow:0 1px 4px rgba(0,0,0,.12);page-break-after:always}.kpi:last-child{page-break-after:auto}'
			. '.kpi-head{display:flex;justify-content:space-between;align-items:flex-start;border-bottom:3px solid #2e7d32;padding-bottom:12px;margin-bottom:14px;gap:20px}'
			. '.kpi-head h1{margin:0;font-size:20px}.kpi-head img{max-height:60px;max-width:180px}.kpi-meta{text-align:left;direction:rtl}.kpi-meta div{white-space:nowrap}'
			. '.kpi-copy{display:inline-block;background:#fff3e0;color:#e65100;border:1px solid #ffb74d;border-radius:3px;padding:0 8px;font-size:12px}'
			. '.kpi-parties{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:14px}.kpi-box{border:1px solid #ddd;border-radius:4px;padding:8px 12px}.kpi-box h3{margin:0 0 4px;font-size:14px;color:#2e7d32}'
			. 'table{width:100%;border-collapse:collapse;margin-bottom:14px}th,td{border:1px solid #ccc;padding:5px 7px;text-align:center;vertical-align:middle}th{background:#eef5ee;font-weight:600}td.n{direction:ltr;unicode-bidi:plaintext;white-space:nowrap}td.t{text-align:right}'
			. 'tr.gift td{background:#fffde7}tfoot td{font-weight:600;background:#fafafa}.kpi-sum{width:60%;margin-right:auto}.kpi-sum th{text-align:right;width:55%}.kpi-sum tr.grand td,.kpi-sum tr.grand th{background:#2e7d32;color:#fff;font-size:15px}'
			. '.kpi-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}.kpi-grid table th{text-align:right;width:45%}.kpi-mkt th{background:#e3f2fd}'
			. '.kpi-sign{display:grid;grid-template-columns:1fr 1fr;gap:30px;margin-top:26px}.kpi-sign div{border-top:1px dashed #999;padding-top:6px;text-align:center;height:70px}.kpi-note{color:#555;font-size:12px;margin-top:8px}'
			. '@media print{body{background:#fff}.kpi-bar{display:none}.kpi{box-shadow:none;margin:0;max-width:none;padding:10px}th{background:#eee!important;-webkit-print-color-adjust:exact;print-color-adjust:exact}.kpi-sum tr.grand td,.kpi-sum tr.grand th{-webkit-print-color-adjust:exact;print-color-adjust:exact}}'
			. '@page{size:A4;margin:12mm}@media(max-width:700px){.kpi{padding:14px}.kpi-parties,.kpi-grid{grid-template-columns:1fr}.kpi-sum{width:100%}.kpi-items{display:block;overflow-x:auto}}';
	}

	private static function seller() {
		$name = KP_Settings::get( 'company_name' );
		return array(
			'name'    => '' !== $name ? $name : ( KP_Settings::get( 'payee_name' ) ? KP_Settings::get( 'payee_name' ) : get_bloginfo( 'name' ) ),
			'nid'     => KP_Settings::get( 'payee_nid' ),
			'reg'     => KP_Settings::get( 'company_reg' ),
			'address' => KP_Settings::get( 'company_address' ),
			'phone'   => KP_Settings::get( 'company_phone' ),
			'logo'    => KP_Settings::get( 'portal_logo' ),
		);
	}

	private static function m( $amount ) {
		return wp_kses_post( wc_price( $amount ) );
	}

	private static function kv( array $rows ) {
		$h = '';
		foreach ( $rows as $label => $value ) {
			if ( '' !== (string) $value ) {
				$h .= '<tr><th>' . esc_html( $label ) . '</th><td class="t">' . $value . '</td></tr>';
			}
		}
		return $h;
	}

	public static function render( WC_Order $order, $manager ) {
		$d       = self::data( $order );
		$s       = self::seller();
		$show_mk = $manager || KP_Settings::get( 'invoice_commission' );
		$fa      = array( 'KP_Jalali', 'fa' );
		?>
		<div class="kpi">
			<div class="kpi-head">
				<div>
					<?php if ( $s['logo'] ) : ?><img src="<?php echo esc_url( $s['logo'] ); ?>" alt=""><br><?php endif; ?>
					<h1>فاکتور فروش <?php if ( $manager ) : ?><span class="kpi-copy">نسخهٔ مدیر</span><?php endif; ?></h1>
					<div><b><?php echo esc_html( $s['name'] ); ?></b></div>
					<?php if ( $s['nid'] ) : ?><div>شناسهٔ ملی: <?php echo esc_html( $fa( $s['nid'] ) ); ?></div><?php endif; ?>
					<?php if ( $s['reg'] ) : ?><div>شمارهٔ ثبت: <?php echo esc_html( $fa( $s['reg'] ) ); ?></div><?php endif; ?>
					<?php if ( $s['address'] ) : ?><div><?php echo esc_html( $s['address'] ); ?></div><?php endif; ?>
					<?php if ( $s['phone'] ) : ?><div>تلفن: <span dir="ltr"><?php echo esc_html( $fa( $s['phone'] ) ); ?></span></div><?php endif; ?>
				</div>
				<div class="kpi-meta">
					<div>شمارهٔ فاکتور / سپارش: <b><?php echo esc_html( $fa( $order->get_order_number() ) ); ?></b></div>
					<div>تاریخ ثبت: <?php echo esc_html( self::date_fa( $order->get_date_created() ) ); ?></div>
					<?php if ( $order->get_date_paid() ) : ?><div>تاریخ پرداخت: <?php echo esc_html( self::date_fa( $order->get_date_paid() ) ); ?></div><?php endif; ?>
					<?php if ( $order->get_date_completed() ) : ?><div>تاریخ تکمیل: <?php echo esc_html( self::date_fa( $order->get_date_completed() ) ); ?></div><?php endif; ?>
					<div>وضعیت: <?php echo esc_html( wc_get_order_status_name( $order->get_status() ) ); ?></div>
					<div>تاریخ صدور: <?php echo esc_html( KP_Jalali::format( new DateTimeImmutable( 'now', wp_timezone() ) ) ); ?></div>
				</div>
			</div>

			<div class="kpi-parties">
				<div class="kpi-box"><h3>خریدار</h3>
					<?php
					$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
					echo '<div><b>' . esc_html( '' !== $name ? $name : '—' ) . '</b>' . ( $order->get_billing_company() ? ' — ' . esc_html( $order->get_billing_company() ) : '' ) . '</div>';
					echo '<div>نوع خریدار: ' . esc_html( self::buyer_label( $d['buyer_type'] ) ) . '</div>';
					if ( $order->get_billing_phone() ) {
						echo '<div>تلفن: <span dir="ltr">' . esc_html( $fa( $order->get_billing_phone() ) ) . '</span></div>';
					}
					$addr = wp_strip_all_tags( str_replace( '<br/>', '، ', (string) $order->get_formatted_billing_address() ) );
					if ( $addr ) {
						echo '<div>نشانی: ' . esc_html( $addr ) . '</div>';
					}
					if ( $order->get_billing_postcode() ) {
						echo '<div>کد پستی: ' . esc_html( $fa( $order->get_billing_postcode() ) ) . '</div>';
					}
					?>
				</div>
				<div class="kpi-box"><h3>تحویل و پرداخت</h3>
					<?php
					echo '<div>روش پرداخت: ' . esc_html( $order->get_payment_method_title() ? $order->get_payment_method_title() : '—' ) . '</div>';
					if ( $order->get_transaction_id() ) {
						echo '<div>شمارهٔ تراکنش: <span dir="ltr">' . esc_html( $order->get_transaction_id() ) . '</span></div>';
					}
					if ( $order->get_shipping_method() ) {
						echo '<div>روش ارسال: ' . esc_html( $order->get_shipping_method() ) . '</div>';
					}
					if ( is_array( $d['store'] ) && ! empty( $d['store']['name'] ) ) {
						echo '<div>تحویل از فروشگاه: ' . esc_html( $d['store']['name'] . ( ! empty( $d['store']['address'] ) ? ' — ' . $d['store']['address'] : '' ) ) . '</div>';
					}
					$ship = $order->has_shipping_address() ? wp_strip_all_tags( str_replace( '<br/>', '، ', (string) $order->get_formatted_shipping_address() ) ) : '';
					if ( $ship ) {
						echo '<div>نشانی ارسال: ' . esc_html( $ship ) . '</div>';
					}
					if ( '' !== $d['loc_note'] ) {
						echo '<div>نشانه: ' . esc_html( $d['loc_note'] ) . '</div>';
					}
					?>
				</div>
			</div>

			<table class="kpi-items">
				<thead><tr><th>ردیف</th><th>شرح کالا</th><th>کد کالا</th><th>تعداد</th><th>قیمت مصرف‌کننده (واحد)</th><th>قیمت فروش (واحد)</th><th>تخفیف همکار</th><th>تخفیف کوپن</th><th>مبلغ کل ردیف</th><th>جمع تخفیف ردیف</th></tr></thead>
				<tbody>
				<?php foreach ( $d['items'] as $i => $it ) : ?>
					<tr class="<?php echo $it['gift'] ? 'gift' : ''; ?>">
						<td><?php echo esc_html( $fa( $i + 1 ) ); ?></td>
						<td class="t"><?php echo esc_html( $it['name'] ); ?><?php echo $it['gift'] ? ' <b>(هدیه)</b>' : ''; ?></td>
						<td class="n"><?php echo esc_html( $it['sku'] ); ?></td>
						<td><?php echo esc_html( $fa( $it['qty'] ) ); ?></td>
						<td class="n"><?php echo self::m( $it['retail_unit'] ); // phpcs:ignore ?></td>
						<td class="n"><?php echo self::m( $it['unit_paid'] ); // phpcs:ignore ?></td>
						<td><?php echo $it['colleague'] > 0 ? esc_html( self::pct( $it['colleague_pct'] ) ) . '<br>' . self::m( $it['colleague'] ) : '—'; // phpcs:ignore ?></td>
						<td><?php echo $it['coupon'] > 0 ? esc_html( self::pct( $it['coupon_pct'] ) ) . '<br>' . self::m( $it['coupon'] ) : '—'; // phpcs:ignore ?></td>
						<td class="n"><?php echo self::m( $it['total'] ); // phpcs:ignore ?></td>
						<td><?php echo $it['total_pct'] > 0 ? esc_html( self::pct( $it['total_pct'] ) ) : '—'; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
				<tfoot><tr>
					<td colspan="3">جمع</td><td><?php echo esc_html( $fa( $d['sum']['qty'] ) ); ?></td>
					<td class="n"><?php echo self::m( $d['sum']['retail'] ); // phpcs:ignore ?></td><td class="n"><?php echo self::m( $d['sum']['subtotal'] ); // phpcs:ignore ?></td>
					<td><?php echo self::m( $d['sum']['colleague'] ); // phpcs:ignore ?></td><td><?php echo self::m( $d['sum']['coupon'] ); // phpcs:ignore ?></td>
					<td class="n"><?php echo self::m( $d['sum']['total'] ); // phpcs:ignore ?></td><td><?php echo esc_html( self::pct( self::pct_off( $d['sum']['retail'], $d['sum']['total'] ) ) ); ?></td>
				</tr></tfoot>
			</table>

			<table class="kpi-sum"><tbody>
				<?php
				$rows = array( 'جمع به قیمت مصرف‌کننده' => self::m( $d['sum']['retail'] ) );
				if ( $d['sum']['colleague'] > 0 ) {
					$rows['تخفیف قیمت همکار (' . self::pct( self::pct_off( $d['sum']['retail'], $d['sum']['subtotal'] ) ) . ')'] = '− ' . self::m( $d['sum']['colleague'] );
				}
				if ( $d['sum']['coupon'] > 0 ) {
					$rows['تخفیف کوپن' . ( $d['coupons'] ? ' (' . implode( '، ', $d['coupons'] ) . ')' : '' )] = '− ' . self::m( $d['sum']['coupon'] );
				}
				$rows['جمع کالاها'] = self::m( $d['sum']['total'] );
				echo self::kv( $rows ); // phpcs:ignore
				foreach ( $d['fees'] as $f ) {
					$label = $f['name'];
					if ( 'settlement' === $f['kind'] && $d['settlement']['pct'] > 0 && false === strpos( $label, '٪' ) ) {
						$label .= ' (' . self::pct( $d['settlement']['pct'] ) . ')';
					}
					echo '<tr><th>' . esc_html( $label ) . '</th><td class="t">' . ( $f['amount'] < 0 ? '− ' . self::m( -$f['amount'] ) : self::m( $f['amount'] ) ) . '</td></tr>'; // phpcs:ignore
				}
				$rows = array();
				if ( (float) $order->get_shipping_total() > 0 ) {
					$rows['هزینهٔ ارسال'] = self::m( $order->get_shipping_total() );
				}
				if ( (float) $order->get_total_tax() > 0 ) {
					$rows['مالیات و عوارض'] = self::m( $order->get_total_tax() );
				}
				echo self::kv( $rows ); // phpcs:ignore
				echo '<tr class="grand"><th>مبلغ قابل پرداخت</th><td class="t">' . self::m( $order->get_total() ) . '</td></tr>'; // phpcs:ignore
				$rows = array();
				if ( $d['wallet'] > 0 ) {
					$rows['پرداخت‌شده از کیف پول'] = self::m( $d['wallet'] );
				}
				if ( (float) $order->get_total_refunded() > 0 ) {
					$rows['بازپرداخت‌شده'] = '− ' . self::m( $order->get_total_refunded() );
					$rows['مبلغ خالص پس از بازپرداخت'] = self::m( (float) $order->get_total() - (float) $order->get_total_refunded() );
				}
				if ( $d['discount']['amount'] > 0 ) {
					$rows['جمع کل تخفیف‌ها'] = self::m( $d['discount']['amount'] ) . ' (' . esc_html( self::pct( $d['discount']['pct'] ) ) . ' از قیمت مصرف‌کننده)';
				}
				if ( $d['savings'] > 0 ) {
					$rows['صرفه‌جویی شما در این خرید'] = '<b>' . self::m( $d['savings'] ) . '</b>';
				}
				echo self::kv( $rows ); // phpcs:ignore
				?>
			</tbody></table>

			<div class="kpi-grid">
				<?php if ( '' !== $d['settlement']['label'] ) : ?>
				<table><thead><tr><th colspan="2">تسویه</th></tr></thead><tbody>
					<?php
					$st = $d['settlement'];
					echo self::kv( array( // phpcs:ignore
						'نوع تسویه'             => esc_html( $st['label'] ),
						'درصد تخفیف تسویه'      => $st['pct'] > 0 ? esc_html( self::pct( $st['pct'] ) ) : '—',
						'مبلغ تخفیف تسویه'      => $st['amount'] > 0 ? self::m( $st['amount'] ) : '',
						'مدت تسویه (رأس‌گیری)' => $st['days'] ? esc_html( $fa( $st['days'] ) . ' روز' ) : '',
						'سررسید'                => $st['due'] ? esc_html( KP_Jalali::from_ymd( $st['due'] ) ) : '',
					) );
					?>
				</tbody></table>
				<?php endif; ?>

				<?php if ( $d['marketer'] ) : $mk = $d['marketer']; ?>
				<table class="kpi-mkt"><thead><tr><th colspan="2">بازاریاب</th></tr></thead><tbody>
					<?php
					$rows = array(
						'نام بازاریاب' => esc_html( $mk['name'] ),
						'کد بازاریاب'  => '<span dir="ltr">' . esc_html( $mk['code'] ) . '</span>',
					);
					if ( $show_mk && $mk['recorded'] ) {
						$rows['درصد بازاریاب (پورسانت)'] = esc_html( self::pct( $mk['rate'] ) );
						$rows['مبنای پورسانت']           = self::m( $mk['base'] );
						$rows['مبلغ پورسانت']            = self::m( $mk['amount'] );
						if ( $manager ) {
							$rows['وضعیت پورسانت'] = esc_html( $mk['status'] );
						}
					} elseif ( $mk['assigned'] && $manager ) {
						$rows['پورسانت'] = 'برای این سپارش پورسانتی ثبت نشده است.';
					}
					echo self::kv( $rows ); // phpcs:ignore
					?>
				</tbody></table>
				<?php endif; ?>
			</div>

			<?php if ( $d['cheques'] ) : ?>
			<table><thead><tr><th>ردیف</th><th>شناسهٔ صیادی</th><th>بانک</th><th>صاحب حساب</th><th>مبلغ</th><th>سررسید</th><th>وضعیت</th></tr></thead><tbody>
				<?php foreach ( $d['cheques'] as $i => $c ) : ?>
				<tr><td><?php echo esc_html( $fa( $i + 1 ) ); ?></td><td class="n"><?php echo esc_html( $fa( $c->sayad_id ) ); ?></td><td><?php echo esc_html( $c->bank ); ?></td><td><?php echo esc_html( $c->holder ); ?></td><td class="n"><?php echo self::m( $c->amount ); // phpcs:ignore ?></td><td><?php echo esc_html( KP_Jalali::from_ymd( $c->due_date ) ); ?></td><td><?php echo esc_html( KP_Cheques::status_label( $c->status ) ); ?></td></tr>
				<?php endforeach; ?>
			</tbody></table>
			<?php endif; ?>

			<?php if ( $order->get_customer_note() ) : ?><p class="kpi-note"><b>یادداشت خریدار:</b> <?php echo esc_html( $order->get_customer_note() ); ?></p><?php endif; ?>
			<?php if ( KP_Settings::get( 'invoice_note' ) ) : ?><p class="kpi-note"><?php echo esc_html( KP_Settings::get( 'invoice_note' ) ); ?></p><?php endif; ?>
			<p class="kpi-note">قیمت مصرف‌کننده، قیمت هر کالا برای مشتری عادی در زمان ثبت سپارش است؛ درصد تخفیف نسبت به همین قیمت محاسبه شده است.</p>

			<div class="kpi-sign"><div>مهر و امضای فروشنده</div><div>امضای خریدار</div></div>
		</div>
		<?php
	}

	/* ---------- CSV (Excel) ---------- */

	public static function csv_header() {
		return array( 'شمارهٔ سپارش', 'تاریخ (شمسی)', 'وضعیت', 'خریدار', 'تلفن', 'نوع خریدار', 'بازاریاب', 'کد بازاریاب', 'درصد بازاریاب', 'مبلغ پورسانت', 'وضعیت پورسانت', 'نوع تسویه', 'درصد تخفیف تسویه', 'سررسید', 'روش پرداخت', 'ردیف', 'کالا', 'کد کالا', 'تعداد', 'قیمت مصرف‌کننده واحد', 'قیمت فروش واحد', 'درصد تخفیف همکار', 'تخفیف همکار', 'تخفیف کوپن', 'مبلغ ردیف', 'هدیه', 'جمع مصرف‌کننده سپارش', 'تخفیف تسویه', 'کیف پول', 'هزینهٔ ارسال', 'مالیات', 'مبلغ نهایی', 'بازپرداخت', 'جمع کل تخفیف', 'درصد کل تخفیف' );
	}

	private static function csv( array $orders ) {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="kp-orders-' . current_time( 'Ymd-His' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, self::csv_header() );
		foreach ( $orders as $order ) {
			$d     = self::data( $order );
			$mk    = $d['marketer'];
			$st    = $d['settlement'];
			$name  = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
			$head  = array(
				$order->get_order_number(),
				$order->get_date_created() ? KP_Jalali::short( $order->get_date_created()->date_i18n( 'Y-m-d' ) ) : '',
				wc_get_order_status_name( $order->get_status() ),
				'' !== $name ? $name : $order->get_billing_company(),
				$order->get_billing_phone(),
				self::buyer_label( $d['buyer_type'] ),
				$mk ? $mk['name'] : '',
				$mk ? $mk['code'] : '',
				$mk && $mk['recorded'] ? $mk['rate'] : '',
				$mk && $mk['recorded'] ? $mk['amount'] : '',
				$mk && $mk['recorded'] ? $mk['status'] : '',
				$st['label'],
				$st['pct'] > 0 ? $st['pct'] : '',
				$st['due'] ? KP_Jalali::short( $st['due'] ) : '',
				$order->get_payment_method_title(),
			);
			$items = $d['items'] ? $d['items'] : array( null );
			foreach ( $items as $i => $it ) {
				$line = $it ? array( $i + 1, $it['name'], $it['sku'], $it['qty'], $it['retail_unit'], round( $it['unit_paid'], 2 ), $it['colleague_pct'], round( $it['colleague'], 2 ), round( $it['coupon'], 2 ), $it['total'], $it['gift'] ? 'بله' : '' ) : array_fill( 0, 11, '' );
				$tail = 0 === $i ? array( round( $d['sum']['retail'], 2 ), $st['amount'], $d['wallet'], $order->get_shipping_total(), $order->get_total_tax(), $order->get_total(), $order->get_total_refunded(), round( $d['discount']['amount'], 2 ), $d['discount']['pct'] ) : array_fill( 0, 9, '' );
				fputcsv( $out, array_merge( $head, $line, $tail ) );
			}
		}
		fclose( $out ); // phpcs:ignore
		exit;
	}
}
