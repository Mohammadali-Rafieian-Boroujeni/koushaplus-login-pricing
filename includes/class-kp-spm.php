<?php
defined( 'ABSPATH' ) || exit;

/**
 * مرکز عملکرد و انگیزش بازاریابان (Sales Performance & Motivation Center) — module core.
 *
 *  - Settings in their own option (kp_spm_settings): a master switch and one switch per
 *    feature. Switching a feature off stops recording and display; data is always kept.
 *  - Capabilities: view the center, manage its rules, adjust points, pay money (finance),
 *    and the marketer's own panel. Granted once per CAPS_VERSION; filterable per role.
 *  - One daily cron (kp_spm_daily) that feature classes hook into via kp_spm_daily_run.
 *  - Admin page «مرکز عملکرد» under the Kousha Plus menu.
 * Pure helpers (sanitize, feature check) are unit-tested.
 */
class KP_Spm {

	const OPT          = 'kp_spm_settings';
	const PAGE         = 'kp-performance';
	const CRON         = 'kp_spm_daily';
	const CAPS_VERSION = '3';

	const CAP_VIEW     = 'kp_spm_view';
	const CAP_MANAGE   = 'kp_spm_manage';
	const CAP_POINTS   = 'kp_spm_adjust_points';
	const CAP_MARKETER = 'kp_spm_marketer';

	/* ---------- settings (pure parts unit-tested) ---------- */

	/** Feature key => label. Order = order on the settings screen. */
	public static function features() {
		return array(
			'events'      => __( 'ثبت رویدادهای فروش و فعالیت', 'koushaplus' ),
			'points'      => __( 'امتیازدهی', 'koushaplus' ),
			'levels'      => __( 'سطح‌بندی', 'koushaplus' ),
			'missions'    => __( 'مأموریت‌ها و چالش‌ها', 'koushaplus' ),
			'leaderboard' => __( 'رتبه‌بندی', 'koushaplus' ),
			'crm'         => __( 'مدیریت مشتریان و قیف فروش', 'koushaplus' ),
			'alerts'      => __( 'هشدارهای مدیریتی', 'koushaplus' ),
			'payouts'     => __( 'درخواست تسویه از سوی بازاریاب', 'koushaplus' ),
			'insights'    => __( 'دستیار تحلیل فروش', 'koushaplus' ),
			'invoices'    => __( 'فاکتورهای فروش حضوری (سرپرست فروش)', 'koushaplus' ),
			'invoice_entry' => __( 'درج فاکتور توسط بازاریاب در سایت', 'koushaplus' ),
		);
	}

	public static function defaults() {
		$d = array( 'enabled' => 1 );
		foreach ( array_keys( self::features() ) as $f ) {
			$d[ 'f_' . $f ] = 1;
		}
		return $d;
	}

	/** Whitelist + 0/1 for every switch; unknown keys dropped. */
	public static function sanitize( $in ) {
		$in  = is_array( $in ) ? $in : array();
		$out = array();
		foreach ( array_keys( self::defaults() ) as $k ) {
			$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
		}
		return $out;
	}

	/** Is $feature on, given these settings? (pure) */
	public static function feature_on( array $s, $feature ) {
		return ! empty( $s['enabled'] ) && ! empty( $s[ 'f_' . $feature ] );
	}

	public static function all() {
		$s = get_option( self::OPT, array() );
		return wp_parse_args( is_array( $s ) ? $s : array(), self::defaults() );
	}

	public static function enabled() {
		$s = self::all();
		return ! empty( $s['enabled'] );
	}

	/** Usage: if ( KP_Spm::on( 'points' ) ) … */
	public static function on( $feature ) {
		return self::feature_on( self::all(), $feature );
	}

	/* ---------- capabilities ---------- */

	/** Role => capabilities it receives (filterable: kp_spm_cap_roles; finance: kp_finance_roles). */
	public static function cap_map() {
		$map = array(
			'administrator' => array( self::CAP_VIEW, self::CAP_MANAGE, self::CAP_POINTS ),
			'shop_manager'  => array( self::CAP_VIEW ),
			'kp_marketer'   => array( self::CAP_MARKETER ),
			KP_Spm_Invoices::ROLE => array( self::CAP_VIEW, KP_Spm_Invoices::CAP ),
		);
		$map['administrator'][] = KP_Spm_Invoices::CAP;
		$map = (array) apply_filters( 'kp_spm_cap_roles', $map );
		foreach ( (array) apply_filters( 'kp_finance_roles', array( 'administrator' ) ) as $r ) {
			$map[ $r ]   = isset( $map[ $r ] ) ? (array) $map[ $r ] : array();
			$map[ $r ][] = KP_Spm_Audit::CAP;
		}
		return $map;
	}

	/** Every capability this module defines (for uninstall). */
	public static function all_caps() {
		return array( self::CAP_VIEW, self::CAP_MANAGE, self::CAP_POINTS, self::CAP_MARKETER, KP_Spm_Audit::CAP, KP_Spm_Invoices::CAP );
	}

	/** Add capabilities once per CAPS_VERSION (cheap option check on every load). */
	public static function ensure_caps( $force = false ) {
		// A lost supervisor role (role editor, reinstall) is rebuilt even when the version matches.
		if ( ! $force && get_option( 'kp_spm_caps' ) === self::CAPS_VERSION && get_role( KP_Spm_Invoices::ROLE ) ) {
			return;
		}
		if ( ! get_role( KP_Spm_Invoices::ROLE ) ) {
			add_role( KP_Spm_Invoices::ROLE, 'سرپرست فروش', array( 'read' => true, 'view_admin_dashboard' => true ) );
		}
		foreach ( self::cap_map() as $r => $caps ) {
			$role = get_role( $r );
			if ( ! $role ) {
				continue;
			}
			foreach ( array_unique( (array) $caps ) as $c ) {
				if ( ! $role->has_cap( $c ) ) {
					$role->add_cap( $c );
				}
			}
		}
		update_option( 'kp_spm_caps', self::CAPS_VERSION );
	}

	/* ---------- lifecycle ---------- */

	public static function install() {
		self::ensure_caps( true );
		self::schedule();
	}

	public static function maybe_install() {
		self::ensure_caps();
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( strtotime( 'tomorrow 02:30:00' ) - (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ), 'daily', self::CRON );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON );
	}

	/** Daily job: each feature hooks kp_spm_daily_run (only while the module is on). */
	public static function daily() {
		if ( self::enabled() ) {
			do_action( 'kp_spm_daily_run' );
		}
		update_option( 'kp_spm_last_daily', current_time( 'mysql' ), false );
	}

	public static function init() {
		load_plugin_textdomain( 'koushaplus', false, dirname( plugin_basename( KP_FILE ) ) . '/languages' );
		add_action( self::CRON, array( __CLASS__, 'daily' ) );
		add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 63 );
		add_action( 'admin_post_kp_spm_settings', array( __CLASS__, 'handle_settings' ) );
	}

	/* ---------- admin page ---------- */

	public static function admin_menu() {
		add_submenu_page( KP_Admin::PARENT, __( 'مرکز عملکرد بازاریابان', 'koushaplus' ), __( 'مرکز عملکرد', 'koushaplus' ), self::CAP_VIEW, self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function url( $args = array() ) {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::PAGE ) );
	}

	/** Health of the module: tables present and at their version, cron scheduled. */
	public static function health() {
		global $wpdb;
		$rows = array();
		foreach ( KP_Spm_Schema::tables() as $t ) {
			$name   = $wpdb->prefix . $t;
			$rows[] = array( $name, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $name ) ) === $name ); // phpcs:ignore
		}
		foreach ( array( KP_Marketer::table(), KP_Marketer::log_table(), KP_Spm_Audit::table() ) as $name ) {
			$rows[] = array( $name, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $name ) ) === $name ); // phpcs:ignore
		}
		return array(
			'tables'     => $rows,
			'schema'     => get_option( 'kp_spm_db' ) === KP_Spm_Schema::DB_VERSION,
			'ledger'     => get_option( 'kp_commissions_db' ) === KP_Marketer::DB_VERSION,
			'cron'       => (int) wp_next_scheduled( self::CRON ),
			'last_daily' => (string) get_option( 'kp_spm_last_daily', '' ),
		);
	}

	public static function render() {
		if ( ! current_user_can( self::CAP_VIEW ) ) {
			return;
		}
		$can = current_user_can( self::CAP_MANAGE );
		$msg = isset( $_GET['kp_saved'] ) && ( ! isset( $_GET['tab'] ) || ! in_array( sanitize_key( wp_unslash( $_GET['tab'] ) ), array( 'crm', 'missions' ), true ) ) ? __( 'ذخیره شد.', 'koushaplus' ) : ''; // phpcs:ignore
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'dashboard'; // phpcs:ignore
		$tab = in_array( $tab, array( 'dashboard', 'profile', 'crm', 'missions', 'leaderboard', 'points', 'events', 'settings', 'guide' ), true ) ? $tab : 'dashboard';
		$team = KP_Spm_Teams::scope(); // null = everyone; array = a supervisor's own team
		if ( null !== $team && ! in_array( $tab, array( 'dashboard', 'profile', 'guide' ), true ) ) {
			$tab = 'dashboard';
		}
		?>
		<div class="wrap kp-hub kp-spm" dir="rtl">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'مرکز عملکرد و انگیزش بازاریابان', 'koushaplus' ); ?></h1>
			<?php if ( $msg ) : ?><div class="notice notice-success is-dismissible"><p><?php echo esc_html( $msg ); ?></p></div><?php endif; ?>
			<?php if ( isset( $_GET['kp_err'] ) && ! in_array( $tab, array( 'crm', 'missions' ), true ) ) : // phpcs:ignore ?><div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'ثبت نشد: مقدار نامعتبر است یا دلیل (دست‌کم ۵ نویسه) نوشته نشده.', 'koushaplus' ); ?></p></div><?php endif; ?>
			<nav class="nav-tab-wrapper">
				<a class="nav-tab <?php echo in_array( $tab, array( 'dashboard', 'profile' ), true ) ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'داشبورد', 'koushaplus' ); ?></a>
				<?php if ( null === $team ) : ?>
				<a class="nav-tab <?php echo 'crm' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( self::url( array( 'tab' => 'crm' ) ) ); ?>"><?php esc_html_e( 'مشتریان و قیف', 'koushaplus' ); ?></a>
				<a class="nav-tab <?php echo 'missions' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( self::url( array( 'tab' => 'missions' ) ) ); ?>"><?php esc_html_e( 'مأموریت‌ها', 'koushaplus' ); ?></a>
				<a class="nav-tab <?php echo 'leaderboard' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( self::url( array( 'tab' => 'leaderboard' ) ) ); ?>"><?php esc_html_e( 'رتبه‌بندی', 'koushaplus' ); ?></a>
				<a class="nav-tab <?php echo 'points' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( self::url( array( 'tab' => 'points' ) ) ); ?>"><?php esc_html_e( 'امتیاز و سطح', 'koushaplus' ); ?></a>
				<a class="nav-tab <?php echo 'events' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( self::url( array( 'tab' => 'events' ) ) ); ?>"><?php esc_html_e( 'رویدادها و آمار', 'koushaplus' ); ?></a>
				<a class="nav-tab <?php echo 'settings' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( self::url( array( 'tab' => 'settings' ) ) ); ?>"><?php esc_html_e( 'تنظیمات و سلامت', 'koushaplus' ); ?></a>
				<?php endif; ?>
				<a class="nav-tab <?php echo 'guide' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( self::url( array( 'tab' => 'guide' ) ) ); ?>"><?php esc_html_e( 'راهنما', 'koushaplus' ); ?></a>
			</nav>
			<?php if ( null !== $team ) : ?><p class="description"><?php echo esc_html( sprintf( /* translators: %s: count */ __( 'نمای تیم شما: %s بازاریاب. فقط بازاریابان تیم خودتان را می‌بینید.', 'koushaplus' ), KP_Jalali::fa( count( $team ) ) ) ); ?></p><?php endif; ?>
			<?php if ( 'dashboard' === $tab ) : ?>
				<?php KP_Spm_Admin::render_dashboard(); ?>
			<?php elseif ( 'profile' === $tab ) : ?>
				<?php KP_Spm_Admin::render_profile(); ?>
			<?php elseif ( 'crm' === $tab ) : ?>
				<?php KP_Spm_Crm_View::render_admin(); ?>
			<?php elseif ( 'missions' === $tab ) : ?>
				<?php KP_Spm_Missions::render_admin(); ?>
			<?php elseif ( 'leaderboard' === $tab ) : ?>
				<?php KP_Spm_Leaderboard::render_admin(); ?>
			<?php elseif ( 'points' === $tab ) : ?>
				<?php KP_Spm_Points::render_admin(); ?>
			<?php elseif ( 'events' === $tab ) : ?>
				<?php KP_Spm_Events::render_admin(); ?>
			<?php elseif ( 'guide' === $tab ) : ?>
				<?php KP_Spm_Guide::render_admin(); ?>
			<?php else : ?>
			<?php
			$s = self::all();
			$h = self::health();
			?>
			<p class="description"><?php esc_html_e( 'اینجا می‌توانید هر بخش را روشن یا خاموش کنید؛ خاموش کردن فقط ثبت و نمایش را متوقف می‌کند و داده‌ها می‌مانند.', 'koushaplus' ); ?></p>

			<div class="kp-hub-panel" style="max-width:760px;margin-top:14px">
				<h2><?php esc_html_e( 'بخش‌ها', 'koushaplus' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="kp_spm_settings">
					<?php wp_nonce_field( 'kp_spm_settings' ); ?>
					<table class="form-table">
						<tr><th><?php esc_html_e( 'مرکز عملکرد', 'koushaplus' ); ?></th><td><label><input type="checkbox" name="kp_spm[enabled]" value="1" <?php checked( $s['enabled'] ); ?> <?php disabled( ! $can ); ?>> <?php esc_html_e( 'روشن (کلید اصلی همهٔ بخش‌ها)', 'koushaplus' ); ?></label></td></tr>
						<?php foreach ( self::features() as $f => $label ) : ?>
							<tr><th><?php echo esc_html( $label ); ?></th><td><label><input type="checkbox" name="kp_spm[f_<?php echo esc_attr( $f ); ?>]" value="1" <?php checked( $s[ 'f_' . $f ] ); ?> <?php disabled( ! $can ); ?>> <?php esc_html_e( 'روشن', 'koushaplus' ); ?></label></td></tr>
						<?php endforeach; ?>
					</table>
					<?php if ( $can ) : ?>
						<?php submit_button( __( 'ذخیرهٔ تنظیمات', 'koushaplus' ) ); ?>
					<?php else : ?>
						<p class="description"><?php esc_html_e( 'تغییر تنظیمات فقط برای مدیر کل است.', 'koushaplus' ); ?></p>
					<?php endif; ?>
				</form>
			</div>

			<div class="kp-hub-panel" style="max-width:760px;margin-top:14px">
				<h2><?php esc_html_e( 'سلامت سامانه', 'koushaplus' ); ?></h2>
				<table class="widefat striped">
					<tbody>
					<?php foreach ( $h['tables'] as $t ) : ?>
						<tr><td dir="ltr" style="text-align:left"><code><?php echo esc_html( $t[0] ); ?></code></td><td><?php echo $t[1] ? '<span style="color:#00631d">● ' . esc_html__( 'موجود', 'koushaplus' ) . '</span>' : '<span style="color:#b32d2e">● ' . esc_html__( 'ساخته نشده', 'koushaplus' ) . '</span>'; ?></td></tr>
					<?php endforeach; ?>
					<tr><td><?php esc_html_e( 'نسخهٔ جدول‌های مرکز عملکرد', 'koushaplus' ); ?></td><td><?php echo $h['schema'] ? '✔' : '✖'; ?></td></tr>
					<tr><td><?php esc_html_e( 'نسخهٔ دفتر پورسانت (پشتیبانی از پاداش)', 'koushaplus' ); ?></td><td><?php echo $h['ledger'] ? '✔' : '✖ ' . esc_html__( 'به‌روزرسانی در بارگذاری بعدی دوباره امتحان می‌شود؛ گزارش خطا در ووکامرس ← وضعیت ← گزارش‌ها (koushaplus).', 'koushaplus' ); ?></td></tr>
					<tr><td><?php esc_html_e( 'کار روزانه', 'koushaplus' ); ?></td><td><?php echo $h['cron'] ? esc_html( KP_Jalali::from_ymd( wp_date( 'Y-m-d', $h['cron'] ) ) . ' ' . wp_date( 'H:i', $h['cron'] ) ) : '✖'; ?><?php echo $h['last_daily'] ? ' — ' . esc_html__( 'آخرین اجرا:', 'koushaplus' ) . ' ' . esc_html( KP_Jalali::from_ymd( substr( $h['last_daily'], 0, 10 ) ) ) : ''; ?></td></tr>
					<tr><td><?php esc_html_e( 'آخرین بازسازی آمار روزانه', 'koushaplus' ); ?></td><td><?php $rb = (string) get_option( 'kp_spm_stats_rebuilt', '' ); echo $rb ? esc_html( KP_Jalali::from_ymd( substr( $rb, 0, 10 ) ) . ' ' . substr( $rb, 11, 5 ) ) : '—'; ?></td></tr>
					</tbody>
				</table>
			</div>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function handle_settings() {
		if ( ! current_user_can( self::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'دسترسی ندارید.', 'koushaplus' ) );
		}
		check_admin_referer( 'kp_spm_settings' );
		$before = self::all();
		$after  = self::sanitize( isset( $_POST['kp_spm'] ) ? wp_unslash( $_POST['kp_spm'] ) : array() ); // phpcs:ignore
		update_option( self::OPT, $after );
		if ( $after !== self::sanitize( $before ) ) {
			KP_Spm_Audit::log( 'spm_settings', 'option', 0, self::sanitize( $before ), $after );
		}
		wp_safe_redirect( self::url( array( 'tab' => 'settings', 'kp_saved' => 1 ) ) );
		exit;
	}
}
