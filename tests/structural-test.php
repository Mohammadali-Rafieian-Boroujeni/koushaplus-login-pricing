<?php
/**
 * Structural test — run: php tests/structural-test.php
 * Every guard here protects against a specific failure; add one per fixed bug.
 */
define( 'ABSPATH', '/' );
$root = dirname( __DIR__ );
$fail = 0;
function check( $ok, $name ) { global $fail; echo ( $ok ? "PASS  " : "FAIL  " ) . $name . "\n"; if ( ! $ok ) { $fail++; } }
function src( $f ) { global $root; return file_get_contents( "$root/$f" ); }
/** Module listed in KP_Plugin::modules() (the registry starts init / install / maybe_install). */
function kp_module( $c ) { return (bool) preg_match( "/function modules\(\).*?'" . $c . "',/s", src( 'koushaplus-login-pricing.php' ) ); }

// --- files and headers
foreach ( array( 'koushaplus-login-pricing.php', 'uninstall.php', 'includes/class-kp-auth.php', 'includes/class-kp-otp.php', 'includes/class-kp-pricing.php', 'includes/class-kp-settings.php', 'includes/class-kp-sms.php', 'assets/kp.js', 'assets/kp.css', 'assets/kp-admin.js', 'assets/kp-checkout.js', 'includes/class-kp-jalali.php', 'includes/class-kp-settlement.php', 'includes/class-kp-gateway-cheque.php', 'includes/class-kp-cheques.php', 'includes/class-kp-cheques-admin.php', 'includes/class-kp-inquiry.php', 'includes/class-kp-location.php', 'includes/class-kp-account.php', 'assets/kp-cheque.js', 'assets/kp-map.js', 'assets/kp-account.js' ) as $f ) {
	check( file_exists( "$root/$f" ), "file exists: $f" );
}
check( strpos( src( 'koushaplus-login-pricing.php' ), 'Plugin Name:' ) !== false, 'plugin header present' );
foreach ( glob( "$root/includes/*.php" ) as $f ) {
	check( strpos( file_get_contents( $f ), "defined( 'ABSPATH' )" ) !== false, 'ABSPATH guard: ' . basename( $f ) );
}

// --- login security
$auth = src( 'includes/class-kp-auth.php' );
foreach ( array( 'kp_send_otp', 'kp_verify_otp' ) as $a ) {
	check( strpos( $auth, "wp_ajax_nopriv_$a" ) !== false && strpos( $auth, "'wp_ajax_$a'" ) !== false, "ajax $a registered for guests and users" );
}
check( substr_count( $auth, 'is_privileged( $user )' ) >= 2, 'staff accounts blocked from SMS login in both send and verify' );
check( strpos( $auth, 'wp_validate_redirect' ) !== false, 'redirect is validated' );
check( strpos( $auth, "'role'         => 'customer'" ) !== false, 'new SMS users start as customer, never colleague' );

$otp = src( 'includes/class-kp-otp.php' );
check( strpos( $otp, 'hash_hmac' ) !== false && strpos( $otp, "'h' => self::digest" ) !== false, 'OTP stored hashed' );
check( strpos( $otp, 'hash_equals' ) !== false, 'OTP compared in constant time' );
check( strpos( $otp, 'random_int' ) !== false, 'OTP from CSPRNG' );

$sms = src( 'includes/class-kp-sms.php' );
check( ! preg_match( '/error_log\([^;]*(password|\$body)/', $sms ), 'SMS password never logged' );

// --- pricing
$p = src( 'includes/class-kp-pricing.php' );
check( strpos( $p, 'woocommerce_variation_prices_price' ) !== false, 'variable products: variation price filter' );
check( strpos( $p, 'woocommerce_get_variation_prices_hash' ) !== false, 'variable products: cache hash split by audience' );
check( strpos( $p, 'woocommerce_product_variation_get_price' ) !== false, 'cart price for variations' );


// --- quick edit (product list)
check( strpos( $p, 'woocommerce_product_quick_edit_end' ) !== false, 'quick edit: field is output' );
check( strpos( $p, 'woocommerce_product_quick_edit_save' ) !== false, 'quick edit: value is saved' );
check( strpos( $p, 'manage_product_posts_custom_column' ) !== false && strpos( $p, 'kp_wholesale_%1$d' ) !== false, 'quick edit: current value is exposed per row' );
check( strpos( $p, "'inline-edit-post'" ) !== false && strpos( $p, "'edit-product'" ) !== false, 'quick edit: script loads only on product list, after inline-edit-post' );
check( strpos( $p, 'wc_delete_product_transients' ) !== false, 'quick edit: price cache cleared after save' );
check( strpos( src( 'assets/kp-admin.js' ), 'kp_wholesale_' ) !== false && strpos( src( 'assets/kp-admin.js' ), "'variable'" ) !== false, 'quick edit js: reads row value, hides field for variable/grouped' );
check( strpos( src( 'koushaplus-login-pricing.php' ), 'Version: 1.15.0' ) !== false && strpos( src( 'koushaplus-login-pricing.php' ), "'KP_VERSION', '1.15.0'" ) !== false, 'header and constant versions agree' );

// --- bulk edit (product list)
check( strpos( $p, 'woocommerce_product_bulk_edit_end' ) !== false, 'bulk edit: field is output' );
check( strpos( $p, 'woocommerce_product_bulk_edit_save' ) !== false, 'bulk edit: value is saved' );
check( strpos( $p, "'set' !== \$mode && 'clear' !== \$mode" ) !== false, 'bulk edit: default option leaves products unchanged' );
check( preg_match( '/function bulk_edit_save.*?is_type\( \'variable\' \).*?wc_delete_product_transients/s', $p ) === 1, 'bulk edit: variable/grouped skipped, cache cleared' );
check( strpos( src( 'assets/kp-admin.js' ), 'kp-bulk-mode' ) !== false, 'bulk edit js: price box toggled by mode' );

// --- settlement: structure
$st  = src( 'includes/class-kp-settlement.php' );
$gw  = src( 'includes/class-kp-gateway-cheque.php' );
$set = src( 'includes/class-kp-settings.php' );
check( preg_match( "/function mode\(\).*?is_colleague\(\) \).*?return '';/s", $st ) === 1, 'mode(): non-colleague gets no settlement mode (no discount, no cheque)' );
check( preg_match( '/function add_discount.*?on_checkout\(\).*?return;.*?add_fee/s', $st ) === 1, 'discount is applied only on the checkout, as a fee' );
check( strpos( $st, "did_action( 'wp' ) && function_exists( 'is_checkout' )" ) !== false, 'on_checkout() never calls is_checkout() before the query exists' );
check( preg_match( '/function filter_gateways.*?unset\( \$gateways\[\'kp_cheque\'\] \).*?is_colleague.*?cheque/s', $st ) === 1, 'cheque gateway hidden from non-colleagues and from cash choice' );
check( strpos( $st, "WC()->session->set( 'kp_settlement_mode'" ) !== false, 'chosen mode survives checkout refresh' );
check( strpos( $st, '_kp_cheque_due' ) !== false && strpos( $st, 'woocommerce_checkout_create_order' ) !== false, 'order stores mode, average days, cheque date' );
check( strpos( $st, 'woocommerce_email_order_meta_fields' ) !== false && strpos( $st, 'woocommerce_admin_order_data_after_order_details' ) !== false, 'order data shown in admin, order page and email' );
check( strpos( $st, 'woocommerce_product_quick_edit_end' ) !== false && strpos( $st, 'woocommerce_product_bulk_edit_end' ) !== false, 'settlement days in quick edit and bulk edit' );
check( strpos( $st, 'kp_settle_%1$d' ) !== false && strpos( src( 'assets/kp-admin.js' ), 'kp_settle_' ) !== false, 'quick edit shows the current settlement days' );
check( strpos( $gw, "'on-hold'" ) !== false && strpos( $gw, 'wc_reduce_stock_levels' ) !== false, 'cheque gateway: order on hold, stock reduced' );
check( strpos( src( 'assets/kp-checkout.js' ), 'update_checkout' ) !== false, 'checkout refreshes when the choice changes' );
check( strpos( $set, "'cash_discount'" ) !== false && strpos( $set, "'cheque_discount'" ) !== false && strpos( $set, "'default_days'" ) !== false, 'settings: both discounts and default days' );
check( kp_module( 'KP_Settlement' ), 'settlement module is started' );

// --- behaviour of the pure helper
require_once "$root/includes/class-kp-auth.php";
$cases = array(
	'09121234567'    => '09121234567',
	'۰۹۱۲۱۲۳۴۵۶۷'    => '09121234567',
	'+989121234567'  => '09121234567',
	'989121234567'   => '09121234567',
	'00989121234567' => '09121234567',
	'9121234567'     => '09121234567',
	'0912 123 4567'  => '09121234567',
	'02112345678'    => '',
	'0912123456'     => '',
	''               => '',
);
foreach ( $cases as $in => $want ) {
	check( KP_Auth::normalize_mobile( $in ) === $want, "normalize_mobile('$in')" );
}

// --- settlement: behaviour
require_once "$root/includes/class-kp-jalali.php";
require_once "$root/includes/class-kp-settlement.php";
$near = function ( $a, $b ) { return abs( $a - $b ) < 0.0001; };
check( $near( KP_Settlement::weighted_days( array( array( 100000, 90 ), array( 100000, 120 ) ) ), 105 ), 'weighted days: 3 and 4 months, equal amounts -> 105 days (3.5 months)' );
check( $near( KP_Settlement::weighted_days( array( array( 100000, 90 ), array( 300000, 120 ) ) ), 112.5 ), 'weighted days: amount weighs the days' );
check( $near( KP_Settlement::weighted_days( array( array( 200000, 0 ), array( 200000, 120 ) ) ), 60 ), 'weighted days: an item with 0 days pulls the average down' );
check( $near( KP_Settlement::weighted_days( array() ), 0 ), 'weighted days: empty cart is 0' );
check( $near( KP_Settlement::weighted_days( array( array( 0, 90 ) ) ), 0 ), 'weighted days: zero total is 0, no division by zero' );
$jal = array( '2026-03-21' => array( 1405, 1, 1 ), '2025-03-20' => array( 1403, 12, 30 ), '2025-03-21' => array( 1404, 1, 1 ), '2026-11-16' => array( 1405, 8, 25 ) );
foreach ( $jal as $g => $j ) {
	list( $gy, $gm, $gd ) = array_map( 'intval', explode( '-', $g ) );
	check( KP_Jalali::gregorian_to_jalali( $gy, $gm, $gd ) === $j, "jalali: $g" );
}
check( KP_Jalali::format( new DateTimeImmutable( '2026-11-16' ) ) === '۲۵ آبان ۱۴۰۵', 'jalali: formatted date with Persian digits' );
check( KP_Jalali::fa( '3.5' ) === '۳٫۵', 'persian digits and decimal separator' );

// --- v1.4: structure
$ch  = src( 'includes/class-kp-cheques.php' );
$acc = src( 'includes/class-kp-account.php' );
$loc = src( 'includes/class-kp-location.php' );
$inq = src( 'includes/class-kp-inquiry.php' );
$adm = src( 'includes/class-kp-cheques-admin.php' );
$main = src( 'koushaplus-login-pricing.php' );
check( strpos( $gw, "has_fields         = true" ) !== false && strpos( $gw, 'function validate_fields' ) !== false, 'cheque gateway collects and validates cheque details' );
check( strpos( $gw, 'KP_Cheques::insert' ) !== false, 'every cheque is stored in the registry' );
check( strpos( $gw, 'credit_left' ) !== false, 'credit limit enforced at checkout' );
check( strpos( $gw, 'sayad_in_use' ) !== false, 'a Sayad ID cannot be reused on another live cheque' );
check( strpos( $ch, 'dbDelta' ) !== false && kp_module( 'KP_Cheques' ) && strpos( $main, 'maybe_install' ) !== false, 'cheque table created on activation and upgrade' );
check( strpos( $ch, 'Require all denied' ) !== false && strpos( $acc, 'wp_generate_password( 24, false )' ) !== false, 'cheque images: private dir, unguessable names' );
check( preg_match( '/function view_image.*?wp_verify_nonce.*?can_view/s', $acc ) === 1, 'cheque images only served to owner or shop manager with nonce' );
check( preg_match( '/function upload_image.*?check_admin_referer.*?user_id !== get_current_user_id\(\).*?wp_check_filetype_and_ext/s', $acc ) === 1, 'upload: nonce, ownership, real file type' );
check( strpos( $inq, "check_ajax_referer( 'kp_account', 'nonce' )" ) !== false && strpos( $inq, 'AND user_id = %d' ) !== false, 'inquiry: nonce, and local record limited to own cheques' );
check( strpos( $inq, "'kp_inq_' . \$uid" ) !== false, 'inquiry: rate-limited per user' );
check( strpos( $adm, "current_user_can( 'manage_woocommerce' )" ) !== false && strpos( $adm, "check_admin_referer( 'kp_cheque_status_' . \$id )" ) !== false, 'admin status change: capability + nonce' );
check( strpos( $adm, "\"\\xEF\\xBB\\xBF\"" ) !== false, 'CSV export has BOM for Excel/Persian' );
check( strpos( $adm, 'wp_schedule_event' ) !== false && strpos( $main, 'wp_clear_scheduled_hook' ) !== false, 'due reminders scheduled, cleared on deactivation' );
check( strpos( $loc, 'woocommerce_after_checkout_validation' ) !== false && strpos( $loc, "'required' === KP_Settings::get( 'map_mode' )" ) !== false, 'checkout map can be required' );
check( strpos( $loc, '_kp_lat' ) !== false && strpos( $loc, 'woocommerce_admin_order_data_after_shipping_address' ) !== false, 'location stored on the order and shown to staff' );
check( preg_match( "/unpkg\.com\/leaflet@' \. self::LEAFLET/", $loc ) === 1 && strpos( $loc, "const LEAFLET = '1.9.4'" ) !== false, 'Leaflet pinned to an exact version' );
check( strpos( $acc, "add_action( 'wp_loaded', array( __CLASS__, 'maybe_flush' ) )" ) !== false, 'rewrite rules flushed after all init hooks, once per version' );
check( strpos( $acc, 'woocommerce_valid_order_statuses_for_order_again' ) !== false, 'reorder available for processing/on-hold orders' );
check( strpos( $main, "declare_compatibility( 'custom_order_tables'" ) !== false, 'HPOS compatibility declared' );
check( strpos( src( 'assets/kp-cheque.js' ), 'updated_checkout' ) !== false && strpos( src( 'assets/kp-cheque.js' ), 'sessionStorage' ) !== false, 'cheque rows survive checkout refresh' );

// --- v1.4: behaviour
define( 'DAY_IN_SECONDS', 86400 );
if ( ! function_exists( 'mb_strlen' ) ) { // WordPress polyfills this in wp-includes/compat.php
	function mb_strlen( $s ) { return preg_match_all( '/./us', (string) $s ); }
}
require_once "$root/includes/class-kp-cheques.php";
require_once "$root/includes/class-kp-location.php";
$jp = array( '1405/01/01' => '2026-03-21', '۱۴۰۵/۰۸/۲۵' => '2026-11-16', '1403/12/30' => '2025-03-20', '1404/12/30' => '', '1405/07/31' => '', '1403-12-30' => '2025-03-20', 'abc' => '' );
foreach ( $jp as $in => $want ) {
	check( KP_Jalali::parse( $in ) === $want, "jalali parse('$in')" );
}
for ( $t = strtotime( '2024-01-01' ); $t < strtotime( '2028-01-01' ); $t += 13 * 86400 ) {
	list( $a, $b, $c ) = KP_Jalali::gregorian_to_jalali( (int) gmdate( 'Y', $t ), (int) gmdate( 'n', $t ), (int) gmdate( 'j', $t ) );
	if ( KP_Jalali::jalali_to_gregorian( $a, $b, $c ) !== array( (int) gmdate( 'Y', $t ), (int) gmdate( 'n', $t ), (int) gmdate( 'j', $t ) ) ) {
		check( false, 'jalali round trip ' . gmdate( 'Y-m-d', $t ) );
		break;
	}
}
check( true, 'jalali <-> gregorian round trip over 4 years' );
$sheba = 'IR530170000000103245678901';
check( KP_Cheques::normalize_sheba( $sheba ) === $sheba, 'sheba: valid' );
check( KP_Cheques::normalize_sheba( ' ir53 0170 0000 0010 3245 6789 01 ' ) === $sheba, 'sheba: spaces and lower case' );
check( KP_Cheques::normalize_sheba( '530170000000103245678901' ) === $sheba, 'sheba: without IR' );
check( KP_Cheques::normalize_sheba( 'IR530170000000103245678902' ) === '', 'sheba: bad checksum rejected' );
check( KP_Cheques::bank_from_sheba( $sheba ) === 'ملی ایران', 'sheba: bank detected (017 = Melli)' );
check( KP_Cheques::valid_national_id( '0499370899' ) && KP_Cheques::valid_national_id( '۰۰۸۴۵۷۵۹۴۸' ), 'national id: valid (also Persian digits)' );
check( ! KP_Cheques::valid_national_id( '0499370898' ) && ! KP_Cheques::valid_national_id( '1111111111' ) && ! KP_Cheques::valid_national_id( '123' ), 'national id: invalid rejected' );
check( KP_Cheques::valid_national_id( '10101010101' ), 'national id: 11-digit legal entity accepted' );
check( KP_Cheques::valid_sayad( '1234 5678 9012 3456' ) && ! KP_Cheques::valid_sayad( '123456789012345' ), 'sayad id: 16 digits' );

$row = function ( $sayad, $amount, $due ) use ( $sheba ) {
	return array( 'sayad_id' => $sayad, 'serial' => '', 'sheba' => $sheba, 'bank' => '', 'branch' => '', 'holder' => 'علی رضایی', 'holder_nid' => '0499370899', 'amount' => $amount, 'due' => $due );
};
// today 1405/08/25 (2026-11-16); allowed due 90 days later = 2027-02-14 = 1405/11/25
list( $e, $clean ) = KP_Cheques::check_rows( array( $row( '1111222233334444', 1000000, '1405/11/25' ) ), 1000000, '2027-02-14', '2026-11-16', 4 );
check( ! $e && 'ملی ایران' === $clean[0]['bank'] && '2027-02-14' === $clean[0]['due_date'], 'cheque rows: one valid cheque passes, bank and date filled' );
list( $e ) = KP_Cheques::check_rows( array( $row( '1111222233334444', 500000, '1405/09/25' ), $row( '1111222233335555', 500000, '1406/01/25' ) ), 1000000, '2027-02-14', '2026-11-16', 4 );
check( ! $e, 'cheque rows: two cheques whose weighted due is within the limit pass' );
list( $e ) = KP_Cheques::check_rows( array( $row( '1111222233334444', 1000000, '1406/02/01' ) ), 1000000, '2027-02-14', '2026-11-16', 4 );
check( count( $e ) === 1 && strpos( $e[0], 'رأس' ) !== false, 'cheque rows: due later than allowed is rejected' );
list( $e ) = KP_Cheques::check_rows( array( $row( '1111222233334444', 1000000, '1406/02/01' ) ), 1000000, '2027-02-14', '2026-11-16', 4, 90 );
check( ! $e, 'cheque rows: tolerance days allow a later due' );
list( $e ) = KP_Cheques::check_rows( array( $row( '1111222233334444', 900000, '1405/10/01' ) ), 1000000, '2027-02-14', '2026-11-16', 4 );
check( count( $e ) === 1 && strpos( $e[0], 'برابر نیست' ) !== false, 'cheque rows: sum must equal order total' );
list( $e ) = KP_Cheques::check_rows( array( $row( '1111222233334444', 500000, '1405/10/01' ), $row( '1111222233334444', 500000, '1405/10/01' ) ), 1000000, '2027-02-14', '2026-11-16', 4 );
check( (bool) array_filter( $e, function ( $x ) { return strpos( $x, 'تکراری' ) !== false; } ), 'cheque rows: duplicate Sayad ID rejected' );
list( $e ) = KP_Cheques::check_rows( array( $row( '1111222233334444', 1000000, '1405/08/01' ) ), 1000000, '2027-02-14', '2026-11-16', 4 );
check( (bool) array_filter( $e, function ( $x ) { return strpos( $x, 'گذشته' ) !== false; } ), 'cheque rows: past due date rejected' );
list( $e ) = KP_Cheques::check_rows( array(), 1000000, '2027-02-14', '2026-11-16', 4 );
check( count( $e ) === 1, 'cheque rows: at least one cheque required' );
list( $e ) = KP_Cheques::check_rows( array( $row( '1', 1, '' ), $row( '2', 1, '' ) ), 2, '2027-02-14', '2026-11-16', 1 );
check( count( $e ) >= 3, 'cheque rows: max count, bad Sayad and missing date all reported' );

check( KP_Location::clean( '35.7', '51.4' ) === array( '35.700000', '51.400000' ), 'location: clean coordinates' );
check( KP_Location::clean( '۳۵٫۷', '51.4' ) === null && KP_Location::clean( '95', '51' ) === null && KP_Location::clean( '0', '0' ) === null && KP_Location::clean( '', '' ) === null, 'location: invalid / empty / null island rejected' );
check( strpos( KP_Location::gmaps_url( '35.7', '51.4' ), 'query=35.7%2C51.4' ) !== false, 'location: Google Maps link' );

// --- v1.5: offers — structure
$of  = src( 'includes/class-kp-offers.php' );
$ofa = src( 'includes/class-kp-offers-admin.php' );
foreach ( array( 'includes/class-kp-offers.php', 'includes/class-kp-offers-admin.php', 'assets/kp-offers.js' ) as $f ) {
	check( file_exists( "$root/$f" ), "file exists: $f" );
}
check( kp_module( 'KP_Offers' ) && kp_module( 'KP_Offers_Admin' ), 'offers module is started' );
check( preg_match( "/'woocommerce_before_calculate_totals', array\( __CLASS__, 'sync' \), 5/", $of ) === 1 && preg_match( "/'zero_prices' \), 50/", $of ) === 1, 'offers: sync before totals, free lines zeroed after pricing' );
check( preg_match( '/function sync.*?self::\$busy.*?self::\$busy\s+= true/s', $of ) === 1, 'offers: sync guarded against re-entry' );
check( strpos( src( 'includes/class-kp-pricing.php' ), "get_meta( '_kp_offer_free', true )" ) !== false, 'colleague price filter leaves free lines at 0' );
check( strpos( $of, "woocommerce_cart_item_remove_link" ) !== false && strpos( $of, 'woocommerce_cart_item_quantity' ) !== false, 'free lines cannot be removed or re-quantified by the customer' );
check( strpos( $of, 'kp_offer_skip' ) !== false && strpos( $of, 'woocommerce_order_again_cart_item_data' ) !== false, 'order again does not re-add old bonus lines as paid' );
check( strpos( $of, '(int) $p->get_stock_quantity() - ' ) !== false && strpos( $of, "'alts'" ) !== false, 'gift within stock: stand-ins first, then a shortage note (never blocks checkout)' );
check( strpos( $of, "check_ajax_referer( 'kp_offer', 'nonce' )" ) !== false, 'offer choice: nonce' );
check( strpos( $ofa, "check_admin_referer( 'kp_offer_save' )" ) !== false && strpos( $ofa, "check_admin_referer( 'kp_offer_delete_' . \$id )" ) !== false && substr_count( $ofa, "current_user_can( 'manage_woocommerce' )" ) >= 4, 'offer admin: capability + nonce on every action' );
check( strpos( $st, "! empty( \$item['kp_offer'] )" ) !== false, 'savings include the value of free goods' );
check( strpos( src( 'includes/class-kp-account.php' ), "get_meta( '_kp_offer' )" ) !== false, 'free lines excluded from "frequently bought"' );

// --- v1.5: offers — behaviour
require_once "$root/includes/class-kp-offers.php";
check( KP_Offers::parse_tiers( '8:3, 4:1' ) === array( array( 4, 1 ), array( 8, 3 ) ), 'tiers: parsed and sorted' );
check( KP_Offers::parse_tiers( '۴+۱ ، ۸+۳' ) === array( array( 4, 1 ), array( 8, 3 ) ), 'tiers: Persian digits and + separator' );
check( KP_Offers::parse_tiers( 'abc, 0:1, 5:0' ) === array(), 'tiers: invalid pairs dropped' );
check( KP_Offers::format_tiers( array( array( 4, 1 ), array( 8, 3 ) ) ) === '4:1, 8:3', 'tiers: formatted' );
$t = array( array( 4, 1 ), array( 8, 3 ) );
$want = array( 0 => 0, 3 => 0, 4 => 1, 7 => 1, 8 => 3, 11 => 3, 12 => 4, 16 => 6, 20 => 7 );
foreach ( $want as $q => $f ) {
	check( KP_Offers::free_for( $q, $t, true ) === $f, "free_for($q) with repeat = $f" );
}
check( KP_Offers::free_for( 16, $t, false ) === 3 && KP_Offers::free_for( 5, $t, false ) === 1, 'free_for without repeat: best tier only' );
check( KP_Offers::free_for( 24, array( array( 12, 1 ) ), true ) === 2, 'group 12:1 repeat: 24 -> 2' );
check( KP_Offers::next_tier( 3, $t ) === array( 1, 1 ), 'next tier: 3 -> 1 more for 1 free' );
check( KP_Offers::next_tier( 5, $t ) === array( 3, 3 ), 'next tier: 5 -> 3 more for 3 free' );
check( KP_Offers::next_tier( 10, $t, false ) === null, 'next tier: none past the top without repeat' );
check( abs( KP_Offers::weighted_price( array( array( 100, 6 ), array( 200, 6 ) ) ) - 150 ) < 0.001, 'weighted price: 6×100 + 6×200 -> 150' );
check( abs( KP_Offers::weighted_price( array( array( 100, 9 ), array( 300, 3 ) ) ) - 150 ) < 0.001, 'weighted price: quantity weighs the average' );
$c = array( 11 => 100, 12 => 140, 13 => 200 );
check( KP_Offers::pick_free( $c, 150 ) === 12, 'pick: highest price not above the average (140 <= 150)' );
check( KP_Offers::pick_free( $c, 150, 'cheapest' ) === 11, 'pick: cheapest mode' );
check( KP_Offers::pick_free( array( 21 => 300, 22 => 250 ), 100 ) === 22, 'pick: nothing under the cap -> cheapest' );
check( KP_Offers::pick_free( array(), 100 ) === 0, 'pick: no candidates' );

if ( ! function_exists( 'wp_list_pluck' ) ) {
	function wp_list_pluck( $a, $k ) { return array_map( function ( $x ) use ( $k ) { return is_array( $x ) ? $x[ $k ] : $x->$k; }, $a ); }
}
// --- v1.7: gifts per product, customer may re-split the gift count in the group
check( ! method_exists( 'KP_Offers', 'base_tier' ) && ! method_exists( 'KP_Offers', 'total_gifts' ) && strpos( $of, "'m:'" ) === false, 'mixed basket removed: each product earns only its own gifts' );
check( KP_Offers::free_for( 4, array( array( 4, 1 ), array( 8, 3 ) ) ) + KP_Offers::free_for( 4, array( array( 4, 1 ) ) ) === 2, 'two products with 4 each -> one gift each' );
check( KP_Offers::free_for( 8, array( array( 4, 1 ), array( 8, 3 ) ) ) === 3, 'eight of one product -> 3 gifts' );
check( KP_Offers::free_for( 3, array( array( 4, 1 ) ) ) + KP_Offers::free_for( 3, array( array( 8, 3 ) ) ) === 0, '3 + 3 of two products -> no gift (no pooling)' );
// cream 100, serum 180, gel 140; average 150; 4 gifts -> value budget 600
$opts = KP_Offers::eligible( array( 1 => array( 'کرم', 100 ), 2 => array( 'سرم', 180 ), 3 => array( 'ژل', 140 ), 4 => array( 'پک', 700 ) ), 600 );
check( array_keys( $opts ) === array( 2, 3, 1 ), 'eligible gift items: every group item that fits the budget, dearest first (serum allowed)' );
check( KP_Offers::clean_alloc( array( 2 => 2, 1 => 1, 3 => 1 ), 4, $opts, 600 ) === array( 2 => 2, 1 => 1, 3 => 1 ), 'allocation: 2 serum + 1 cream + 1 gel (= 600) accepted' );
check( KP_Offers::clean_alloc( array( 2 => 3, 3 => 1 ), 4, $opts, 600 ) === null, 'allocation: 3 serum + 1 gel (= 680) over the value budget rejected' );
check( KP_Offers::clean_alloc( array( 3 => 2, 1 => 1 ), 4, $opts, 600 ) === null, 'allocation: sum must equal the gift count' );
check( KP_Offers::clean_alloc( array( 4 => 1, 1 => 3 ), 4, $opts, 600 ) === null, 'allocation: item outside the options rejected' );
check( KP_Offers::clean_alloc( array( 3 => -1, 1 => 5 ), 4, $opts, 600 ) === null && KP_Offers::clean_alloc( array( 3 => 1.5, 1 => 2.5 ), 4, $opts, 600 ) === null, 'allocation: negative / fractional rejected' );
check( KP_Offers::clean_alloc( array( 3 => 0, 1 => 4 ), 4, $opts, 600 ) === array( 1 => 4 ), 'allocation: zero lines dropped' );
check( KP_Offers::clean_alloc( 'x', 4, $opts, 600 ) === null && KP_Offers::clean_alloc( array(), 0, $opts, 600 ) === null, 'allocation: junk / nothing to split' );
check( strpos( src( 'assets/kp-offers.js' ), 'donor' ) !== false && strpos( src( 'assets/kp-offers.js' ), "prop('disabled', left <= 0)" ) === false, 'cart UI: "+" never locks; moves a unit from another item when full' );
check( strpos( $of, "'a:' . \$arid . ':' . \$id" ) !== false && strpos( $of, 'clean_alloc( isset( $alloc_s[ $arid ] )' ) !== false, 'custom split re-validated on every recalculation' );
// v1.8.0 regression: brand rules use the same multi-count chooser as product gifts
check( substr_count( $of, 'self::allocate( $res,' ) === 3, 'all gift paths (product, brand per product, brand as group) go through allocate()' );
check( strpos( $of, 'kp-offer-choice' ) === false && strpos( $of, 'ajax_choose' ) === false && strpos( src( 'assets/kp-offers.js' ), 'kp_offer_choose' ) === false, 'old one-item drop-down removed everywhere' );
check( strpos( $of, "if ( 'group' !== \$r['count'] )" ) !== false && strpos( $of, "'count' => 'each'" ) !== false, 'brand rule counts per product by default (also for rules saved before)' );
// v1.8: gifts live with their product, and only from the same kind of product
$names = array(
	array( 'ژل آبرسان و ضدجوش گلاما پلاس ۵۰ میلی‌لیتر', 'ژل آبرسان ۲۴ ساعته گلاما پلاس ۵۰ میلی‌لیتر', true ),
	array( 'ژل آبرسان و ضدجوش گلاما پلاس ۵۰ میلی‌لیتر', 'کرم سفت‌کننده پوست چهره گلاما ۵۰ میلی‌لیتر', false ),
	array( 'رژ لب مات تیامو شماره ۱۲', 'رژ لب مات تیامو شماره 15', true ),
	array( 'رژ لب مات تیامو شماره ۱۲', 'پنکیک تیامو شماره ۲', false ),
	array( 'رژ لب مات تیامو شماره ۱۲', 'کرم پودر تیامو', false ),
	array( 'شامپو موی سر گلاما ضد ریزش', 'شامپو موی سر گلاما مناسب موهای چرب', true ),
	array( 'شامپو موی سر گلاما ضد ریزش', 'شامپو بدن گلاما', false ),
	array( 'شامپو موی سر گلاما ضد ریزش', 'نرم کننده موی سر گلاما', false ),
);
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $h, $v ) { return $v; }
}
foreach ( $names as $x ) {
	check( KP_Offers::similar_names( $x[0], $x[1] ) === $x[2], 'same kind: «' . $x[0] . '» ' . ( $x[2] ? '~' : '≁' ) . ' «' . $x[1] . '»' );
}
check( KP_Offers::name_tokens( 'رژ‌لب ۵۰ میلی‌لیتر شماره 12' ) === array( 'رژ', 'لب' ), 'name tokens: ZWNJ split, digits and units dropped' );
check( strpos( $of, "'woocommerce_after_cart_item_name'" ) !== false && strpos( $of, "'woocommerce_cart_item_class'" ) !== false, 'cart: chip under each product, gift rows styled as children' );
check( strpos( $of, '$cart->cart_contents = self::ordered( $cart->cart_contents )' ) !== false, 'cart: each gift row placed right under its product' );
check( strpos( $of, "'woocommerce_cart_totals_before_order_total'" ) !== false && strpos( $of, "'woocommerce_review_order_before_payment', array( __CLASS__, 'box' )" ) === false, 'totals row for gift value; big checkout box removed' );
check( strpos( $ofa, 'KP_Offers::FAMILY' ) !== false && strpos( $ofa, 'kp_bulk_family_mode' ) !== false && strpos( $ofa, 'name="gift_similar"' ) !== false, 'admin: gift family (edit + bulk) and similarity mode' );
check( strpos( src( 'assets/kp-offers.js' ), 'kp-line-gift__toggle' ) !== false, 'cart UI: "تغییر هدیه" toggles the per-product chooser' );
check( strpos( $ofa, 'name="count"' ) !== false, 'brand rule admin: count mode selectable' );
check( file_exists( "$root/tests/cart-sim.php" ), 'end-to-end cart simulation present' );
check( strpos( $of, "check_ajax_referer( 'kp_offer', 'nonce' )" ) !== false && strpos( $of, 'function ajax_alloc' ) !== false, 'allocation save: nonce' );
check( strpos( src( 'assets/kp-offers.js' ), 'kp_gift_alloc' ) !== false, 'cart UI posts the gift split' );

// --- v1.7: store locator
require_once "$root/includes/class-kp-stores.php";
check( abs( KP_Stores::distance( 35.6892, 51.3890, 35.6892, 51.3890 ) ) < 0.001, 'distance: same point is 0' );
check( abs( KP_Stores::distance( 35.6892, 51.3890, 32.6546, 51.6680 ) - 338 ) < 5, 'distance: Tehran–Isfahan about 338 km' );
$stores = array(
	array( 'id' => 'a', 'lat' => 35.70, 'lng' => 51.40 ),
	array( 'id' => 'b', 'lat' => 35.75, 'lng' => 51.45 ),
	array( 'id' => 'c', 'lat' => 32.65, 'lng' => 51.66 ),
);
$near = KP_Stores::nearest( $stores, 35.69, 51.39, 15, 5 );
check( array_column( $near, 'id' ) === array( 'a', 'b' ) && $near[0]['km'] < $near[1]['km'], 'nearest: within radius, nearest first, far store excluded' );
check( count( KP_Stores::nearest( $stores, 35.69, 51.39, 15, 1 ) ) === 1, 'nearest: respects the maximum' );
$sto = src( 'includes/class-kp-stores.php' );
check( strpos( $sto, "'key' => 'kp_store_public'" ) !== false && strpos( $sto, "'key' => 'kp_store_listed'" ) !== false, 'colleague shop listed only with its consent AND admin approval' );
check( preg_match( "/'id' => 'u' \. \\\$uid, 'name' => .*?'kind'/", $sto ) === 1 && strpos( $sto, "'nid'" ) === false, 'only public store fields leave the server' );
check( strpos( $sto, "check_admin_referer( 'kp_stores_save' )" ) !== false && strpos( $sto, "check_admin_referer( 'kp_store_list_' . \$uid )" ) !== false, 'store admin: nonces' );
check( strpos( $sto, 'self::find( $id )' ) !== false, 'pickup store re-checked on the server' );
check( strpos( src( 'includes/class-kp-location.php' ), "do_action( 'kp_after_map_picker' )" ) !== false && strpos( src( 'assets/kp-map.js' ), "'kp:location'" ) !== false, 'checkout map tells the locator when the location changes' );

// --- v1.7: colleague request
$cr = src( 'includes/class-kp-colleague-request.php' );
check( strpos( src( 'includes/class-kp-auth.php' ), 'name="colleague"' ) !== false && strpos( src( 'includes/class-kp-auth.php' ), 'KP_Colleague_Request::request( $user->ID )' ) !== false, 'login page: "همکار هستم" checkbox files a request' );
check( strpos( src( 'assets/kp.js' ), 'colleague:' ) !== false, 'login script sends the checkbox' );
check( preg_match( '/function can_request.*?KP_ROLE.*?KP_Auth::is_staff.*?customer/s', $cr ) === 1, 'only plain customers can request; staff never' );
check( preg_match( "/function handle_decide.*?manage_woocommerce.*?check_admin_referer\( 'kp_colleague_decide_' \. \\\$uid \).*?can_request\( \\\$uid \).*?set_role\( KP_ROLE \)/s", $cr ) === 1, 'approval: capability, nonce, re-check, then role = colleague' );
check( strpos( $cr, 'wp_verify_nonce' ) !== false, 'dashboard request: nonce' );
check( strpos( src( 'includes/class-kp-settings.php' ), "'sms_approve_text'" ) !== false, 'approval SMS text is configurable' );
foreach ( array( 'includes/class-kp-stores.php', 'includes/class-kp-colleague-request.php', 'assets/kp-stores.js' ) as $f ) {
	check( file_exists( "$root/$f" ), "file exists: $f" );
}
check( kp_module( 'KP_Stores' ) && kp_module( 'KP_Colleague_Request' ), 'store locator and colleague request modules started' );

// --- v1.9: credit purchase (خرید اعتباری)
foreach ( array( 'includes/class-kp-credit.php', 'assets/kp-credit.js' ) as $f ) {
	check( file_exists( "$root/$f" ), "file exists: $f" );
}
$main = src( 'koushaplus-login-pricing.php' );
check( kp_module( 'KP_Credit' ) && kp_module( 'KP_Credit' ) && kp_module( 'KP_Credit' ), 'credit module: loaded, table installed and upgraded' );
require_once "$root/includes/class-kp-credit.php";
check( KP_Credit::words( 100000000 ) === 'یکصد میلیون', 'words: 100M' );
check( KP_Credit::words( 150000000 ) === 'یکصد و پنجاه میلیون', 'words: 150M' );
check( KP_Credit::words( 1250000 ) === 'یک میلیون و دویست و پنجاه هزار', 'words: 1.25M' );
check( KP_Credit::words( 2012 ) === 'دو هزار و دوازده' && KP_Credit::words( 0 ) === 'صفر', 'words: teens and zero' );
check( KP_Credit::guarantee_for( 100000000, 1.5 ) === 150000000.0, 'guarantee: 1.5 × 100M = 150M' );
check( KP_Credit::guarantee_for( 100000001, 1.5 ) === 150000002.0, 'guarantee: rounded up, never below 1.5×' );
check( KP_Credit::guarantee_for( 100, 0.5 ) === 100.0, 'guarantee: ratio never below 1' );
check( KP_Credit::normalize_name( ' علي  كريمي ' ) === 'علی کریمی', 'signature name: Arabic letters and spaces normalised' );
check( KP_Credit::normalize_name( 'آزمون‌پور' ) === 'آزمون‌پور', 'name: half-space (ZWNJ) kept as written in the contract' );
check( KP_Credit::sign_key( 'علي آزمون پور' ) === KP_Credit::sign_key( 'علی آزمون‌پور' ), 'signature: half-space and space compare equal' );
$app = array( 'first_name' => 'علی', 'last_name' => 'کریمی', 'mobile' => '۰۹۱۲۱۲۳۴۵۶۷', 'national_id' => '0499370899', 'license_no' => '1234567', 'store_name' => '', 'address' => 'تهران، خیابان آزادی، پلاک ۱۲', 'amount' => '150,000,000', 'g_sayad' => '1234 5678 9012 3456', 'g_sheba' => $sheba, 'g_holder' => 'علی کریمی', 'g_holder_nid' => '0499370899', 'g_due' => '1499/01/15' );
$ccfg = array( 'min' => 100000000, 'max' => 0, 'ratio' => 1.5, 'today' => '2026-11-28' );
list( $e, $cl ) = KP_Credit::validate( $app, $ccfg );
check( ! $e, 'credit: valid application accepted' . ( $e ? ' — ' . implode( ' | ', $e ) : '' ) );
check( 150000000.0 === $cl['amount'] && 225000000.0 === $cl['guarantee'] && '09121234567' === $cl['mobile'] && 'ملی ایران' === $cl['g_bank'] && '1234567890123456' === $cl['g_sayad'], 'credit: amount parsed, guarantee 1.5×, mobile normalised, bank from Sheba' );
list( $e ) = KP_Credit::validate( array_merge( $app, array( 'amount' => '50000000' ) ), $ccfg );
check( isset( $e['amount'] ), 'credit: amount below the 100M default rejected' );
list( $e ) = KP_Credit::validate( array_merge( $app, array( 'amount' => '900000000' ) ), array_merge( $ccfg, array( 'max' => 500000000 ) ) );
check( isset( $e['amount'] ), 'credit: amount above max rejected' );
list( $e ) = KP_Credit::validate( array_merge( $app, array( 'national_id' => '10101010101', 'mobile' => '0212222', 'license_no' => '12', 'g_sayad' => '123', 'g_due' => '1400/01/01', 'address' => 'کوتاه' ) ), $ccfg );
check( isset( $e['national_id'], $e['mobile'], $e['license_no'], $e['g_sayad'], $e['g_due'], $e['address'] ), 'credit: person needs 10-digit ID; bad mobile, licence, sayad, past date, short address rejected' );
$cd = array( 'company' => 'شرکت نمونه', 'first' => 'علی', 'last' => 'کریمی', 'nid' => '0499370899', 'license' => '1234567', 'mobile' => '09121234567', 'amount_txt' => '۱۰۰٬۰۰۰٬۰۰۰ تومان', 'amount_words' => 'یکصد میلیون تومان', 'guarantee_txt' => '۱۵۰٬۰۰۰٬۰۰۰ تومان', 'guarantee_words' => 'یکصد و پنجاه میلیون تومان', 'ratio_txt' => '۱٫۵', 'g_sayad' => '1234567890123456', 'ref' => 'KPC-TEST', 'penalty' => 0, 'court_city' => 'تهران', 'extra' => '' );
$ct = KP_Credit::contract_text( $cd );
foreach ( array( 'یکصد و پنجاه میلیون تومان', '1234567890123456', 'مادهٔ ۵۲۲', 'مادهٔ ۲۳ قانون صدور چک', 'تجارت الکترونیکی', 'اسقاط', 'مادهٔ ۱۰۱۰', 'KPC-TEST', 'تهران', 'جواز کسب' ) as $needle ) {
	check( strpos( $ct, $needle ) !== false, 'contract contains: ' . $needle );
}
check( strpos( $ct, 'وجه التزام قراردادی' ) === false && strpos( KP_Credit::contract_text( array_merge( $cd, array( 'penalty' => 0.1, 'penalty_txt' => '۰٫۱' ) ) ), 'وجه التزام قراردادی معادل ۰٫۱ درصد' ) !== false, 'contract: daily penalty clause only when set' );
check( strpos( $ct, 'رمز یک‌بارمصرف' ) === false && strpos( KP_Credit::contract_text( array_merge( $cd, array( 'otp' => true ) ) ), 'رمز یک‌بارمصرف ارسال‌شده' ) !== false, 'contract: signing clause matches the real method (SMS code only when used)' );
$sec = KP_Credit::contract_sections( $cd );
check( strpos( end( $sec )[1][0], KP_Jalali::fa( count( $sec ) ) . ' ماده' ) !== false, 'contract: closing article counts the articles correctly' );
check( count( KP_Credit::contract_sections( array_merge( $cd, array( 'extra' => "بند یک\nبند دو" ) ) ) ) === count( $sec ) + 1, 'contract: extra terms become one more article' );
$crs = src( 'includes/class-kp-credit.php' );
check( preg_match( "/function handle_post.*?wp_verify_nonce\( sanitize_key\( \\\$_POST\['kp_credit_nonce'\] \), 'kp_credit' \)/s", $crs ) === 1, 'credit form: nonce' );
check( preg_match( "/'sign' === \\\$act.*?self::validate\(.*?agree_read.*?normalize_name.*?KP_OTP::verify\( \\\$clean\['mobile'\]/s", $crs ) === 1, 'signing: re-validated, all consents, typed name, OTP to the contract mobile' );
check( strpos( $crs, "'contract_hash' => hash( 'sha256', \$c['contract'] )" ) !== false && strpos( $crs, 'hash_equals( (string) $a->contract_hash' ) !== false, 'signed contract frozen with SHA-256 and integrity shown' );
check( preg_match( "/function view_contract.*?wp_verify_nonce.*?user_id !== get_current_user_id\(\) && ! current_user_can\( 'manage_woocommerce' \)/s", $crs ) === 1, 'contract document: nonce + owner or shop manager only' );
check( preg_match( "/function handle_status.*?manage_woocommerce.*?check_admin_referer\( 'kp_credit_status_' \. \\\$id \)/s", $crs ) === 1, 'credit admin: capability + nonce' );
check( preg_match( "/'approved' === \\\$status.*?'replaced'.*?update_user_meta\( \\\$uid, 'kp_credit_limit'/s", $crs ) === 1, 'approval sets the credit limit and replaces the previous contract' );
check( preg_match( '/function ajax_otp.*?check_ajax_referer.*?get_transient\( \$rl \).*?kp_crc_/s', $crs ) === 1, 'signing code: nonce, resend wait and hourly cap' );
check( strpos( $crs, "'pending' === \$a->status" ) !== false && strpos( $crs, '(int) $a->user_id === $uid' ) !== false, 'colleague can cancel only their own pending file' );
check( strpos( $crs, 'KP_Cheques::sayad_in_use( $clean[\'g_sayad\'] )' ) !== false, 'guarantee cheque cannot reuse a purchase cheque Sayad ID' );
check( strpos( src( 'includes/class-kp-gateway-cheque.php' ), 'KP_Credit::required() && ! KP_Credit::active_for' ) !== false && strpos( src( 'includes/class-kp-gateway-cheque.php' ), 'KP_Credit::checkout_notice' ) !== false, 'checkout: credit required mode enforced and explained' );
check( strpos( src( 'includes/class-kp-account.php' ), 'KP_Credit::is_tab()' ) !== false && strpos( src( 'includes/class-kp-account.php' ), 'KP_Credit::dashboard_card' ) !== false, 'account: credit tab inside cheques + dashboard card' );

// --- v1.10: clean account pages (WoodMart)
$acc = src( 'includes/class-kp-account.php' );
check( file_exists( "$root/templates/myaccount-dashboard.php" ) && strpos( src( 'templates/myaccount-dashboard.php' ), "do_action( 'woocommerce_account_dashboard' )" ) !== false, 'clean dashboard template keeps the dashboard hook' );
check( strpos( $acc, "'myaccount/dashboard.php' === \$name" ) !== false && strpos( $acc, "remove_action( 'woocommerce_account_dashboard', 'woodmart_my_account_links', 10 )" ) !== false && strpos( $acc, "'my_account_links' === \$slug" ) !== false, 'WooCommerce greeting replaced; WoodMart icon grid removed (hook + option)' );

// --- v1.10: marketers (بازاریاب)
foreach ( array( 'includes/class-kp-marketer.php' ) as $f ) {
	check( file_exists( "$root/$f" ), "file exists: $f" );
}
$main = src( 'koushaplus-login-pricing.php' );
check( kp_module( 'KP_Marketer' ) && kp_module( 'KP_Marketer' ) && strpos( $main, "KP_Marketer::ROLE => 'بازاریاب'" ) !== false, 'marketer module: started, table installed, role «بازاریاب» registered' );
require_once "$root/includes/class-kp-marketer.php";
check( KP_Marketer::normalize_code( ' vk-۱۲ ab ' ) === 'VK12AB', 'code: normalised (case, spaces, dashes, Persian digits)' );
check( KP_Marketer::valid_code( 'VK12' ) && ! KP_Marketer::valid_code( 'VK1' ) && ! KP_Marketer::valid_code( str_repeat( 'A', 17 ) ), 'code: 4–16 characters' );
check( KP_Marketer::base_of( 1150000, 50000, 0, 100000 ) === 1000000.0, 'base: total − shipping − tax − refunds' );
check( KP_Marketer::base_of( 100, 50, 10, 200 ) === 0.0, 'base: never negative' );
check( KP_Marketer::amount_of( 1000000, 2 ) === 20000.0 && KP_Marketer::amount_of( 333333, 1.5 ) === 5000.0, 'amount: rate × base, rounded to the shop decimals' );
check( KP_Marketer::target_status( 'processing', array(), true ) === 'pending', 'status: open order → pending' );
check( KP_Marketer::target_status( 'completed', array(), true ) === 'approved', 'status: completed cash order → approved' );
check( KP_Marketer::target_status( 'completed', array( 'cleared', 'deposited' ), true ) === 'pending', 'status: completed but a cheque not cleared → pending' );
check( KP_Marketer::target_status( 'completed', array( 'cleared', 'returned' ), true ) === 'approved', 'status: all live cheques cleared → approved' );
check( KP_Marketer::target_status( 'completed', array( 'bounced' ), false ) === 'approved', 'status: cheque wait can be switched off' );
check( KP_Marketer::target_status( 'cancelled', array(), true ) === 'void' && KP_Marketer::target_status( 'refunded', array(), true ) === 'void', 'status: cancelled / refunded → void' );
check( KP_Marketer::in_window( '2026-01-01 10:00:00', 0, '2030-01-01' ) && KP_Marketer::in_window( '2026-01-01', 12, '2026-12-31' ) && ! KP_Marketer::in_window( '2026-01-01', 12, '2027-01-02' ), 'window: 0 = while active; N months otherwise' );
check( KP_Marketer::mask_mobile( '09121234567' ) === '0912•••4567', 'customer mobile masked for the marketer' );
$mk = src( 'includes/class-kp-marketer.php' );
check( preg_match( '/function assign.*?\$cur && ! \$force.*?update_user_meta\( \$customer_id, self::REF/s', $mk ) === 1, 'attribution: first referrer stays unless the manager forces' );
check( preg_match( '/function apply_code.*?! self::is_active\( \$m->ID \)/s', $mk ) === 1, 'inactive codes are refused' );
check( preg_match( '/function record.*?row_for_order.*?self::eligible\( \$mid, \$cid \).*?self::rate_of/s', $mk ) === 1, 'commission only while the marketer is active (and in window), once per order, rate frozen' );
check( preg_match( "/function sync.*?'paid' === \\\$row->status.*?return;.*?target_status/s", $mk ) === 1, 'paid rows are never changed by later order events' );
check( strpos( $mk, "'woocommerce_order_status_changed'" ) !== false && strpos( $mk, "'woocommerce_order_refunded'" ) !== false && strpos( $mk, "'kp_cheque_status_changed'" ) !== false, 'ledger follows order status, refunds and cheques' );
check( preg_match( "/function pay.*?marketer_id = %d AND status = 'approved'/s", $mk ) === 1, 'payout: only approved rows of that marketer' );
foreach ( array( 'handle_save' => "'kp_mkt_save'", 'handle_toggle' => "'kp_mkt_toggle_' . \$uid", 'handle_pay' => "'kp_mkt_pay'", 'handle_export' => "'kp_mkt_export'" ) as $fn => $nonce ) {
	check( preg_match( '/function ' . $fn . '.*?manage_woocommerce.*?check_admin_referer\( ' . preg_quote( $nonce, '/' ) . ' \)/s', $mk ) === 1, "admin $fn: capability + nonce" );
}
check( preg_match( '/function make_marketer.*?KP_Auth::is_staff.*?KP_ROLE/s', $mk ) === 1, 'staff and colleagues are never turned into marketers' );
$au = src( 'includes/class-kp-auth.php' );
check( preg_match( "/function is_staff.*?'manage_options', 'manage_woocommerce', 'edit_others_posts', 'publish_posts'/s", $au ) === 1 && ! preg_match( "/function is_staff[^}]*'edit_posts'/s", $au ), 'staff = real staff capabilities, not edit_posts (some plugins give that to customers)' );
check( strpos( $mk, "'httponly' => true" ) !== false && strpos( $mk, "'samesite' => 'Lax'" ) !== false, 'referral cookie: httponly + SameSite' );
check( strpos( src( 'includes/class-kp-pricing.php' ), 'KP_Marketer::is_marketer() ? self::marketer_price_html' ) !== false && strpos( src( 'includes/class-kp-pricing.php' ), 'function filter_price( $price, $product ) {' . "\n\t\tif ( ! self::is_colleague()" ) !== false, 'marketers see colleague prices; cart price stays retail' );
check( strpos( src( 'includes/class-kp-auth.php' ), "KP_Marketer::apply_code( \$user->ID" ) !== false && strpos( src( 'assets/kp.js' ), 'mkt:' ) !== false, 'login page: optional marketer code' );

// --- v1.13: architecture (autoloader + module registry + admin hub)
$main = src( 'koushaplus-login-pricing.php' );
check( strpos( $main, 'spl_autoload_register' ) !== false && substr_count( $main, 'require_once KP_PATH' ) === 0, 'autoloader replaces the manual require list' );
preg_match( "/function modules\(\).*?array\((.*?)\);/s", $main, $mm );
preg_match_all( "/'(KP_\w+)'/", isset( $mm[1] ) ? $mm[1] : '', $mods );
foreach ( $mods[1] as $cls ) {
	$file = 'includes/class-' . strtolower( str_replace( '_', '-', $cls ) ) . '.php';
	$code = file_exists( "$root/$file" ) ? src( $file ) : '';
	check( '' !== $code && preg_match( '/class ' . $cls . '\b/', $code ) && preg_match( '/public static function (init|install)\(/', $code ), "module $cls: file found by the autoloader, has init/install" );
}
check( count( $mods[1] ) >= 19 && in_array( 'KP_Wallet', $mods[1], true ) && in_array( 'KP_Portal', $mods[1], true ) && 'KP_Settings' === $mods[1][0], 'registry lists every module, settings first' );
check( preg_match( "/function activate.*?self::each\( 'install' \)/s", $main ) && preg_match( "/function init.*?self::each\( 'maybe_install' \).*?self::each\( 'init' \)/s", $main ), 'registry runs install on activation, maybe_install + init on load' );
$adm = src( 'includes/class-kp-admin.php' );
check( strpos( $adm, "add_menu_page( 'کوشا پلاس'" ) !== false, 'admin hub: one top-level menu' );
$parents = 0;
foreach ( glob( "$root/includes/*.php" ) as $f ) {
	$parents += preg_match_all( "/add_submenu_page\( 'woocommerce'|add_options_page\(/", file_get_contents( $f ) );
}
check( 0 === $parents, 'no plugin page left under WooCommerce or Settings' );
check( strpos( src( 'includes/class-kp-settings.php' ), "public static function url( \$tab = '' )" ) !== false && ! preg_match( "/options-general\.php\?page=kp-settings/", implode( '', array_map( 'file_get_contents', glob( "$root/includes/*.php" ) ) ) ), 'settings links go through KP_Settings::url()' );
check( substr_count( src( 'includes/class-kp-settings.php' ), 'data-tab="' ) >= 10 && strpos( src( 'assets/kp-admin-ui.js' ), 'kp-tab-panel' ) !== false, 'settings split into tabs (one form, save unchanged)' );

// --- v1.13: wallet
require_once "$root/includes/class-kp-wallet.php";
check( KP_Wallet::parse_amount( '۱٬۲۵۰٬۰۰۰ تومان' ) === 1250000.0 && KP_Wallet::parse_amount( '5,000,000' ) === 5000000.0, 'wallet: amount parsing (Persian digits, separators)' );
check( '' === KP_Wallet::topup_error( 1000000, 100000, 500000000 ) && '' !== KP_Wallet::topup_error( 50000, 100000, 0 ) && '' !== KP_Wallet::topup_error( 600000000, 100000, 500000000 ) && '' !== KP_Wallet::topup_error( 0, 1, 0 ), 'wallet: top-up min / max / empty' );
check( KP_Wallet::checkout_share( 300000, 1000000 ) === 300000.0 && KP_Wallet::checkout_share( 3000000, 1000000 ) === 1000000.0 && KP_Wallet::checkout_share( -5, 100 ) === 0.0, 'wallet: checkout uses min(balance, payable), never negative' );
check( KP_Wallet::can_debit( 100, 100 ) && ! KP_Wallet::can_debit( 99, 100 ) && KP_Wallet::can_debit( 100, -100 ), 'wallet: no debit below zero' );
$wa = src( 'includes/class-kp-wallet.php' );
check( preg_match( "/function post\(.*?GET_LOCK.*?by_ref\( \\\$ref \).*?return \(int\) \\\$done->id.*?can_debit.*?RELEASE_LOCK/s", $wa ) === 1, 'wallet post: per-user lock, idempotent on ref, balance check inside the lock' );
check( strpos( $wa, 'UNIQUE KEY ref (ref)' ) !== false, 'wallet: unique ref in the table (database-level double-post guard)' );
check( preg_match( "/function debit_order.*?'order:' \. \\\$order->get_id\(\).*?throw new Exception/s", $wa ) === 1, 'checkout debit: once per order; failure stops the checkout' );
check( preg_match( "/function reverse_order.*?by_ref\( 'order:' \. \\\$order_id \) && ! self::by_ref\( 'reversal:' \. \\\$order_id \)/s", $wa ) === 1, 'cancel / refund: wallet share returned once, only if it was taken' );
check( preg_match( "/function on_paid.*?is_topup.*?'topup:' \. \\\$order_id/s", $wa ) === 1 && strpos( $wa, "'woocommerce_order_status_processing'" ) !== false && strpos( $wa, "'woocommerce_order_status_completed'" ) !== false, 'top-up credited once when paid' );
check( preg_match( '/function topup_gateways_filter.*?is_checkout_pay_page.*?is_topup.*?unset/s', $wa ) === 1 && strpos( src( 'includes/class-kp-settlement.php' ), 'KP_Wallet::is_topup_payment_page()' ) !== false, 'top-up paid online only (no cheque / cash on delivery), whatever the settlement choice' );
foreach ( array( 'handle_adjust' => "'kp_wallet_adjust'", 'handle_refund' => "'kp_wallet_refund_' . \$oid", 'handle_export' => "'kp_wallet_export'" ) as $fn => $nonce ) {
	check( preg_match( '/function ' . $fn . '.*?manage_woocommerce.*?check_admin_referer\( ' . preg_quote( $nonce, '/' ) . ' \)/s', $wa ) === 1, "wallet admin $fn: capability + nonce" );
}
check( preg_match( "/function handle_topup.*?wp_verify_nonce\( sanitize_key\( \\\$_POST\['kp_wallet_nonce'\] \), 'kp_wallet_topup' \).*?topup_error/s", $wa ) === 1, 'customer top-up: nonce + server-side limits' );
check( strpos( src( 'includes/class-kp-marketer.php' ), '(float) $order->get_meta( KP_Wallet::USED )' ) !== false && strpos( src( 'includes/class-kp-marketer.php' ), 'KP_Wallet::is_topup( $order )' ) !== false, 'commission counts wallet-paid money; no commission on top-ups' );

// --- v1.13: standalone login portal
require_once "$root/includes/class-kp-portal.php";
check( KP_Portal::should_redirect_wp_login( 'customers', 'GET', '', array() ), 'wp-login: plain visit → portal' );
check( ! KP_Portal::should_redirect_wp_login( 'customers', 'POST', '', array() ), 'wp-login: POST (staff login form) never redirected' );
check( ! KP_Portal::should_redirect_wp_login( 'customers', 'GET', '', array( 'staff' => '1' ) ), 'wp-login: ?staff=1 stays' );
check( ! KP_Portal::should_redirect_wp_login( 'customers', 'GET', '', array( 'redirect_to' => 'https://x.ir/wp-admin/' ) ), 'wp-login: on the way to wp-admin stays' );
check( ! KP_Portal::should_redirect_wp_login( 'customers', 'GET', 'logout', array() ) && ! KP_Portal::should_redirect_wp_login( 'customers', 'GET', 'rp', array() ) && ! KP_Portal::should_redirect_wp_login( 'customers', 'GET', 'lostpassword', array() ), 'wp-login: logout / password reset untouched' );
check( ! KP_Portal::should_redirect_wp_login( 'open', 'GET', '', array() ), 'wp-login: "open" mode leaves it alone' );
check( KP_Portal::should_redirect_wp_login( 'customers', 'GET', 'register', array() ), 'wp-login register → portal' );
$po = src( 'includes/class-kp-portal.php' );
check( preg_match( "/function serve.*?is_user_logged_in.*?nocache_headers.*?X-Frame-Options.*?templates\/portal\.php/s", $po ) === 1, 'portal: logged-in users redirected; no-cache, no framing' );
check( preg_match( '/function login_url.*?is_admin_target.*?staff/s', $po ) === 1, 'admin login links keep wp-login.php (staff never sent to the portal)' );
check( strpos( src( 'includes/class-kp-auth.php' ), 'wp_validate_redirect( $r' ) !== false, 'portal redirect_to validated (no open redirect)' );
check( file_exists( "$root/templates/portal.php" ) && strpos( src( 'templates/portal.php' ), 'KP_Auth::form_html(' ) === false &&strpos( src( 'templates/portal.php' ), "\$data['form']" ) !== false && strpos( src( 'templates/portal.php' ), 'wp_head' ) === false, 'portal template: standalone (no theme wp_head), shared form' );
check( strpos( src( 'assets/kp.js' ), 'OTPCredential' ) !== false && strpos( src( 'assets/kp.js' ), 'requestSubmit' ) !== false, 'login: code auto-submits; WebOTP where supported' );

// --- v1.15: guests sent from the cart's checkout button to the login portal
check( KP_Auth::should_redirect_checkout( 1, false, true, '' ), 'checkout: guest → login portal' );
check( ! KP_Auth::should_redirect_checkout( 1, true, true, '' ), 'checkout: logged-in user stays' );
check( ! KP_Auth::should_redirect_checkout( 0, false, true, '' ), 'checkout: setting off leaves guests alone' );
check( ! KP_Auth::should_redirect_checkout( 1, false, false, '' ), 'checkout: other pages untouched' );
check( ! KP_Auth::should_redirect_checkout( 1, false, true, 'order-pay' ) && ! KP_Auth::should_redirect_checkout( 1, false, true, 'order-received' ), 'checkout: order-pay link and thank-you page stay open' );
check( preg_match( '/function maybe_redirect_checkout.*?wp_doing_ajax.*?KP_Portal::url\( wc_get_checkout_url\(\) \)/s', src( 'includes/class-kp-auth.php' ) ) === 1 && strpos( src( 'includes/class-kp-auth.php' ), "'maybe_redirect_checkout' ), 5" ) !== false, 'checkout: login returns to checkout; hooked on template_redirect' );
check( strpos( src( 'includes/class-kp-settings.php' ), "'redirect_checkout' => 1" ) !== false && strpos( src( 'includes/class-kp-settings.php' ), "\$out['redirect_checkout']" ) !== false && strpos( src( 'includes/class-kp-settings.php' ), '[redirect_checkout]' ) !== false, 'checkout redirect setting: default on, saved, shown' );

echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit( $fail ? 1 : 0 );
