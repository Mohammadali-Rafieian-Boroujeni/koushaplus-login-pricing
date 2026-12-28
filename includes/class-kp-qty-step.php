<?php
defined( 'ABSPATH' ) || exit;

/**
 * Add-to-cart multiple ("مضرب افزودن به سبد"): every add-to-cart click and the + / − buttons
 * move by a pack size the admin sets (e.g. 6), so nobody clicks six times per pack.
 *
 *  - Per product (or variation, or bulk edit) field; variations inherit the product's.
 *    Empty or 1 = one by one. Independent of the gift tiers (no fallback to them).
 *  - Colleagues and sales supervisors (whoever pays the colleague price); everyone else always buys one by one. Never above the stock that is left.
 *  - Quantities added or updated in the cart are rounded up to the multiple; gift lines the
 *    offer engine adds keep their exact quantity.
 */
class KP_Qty_Step {

	const META = '_kp_qty_step';

	/** Round $qty up to a multiple of $step (0 stays 0). Pure; unit-tested. */
	public static function round_up( $qty, $step ) {
		$qty  = (int) $qty;
		$step = (int) $step;
		if ( $qty <= 0 || $step <= 1 ) {
			return max( 0, $qty );
		}
		return (int) ( ceil( $qty / $step ) * $step );
	}

	/** Own value of the field: 0 = not set, 1 = "no multiple", n = multiple of n. */
	public static function own( $product ) {
		$v = (int) KP_Auth::normalize_digits( (string) $product->get_meta( self::META, true ) );
		if ( $v <= 0 && $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			$v      = $parent ? (int) KP_Auth::normalize_digits( (string) $parent->get_meta( self::META, true ) ) : 0;
		}
		return max( 0, min( 1000, $v ) );
	}

	/** The multiple for $product and the current user (1 = none; always 1 for anyone who pays the retail price). */
	public static function step_for( $product ) {
		if ( ! $product || ! KP_Pricing::pays_wholesale() ) {
			return 1;
		}
		$step = max( 1, (int) apply_filters( 'kp_qty_step', self::own( $product ), $product ) );
		if ( $step > 1 && $product->managing_stock() && ! $product->backorders_allowed() && (int) $product->get_stock_quantity() < $step ) {
			return 1; // less than one pack left: let them buy what there is
		}
		return $step;
	}

	public static function init() {
		add_filter( 'woocommerce_quantity_input_args', array( __CLASS__, 'input_args' ), 20, 2 );
		add_filter( 'woocommerce_available_variation', array( __CLASS__, 'variation_data' ), 20, 3 );
		add_filter( 'woocommerce_add_to_cart_quantity', array( __CLASS__, 'add_quantity' ), 20, 2 );
		add_filter( 'woocommerce_stock_amount_cart_item', array( __CLASS__, 'update_quantity' ), 20, 2 );
		add_action( 'woocommerce_before_add_to_cart_quantity', array( __CLASS__, 'product_note' ) );
		add_filter( 'woocommerce_loop_add_to_cart_args', array( __CLASS__, 'loop_args' ), 20, 2 );
	}

	public static function input_args( $args, $product ) {
		$step = self::step_for( $product );
		if ( $step <= 1 ) {
			return $args;
		}
		$in_cart = function_exists( 'is_cart' ) && is_cart();
		$value   = isset( $args['input_value'] ) ? (int) $args['input_value'] : 0;
		if ( $in_cart ) {
			// A line that is not on the grid yet keeps step 1, or the browser would refuse the cart form.
			if ( 0 === $value % $step ) {
				$args['step'] = $step;
			}
			return $args;
		}
		$args['step']        = $step;
		$args['min_value']   = max( $step, isset( $args['min_value'] ) ? (int) $args['min_value'] : 0 );
		$args['input_value'] = self::round_up( max( 1, $value ), $step );
		if ( ! empty( $args['max_value'] ) && $args['max_value'] > 0 ) {
			$args['max_value'] = (int) ( floor( $args['max_value'] / $step ) * $step );
		}
		return $args;
	}

	/** Shop / category "افزودن به سبد" buttons send a whole pack. */
	public static function loop_args( $args, $product ) {
		$step = self::step_for( $product );
		if ( $step > 1 && $product->is_type( 'simple' ) ) {
			$args['quantity'] = $step;
		}
		return $args;
	}

	public static function variation_data( $data, $product, $variation ) {
		$step = self::step_for( $variation );
		if ( $step > 1 ) {
			$data['min_qty'] = max( $step, (int) $data['min_qty'] );
			if ( ! empty( $data['max_qty'] ) ) {
				$data['max_qty'] = (int) ( floor( $data['max_qty'] / $step ) * $step );
			}
		}
		return $data;
	}

	public static function add_quantity( $qty, $product_id ) {
		if ( KP_Offers::busy() ) {
			return $qty; // a gift line: exactly as many as earned
		}
		$vid = isset( $_REQUEST['variation_id'] ) ? absint( $_REQUEST['variation_id'] ) : 0; // phpcs:ignore
		$p   = wc_get_product( $vid ? $vid : $product_id );
		$new = self::round_up( $qty, self::step_for( $p ) );
		if ( $new !== (int) $qty && $new > 0 ) {
			self::notice( $p, $new );
		}
		return $new > 0 ? $new : $qty;
	}

	public static function update_quantity( $qty, $key ) {
		$item = WC()->cart ? WC()->cart->get_cart_item( $key ) : null;
		if ( ! $item || KP_Offers::is_free( $item ) || empty( $item['data'] ) ) {
			return $qty;
		}
		$new = self::round_up( $qty, self::step_for( $item['data'] ) );
		if ( $new !== (int) $qty ) {
			self::notice( $item['data'], $new );
		}
		return $new;
	}

	private static function notice( $product, $qty ) {
		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( 'تعداد «' . $product->get_name() . '» به ' . KP_Jalali::fa( $qty ) . ' عدد (مضرب ' . KP_Jalali::fa( self::step_for( $product ) ) . ') گرد شد.', 'notice' );
		}
	}

	public static function product_note() {
		global $product;
		if ( ! $product || $product->is_type( 'variable' ) ) {
			return;
		}
		$step = self::step_for( $product );
		if ( $step > 1 ) {
			echo '<p class="kp-qty-step-note">📦 فروش در بسته‌های ' . esc_html( KP_Jalali::fa( $step ) ) . ' عددی — هر کلیک یک بسته.</p>';
		}
	}
}
