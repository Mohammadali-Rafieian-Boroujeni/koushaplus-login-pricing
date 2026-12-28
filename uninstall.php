<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
// Only the settings are removed. Users, the colleague role, price data and the
// cheque registry ({prefix}kp_cheques) and signed credit contracts ({prefix}kp_credit), marketer commissions ({prefix}kp_commissions) — financial and legal records — are kept on purpose.
delete_option( 'kp_settings' );
delete_option( 'kp_login_page_id' );
delete_option( 'kp_rewrite_ver' );
wp_clear_scheduled_hook( 'kp_cheque_daily' );
wp_clear_scheduled_hook( 'kp_spm_daily' );
wp_clear_scheduled_hook( 'kp_spm_backfill_batch' );
delete_option( 'kp_spm_backfill' );
delete_option( 'kp_spm_stats_rebuilt' );
// Kept on purpose as well: the audit log ({prefix}kp_audit), commission history ({prefix}kp_commission_log)
// and every performance-center table (events, points, leads, missions …). Only settings and capabilities go.
delete_option( 'kp_spm_settings' );
delete_option( 'kp_spm_last_daily' );
delete_option( 'kp_spm_rules' );
delete_option( 'kp_spm_levels' );
delete_option( 'kp_spm_levels_month' );
delete_option( 'kp_spm_crm_import' );
delete_option( 'kp_spm_leaderboard' );
foreach ( wp_roles()->role_objects as $kp_r ) {
	foreach ( array( 'kp_spm_view', 'kp_spm_manage', 'kp_spm_adjust_points', 'kp_spm_marketer', 'kp_spm_payouts', 'kp_spm_invoices' ) as $kp_cap ) {
		$kp_r->remove_cap( $kp_cap );
	}
}
delete_option( 'kp_spm_caps' );
// App and alerts (v1.29.0): settings and who has seen which alert.
delete_option( 'kp_app' );
delete_option( 'kp_app_icons' );
$kp_up = wp_upload_dir( null, false );
foreach ( (array) glob( $kp_up['basedir'] . '/kp-app/*.png' ) as $kp_f ) {
	wp_delete_file( $kp_f ); // phone icons made by the plugin
}
delete_metadata( 'user', 0, 'kp_app_seen', '', true );
foreach ( (array) glob( $kp_up['basedir'] . '/kp-share/*.jpg' ) as $kp_f ) {
	wp_delete_file( $kp_f ); // light link-preview images made by the plugin
}
