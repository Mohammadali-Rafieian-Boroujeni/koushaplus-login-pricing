<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
// Only the settings are removed. Users, the colleague role, price data and the
// cheque registry ({prefix}kp_cheques) and signed credit contracts ({prefix}kp_credit), marketer commissions ({prefix}kp_commissions) — financial and legal records — are kept on purpose.
delete_option( 'kp_settings' );
delete_option( 'kp_login_page_id' );
delete_option( 'kp_rewrite_ver' );
wp_clear_scheduled_hook( 'kp_cheque_daily' );
