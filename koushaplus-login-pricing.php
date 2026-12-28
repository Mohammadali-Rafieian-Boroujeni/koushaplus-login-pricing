<?php
/**
 * Plugin Name: Koushaplus Login & Dual Pricing
 * Description: ورود پیامکی مستقل، قیمت همکار، کیف پول، تسویه نقدی/چک با رأس‌گیری، ثبت و پیگیری چک صیادی، استعلام چک، پیشخوان مشتری، محل فروشگاه روی نقشه، هدیهٔ کالایی همکار، یاب فروشگاه نزدیک، درخواست همکاری، خرید اعتباری با قرارداد الکترونیکی و چک ضمانت، بازاریابان با کد معرفی و پورسانت، و سرپرستان فروش با تیم و هدف ماهانه — ویژهٔ پخش مویرگی.
 * Version: 1.33.0
 * Requires PHP: 7.4
 * WC requires at least: 7.0
 * Text Domain: koushaplus
 */

defined( 'ABSPATH' ) || exit;

define( 'KP_VERSION', '1.33.0' );
define( 'KP_FILE', __FILE__ );
define( 'KP_PATH', plugin_dir_path( __FILE__ ) );
define( 'KP_URL', plugin_dir_url( __FILE__ ) );
define( 'KP_ROLE', 'kp_colleague' );

/**
 * Autoloader: KP_Foo_Bar → includes/class-kp-foo-bar.php.
 * Classes load only when first used, so a module that is never touched costs nothing.
 */
spl_autoload_register( function ( $class ) {
	if ( 0 !== strpos( $class, 'KP_' ) ) {
		return;
	}
	$file = KP_PATH . 'includes/class-' . strtolower( str_replace( '_', '-', $class ) ) . '.php';
	if ( is_readable( $file ) ) {
		require_once $file;
	}
} );

/**
 * Bootstrap. Each module is a class that may define:
 *   init()           — hooks, run on plugins_loaded when WooCommerce is active;
 *   install()        — tables / options, run on activation;
 *   maybe_install()  — cheap version check, run on every load to upgrade in place.
 */
class KP_Plugin {

	/** Modules in start order (settings and the admin hub first). */
	public static function modules() {
		return array(
			'KP_Settings',
			'KP_Admin',
			'KP_Spm',
			'KP_Spm_Schema',
			'KP_Spm_Audit',
			'KP_Spm_Events',
			'KP_Spm_Stats',
			'KP_Spm_Points',
			'KP_Spm_Levels',
			'KP_Spm_Admin',
			'KP_Spm_Crm',
			'KP_Spm_Missions',
			'KP_Spm_Leaderboard',
			'KP_Spm_Invoices',
			'KP_Spm_Report',
			'KP_Auth',
			'KP_Portal',
			'KP_Pricing',
			'KP_Settlement',
			'KP_Cheques',
			'KP_Cheques_Admin',
			'KP_Inquiry',
			'KP_Location',
			'KP_Account',
			'KP_Offers',
			'KP_Offers_Admin',
			'KP_Qty_Step',
			'KP_Brand_Filter',
			'KP_Stores',
			'KP_Colleague_Request',
			'KP_Credit',
			'KP_Marketer',
			'KP_Supervisor',
			'KP_Wallet',
			'KP_Activity',
			'KP_Invoice',
			'KP_App',
			'KP_Share',
		);
	}

	private static function each( $method ) {
		foreach ( self::modules() as $m ) {
			if ( method_exists( $m, $method ) ) {
				call_user_func( array( $m, $method ) );
			}
		}
	}

	public static function activate() {
		self::ensure_role();
		self::each( 'install' );
		delete_option( 'kp_rewrite_ver' ); // re-flush rewrite rules (account endpoints, login portal)
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( KP_Cheques_Admin::CRON );
		KP_Spm::unschedule();
		wp_clear_scheduled_hook( KP_Spm_Events::BF_HOOK );
		flush_rewrite_rules( false );
	}

	public static function ensure_role() {
		$roles = array( KP_ROLE => 'همکار', KP_Marketer::ROLE => 'بازاریاب' );
		foreach ( $roles as $role => $label ) {
			if ( get_role( $role ) ) {
				continue;
			}
			$customer = get_role( 'customer' );
			add_role( $role, $label, $customer ? $customer->capabilities : array( 'read' => true ) );
		}
	}

	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', function () {
				echo '<div class="notice notice-error"><p>افزونهٔ «ورود و دوقیمتی کوشا پلاس» به ووکامرس نیاز دارد.</p></div>';
			} );
			return;
		}
		self::ensure_role();
		self::each( 'maybe_install' );
		self::each( 'init' );
	}

	/** Orders are read and written only through WC_Order, so HPOS is supported. */
	public static function declare_hpos() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', KP_FILE, true );
		}
	}
}

register_activation_hook( __FILE__, array( 'KP_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'KP_Plugin', 'deactivate' ) );
add_action( 'before_woocommerce_init', array( 'KP_Plugin', 'declare_hpos' ) );
add_action( 'plugins_loaded', array( 'KP_Plugin', 'init' ) );
