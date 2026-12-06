<?php
defined( 'ABSPATH' ) || exit;

/**
 * Store locator: retail customers see our nearby stores (to buy in person or pick up)
 * on the product page and, once they set their location on the checkout map, at checkout.
 *
 * Stores = branches the admin adds + colleague shops that (a) the colleague agreed to show
 * in "فروشگاه من" and (b) the admin approved. Only public fields ever leave the server.
 */
class KP_Stores {

	const OPT   = 'kp_stores_cfg';
	const CACHE = 'kp_stores_list';

	public static function config() {
		$c = get_option( self::OPT, array() );
		return wp_parse_args( is_array( $c ) ? $c : array(), array(
			'mode'     => 'retail', // off | retail (non-colleagues) | all
			'radius'   => 15,
			'max'      => 6,
			'pickup'   => 1,
			'branches' => array(),
		) );
	}

	/* ---------- pure helpers (unit-tested) ---------- */

	/** Great-circle distance in km. */
	public static function distance( $lat1, $lng1, $lat2, $lng2 ) {
		$r  = 6371.0;
		$dl = deg2rad( $lat2 - $lat1 );
		$dg = deg2rad( $lng2 - $lng1 );
		$a  = sin( $dl / 2 ) ** 2 + cos( deg2rad( $lat1 ) ) * cos( deg2rad( $lat2 ) ) * sin( $dg / 2 ) ** 2;
		return 2 * $r * atan2( sqrt( $a ), sqrt( 1 - $a ) );
	}

	/** Stores within $radius km of a point, nearest first, at most $max; each gets 'km'. */
	public static function nearest( array $stores, $lat, $lng, $radius, $max ) {
		$out = array();
		foreach ( $stores as $s ) {
			$d = self::distance( (float) $lat, (float) $lng, (float) $s['lat'], (float) $s['lng'] );
			if ( $d <= $radius ) {
				$s['km'] = round( $d, 1 );
				$out[]   = $s;
			}
		}
		usort( $out, function ( $a, $b ) { return $a['km'] <=> $b['km']; } );
		return array_slice( $out, 0, max( 1, (int) $max ) );
	}

	/* ---------- data ---------- */

	/** All listed stores (public fields only), cached. */
	public static function all() {
		$list = get_transient( self::CACHE );
		if ( false !== $list ) {
			return $list;
		}
		$list = array();
		foreach ( self::config()['branches'] as $i => $b ) {
			$list[] = array( 'id' => 'b' . $i, 'name' => $b['name'], 'address' => $b['address'], 'phone' => $b['phone'], 'hours' => $b['hours'], 'lat' => $b['lat'], 'lng' => $b['lng'], 'kind' => 'شعبه' );
		}
		$users = get_users( array(
			'meta_query' => array( // phpcs:ignore
				array( 'key' => 'kp_store_public', 'value' => '1' ),
				array( 'key' => 'kp_store_listed', 'value' => '1' ),
			),
			'fields'     => 'ID',
			'number'     => 500,
		) );
		foreach ( $users as $uid ) {
			$s = KP_Account::store( $uid );
			if ( '' === $s['name'] || '' === $s['lat'] ) {
				continue;
			}
			$list[] = array( 'id' => 'u' . $uid, 'name' => $s['name'], 'address' => trim( $s['city'] . ' ' . $s['address'] ), 'phone' => $s['phone'], 'hours' => $s['hours'], 'lat' => $s['lat'], 'lng' => $s['lng'], 'kind' => 'فروشگاه همکار' );
		}
		set_transient( self::CACHE, $list, HOUR_IN_SECONDS );
		return $list;
	}

	public static function find( $id ) {
		foreach ( self::all() as $s ) {
			if ( $s['id'] === $id ) {
				return $s;
			}
		}
		return null;
	}

	public static function flush() {
		delete_transient( self::CACHE );
	}

	public static function visible() {
		$m = self::config()['mode'];
		return 'all' === $m || ( 'retail' === $m && ! KP_Pricing::is_colleague() );
	}

	/* ---------- hooks ---------- */

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 62 );
		add_action( 'admin_post_kp_stores_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_kp_store_list', array( __CLASS__, 'handle_list' ) );
		add_action( 'wp_ajax_kp_nearby', array( __CLASS__, 'ajax_nearby' ) );
		add_action( 'wp_ajax_nopriv_kp_nearby', array( __CLASS__, 'ajax_nearby' ) );
		add_action( 'woocommerce_single_product_summary', array( __CLASS__, 'product_box' ), 45 );
		add_action( 'kp_after_map_picker', array( __CLASS__, 'checkout_list' ) );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_order' ), 30, 2 );
		add_action( 'woocommerce_admin_order_data_after_shipping_address', array( __CLASS__, 'admin_order' ), 20 );
		add_action( 'woocommerce_order_details_after_customer_details', array( __CLASS__, 'order_view' ), 20 );
		add_filter( 'woocommerce_email_order_meta_fields', array( __CLASS__, 'email_fields' ), 20, 3 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ), 20 );
		add_action( 'profile_update', array( __CLASS__, 'flush' ) );
		add_action( 'updated_user_meta', array( __CLASS__, 'meta_changed' ), 10, 3 );
		add_action( 'added_user_meta', array( __CLASS__, 'meta_changed' ), 10, 3 );
		add_action( 'deleted_user_meta', array( __CLASS__, 'meta_changed' ), 10, 3 );
	}

	public static function meta_changed( $mid, $uid, $key ) {
		if ( in_array( $key, array( 'kp_store', 'kp_store_public', 'kp_store_listed' ), true ) ) {
			self::flush();
		}
	}

	public static function assets() {
		if ( ! function_exists( 'is_product' ) || ! self::visible() || ! self::all() ) {
			return;
		}
		$product  = is_product();
		$checkout = is_checkout() && ! is_wc_endpoint_url();
		if ( ! $product && ! $checkout ) {
			return;
		}
		if ( $product ) {
			KP_Location::enqueue(); // Leaflet + kp.css + picker
		}
		wp_enqueue_script( 'kp-stores', KP_URL . 'assets/kp-stores.js', array(), KP_VERSION, true );
		wp_localize_script( 'kp-stores', 'KPStores', array(
			'ajax'   => admin_url( 'admin-ajax.php' ),
			'pickup' => (int) self::config()['pickup'],
			'radius' => (int) self::config()['radius'],
		) );
	}

	public static function ajax_nearby() {
		$p = KP_Location::clean( isset( $_REQUEST['lat'] ) ? wp_unslash( $_REQUEST['lat'] ) : '', isset( $_REQUEST['lng'] ) ? wp_unslash( $_REQUEST['lng'] ) : '' ); // phpcs:ignore
		if ( ! $p ) {
			wp_send_json_error( array( 'message' => 'موقعیت نامعتبر است.' ) );
		}
		$c   = self::config();
		$out = array();
		foreach ( self::nearest( self::all(), $p[0], $p[1], (float) $c['radius'], (int) $c['max'] ) as $s ) {
			$s['km_fa'] = KP_Jalali::fa( $s['km'] );
			$s['nav']   = array( 'neshan' => KP_Location::neshan_url( $s['lat'], $s['lng'] ), 'balad' => KP_Location::balad_url( $s['lat'], $s['lng'] ), 'google' => KP_Location::gmaps_url( $s['lat'], $s['lng'] ) );
			$out[]      = $s;
		}
		wp_send_json_success( array( 'stores' => $out ) );
	}

	/* ---------- front ---------- */

	public static function product_box() {
		if ( ! self::visible() || ! self::all() ) {
			return;
		}
		?>
		<div class="kp-nearby" data-context="product">
			<p class="kp-nearby__title">🏪 این کالا را حضوری از فروشگاه‌های نزدیک خود بخرید</p>
			<div class="kp-nearby__tools">
				<button type="button" class="button kp-nearby__locate">📍 فروشگاه‌های نزدیک من</button>
				<button type="button" class="kp-link kp-nearby__pick">انتخاب محل روی نقشه</button>
			</div>
			<div class="kp-nearby__map" hidden></div>
			<div class="kp-nearby__list" aria-live="polite"></div>
		</div>
		<?php
	}

	/** Under the checkout map: the stores near the chosen point, with an optional pickup choice. */
	public static function checkout_list() {
		if ( ! self::visible() || ! self::all() || ! is_checkout() ) {
			return;
		}
		echo '<div class="kp-nearby" data-context="checkout"><div class="kp-nearby__list" aria-live="polite"></div></div>';
	}

	public static function save_order( $order, $data ) {
		$id = isset( $_POST['kp_pickup_store'] ) ? sanitize_text_field( wp_unslash( $_POST['kp_pickup_store'] ) ) : ''; // phpcs:ignore
		if ( '' === $id || ! self::config()['pickup'] ) {
			return;
		}
		$s = self::find( $id );
		if ( $s ) {
			$order->update_meta_data( '_kp_pickup_store', array( 'id' => $s['id'], 'name' => $s['name'], 'address' => $s['address'], 'phone' => $s['phone'], 'lat' => $s['lat'], 'lng' => $s['lng'] ) );
		}
	}

	private static function pickup_of( $order ) {
		$s = $order->get_meta( '_kp_pickup_store' );
		return is_array( $s ) && ! empty( $s['name'] ) ? $s : null;
	}

	public static function admin_order( $order ) {
		$s = self::pickup_of( $order );
		if ( $s ) {
			echo '<div class="kp-admin-loc"><h3>تحویل حضوری</h3><p><strong>' . esc_html( $s['name'] ) . '</strong><br>' . esc_html( $s['address'] ) . '<br><span dir="ltr">' . esc_html( $s['phone'] ) . '</span></p></div>';
		}
	}

	public static function order_view( $order ) {
		$s = self::pickup_of( $order );
		if ( $s ) {
			echo '<section class="kp-order-loc"><h2>تحویل حضوری از فروشگاه</h2><p><strong>' . esc_html( $s['name'] ) . '</strong><br>' . esc_html( $s['address'] ) . '</p>';
			if ( $s['phone'] ) {
				echo '<p><a href="tel:' . esc_attr( $s['phone'] ) . '">📞 ' . esc_html( $s['phone'] ) . '</a></p>';
			}
			echo '<p><a target="_blank" rel="noopener" href="' . esc_url( KP_Location::neshan_url( $s['lat'], $s['lng'] ) ) . '">مسیریابی با نشان</a></p></section>';
		}
	}

	public static function email_fields( $fields, $sent_to_admin, $order ) {
		$s = self::pickup_of( $order );
		if ( $s ) {
			$fields['kp_pickup'] = array( 'label' => 'تحویل حضوری از', 'value' => $s['name'] . ' — ' . $s['address'] . ( $s['phone'] ? ' — ' . $s['phone'] : '' ) );
		}
		return $fields;
	}

	/* ---------- admin ---------- */

	public static function menu() {
		add_submenu_page( KP_Admin::PARENT, 'فروشگاه‌های ما', 'فروشگاه‌های ما', 'manage_woocommerce', 'kp-stores', array( __CLASS__, 'render' ) );
	}

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$c     = self::config();
		$users = get_users( array( 'meta_key' => 'kp_store_public', 'meta_value' => '1', 'number' => 500 ) ); // phpcs:ignore
		?>
		<div class="wrap" dir="rtl">
			<h1>فروشگاه‌های ما</h1>
			<?php if ( isset( $_GET['kp_done'] ) ) : // phpcs:ignore ?><div class="notice notice-success is-dismissible"><p>ذخیره شد.</p></div><?php endif; ?>
			<p>مشتری عادی در برگهٔ کالا و پس از انتخاب محل روی نقشهٔ تسویه، نزدیک‌ترین فروشگاه‌ها را برای خرید حضوری یا تحویل می‌بیند.</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="kp_stores_save">
				<?php wp_nonce_field( 'kp_stores_save' ); ?>
				<table class="form-table">
					<tr><th>نمایش به</th><td><select name="mode">
						<option value="retail" <?php selected( $c['mode'], 'retail' ); ?>>مشتریان عادی (نه همکاران)</option>
						<option value="all" <?php selected( $c['mode'], 'all' ); ?>>همه</option>
						<option value="off" <?php selected( $c['mode'], 'off' ); ?>>خاموش</option>
					</select></td></tr>
					<tr><th>شعاع جست‌وجو (کیلومتر)</th><td><input type="number" name="radius" min="1" max="200" value="<?php echo (int) $c['radius']; ?>"></td></tr>
					<tr><th>بیشینهٔ نتیجه</th><td><input type="number" name="max" min="1" max="20" value="<?php echo (int) $c['max']; ?>"></td></tr>
					<tr><th>تحویل حضوری</th><td><label><input type="checkbox" name="pickup" value="1" <?php checked( $c['pickup'] ); ?>> مشتری در تسویه بتواند «تحویل از این فروشگاه» را برگزیند</label>
						<p class="description">برای هزینهٔ ارسال صفر، روش ارسال «تحویل حضوری» ووکامرس را هم در منطقهٔ ارسال فعال کنید.</p></td></tr>
				</table>
				<h2>شعبه‌ها</h2>
				<table class="widefat striped" style="max-width:1100px">
					<thead><tr><th>نام</th><th>نشانی</th><th>تلفن</th><th>ساعت کاری</th><th>عرض</th><th>طول</th><th>حذف</th></tr></thead>
					<tbody>
					<?php foreach ( $c['branches'] as $i => $b ) : ?>
						<tr>
							<td><input type="text" name="branches[<?php echo (int) $i; ?>][name]" value="<?php echo esc_attr( $b['name'] ); ?>"></td>
							<td><input type="text" name="branches[<?php echo (int) $i; ?>][address]" value="<?php echo esc_attr( $b['address'] ); ?>" style="width:100%"></td>
							<td><input type="text" name="branches[<?php echo (int) $i; ?>][phone]" value="<?php echo esc_attr( $b['phone'] ); ?>" dir="ltr" size="12"></td>
							<td><input type="text" name="branches[<?php echo (int) $i; ?>][hours]" value="<?php echo esc_attr( $b['hours'] ); ?>"></td>
							<td><input type="text" name="branches[<?php echo (int) $i; ?>][lat]" value="<?php echo esc_attr( $b['lat'] ); ?>" dir="ltr" size="9"></td>
							<td><input type="text" name="branches[<?php echo (int) $i; ?>][lng]" value="<?php echo esc_attr( $b['lng'] ); ?>" dir="ltr" size="9"></td>
							<td><input type="checkbox" name="branches[<?php echo (int) $i; ?>][del]" value="1"></td>
						</tr>
					<?php endforeach; ?>
					<tr>
						<td><input type="text" name="branches[new][name]" placeholder="شعبهٔ تازه"></td>
						<td><input type="text" name="branches[new][address]" style="width:100%"></td>
						<td><input type="text" name="branches[new][phone]" dir="ltr" size="12"></td>
						<td><input type="text" name="branches[new][hours]"></td>
						<td><input type="text" name="branches[new][lat]" dir="ltr" size="9" placeholder="35.70"></td>
						<td><input type="text" name="branches[new][lng]" dir="ltr" size="9" placeholder="51.40"></td>
						<td></td>
					</tr>
					</tbody>
				</table>
				<p class="description">عرض و طول را از گوگل‌مپ یا نشان (کلیک راست روی محل) بردارید.</p>
				<?php submit_button( 'ذخیره' ); ?>
			</form>

			<h2>فروشگاه‌های همکاران</h2>
			<p>همکارانی که در «فروشگاه من» نمایش فروشگاهشان به مشتریان را پذیرفته‌اند. پس از تأیید شما نمایش داده می‌شوند.</p>
			<table class="widefat striped" style="max-width:1100px">
				<thead><tr><th>فروشگاه</th><th>نشانی</th><th>محل</th><th>وضعیت</th><th></th></tr></thead>
				<tbody>
				<?php if ( ! $users ) : ?><tr><td colspan="5">هنوز همکاری درخواست نمایش نداده است.</td></tr><?php endif; ?>
				<?php foreach ( $users as $u ) :
					$s      = KP_Account::store( $u->ID );
					$listed = '1' === get_user_meta( $u->ID, 'kp_store_listed', true );
					?>
					<tr>
						<td><strong><?php echo esc_html( '' !== $s['name'] ? $s['name'] : $u->display_name ); ?></strong><br><small dir="ltr"><?php echo esc_html( $s['phone'] ); ?></small></td>
						<td><?php echo esc_html( trim( $s['city'] . ' ' . $s['address'] ) ); ?></td>
						<td><?php echo $s['lat'] ? '<a target="_blank" rel="noopener" href="' . esc_url( KP_Location::gmaps_url( $s['lat'], $s['lng'] ) ) . '">نقشه</a>' : '<span style="color:#b32d2e">محل ندارد</span>'; ?></td>
						<td><?php echo $listed ? '<span style="color:#00631d">نمایش داده می‌شود</span>' : 'در انتظار تأیید'; ?></td>
						<td><a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=kp_store_list&user=' . $u->ID . '&on=' . ( $listed ? 0 : 1 ) ), 'kp_store_list_' . $u->ID ) ); ?>"><?php echo $listed ? 'پنهان کن' : 'تأیید و نمایش'; ?></a></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	public static function handle_save() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'kp_stores_save' );
		$in = wp_unslash( $_POST ); // phpcs:ignore
		$c  = self::config();
		$c['mode']   = isset( $in['mode'] ) && in_array( $in['mode'], array( 'off', 'retail', 'all' ), true ) ? $in['mode'] : 'retail';
		$c['radius'] = max( 1, min( 200, (int) ( isset( $in['radius'] ) ? $in['radius'] : 15 ) ) );
		$c['max']    = max( 1, min( 20, (int) ( isset( $in['max'] ) ? $in['max'] : 6 ) ) );
		$c['pickup'] = empty( $in['pickup'] ) ? 0 : 1;
		$branches    = array();
		foreach ( (array) ( isset( $in['branches'] ) ? $in['branches'] : array() ) as $b ) {
			if ( ! is_array( $b ) || ! empty( $b['del'] ) ) {
				continue;
			}
			$name = sanitize_text_field( isset( $b['name'] ) ? $b['name'] : '' );
			$p    = KP_Location::clean( isset( $b['lat'] ) ? $b['lat'] : '', isset( $b['lng'] ) ? $b['lng'] : '' );
			if ( '' === $name || ! $p ) {
				continue;
			}
			$branches[] = array(
				'name'    => $name,
				'address' => sanitize_text_field( isset( $b['address'] ) ? $b['address'] : '' ),
				'phone'   => preg_replace( '/[^0-9+]/', '', KP_Auth::normalize_digits( isset( $b['phone'] ) ? $b['phone'] : '' ) ),
				'hours'   => sanitize_text_field( isset( $b['hours'] ) ? $b['hours'] : '' ),
				'lat'     => $p[0],
				'lng'     => $p[1],
			);
		}
		$c['branches'] = $branches;
		update_option( self::OPT, $c, false );
		self::flush();
		wp_safe_redirect( admin_url( 'admin.php?page=kp-stores&kp_done=1' ) );
		exit;
	}

	public static function handle_list() {
		$uid = isset( $_GET['user'] ) ? (int) $_GET['user'] : 0; // phpcs:ignore
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'kp_store_list_' . $uid );
		if ( ! empty( $_GET['on'] ) ) { // phpcs:ignore
			update_user_meta( $uid, 'kp_store_listed', '1' );
		} else {
			delete_user_meta( $uid, 'kp_store_listed' );
		}
		self::flush();
		wp_safe_redirect( admin_url( 'admin.php?page=kp-stores&kp_done=1' ) );
		exit;
	}
}
