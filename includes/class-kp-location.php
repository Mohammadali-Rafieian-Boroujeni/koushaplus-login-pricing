<?php
defined( 'ABSPATH' ) || exit;

/**
 * Store location on a map (Leaflet + OpenStreetMap tiles): picked on the checkout
 * page and in "فروشگاه من", stored on the order for the delivery driver.
 */
class KP_Location {

	const LEAFLET = '1.9.4';

	public static function init() {
		if ( 'off' === KP_Settings::get( 'map_mode' ) ) {
			return;
		}
		add_action( 'woocommerce_after_checkout_billing_form', array( __CLASS__, 'checkout_map' ) );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_order' ), 20, 2 );
		add_action( 'woocommerce_admin_order_data_after_shipping_address', array( __CLASS__, 'admin_order_box' ) );
		add_action( 'woocommerce_order_details_after_customer_details', array( __CLASS__, 'order_view_box' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/* ---------- pure helpers (unit-tested) ---------- */

	/** array( lat, lng ) as strings with 6 decimals, or null when out of range / missing. */
	public static function clean( $lat, $lng ) {
		$lat = KP_Auth::normalize_digits( trim( (string) $lat ) );
		$lng = KP_Auth::normalize_digits( trim( (string) $lng ) );
		if ( ! is_numeric( $lat ) || ! is_numeric( $lng ) ) {
			return null;
		}
		$lat = (float) $lat;
		$lng = (float) $lng;
		if ( $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || ( 0.0 === $lat && 0.0 === $lng ) ) {
			return null;
		}
		return array( number_format( $lat, 6, '.', '' ), number_format( $lng, 6, '.', '' ) );
	}

	public static function gmaps_url( $lat, $lng ) {
		return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $lat . ',' . $lng );
	}

	public static function neshan_url( $lat, $lng ) {
		return 'https://neshan.org/maps/@' . rawurlencode( $lat ) . ',' . rawurlencode( $lng ) . ',17z';
	}

	public static function balad_url( $lat, $lng ) {
		return 'https://balad.ir/location?latitude=' . rawurlencode( $lat ) . '&longitude=' . rawurlencode( $lng ) . '&zoom=17';
	}

	public static function osm_embed( $lat, $lng ) {
		$d = 0.004;
		return 'https://www.openstreetmap.org/export/embed.html?bbox=' . ( $lng - $d ) . '%2C' . ( $lat - $d ) . '%2C' . ( $lng + $d ) . '%2C' . ( $lat + $d ) . '&layer=mapnik&marker=' . $lat . '%2C' . $lng;
	}

	/* ---------- assets ---------- */

	public static function enqueue() {
		// Filterable so a host that blocks CDNs can serve Leaflet from its own server.
		$base = apply_filters( 'kp_leaflet_base', 'https://unpkg.com/leaflet@' . self::LEAFLET . '/dist/' );
		wp_enqueue_style( 'leaflet', $base . 'leaflet.css', array(), self::LEAFLET );
		wp_enqueue_script( 'leaflet', $base . 'leaflet.js', array(), self::LEAFLET, true );
		wp_enqueue_style( 'kp-login', KP_URL . 'assets/kp.css', array(), KP_VERSION );
		wp_enqueue_script( 'kp-map', KP_URL . 'assets/kp-map.js', array( 'leaflet' ), KP_VERSION, true );
		wp_localize_script( 'kp-map', 'KPMap', array(
			'lat'   => (float) KP_Settings::get( 'map_lat' ),
			'lng'   => (float) KP_Settings::get( 'map_lng' ),
			'tiles' => KP_Settings::get( 'map_tiles' ),
		) );
	}

	public static function assets() {
		if ( function_exists( 'is_checkout' ) && is_checkout() && ! is_wc_endpoint_url() ) {
			self::enqueue();
		}
	}

	/** The picker block; $lat/$lng prefilled, field names kp_lat / kp_lng / kp_loc_note. */
	public static function picker( $lat, $lng, $note, $required ) {
		?>
		<div class="kp-map-field">
			<h3>محل فروشگاه روی نقشه <?php echo $required ? '<abbr class="required" title="الزامی">*</abbr>' : '<small>(اختیاری، برای تحویل سریع‌تر)</small>'; ?></h3>
			<p class="kp-map-field__hint">نشانگر را روی درِ فروشگاه بکشید یا روی نقشه بزنید.</p>
			<div class="kp-map-tools">
				<button type="button" class="button kp-map-locate">📍 موقعیت کنونی من</button>
				<span class="kp-map-status" aria-live="polite"><?php echo $lat ? 'محل انتخاب شده است.' : ''; ?></span>
			</div>
			<div class="kp-map" role="application" aria-label="نقشهٔ انتخاب محل فروشگاه"></div>
			<input type="hidden" name="kp_lat" class="kp-lat" value="<?php echo esc_attr( $lat ); ?>">
			<input type="hidden" name="kp_lng" class="kp-lng" value="<?php echo esc_attr( $lng ); ?>">
			<p class="form-row form-row-wide">
				<label for="kp_loc_note">نشانهٔ تحویل (اختیاری)</label>
				<input type="text" class="input-text" name="kp_loc_note" id="kp_loc_note" value="<?php echo esc_attr( $note ); ?>" placeholder="مثلاً: روبه‌روی بانک ملی، کنار داروخانه">
			</p>
		</div>
		<?php
	}

	/* ---------- checkout ---------- */

	public static function checkout_map( $checkout ) {
		$store = is_user_logged_in() ? KP_Account::store( get_current_user_id() ) : array( 'lat' => '', 'lng' => '', 'note' => '' );
		$lat   = isset( $_POST['kp_lat'] ) ? sanitize_text_field( wp_unslash( $_POST['kp_lat'] ) ) : $store['lat']; // phpcs:ignore
		$lng   = isset( $_POST['kp_lng'] ) ? sanitize_text_field( wp_unslash( $_POST['kp_lng'] ) ) : $store['lng']; // phpcs:ignore
		self::picker( $lat, $lng, $store['note'], 'required' === KP_Settings::get( 'map_mode' ) );
		do_action( 'kp_after_map_picker' );
		if ( is_user_logged_in() ) {
			echo '<p class="form-row"><label class="checkbox"><input type="checkbox" name="kp_loc_save" value="1" checked> این محل در «فروشگاه من» ذخیره شود</label></p>';
		}
	}

	public static function validate( $data, $errors ) {
		$p = self::clean( isset( $_POST['kp_lat'] ) ? wp_unslash( $_POST['kp_lat'] ) : '', isset( $_POST['kp_lng'] ) ? wp_unslash( $_POST['kp_lng'] ) : '' ); // phpcs:ignore
		if ( ! $p && 'required' === KP_Settings::get( 'map_mode' ) ) {
			$errors->add( 'kp_location', 'محل فروشگاه را روی نقشه مشخص کنید.' );
		}
	}

	public static function save_order( $order, $data ) {
		$p = self::clean( isset( $_POST['kp_lat'] ) ? wp_unslash( $_POST['kp_lat'] ) : '', isset( $_POST['kp_lng'] ) ? wp_unslash( $_POST['kp_lng'] ) : '' ); // phpcs:ignore
		if ( ! $p ) {
			return;
		}
		$note = isset( $_POST['kp_loc_note'] ) ? sanitize_text_field( wp_unslash( $_POST['kp_loc_note'] ) ) : ''; // phpcs:ignore
		$order->update_meta_data( '_kp_lat', $p[0] );
		$order->update_meta_data( '_kp_lng', $p[1] );
		if ( '' !== $note ) {
			$order->update_meta_data( '_kp_loc_note', $note );
		}
		$uid = $order->get_customer_id();
		if ( $uid && ! empty( $_POST['kp_loc_save'] ) ) { // phpcs:ignore
			$store         = KP_Account::store( $uid );
			$store['lat']  = $p[0];
			$store['lng']  = $p[1];
			$store['note'] = '' !== $note ? $note : $store['note'];
			update_user_meta( $uid, 'kp_store', $store );
		}
	}

	/* ---------- order display ---------- */

	private static function links( $lat, $lng ) {
		return '<a target="_blank" rel="noopener" href="' . esc_url( self::gmaps_url( $lat, $lng ) ) . '">گوگل‌مپ</a> · '
			. '<a target="_blank" rel="noopener" href="' . esc_url( self::neshan_url( $lat, $lng ) ) . '">نشان</a> · '
			. '<a target="_blank" rel="noopener" href="' . esc_url( self::balad_url( $lat, $lng ) ) . '">بلد</a>';
	}

	public static function admin_order_box( $order ) {
		$lat = $order->get_meta( '_kp_lat' );
		$lng = $order->get_meta( '_kp_lng' );
		if ( ! $lat ) {
			return;
		}
		$note = $order->get_meta( '_kp_loc_note' );
		echo '<div class="kp-admin-loc"><h3>محل فروشگاه</h3>';
		echo '<iframe title="نقشه" src="' . esc_url( self::osm_embed( (float) $lat, (float) $lng ) ) . '" style="width:100%;height:180px;border:1px solid #ddd;border-radius:6px" loading="lazy"></iframe>';
		echo '<p>' . self::links( $lat, $lng ) . ' <code dir="ltr">' . esc_html( $lat . ', ' . $lng ) . '</code></p>'; // phpcs:ignore
		if ( $note ) {
			echo '<p><strong>نشانه:</strong> ' . esc_html( $note ) . '</p>';
		}
		echo '</div>';
	}

	public static function order_view_box( $order ) {
		$lat = $order->get_meta( '_kp_lat' );
		$lng = $order->get_meta( '_kp_lng' );
		if ( ! $lat ) {
			return;
		}
		echo '<section class="kp-order-loc"><h2>محل تحویل</h2>';
		echo '<iframe title="نقشهٔ محل تحویل" src="' . esc_url( self::osm_embed( (float) $lat, (float) $lng ) ) . '" loading="lazy"></iframe>';
		echo '<p>' . self::links( $lat, $lng ) . '</p></section>'; // phpcs:ignore
	}
}
