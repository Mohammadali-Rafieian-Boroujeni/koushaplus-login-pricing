<?php
defined( 'ABSPATH' ) || exit;

/**
 * Admin hub: one top-level «کوشا پلاس» menu instead of pages scattered under
 * WooCommerce and Settings. The first page is an overview — what needs attention
 * today (overdue cheques, requests waiting, payable commissions, wallet totals)
 * and a setup checklist — with links into each module.
 */
class KP_Admin {

	const PARENT = 'kp';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 9 );
		add_action( 'admin_menu', array( __CLASS__, 'order_submenu' ), 999 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( KP_FILE ), array( __CLASS__, 'plugin_links' ) );
	}

	public static function menu() {
		$n = self::attention_count();
		add_menu_page( 'کوشا پلاس', 'کوشا پلاس' . ( $n ? ' <span class="awaiting-mod">' . (int) $n . '</span>' : '' ), 'manage_woocommerce', self::PARENT, array( __CLASS__, 'render' ), 'dashicons-store', 56 );
		add_submenu_page( self::PARENT, 'نمای کلی کوشا پلاس', 'نمای کلی', 'manage_woocommerce', self::PARENT, array( __CLASS__, 'render' ) );
	}

	/** Keep a sensible order whatever priority each module registered its page with. */
	public static function order_submenu() {
		global $submenu;
		if ( empty( $submenu[ self::PARENT ] ) ) {
			return;
		}
		$order = array( self::PARENT, 'kp-activity', 'kp-cheques', 'kp-credit', 'kp-wallet', 'kp-colleague-requests', 'kp-marketers', 'kp-performance', 'kp-offers', 'kp-stores', 'kp-settings' );
		usort( $submenu[ self::PARENT ], function ( $a, $b ) use ( $order ) {
			$ia = array_search( $a[2], $order, true );
			$ib = array_search( $b[2], $order, true );
			return ( false === $ia ? 99 : $ia ) <=> ( false === $ib ? 99 : $ib );
		} );
	}

	public static function plugin_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PARENT ) ) . '">نمای کلی</a>', '<a href="' . esc_url( KP_Settings::url() ) . '">تنظیمات</a>' );
		return $links;
	}

	public static function is_kp_screen() {
		$page = isset( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : ''; // phpcs:ignore
		return self::PARENT === $page || 0 === strpos( $page, 'kp-' );
	}

	public static function assets() {
		if ( ! self::is_kp_screen() ) {
			return;
		}
		wp_enqueue_style( 'kp-admin-ui', KP_URL . 'assets/kp-admin.css', array(), KP_VERSION );
		wp_enqueue_script( 'kp-admin-ui', KP_URL . 'assets/kp-admin-ui.js', array(), KP_VERSION, true );
	}

	/* ---------- overview ---------- */

	private static function attention_count() {
		$n = KP_Colleague_Request::pending_count();
		$c = KP_Credit::counts();
		$n += ( isset( $c['pending'] ) ? $c['pending'] : 0 ) + ( isset( $c['received'] ) ? $c['received'] : 0 );
		return $n;
	}

	/** Setup checklist: array( label, done, link ). */
	public static function checklist() {
		$s = KP_Settings::all();
		return array(
			array( 'پنل پیامک (نام کاربری، گذرواژه و پترن یا شمارهٔ ارسال)', '' !== $s['username'] && '' !== $s['password'] && ( '' !== $s['body_id'] || '' !== $s['from'] ), KP_Settings::url( 'sms' ) ),
			array( 'برگهٔ ورود مستقل در دسترس است', true, KP_Portal::url() ),
			array( 'نام و شناسهٔ ملی گیرندهٔ چک', '' !== $s['payee_name'] && '' !== $s['payee_nid'], KP_Settings::url( 'cheque' ) ),
			array( 'مشخصات فروشنده در قرارداد خرید اعتباری', ! KP_Credit::seller_missing(), KP_Settings::url( 'credit' ) ),
			array( 'تلفن یا واتس‌اپ پشتیبانی', '' !== $s['support_phone'] || '' !== $s['support_whatsapp'], KP_Settings::url( 'experience' ) ),
			array( 'درگاه پرداخت برای شارژ کیف پول', ! KP_Wallet::enabled() || KP_Wallet::topup_gateways(), admin_url( 'admin.php?page=wc-settings&tab=checkout' ) ),
		);
	}

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$overdue = KP_Cheques::query( array( 'window' => 'overdue', 'limit' => 500 ) );
		$week    = KP_Cheques::query( array( 'window' => 'week', 'limit' => 500 ) );
		$credit  = KP_Credit::counts();
		$mkt     = KP_Marketer::totals();
		$req     = KP_Colleague_Request::pending_count();
		$wallet  = KP_Wallet::summary();
		$check   = self::checklist();
		$done    = count( array_filter( $check, function ( $c ) { return $c[1]; } ) );
		$sum     = function ( $rows ) { return array_sum( wp_list_pluck( $rows, 'amount' ) ); };
		$card    = function ( $tone, $icon, $label, $value, $sub, $url, $cta ) {
			echo '<a class="kp-hub-card kp-hub-card--' . esc_attr( $tone ) . '" href="' . esc_url( $url ) . '"><span class="kp-hub-card__icon" aria-hidden="true">' . esc_html( $icon ) . '</span><span class="kp-hub-card__label">' . esc_html( $label ) . '</span><b class="kp-hub-card__value">' . wp_kses_post( $value ) . '</b><span class="kp-hub-card__sub">' . wp_kses_post( $sub ) . '</span><span class="kp-hub-card__cta">' . esc_html( $cta ) . ' ←</span></a>';
		};
		?>
		<div class="wrap kp-hub" dir="rtl">
			<header class="kp-hub__head">
				<div><h1>کوشا پلاس</h1><p>آنچه امروز نیاز به رسیدگی دارد، و میان‌بر همهٔ بخش‌ها.</p></div>
				<div class="kp-hub__head-actions"><a class="button" href="<?php echo esc_url( KP_Portal::url() ); ?>" target="_blank" rel="noopener">برگهٔ ورود مشتری ↗</a> <a class="button button-primary" href="<?php echo esc_url( KP_Settings::url() ); ?>">تنظیمات</a></div>
			</header>

			<section class="kp-hub-grid">
				<?php
				$card( $overdue ? 'danger' : 'ok', '🧾', 'چک سررسیدگذشته', KP_Jalali::fa( count( $overdue ) ) . ' فقره', wc_price( $sum( $overdue ) ) . ' — این هفته: ' . KP_Jalali::fa( count( $week ) ) . ' فقره', admin_url( 'admin.php?page=kp-cheques&window=overdue' ), 'چک‌های همکاران' );
				$card( $req ? 'warn' : 'ok', '🤝', 'درخواست همکاری در انتظار', KP_Jalali::fa( $req ), 'تأیید = قیمت همکار و تسویهٔ چکی', admin_url( 'admin.php?page=kp-colleague-requests' ), 'بررسی درخواست‌ها' );
				$cp = ( isset( $credit['pending'] ) ? $credit['pending'] : 0 ) + ( isset( $credit['received'] ) ? $credit['received'] : 0 );
				$card( $cp ? 'warn' : 'ok', '💳', 'درخواست خرید اعتباری باز', KP_Jalali::fa( $cp ), 'فعال: ' . KP_Jalali::fa( isset( $credit['approved'] ) ? $credit['approved'] : 0 ) . ' قرارداد', admin_url( 'admin.php?page=kp-credit' ), 'خرید اعتباری' );
				$card( $mkt['approved']['s'] > 0 ? 'warn' : 'ok', '📣', 'پورسانت قابل پرداخت', wc_price( $mkt['approved']['s'] ), KP_Jalali::fa( $mkt['approved']['n'] ) . ' سپارش — در انتظار: ' . wc_price( $mkt['pending']['s'] ), admin_url( 'admin.php?page=kp-marketers&tab=commissions&status=approved' ), 'بازاریابان' );
				$carts = KP_Activity::carts();
				$card( 'ok', '🟢', 'کاربران آنلاین الان', KP_Jalali::fa( KP_Activity::online_count() ), 'فعالیت در ' . KP_Jalali::fa( KP_Activity::online_window() / 60 ) . ' دقیقهٔ اخیر', KP_Activity::admin_url( array( 'when' => 'now' ) ), 'واردشده‌ها' );
				$card( $carts ? 'warn' : 'ok', '🛒', 'سبد خرید باز', KP_Jalali::fa( count( $carts ) ), 'ارزش ' . wc_price( array_sum( wp_list_pluck( $carts, 'value' ) ) ), KP_Activity::admin_url( array( 'tab' => 'carts' ) ), 'در سبد خرید' );
				$card( 'info', '👛', 'موجودی کیف پول مشتریان', wc_price( $wallet['balance'] ), KP_Jalali::fa( $wallet['wallets'] ) . ' کیف پول — شارژ ۳۰ روز: ' . wc_price( $wallet['topup30'] ), admin_url( 'admin.php?page=kp-wallet' ), 'کیف پول' );
				?>
			</section>

			<div class="kp-hub-cols">
				<section class="kp-hub-panel">
					<h2>راه‌اندازی <span class="kp-hub-badge"><?php echo esc_html( KP_Jalali::fa( $done ) . ' از ' . KP_Jalali::fa( count( $check ) ) ); ?></span></h2>
					<div class="kp-hub-progress"><span style="width:<?php echo (int) round( 100 * $done / max( 1, count( $check ) ) ); ?>%"></span></div>
					<ul class="kp-hub-check">
						<?php foreach ( $check as $c ) : ?>
							<li class="<?php echo $c[1] ? 'is-done' : ''; ?>"><span aria-hidden="true"><?php echo $c[1] ? '✓' : '○'; ?></span> <?php echo esc_html( $c[0] ); ?><?php if ( ! $c[1] ) : ?> — <a href="<?php echo esc_url( $c[2] ); ?>">تکمیل</a><?php endif; ?></li>
						<?php endforeach; ?>
					</ul>
				</section>
				<section class="kp-hub-panel">
					<h2>میان‌برها</h2>
					<ul class="kp-hub-links">
						<li><a href="<?php echo esc_url( admin_url( 'admin.php?page=kp-wallet&tab=adjust' ) ); ?>">👛 شارژ / کسر دستی کیف پول</a></li>
						<li><a href="<?php echo esc_url( admin_url( 'admin.php?page=kp-marketers&tab=add' ) ); ?>">📣 افزودن بازاریاب</a></li>
						<li><a href="<?php echo esc_url( KP_Supervisor::admin_url() ); ?>">🧭 سرپرستان فروش و تیم‌ها</a></li>
						<li><a href="<?php echo esc_url( admin_url( 'admin.php?page=kp-cheques&window=week' ) ); ?>">🗓 سررسید چک‌های این هفته</a></li>
						<li><a href="<?php echo esc_url( admin_url( 'admin.php?page=kp-offers' ) ); ?>">🎁 هدیه‌های کالایی</a></li>
						<li><a href="<?php echo esc_url( admin_url( 'admin.php?page=kp-stores' ) ); ?>">📍 فروشگاه‌ها روی نقشه</a></li>
						<li><a href="<?php echo esc_url( admin_url( 'users.php?role=' . KP_ROLE ) ); ?>">👥 همکاران</a></li>
					</ul>
					<p class="kp-hub-meta">نسخهٔ <?php echo esc_html( KP_Jalali::fa( KP_VERSION ) ); ?> — نشانی ورود مشتریان: <code dir="ltr"><?php echo esc_html( KP_Portal::url() ); ?></code></p>
				</section>
			</div>
		</div>
		<?php
	}
}
