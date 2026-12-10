<?php
defined( 'ABSPATH' ) || exit;

/**
 * Offline gateway for colleagues who settle by cheque. The colleague enters each
 * cheque (Sayad ID, Sheba, holder, amount, due date); the order is placed "on hold"
 * and every cheque is tracked in KP_Cheques until it clears.
 * Only offered when the colleague chose "تسویه با چک" (see KP_Settlement::filter_gateways).
 */
class KP_Gateway_Cheque extends WC_Payment_Gateway {

	public function __construct() {
		$this->id                 = 'kp_cheque';
		$this->method_title       = 'تسویه با چک (کوشا پلاس)';
		$this->method_description = 'ویژهٔ همکاران. همکار مشخصات چک‌ها را وارد می‌کند؛ سپارش «در انتظار بررسی» می‌ماند و چک‌ها در «ووکامرس ← چک‌های همکاران» پیگیری می‌شوند.';
		$this->has_fields         = true;

		$this->init_form_fields();
		$this->init_settings();
		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'     => array(
				'title'   => 'فعال',
				'type'    => 'checkbox',
				'label'   => 'تسویه با چک برای همکاران فعال باشد',
				'default' => 'yes',
			),
			'title'       => array(
				'title'   => 'عنوان',
				'type'    => 'text',
				'default' => 'تسویه با چک صیادی',
			),
			'description' => array(
				'title'   => 'توضیح',
				'type'    => 'textarea',
				'default' => 'مشخصات چک یا چک‌ها را وارد کنید. پس از دریافت و تأیید چک، آماده‌سازی سپارش آغاز می‌شود.',
			),
		);
	}

	/** Payment box: payee info for Sayad registration + the cheque rows (built by kp-cheque.js). */
	public function payment_fields() {
		if ( $this->description ) {
			echo wpautop( wp_kses_post( $this->description ) );
		}
		$info  = KP_Settlement::cart_info();
		$total = WC()->cart ? (float) WC()->cart->get_total( 'edit' ) : 0;
		$s     = KP_Settings::all();
		$left  = KP_Cheques::credit_left( get_current_user_id() );
		$draft = WC()->session ? WC()->session->get( 'kp_cheques_draft' ) : null;

		$cfg = array(
			'total'    => $total,
			'max'      => (int) $s['max_cheques'],
			'due'      => KP_Jalali::short( $info['due'] ),
			'today'    => KP_Jalali::short( new DateTimeImmutable( 'today', wp_timezone() ) ),
			'decimals' => wc_get_price_decimals(),
			'symbol'   => html_entity_decode( get_woocommerce_currency_symbol() ),
			'draft'    => is_array( $draft ) ? array_values( $draft ) : array(),
			'banks'    => KP_Cheques::banks(),
		);
		?>
		<div class="kp-cheques" data-config="<?php echo esc_attr( wp_json_encode( $cfg ) ); ?>">
			<?php if ( '' !== $s['payee_name'] || '' !== $s['payee_nid'] ) : ?>
				<div class="kp-payee">
					<p class="kp-payee__title">چک را در اپ بانک (سامانهٔ صیاد) به این گیرنده <b>ثبت</b> کنید:</p>
					<?php if ( '' !== $s['payee_name'] ) : ?>
						<div class="kp-copy"><span>نام گیرنده:</span> <b><?php echo esc_html( $s['payee_name'] ); ?></b> <button type="button" class="kp-copy__btn" data-copy="<?php echo esc_attr( $s['payee_name'] ); ?>">کپی</button></div>
					<?php endif; ?>
					<?php if ( '' !== $s['payee_nid'] ) : ?>
						<div class="kp-copy"><span>شناسهٔ ملی:</span> <b dir="ltr"><?php echo esc_html( $s['payee_nid'] ); ?></b> <button type="button" class="kp-copy__btn" data-copy="<?php echo esc_attr( $s['payee_nid'] ); ?>">کپی</button></div>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<?php KP_Credit::checkout_notice( $total ); ?>

			<div class="kp-cheques__head">
				<span>سررسید مجاز (رأس): <b><?php echo esc_html( KP_Jalali::format( $info['due'] ) ); ?></b></span>
				<span>مبلغ قابل پرداخت: <b><?php echo wp_kses_post( wc_price( $total ) ); ?></b></span>
				<?php if ( null !== $left ) : ?>
					<span class="<?php echo $left < $total ? 'kp-warn' : ''; ?>">اعتبار باقی‌مانده: <b><?php echo wp_kses_post( wc_price( $left ) ); ?></b></span>
				<?php endif; ?>
			</div>

			<div class="kp-cheques__rows"></div>
			<div class="kp-cheques__foot">
				<button type="button" class="button kp-cheques__add">+ افزودن چک دیگر</button>
				<div class="kp-cheques__sum" aria-live="polite"></div>
			</div>
			<noscript><p class="kp-warn">برای ثبت مشخصات چک، جاوااسکریپت مرورگر را روشن کنید.</p></noscript>
		</div>
		<?php
	}

	/* ---------- validation ---------- */

	/** Raw rows from the request: kp_cheques[i][field]. */
	public static function posted_rows() {
		$raw = isset( $_POST['kp_cheques'] ) && is_array( $_POST['kp_cheques'] ) ? wp_unslash( $_POST['kp_cheques'] ) : array(); // phpcs:ignore
		$out = array();
		foreach ( $raw as $r ) {
			if ( ! is_array( $r ) ) {
				continue;
			}
			$out[] = array(
				'sayad_id'   => KP_Cheques::digits( isset( $r['sayad_id'] ) ? $r['sayad_id'] : '' ),
				'serial'     => sanitize_text_field( KP_Auth::normalize_digits( isset( $r['serial'] ) ? $r['serial'] : '' ) ),
				'sheba'      => sanitize_text_field( isset( $r['sheba'] ) ? $r['sheba'] : '' ),
				'bank'       => sanitize_text_field( isset( $r['bank'] ) ? $r['bank'] : '' ),
				'branch'     => sanitize_text_field( isset( $r['branch'] ) ? $r['branch'] : '' ),
				'holder'     => sanitize_text_field( isset( $r['holder'] ) ? $r['holder'] : '' ),
				'holder_nid' => KP_Cheques::digits( isset( $r['holder_nid'] ) ? $r['holder_nid'] : '' ),
				'amount'     => (float) preg_replace( '/[^0-9.]/', '', KP_Auth::normalize_digits( isset( $r['amount'] ) ? $r['amount'] : '' ) ),
				'due'        => sanitize_text_field( isset( $r['due'] ) ? $r['due'] : '' ),
			);
		}
		return $out;
	}

	public function validate_fields() {
		$rows = self::posted_rows();
		if ( WC()->session ) {
			WC()->session->set( 'kp_cheques_draft', $rows );
		}
		$info  = KP_Settlement::cart_info();
		$total = (float) WC()->cart->get_total( 'edit' );
		list( $errors ) = KP_Cheques::check_rows(
			$rows,
			$total,
			$info['due']->format( 'Y-m-d' ),
			current_time( 'Y-m-d' ),
			(int) KP_Settings::get( 'max_cheques' ),
			(int) KP_Settings::get( 'due_tolerance' ),
			wc_get_price_decimals()
		);
		foreach ( $rows as $i => $r ) {
			if ( KP_Cheques::valid_sayad( $r['sayad_id'] ) && KP_Cheques::sayad_in_use( $r['sayad_id'] ) ) {
				$errors[] = 'چک ' . KP_Jalali::fa( $i + 1 ) . ': این شناسهٔ صیادی پیش‌تر ثبت شده است.';
			}
		}
		$left = KP_Cheques::credit_left( get_current_user_id() );
		if ( KP_Credit::required() && ! KP_Credit::active_for( get_current_user_id() ) ) {
			$errors[] = 'تسویه با چک نیاز به اعتبار خرید تأییدشده دارد. از «حساب من ← چک و اعتبار ← خرید اعتباری» درخواست دهید یا نقدی تسویه کنید.';
		} elseif ( null !== $left && $total > $left ) {
			$errors[] = 'مبلغ این سپارش از اعتبار چک باقی‌ماندهٔ شما (' . wp_strip_all_tags( wc_price( $left ) ) . ') بیشتر است. بخشی را نقدی تسویه کنید یا درخواست افزایش اعتبار بدهید.';
		}
		foreach ( $errors as $e ) {
			wc_add_notice( $e, 'error' );
		}
		return ! $errors;
	}

	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		$info  = KP_Settlement::cart_info();
		list( , $rows ) = KP_Cheques::check_rows( self::posted_rows(), (float) $order->get_total(), $info['due']->format( 'Y-m-d' ), current_time( 'Y-m-d' ), 99, 9999, wc_get_price_decimals() );

		$lines = array();
		foreach ( $rows as $r ) {
			KP_Cheques::insert( array_merge( $r, array( 'order_id' => $order_id, 'user_id' => $order->get_customer_id() ) ) );
			$lines[] = $r['sayad_id'] . ' — ' . wp_strip_all_tags( wc_price( $r['amount'] ) ) . ' — ' . KP_Jalali::from_ymd( $r['due_date'] ) . ' — ' . $r['bank'];
		}
		$order->update_meta_data( '_kp_cheque_count', count( $rows ) );
		$order->save();
		$order->update_status( 'on-hold', "در انتظار دریافت چک.\n" . implode( "\n", $lines ) );
		wc_reduce_stock_levels( $order_id );
		WC()->cart->empty_cart();
		if ( WC()->session ) {
			WC()->session->__unset( 'kp_cheques_draft' );
		}
		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}
}
