<?php
defined( 'ABSPATH' ) || exit;

/**
 * لاگ ممیزی — an append-only record of sensitive manager actions (commission payouts,
 * wallet adjustments, marketer code / rate / status changes, customer reassignment).
 * Rows are only ever inserted; nothing in the plugin updates or deletes them.
 *
 * Finance capability: paying commissions and moving wallet money manually need
 * KP_Spm_Audit::CAP, not just manage_woocommerce. KP_Spm grants it (administrators by
 * default, filter kp_finance_roles).
 */
class KP_Spm_Audit {

	const DB_VERSION = '1';
	const CAP        = 'kp_spm_payouts';

	/* ---------- pure helpers (unit-tested) ---------- */

	/** JSON for the before / after columns: scalars and small arrays only, capped length. */
	public static function encode( $data ) {
		if ( null === $data || '' === $data || array() === $data ) {
			return '';
		}
		$json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE );
		return is_string( $json ) ? substr( $json, 0, 2000 ) : '';
	}

	/** Labels for the actions this plugin writes. */
	public static function actions() {
		return array(
			'commission_pay'    => 'ثبت پرداخت پورسانت',
			'wallet_adjust'     => 'اصلاح دستی کیف پول',
			'wallet_refund'     => 'بازگشت وجه به کیف پول',
			'marketer_create'   => 'ایجاد بازاریاب',
			'marketer_update'   => 'ویرایش بازاریاب',
			'marketer_toggle'   => 'فعال / غیرفعال کردن کد بازاریاب',
			'marketer_reassign' => 'تغییر بازاریاب مشتری',
			'supervisor_create' => 'ایجاد سرپرست فروش',
			'supervisor_update' => 'ویرایش سرپرست و تیم',
			'supervisor_remove' => 'برداشتن سرپرستی',
			'spm_settings'      => 'تنظیمات مرکز عملکرد',
			'spm_backfill'      => 'افزودن سوابق گذشته به رویدادها',
			'spm_stats_rebuild' => 'بازسازی آمار روزانه',
			'spm_rules'         => 'قوانین امتیاز و سطح‌ها',
			'spm_points_adjust' => 'اصلاح دستی امتیاز',
			'spm_level_set'     => 'تغییر دستی سطح',
			'spm_levels_run'    => 'ارزیابی دستی سطح‌ها',
			'spm_lead_add'      => 'ثبت سرنخ توسط مدیر',
			'spm_lead_status'   => 'تغییر وضعیت «خریدار» توسط مدیر',
			'spm_lead_transfer' => 'انتقال سرنخ به بازاریاب دیگر',
			'spm_crm_import'    => 'ورود سوابق مشتریان به CRM',
			'spm_mission_save'  => 'ذخیرهٔ مأموریت',
			'spm_mission_status' => 'تغییر وضعیت مأموریت',
			'spm_mission_reward' => 'تأیید / رد پاداش نقدی مأموریت',
			'spm_leaderboard_settings' => 'تنظیمات رتبه‌بندی',
			'spm_invoice_save'     => 'ذخیرهٔ فاکتور',
			'spm_invoice_register' => 'ثبت نهایی فاکتور',
			'spm_invoice_edit'     => 'ویرایش مالی فاکتور ثبت‌شده',
			'spm_invoice_cancel'   => 'لغو فاکتور',
			'spm_invoice_approve'  => 'تأیید مالی پورسانت فاکتور',
		);
	}

	/* ---------- capability ---------- */

	public static function can_pay() {
		return current_user_can( self::CAP );
	}

	/* ---------- storage ---------- */

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'kp_audit';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE $t (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
			action varchar(32) NOT NULL DEFAULT '',
			object_type varchar(20) NOT NULL DEFAULT '',
			object_id bigint(20) unsigned NOT NULL DEFAULT 0,
			before_data text NOT NULL,
			after_data text NOT NULL,
			note varchar(255) NOT NULL DEFAULT '',
			ip varchar(45) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY object (object_type, object_id),
			KEY actor_created (actor_id, created_at),
			KEY action_created (action, created_at)
		) {$wpdb->get_charset_collate()};" );
		update_option( 'kp_audit_db', self::DB_VERSION );
	}

	public static function maybe_install() {
		if ( get_option( 'kp_audit_db' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Record one action. Never throws and never blocks the action itself.
	 * $object_type: user | order | commission | wallet …
	 */
	public static function log( $action, $object_type, $object_id, $before = null, $after = null, $note = '' ) {
		global $wpdb;
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : ''; // phpcs:ignore
		$wpdb->insert( self::table(), array( // phpcs:ignore
			'actor_id'    => get_current_user_id(),
			'action'      => sanitize_key( $action ),
			'object_type' => sanitize_key( $object_type ),
			'object_id'   => (int) $object_id,
			'before_data' => self::encode( $before ),
			'after_data'  => self::encode( $after ),
			'note'        => sanitize_text_field( substr( (string) $note, 0, 255 ) ),
			'ip'          => substr( $ip, 0, 45 ),
			'created_at'  => current_time( 'mysql' ),
		) );
	}

	/** Latest entries for one object (newest first). */
	public static function for_object( $object_type, $object_id, $limit = 50 ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE object_type = %s AND object_id = %d ORDER BY id DESC LIMIT %d', $object_type, $object_id, max( 1, (int) $limit ) ) ); // phpcs:ignore
	}

	public static function label( $action ) {
		$all = self::actions();
		return isset( $all[ $action ] ) ? $all[ $action ] : $action;
	}

	public static function init() {}
}
