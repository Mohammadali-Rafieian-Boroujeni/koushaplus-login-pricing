<?php
defined( 'ABSPATH' ) || exit;

/**
 * Standalone login — /login (slug in settings): a full-page, theme-independent SMS login,
 * separate from WordPress pages and from wp-login.php.
 *
 *  - Served by its own rewrite rule and template (templates/portal.php): no page to break,
 *    no theme or page-builder in the way, and only one small CSS + JS file to load.
 *  - Every customer-facing login link points here: wp_login_url(), register_url(), «حساب من»
 *    for guests, the old [kousha_login] page.
 *  - wp-login.php: customers are sent here (setting); staff are never locked out — anything
 *    on the way to wp-admin, any POST, ?staff=1 and the other wp-login actions pass through.
 */
class KP_Portal {

	const QV = 'kp_portal';

	public static function slug() {
		$s = (string) KP_Settings::get( 'portal_slug' );
		return '' !== $s ? $s : 'login';
	}

	public static function url( $redirect = '' ) {
		$u = home_url( '/' . self::slug() . '/' );
		return $redirect ? add_query_arg( 'redirect_to', rawurlencode( $redirect ), $u ) : $u;
	}

	/** Staff entrance: wp-login.php that the portal never redirects. */
	public static function staff_url() {
		return add_query_arg( 'staff', '1', site_url( 'wp-login.php', 'login' ) );
	}

	public static function init() {
		add_action( 'init', array( __CLASS__, 'rewrite' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'maybe_flush' ), 20 );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'template_redirect', array( __CLASS__, 'serve' ), 0 );
		add_action( 'template_redirect', array( __CLASS__, 'old_page_redirect' ), 1 );
		add_filter( 'login_url', array( __CLASS__, 'login_url' ), 20, 3 );
		add_filter( 'register_url', array( __CLASS__, 'register_url' ), 20 );
		add_action( 'login_init', array( __CLASS__, 'guard_wp_login' ), 1 );
		add_filter( 'logout_redirect', array( __CLASS__, 'logout_redirect' ), 20, 3 );
	}

	public static function rewrite() {
		add_rewrite_rule( '^' . preg_quote( self::slug(), '/' ) . '/?$', 'index.php?' . self::QV . '=1', 'top' );
	}

	/** Re-flush rewrite rules when the slug changes (once). */
	public static function maybe_flush() {
		if ( get_option( 'kp_portal_rules' ) !== self::slug() . '|' . KP_VERSION ) {
			flush_rewrite_rules( false );
			update_option( 'kp_portal_rules', self::slug() . '|' . KP_VERSION );
		}
	}

	public static function query_vars( $vars ) {
		$vars[] = self::QV;
		return $vars;
	}

	public static function is_portal() {
		return (bool) get_query_var( self::QV );
	}

	/* ---------- where login links go ---------- */

	/** Is this redirect target part of the admin (then wp-login.php is the right door)? */
	public static function is_admin_target( $redirect ) {
		return '' !== (string) $redirect && ( false !== strpos( $redirect, '/wp-admin' ) || 0 === strpos( $redirect, admin_url() ) );
	}

	public static function login_url( $url, $redirect, $force_reauth ) {
		if ( $force_reauth || self::is_admin_target( $redirect ) ) {
			return add_query_arg( 'staff', '1', $url );
		}
		return self::url( $redirect );
	}

	public static function register_url( $url ) {
		return self::url();
	}

	/** After logout: customers go to the shop, staff back to the staff login. */
	public static function logout_redirect( $to, $requested, $user ) {
		if ( ! $user instanceof WP_User || ( '' !== (string) $requested && false === strpos( (string) $requested, 'wp-login.php' ) ) ) {
			return $to; // an explicit destination wins
		}
		return KP_Auth::is_staff( $user ) ? add_query_arg( 'loggedout', 'true', self::staff_url() ) : home_url( '/' );
	}

	/**
	 * wp-login.php: send customers to the portal. Pure decision for unit tests:
	 * returns true when a request with these parts should be redirected.
	 */
	public static function should_redirect_wp_login( $mode, $method, $action, array $get ) {
		if ( 'customers' !== $mode || 'GET' !== strtoupper( (string) $method ) ) {
			return false;
		}
		if ( ! in_array( (string) $action, array( '', 'login', 'register' ), true ) ) {
			return false; // logout, lostpassword, rp, resetpass, postpass, confirmaction … stay on wp-login
		}
		foreach ( array( 'staff', 'interim-login', 'reauth', 'checkemail', 'loggedout' ) as $k ) {
			if ( isset( $get[ $k ] ) ) {
				return false;
			}
		}
		$to = isset( $get['redirect_to'] ) ? (string) $get['redirect_to'] : '';
		return ! ( false !== strpos( $to, '/wp-admin' ) || false !== strpos( $to, 'wp-admin%2F' ) );
	}

	public static function guard_wp_login() {
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( $_REQUEST['action'] ) : ''; // phpcs:ignore
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( $_SERVER['REQUEST_METHOD'] ) : 'GET';
		if ( is_user_logged_in() && KP_Auth::is_staff( wp_get_current_user() ) ) {
			return;
		}
		if ( self::should_redirect_wp_login( (string) KP_Settings::get( 'portal_wp_login' ), $method, $action, wp_unslash( $_GET ) ) ) { // phpcs:ignore
			$to = isset( $_GET['redirect_to'] ) ? wp_validate_redirect( esc_url_raw( wp_unslash( $_GET['redirect_to'] ) ), '' ) : ''; // phpcs:ignore
			wp_safe_redirect( self::url( $to ) );
			exit;
		}
	}

	/** The old [kousha_login] page (made by earlier versions) now forwards to the portal. */
	public static function old_page_redirect() {
		$id = (int) get_option( 'kp_login_page_id' );
		if ( $id && is_page( $id ) ) {
			wp_safe_redirect( self::url( KP_Auth::requested_redirect() ), 301 );
			exit;
		}
	}

	/* ---------- the page ---------- */

	public static function logo_url() {
		$l = (string) KP_Settings::get( 'portal_logo' );
		if ( '' !== $l ) {
			return $l;
		}
		$id = (int) get_theme_mod( 'custom_logo' );
		$u  = $id ? wp_get_attachment_image_url( $id, 'medium' ) : '';
		return $u ? $u : '';
	}

	public static function serve() {
		if ( ! self::is_portal() ) {
			return;
		}
		$redirect = KP_Auth::requested_redirect();
		if ( is_user_logged_in() ) {
			wp_safe_redirect( $redirect ? $redirect : wc_get_page_permalink( 'myaccount' ) );
			exit;
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, follow' );
		header( 'X-Frame-Options: SAMEORIGIN' );
		header( 'Referrer-Policy: strict-origin-when-cross-origin' );
		status_header( 200 );
		$s    = KP_Settings::all();
		$data = array(
			'site'     => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'title'    => $s['portal_title'],
			'subtitle' => $s['portal_subtitle'],
			'color'    => $s['portal_color'],
			'logo'     => self::logo_url(),
			'icon'     => get_site_icon_url( 64 ),
			'perks'    => array_values( array_filter( array_map( 'trim', preg_split( '/\R+/u', (string) $s['portal_perks'] ) ) ) ),
			'form'     => KP_Auth::form_html( $redirect ),
			'css'      => KP_URL . 'assets/kp-portal.css?ver=' . rawurlencode( KP_VERSION ),
			'js'       => KP_URL . 'assets/kp.js?ver=' . rawurlencode( KP_VERSION ),
			'ajax'     => admin_url( 'admin-ajax.php' ),
			'home'     => home_url( '/' ),
			'staff'    => self::staff_url(),
			'support'  => $s['support_phone'],
		);
		include KP_PATH . 'templates/portal.php';
		exit;
	}
}
