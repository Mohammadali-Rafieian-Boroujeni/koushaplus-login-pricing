<?php
defined( 'ABSPATH' ) || exit;

/**
 * "حساب من" for shops: a dashboard that answers "where is my order, what do I owe,
 * when is my next cheque due, and how do I reorder" — plus cheques, cheque inquiry
 * and the store profile (with its map location).
 */
class KP_Account {

	const EP_CHEQUES = 'kp-cheques';
	const EP_INQUIRY = 'kp-inquiry';
	const EP_STORE   = 'kp-store';

	public static function endpoints() {
		return array( self::EP_CHEQUES, self::EP_INQUIRY, self::EP_STORE, KP_Marketer::EP, KP_Supervisor::EP, KP_Wallet::EP );
	}

	public static function init() {
		add_action( 'init', array( __CLASS__, 'add_endpoints' ) );
		add_filter( 'woocommerce_get_query_vars', array( __CLASS__, 'query_vars' ) );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'menu' ), 20 );
		add_filter( 'woocommerce_endpoint_' . self::EP_CHEQUES . '_title', function () { return KP_Credit::is_tab() ? 'خرید اعتباری' : 'چک و اعتبار'; } );
		add_filter( 'woocommerce_endpoint_' . self::EP_INQUIRY . '_title', function () { return 'استعلام چک'; } );
		add_filter( 'woocommerce_endpoint_' . self::EP_STORE . '_title', function () { return 'فروشگاه من'; } );
		add_action( 'woocommerce_account_' . self::EP_CHEQUES . '_endpoint', array( __CLASS__, 'page_cheques' ) );
		add_action( 'woocommerce_account_' . self::EP_INQUIRY . '_endpoint', array( __CLASS__, 'page_inquiry' ) );
		add_action( 'woocommerce_account_' . self::EP_STORE . '_endpoint', array( __CLASS__, 'page_store' ) );
		add_action( 'woocommerce_account_dashboard', array( __CLASS__, 'dashboard' ), 5 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );

		add_action( 'template_redirect', array( __CLASS__, 'save_store' ) );
		add_action( 'admin_post_kp_cheque_image', array( __CLASS__, 'upload_image' ) );
		add_action( 'wp_ajax_kp_cheque_image_view', array( __CLASS__, 'view_image' ) );

		// Clean dashboard: no WooCommerce greeting text on top, no theme icon grid at the bottom.
		add_filter( 'wc_get_template', array( __CLASS__, 'dashboard_template' ), 20, 2 );
		add_action( 'wp', array( __CLASS__, 'strip_theme_extras' ), 20 );
		add_action( 'wp_head', array( __CLASS__, 'hide_theme_extras_css' ), 99 );

		// Reorder any order a shop placed, not only completed ones.
		add_filter( 'woocommerce_valid_order_statuses_for_order_again', array( __CLASS__, 'order_again_statuses' ) );
		add_filter( 'woocommerce_my_account_my_orders_actions', array( __CLASS__, 'order_actions' ), 10, 2 );
	}

	/* ---------- theme extras (WoodMart and others) ---------- */

	private static function clean() {
		return (bool) KP_Settings::get( 'clean_account' );
	}

	/** Use the plugin's hook-only dashboard instead of WooCommerce's greeting paragraph. */
	public static function dashboard_template( $template, $name ) {
		if ( 'myaccount/dashboard.php' === $name && self::clean() && is_user_logged_in() ) {
			return KP_PATH . 'templates/myaccount-dashboard.php';
		}
		return $template;
	}

	/** WoodMart adds an icon grid of the account menu under the dashboard (also via its layout builder). */
	public static function strip_theme_extras() {
		if ( ! self::clean() || ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
			return;
		}
		remove_action( 'woocommerce_account_dashboard', 'woodmart_my_account_links', 10 );
		if ( function_exists( 'woodmart_my_account_links' ) ) {
			add_filter( 'woodmart_option', array( __CLASS__, 'woodmart_option' ), 10, 2 );
		}
	}

	/** Keeps WoodMart's "my account links" option off on account pages, whatever the theme settings say. */
	public static function woodmart_option( $value, $slug ) {
		return 'my_account_links' === $slug ? false : $value;
	}

	/** Belt and braces for themes that print the grid from their own templates. */
	public static function hide_theme_extras_css() {
		if ( self::clean() && function_exists( 'is_account_page' ) && is_account_page() && is_user_logged_in() ) {
			echo '<style id="kp-clean-account">.woocommerce-MyAccount-content .wd-my-account-links{display:none!important}</style>';
		}
	}

	public static function add_endpoints() {
		foreach ( self::endpoints() as $ep ) {
			add_rewrite_endpoint( $ep, EP_ROOT | EP_PAGES );
		}
		add_action( 'wp_loaded', array( __CLASS__, 'maybe_flush' ) );
	}

	/** New endpoints need fresh rewrite rules once per plugin version (after every init hook ran). */
	public static function maybe_flush() {
		if ( get_option( 'kp_rewrite_ver' ) !== KP_VERSION ) {
			flush_rewrite_rules( false );
			update_option( 'kp_rewrite_ver', KP_VERSION );
		}
	}

	public static function query_vars( $vars ) {
		foreach ( self::endpoints() as $ep ) {
			$vars[ $ep ] = $ep;
		}
		return $vars;
	}

	public static function menu( $items ) {
		$out = array();
		foreach ( $items as $k => $label ) {
			if ( 'downloads' === $k ) {
				continue; // a distributor sells no downloads
			}
			if ( 'dashboard' === $k ) {
				$label = 'پیشخوان';
			}
			$out[ $k ] = $label;
			if ( 'orders' === $k ) {
				if ( KP_Pricing::is_colleague() || self::has_cheques() ) {
					$out[ self::EP_CHEQUES ] = 'چک و اعتبار';
				}
				$out[ self::EP_INQUIRY ] = 'استعلام چک';
				$out[ self::EP_STORE ]   = 'فروشگاه من';
			}
		}
		return $out;
	}

	private static function has_cheques() {
		$t = KP_Cheques::totals( get_current_user_id() );
		return ! empty( $t );
	}

	public static function assets() {
		if ( ! function_exists( 'is_account_page' ) || ! is_account_page() || ! is_user_logged_in() ) {
			return;
		}
		wp_enqueue_style( 'kp-login', KP_URL . 'assets/kp.css', array(), KP_VERSION );
		wp_enqueue_script( 'kp-account', KP_URL . 'assets/kp-account.js', array(), KP_VERSION, true );
		wp_localize_script( 'kp-account', 'KPAcc', array(
			'ajax'  => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'kp_account' ),
		) );
		if ( is_wc_endpoint_url( self::EP_CHEQUES ) && KP_Credit::is_tab() ) {
			$cfg = KP_Credit::cfg();
			wp_enqueue_script( 'kp-credit', KP_URL . 'assets/kp-credit.js', array(), KP_VERSION, true );
			wp_localize_script( 'kp-credit', 'KPCredit', array(
				'ajax'     => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'kp_credit' ),
				'ratio'    => $cfg['ratio'],
				'currency' => KP_Credit::currency_word(),
				'banks'    => KP_Cheques::banks(),
			) );
		}
		if ( is_wc_endpoint_url( self::EP_STORE ) && 'off' !== KP_Settings::get( 'map_mode' ) ) {
			KP_Location::enqueue();
		}
	}

	/* ---------- store profile ---------- */

	public static function store( $user_id ) {
		$s = get_user_meta( $user_id, 'kp_store', true );
		return wp_parse_args( is_array( $s ) ? $s : array(), array(
			'name'     => '',
			'owner'    => '',
			'nid'      => '',
			'eco'      => '',
			'phone'    => '',
			'city'     => '',
			'address'  => '',
			'postcode' => '',
			'hours'    => '',
			'lat'      => '',
			'lng'      => '',
			'note'     => '',
		) );
	}

	/** 0..100 — how much of the store profile is filled in. */
	public static function completeness( array $s ) {
		$keys = array( 'name', 'owner', 'phone', 'city', 'address', 'lat' );
		$done = 0;
		foreach ( $keys as $k ) {
			if ( '' !== (string) $s[ $k ] ) {
				$done++;
			}
		}
		return (int) round( 100 * $done / count( $keys ) );
	}

	public static function save_store() {
		if ( empty( $_POST['kp_store_nonce'] ) || ! is_user_logged_in() ) { // phpcs:ignore
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( $_POST['kp_store_nonce'] ), 'kp_store' ) ) { // phpcs:ignore
			wc_add_notice( 'نشست منقضی شده است. دوباره بیازمایید.', 'error' );
			return;
		}
		$uid = get_current_user_id();
		$in  = wp_unslash( $_POST ); // phpcs:ignore
		$f   = function ( $k ) use ( $in ) {
			return isset( $in[ 'kp_' . $k ] ) ? sanitize_text_field( KP_Auth::normalize_digits( $in[ 'kp_' . $k ] ) ) : '';
		};
		$s = self::store( $uid );
		foreach ( array( 'name', 'owner', 'eco', 'city', 'hours', 'note' ) as $k ) {
			$s[ $k ] = $f( $k );
		}
		$s['address']  = isset( $in['kp_address'] ) ? sanitize_textarea_field( $in['kp_address'] ) : '';
		$s['phone']    = preg_replace( '/[^0-9]/', '', $f( 'phone' ) );
		$s['postcode'] = preg_replace( '/\D/', '', $f( 'postcode' ) );
		$nid           = KP_Cheques::digits( $f( 'nid' ) );
		$errors        = array();
		if ( '' === $s['name'] ) {
			$errors[] = 'نام فروشگاه را بنویسید.';
		}
		if ( '' !== $nid && ! KP_Cheques::valid_national_id( $nid ) ) {
			$errors[] = 'کد ملی / شناسهٔ ملی درست نیست.';
		} else {
			$s['nid'] = $nid;
		}
		if ( '' !== $s['postcode'] && 10 !== strlen( $s['postcode'] ) ) {
			$errors[] = 'کد پستی باید ۱۰ رقم باشد.';
		}
		$p = KP_Location::clean( isset( $in['kp_lat'] ) ? $in['kp_lat'] : '', isset( $in['kp_lng'] ) ? $in['kp_lng'] : '' );
		$s['lat'] = $p ? $p[0] : '';
		$s['lng'] = $p ? $p[1] : '';
		$s['note'] = isset( $in['kp_loc_note'] ) ? sanitize_text_field( $in['kp_loc_note'] ) : $s['note'];

		if ( $errors ) {
			foreach ( $errors as $e ) {
				wc_add_notice( $e, 'error' );
			}
			return;
		}
		update_user_meta( $uid, 'kp_store', $s );
		if ( KP_Pricing::is_colleague() ) {
			if ( ! empty( $in['kp_public'] ) ) {
				update_user_meta( $uid, 'kp_store_public', '1' );
			} else {
				delete_user_meta( $uid, 'kp_store_public' );
			}
		}

		// Keep WooCommerce billing in step so checkout is pre-filled.
		$map = array( 'billing_company' => 'name', 'billing_city' => 'city', 'billing_address_1' => 'address', 'billing_postcode' => 'postcode' );
		foreach ( $map as $meta => $k ) {
			if ( '' !== $s[ $k ] ) {
				update_user_meta( $uid, $meta, $s[ $k ] );
			}
		}
		if ( '' !== $s['owner'] && ! get_user_meta( $uid, 'billing_first_name', true ) ) {
			update_user_meta( $uid, 'billing_first_name', $s['owner'] );
		}
		wc_add_notice( 'مشخصات فروشگاه ذخیره شد.', 'success' );
		wp_safe_redirect( wc_get_account_endpoint_url( self::EP_STORE ) );
		exit;
	}

	public static function page_store() {
		$s   = self::store( get_current_user_id() );
		$pct = self::completeness( $s );
		?>
		<div class="kp-acc">
			<?php if ( isset( $_GET['kp_req'] ) && 'pending' === KP_Colleague_Request::status( get_current_user_id() ) ) : // phpcs:ignore ?>
				<div class="kp-alert kp-alert--ok">✓ درخواست همکاری شما ثبت شد. با تکمیل مشخصات فروشگاه و محل آن روی نقشه، تأیید سریع‌تر انجام می‌شود.</div>
			<?php endif; ?>
			<div class="kp-progress-card">
				<div class="kp-progress-card__text">تکمیل پروفایل فروشگاه: <b><?php echo esc_html( KP_Jalali::fa( $pct ) ); ?>٪</b>
					<?php if ( $pct < 100 ) : ?><small>پروفایل کامل یعنی ارسال سریع‌تر و تسویهٔ بی‌دردسرتر.</small><?php endif; ?></div>
				<div class="kp-bar"><span style="width:<?php echo (int) $pct; ?>%"></span></div>
			</div>
			<form method="post" class="kp-form">
				<?php wp_nonce_field( 'kp_store', 'kp_store_nonce' ); ?>
				<fieldset><legend>مشخصات فروشگاه</legend>
					<div class="kp-grid">
						<p><label>نام فروشگاه <span class="required">*</span></label><input type="text" name="kp_name" value="<?php echo esc_attr( $s['name'] ); ?>" required></p>
						<p><label>نام مالک / مدیر</label><input type="text" name="kp_owner" value="<?php echo esc_attr( $s['owner'] ); ?>"></p>
						<p><label>کد ملی / شناسهٔ ملی</label><input type="text" name="kp_nid" value="<?php echo esc_attr( $s['nid'] ); ?>" inputmode="numeric" dir="ltr"></p>
						<p><label>کد اقتصادی (اختیاری)</label><input type="text" name="kp_eco" value="<?php echo esc_attr( $s['eco'] ); ?>" inputmode="numeric" dir="ltr"></p>
						<p><label>تلفن فروشگاه</label><input type="tel" name="kp_phone" value="<?php echo esc_attr( $s['phone'] ); ?>" dir="ltr"></p>
						<p><label>ساعت کاری / تحویل</label><input type="text" name="kp_hours" value="<?php echo esc_attr( $s['hours'] ); ?>" placeholder="مثلاً ۹ تا ۱۳ و ۱۷ تا ۲۱"></p>
						<p><label>شهر</label><input type="text" name="kp_city" value="<?php echo esc_attr( $s['city'] ); ?>"></p>
						<p><label>کد پستی</label><input type="text" name="kp_postcode" value="<?php echo esc_attr( $s['postcode'] ); ?>" inputmode="numeric" dir="ltr" maxlength="10"></p>
						<p class="kp-grid__full"><label>نشانی</label><textarea name="kp_address" rows="2"><?php echo esc_textarea( $s['address'] ); ?></textarea></p>
						<?php if ( KP_Pricing::is_colleague() ) : $listed = '1' === get_user_meta( get_current_user_id(), 'kp_store_listed', true ); ?>
							<p class="kp-grid__full"><label style="font-weight:400"><input type="checkbox" name="kp_public" value="1" <?php checked( '1' === get_user_meta( get_current_user_id(), 'kp_store_public', true ) ); ?>>
								فروشگاه من به مشتریان نزدیک برای خرید حضوری معرفی شود (نام، نشانی، تلفن و ساعت کاری نمایش داده می‌شود)</label>
								<small class="kp-muted"><?php echo $listed ? '✓ فروشگاه شما اکنون به مشتریان نمایش داده می‌شود.' : 'پس از تأیید مدیر نمایش داده می‌شود. محل فروشگاه روی نقشه لازم است.'; ?></small></p>
						<?php endif; ?>
					</div>
				</fieldset>
				<?php if ( 'off' !== KP_Settings::get( 'map_mode' ) ) : ?>
					<fieldset><legend>محل فروشگاه</legend>
						<?php KP_Location::picker( $s['lat'], $s['lng'], $s['note'], false ); ?>
					</fieldset>
				<?php endif; ?>
				<p><button type="submit" class="button kp-btn-primary">ذخیرهٔ مشخصات</button></p>
			</form>
		</div>
		<?php
	}

	/* ---------- dashboard ---------- */

	private static function greeting() {
		$h = (int) current_time( 'G' );
		if ( $h < 5 ) {
			return 'شب بخیر';
		}
		if ( $h < 12 ) {
			return 'صبح بخیر';
		}
		if ( $h < 17 ) {
			return 'روز بخیر';
		}
		return 'عصر بخیر';
	}

	/** Customer-facing progress steps for a WooCommerce order status. */
	public static function order_steps( $status ) {
		$steps = array( 'ثبت سپارش', 'بررسی و تأیید', 'آماده‌سازی', 'ارسال', 'تحویل' );
		$map   = array(
			'pending'    => 0,
			'on-hold'    => 1,
			'processing' => 2,
			'shipped'    => 3,
			'completed'  => 4,
		);
		return array( $steps, isset( $map[ $status ] ) ? $map[ $status ] : -1 );
	}

	/** Products this customer buys most, from their recent orders (cached 1h). */
	public static function frequent_products( $user_id, $limit = 8 ) {
		$key = 'kp_freq_' . $user_id;
		$ids = get_transient( $key );
		if ( false === $ids ) {
			$count  = array();
			$orders = wc_get_orders( array( 'customer_id' => $user_id, 'limit' => 25, 'status' => array( 'completed', 'processing', 'on-hold' ), 'orderby' => 'date', 'order' => 'DESC' ) );
			foreach ( $orders as $o ) {
				foreach ( $o->get_items() as $item ) {
					if ( $item->get_meta( '_kp_offer' ) ) {
						continue; // free offer lines are not what the shop "buys"
					}
					$pid           =$item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
					$count[ $pid ] = ( isset( $count[ $pid ] ) ? $count[ $pid ] : 0 ) + 1;
				}
			}
			arsort( $count );
			$ids = array_slice( array_keys( $count ), 0, $limit );
			set_transient( $key, $ids, HOUR_IN_SECONDS );
		}
		$out = array();
		foreach ( (array) $ids as $id ) {
			$p = wc_get_product( $id );
			if ( $p && $p->is_purchasable() && $p->is_in_stock() ) {
				$out[] = $p;
			}
		}
		return $out;
	}

	public static function dashboard() {
		$uid    = get_current_user_id();
		$user   = wp_get_current_user();
		$store  = self::store( $uid );
		$coll   = KP_Pricing::is_colleague();
		$s      = KP_Settings::all();
		$name   = '' !== $store['name'] ? $store['name'] : ( $user->first_name ? $user->first_name : $user->display_name );

		// This month's purchases and lifetime savings.
		$tz     = wp_timezone();
		$now    = new DateTimeImmutable( 'now', $tz );
		list( $jy, $jm ) = KP_Jalali::gregorian_to_jalali( (int) $now->format( 'Y' ), (int) $now->format( 'n' ), (int) $now->format( 'j' ) );
		$m_from = KP_Jalali::parse( sprintf( '%04d/%02d/01', $jy, $jm ) );
		$orders = wc_get_orders( array( 'customer_id' => $uid, 'limit' => 100, 'status' => array( 'completed', 'processing', 'on-hold' ), 'orderby' => 'date', 'order' => 'DESC' ) );
		$month  = 0.0;
		$saved  = 0.0;
		foreach ( $orders as $o ) {
			if ( KP_Wallet::is_topup( $o ) ) {
				continue; // a wallet top-up is not a purchase
			}
			$saved += (float) $o->get_meta( '_kp_savings' );
			if ( $o->get_date_created() && $o->get_date_created()->date( 'Y-m-d' ) >= $m_from ) {
				$month += (float) $o->get_total() + (float) $o->get_meta( KP_Wallet::USED );
			}
		}
		$last = null;
		foreach ( wc_get_orders( array( 'customer_id' => $uid, 'limit' => 6, 'orderby' => 'date', 'order' => 'DESC' ) ) as $o ) {
			if ( ! KP_Wallet::is_topup( $o ) ) {
				$last = $o; // latest real purchase (wallet top-ups are not orders to track or repeat)
				break;
			}
		}

		// Cheques.
		$cheques = KP_Cheques::for_user( $uid );
		$open    = array();
		$bounced = array();
		foreach ( $cheques as $c ) {
			if ( in_array( $c->status, array( 'pending', 'received', 'confirmed', 'deposited' ), true ) ) {
				$open[] = $c;
			} elseif ( 'bounced' === $c->status ) {
				$bounced[] = $c;
			}
		}
		usort( $open, function ( $a, $b ) { return strcmp( $a->due_date, $b->due_date ); } );
		$open_sum = array_sum( wp_list_pluck( $open, 'amount' ) );
		$next     = $open ? $open[0] : null;
		$limit    = KP_Cheques::credit_limit( $uid );
		$used     = KP_Cheques::credit_used( $uid );
		$pct      = self::completeness( $store );
		?>
		<div class="kp-acc kp-dash">
			<section class="kp-hero">
				<div>
					<p class="kp-hero__hi"><?php echo esc_html( self::greeting() ); ?>،</p>
					<h2 class="kp-hero__name"><?php echo esc_html( $name ); ?></h2>
					<?php if ( $coll ) : ?><span class="kp-chip kp-chip--gold">★ همکار — قیمت ویژهٔ عمده</span><?php endif; ?>
				</div>
				<div class="kp-hero__actions">
					<a class="kp-btn-primary" href="<?php echo esc_url( wc_get_page_permalink( 'shop' ) ); ?>">🛒 سفارش تازه</a>
					<?php if ( $last ) : ?><a class="kp-btn-ghost" href="<?php echo esc_url( $last->get_view_order_url() ); ?>">آخرین سپارش</a><?php endif; ?>
				</div>
			</section>

			<?php if ( $bounced ) : ?>
				<div class="kp-alert kp-alert--danger">⚠️ <?php echo esc_html( KP_Jalali::fa( count( $bounced ) ) ); ?> فقره چک برگشتی دارید. برای جلوگیری از توقف اعتبار، هرچه زودتر با پشتیبانی هماهنگ کنید.
					<a href="<?php echo esc_url( wc_get_account_endpoint_url( self::EP_CHEQUES ) ); ?>">مشاهده</a></div>
			<?php endif; ?>
			<?php if ( $next && KP_Cheques::days_left( $next->due_date ) <= 7 ) : $dl = KP_Cheques::days_left( $next->due_date ); ?>
				<div class="kp-alert kp-alert--warn">⏰ سررسید چک <?php echo wp_kses_post( wc_price( $next->amount ) ); ?>
					<?php echo $dl > 0 ? esc_html( KP_Jalali::fa( $dl ) . ' روز دیگر' ) : ( 0 === $dl ? 'امروز' : esc_html( KP_Jalali::fa( -$dl ) . ' روز گذشته' ) ); ?>
					است (<?php echo esc_html( KP_Jalali::from_ymd( $next->due_date ) ); ?>). لطفاً موجودی حساب را تأمین کنید.</div>
			<?php endif; ?>

			<section class="kp-stats">
				<?php if ( KP_Wallet::for_user( $uid ) ) : ?>
					<a class="kp-stat kp-stat--wallet" href="<?php echo esc_url( KP_Wallet::url() ); ?>"><span class="kp-stat__label">👛 کیف پول</span><b class="kp-stat__value"><?php echo wp_kses_post( wc_price( KP_Wallet::balance( $uid ) ) ); ?></b><small>شارژ و گردش حساب ←</small></a>
				<?php endif; ?>
				<div class="kp-stat"><span class="kp-stat__label">خرید این ماه</span><b class="kp-stat__value"><?php echo wp_kses_post( wc_price( $month ) ); ?></b></div>
				<?php if ( $coll ) : ?>
					<div class="kp-stat kp-stat--green"><span class="kp-stat__label">صرفه‌جویی شما تاکنون</span><b class="kp-stat__value"><?php echo wp_kses_post( wc_price( $saved ) ); ?></b><small>با قیمت همکار و تخفیف تسویه</small></div>
					<div class="kp-stat"><span class="kp-stat__label">چک‌های در جریان</span><b class="kp-stat__value"><?php echo wp_kses_post( wc_price( $open_sum ) ); ?></b><small><?php echo esc_html( KP_Jalali::fa( count( $open ) ) ); ?> فقره</small></div>
					<div class="kp-stat"><span class="kp-stat__label">نزدیک‌ترین سررسید</span><b class="kp-stat__value"><?php echo $next ? esc_html( KP_Jalali::from_ymd( $next->due_date ) ) : '—'; ?></b><?php if ( $next ) : ?><small><?php echo wp_kses_post( wc_price( $next->amount ) ); ?></small><?php endif; ?></div>
				<?php else : ?>
					<div class="kp-stat"><span class="kp-stat__label">سپارش‌ها</span><b class="kp-stat__value"><?php echo esc_html( KP_Jalali::fa( count( $orders ) ) ); ?></b></div>
				<?php endif; ?>
			</section>

			<?php KP_Credit::dashboard_card( $uid ); ?>

			<?php if ( $last ) : list( $steps, $at ) = self::order_steps( $last->get_status() ); ?>
				<section class="kp-card">
					<div class="kp-card__head"><h3>سپارش <?php echo esc_html( KP_Jalali::fa( $last->get_order_number() ) ); ?></h3>
						<span><?php echo esc_html( wc_get_order_status_name( $last->get_status() ) ); ?> · <?php echo wp_kses_post( $last->get_formatted_order_total() ); ?></span></div>
					<?php if ( $at >= 0 ) : ?>
						<ol class="kp-steps">
							<?php foreach ( $steps as $i => $label ) : ?>
								<li class="<?php echo $i < $at ? 'is-done' : ( $i === $at ? 'is-current' : '' ); ?>"><span><?php echo esc_html( $label ); ?></span></li>
							<?php endforeach; ?>
						</ol>
					<?php endif; ?>
					<p class="kp-card__links"><a href="<?php echo esc_url( $last->get_view_order_url() ); ?>">جزئیات</a>
						<?php if ( in_array( $last->get_status(), self::order_again_statuses( array() ), true ) ) : ?>
							· <a href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'order_again', $last->get_id(), wc_get_cart_url() ), 'woocommerce-order_again' ) ); ?>">🔁 همین سپارش را دوباره بگذار</a>
						<?php endif; ?></p>
				</section>
			<?php endif; ?>

			<?php $freq = self::frequent_products( $uid ); if ( $freq ) : ?>
				<section class="kp-card">
					<div class="kp-card__head"><h3>خرید سریع — کالاهای همیشگی شما</h3></div>
					<ul class="kp-quick">
						<?php foreach ( $freq as $p ) : ?>
							<li>
								<a class="kp-quick__img" href="<?php echo esc_url( $p->get_permalink() ); ?>"><?php echo wp_kses_post( $p->get_image( 'woocommerce_thumbnail' ) ); ?></a>
								<a class="kp-quick__name" href="<?php echo esc_url( $p->get_permalink() ); ?>"><?php echo esc_html( $p->get_name() ); ?></a>
								<span class="kp-quick__price"><?php echo wp_kses_post( $p->get_price_html() ); ?></span>
								<a class="kp-quick__add" href="<?php echo esc_url( add_query_arg( 'add-to-cart', $p->get_id(), wc_get_cart_url() ) ); ?>" rel="nofollow">+ افزودن</a>
							</li>
						<?php endforeach; ?>
					</ul>
				</section>
			<?php endif; ?>

			<div class="kp-dash__cols">
				<?php if ( $pct < 100 ) : ?>
					<section class="kp-card kp-card--nudge">
						<h3>پروفایل فروشگاه <?php echo esc_html( KP_Jalali::fa( $pct ) ); ?>٪ کامل است</h3>
						<div class="kp-bar"><span style="width:<?php echo (int) $pct; ?>%"></span></div>
						<p class="kp-muted"><?php echo '' === $store['lat'] ? 'محل فروشگاه را روی نقشه مشخص کنید تا پخش‌کننده بی‌معطلی به در فروشگاه برسد.' : 'با تکمیل پروفایل، سپارش‌ها سریع‌تر تأیید می‌شوند.'; ?></p>
						<a class="kp-btn-ghost" href="<?php echo esc_url( wc_get_account_endpoint_url( self::EP_STORE ) ); ?>">تکمیل پروفایل</a>
					</section>
				<?php endif; ?>
				<section class="kp-card kp-card--tools">
					<h3>ابزارها</h3>
					<ul class="kp-tools">
						<?php if ( $coll ) : ?><li><a href="<?php echo esc_url( wc_get_account_endpoint_url( self::EP_CHEQUES ) ); ?>">🧾 چک‌های من</a></li>
							<li><a href="<?php echo esc_url( KP_Credit::url() ); ?>">💳 خرید اعتباری</a></li><?php endif; ?>
						<li><a href="<?php echo esc_url( wc_get_account_endpoint_url( self::EP_INQUIRY ) ); ?>">🔎 استعلام چک صیادی</a></li>
						<li><a href="<?php echo esc_url( wc_get_account_endpoint_url( 'orders' ) ); ?>">📦 همهٔ سپارش‌ها</a></li>
						<li><a href="<?php echo esc_url( wc_get_account_endpoint_url( self::EP_STORE ) ); ?>">🏪 فروشگاه من</a></li>
					</ul>
				</section>
				<?php if ( $s['support_phone'] || $s['support_whatsapp'] ) : ?>
					<section class="kp-card kp-card--support">
						<h3>پشتیبانی همکاران</h3>
						<p class="kp-muted">پرسشی دربارهٔ سپارش، قیمت یا چک دارید؟ ما پاسخگوییم.</p>
						<?php if ( $s['support_phone'] ) : ?><a class="kp-btn-ghost" href="tel:<?php echo esc_attr( $s['support_phone'] ); ?>">📞 تماس</a><?php endif; ?>
						<?php if ( $s['support_whatsapp'] ) : ?><a class="kp-btn-ghost" target="_blank" rel="noopener" href="https://wa.me/<?php echo esc_attr( $s['support_whatsapp'] ); ?>">💬 واتس‌اپ</a><?php endif; ?>
					</section>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/* ---------- cheques ---------- */

	public static function page_cheques() {
		if ( KP_Credit::is_tab() ) {
			KP_Credit::page();
			return;
		}
		$uid     = get_current_user_id();
		$cheques = KP_Cheques::for_user( $uid );
		$open    = array_filter( $cheques, function ( $c ) { return in_array( $c->status, KP_Cheques::open_statuses(), true ); } );
		$done    = array_filter( $cheques, function ( $c ) { return ! in_array( $c->status, KP_Cheques::open_statuses(), true ); } );
		usort( $open, function ( $a, $b ) { return strcmp( $a->due_date, $b->due_date ); } );
		$sum     = array_sum( wp_list_pluck( $open, 'amount' ) );
		echo '<div class="kp-acc">';
		if ( KP_Pricing::is_colleague() ) {
			KP_Credit::tabs( 'cheques' );
		}
		if ( ! $cheques ) {
			echo '<div class="kp-empty"><div class="kp-empty__icon" aria-hidden="true">🧾</div><p><b>هنوز چکی ثبت نکرده‌اید.</b></p><p class="kp-muted">هنگام تسویه، «تسویه با چک» را برگزینید و مشخصات چک را وارد کنید؛ وضعیت هر چک اینجا دیده می‌شود.</p>';
			if ( KP_Pricing::is_colleague() && ! KP_Cheques::credit_limit( $uid ) ) {
				echo '<p><a class="kp-btn-primary" href="' . esc_url( KP_Credit::url() ) . '">💳 درخواست خرید اعتباری</a></p>';
			}
			echo '</div></div>';
			return;
		}
		echo '<section class="kp-stats">';
		echo '<div class="kp-stat"><span class="kp-stat__label">در جریان</span><b class="kp-stat__value">' . wp_kses_post( wc_price( $sum ) ) . '</b><small>' . esc_html( KP_Jalali::fa( count( $open ) ) ) . ' فقره</small></div>';
		$cleared = array_filter( $cheques, function ( $c ) { return 'cleared' === $c->status; } );
		echo '<div class="kp-stat kp-stat--green"><span class="kp-stat__label">وصول‌شده</span><b class="kp-stat__value">' . esc_html( KP_Jalali::fa( count( $cleared ) ) ) . ' فقره</b><small>سپاس از خوش‌حسابی شما</small></div>';
		echo '</section>';

		if ( isset( $_GET['kp_img'] ) ) { // phpcs:ignore
			$ok = 'ok' === $_GET['kp_img']; // phpcs:ignore
			echo '<div class="kp-alert kp-alert--' . ( $ok ? 'ok' : 'danger' ) . '">' . ( $ok ? 'تصویر چک بارگذاری شد.' : 'بارگذاری ناموفق بود. فقط JPG، PNG یا PDF تا ۵ مگابایت.' ) . '</div>';
		}

		if ( $open ) {
			echo '<h3 class="kp-h">چک‌های در جریان</h3><div class="kp-cheque-list">';
			foreach ( $open as $c ) {
				self::cheque_card( $c );
			}
			echo '</div>';
		}
		if ( $done ) {
			echo '<details class="kp-history"><summary>سابقهٔ چک‌ها (' . esc_html( KP_Jalali::fa( count( $done ) ) ) . ')</summary><div class="kp-cheque-list">';
			foreach ( $done as $c ) {
				self::cheque_card( $c );
			}
			echo '</div></details>';
		}
		echo '</div>';
	}

	private static function cheque_card( $c ) {
		$dl   = KP_Cheques::days_left( $c->due_date );
		$live = in_array( $c->status, array( 'pending', 'received', 'confirmed', 'deposited' ), true );
		$hist = json_decode( (string) $c->history, true );
		$cls  = $live ? ( $dl < 0 ? 'is-overdue' : ( $dl <= 7 ? 'is-soon' : '' ) ) : '';
		?>
		<article class="kp-cheque <?php echo esc_attr( $cls ); ?>">
			<header>
				<b class="kp-cheque__amount"><?php echo wp_kses_post( wc_price( $c->amount ) ); ?></b>
				<?php echo KP_Cheques::badge( $c->status ); // phpcs:ignore ?>
			</header>
			<dl>
				<div><dt>سررسید</dt><dd><?php echo esc_html( KP_Jalali::from_ymd( $c->due_date ) ); ?>
					<?php if ( $live ) : ?><span class="kp-chip"><?php echo $dl > 0 ? esc_html( KP_Jalali::fa( $dl ) . ' روز مانده' ) : ( 0 === $dl ? 'امروز' : esc_html( KP_Jalali::fa( -$dl ) . ' روز گذشته' ) ); ?></span><?php endif; ?></dd></div>
				<div><dt>بانک</dt><dd><?php echo esc_html( $c->bank ); ?></dd></div>
				<div><dt>شناسهٔ صیادی</dt><dd dir="ltr"><?php echo esc_html( $c->sayad_id ); ?></dd></div>
				<div><dt>سپارش</dt><dd><?php $o = wc_get_order( $c->order_id ); echo $o ? '<a href="' . esc_url( $o->get_view_order_url() ) . '">' . esc_html( KP_Jalali::fa( $o->get_order_number() ) ) . '</a>' : '—'; ?></dd></div>
			</dl>
			<?php if ( is_array( $hist ) && count( $hist ) > 1 ) : ?>
				<ol class="kp-timeline">
					<?php foreach ( $hist as $h ) : ?>
						<li><b><?php echo esc_html( KP_Cheques::status_label( $h['s'] ) ); ?></b> <small><?php echo esc_html( KP_Jalali::from_ymd( substr( $h['t'], 0, 10 ) ) ); ?></small><?php echo ! empty( $h['n'] ) ? ' — ' . esc_html( $h['n'] ) : ''; ?></li>
					<?php endforeach; ?>
				</ol>
			<?php endif; ?>
			<footer>
				<?php if ( $c->image ) : ?>
					<a href="<?php echo esc_url( add_query_arg( array( 'action' => 'kp_cheque_image_view', 'id' => $c->id, 'nonce' => wp_create_nonce( 'kp_img_' . $c->id ) ), admin_url( 'admin-ajax.php' ) ) ); ?>" target="_blank" rel="noopener">🖼️ تصویر چک</a>
				<?php elseif ( $live ) : ?>
					<form class="kp-upload <?php echo KP_Settings::get( 'require_image' ) ? 'is-needed' : ''; ?>" method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="kp_cheque_image">
						<input type="hidden" name="id" value="<?php echo (int) $c->id; ?>">
						<?php wp_nonce_field( 'kp_img_up_' . $c->id ); ?>
						<label>📷 بارگذاری تصویر چک <input type="file" name="kp_image" accept="image/jpeg,image/png,application/pdf" capture="environment"></label>
					</form>
				<?php endif; ?>
			</footer>
		</article>
		<?php
	}

	public static function upload_image() {
		$id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0; // phpcs:ignore
		check_admin_referer( 'kp_img_up_' . $id );
		$back = wc_get_account_endpoint_url( self::EP_CHEQUES );
		$c    = KP_Cheques::get( $id );
		if ( ! $c || (int) $c->user_id !== get_current_user_id() || empty( $_FILES['kp_image']['tmp_name'] ) ) {
			wp_safe_redirect( add_query_arg( 'kp_img', 'fail', $back ) );
			exit;
		}
		$f     = $_FILES['kp_image']; // phpcs:ignore
		$check = wp_check_filetype_and_ext( $f['tmp_name'], $f['name'], array( 'jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf' ) );
		if ( empty( $check['ext'] ) || (int) $f['size'] > 5 * MB_IN_BYTES || UPLOAD_ERR_OK !== (int) $f['error'] ) {
			wp_safe_redirect( add_query_arg( 'kp_img', 'fail', $back ) );
			exit;
		}
		$name = $id . '-' . wp_generate_password( 24, false ) . '.' . $check['ext'];
		if ( ! move_uploaded_file( $f['tmp_name'], KP_Cheques::private_dir() . '/' . $name ) ) {
			wp_safe_redirect( add_query_arg( 'kp_img', 'fail', $back ) );
			exit;
		}
		KP_Cheques::set_image( $id, $name );
		wp_safe_redirect( add_query_arg( 'kp_img', 'ok', $back ) );
		exit;
	}

	public static function view_image() {
		$id = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0; // phpcs:ignore
		if ( ! wp_verify_nonce( isset( $_GET['nonce'] ) ? sanitize_key( $_GET['nonce'] ) : '', 'kp_img_' . $id ) ) { // phpcs:ignore
			wp_die( 'پیوند نامعتبر است.', '', array( 'response' => 403 ) );
		}
		$c = KP_Cheques::get( $id );
		if ( ! KP_Cheques::can_view( $c ) || ! $c->image ) {
			wp_die( 'دسترسی ندارید.', '', array( 'response' => 403 ) );
		}
		$path = KP_Cheques::private_dir() . '/' . basename( $c->image );
		if ( ! is_file( $path ) ) {
			wp_die( 'پرونده یافت نشد.', '', array( 'response' => 404 ) );
		}
		$type = wp_check_filetype( $path );
		nocache_headers();
		header( 'Content-Type: ' . ( $type['type'] ? $type['type'] : 'application/octet-stream' ) );
		header( 'Content-Disposition: inline; filename="cheque-' . $id . '.' . $type['ext'] . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $path ); // phpcs:ignore
		exit;
	}

	/* ---------- inquiry ---------- */

	public static function page_inquiry() {
		$provider = KP_Inquiry::has_provider();
		?>
		<div class="kp-acc">
			<section class="kp-card">
				<h3>استعلام چک صیادی</h3>
				<p class="kp-muted">پیش از گرفتن یا دادن چک، شناسهٔ ۱۶ رقمی صیادی را وارد کنید<?php echo $provider ? ' تا وضعیت اعتباری صادرکننده (رنگ) و وضعیت چک در سیستم ما نمایش داده شود.' : ' تا درستی آن و وضعیت چک در سیستم ما نمایش داده شود.'; ?></p>
				<form class="kp-inquiry" novalidate>
					<div class="kp-grid">
						<p><label for="kp-inq-sayad">شناسهٔ صیادی (۱۶ رقم)</label><input id="kp-inq-sayad" name="sayad" inputmode="numeric" maxlength="20" dir="ltr" placeholder="1234 5678 9012 3456" required></p>
						<p><label for="kp-inq-nid">کد ملی صادرکننده <small>(اختیاری)</small></label><input id="kp-inq-nid" name="nid" inputmode="numeric" maxlength="11" dir="ltr"></p>
					</div>
					<button type="submit" class="kp-btn-primary">استعلام</button>
				</form>
				<div class="kp-inquiry__result" aria-live="polite"></div>
			</section>
			<section class="kp-card">
				<h3>راهنمای رنگ‌بندی اعتبار صیاد</h3>
				<ul class="kp-colors">
					<?php foreach ( KP_Inquiry::colors() as $k => $c ) : ?>
						<li><span class="kp-swatch kp-swatch--<?php echo esc_attr( $k ); ?>"></span><b><?php echo esc_html( $c[0] ); ?></b> — <?php echo esc_html( $c[1] ); ?></li>
					<?php endforeach; ?>
				</ul>
				<?php if ( ! $provider ) : ?>
					<p class="kp-muted">برای دیدن رنگ اعتباری صادرکننده، در اپ یا اینترنت‌بانک خود بخش «چک صیادی ← استعلام» را بزنید. شناسهٔ صیادی در گوشهٔ بالای برگ چک چاپ شده است.</p>
				<?php endif; ?>
			</section>
		</div>
		<?php
	}

	/* ---------- orders ---------- */

	public static function order_again_statuses( $statuses ) {
		return array_values( array_unique( array_merge( (array) $statuses, array( 'completed', 'processing', 'on-hold' ) ) ) );
	}

	public static function order_actions( $actions, $order ) {
		if ( in_array( $order->get_status(), self::order_again_statuses( array() ), true ) ) {
			$actions['kp-again'] = array(
				'url'  => wp_nonce_url( add_query_arg( 'order_again', $order->get_id(), wc_get_cart_url() ), 'woocommerce-order_again' ),
				'name' => 'خرید دوباره',
			);
		}
		return $actions;
	}
}
