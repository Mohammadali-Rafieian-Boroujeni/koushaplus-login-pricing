<?php
defined( 'ABSPATH' ) || exit;

/**
 * Colleague settlement: per-product settlement period (days), checkout choice
 * between cash (discount A) and cheque (discount B), and the cheque date from
 * the weighted average ("رأس‌گیری") of amount x days over the cart lines.
 */
class KP_Settlement {

	const META  = '_kp_settlement_days';
	const MODES = array( 'cash', 'cheque' );

	public static function init() {
		// Product admin: edit page.
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'admin_field' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'admin_save' ) );
		add_action( 'woocommerce_variation_options_pricing', array( __CLASS__, 'variation_field' ), 20, 3 );
		add_action( 'woocommerce_save_product_variation', array( __CLASS__, 'variation_save' ), 10, 2 );

		// Product list: quick edit and bulk edit.
		add_action( 'woocommerce_product_quick_edit_end', array( __CLASS__, 'quick_edit_field' ) );
		add_action( 'woocommerce_product_quick_edit_save', array( __CLASS__, 'quick_edit_save' ) );
		add_action( 'manage_product_posts_custom_column', array( __CLASS__, 'quick_edit_data' ), 20, 2 );
		add_action( 'woocommerce_product_bulk_edit_end', array( __CLASS__, 'bulk_edit_field' ) );
		add_action( 'woocommerce_product_bulk_edit_save', array( __CLASS__, 'bulk_edit_save' ) );

		// Checkout.
		add_filter( 'woocommerce_payment_gateways', array( __CLASS__, 'register_gateway' ) );
		add_filter( 'woocommerce_available_payment_gateways', array( __CLASS__, 'filter_gateways' ) );
		add_action( 'woocommerce_cart_calculate_fees', array( __CLASS__, 'add_discount' ) );
		add_action( 'woocommerce_checkout_update_order_review', array( __CLASS__, 'remember_mode' ) );
		add_action( 'woocommerce_review_order_before_payment', array( __CLASS__, 'render_box' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'checkout_assets' ) );

		// Order record and display.
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_order_meta' ), 10, 2 );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'admin_order_box' ) );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'order_view_box' ) );
		add_filter( 'woocommerce_email_order_meta_fields', array( __CLASS__, 'email_fields' ), 10, 3 );
	}

	/* ---------- pure helpers (unit-tested) ---------- */

	/** Weighted average of days; $lines = array( array( amount, days ), ... ). */
	public static function weighted_days( array $lines ) {
		$weight = 0.0;
		$sum    = 0.0;
		foreach ( $lines as $l ) {
			$a       = max( 0.0, (float) $l[0] );
			$d       = max( 0.0, (float) $l[1] );
			$weight += $a;
			$sum    += $a * $d;
		}
		return $weight > 0 ? $sum / $weight : 0.0;
	}

	public static function clean_days( $raw ) {
		$raw = preg_replace( '/\D/', '', KP_Auth::normalize_digits( wc_clean( wp_unslash( $raw ) ) ) );
		return '' === $raw ? '' : (string) min( 3650, (int) $raw );
	}

	/** Settlement days of a product/variation: own value, else parent's, else the default. */
	public static function days_for( $product ) {
		$v = $product->get_meta( self::META, true );
		if ( ( '' === $v || null === $v ) && $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( $parent ) {
				$v = $parent->get_meta( self::META, true );
			}
		}
		if ( '' !== $v && null !== $v && is_numeric( $v ) ) {
			return max( 0, (int) $v );
		}
		return max( 0, (int) KP_Settings::get( 'default_days' ) );
	}

	private static function pct( $v ) {
		return KP_Jalali::fa( rtrim( rtrim( number_format( (float) $v, 2, '.', '' ), '0' ), '.' ) );
	}

	/* ---------- admin: product edit page ---------- */

	public static function admin_field() {
		echo '<div class="options_group">';
		woocommerce_wp_text_input( array(
			'id'                => self::META,
			'label'             => 'مدت تسویه (روز)',
			'type'              => 'number',
			'custom_attributes' => array( 'min' => '0', 'step' => '1' ),
			'desc_tip'          => true,
			'description'       => 'ویژهٔ همکاران. مثلاً ۹۰ = سه ماه. خالی = مدت پیش‌فرض در تنظیمات.',
		) );
		echo '</div>';
	}

	public static function admin_save( $post_id ) {
		if ( ! isset( $_POST[ self::META ] ) ) { // phpcs:ignore
			return;
		}
		self::store( $post_id, self::clean_days( $_POST[ self::META ] ) ); // phpcs:ignore
	}

	public static function variation_field( $loop, $variation_data, $variation ) {
		woocommerce_wp_text_input( array(
			'id'                => 'kp_settlement_days[' . $loop . ']',
			'name'              => 'kp_settlement_days[' . $loop . ']',
			'label'             => 'مدت تسویه (روز)',
			'value'             => get_post_meta( $variation->ID, self::META, true ),
			'type'              => 'number',
			'custom_attributes' => array( 'min' => '0', 'step' => '1' ),
			'description'       => 'خالی = همان مدت محصول.',
			'desc_tip'          => true,
			'wrapper_class'     => 'form-row form-row-full',
		) );
	}

	public static function variation_save( $variation_id, $i ) {
		if ( ! isset( $_POST['kp_settlement_days'][ $i ] ) ) { // phpcs:ignore
			return;
		}
		self::store( $variation_id, self::clean_days( $_POST['kp_settlement_days'][ $i ] ) ); // phpcs:ignore
	}

	private static function store( $id, $value ) {
		if ( '' === $value ) {
			delete_post_meta( $id, self::META );
		} else {
			update_post_meta( $id, self::META, $value );
		}
	}

	/* ---------- admin: product list ---------- */

	public static function quick_edit_field() {
		?>
		<div class="inline-edit-group kp-quick-settle">
			<label class="alignleft">
				<span class="title">مدت تسویه (روز)</span>
				<span class="input-text-wrap"><input type="text" name="_kp_settlement_days" class="text kp_settlement_days" value="" dir="ltr" placeholder="خالی = پیش‌فرض"></span>
			</label>
			<br class="clear">
		</div>
		<?php
	}

	public static function quick_edit_data( $column, $post_id ) {
		if ( 'name' !== $column ) {
			return;
		}
		$product = wc_get_product( $post_id );
		if ( ! $product ) {
			return;
		}
		printf(
			'<div class="hidden" id="kp_settle_%1$d" data-days="%2$s" data-type="%3$s"></div>',
			(int) $post_id,
			esc_attr( get_post_meta( $post_id, self::META, true ) ),
			esc_attr( $product->get_type() )
		);
	}

	public static function quick_edit_save( $product ) {
		if ( ! isset( $_REQUEST['_kp_settlement_days'] ) || $product->is_type( 'grouped' ) ) { // phpcs:ignore
			return;
		}
		self::store( $product->get_id(), self::clean_days( $_REQUEST['_kp_settlement_days'] ) ); // phpcs:ignore
	}

	public static function bulk_edit_field() {
		?>
		<div class="inline-edit-group kp-bulk-edit">
			<label class="alignleft">
				<span class="title">مدت تسویه</span>
				<span class="input-text-wrap">
					<select class="kp-bulk-mode" name="kp_bulk_days_mode">
						<option value="">— بدون تغییر —</option>
						<option value="set">تغییر به (روز):</option>
						<option value="clear">پاک کردن (مدت پیش‌فرض)</option>
					</select>
				</span>
			</label>
			<label class="alignleft kp-bulk-input" style="display:none">
				<input type="text" name="kp_bulk_days" class="text" value="" dir="ltr" placeholder="روز">
			</label>
			<br class="clear">
		</div>
		<?php
	}

	public static function bulk_edit_save( $product ) {
		$mode = isset( $_REQUEST['kp_bulk_days_mode'] ) ? sanitize_key( wp_unslash( $_REQUEST['kp_bulk_days_mode'] ) ) : ''; // phpcs:ignore
		if ( ( 'set' !== $mode && 'clear' !== $mode ) || $product->is_type( 'grouped' ) ) {
			return;
		}
		if ( 'clear' === $mode ) {
			self::store( $product->get_id(), '' );
			return;
		}
		$v = isset( $_REQUEST['kp_bulk_days'] ) ? self::clean_days( $_REQUEST['kp_bulk_days'] ) : ''; // phpcs:ignore
		if ( '' !== $v ) {
			self::store( $product->get_id(), $v );
		}
	}

	/* ---------- checkout state ---------- */

	private static function on_checkout() {
		if ( defined( 'WOOCOMMERCE_CHECKOUT' ) && WOOCOMMERCE_CHECKOUT ) {
			return true;
		}
		return did_action( 'wp' ) && function_exists( 'is_checkout' ) && is_checkout();
	}

	/** '' for anyone who is not a colleague; otherwise 'cash' or 'cheque' (cash by default). */
	public static function mode() {
		if ( ! KP_Pricing::is_colleague() ) {
			return '';
		}
		$m = '';
		if ( isset( $_POST['kp_settlement_mode'] ) ) { // phpcs:ignore
			$m = sanitize_key( wp_unslash( $_POST['kp_settlement_mode'] ) ); // phpcs:ignore
		} elseif ( isset( $_POST['post_data'] ) ) { // phpcs:ignore
			parse_str( wp_unslash( $_POST['post_data'] ), $d ); // phpcs:ignore
			if ( isset( $d['kp_settlement_mode'] ) ) {
				$m = sanitize_key( $d['kp_settlement_mode'] );
			}
		}
		if ( ! in_array( $m, self::MODES, true ) && function_exists( 'WC' ) && WC()->session ) {
			$m = (string) WC()->session->get( 'kp_settlement_mode' );
		}
		return in_array( $m, self::MODES, true ) ? $m : 'cash';
	}

	public static function remember_mode( $post_data ) {
		if ( ! KP_Pricing::is_colleague() || ! WC()->session ) {
			return;
		}
		parse_str( (string) $post_data, $d );
		$m = isset( $d['kp_settlement_mode'] ) ? sanitize_key( $d['kp_settlement_mode'] ) : '';
		if ( in_array( $m, self::MODES, true ) ) {
			WC()->session->set( 'kp_settlement_mode', $m );
		}
	}

	public static function register_gateway( $gateways ) {
		if ( class_exists( 'WC_Payment_Gateway' ) ) {
			require_once KP_PATH . 'includes/class-kp-gateway-cheque.php';
			$gateways[] = 'KP_Gateway_Cheque';
		}
		return $gateways;
	}

	/** Cheque gateway: only for a colleague who chose cheque, and then it is the only one. */
	public static function filter_gateways( $gateways ) {
		if ( ( is_admin() && ! wp_doing_ajax() ) || KP_Wallet::is_topup_payment_page() ) {
			return $gateways; // a wallet top-up is paid online, whatever the colleague's settlement choice
		}
		if ( ! KP_Pricing::is_colleague() ) {
			unset( $gateways['kp_cheque'] );
			return $gateways;
		}
		if ( ! self::on_checkout() ) {
			return $gateways;
		}
		if ( 'cheque' === self::mode() ) {
			return isset( $gateways['kp_cheque'] ) ? array( 'kp_cheque' => $gateways['kp_cheque'] ) : $gateways;
		}
		unset( $gateways['kp_cheque'] );
		return $gateways;
	}

	public static function add_discount( $cart ) {
		if ( ! self::on_checkout() ) {
			return;
		}
		$mode = self::mode();
		if ( '' === $mode ) {
			return;
		}
		$pct  = (float) KP_Settings::get( 'cash' === $mode ? 'cash_discount' : 'cheque_discount' );
		$base = (float) $cart->get_subtotal();
		if ( $pct <= 0 || $base <= 0 ) {
			return;
		}
		$amount = round( $base * $pct / 100, wc_get_price_decimals() );
		$label  = ( 'cash' === $mode ? 'تخفیف تسویه نقدی' : 'تخفیف تسویه با چک' ) . ' (' . self::pct( $pct ) . '٪)';
		$cart->add_fee( $label, -$amount, true );
	}

	/* ---------- cheque date ---------- */

	public static function cart_info() {
		$lines = array();
		$rows  = array();
		if ( WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $item ) {
				if ( empty( $item['data'] ) ) {
					continue;
				}
				$amount  = (float) ( isset( $item['line_total'] ) ? $item['line_total'] : 0 );
				$days    = self::days_for( $item['data'] );
				$lines[] = array( $amount, $days );
				$rows[]  = array( 'name' => $item['data']->get_name(), 'amount' => $amount, 'days' => $days );
			}
		}
		$avg  = self::weighted_days( $lines );
		$days = (int) round( $avg );
		$due  = ( new DateTimeImmutable( 'now', wp_timezone() ) )->modify( '+' . $days . ' days' );
		return array( 'rows' => $rows, 'avg' => $avg, 'days' => $days, 'months' => round( $days / 30, 1 ), 'due' => $due );
	}

	/* ---------- checkout box ---------- */

	public static function checkout_assets() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || ! KP_Pricing::is_colleague() ) {
			return;
		}
		wp_enqueue_style( 'kp-login', KP_URL . 'assets/kp.css', array(), KP_VERSION );
		wp_enqueue_script( 'kp-checkout', KP_URL . 'assets/kp-checkout.js', array( 'jquery' ), KP_VERSION, true );
		wp_enqueue_script( 'kp-cheque', KP_URL . 'assets/kp-cheque.js', array( 'jquery' ), KP_VERSION, true );
	}

	public static function render_box() {
		if ( ! KP_Pricing::is_colleague() || ! WC()->cart ) {
			return;
		}
		$mode = self::mode();
		$base = (float) WC()->cart->get_subtotal();
		$opts = array(
			'cash'   => array( 'تسویه نقدی', (float) KP_Settings::get( 'cash_discount' ), 'پرداخت همین حالا از راه درگاه' ),
			'cheque' => array( 'تسویه با چک', (float) KP_Settings::get( 'cheque_discount' ), 'پرداخت با چک در سررسید' ),
		);

		echo '<div class="kp-settle"><h3>نوع تسویه</h3>';
		foreach ( $opts as $key => $o ) {
			$off = $o[1] > 0
				? ' — ' . self::pct( $o[1] ) . '٪ تخفیف (' . wc_price( round( $base * $o[1] / 100, wc_get_price_decimals() ) ) . ')'
				: '';
			printf(
				'<label class="kp-settle__opt"><input type="radio" name="kp_settlement_mode" value="%1$s" %2$s> <strong>%3$s</strong>%4$s<br><small>%5$s</small></label>',
				esc_attr( $key ),
				checked( $mode, $key, false ),
				esc_html( $o[0] ),
				wp_kses_post( $off ),
				esc_html( $o[2] )
			);
		}

		if ( 'cheque' === $mode ) {
			$info = self::cart_info();
			echo '<div class="kp-settle__info">';
			echo '<p>مدت تسویه (رأس‌گیری بر پایهٔ مبلغ × مدت): <strong>' . esc_html( KP_Jalali::fa( $info['days'] ) ) . ' روز</strong> (حدود ' . esc_html( KP_Jalali::fa( $info['months'] ) ) . ' ماه)</p>';
			echo '<p>تاریخ سررسید چک: <strong>' . esc_html( KP_Jalali::format( $info['due'] ) ) . '</strong></p>';
			echo '<details><summary>جزئیات رأس‌گیری</summary><ul>';
			foreach ( $info['rows'] as $r ) {
				echo '<li>' . esc_html( $r['name'] ) . ' — ' . wp_kses_post( wc_price( $r['amount'] ) ) . ' × ' . esc_html( KP_Jalali::fa( $r['days'] ) ) . ' روز</li>';
			}
			echo '</ul></details></div>';
		}
		echo '</div>';
	}

	/* ---------- order record and display ---------- */

	public static function save_order_meta( $order, $data ) {
		$mode = self::mode();
		if ( '' === $mode ) {
			return;
		}
		$order->update_meta_data( '_kp_settlement_mode', $mode );
		$order->update_meta_data( '_kp_settlement_discount_pct', (float) KP_Settings::get( 'cash' === $mode ? 'cash_discount' : 'cheque_discount' ) );
		$order->update_meta_data( '_kp_savings', self::savings() );
		if ( 'cheque' === $mode ) {
			$info = self::cart_info();
			$order->update_meta_data( '_kp_settlement_avg_days', $info['days'] );
			$order->update_meta_data( '_kp_cheque_due', $info['due']->format( 'Y-m-d' ) );
		}
	}

	/** What the colleague saved on this cart: (retail − wholesale) × qty, plus the settlement discount. */
	public static function savings() {
		if ( ! WC()->cart ) {
			return 0.0;
		}
		$saved = 0.0;
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( empty( $item['data'] ) ) {
				continue;
			}
			if ( ! empty( $item['kp_offer'] ) ) {
				$saved += (float) $item['kp_offer_value'] * (int) $item['quantity']; // free goods
				continue;
			}
			$retail = (float) $item['data']->get_price( 'edit' );
			$w      = KP_Pricing::wholesale( $item['data'] );
			if ( null !== $w && $retail > $w ) {
				$saved += ( $retail - $w ) * (int) $item['quantity'];
			}
		}
		foreach ( WC()->cart->get_fees() as $fee ) {
			if ( $fee->amount < 0 && false !== strpos( $fee->name, 'تخفیف تسویه' ) ) {
				$saved += -$fee->amount;
			}
		}
		return round( $saved, wc_get_price_decimals() );
	}

	private static function order_lines( $order ) {
		$mode = $order->get_meta( '_kp_settlement_mode' );
		if ( ! $mode ) {
			return array();
		}
		$out = array( 'نوع تسویه' => 'cash' === $mode ? 'نقدی' : 'با چک' );
		if ( 'cheque' === $mode ) {
			$days = (int) $order->get_meta( '_kp_settlement_avg_days' );
			$due  = $order->get_meta( '_kp_cheque_due' );
			$out['مدت تسویه (رأس‌گیری)'] = KP_Jalali::fa( $days ) . ' روز';
			if ( $due ) {
				$out['سررسید چک'] = KP_Jalali::format( new DateTimeImmutable( $due, wp_timezone() ) ) . ' (' . $due . ')';
			}
		}
		return $out;
	}

	public static function admin_order_box( $order ) {
		foreach ( self::order_lines( $order ) as $label => $value ) {
			echo '<p class="form-field form-field-wide"><strong>' . esc_html( $label ) . ':</strong> ' . esc_html( $value ) . '</p>';
		}
	}

	public static function order_view_box( $order ) {
		$lines = self::order_lines( $order );
		if ( ! $lines ) {
			return;
		}
		echo '<section class="kp-order-settle"><h2>تسویه</h2><table class="shop_table"><tbody>';
		foreach ( $lines as $label => $value ) {
			echo '<tr><th>' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		$saved = (float) $order->get_meta( '_kp_savings' );
		if ( $saved > 0 ) {
			echo '<tr><th>صرفه‌جویی شما</th><td><strong>' . wp_kses_post( wc_price( $saved ) ) . '</strong></td></tr>';
		}
		echo '</tbody></table>';
		$cheques = KP_Cheques::for_order( $order->get_id() );
		if ( $cheques ) {
			echo '<h3>چک‌ها</h3><table class="shop_table kp-order-cheques"><thead><tr><th>مبلغ</th><th>سررسید</th><th>بانک</th><th>وضعیت</th></tr></thead><tbody>';
			foreach ( $cheques as $c ) {
				echo '<tr><td>' . wp_kses_post( wc_price( $c->amount ) ) . '</td><td>' . esc_html( KP_Jalali::from_ymd( $c->due_date ) ) . '</td><td>' . esc_html( $c->bank ) . '</td><td>' . KP_Cheques::badge( $c->status ) . '</td></tr>'; // phpcs:ignore
			}
			echo '</tbody></table>';
			if ( is_user_logged_in() && function_exists( 'wc_get_account_endpoint_url' ) ) {
				echo '<p><a href="' . esc_url( wc_get_account_endpoint_url( KP_Account::EP_CHEQUES ) ) . '">پیگیری چک‌ها و بارگذاری تصویر ←</a></p>';
			}
		}
		echo '</section>';
	}

	public static function email_fields( $fields, $sent_to_admin, $order ) {
		$i = 0;
		foreach ( self::order_lines( $order ) as $label => $value ) {
			$fields[ 'kp_settle_' . $i++ ] = array( 'label' => $label, 'value' => $value );
		}
		return $fields;
	}
}
