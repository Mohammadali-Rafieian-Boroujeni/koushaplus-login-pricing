<?php
defined( 'ABSPATH' ) || exit;

/**
 * کاربران واردشده و سبدهای خرید باز.
 *
 *  - Tracking: every customer (never staff) gets kp_last_seen / kp_last_page on front-end page
 *    views (throttled to one write a minute) and kp_last_login / kp_login_via on login.
 *  - «واردشده‌ها»: customers seen in a chosen window (online now / today / 7 / 30 days), with
 *    their open sessions, cart and a «خروج از همهٔ دستگاه‌ها» action.
 *  - «در سبد خرید»: customers whose WooCommerce persistent cart is not empty, with items, value,
 *    last change and a fresh / waiting / abandoned badge; plus a count of guest carts.
 */
class KP_Activity {

	const PAGE     = 'kp-activity';
	const SEEN     = 'kp_last_seen';
	const SEEN_URL = 'kp_last_page';
	const LOGIN    = 'kp_last_login';
	const VIA      = 'kp_login_via';
	const CART_TS  = 'kp_cart_updated';
	const PER      = 50;

	private static $sms_login = false;

	/* ---------- pure helpers ---------- */

	/** Persian relative time: «همین الان», «۵ دقیقه پیش», «۳ ساعت پیش», «۲ روز پیش». */
	public static function ago( $ts, $now ) {
		$ts = (int) $ts;
		if ( ! $ts ) {
			return '—';
		}
		$d = max( 0, (int) $now - $ts );
		if ( $d < 60 ) {
			return 'همین الان';
		}
		if ( $d < HOUR_IN_SECONDS ) {
			return KP_Jalali::fa( (int) floor( $d / 60 ) ) . ' دقیقه پیش';
		}
		if ( $d < DAY_IN_SECONDS ) {
			return KP_Jalali::fa( (int) floor( $d / HOUR_IN_SECONDS ) ) . ' ساعت پیش';
		}
		return KP_Jalali::fa( (int) floor( $d / DAY_IN_SECONDS ) ) . ' روز پیش';
	}

	/** fresh (< 1h), waiting (< abandoned hours), abandoned. */
	public static function cart_bucket( $ts, $now, $abandoned_hours = 24 ) {
		$d = (int) $now - (int) $ts;
		if ( ! $ts || $d >= $abandoned_hours * HOUR_IN_SECONDS ) {
			return 'abandoned';
		}
		return $d < HOUR_IN_SECONDS ? 'fresh' : 'waiting';
	}

	/** Cart items (as stored in the session / persistent cart) → lines, qty, value. */
	public static function cart_summary( $cart ) {
		$out = array( 'lines' => 0, 'qty' => 0, 'value' => 0.0, 'items' => array() );
		foreach ( (array) $cart as $item ) {
			if ( ! is_array( $item ) || empty( $item['product_id'] ) ) {
				continue;
			}
			$qty   = isset( $item['quantity'] ) ? (float) $item['quantity'] : 0;
			$total = ( isset( $item['line_total'] ) ? (float) $item['line_total'] : 0 ) + ( isset( $item['line_tax'] ) ? (float) $item['line_tax'] : 0 );
			$out['lines']++;
			$out['qty']   += $qty;
			$out['value'] += $total;
			$out['items'][] = array(
				'id'    => ! empty( $item['variation_id'] ) ? (int) $item['variation_id'] : (int) $item['product_id'],
				'qty'   => $qty,
				'total' => $total,
			);
		}
		return $out;
	}

	public static function online_window() {
		return (int) apply_filters( 'kp_online_minutes', 15 ) * MINUTE_IN_SECONDS;
	}

	public static function abandoned_hours() {
		return (int) apply_filters( 'kp_cart_abandoned_hours', 24 );
	}

	/* ---------- tracking ---------- */

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'track' ), 99 );
		add_action( 'wp_login', array( __CLASS__, 'on_login' ), 10, 2 );
		foreach ( array( 'woocommerce_add_to_cart', 'woocommerce_cart_item_removed', 'woocommerce_after_cart_item_quantity_update', 'woocommerce_cart_emptied' ) as $h ) {
			add_action( $h, array( __CLASS__, 'touch_cart' ) );
		}
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 58 );
		add_action( 'admin_post_kp_activity_logout', array( __CLASS__, 'handle_logout' ) );
	}

	private static function tracked( $uid ) {
		$u = $uid ? get_userdata( $uid ) : null;
		return $u && ! KP_Auth::is_staff( $u );
	}

	/** Called by KP_Auth just before it fires wp_login for an SMS login. */
	public static function mark_sms_login() {
		self::$sms_login = true;
	}

	public static function on_login( $login, $user ) {
		if ( ! $user || KP_Auth::is_staff( $user ) ) {
			return;
		}
		update_user_meta( $user->ID, self::LOGIN, time() );
		update_user_meta( $user->ID, self::VIA, self::$sms_login ? 'sms' : 'password' );
		update_user_meta( $user->ID, self::SEEN, time() );
	}

	public static function track() {
		$uid = get_current_user_id();
		if ( ! $uid || wp_doing_ajax() || is_admin() || ! self::tracked( $uid ) ) {
			return;
		}
		if ( time() - (int) get_user_meta( $uid, self::SEEN, true ) < MINUTE_IN_SECONDS ) {
			return;
		}
		update_user_meta( $uid, self::SEEN, time() );
		update_user_meta( $uid, self::SEEN_URL, self::page_label() );
	}

	private static function page_label() {
		if ( function_exists( 'is_checkout' ) && is_checkout() ) {
			return 'تسویه حساب';
		}
		if ( function_exists( 'is_cart' ) && is_cart() ) {
			return 'سبد خرید';
		}
		if ( function_exists( 'is_product' ) && is_product() ) {
			return mb_substr( get_the_title(), 0, 80 );
		}
		if ( function_exists( 'is_account_page' ) && is_account_page() ) {
			return 'حساب من';
		}
		if ( is_front_page() ) {
			return 'صفحهٔ اصلی';
		}
		$path = isset( $_SERVER['REQUEST_URI'] ) ? wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';
		return mb_substr( rawurldecode( (string) $path ), 0, 80 );
	}

	public static function touch_cart() {
		$uid = get_current_user_id();
		if ( $uid && self::tracked( $uid ) ) {
			update_user_meta( $uid, self::CART_TS, time() );
		}
	}

	/* ---------- queries ---------- */

	public static function cart_meta_key() {
		return '_woocommerce_persistent_cart_' . get_current_blog_id();
	}

	/** Non-empty registered carts: array of uid => summary + ts. */
	public static function carts() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s LIMIT 2000", self::cart_meta_key() ) ); // phpcs:ignore
		$out  = array();
		cache_users( array_map( 'intval', wp_list_pluck( $rows, 'user_id' ) ) ); // one query for all users + meta
		foreach ( $rows as $r ) {
			$v = maybe_unserialize( $r->meta_value );
			$s = self::cart_summary( is_array( $v ) && isset( $v['cart'] ) ? $v['cart'] : array() );
			if ( ! $s['lines'] || ! self::tracked( (int) $r->user_id ) ) {
				continue;
			}
			$ts       = (int) get_user_meta( $r->user_id, self::CART_TS, true );
			$s['ts']  = $ts ? $ts : (int) get_user_meta( $r->user_id, self::SEEN, true );
			$out[ (int) $r->user_id ] = $s;
		}
		uasort( $out, function ( $a, $b ) { return $b['ts'] <=> $a['ts']; } );
		return $out;
	}

	/** Guest sessions holding a non-empty cart (no identity, count only). */
	public static function guest_cart_count() {
		global $wpdb;
		$t = $wpdb->prefix . 'woocommerce_sessions';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) { // phpcs:ignore
			return 0;
		}
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t WHERE session_key NOT REGEXP '^[0-9]+$' AND session_expiry > UNIX_TIMESTAMP() AND session_value LIKE '%s:4:\"cart\";s:%' AND session_value NOT LIKE '%s:4:\"cart\";s:6:\"a:0:{}\";%'" ); // phpcs:ignore
	}

	public static function seen_since( $since, $role = '', $search = '', $page = 1 ) {
		$args = array(
			'meta_key'     => self::SEEN, // phpcs:ignore
			'meta_value'   => (int) $since, // phpcs:ignore
			'meta_compare' => '>=',
			'meta_type'    => 'NUMERIC',
			'orderby'      => 'meta_value_num',
			'order'        => 'DESC',
			'number'       => self::PER,
			'paged'        => max( 1, (int) $page ),
			'count_total'  => true,
		);
		if ( $role ) {
			$args['role'] = $role;
		}
		if ( '' !== $search ) {
			$args['search']         = '*' . KP_Auth::normalize_digits( $search ) . '*';
			$args['search_columns'] = array( 'user_login', 'display_name', 'user_email' );
		}
		$q = new WP_User_Query( $args );
		return array( $q->get_results(), (int) $q->get_total() );
	}

	public static function online_count() {
		list( , $n ) = self::seen_since( time() - self::online_window() );
		return $n;
	}

	/* ---------- admin ---------- */

	public static function admin_menu() {
		add_submenu_page( KP_Admin::PARENT, 'کاربران واردشده و سبدهای خرید', 'کاربران و سبدها', 'manage_woocommerce', self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function admin_url( $args = array() ) {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::PAGE ) );
	}

	private static function role_badge( $u ) {
		if ( in_array( KP_Spm_Invoices::ROLE, (array) $u->roles, true ) ) {
			return '<span class="kp-pill kp-pill--y">سرپرست فروش</span>';
		}
		if ( in_array( KP_ROLE, (array) $u->roles, true ) ) {
			return '<span class="kp-pill kp-pill--g">همکار</span>';
		}
		if ( in_array( KP_Marketer::ROLE, (array) $u->roles, true ) ) {
			return '<span class="kp-pill kp-pill--b">بازاریاب</span>';
		}
		return '<span class="kp-pill">مشتری</span>';
	}

	private static function who( $u ) {
		$store = KP_Account::store( $u->ID );
		$name  = trim( $u->first_name . ' ' . $u->last_name );
		$label = ( '' !== $store['name'] ? $store['name'] . ' — ' : '' ) . ( '' !== $name ? $name : $u->display_name );
		$m     = get_user_meta( $u->ID, 'kp_mobile', true );
		return '<a href="' . esc_url( get_edit_user_link( $u->ID ) ) . '"><b>' . esc_html( $label ) . '</b></a> ' . self::role_badge( $u )
			. ( $m ? '<br><a class="kp-muted" dir="ltr" href="tel:' . esc_attr( $m ) . '">' . esc_html( $m ) . '</a>' : '' );
	}

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$tab    = isset( $_GET['tab'] ) && 'carts' === $_GET['tab'] ? 'carts' : 'online'; // phpcs:ignore
		$carts  = self::carts();
		$now    = time();
		$ab     = self::abandoned_hours();
		$value  = array_sum( wp_list_pluck( $carts, 'value' ) );
		$aband  = count( array_filter( $carts, function ( $c ) use ( $now, $ab ) { return 'abandoned' === self::cart_bucket( $c['ts'], $now, $ab ); } ) );
		list( , $today ) = self::seen_since( strtotime( 'today', current_time( 'timestamp' ) ) - ( current_time( 'timestamp' ) - $now ) );
		?>
		<div class="wrap kp-hub kp-activity" dir="rtl">
			<h1 class="wp-heading-inline">کاربران واردشده و سبدهای خرید</h1>
			<?php if ( isset( $_GET['kp_msg'] ) ) : // phpcs:ignore ?><div class="notice notice-success is-dismissible"><p><?php echo esc_html( wp_unslash( $_GET['kp_msg'] ) ); // phpcs:ignore ?></p></div><?php endif; ?>
			<section class="kp-hub-grid" style="margin:12px 0 16px">
				<a class="kp-hub-card kp-hub-card--ok" href="<?php echo esc_url( self::admin_url( array( 'when' => 'now' ) ) ); ?>"><span class="kp-hub-card__label"><span class="kp-live" aria-hidden="true"></span> آنلاین الان</span><b class="kp-hub-card__value"><?php echo esc_html( KP_Jalali::fa( self::online_count() ) ); ?></b><span class="kp-hub-card__sub">فعالیت در <?php echo esc_html( KP_Jalali::fa( self::online_window() / 60 ) ); ?> دقیقهٔ اخیر</span></a>
				<a class="kp-hub-card kp-hub-card--info" href="<?php echo esc_url( self::admin_url( array( 'when' => 'today' ) ) ); ?>"><span class="kp-hub-card__label">بازدیدکنندهٔ واردشدهٔ امروز</span><b class="kp-hub-card__value"><?php echo esc_html( KP_Jalali::fa( $today ) ); ?></b></a>
				<a class="kp-hub-card kp-hub-card--warn" href="<?php echo esc_url( self::admin_url( array( 'tab' => 'carts' ) ) ); ?>"><span class="kp-hub-card__label">سبد خرید باز</span><b class="kp-hub-card__value"><?php echo esc_html( KP_Jalali::fa( count( $carts ) ) ); ?></b><span class="kp-hub-card__sub">ارزش <?php echo wp_kses_post( wc_price( $value ) ); ?> — مهمان: <?php echo esc_html( KP_Jalali::fa( self::guest_cart_count() ) ); ?></span></a>
				<a class="kp-hub-card kp-hub-card--<?php echo $aband ? 'danger' : 'ok'; ?>" href="<?php echo esc_url( self::admin_url( array( 'tab' => 'carts', 'state' => 'abandoned' ) ) ); ?>"><span class="kp-hub-card__label">سبد رهاشده (بیش از <?php echo esc_html( KP_Jalali::fa( $ab ) ); ?> ساعت)</span><b class="kp-hub-card__value"><?php echo esc_html( KP_Jalali::fa( $aband ) ); ?></b><span class="kp-hub-card__sub">فرصت تماس و یادآوری</span></a>
			</section>
			<nav class="nav-tab-wrapper">
				<a class="nav-tab <?php echo 'online' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( self::admin_url() ); ?>">واردشده‌ها</a>
				<a class="nav-tab <?php echo 'carts' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( self::admin_url( array( 'tab' => 'carts' ) ) ); ?>">در سبد خرید <span class="count">(<?php echo esc_html( KP_Jalali::fa( count( $carts ) ) ); ?>)</span></a>
			</nav>
			<?php 'carts' === $tab ? self::render_carts( $carts, $now, $ab ) : self::render_online( $carts, $now ); ?>
		</div>
		<?php
	}

	private static function render_online( $carts, $now ) {
		$windows = array( 'now' => 'آنلاین الان', 'today' => 'امروز', '7' => '۷ روز', '30' => '۳۰ روز' );
		$when    = isset( $_GET['when'] ) && isset( $windows[ $_GET['when'] ] ) ? sanitize_key( $_GET['when'] ) : 'now'; // phpcs:ignore
		$role    = isset( $_GET['role'] ) && in_array( $_GET['role'], array( KP_ROLE, 'customer', KP_Marketer::ROLE, KP_Spm_Invoices::ROLE ), true ) ? sanitize_key( $_GET['role'] ) : ''; // phpcs:ignore
		$q       = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : ''; // phpcs:ignore
		$paged   = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1; // phpcs:ignore
		$since   = 'now' === $when ? $now - self::online_window() : ( 'today' === $when ? $now - ( current_time( 'timestamp' ) - strtotime( 'today', current_time( 'timestamp' ) ) ) : $now - (int) $when * DAY_IN_SECONDS );
		list( $users, $total ) = self::seen_since( $since, $role, $q, $paged );
		?>
		<form method="get" class="kp-filterbar">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
			<div class="kp-seg" role="group" aria-label="بازهٔ زمانی"><?php foreach ( $windows as $k => $l ) : ?><a class="<?php echo $k === $when ? 'is-on' : ''; ?>" href="<?php echo esc_url( self::admin_url( array( 'when' => $k, 'role' => $role, 'q' => $q ) ) ); ?>"><?php echo esc_html( $l ); ?></a><?php endforeach; ?></div>
			<input type="hidden" name="when" value="<?php echo esc_attr( $when ); ?>">
			<select name="role"><option value="">همهٔ نقش‌ها</option><option value="customer" <?php selected( $role, 'customer' ); ?>>مشتری</option><option value="<?php echo esc_attr( KP_ROLE ); ?>" <?php selected( $role, KP_ROLE ); ?>>همکار</option><option value="<?php echo esc_attr( KP_Marketer::ROLE ); ?>" <?php selected( $role, KP_Marketer::ROLE ); ?>>بازاریاب</option><option value="<?php echo esc_attr( KP_Spm_Invoices::ROLE ); ?>" <?php selected( $role, KP_Spm_Invoices::ROLE ); ?>>سرپرست فروش</option></select>
			<input type="search" name="q" value="<?php echo esc_attr( $q ); ?>" placeholder="نام یا موبایل">
			<button class="button">نمایش</button>
		</form>
		<table class="widefat striped kp-act-table">
			<thead><tr><th>کاربر</th><th>آخرین فعالیت</th><th>آخرین صفحه</th><th>آخرین ورود</th><th>دستگاه‌ها</th><th>سبد</th><th></th></tr></thead>
			<tbody>
			<?php if ( ! $users ) : ?><tr><td colspan="7" class="kp-empty">در این بازه کاربر واردشده‌ای دیده نشد.</td></tr><?php endif; ?>
			<?php foreach ( $users as $u ) :
				$seen   = (int) get_user_meta( $u->ID, self::SEEN, true );
				$login  = (int) get_user_meta( $u->ID, self::LOGIN, true );
				$via    = get_user_meta( $u->ID, self::VIA, true );
				$online = $now - $seen < self::online_window();
				$sess   = count( WP_Session_Tokens::get_instance( $u->ID )->get_all() );
				?>
				<tr>
					<td><?php echo wp_kses_post( self::who( $u ) ); ?></td>
					<td><span class="kp-dot<?php echo $online ? ' is-on' : ''; ?>" aria-hidden="true"></span> <?php echo esc_html( self::ago( $seen, $now ) ); ?></td>
					<td><?php echo esc_html( get_user_meta( $u->ID, self::SEEN_URL, true ) ? get_user_meta( $u->ID, self::SEEN_URL, true ) : '—' ); ?></td>
					<td><?php echo esc_html( self::ago( $login, $now ) ); ?><?php if ( $via ) : ?> <span class="kp-muted">(<?php echo 'sms' === $via ? 'پیامکی' : 'گذرواژه'; ?>)</span><?php endif; ?></td>
					<td><?php echo esc_html( KP_Jalali::fa( $sess ) ); ?></td>
					<td><?php echo isset( $carts[ $u->ID ] ) ? '<a href="' . esc_url( self::admin_url( array( 'tab' => 'carts', 'user' => $u->ID ) ) ) . '">' . esc_html( KP_Jalali::fa( $carts[ $u->ID ]['lines'] ) ) . ' قلم — ' . wp_kses_post( wc_price( $carts[ $u->ID ]['value'] ) ) . '</a>' : '<span class="kp-muted">خالی</span>'; ?></td>
					<td><?php if ( $sess ) : ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('این کاربر از همهٔ دستگاه‌ها خارج شود؟');"><input type="hidden" name="action" value="kp_activity_logout"><input type="hidden" name="user" value="<?php echo (int) $u->ID; ?>"><?php wp_nonce_field( 'kp_activity_logout_' . $u->ID ); ?><button class="button button-small">خروج از همهٔ دستگاه‌ها</button></form><?php endif; ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		$pages = (int) ceil( $total / self::PER );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $paged, 'total' => $pages ) ) ) . '</div></div>';
		}
	}

	private static function render_carts( $carts, $now, $ab ) {
		$states = array( '' => 'همه', 'fresh' => 'تازه (کمتر از ۱ ساعت)', 'waiting' => 'در انتظار', 'abandoned' => 'رهاشده' );
		$state  = isset( $_GET['state'] ) && isset( $states[ $_GET['state'] ] ) ? sanitize_key( $_GET['state'] ) : ''; // phpcs:ignore
		$only   = isset( $_GET['user'] ) ? (int) $_GET['user'] : 0; // phpcs:ignore
		$sort   = isset( $_GET['sort'] ) && 'value' === $_GET['sort'] ? 'value' : 'recent'; // phpcs:ignore
		$rows   = array_filter( $carts, function ( $c, $uid ) use ( $state, $only, $now, $ab ) {
			return ( ! $only || $uid === $only ) && ( '' === $state || self::cart_bucket( $c['ts'], $now, $ab ) === $state );
		}, ARRAY_FILTER_USE_BOTH );
		if ( 'value' === $sort ) {
			uasort( $rows, function ( $a, $b ) { return $b['value'] <=> $a['value']; } );
		}
		$badge = array( 'fresh' => array( 'g', 'تازه' ), 'waiting' => array( 'y', 'در انتظار' ), 'abandoned' => array( 'r', 'رهاشده' ) );
		?>
		<div class="kp-filterbar">
			<div class="kp-seg" role="group" aria-label="وضعیت سبد"><?php foreach ( $states as $k => $l ) : ?><a class="<?php echo $k === $state ? 'is-on' : ''; ?>" href="<?php echo esc_url( self::admin_url( array( 'tab' => 'carts', 'state' => $k, 'sort' => $sort ) ) ); ?>"><?php echo esc_html( $l ); ?></a><?php endforeach; ?></div>
			<span class="kp-muted">مرتب‌سازی:</span>
			<a href="<?php echo esc_url( self::admin_url( array( 'tab' => 'carts', 'state' => $state, 'sort' => 'recent' ) ) ); ?>" class="<?php echo 'recent' === $sort ? 'kp-b' : ''; ?>">تازه‌ترین</a> ·
			<a href="<?php echo esc_url( self::admin_url( array( 'tab' => 'carts', 'state' => $state, 'sort' => 'value' ) ) ); ?>" class="<?php echo 'value' === $sort ? 'kp-b' : ''; ?>">بیشترین ارزش</a>
			<?php if ( $only ) : ?> · <a href="<?php echo esc_url( self::admin_url( array( 'tab' => 'carts' ) ) ); ?>">نمایش همه</a><?php endif; ?>
		</div>
		<table class="widefat striped kp-act-table">
			<thead><tr><th>کاربر</th><th>اقلام</th><th>ارزش سبد</th><th>آخرین تغییر</th><th>وضعیت</th><th>آخرین فعالیت</th></tr></thead>
			<tbody>
			<?php if ( ! $rows ) : ?><tr><td colspan="6" class="kp-empty">سبد خرید بازی نیست.</td></tr><?php endif; ?>
			<?php foreach ( $rows as $uid => $c ) :
				$u = get_userdata( $uid );
				if ( ! $u ) {
					continue;
				}
				$b = $badge[ self::cart_bucket( $c['ts'], $now, $ab ) ];
				?>
				<tr>
					<td><?php echo wp_kses_post( self::who( $u ) ); ?></td>
					<td>
						<details class="kp-cart-items"><summary><?php echo esc_html( KP_Jalali::fa( $c['lines'] ) . ' قلم، ' . KP_Jalali::fa( $c['qty'] ) . ' عدد' ); ?></summary>
							<ul><?php foreach ( $c['items'] as $it ) : ?><li><a href="<?php echo esc_url( get_edit_post_link( wp_get_post_parent_id( $it['id'] ) ? wp_get_post_parent_id( $it['id'] ) : $it['id'] ) ); ?>"><?php echo esc_html( get_the_title( $it['id'] ) ); ?></a> × <?php echo esc_html( KP_Jalali::fa( $it['qty'] ) ); ?> — <?php echo wp_kses_post( wc_price( $it['total'] ) ); ?></li><?php endforeach; ?></ul>
						</details>
					</td>
					<td><b><?php echo wp_kses_post( wc_price( $c['value'] ) ); ?></b></td>
					<td><?php echo esc_html( self::ago( $c['ts'], $now ) ); ?></td>
					<td><span class="kp-pill kp-pill--<?php echo esc_attr( $b[0] ); ?>"><?php echo esc_html( $b[1] ); ?></span></td>
					<td><?php echo esc_html( self::ago( (int) get_user_meta( $uid, self::SEEN, true ), $now ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p class="kp-muted">سبد کاربران واردشده از سبد ماندگار ووکامرس خوانده می‌شود. سبد مهمان‌ها فقط شمرده می‌شود چون هویتشان معلوم نیست.</p>
		<?php
	}

	public static function handle_logout() {
		$uid = isset( $_POST['user'] ) ? (int) $_POST['user'] : 0; // phpcs:ignore
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'kp_activity_logout_' . $uid );
		$u = get_userdata( $uid );
		if ( $u && ! KP_Auth::is_staff( $u ) ) {
			WP_Session_Tokens::get_instance( $uid )->destroy_all();
		}
		wp_safe_redirect( self::admin_url( array( 'kp_msg' => rawurlencode( 'کاربر از همهٔ دستگاه‌ها خارج شد.' ) ) ) );
		exit;
	}
}
