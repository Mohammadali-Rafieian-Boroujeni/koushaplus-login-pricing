<?php
defined( 'ABSPATH' ) || exit;

class KP_Auth {

	public static function init() {
		add_shortcode( 'kousha_login', array( __CLASS__, 'shortcode' ) );
		add_action( 'wp_ajax_nopriv_kp_send_otp', array( __CLASS__, 'ajax_send' ) );
		add_action( 'wp_ajax_kp_send_otp', array( __CLASS__, 'ajax_send' ) );
		add_action( 'wp_ajax_nopriv_kp_verify_otp', array( __CLASS__, 'ajax_verify' ) );
		add_action( 'wp_ajax_kp_verify_otp', array( __CLASS__, 'ajax_verify' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_redirect' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_redirect_checkout' ), 5 ); // before WooCommerce's own checkout redirects
	}

	/* ---------- helpers ---------- */

	public static function normalize_digits( $s ) {
		$fa = array( '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹' );
		$ar = array( '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩' );
		$en = array( '0', '1', '2', '3', '4', '5', '6', '7', '8', '9' );
		return str_replace( $ar, $en, str_replace( $fa, $en, (string) $s ) );
	}

	public static function normalize_mobile( $raw ) {
		$m = preg_replace( '/\D/', '', self::normalize_digits( $raw ) );
		if ( 0 === strpos( $m, '0098' ) ) {
			$m = '0' . substr( $m, 4 );
		} elseif ( 0 === strpos( $m, '98' ) && 12 === strlen( $m ) ) {
			$m = '0' . substr( $m, 2 );
		} elseif ( 10 === strlen( $m ) && '9' === $m[0] ) {
			$m = '0' . $m;
		}
		return preg_match( '/^09\d{9}$/', $m ) ? $m : '';
	}

	public static function find_user_by_mobile( $mobile ) {
		$users = get_users( array(
			'meta_key'   => 'kp_mobile', // phpcs:ignore
			'meta_value' => $mobile, // phpcs:ignore
			'number'     => 1,
		) );
		if ( $users ) {
			return $users[0];
		}
		$u = get_user_by( 'login', $mobile );
		return $u ? $u : null;
	}

	/**
	 * Staff = can manage the site, the shop or other people's content.
	 * Not plain "edit_posts": some plugins give that (and upload_files) to customers.
	 */
	public static function is_staff( $user ) {
		foreach ( array( 'manage_options', 'manage_woocommerce', 'edit_others_posts', 'publish_posts', 'edit_pages', 'list_users' ) as $cap ) {
			if ( user_can( $user, $cap ) ) {
				return true;
			}
		}
		return false;
	}

	/** Staff accounts must never be reachable by SMS code alone. */
	private static function is_privileged( $user ) {
		return self::is_staff( $user );
	}

	private static function client_ip() {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0';
	}

	private static function fail( $msg, $extra = array() ) {
		wp_send_json_error( array_merge( array( 'message' => $msg ), $extra ) );
	}

	/* ---------- login page ---------- */

	public static function ensure_login_page() {
		$id = (int) get_option( 'kp_login_page_id' );
		if ( $id && get_post( $id ) && 'trash' !== get_post_status( $id ) ) {
			return $id;
		}
		$id = wp_insert_post( array(
			'post_title'   => 'ورود',
			'post_name'    => 'sign-in',
			'post_content' => '[kousha_login]',
			'post_status'  => 'publish',
			'post_type'    => 'page',
		) );
		if ( $id && ! is_wp_error( $id ) ) {
			update_option( 'kp_login_page_id', (int) $id );
			return (int) $id;
		}
		return 0;
	}

	/** Guests opening «حساب من» go to the standalone login, then come back. */
	public static function maybe_redirect() {
		if ( is_user_logged_in() || ! KP_Settings::get( 'redirect_account' ) ) {
			return;
		}
		if ( ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
			return;
		}
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'lost-password' ) ) {
			return;
		}
		wp_safe_redirect( KP_Portal::url() );
		exit;
	}

	/**
	 * Should a request to the checkout page go to the login portal? Pure decision for unit tests.
	 * Paying an existing order (order-pay, from the e-mailed link) and the thank-you page
	 * (order-received) stay open: they carry the order key and need no account.
	 */
	public static function should_redirect_checkout( $enabled, $logged_in, $is_checkout, $endpoint ) {
		if ( ! $enabled || $logged_in || ! $is_checkout ) {
			return false;
		}
		return ! in_array( (string) $endpoint, array( 'order-pay', 'order-received' ), true );
	}

	/**
	 * Guests pressing «ادامهٔ جهت تسویه حساب» in the cart (classic or block cart — both link to
	 * the checkout page), or opening the checkout URL directly, go to the login portal and come
	 * back to the checkout after the SMS code. WooCommerce moves the guest's cart to the account.
	 */
	public static function maybe_redirect_checkout() {
		if ( ! function_exists( 'is_checkout' ) || wp_doing_ajax() ) {
			return;
		}
		$endpoint = '';
		if ( function_exists( 'is_wc_endpoint_url' ) ) {
			foreach ( array( 'order-pay', 'order-received' ) as $ep ) {
				if ( is_wc_endpoint_url( $ep ) ) {
					$endpoint = $ep;
				}
			}
		}
		if ( ! self::should_redirect_checkout( KP_Settings::get( 'redirect_checkout' ), is_user_logged_in(), is_checkout(), $endpoint ) ) {
			return;
		}
		nocache_headers();
		wp_safe_redirect( KP_Portal::url( wc_get_checkout_url() ) );
		exit;
	}

	/* ---------- the login form (shared by the standalone portal and the shortcode) ---------- */

	/** Safe redirect target from the request ('' = account page). */
	public static function requested_redirect() {
		$r = isset( $_GET['redirect_to'] ) ? esc_url_raw( wp_unslash( $_GET['redirect_to'] ) ) : ''; // phpcs:ignore
		return $r ? wp_validate_redirect( $r, '' ) : '';
	}

	public static function form_html( $redirect = '' ) {
		$code_len = (int) KP_Settings::get( 'code_length' );
		ob_start();
		?>
		<div class="kp-login" data-redirect="<?php echo esc_attr( $redirect ); ?>" data-len="<?php echo (int) $code_len; ?>">
			<div class="kp-msg" role="alert" hidden></div>
			<form class="kp-step kp-step--mobile" novalidate>
				<label for="kp-mobile">شمارهٔ موبایل</label>
				<input id="kp-mobile" name="mobile" type="tel" inputmode="numeric" autocomplete="tel" placeholder="۰۹۱۲۳۴۵۶۷۸۹" dir="ltr" required autofocus>
				<label class="kp-check"><input type="checkbox" name="colleague" value="1"> <span>فروشگاه دارم و همکار هستم <small>قیمت همکار پس از تأیید مدیر فعال می‌شود</small></span></label>
				<?php if ( KP_Marketer::enabled() && KP_Settings::get( 'mkt_login_field' ) ) : $mc = KP_Marketer::cookie_code(); ?>
					<details class="kp-mkt-field"<?php echo '' !== $mc ? ' open' : ''; ?>>
						<summary>کد بازاریاب دارم</summary>
						<input name="mkt" type="text" dir="ltr" maxlength="20" placeholder="VK1234" value="<?php echo esc_attr( $mc ); ?>" aria-label="کد بازاریاب (اختیاری)">
					</details>
				<?php endif; ?>
				<button type="submit" class="kp-btn">دریافت کد ورود</button>
			</form>
			<form class="kp-step kp-step--code" novalidate hidden>
				<p class="kp-sent">کد <?php echo esc_html( KP_Jalali::fa( $code_len ) ); ?> رقمی به <b class="kp-mobile-show" dir="ltr"></b> فرستاده شد. <a href="#" class="kp-edit">ویرایش شماره</a></p>
				<label for="kp-code">کد تأیید</label>
				<input id="kp-code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" dir="ltr" maxlength="<?php echo (int) $code_len; ?>" class="kp-otp-input" style="--kp-len:<?php echo (int) $code_len; ?>">
				<button type="submit" class="kp-btn">ورود</button>
				<button type="button" class="kp-btn kp-btn--ghost kp-resend" disabled>ارسال دوباره</button>
			</form>
		</div>
		<?php
		return ob_get_clean();
	}

	public static function shortcode() {
		if ( is_user_logged_in() ) {
			$u = wp_get_current_user();
			ob_start();
			echo '<div class="kp-login kp-login--done"><p>شما وارد شده‌اید.';
			if ( in_array( KP_ROLE, (array) $u->roles, true ) ) {
				echo ' (حساب همکار)';
			}
			echo '</p><p><a href="' . esc_url( wc_get_page_permalink( 'myaccount' ) ) . '">حساب من</a> | <a href="' . esc_url( wp_logout_url( home_url( '/' ) ) ) . '">برون‌رفت</a></p></div>';
			return ob_get_clean();
		}
		wp_enqueue_style( 'kp-login', KP_URL . 'assets/kp.css', array(), KP_VERSION );
		wp_enqueue_script( 'kp-login', KP_URL . 'assets/kp.js', array(), KP_VERSION, true );
		wp_localize_script( 'kp-login', 'KP', array( 'ajax_url' => admin_url( 'admin-ajax.php' ) ) );
		return self::form_html( self::requested_redirect() );
	}

	/* ---------- ajax ---------- */

	public static function ajax_send() {
		$mobile = self::normalize_mobile( isset( $_POST['mobile'] ) ? wp_unslash( $_POST['mobile'] ) : '' ); // phpcs:ignore
		if ( '' === $mobile ) {
			self::fail( 'شمارهٔ موبایل درست نیست.' );
		}

		$ip_key = 'kp_ip_' . md5( self::client_ip() );
		$ip_cnt = (int) get_transient( $ip_key );
		if ( $ip_cnt >= 10 ) {
			self::fail( 'درخواست‌های بیش از حد. کمی بعد دوباره بیازمایید.' );
		}

		$rl_key = 'kp_rl_' . md5( $mobile );
		if ( get_transient( $rl_key ) ) {
			self::fail( 'کد تازه فرستاده شده است. کمی صبر کنید.', array( 'wait' => (int) KP_Settings::get( 'resend' ) ) );
		}

		$user = self::find_user_by_mobile( $mobile );
		if ( $user && self::is_privileged( $user ) ) {
			self::fail( 'این حساب باید از راه ورود معمولی وارد شود.' );
		}
		if ( ! $user && ! KP_Settings::get( 'allow_register' ) ) {
			self::fail( 'این شماره ثبت‌نام نشده است. با ما تماس بگیرید.' );
		}

		$code = KP_OTP::create( $mobile );
		$sent = KP_SMS::send_otp( $mobile, $code );
		if ( is_wp_error( $sent ) ) {
			KP_OTP::discard( $mobile );
			self::fail( 'ارسال پیامک ناموفق بود. چند دقیقهٔ دیگر دوباره بیازمایید.' );
		}

		$resend = (int) KP_Settings::get( 'resend' );
		set_transient( $rl_key, 1, $resend );
		set_transient( $ip_key, $ip_cnt + 1, HOUR_IN_SECONDS );

		wp_send_json_success( array( 'mobile' => $mobile, 'wait' => $resend ) );
	}

	public static function ajax_verify() {
		$mobile = self::normalize_mobile( isset( $_POST['mobile'] ) ? wp_unslash( $_POST['mobile'] ) : '' ); // phpcs:ignore
		$code   = preg_replace( '/\D/', '', self::normalize_digits( isset( $_POST['code'] ) ? wp_unslash( $_POST['code'] ) : '' ) ); // phpcs:ignore
		if ( '' === $mobile || '' === $code ) {
			self::fail( 'شماره یا کد خالی است.' );
		}

		$ok = KP_OTP::verify( $mobile, $code );
		if ( is_wp_error( $ok ) ) {
			self::fail( $ok->get_error_message() );
		}

		$user = self::find_user_by_mobile( $mobile );
		if ( $user && self::is_privileged( $user ) ) {
			self::fail( 'این حساب باید از راه ورود معمولی وارد شود.' );
		}
		if ( ! $user ) {
			if ( ! KP_Settings::get( 'allow_register' ) ) {
				self::fail( 'این شماره ثبت‌نام نشده است.' );
			}
			$user = self::create_customer( $mobile );
			if ( is_wp_error( $user ) ) {
				self::fail( 'ساخت حساب ناموفق بود.' );
			}
		}

		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID, true );
		KP_Activity::mark_sms_login();
		do_action( 'wp_login', $user->user_login, $user );

		$default  = wc_get_page_permalink( 'myaccount' );
		$redirect = isset( $_POST['redirect'] ) ? esc_url_raw( wp_unslash( $_POST['redirect'] ) ) : ''; // phpcs:ignore
		$redirect = $redirect ? wp_validate_redirect( $redirect, $default ) : $default;

		// Marketer code typed on the login page (an invalid code never blocks the login).
		if ( ! empty( $_POST['mkt'] ) ) { // phpcs:ignore
			KP_Marketer::apply_code( $user->ID, sanitize_text_field( wp_unslash( $_POST['mkt'] ) ), 'login' ); // phpcs:ignore
		}

		// "همکار هستم": file the request, then send them to complete their store profile.
		if ( ! empty( $_POST['colleague'] ) && KP_Colleague_Request::request( $user->ID ) ) { // phpcs:ignore
			$redirect = add_query_arg( 'kp_req', 1, wc_get_account_endpoint_url( KP_Account::EP_STORE ) );
		}

		wp_send_json_success( array( 'redirect' => $redirect ) );
	}

	private static function create_customer( $mobile ) {
		$id = wp_insert_user( array(
			'user_login'   => $mobile,
			'user_pass'    => wp_generate_password( 24 ),
			'display_name' => $mobile,
			'role'         => 'customer',
		) );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		update_user_meta( $id, 'kp_mobile', $mobile );
		update_user_meta( $id, 'billing_phone', $mobile );
		return get_user_by( 'id', $id );
	}
}
