<?php
defined( 'ABSPATH' ) || exit;

class KP_Settings {

	const OPT = 'kp_settings';

	public static function defaults() {
		return array(
			'username'         => '',
			'password'         => '',
			'from'             => '',
			'body_id'          => '',
			'sms_text'         => 'کد ورود شما به کوشا پلاس: {code}',
			'code_length'      => 5,
			'ttl'              => 120,
			'resend'           => 60,
			'max_attempts'     => 5,
			'allow_register'   => 1,
			'redirect_account' => 1,
			'redirect_checkout' => 1,
			'guest_hint'       => 1,
			'cash_discount'    => 10,
			'cheque_discount'  => 5,
			'default_days'     => 0,
			// v1.4: cheques
			'payee_name'       => '',
			'payee_nid'        => '',
			'max_cheques'      => 4,
			'due_tolerance'    => 0,
			'require_image'    => 0,
			'inquiry_url'      => '',
			'inquiry_token'    => '',
			// v1.4: notifications
			'notify_status'    => 1,
			'remind_days'      => 3,
			'sms_status_body'  => '',
			'sms_remind_body'  => '',
			'sms_status_text'  => 'چک {sayad} شما: {status}. کوشا پلاس',
			'sms_remind_text'  => 'یادآوری: سررسید چک {sayad} به مبلغ {amount} در تاریخ {due} است. لطفاً موجودی حساب را تأمین کنید.',
			// v1.7: colleague approval SMS
			'sms_approve_body' => '',
			'sms_approve_text' => 'درخواست همکاری شما در کوشا پلاس تأیید شد؛ قیمت همکار برایتان فعال است.',
			// v1.4: customer experience
			'support_phone'    => '',
			'support_whatsapp' => '',
			'map_mode'         => 'optional',
			'map_lat'          => '35.6892',
			'map_lng'          => '51.3890',
			'map_tiles'        => 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',
			// v1.9: credit purchase (خرید اعتباری)
			'credit_mode'        => 'optional',
			'credit_min'         => 100000000,
			'credit_step'        => 10000000,
			'credit_max'         => 5000000000,
			'credit_ratio'       => 1.5,
			'credit_term'        => 12,
			'credit_return_days' => 7,
			'credit_penalty'     => 0,
			'credit_court_city'  => '',
			'credit_otp'         => 1,
			'credit_extra_terms' => '',
			'company_name'       => '',
			'company_reg'        => '',
			'company_address'    => '',
			'company_phone'      => '',
			'sms_sign_body'      => '',
			'sms_sign_text'      => 'کد امضای قرارداد خرید اعتباری {ref}: {code}' . "\n" . 'این کد را به کسی ندهید. کوشا پلاس',
			'sms_credit_body'    => '',
			'sms_credit_text'    => 'درخواست اعتبار {amount} شما: {status}. کوشا پلاس',
			// v1.10: clean account pages + marketers (بازاریاب)
			'clean_account'      => 1,
			'mkt_enabled'        => 1,
			'mkt_rate'           => 2,
			'mkt_wait_cheques'   => 1,
			'mkt_cookie_days'    => 90,
			'mkt_months'         => 0,
			'mkt_self_entry'     => 1,
			'mkt_login_field'    => 1,
			'mkt_admin_orders'   => 1,
			'sms_mkt_join_text'  => 'همکار تازه با کد شما: {customer}. کوشا پلاس',
			'sms_mkt_paid_text'  => 'پورسانت {amount} به حساب شما واریز شد ({ref}). کوشا پلاس',
			// v1.13: standalone login portal
			'portal_slug'        => 'login',
			'portal_title'       => 'ورود / ثبت‌نام',
			'portal_subtitle'    => 'با شمارهٔ موبایل وارد شوید؛ نیازی به گذرواژه نیست.',
			'portal_color'       => '#2e7d32',
			'portal_logo'        => '',
			'portal_perks'       => "قیمت ویژهٔ همکار برای فروشگاه‌ها\nتسویه با چک و خرید اعتباری\nکیف پول و پیگیری سفارش",
			'portal_wp_login'    => 'customers',
			// v1.13: wallet
			'wallet_enabled'     => 1,
			'wallet_audience'    => 'all',
			'wallet_topup'       => 1,
			'wallet_checkout'    => 1,
			'wallet_min'         => 100000,
			'wallet_max'         => 500000000,
			'wallet_presets'     => '1000000,5000000,10000000,50000000',
			'sms_wallet_text'    => 'کیف پول کوشا پلاس: {sign}{amount} — موجودی {balance}',
			// v1.25: order invoice
			'invoice_commission' => 1,
			'invoice_note'       => '',
		);
	}

	public static function all() {
		return wp_parse_args( get_option( self::OPT, array() ), self::defaults() );
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/** Settings page URL, optionally opened on a tab (sms, login, settle, cheque, credit, wallet, marketers, experience). */
	public static function url( $tab = '' ) {
		return admin_url( 'admin.php?page=kp-settings' ) . ( $tab ? '#kp-tab-' . $tab : '' );
	}

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_kp_test_sms', array( __CLASS__, 'handle_test_sms' ) );
		add_action( 'show_user_profile', array( __CLASS__, 'user_field' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'user_field' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'user_field_save' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'user_field_save' ) );
	}

	public static function menu() {
		add_submenu_page( KP_Admin::PARENT, 'تنظیمات کوشا پلاس', 'تنظیمات', 'manage_options', 'kp-settings', array( __CLASS__, 'render' ) );
	}

	public static function register() {
		register_setting( 'kp_group', self::OPT, array( 'sanitize_callback' => array( __CLASS__, 'sanitize' ) ) );
	}

	private static function clamp( $v, $min, $max ) {
		return max( $min, min( $max, (int) $v ) );
	}

	public static function sanitize( $in ) {
		$old = self::all();
		$in  = is_array( $in ) ? $in : array();
		$out = array();

		$out['username'] = isset( $in['username'] ) ? sanitize_text_field( $in['username'] ) : '';
		$out['password'] = ( isset( $in['password'] ) && $in['password'] !== '' ) ? sanitize_text_field( $in['password'] ) : $old['password'];
		$out['from']     = isset( $in['from'] ) ? preg_replace( '/[^0-9+]/', '', $in['from'] ) : '';
		$out['body_id']  = isset( $in['body_id'] ) ? preg_replace( '/\D/', '', $in['body_id'] ) : '';

		$text = isset( $in['sms_text'] ) ? sanitize_text_field( $in['sms_text'] ) : '';
		if ( strpos( $text, '{code}' ) === false ) {
			$defaults = self::defaults();
			$text     = $defaults['sms_text'];
		}
		$out['sms_text'] = $text;

		$out['code_length']      = self::clamp( isset( $in['code_length'] ) ? $in['code_length'] : 5, 4, 8 );
		$out['ttl']              = self::clamp( isset( $in['ttl'] ) ? $in['ttl'] : 120, 60, 600 );
		$out['resend']           = self::clamp( isset( $in['resend'] ) ? $in['resend'] : 60, 30, 300 );
		$out['max_attempts']     = self::clamp( isset( $in['max_attempts'] ) ? $in['max_attempts'] : 5, 3, 10 );
		$out['allow_register']   = empty( $in['allow_register'] ) ? 0 : 1;
		$out['redirect_account'] = empty( $in['redirect_account'] ) ? 0 : 1;
		$out['redirect_checkout'] = empty( $in['redirect_checkout'] ) ? 0 : 1;
		$out['guest_hint']       = empty( $in['guest_hint'] ) ? 0 : 1;

		$out['cash_discount']   = min( 90, max( 0, (float) ( isset( $in['cash_discount'] ) ? $in['cash_discount'] : 10 ) ) );
		$out['cheque_discount'] = min( 90, max( 0, (float) ( isset( $in['cheque_discount'] ) ? $in['cheque_discount'] : 5 ) ) );
		$out['default_days']    = self::clamp( isset( $in['default_days'] ) ? $in['default_days'] : 0, 0, 3650 );

		$txt = function ( $k ) use ( $in ) {
			return isset( $in[ $k ] ) ? sanitize_text_field( wp_unslash( $in[ $k ] ) ) : '';
		};
		$d = self::defaults();
		$out['payee_name']       = $txt( 'payee_name' );
		$out['payee_nid']        = preg_replace( '/\D/', '', KP_Auth::normalize_digits( $txt( 'payee_nid' ) ) );
		$out['max_cheques']      = self::clamp( isset( $in['max_cheques'] ) ? $in['max_cheques'] : 4, 1, 12 );
		$out['due_tolerance']    = self::clamp( isset( $in['due_tolerance'] ) ? $in['due_tolerance'] : 0, 0, 60 );
		$out['require_image']    = empty( $in['require_image'] ) ? 0 : 1;
		$out['inquiry_url']      = isset( $in['inquiry_url'] ) ? esc_url_raw( trim( wp_unslash( $in['inquiry_url'] ) ), array( 'https' ) ) : '';
		$out['inquiry_token']    = ( isset( $in['inquiry_token'] ) && '' !== $in['inquiry_token'] ) ? $txt( 'inquiry_token' ) : $old['inquiry_token'];
		$out['notify_status']    = empty( $in['notify_status'] ) ? 0 : 1;
		$out['remind_days']      = self::clamp( isset( $in['remind_days'] ) ? $in['remind_days'] : 3, 0, 30 );
		$out['sms_status_body']  = preg_replace( '/\D/', '', $txt( 'sms_status_body' ) );
		$out['sms_remind_body']  = preg_replace( '/\D/', '', $txt( 'sms_remind_body' ) );
		$out['sms_status_text']  = '' !== $txt( 'sms_status_text' ) ? $txt( 'sms_status_text' ) : $d['sms_status_text'];
		$out['sms_remind_text']  = '' !== $txt( 'sms_remind_text' ) ? $txt( 'sms_remind_text' ) : $d['sms_remind_text'];
		$out['sms_approve_body'] = preg_replace( '/\D/', '', $txt( 'sms_approve_body' ) );
		$out['sms_approve_text'] = $txt( 'sms_approve_text' ); // empty = no SMS on approval
		$out['support_phone']    = preg_replace( '/[^0-9+]/', '', KP_Auth::normalize_digits( $txt( 'support_phone' ) ) );
		$out['support_whatsapp'] = preg_replace( '/\D/', '', KP_Auth::normalize_digits( $txt( 'support_whatsapp' ) ) );
		$out['map_mode']         = in_array( $txt( 'map_mode' ), array( 'off', 'optional', 'required' ), true ) ? $txt( 'map_mode' ) : 'optional';
		$out['map_lat']          = is_numeric( $txt( 'map_lat' ) ) ? (string) max( -90, min( 90, (float) $txt( 'map_lat' ) ) ) : $d['map_lat'];
		$out['map_lng']          = is_numeric( $txt( 'map_lng' ) ) ? (string) max( -180, min( 180, (float) $txt( 'map_lng' ) ) ) : $d['map_lng'];
		$tiles                   = isset( $in['map_tiles'] ) ? trim( wp_unslash( $in['map_tiles'] ) ) : '';
		$out['map_tiles']        = ( 0 === strpos( $tiles, 'https://' ) && false !== strpos( $tiles, '{z}' ) ) ? sanitize_text_field( $tiles ) : $d['map_tiles'];

		// v1.9: credit purchase.
		$num = function ( $k ) use ( $in, $d ) {
			$v = isset( $in[ $k ] ) ? preg_replace( '/[^0-9.]/', '', KP_Auth::normalize_digits( wp_unslash( $in[ $k ] ) ) ) : '';
			return '' === $v ? (float) $d[ $k ] : (float) $v;
		};
		$out['credit_mode']        = 'required' === $txt( 'credit_mode' ) ? 'required' : 'optional';
		$out['credit_min']         = max( 1, $num( 'credit_min' ) );
		$out['credit_step']        = max( 1, $num( 'credit_step' ) );
		$out['credit_max']         = max( 0, $num( 'credit_max' ) );
		if ( $out['credit_max'] > 0 && $out['credit_max'] < $out['credit_min'] ) {
			$out['credit_max'] = $out['credit_min'];
		}
		$out['credit_ratio']       = min( 5, max( 1, $num( 'credit_ratio' ) ) );
		$out['credit_term']        = self::clamp( isset( $in['credit_term'] ) ? $in['credit_term'] : 12, 1, 60 );
		$out['credit_return_days'] = self::clamp( isset( $in['credit_return_days'] ) ? $in['credit_return_days'] : 7, 1, 60 );
		$out['credit_penalty']     = min( 1, max( 0, $num( 'credit_penalty' ) ) );
		$out['credit_court_city']  = $txt( 'credit_court_city' );
		$out['credit_otp']         = empty( $in['credit_otp'] ) ? 0 : 1;
		$out['credit_extra_terms'] = isset( $in['credit_extra_terms'] ) ? sanitize_textarea_field( wp_unslash( $in['credit_extra_terms'] ) ) : '';
		$out['company_name']       = $txt( 'company_name' );
		$out['company_reg']        = $txt( 'company_reg' );
		$out['company_address']    = $txt( 'company_address' );
		$out['company_phone']      = preg_replace( '/[^0-9+\-]/', '', KP_Auth::normalize_digits( $txt( 'company_phone' ) ) );
		$out['sms_sign_body']      = preg_replace( '/\D/', '', $txt( 'sms_sign_body' ) );
		$sign                      = isset( $in['sms_sign_text'] ) ? sanitize_textarea_field( wp_unslash( $in['sms_sign_text'] ) ) : '';
		$out['sms_sign_text']      = false !== strpos( $sign, '{code}' ) ? $sign : $d['sms_sign_text'];
		$out['sms_credit_body']    = preg_replace( '/\D/', '', $txt( 'sms_credit_body' ) );
		$out['sms_credit_text']    = $txt( 'sms_credit_text' ); // empty = no SMS

		// v1.10: clean account + marketers.
		$out['clean_account']     = empty( $in['clean_account'] ) ? 0 : 1;
		$out['mkt_enabled']       = empty( $in['mkt_enabled'] ) ? 0 : 1;
		$out['mkt_rate']          = min( 50, max( 0, $num( 'mkt_rate' ) ) );
		$out['mkt_wait_cheques']  = empty( $in['mkt_wait_cheques'] ) ? 0 : 1;
		$out['mkt_cookie_days']   = self::clamp( isset( $in['mkt_cookie_days'] ) ? $in['mkt_cookie_days'] : 90, 1, 365 );
		$out['mkt_months']        = self::clamp( isset( $in['mkt_months'] ) ? $in['mkt_months'] : 0, 0, 120 );
		$out['mkt_self_entry']    = empty( $in['mkt_self_entry'] ) ? 0 : 1;
		$out['mkt_login_field']   = empty( $in['mkt_login_field'] ) ? 0 : 1;
		$out['mkt_admin_orders']  = empty( $in['mkt_admin_orders'] ) ? 0 : 1;
		// v1.25: order invoice.
		$out['invoice_commission'] = empty( $in['invoice_commission'] ) ? 0 : 1;
		$out['invoice_note']       = $txt( 'invoice_note' );
		$out['sms_mkt_join_text'] = $txt( 'sms_mkt_join_text' );
		$out['sms_mkt_paid_text'] = $txt( 'sms_mkt_paid_text' );

		// v1.13: standalone login portal.
		$slug                    = sanitize_title( $txt( 'portal_slug' ) );
		$out['portal_slug']      = ( '' !== $slug && ! in_array( $slug, array( 'wp-admin', 'wp-login', 'wp-content', 'feed' ), true ) ) ? $slug : $d['portal_slug'];
		$out['portal_title']     = '' !== $txt( 'portal_title' ) ? $txt( 'portal_title' ) : $d['portal_title'];
		$out['portal_subtitle']  = $txt( 'portal_subtitle' );
		$out['portal_color']     = preg_match( '/^#[0-9a-fA-F]{6}$/', $txt( 'portal_color' ) ) ? strtolower( $txt( 'portal_color' ) ) : $d['portal_color'];
		$out['portal_logo']      = esc_url_raw( $txt( 'portal_logo' ) );
		$out['portal_perks']     = isset( $in['portal_perks'] ) ? sanitize_textarea_field( wp_unslash( $in['portal_perks'] ) ) : '';
		$out['portal_wp_login']  = in_array( $txt( 'portal_wp_login' ), array( 'open', 'customers' ), true ) ? $txt( 'portal_wp_login' ) : 'customers';

		// v1.13: wallet.
		$out['wallet_enabled']   = empty( $in['wallet_enabled'] ) ? 0 : 1;
		$out['wallet_audience']  = in_array( $txt( 'wallet_audience' ), array( 'all', 'colleagues' ), true ) ? $txt( 'wallet_audience' ) : 'all';
		$out['wallet_topup']     = empty( $in['wallet_topup'] ) ? 0 : 1;
		$out['wallet_checkout']  = empty( $in['wallet_checkout'] ) ? 0 : 1;
		$out['wallet_min']       = max( 1, $num( 'wallet_min' ) );
		$out['wallet_max']       = max( $out['wallet_min'], $num( 'wallet_max' ) );
		$presets                 = array_filter( array_map( 'floatval', preg_split( '/[^0-9.]+/', KP_Auth::normalize_digits( $txt( 'wallet_presets' ) ) ) ) );
		$out['wallet_presets']   = $presets ? implode( ',', array_slice( array_unique( $presets ), 0, 6 ) ) : $d['wallet_presets'];
		$out['sms_wallet_text']  = $txt( 'sms_wallet_text' );

		return $out;
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s = self::all();
		$n = self::OPT;
		?>
		<div class="wrap kp-settings" dir="rtl">
			<h1>تنظیمات کوشا پلاس</h1>
			<?php settings_errors(); // pages outside the Settings menu must print the «saved» notice themselves ?>
			<?php if ( isset( $_GET['kp_test'] ) ) : // phpcs:ignore ?>
				<div class="notice notice-<?php echo 'ok' === $_GET['kp_test'] ? 'success' : 'error'; // phpcs:ignore ?>"><p><?php echo esc_html( isset( $_GET['kp_msg'] ) ? wp_unslash( $_GET['kp_msg'] ) : '' ); // phpcs:ignore ?></p></div>
			<?php endif; ?>
			<form method="post" action="options.php" class="kp-settings-form">
				<?php settings_fields( 'kp_group' ); ?>
				<h2 data-tab="sms" data-label="پیامک">پنل ملی پیامک</h2>
				<table class="form-table">
					<tr><th>نام کاربری</th><td><input type="text" name="<?php echo $n; ?>[username]" value="<?php echo esc_attr( $s['username'] ); ?>" class="regular-text" dir="ltr"></td></tr>
					<tr><th>گذرواژه</th><td><input type="password" name="<?php echo $n; ?>[password]" value="" class="regular-text" dir="ltr" autocomplete="new-password" placeholder="<?php echo $s['password'] !== '' ? '•••••••• (ذخیره شده؛ برای تغییر بنویسید)' : ''; ?>"></td></tr>
					<tr><th>کد پترن (bodyId)</th><td><input type="text" name="<?php echo $n; ?>[body_id]" value="<?php echo esc_attr( $s['body_id'] ); ?>" class="regular-text" dir="ltr"><p class="description">پیشنهاد می‌شود. اگر پر شود، ارسال با پترن انجام می‌شود. پترن باید یک متغیر داشته باشد که کد در آن می‌نشیند.</p></td></tr>
					<tr><th>شمارهٔ ارسال‌کننده</th><td><input type="text" name="<?php echo $n; ?>[from]" value="<?php echo esc_attr( $s['from'] ); ?>" class="regular-text" dir="ltr"><p class="description">فقط وقتی کد پترن خالی است به کار می‌رود (ارسال ساده).</p></td></tr>
					<tr><th>متن پیامک (ارسال ساده)</th><td><input type="text" name="<?php echo $n; ?>[sms_text]" value="<?php echo esc_attr( $s['sms_text'] ); ?>" class="large-text"><p class="description">حتماً شامل <code>{code}</code> باشد.</p></td></tr>
				</table>
				<h2 data-tab="login" data-label="ورود">ورود با پیامک</h2>
				<table class="form-table">
					<tr><th>تعداد رقم کد</th><td><input type="number" min="4" max="8" name="<?php echo $n; ?>[code_length]" value="<?php echo (int) $s['code_length']; ?>"></td></tr>
					<tr><th>اعتبار کد (ثانیه)</th><td><input type="number" min="60" max="600" name="<?php echo $n; ?>[ttl]" value="<?php echo (int) $s['ttl']; ?>"></td></tr>
					<tr><th>فاصلهٔ ارسال دوباره (ثانیه)</th><td><input type="number" min="30" max="300" name="<?php echo $n; ?>[resend]" value="<?php echo (int) $s['resend']; ?>"></td></tr>
					<tr><th>بیشینهٔ تلاش نادرست</th><td><input type="number" min="3" max="10" name="<?php echo $n; ?>[max_attempts]" value="<?php echo (int) $s['max_attempts']; ?>"></td></tr>
					<tr><th>ثبت‌نام خودکار</th><td><label><input type="checkbox" name="<?php echo $n; ?>[allow_register]" value="1" <?php checked( $s['allow_register'] ); ?>> شمارهٔ ناشناخته با اولین ورود، حساب مشتری بسازد</label></td></tr>
					<tr><th>هدایت به صفحهٔ ورود</th><td><label><input type="checkbox" name="<?php echo $n; ?>[redirect_account]" value="1" <?php checked( $s['redirect_account'] ); ?>> «حساب من» ووکامرس برای مهمان به صفحهٔ ورود پیامکی برود</label></td></tr>
					<tr><th>ورود پیش از تسویه</th><td><label><input type="checkbox" name="<?php echo $n; ?>[redirect_checkout]" value="1" <?php checked( $s['redirect_checkout'] ); ?>> مهمانی که در سبد خرید دکمهٔ تسویه را بزند (یا مستقیم به برگهٔ تسویه برود) به برگهٔ ورود کوشا پلاس برود و پس از ورود به تسویه برگردد</label><p class="description">پرداخت سفارش از پیوند ایمیل و برگهٔ «سفارش دریافت شد» باز می‌مانند.</p></td></tr>
					<tr><th>یادآوری به مهمان</th><td><label><input type="checkbox" name="<?php echo $n; ?>[guest_hint]" value="1" <?php checked( $s['guest_hint'] ); ?>> در صفحهٔ محصولی که قیمت همکار دارد، به مهمان بگوید برای دیدن قیمت همکار وارد شود</label></td></tr>
				</table>
				<h2 data-tab="login">برگهٔ ورود مستقل</h2>
				<p class="description">برگهٔ ورود مشتریان، جدا از برگه‌های وردپرس و قالب، با طراحی تمام‌صفحه و سریع. نشانی کنونی: <a href="<?php echo esc_url( KP_Portal::url() ); ?>" target="_blank" rel="noopener" dir="ltr"><?php echo esc_html( KP_Portal::url() ); ?></a></p>
				<table class="form-table">
					<tr><th>نشانی برگه</th><td><code dir="ltr"><?php echo esc_html( trailingslashit( home_url() ) ); ?></code><input type="text" name="<?php echo $n; ?>[portal_slug]" value="<?php echo esc_attr( $s['portal_slug'] ); ?>" dir="ltr" size="14"><p class="description">فقط حروف لاتین، رقم و خط تیره. پس از تغییر، پیوندهای یکتا خودکار به‌روز می‌شوند.</p></td></tr>
					<tr><th>عنوان و زیرعنوان</th><td><input type="text" name="<?php echo $n; ?>[portal_title]" value="<?php echo esc_attr( $s['portal_title'] ); ?>" class="regular-text"><br><input type="text" name="<?php echo $n; ?>[portal_subtitle]" value="<?php echo esc_attr( $s['portal_subtitle'] ); ?>" class="large-text"></td></tr>
					<tr><th>رنگ برند</th><td><input type="color" name="<?php echo $n; ?>[portal_color]" value="<?php echo esc_attr( $s['portal_color'] ); ?>"></td></tr>
					<tr><th>نشانی تصویر لوگو</th><td><input type="url" name="<?php echo $n; ?>[portal_logo]" value="<?php echo esc_attr( $s['portal_logo'] ); ?>" class="large-text" dir="ltr" placeholder="https://…/logo.svg"><p class="description">خالی = لوگوی سفارشی قالب، یا نام سایت.</p></td></tr>
					<tr><th>مزیت‌ها (ستون کنار فرم)</th><td><textarea name="<?php echo $n; ?>[portal_perks]" rows="3" class="large-text"><?php echo esc_textarea( $s['portal_perks'] ); ?></textarea><p class="description">هر سطر یک مزیت. خالی = ستون کناری نمایش داده نمی‌شود.</p></td></tr>
					<tr><th>برگهٔ ورود وردپرس (wp-login.php)</th><td><select name="<?php echo $n; ?>[portal_wp_login]">
						<option value="customers" <?php selected( $s['portal_wp_login'], 'customers' ); ?>>مشتریان به برگهٔ ورود مستقل فرستاده شوند (پیشنهادی)</option>
						<option value="open" <?php selected( $s['portal_wp_login'], 'open' ); ?>>دست نخورد</option>
					</select><p class="description">کارکنان همیشه از پیوند «ورود کارکنان» پایین برگهٔ ورود مستقل (یا <code dir="ltr">wp-login.php?staff=1</code>) و از نشانی پیشخوان وارد می‌شوند؛ هیچ‌گاه راه ورود مدیر بسته نمی‌شود.</p></td></tr>
				</table>
				<h2 data-tab="settle" data-label="تسویه">تسویهٔ همکار</h2>
				<table class="form-table">
					<tr><th>تخفیف تسویه نقدی (٪)</th><td><input type="number" min="0" max="90" step="0.5" name="<?php echo $n; ?>[cash_discount]" value="<?php echo esc_attr( $s['cash_discount'] ); ?>"></td></tr>
					<tr><th>تخفیف تسویه با چک (٪)</th><td><input type="number" min="0" max="90" step="0.5" name="<?php echo $n; ?>[cheque_discount]" value="<?php echo esc_attr( $s['cheque_discount'] ); ?>"></td></tr>
					<tr><th>مدت تسویهٔ پیش‌فرض (روز)</th><td><input type="number" min="0" max="3650" name="<?php echo $n; ?>[default_days]" value="<?php echo (int) $s['default_days']; ?>"><p class="description">برای کالایی که مدت تسویه ندارد. این کالا در رأس‌گیری با همین مدت به‌حساب می‌آید.</p></td></tr>
				</table>
				<h2 data-tab="cheque" data-label="چک">چک و اعتبار همکار</h2>
				<table class="form-table">
					<tr><th>نام گیرندهٔ چک</th><td><input type="text" name="<?php echo $n; ?>[payee_name]" value="<?php echo esc_attr( $s['payee_name'] ); ?>" class="regular-text"><p class="description">همان نامی که همکار باید چک را در سامانهٔ صیاد به آن ثبت کند (مثلاً نام شرکت).</p></td></tr>
					<tr><th>شناسهٔ ملی / کد ملی گیرنده</th><td><input type="text" name="<?php echo $n; ?>[payee_nid]" value="<?php echo esc_attr( $s['payee_nid'] ); ?>" class="regular-text" dir="ltr"><p class="description">در برگهٔ تسویه با دکمهٔ کپی به همکار نشان داده می‌شود تا چک را در اپ بانک «ثبت» کند.</p></td></tr>
					<tr><th>بیشینهٔ تعداد چک در یک سپارش</th><td><input type="number" min="1" max="12" name="<?php echo $n; ?>[max_cheques]" value="<?php echo (int) $s['max_cheques']; ?>"></td></tr>
					<tr><th>رواداری سررسید (روز)</th><td><input type="number" min="0" max="60" name="<?php echo $n; ?>[due_tolerance]" value="<?php echo (int) $s['due_tolerance']; ?>"><p class="description">رأس چک‌ها (میانگین موزون تاریخ‌ها) تا این چند روز می‌تواند از سررسید مجاز دیرتر باشد.</p></td></tr>
					<tr><th>تصویر چک</th><td><label><input type="checkbox" name="<?php echo $n; ?>[require_image]" value="1" <?php checked( $s['require_image'] ); ?>> یادآوری بارگذاری تصویر چک در «چک‌های من» پررنگ نشان داده شود</label></td></tr>
					<tr><th>سقف اعتبار</th><td><p class="description">برای هر همکار در «کاربران ← ویرایش» تعیین می‌شود. اگر خالی باشد، سقفی ندارد.</p></td></tr>
				</table>
				<h2 data-tab="credit" data-label="خرید اعتباری" id="kp-credit">خرید اعتباری همکار (قرارداد و چک ضمانت)</h2>
				<p><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=kp-credit' ) ); ?>">درخواست‌های خرید اعتباری ←</a></p>
				<table class="form-table">
					<tr><th>الزام اعتبار برای تسویهٔ چکی</th><td><select name="<?php echo $n; ?>[credit_mode]">
						<option value="optional" <?php selected( $s['credit_mode'], 'optional' ); ?>>اختیاری — همکار بدون اعتبار هم مانند پیش با چک تسویه می‌کند (سقف از ویرایش کاربر)</option>
						<option value="required" <?php selected( $s['credit_mode'], 'required' ); ?>>الزامی — تسویه با چک فقط با اعتبار تأییدشده (قرارداد امضاشده + چک ضمانت)</option>
					</select></td></tr>
					<tr><th>کمترین مبلغ اعتبار</th><td><input type="text" name="<?php echo $n; ?>[credit_min]" value="<?php echo esc_attr( (float) $s['credit_min'] ); ?>" dir="ltr" class="regular-text"> <?php echo esc_html( get_woocommerce_currency_symbol() ); ?><p class="description">مبلغ پیش‌فرض فرم؛ همکار می‌تواند آن را افزایش دهد (نه کاهش).</p></td></tr>
					<tr><th>گام افزایش</th><td><input type="text" name="<?php echo $n; ?>[credit_step]" value="<?php echo esc_attr( (float) $s['credit_step'] ); ?>" dir="ltr" class="regular-text"></td></tr>
					<tr><th>بیشترین مبلغ اعتبار</th><td><input type="text" name="<?php echo $n; ?>[credit_max]" value="<?php echo esc_attr( (float) $s['credit_max'] ); ?>" dir="ltr" class="regular-text"><p class="description">۰ = بی‌سقف.</p></td></tr>
					<tr><th>ضریب چک ضمانت</th><td><input type="number" min="1" max="5" step="0.05" name="<?php echo $n; ?>[credit_ratio]" value="<?php echo esc_attr( (float) $s['credit_ratio'] ); ?>"> برابر مبلغ اعتبار</td></tr>
					<tr><th>مدت قرارداد</th><td><input type="number" min="1" max="60" name="<?php echo $n; ?>[credit_term]" value="<?php echo (int) $s['credit_term']; ?>"> ماه (با تمدید خودکار)</td></tr>
					<tr><th>مهلت استرداد چک ضمانت</th><td><input type="number" min="1" max="60" name="<?php echo $n; ?>[credit_return_days]" value="<?php echo (int) $s['credit_return_days']; ?>"> روز کاری پس از تسویهٔ کامل</td></tr>
					<tr><th>وجه التزام تأخیر</th><td><input type="text" name="<?php echo $n; ?>[credit_penalty]" value="<?php echo esc_attr( (float) $s['credit_penalty'] ); ?>" dir="ltr" size="6"> درصد مبلغ معوق در روز <p class="description">۰ = فقط خسارت تأخیر تأدیه (مادهٔ ۵۲۲ آ.د.م). بیشینه ۱.</p></td></tr>
					<tr><th>شهر مرجع قضایی</th><td><input type="text" name="<?php echo $n; ?>[credit_court_city]" value="<?php echo esc_attr( $s['credit_court_city'] ); ?>" class="regular-text" placeholder="مثلاً تهران"></td></tr>
					<tr><th>امضای پیامکی</th><td><label><input type="checkbox" name="<?php echo $n; ?>[credit_otp]" value="1" <?php checked( $s['credit_otp'] ); ?>> امضای قرارداد با رمز یک‌بارمصرف به شمارهٔ همراه متقاضی (پیشنهادی؛ ارزش اثباتی بیشتر)</label>
						<p class="description">کد پترن امضا (متغیر: کد): <input type="text" name="<?php echo $n; ?>[sms_sign_body]" value="<?php echo esc_attr( $s['sms_sign_body'] ); ?>" dir="ltr" size="10"> — اگر خالی باشد، با متن زیر (ارسال ساده) یا پترن ورود فرستاده می‌شود.</p>
						<textarea name="<?php echo $n; ?>[sms_sign_text]" rows="2" class="large-text"><?php echo esc_textarea( $s['sms_sign_text'] ); ?></textarea><p class="description"><code>{code}</code> الزامی، <code>{ref}</code> شناسهٔ قرارداد.</p></td></tr>
					<tr><th>پیامک وضعیت اعتبار</th><td><input type="text" name="<?php echo $n; ?>[sms_credit_text]" value="<?php echo esc_attr( $s['sms_credit_text'] ); ?>" class="large-text"><p class="description"><code>{status}</code> <code>{amount}</code> <code>{ref}</code> <code>{name}</code> — خالی = پیامک نفرست. کد پترن (متغیرها: وضعیت، مبلغ): <input type="text" name="<?php echo $n; ?>[sms_credit_body]" value="<?php echo esc_attr( $s['sms_credit_body'] ); ?>" dir="ltr" size="10"></p></td></tr>
					<tr><th colspan="2"><h3 style="margin:0">مشخصات فروشنده در قرارداد</h3></th></tr>
					<tr><th>نام حقوقی فروشنده</th><td><input type="text" name="<?php echo $n; ?>[company_name]" value="<?php echo esc_attr( $s['company_name'] ); ?>" class="regular-text"><p class="description">خالی = «نام گیرندهٔ چک». شناسهٔ ملی همان «شناسهٔ ملی گیرنده» بالاست.</p></td></tr>
					<tr><th>شمارهٔ ثبت</th><td><input type="text" name="<?php echo $n; ?>[company_reg]" value="<?php echo esc_attr( $s['company_reg'] ); ?>" class="regular-text" dir="ltr"></td></tr>
					<tr><th>نشانی فروشنده</th><td><input type="text" name="<?php echo $n; ?>[company_address]" value="<?php echo esc_attr( $s['company_address'] ); ?>" class="large-text"></td></tr>
					<tr><th>تلفن فروشنده</th><td><input type="text" name="<?php echo $n; ?>[company_phone]" value="<?php echo esc_attr( $s['company_phone'] ); ?>" dir="ltr"></td></tr>
					<tr><th>شرایط تکمیلی قرارداد</th><td><textarea name="<?php echo $n; ?>[credit_extra_terms]" rows="4" class="large-text"><?php echo esc_textarea( $s['credit_extra_terms'] ); ?></textarea><p class="description">هر سطر یک بند؛ به‌صورت مادهٔ «شرایط تکمیلی» به قرارداد افزوده می‌شود. <b>پیشنهاد جدی: متن قرارداد را پیش از بهره‌برداری به تأیید وکیل یا مشاور حقوقی خود برسانید.</b> قراردادهای امضاشده تغییر نمی‌کنند؛ تغییر تنظیمات فقط روی قراردادهای تازه اثر دارد.</p></td></tr>
				</table>
				<h2 data-tab="cheque">استعلام چک صیادی</h2>
				<table class="form-table">
					<tr><th>نشانی سرویس استعلام</th><td><input type="url" name="<?php echo $n; ?>[inquiry_url]" value="<?php echo esc_attr( $s['inquiry_url'] ); ?>" class="large-text" dir="ltr" placeholder="https://api.provider.ir/cheque/inquiry?sayad={sayad}&amp;nid={nid}"><p class="description">نشانی HTTPS سرویس استعلام (فینوتک، جیبیت یا سرویس بانک شما). <code>{sayad}</code> و <code>{nid}</code> جایگزین می‌شوند. اگر خالی باشد، فقط درستی شناسه بررسی و راهنمای استعلام رسمی نشان داده می‌شود. برنامه‌نویس می‌تواند با فیلتر <code>kp_cheque_inquiry</code> هر سرویسی را وصل کند.</p></td></tr>
					<tr><th>توکن سرویس</th><td><input type="password" name="<?php echo $n; ?>[inquiry_token]" value="" class="regular-text" dir="ltr" autocomplete="new-password" placeholder="<?php echo '' !== $s['inquiry_token'] ? '•••••••• (ذخیره شده)' : 'Bearer token'; ?>"></td></tr>
				</table>
				<h2 data-tab="cheque">اطلاع‌رسانی پیامکی چک</h2>
				<table class="form-table">
					<tr><th>پیامک تغییر وضعیت</th><td><label><input type="checkbox" name="<?php echo $n; ?>[notify_status]" value="1" <?php checked( $s['notify_status'] ); ?>> با هر تغییر وضعیت چک (دریافت، وصول، برگشت) به همکار پیامک برود</label></td></tr>
					<tr><th>یادآوری سررسید</th><td><input type="number" min="0" max="30" name="<?php echo $n; ?>[remind_days]" value="<?php echo (int) $s['remind_days']; ?>"> روز پیش از سررسید (۰ = خاموش)</td></tr>
					<tr><th>کد پترن تغییر وضعیت</th><td><input type="text" name="<?php echo $n; ?>[sms_status_body]" value="<?php echo esc_attr( $s['sms_status_body'] ); ?>" dir="ltr"><p class="description">متغیرهای پترن به ترتیب: شناسهٔ صیاد، وضعیت، مبلغ. خالی = ارسال ساده با متن زیر.</p></td></tr>
					<tr><th>متن تغییر وضعیت</th><td><input type="text" name="<?php echo $n; ?>[sms_status_text]" value="<?php echo esc_attr( $s['sms_status_text'] ); ?>" class="large-text"><p class="description"><code>{sayad}</code> <code>{status}</code> <code>{amount}</code> <code>{due}</code> <code>{order}</code></p></td></tr>
					<tr><th>کد پترن یادآوری</th><td><input type="text" name="<?php echo $n; ?>[sms_remind_body]" value="<?php echo esc_attr( $s['sms_remind_body'] ); ?>" dir="ltr"><p class="description">متغیرها به ترتیب: شناسهٔ صیاد، مبلغ، تاریخ سررسید.</p></td></tr>
					<tr><th>متن یادآوری</th><td><input type="text" name="<?php echo $n; ?>[sms_remind_text]" value="<?php echo esc_attr( $s['sms_remind_text'] ); ?>" class="large-text"></td></tr>
					<tr><th>پیامک تأیید همکاری</th><td><input type="text" name="<?php echo $n; ?>[sms_approve_text]" value="<?php echo esc_attr( $s['sms_approve_text'] ); ?>" class="large-text"><p class="description">خالی = پیامک نفرست. کد پترن (اختیاری؛ متغیر: نام کاربر): <input type="text" name="<?php echo $n; ?>[sms_approve_body]" value="<?php echo esc_attr( $s['sms_approve_body'] ); ?>" dir="ltr" size="10"></p></td></tr>
				</table>
				<h2 data-tab="wallet" data-label="کیف پول" id="kp-wallet">کیف پول مشتری</h2>
				<p><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=kp-wallet' ) ); ?>">کیف پول‌ها و تراکنش‌ها ←</a></p>
				<table class="form-table">
					<tr><th>کیف پول</th><td><label><input type="checkbox" name="<?php echo $n; ?>[wallet_enabled]" value="1" <?php checked( $s['wallet_enabled'] ); ?>> فعال باشد</label>
						<select name="<?php echo $n; ?>[wallet_audience]"><option value="all" <?php selected( $s['wallet_audience'], 'all' ); ?>>برای همهٔ مشتریان</option><option value="colleagues" <?php selected( $s['wallet_audience'], 'colleagues' ); ?>>فقط همکاران و بازاریابان</option></select></td></tr>
					<tr><th>شارژ آنلاین</th><td><label><input type="checkbox" name="<?php echo $n; ?>[wallet_topup]" value="1" <?php checked( $s['wallet_topup'] ); ?>> مشتری از «حساب من ← کیف پول» با درگاه‌های پرداخت فعال فروشگاه شارژ کند</label>
						<p class="description">کمترین <input type="text" name="<?php echo $n; ?>[wallet_min]" value="<?php echo esc_attr( (float) $s['wallet_min'] ); ?>" dir="ltr" size="12"> و بیشترین <input type="text" name="<?php echo $n; ?>[wallet_max]" value="<?php echo esc_attr( (float) $s['wallet_max'] ); ?>" dir="ltr" size="12"> <?php echo esc_html( get_woocommerce_currency_symbol() ); ?> در هر شارژ.</p>
						<p class="description">مبلغ‌های پیشنهادی (با ویرگول): <input type="text" name="<?php echo $n; ?>[wallet_presets]" value="<?php echo esc_attr( $s['wallet_presets'] ); ?>" dir="ltr" class="regular-text"></p></td></tr>
					<tr><th>پرداخت در تسویه</th><td><label><input type="checkbox" name="<?php echo $n; ?>[wallet_checkout]" value="1" <?php checked( $s['wallet_checkout'] ); ?>> در برگهٔ تسویه گزینهٔ «پرداخت از کیف پول» (کامل یا بخشی از مبلغ) نمایش داده شود</label>
						<p class="description">اگر موجودی کافی باشد سپارش بی‌درگاه ثبت می‌شود؛ وگرنه باقی‌مانده با درگاه یا چک پرداخت می‌شود. با لغو یا ناموفق شدن سپارش، مبلغ خودکار به کیف پول برمی‌گردد.</p></td></tr>
					<tr><th>پیامک تراکنش</th><td><input type="text" name="<?php echo $n; ?>[sms_wallet_text]" value="<?php echo esc_attr( $s['sms_wallet_text'] ); ?>" class="large-text"><p class="description"><code>{sign}</code> (+ یا −) <code>{amount}</code> <code>{balance}</code> <code>{note}</code> — خالی = نفرست.</p></td></tr>
				</table>
				<h2 data-tab="marketers" data-label="بازاریابان" id="kp-marketers">بازاریابان و پورسانت</h2>
				<p><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=kp-marketers' ) ); ?>">مدیریت بازاریابان و پورسانت‌ها ←</a></p>
				<table class="form-table">
					<tr><th>کد بازاریاب</th><td><label><input type="checkbox" name="<?php echo $n; ?>[mkt_enabled]" value="1" <?php checked( $s['mkt_enabled'] ); ?>> فعال باشد (پیوند معرفی، فیلد کد و ثبت پورسانت)</label></td></tr>
					<tr><th>درصد پورسانت پیش‌فرض</th><td><input type="text" name="<?php echo $n; ?>[mkt_rate]" value="<?php echo esc_attr( (float) $s['mkt_rate'] ); ?>" dir="ltr" size="6"> ٪ از مبلغ خالص هر سپارش مشتری معرفی‌شده <p class="description">مبلغ خالص = جمع سپارش منهای هزینهٔ ارسال، مالیات و مبلغ بازپرداخت‌شده (تخفیف تسویه کم می‌شود). برای هر بازاریاب می‌توان درصد جدا گذاشت.</p></td></tr>
					<tr><th>زمان قابل پرداخت شدن</th><td><label><input type="checkbox" name="<?php echo $n; ?>[mkt_wait_cheques]" value="1" <?php checked( $s['mkt_wait_cheques'] ); ?>> پورسانت سپارش چکی فقط پس از وصول همهٔ چک‌های آن قابل پرداخت شود (پیشنهادی)</label><p class="description">در هر حال سپارش باید «تکمیل‌شده» باشد. سپارش لغوشده یا بازپرداخت‌شده پورسانت ندارد.</p></td></tr>
					<tr><th>سپارش‌های ثبت‌شده توسط مدیر</th><td><label><input type="checkbox" name="<?php echo $n; ?>[mkt_admin_orders]" value="1" <?php checked( $s['mkt_admin_orders'] ); ?>> سپارشی که مدیر در پیشخوان برای مشتری معرفی‌شده می‌سازد (مثلاً سپارش تلفنی) هم پورسانت داشته باشد</label><p class="description">فقط سپارش‌هایی که پس از تاریخ معرفی مشتری ساخته شده‌اند؛ سپارش‌های قدیمی‌تر پورسانت نمی‌گیرند.</p></td></tr>
					<tr><th>فاکتور سپارش</th><td><label><input type="checkbox" name="<?php echo $n; ?>[invoice_commission]" value="1" <?php checked( $s['invoice_commission'] ); ?>> درصد و مبلغ پورسانت بازاریاب در فاکتوری که مشتری دانلود می‌کند هم نمایش داده شود</label><p class="description">نام و کد بازاریاب همیشه در فاکتور می‌آید؛ نسخهٔ مدیر همیشه پورسانت و وضعیت آن را نشان می‌دهد.</p>
						<input type="text" name="<?php echo $n; ?>[invoice_note]" value="<?php echo esc_attr( $s['invoice_note'] ); ?>" class="large-text" placeholder="مثلاً: کالای فروخته‌شده تا ۷ روز با فاکتور قابل مرجوع است."><p class="description">یادداشت پایین فاکتور (اختیاری).</p></td></tr>
					<tr><th>مدت تعلق پورسانت</th><td><input type="number" min="0" max="120" name="<?php echo $n; ?>[mkt_months]" value="<?php echo (int) $s['mkt_months']; ?>"> ماه از تاریخ معرفی مشتری <p class="description">۰ = تا زمانی که بازاریاب فعال است (همکاری با شرکت ادامه دارد). با غیرفعال کردن کد، از سپارش‌های بعدی پورسانتی ثبت نمی‌شود.</p></td></tr>
					<tr><th>ماندگاری پیوند معرفی</th><td><input type="number" min="1" max="365" name="<?php echo $n; ?>[mkt_cookie_days]" value="<?php echo (int) $s['mkt_cookie_days']; ?>"> روز (کسی که با پیوند وارد سایت شود و تا این مدت ثبت‌نام کند، به بازاریاب وصل می‌شود)</td></tr>
					<tr><th>وارد کردن کد</th><td>
						<label><input type="checkbox" name="<?php echo $n; ?>[mkt_login_field]" value="1" <?php checked( $s['mkt_login_field'] ); ?>> فیلد «کد بازاریاب» در برگهٔ ورود</label><br>
						<label><input type="checkbox" name="<?php echo $n; ?>[mkt_self_entry]" value="1" <?php checked( $s['mkt_self_entry'] ); ?>> مشتری بدون بازاریاب بتواند کد را بعداً در پیشخوان وارد کند</label>
						<p class="description">هر مشتری فقط یک بازاریاب دارد و نخستین معرف ماندگار است؛ تغییر آن فقط از ویرایش کاربر به دست مدیر.</p></td></tr>
					<tr><th>پیامک به بازاریاب</th><td>
						<input type="text" name="<?php echo $n; ?>[sms_mkt_join_text]" value="<?php echo esc_attr( $s['sms_mkt_join_text'] ); ?>" class="large-text"><p class="description">مشتری تازه — <code>{customer}</code>. خالی = نفرست.</p>
						<input type="text" name="<?php echo $n; ?>[sms_mkt_paid_text]" value="<?php echo esc_attr( $s['sms_mkt_paid_text'] ); ?>" class="large-text"><p class="description">ثبت پرداخت — <code>{amount}</code> <code>{ref}</code>. خالی = نفرست.</p></td></tr>
				</table>
				<h2 data-tab="experience" data-label="تجربهٔ مشتری">تجربهٔ مشتری</h2>
				<table class="form-table">
					<tr><th>پیشخوان تمیز</th><td><label><input type="checkbox" name="<?php echo $n; ?>[clean_account]" value="1" <?php checked( $s['clean_account'] ); ?>> متن پیش‌فرض ووکامرس بالای پیشخوان و شبکهٔ آیکون‌های قالب (وودمارت) پایین آن پنهان شود</label></td></tr>
				</table>
				<table class="form-table">
					<tr><th>تلفن پشتیبانی</th><td><input type="text" name="<?php echo $n; ?>[support_phone]" value="<?php echo esc_attr( $s['support_phone'] ); ?>" dir="ltr"></td></tr>
					<tr><th>واتس‌اپ پشتیبانی</th><td><input type="text" name="<?php echo $n; ?>[support_whatsapp]" value="<?php echo esc_attr( $s['support_whatsapp'] ); ?>" dir="ltr" placeholder="989121234567"></td></tr>
					<tr><th>محل فروشگاه روی نقشه</th><td><select name="<?php echo $n; ?>[map_mode]">
						<option value="off" <?php selected( $s['map_mode'], 'off' ); ?>>خاموش</option>
						<option value="optional" <?php selected( $s['map_mode'], 'optional' ); ?>>اختیاری</option>
						<option value="required" <?php selected( $s['map_mode'], 'required' ); ?>>الزامی (بدون انتخاب محل، سپارش ثبت نمی‌شود)</option>
					</select></td></tr>
					<tr><th>مرکز پیش‌فرض نقشه</th><td><input type="text" name="<?php echo $n; ?>[map_lat]" value="<?php echo esc_attr( $s['map_lat'] ); ?>" dir="ltr" size="10"> ، <input type="text" name="<?php echo $n; ?>[map_lng]" value="<?php echo esc_attr( $s['map_lng'] ); ?>" dir="ltr" size="10"><p class="description">عرض و طول جغرافیایی شهر شما.</p></td></tr>
					<tr><th>کاشی‌های نقشه</th><td><input type="text" name="<?php echo $n; ?>[map_tiles]" value="<?php echo esc_attr( $s['map_tiles'] ); ?>" class="large-text" dir="ltr"><p class="description">پیش‌فرض OpenStreetMap. می‌توانید نشانی کاشی سرویس دیگری (HTTPS) بگذارید.</p></td></tr>
				</table>
				<?php submit_button(); ?>
			</form>
			<div class="kp-settings-extra" data-tab="sms">
				<h2>پیامک آزمایشی</h2>
				<p>پیش از هر چیز، همین‌جا یک پیامک بفرستید تا اتصال به پنل سنجیده شود. نخست تنظیمات بالا را ذخیره کنید.</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="kp_test_sms">
					<?php wp_nonce_field( 'kp_test_sms' ); ?>
					<input type="text" name="mobile" placeholder="09123456789" dir="ltr" class="regular-text">
					<?php submit_button( 'ارسال پیامک آزمایشی', 'secondary', 'submit', false ); ?>
				</form>
			</div>
			<div class="kp-settings-extra" data-tab="login">
				<p class="description">کد کوتاه <code>[kousha_login]</code> هنوز کار می‌کند (برای جای‌دادن فرم در برگه‌ای دلخواه)، ولی همهٔ پیوندهای ورود فروشگاه به برگهٔ ورود مستقل می‌روند.</p>
			</div>
		</div>
		<?php
	}

	public static function handle_test_sms() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'kp_test_sms' );
		$mobile = KP_Auth::normalize_mobile( isset( $_POST['mobile'] ) ? wp_unslash( $_POST['mobile'] ) : '' );
		if ( '' === $mobile ) {
			$status = 'fail';
			$msg    = 'شمارهٔ موبایل درست نیست.';
		} else {
			$res = KP_SMS::send_otp( $mobile, str_repeat( '1', (int) self::get( 'code_length' ) ) );
			if ( is_wp_error( $res ) ) {
				$status = 'fail';
				$msg    = $res->get_error_message();
			} else {
				$status = 'ok';
				$msg    = 'پیامک به پنل سپرده شد. اگر نرسید، پاسخ پنل را بررسی کنید.';
			}
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'kp-settings', 'kp_test' => $status, 'kp_msg' => rawurlencode( $msg ) ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function user_field( $user ) {
		if ( ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}
		?>
		<h2>ورود با پیامک (کوشا پلاس)</h2>
		<table class="form-table"><tr>
			<th><label for="kp_mobile">موبایل</label></th>
			<td><input type="text" name="kp_mobile" id="kp_mobile" dir="ltr" class="regular-text" value="<?php echo esc_attr( get_user_meta( $user->ID, 'kp_mobile', true ) ); ?>">
			<p class="description">شمارهٔ ورود با پیامک. برای همکار کردن کاربر، نقش او را «همکار» بگذارید.</p></td>
		</tr>
		<?php if ( current_user_can( 'manage_woocommerce' ) ) : ?>
		<tr>
			<th><label for="kp_credit_limit">سقف اعتبار چک (<?php echo esc_html( get_woocommerce_currency_symbol() ); ?>)</label></th>
			<td><input type="text" name="kp_credit_limit" id="kp_credit_limit" dir="ltr" class="regular-text" value="<?php echo esc_attr( get_user_meta( $user->ID, 'kp_credit_limit', true ) ); ?>">
			<p class="description">مجموع چک‌های وصول‌نشدهٔ این همکار از این بیشتر نشود. خالی = بدون سقف.
			اکنون در گردش: <strong><?php echo wp_kses_post( wc_price( KP_Cheques::credit_used( $user->ID ) ) ); ?></strong> — <a href="<?php echo esc_url( admin_url( 'admin.php?page=kp-cheques&user_id=' . (int) $user->ID ) ); ?>">چک‌های این همکار</a>
			<?php $cr = KP_Credit::active_for( $user->ID ); ?>
			<br><?php echo $cr ? 'قرارداد اعتبار فعال: <a href="' . esc_url( admin_url( 'admin.php?page=kp-credit&id=' . (int) $cr->id ) ) . '"><code dir="ltr">' . esc_html( $cr->ref ) . '</code></a> — با «تأیید» یا «پایان» قرارداد، این سقف خودکار تنظیم می‌شود.' : '<a href="' . esc_url( admin_url( 'admin.php?page=kp-credit&q=' . rawurlencode( (string) get_user_meta( $user->ID, 'kp_mobile', true ) ) ) ) . '">درخواست‌های خرید اعتباری این همکار</a>'; ?></p></td>
		</tr>
		<?php endif; ?>
		<?php $store = KP_Account::store( $user->ID ); if ( '' !== $store['name'] ) : ?>
		<tr><th>فروشگاه</th><td><strong><?php echo esc_html( $store['name'] ); ?></strong> <?php echo esc_html( $store['address'] ); ?>
			<?php if ( $store['lat'] ) : ?> — <a target="_blank" rel="noopener" href="<?php echo esc_url( KP_Location::gmaps_url( $store['lat'], $store['lng'] ) ); ?>">نمایش روی نقشه</a><?php endif; ?></td></tr>
		<?php endif; ?>
		</table>
		<?php
	}

	public static function user_field_save( $user_id ) {
		if ( ! current_user_can( 'edit_user', $user_id ) || ! isset( $_POST['kp_mobile'] ) ) {
			return;
		}
		if ( isset( $_POST['kp_credit_limit'] ) && current_user_can( 'manage_woocommerce' ) ) {
			$limit = preg_replace( '/[^0-9.]/', '', KP_Auth::normalize_digits( wp_unslash( $_POST['kp_credit_limit'] ) ) );
			if ( '' === $limit || (float) $limit <= 0 ) {
				delete_user_meta( $user_id, 'kp_credit_limit' );
			} else {
				update_user_meta( $user_id, 'kp_credit_limit', wc_format_decimal( $limit ) );
			}
		}
		$raw = trim( wp_unslash( $_POST['kp_mobile'] ) );
		if ( '' === $raw ) {
			delete_user_meta( $user_id, 'kp_mobile' );
			return;
		}
		$mobile = KP_Auth::normalize_mobile( $raw );
		if ( '' === $mobile ) {
			return;
		}
		$other = KP_Auth::find_user_by_mobile( $mobile );
		if ( $other && (int) $other->ID !== (int) $user_id ) {
			return; // number already belongs to another account
		}
		update_user_meta( $user_id, 'kp_mobile', $mobile );
	}
}
