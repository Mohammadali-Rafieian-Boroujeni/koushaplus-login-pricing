<?php
defined( 'ABSPATH' ) || exit;

/**
 * Two prices: guests and ordinary customers see the normal (retail) price;
 * colleagues and sales supervisors see and pay the wholesale price stored in _kp_wholesale_price.
 */
class KP_Pricing {

	const META = '_kp_wholesale_price';

	public static function init() {
		add_filter( 'woocommerce_product_get_price', array( __CLASS__, 'filter_price' ), 20, 2 );
		add_filter( 'woocommerce_product_variation_get_price', array( __CLASS__, 'filter_price' ), 20, 2 );
		add_filter( 'woocommerce_variation_prices_price', array( __CLASS__, 'filter_variation_prices_price' ), 20, 3 );
		add_filter( 'woocommerce_get_variation_prices_hash', array( __CLASS__, 'variation_hash' ), 20, 3 );
		add_filter( 'woocommerce_get_price_html', array( __CLASS__, 'price_html' ), 20, 2 );
		add_action( 'woocommerce_single_product_summary', array( __CLASS__, 'guest_hint' ), 11 );

		add_action( 'woocommerce_product_options_pricing', array( __CLASS__, 'admin_field' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'admin_save' ) );
		add_action( 'woocommerce_variation_options_pricing', array( __CLASS__, 'variation_field' ), 10, 3 );
		add_action( 'woocommerce_save_product_variation', array( __CLASS__, 'variation_save' ), 10, 2 );

		// Quick edit in the product list.
		add_action( 'woocommerce_product_quick_edit_end', array( __CLASS__, 'quick_edit_field' ) );
		add_action( 'woocommerce_product_quick_edit_save', array( __CLASS__, 'quick_edit_save' ) );
		add_action( 'manage_product_posts_custom_column', array( __CLASS__, 'quick_edit_data' ), 20, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );

		// Bulk edit in the product list.
		add_action( 'woocommerce_product_bulk_edit_end', array( __CLASS__, 'bulk_edit_field' ) );
		add_action( 'woocommerce_product_bulk_edit_save', array( __CLASS__, 'bulk_edit_save' ) );
	}

	public static function is_colleague() {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		$u = wp_get_current_user();
		return in_array( KP_ROLE, (array) $u->roles, true );
	}

	/**
	 * Who buys at the colleague price: colleagues and sales supervisors. Only the price — cheque
	 * settlement, credit and gifts stay with is_colleague().
	 */
	public static function pays_wholesale() {
		return self::is_colleague() || ( is_user_logged_in() && KP_Spm_Teams::is_supervisor( get_current_user_id() ) );
	}

	/** Sales staff who quote shops (no «are you a colleague?» hint for them). */
	public static function is_quoter() {
		return is_user_logged_in() && ( KP_Marketer::is_marketer() || KP_Spm_Teams::is_supervisor( get_current_user_id() ) );
	}

	/** Wholesale price for a product/variation, or null if none is set. */
	public static function wholesale( $product ) {
		$v = $product->get_meta( self::META, true );
		if ( ( '' === $v || null === $v ) && $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( $parent ) {
				$v = $parent->get_meta( self::META, true );
			}
		}
		return ( '' !== $v && is_numeric( $v ) && (float) $v > 0 ) ? (float) $v : null;
	}

	/* ---------- price filters ---------- */

	public static function filter_price( $price, $product ) {
		if ( ! self::pays_wholesale() || $product->get_meta( '_kp_offer_free', true ) ) {
			return $price; // free offer lines stay at 0
		}
		$w = self::wholesale( $product );
		return null !== $w ? $w : $price;
	}

	public static function filter_variation_prices_price( $price, $variation, $parent ) {
		if ( ! self::pays_wholesale() ) {
			return $price;
		}
		$w = self::wholesale( $variation );
		return null !== $w ? $w : $price;
	}

	/** Keeps WooCommerce's variation-price cache from mixing the two audiences. */
	public static function variation_hash( $hash, $product, $for_display ) {
		$hash[] = self::pays_wholesale() ? 'kp_colleague' : 'kp_retail';
		return $hash;
	}

	public static function price_html( $html, $product ) {
		if ( ! self::pays_wholesale() ) {
			return self::is_quoter() ? self::marketer_price_html( $html, $product ) : $html;
		}

		if ( $product->is_type( 'variable' ) ) {
			$prices = $product->get_variation_prices( true );
			if ( empty( $prices['price'] ) ) {
				return $html;
			}
			$min  = current( $prices['price'] );
			$max  = end( $prices['price'] );
			$body = $min !== $max ? wc_format_price_range( $min, $max ) : wc_price( $min );
			return '<span class="kp-price kp-price--colleague">' . $body . ' <small class="kp-label">قیمت همکار</small></span>';
		}

		$w = self::wholesale( $product );
		if ( null === $w ) {
			return $html;
		}
		$retail = (float) $product->get_price( 'edit' );
		$out    = '<span class="kp-price kp-price--colleague">';
		if ( $retail > 0 && abs( $retail - $w ) > 0.0001 ) {
			$out .= '<del class="kp-retail">' . wc_price( wc_get_price_to_display( $product, array( 'price' => $retail ) ) ) . '</del> ';
		}
		$out .= '<ins>' . wc_price( wc_get_price_to_display( $product, array( 'price' => $w ) ) ) . '</ins>';
		$out .= ' <small class="kp-label">قیمت همکار</small></span>';
		return $out;
	}

	/**
	 * Marketers quote shops: show the colleague price (or range) under the retail price.
	 * Their own cart keeps the retail price.
	 */
	public static function marketer_price_html( $html, $product ) {
		$vals = array();
		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $vid ) {
				$v = wc_get_product( $vid );
				$w = $v ? self::wholesale( $v ) : null;
				if ( null !== $w ) {
					$vals[] = wc_get_price_to_display( $v, array( 'price' => $w ) );
				}
			}
		} else {
			$w = self::wholesale( $product );
			if ( null !== $w ) {
				$vals[] = wc_get_price_to_display( $product, array( 'price' => $w ) );
			}
		}
		if ( ! $vals ) {
			return $html;
		}
		$min  = min( $vals );
		$max  = max( $vals );
		$body = abs( $max - $min ) > 0.0001 ? wc_format_price_range( $min, $max ) : wc_price( $min );
		return $html . '<span class="kp-price-mkt"><small class="kp-label kp-label--mkt">قیمت همکار</small> ' . $body . '</span>';
	}

	public static function guest_hint() {
		global $product;
		if ( ! $product || self::is_colleague() || ! KP_Settings::get( 'guest_hint' ) || self::is_quoter() ) {
			return;
		}
		$has = null !== self::wholesale( $product );
		if ( ! $has && $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $vid ) {
				$v = wc_get_product( $vid );
				if ( $v && null !== self::wholesale( $v ) ) {
					$has = true;
					break;
				}
			}
		}
		if ( ! $has ) {
			return;
		}
		$url = wp_login_url( get_permalink( $product->get_id() ) );
		echo '<p class="kp-hint">همکار هستید؟ <a href="' . esc_url( $url ) . '">وارد شوید</a> تا قیمت همکار را ببینید.</p>';
	}

	/* ---------- admin fields ---------- */

	private static function clean_price( $raw ) {
		$raw = KP_Auth::normalize_digits( wc_clean( wp_unslash( $raw ) ) );
		return '' === $raw ? '' : wc_format_decimal( $raw );
	}

	public static function admin_field() {
		woocommerce_wp_text_input( array(
			'id'        => self::META,
			'label'     => 'قیمت همکار (' . get_woocommerce_currency_symbol() . ')',
			'data_type' => 'price',
			'desc_tip'  => true,
			'description' => 'اگر خالی باشد، همکار هم قیمت عادی را می‌بیند.',
		) );
	}

	public static function admin_save( $post_id ) {
		if ( ! isset( $_POST[ self::META ] ) ) { // phpcs:ignore
			return;
		}
		$v = self::clean_price( $_POST[ self::META ] ); // phpcs:ignore
		if ( '' === $v ) {
			delete_post_meta( $post_id, self::META );
		} else {
			update_post_meta( $post_id, self::META, $v );
		}
	}

	public static function variation_field( $loop, $variation_data, $variation ) {
		woocommerce_wp_text_input( array(
			'id'            => 'kp_wholesale_price[' . $loop . ']',
			'name'          => 'kp_wholesale_price[' . $loop . ']',
			'label'         => 'قیمت همکار (' . get_woocommerce_currency_symbol() . ')',
			'value'         => get_post_meta( $variation->ID, self::META, true ),
			'data_type'     => 'price',
			'wrapper_class' => 'form-row form-row-full',
		) );
	}

	public static function variation_save( $variation_id, $i ) {
		if ( ! isset( $_POST['kp_wholesale_price'][ $i ] ) ) { // phpcs:ignore
			return;
		}
		$v = self::clean_price( $_POST['kp_wholesale_price'][ $i ] ); // phpcs:ignore
		if ( '' === $v ) {
			delete_post_meta( $variation_id, self::META );
		} else {
			update_post_meta( $variation_id, self::META, $v );
		}
	}

	/* ---------- quick edit (product list) ---------- */

	public static function quick_edit_field() {
		?>
		<div class="inline-edit-group kp-quick-edit">
			<label class="alignleft">
				<span class="title">قیمت همکار</span>
				<span class="input-text-wrap"><input type="text" name="_kp_wholesale_price" class="text kp_wholesale_price" value="" dir="ltr" placeholder="خالی = همان قیمت عادی"></span>
			</label>
			<br class="clear">
		</div>
		<?php
	}

	/** Hidden per-row data the quick-edit script reads when the panel opens. */
	public static function quick_edit_data( $column, $post_id ) {
		if ( 'name' !== $column ) {
			return;
		}
		$product = wc_get_product( $post_id );
		if ( ! $product ) {
			return;
		}
		printf(
			'<div class="hidden" id="kp_wholesale_%1$d" data-value="%2$s" data-type="%3$s"></div>',
			(int) $post_id,
			esc_attr( get_post_meta( $post_id, self::META, true ) ),
			esc_attr( $product->get_type() )
		);
	}

	public static function quick_edit_save( $product ) {
		if ( ! isset( $_REQUEST['_kp_wholesale_price'] ) ) { // phpcs:ignore
			return;
		}
		$id = $product->get_id();
		$v  = self::clean_price( $_REQUEST['_kp_wholesale_price'] ); // phpcs:ignore
		if ( '' === $v ) {
			delete_post_meta( $id, self::META );
		} else {
			update_post_meta( $id, self::META, $v );
		}
		wc_delete_product_transients( $id );
	}

	public static function admin_assets( $hook ) {
		if ( 'edit.php' !== $hook ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'edit-product' !== $screen->id ) {
			return;
		}
		wp_enqueue_script( 'kp-admin', KP_URL . 'assets/kp-admin.js', array( 'jquery', 'inline-edit-post' ), KP_VERSION, true );
	}

	/* ---------- bulk edit (product list) ---------- */

	public static function bulk_edit_field() {
		?>
		<div class="inline-edit-group kp-bulk-edit">
			<label class="alignleft">
				<span class="title">قیمت همکار</span>
				<span class="input-text-wrap">
					<select class="kp-bulk-mode" name="kp_bulk_wholesale_mode">
						<option value="">— بدون تغییر —</option>
						<option value="set">تغییر به:</option>
						<option value="clear">پاک کردن قیمت همکار</option>
					</select>
				</span>
			</label>
			<label class="alignleft kp-bulk-input" style="display:none">
				<input type="text" name="kp_bulk_wholesale_price" class="text" value="" dir="ltr" placeholder="قیمت همکار">
			</label>
			<br class="clear">
		</div>
		<?php
	}

	public static function bulk_edit_save( $product ) {
		$mode = isset( $_REQUEST['kp_bulk_wholesale_mode'] ) ? sanitize_key( wp_unslash( $_REQUEST['kp_bulk_wholesale_mode'] ) ) : ''; // phpcs:ignore
		if ( 'set' !== $mode && 'clear' !== $mode ) {
			return;
		}
		// Variable and grouped products carry their prices on variations / children.
		if ( $product->is_type( 'variable' ) || $product->is_type( 'grouped' ) ) {
			return;
		}
		$id = $product->get_id();
		if ( 'clear' === $mode ) {
			delete_post_meta( $id, self::META );
		} else {
			$v = isset( $_REQUEST['kp_bulk_wholesale_price'] ) ? self::clean_price( $_REQUEST['kp_bulk_wholesale_price'] ) : ''; // phpcs:ignore
			if ( '' === $v || (float) $v <= 0 ) {
				return; // nothing usable typed: leave the product unchanged
			}
			update_post_meta( $id, self::META, $v );
		}
		wc_delete_product_transients( $id );
	}
}
