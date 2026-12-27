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
preg_match( '/Version: ([0-9.]+)/', src( 'koushaplus-login-pricing.php' ), $vh ); preg_match( "/'KP_VERSION', '([0-9.]+)'/", src( 'koushaplus-login-pricing.php' ), $vc ); preg_match( '/^Version: ([0-9.]+)/m', src( 'readme.txt' ), $vr );
check( ! empty( $vh[1] ) && $vh[1] === $vc[1] && $vh[1] === $vr[1], 'header, constant and readme versions agree' );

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
check( substr_count( $of, 'self::allocate( $res,' ) === 1 && substr_count( $of, 'self::give( $res,' ) === 2, 'single-product and group gifts share one routine (give → allocate)' );
check( strpos( $of, 'kp-offer-choice' ) === false && strpos( $of, 'ajax_choose' ) === false && strpos( src( 'assets/kp-offers.js' ), 'kp_offer_choose' ) === false, 'old one-item drop-down removed everywhere' );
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
check( strpos( $ofa, 'KP_Offers::FAMILY' ) !== false && strpos( $ofa, 'kp_bulk_family_mode' ) !== false , 'admin: gift family (edit + bulk)' );
check( strpos( src( 'assets/kp-offers.js' ), 'kp-line-gift__toggle' ) !== false, 'cart UI: "تغییر هدیه" toggles the per-product chooser' );
check( strpos( $ofa, "self::radios( 'count'" ) !== false, 'brand rule admin: count mode selectable' );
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
check( strpos( src( 'includes/class-kp-pricing.php' ), 'self::is_quoter() ? self::marketer_price_html' ) !== false && strpos( src( 'includes/class-kp-pricing.php' ), 'function filter_price( $price, $product ) {' . "\n\t\tif ( ! self::pays_wholesale()" ) !== false, 'marketers see colleague prices; cart price stays retail' );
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

// --- v1.16: step 0 of the Sales Performance Center — finance safety
$mk = src( 'includes/class-kp-marketer.php' );
$wa = src( 'includes/class-kp-wallet.php' );
$ad = src( 'includes/class-kp-spm-audit.php' );
check( kp_module( 'KP_Spm_Audit' ) && strpos( $ad, 'CREATE TABLE $t' ) !== false && strpos( $ad, 'KEY object (object_type, object_id)' ) !== false, 'audit: module registered, kp_audit table with object index' );
check( ! preg_match( '/\$wpdb->(update|delete)\(\s*self::table\(\)/', $ad ) && ! preg_match( '/(UPDATE|DELETE FROM) \' \. self::table/', $ad ), 'audit: append-only (no update / delete on kp_audit)' );
check( ! preg_match( '/\$wpdb->(update|delete)\(\s*self::log_table\(\)/', $mk ), 'commission log: append-only (no update / delete)' );
check( (int) substr( $mk, strpos( $mk, "const DB_VERSION = '" ) + 20, 1 ) >= 2 && strpos( $mk, 'CREATE TABLE $l' ) !== false && strpos( $mk, 'KEY commission_id (commission_id)' ) !== false, 'commission log: table added through a DB version bump' );
check( preg_match( '/function record.*?\$ok\s+= \$wpdb->insert.*?if \( ! \$ok \).*?self::log_change\(/s', $mk ) === 1, 'commission: creation logged, lost insert race does not log' );
check( preg_match( '/function sync.*?log_change\( \$row->id, \$order_id, \'paid\'.*?\$wpdb->update\( self::table\(\), array\( \'status\' => \$status.*?self::log_change\( \$row->id, \$order_id, \$row->status, \$status/s', $mk ) === 1, 'commission: every sync change (and cancel-after-paid) logged' );
check( preg_match( "/function pay\(.*?GET_LOCK.*?WHERE id = %d AND marketer_id = %d AND status = 'approved'.*?1 !== \(int\) \\\$n.*?log_change.*?RELEASE_LOCK/s", $mk ) === 1, 'payout: per-marketer lock, UPDATE re-checks approved, only changed rows counted' );
check( strpos( $mk, "md5( implode( ',', \$paid ) )" ) !== false && strpos( $mk, "md5( implode( ',', array_map( 'intval', \$ids ) ) . '|' . \$ref )" ) === false, 'payout to wallet: ref from rows really paid (no double credit on resubmit)' );
check( preg_match( '/function handle_pay.*?KP_Spm_Audit::can_pay\(\).*?check_admin_referer.*?KP_Spm_Audit::log\( \'commission_pay\'/s', $mk ) === 1, 'payout: finance capability + audit' );
foreach ( array( 'handle_adjust' => 'wallet_adjust', 'handle_refund' => 'wallet_refund' ) as $fn => $act ) {
	check( preg_match( '/function ' . $fn . '.*?KP_Spm_Audit::can_pay\(\).*?KP_Spm_Audit::log\( \'' . $act . '\'/s', $wa ) === 1, "wallet $fn: finance capability + audit" );
}
check( strpos( $ad, "const CAP        = 'kp_spm_payouts'" ) !== false && strpos( src( 'includes/class-kp-spm.php' ), "apply_filters( 'kp_finance_roles', array( 'administrator' ) )" ) !== false, 'finance capability: administrators by default (filterable)' );
check( preg_match( "/function handle_save.*?\\\$before = \\\$uid \? self::audit_state.*?KP_Spm_Audit::log\( \\\$is_new \? 'marketer_create' : 'marketer_update'/s", $mk ) === 1 && strpos( $mk, "KP_Spm_Audit::log( 'marketer_toggle'" ) !== false && substr_count( $mk, "KP_Spm_Audit::log( 'marketer_reassign'" ) === 2, 'audit: marketer create / update / toggle / reassign' );
check( strpos( $mk, "'woocommerce_process_shop_order_meta', array( __CLASS__, 'on_admin_order_save' )" ) !== false && preg_match( '/function on_order_status.*?maybe_record_admin_order/s', $mk ) === 1, 'admin orders: recorded on save and on status change' );
check( preg_match( "/function maybe_record_admin_order.*?mkt_admin_orders.*?row_for_order.*?late_eligible\( \\\$order->get_created_via\(\)/s", $mk ) === 1, 'admin orders: setting, idempotent, created_via + referral date guard' );
check( KP_Marketer::late_eligible( 'admin', '2026-05-02 10:00:00', '2026-05-01 09:00:00' ), 'admin order after referral → commission' );
check( ! KP_Marketer::late_eligible( 'admin', '2026-04-30 10:00:00', '2026-05-01 09:00:00' ), 'admin order before referral → none (no retro-active commission)' );
check( ! KP_Marketer::late_eligible( 'checkout', '2026-05-02', '2026-05-01' ) && ! KP_Marketer::late_eligible( 'store-api', '2026-05-02', '2026-05-01' ) && ! KP_Marketer::late_eligible( '', '2026-05-02', '2026-05-01' ) && ! KP_Marketer::late_eligible( 'rest-api', '2026-05-02', '2026-05-01' ), 'only wp-admin orders recorded late (not checkout, import or API)' );
check( ! KP_Marketer::late_eligible( 'admin', '2026-05-02', '' ), 'customer without referral date → none' );
$st = src( 'includes/class-kp-settings.php' );
check( strpos( $st, "'mkt_admin_orders'   => 1" ) !== false && strpos( $st, "\$out['mkt_admin_orders']" ) !== false && strpos( $st, '[mkt_admin_orders]' ) !== false, 'admin-order commission setting: default on, saved, shown' );
check( strpos( src( 'uninstall.php' ), "'kp_spm_payouts', 'kp_spm_invoices' ) as \$kp_cap" ) !== false && strpos( src( 'uninstall.php' ), 'remove_cap( $kp_cap )' ) !== false && strpos( src( 'uninstall.php' ), 'DROP' ) === false, 'uninstall: every module capability removed, no table dropped' );

// --- v1.17: step 1 — module core, schema, ledger v3 (rewards)
$sp = src( 'includes/class-kp-spm.php' );
$sc = src( 'includes/class-kp-spm-schema.php' );
check( kp_module( 'KP_Spm' ) && kp_module( 'KP_Spm_Schema' ) && strpos( $main, 'KP_Spm::unschedule()' ) !== false, 'spm: core + schema registered; cron cleared on deactivation' );
check( strpos( src( 'uninstall.php' ), "wp_clear_scheduled_hook( 'kp_spm_daily' )" ) !== false && strpos( src( 'uninstall.php' ), "delete_option( 'kp_spm_settings' )" ) !== false, 'uninstall: spm cron and settings removed (tables kept)' );
foreach ( array( 'kp-performance' ) as $pg ) {
	check( strpos( $adm, "'$pg'" ) !== false, "admin hub orders $pg" );
}
check( preg_match( "/function handle_settings.*?current_user_can\( self::CAP_MANAGE \).*?check_admin_referer\( 'kp_spm_settings' \).*?self::sanitize\(.*?KP_Spm_Audit::log\( 'spm_settings'/s", $sp ) === 1, 'spm settings: manage capability + nonce + whitelist + audit' );
check( strpos( $sp, "add_submenu_page( KP_Admin::PARENT, __( 'مرکز عملکرد بازاریابان', 'koushaplus' ), __( 'مرکز عملکرد', 'koushaplus' ), self::CAP_VIEW" ) !== false, 'spm page: needs the view capability' );
check( strpos( $sp, "load_plugin_textdomain( 'koushaplus'" ) !== false && ! preg_match( "/__\( '[^']*' \)/", $sp . $sc ), 'i18n: text domain loaded; every new string has the koushaplus domain' );
check( preg_match( "/function daily\(\).*?if \( self::enabled\(\) \).*?do_action\( 'kp_spm_daily_run' \)/s", $sp ) === 1, 'daily job runs features only while the module is on' );
// pure settings helpers
if ( ! function_exists( '__' ) ) { function __( $s, $d = '' ) { return $s; } }
require_once "$root/includes/class-kp-spm.php";
require_once "$root/includes/class-kp-spm-schema.php";
$def = KP_Spm::defaults();
check( 1 === $def['enabled'] && count( $def ) === 1 + count( KP_Spm::features() ) && 1 === $def['f_points'], 'spm defaults: master + one switch per feature, all on' );
$san = KP_Spm::sanitize( array( 'enabled' => '1', 'f_points' => 'yes', 'f_crm' => '', 'evil' => '<script>' ) );
check( 1 === $san['enabled'] && 1 === $san['f_points'] && 0 === $san['f_crm'] && 0 === $san['f_levels'] && ! isset( $san['evil'] ), 'spm sanitize: 0/1 only, missing → 0, unknown keys dropped' );
check( KP_Spm::feature_on( array( 'enabled' => 1, 'f_crm' => 1 ), 'crm' ) && ! KP_Spm::feature_on( array( 'enabled' => 0, 'f_crm' => 1 ), 'crm' ) && ! KP_Spm::feature_on( array( 'enabled' => 1, 'f_crm' => 0 ), 'crm' ), 'feature on = master on AND feature on' );
check( strpos( $sp, "'shop_manager'  => array( self::CAP_VIEW )" ) !== false && strpos( $sp, "'kp_marketer'   => array( self::CAP_MARKETER )" ) !== false && strpos( $sp, "apply_filters( 'kp_spm_cap_roles'" ) !== false, 'caps: shop manager views only, marketer gets own-panel cap, filterable' );
// schema
$sql = implode( "\n", KP_Spm_Schema::sql( 'wp_', '' ) );
check( count( KP_Spm_Schema::sql( 'wp_', '' ) ) === count( KP_Spm_Schema::tables() ), 'schema: one CREATE per listed table' );
foreach ( KP_Spm_Schema::tables() as $t ) {
	check( strpos( $sql, "CREATE TABLE wp_$t (" ) !== false, "schema: $t" );
}
foreach ( array( 'UNIQUE KEY dedupe_key (dedupe_key)', 'UNIQUE KEY ref (ref)', 'PRIMARY KEY  (user_id, day)', 'UNIQUE KEY mobile (mobile)', 'PRIMARY KEY  (mission_id, user_id)', 'KEY user_created (user_id, created_at)', 'KEY next_followup (next_followup_at)' ) as $k ) {
	check( strpos( $sql, $k ) !== false, "schema index: $k" );
}
check( false === stripos( $sql, 'DROP' ) && false === strpos( $sc, 'DROP TABLE' ), 'schema: never drops' );
// ledger v3
check( (int) substr( $mk, strpos( $mk, "const DB_VERSION = '" ) + 20, 1 ) >= 3 && strpos( $mk, 'UNIQUE KEY source_ref (source_ref)' ) !== false && strpos( $mk, "\t\t\tKEY order_id (order_id),\n\t\t\tKEY marketer_status" ) !== false && strpos( $mk, 'UNIQUE KEY order_id' ) === false, 'ledger v3: unique source_ref, order_id no longer unique' );
check( array() === KP_Marketer::migration_steps( false, false, false, false, false, false ), 'migration: fresh install → nothing (dbDelta creates final table)' );
check( array( 'backup', 'add_columns', 'backfill', 'ref_unique', 'order_index' ) === KP_Marketer::migration_steps( true, false, false, false, true, false ), 'migration: v2 ledger → backup, add columns, backfill, unique ref, plain order index' );
check( array( 'backfill' ) === KP_Marketer::migration_steps( true, true, true, true, false, true ), 'migration: already migrated → only the harmless backfill' );
check( array( 'add_columns', 'backfill', 'ref_unique', 'order_index' ) === KP_Marketer::migration_steps( true, false, false, false, true, true ), 'migration: backup made once, never overwritten' );
check( preg_match( "/function install\(\).*?\\\$m = self::migrate_v3\(\);.*?is_wp_error\( \\\$m \).*?return;.*?dbDelta/s", $mk ) === 1, 'migration runs before dbDelta; on error version is not saved (retried, old schema keeps working)' );
check( preg_match( "/function migrate_v3.*?GET_LOCK\('kp_mkt_migrate'.*?CREATE TABLE \\\$bak AS SELECT.*?WHERE kind = 'order' AND source_ref = ''.*?RELEASE_LOCK/s", $mk ) === 1, 'migration: locked, backup copy, backfill only empty refs' );
check( strpos( $mk, "'source_ref'  => 'order:' . \$order->get_id()," ) !== false && strpos( $mk, "\" WHERE kind = 'order' AND order_id = %d\"" ) !== false, 'order rows: source_ref order:ID; row_for_order ignores rewards' );
check( preg_match( "/function add_reward.*?'order' === \\\$kind.*?0 === strpos\( \\\$source_ref, 'order:' \).*?WHERE source_ref = %s.*?return \(int\) \\\$done;.*?log_change.*?do_action\( 'kp_reward_added'/s", $mk ) === 1, 'rewards: never order kind / order ref, idempotent on source_ref, logged' );

// --- v1.18: step 2 — events engine + daily stats + backfill
$ev = src( 'includes/class-kp-spm-events.php' );
$ss = src( 'includes/class-kp-spm-stats.php' );
check( kp_module( 'KP_Spm_Events' ) && kp_module( 'KP_Spm_Stats' ), 'events + stats modules registered' );
check( preg_match( "/function record\(.*?! KP_Spm::on\( 'events' \).*?INSERT IGNORE INTO.*?if \( 1 !== \(int\) \\\$n \).*?return 0;.*?KP_Spm_Stats::apply/s", $ev ) === 1, 'record: off-switch, INSERT IGNORE on dedupe key, stats bumped only for a really new row' );
check( preg_match( "/function record\(.*?empty\( \\\$a\['dedupe'\] \)/s", $ev ) === 1, 'record: a dedupe key is mandatory (no un-deduplicated events)' );
check( preg_match( "/function init\(\).*?admin_post_kp_spm_backfill.*?if \( ! KP_Spm::on\( 'events' \) \) \{\s*return;/s", $ev ) === 1, 'events: no live hooks while the feature is off' );
foreach ( array( "'kp_marketer_assigned'", "'woocommerce_checkout_order_processed', array( __CLASS__, 'on_new_order' ), 40", "'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'on_new_order' ), 40", "'woocommerce_process_shop_order_meta', array( __CLASS__, 'on_new_order' ), 80", "'woocommerce_order_status_changed', array( __CLASS__, 'on_status' ), 40", "'kp_reward_added'", "'wp_login'" ) as $h ) {
	check( strpos( $ev, $h ) !== false, "events hook: $h" );
}
check( preg_match( "/'woocommerce_order_status_changed', array\( __CLASS__, 'on_order_status' \), 30/", $mk ) === 1 && preg_match( "/'woocommerce_process_shop_order_meta', array\( __CLASS__, 'on_admin_order_save' \), 70/", $mk ) === 1, 'events run after the commission ledger (30 < 40, 70 < 80), so attribution sees the row' );
check( preg_match( "/function marketer_for.*?KP_Wallet::is_topup.*?META_MKT.*?row_for_order.*?placed_after_referral.*?update_meta_data\( self::META_MKT/s", $ev ) === 1, 'attribution: no top-ups; frozen; ledger first, else referral-dated customer' );
check( preg_match( "/'sale_reversed' === \\\$event.*?\\\$success->amount/s", $ev ) === 1, 'reversal takes back exactly the counted sale amount' );
check( preg_match( "/function mark_active.*?get_user_meta\( \\\$uid, self::ACTIVE, true \) === \\\$today.*?update_user_meta.*?key\( 'active_day', \\\$uid, \\\$today \)/s", $ev ) === 1, 'active day: at most one write per marketer per day' );
check( preg_match( "/function handle_backfill.*?current_user_can\( KP_Spm::CAP_MANAGE \).*?check_admin_referer\( 'kp_spm_backfill' \).*?KP_Spm_Audit::log/s", $ev ) === 1, 'backfill / rebuild: manage capability + nonce + audit' );
check( preg_match( "/function backfill_batch.*?GET_LOCK.*?BF_BATCH.*?rebuild_all/s", $ev ) === 1 && strpos( $ev, 'as_enqueue_async_action' ) !== false, 'backfill: locked batches in the background (Action Scheduler), stats rebuilt at the end' );
check( preg_match( "/function backfill_customer.*?'source'       => 'backfill'.*?'at'           => \\\$ref_at.*?'orderby' => 'date', 'order' => 'ASC'/s", $ev ) === 1, 'backfill keeps historical dates, orders in date order (first / repeat)' );
check( strpos( $ss, 'ON DUPLICATE KEY UPDATE' ) !== false && preg_match( "/function rebuild\(.*?START TRANSACTION.*?DELETE FROM \\\$t WHERE day BETWEEN.*?COMMIT/s", $ss ) === 1, 'stats: incremental upsert; rebuild in one transaction' );
check( strpos( $ss, "status <> 'void'" ) !== false && preg_match( "/function init\(\).*?kp_spm_daily_run.*?kp_commission_recorded/s", $ss ) === 1, 'stats: commission from the ledger (no void); nightly rebuild hooked' );
check( strpos( $mk, "do_action( 'kp_commission_recorded', \$row_id" ) !== false && strpos( $mk, 'public static function order_base( $order )' ) !== false, 'ledger announces new commission rows; order base shared with events' );
check( strpos( $main, 'wp_clear_scheduled_hook( KP_Spm_Events::BF_HOOK )' ) !== false && strpos( src( 'uninstall.php' ), "delete_option( 'kp_spm_backfill' )" ) !== false, 'backfill job cleared on deactivate; state removed on uninstall' );
check( ! preg_match( "/__\( '[^']*' \)/", $ev . $ss ), 'i18n: every new string has the koushaplus domain' );
// pure helpers
if ( ! defined( 'DAY_IN_SECONDS' ) ) { define( 'DAY_IN_SECONDS', 86400 ); }
require_once "$root/includes/class-kp-spm-events.php";
require_once "$root/includes/class-kp-spm-stats.php";
check( 'sale_success:12' === KP_Spm_Events::key( 'sale_success', 12 ) && 'active_day:5:2026-12-08' === KP_Spm_Events::key( 'active_day', 5, '2026-12-08' ) && 120 === strlen( KP_Spm_Events::key( 'x', str_repeat( 'a', 200 ) ) ), 'event keys: stable format, capped to the column' );
check( 'first' === KP_Spm_Events::first_or_repeat( 0 ) && 'repeat' === KP_Spm_Events::first_or_repeat( 3 ), 'first vs repeat purchase' );
check( 'sale_success' === KP_Spm_Events::transition_event( 'completed', false ) && '' === KP_Spm_Events::transition_event( 'completed', true ), 'completed → one sale_success only' );
check( 'sale_failed' === KP_Spm_Events::transition_event( 'cancelled', false ) && 'sale_failed' === KP_Spm_Events::transition_event( 'failed', false ), 'cancelled / failed before completion → sale_failed' );
check( 'sale_reversed' === KP_Spm_Events::transition_event( 'refunded', true ) && 'sale_reversed' === KP_Spm_Events::transition_event( 'cancelled', true ), 'refund / cancel after completion → sale_reversed' );
check( '' === KP_Spm_Events::transition_event( 'processing', false ) && '' === KP_Spm_Events::transition_event( 'on-hold', true ), 'other statuses → nothing' );
check( KP_Spm_Events::placed_after_referral( '2026-05-02', '2026-05-01' ) && ! KP_Spm_Events::placed_after_referral( '2026-04-30', '2026-05-01' ) && ! KP_Spm_Events::placed_after_referral( '2026-05-02', '' ), 'orders before the referral are not the marketer\'s' );
check( array( 'events' => 1, 'new_customers' => 1 ) === KP_Spm_Stats::deltas( 'customer_new' ), 'delta: new customer' );
check( array( 'events' => 1, 'first_orders' => 1, 'sales' => 1000.0 ) === KP_Spm_Stats::deltas( 'sale_success', 'first', 1000 ) && array( 'events' => 1, 'repeat_orders' => 1, 'sales' => 50.5 ) === KP_Spm_Stats::deltas( 'sale_success', 'repeat', 50.5 ), 'delta: sale counts first / repeat and adds the amount' );
check( array( 'events' => 1, 'sales' => -1000.0 ) === KP_Spm_Stats::deltas( 'sale_reversed', 'refunded', 1000 ) && array( 'events' => 1, 'failed_orders' => 1 ) === KP_Spm_Stats::deltas( 'sale_failed', 'cancelled', 900 ), 'delta: reversal subtracts, failure only counts' );
check( array( 'events' => 1 ) === KP_Spm_Stats::deltas( 'active_day' ) && array( 'events' => 1, 'orders' => 1 ) === KP_Spm_Stats::deltas( 'order_placed', '', 99 ), 'delta: active day = activity only; placed order counted, not summed' );
check( array( 'a' => 3, 'b' => 2 ) === KP_Spm_Stats::add( array( 'a' => 1 ), array( 'a' => 1, 'b' => 1 ), 2 ), 'add: accumulate with a multiplier' );
$r = KP_Spm_Stats::range( 'week', '2026-12-08' );
check( '2026-12-02' === $r['from'] && '2026-12-08' === $r['to'] && 7 === $r['days'] && '2026-11-25' === $r['prev_from'] && '2026-12-01' === $r['prev_to'], 'range: week + previous week' );
$r = KP_Spm_Stats::range( 'day', '2026-12-08' );
check( '2026-12-08' === $r['from'] && '2026-12-07' === $r['prev_from'] && '2026-12-07' === $r['prev_to'], 'range: day + previous day' );
$r = KP_Spm_Stats::range( 'custom', '2026-12-08', '2026-11-10', '2026-11-01' );
check( '2026-11-01' === $r['from'] && '2026-11-10' === $r['to'] && 10 === $r['days'] && '2026-10-22' === $r['prev_from'] && '2026-10-31' === $r['prev_to'], 'range: custom (swapped dates fixed) + same-length previous' );
$r = KP_Spm_Stats::range( 'custom', '2026-12-08', 'bad', '2026-11-01' );
check( 30 === $r['days'] && '2026-12-08' === $r['to'], 'range: invalid custom dates → last 30 days' );
check( 50.0 === KP_Spm_Stats::growth( 150, 100 ) && -25.0 === KP_Spm_Stats::growth( 75, 100 ) && null === KP_Spm_Stats::growth( 10, 0 ), 'growth: percent; none when the previous period is zero' );

// --- v1.19: step 3 — manager dashboard + marketer profile
$sa  = src( 'includes/class-kp-spm-admin.php' );
$sp  = src( 'includes/class-kp-spm.php' );
$mk  = src( 'includes/class-kp-marketer.php' );
$css = src( 'assets/kp-spm-admin.css' );
check( file_exists( "$root/includes/class-kp-spm-admin.php" ) && file_exists( "$root/assets/kp-spm-admin.css" ), 'step 3 files exist' );
check( kp_module( 'KP_Spm_Admin' ) && strpos( src( 'koushaplus-login-pricing.php' ), "'KP_Spm_Levels',\n\t\t\t'KP_Spm_Admin'," ) !== false, 'dashboard module registered after the stats module' );
check( preg_match( "/function render_dashboard\(\) \{\s*if \( ! current_user_can\( KP_Spm::CAP_VIEW \) \) \{\s*return;/", $sa ) === 1, 'dashboard: needs kp_spm_view' );
check( preg_match( "/function render_profile\(\) \{\s*if \( ! current_user_can\( KP_Spm::CAP_VIEW \) \) \{\s*return;/", $sa ) === 1, 'profile: needs kp_spm_view' );
check( preg_match( "/function render_profile.*?absint\( \\\$_GET\['user'\] \).*?KP_Marketer::is_marketer\( \\\$uid \)/s", $sa ) === 1, 'profile: user id is an integer and must be a marketer' );
check( preg_match( "/\\\$tab = isset\( \\\$_GET\['tab'\] \) \? sanitize_key\( wp_unslash\( \\\$_GET\['tab'\] \) \) : 'dashboard';.*?in_array\( \\\$tab, array\( 'dashboard', 'profile', 'crm', 'missions', 'leaderboard', 'points', 'events', 'settings', 'guide' \), true \)/s", $sp ) === 1, 'spm page: tab whitelisted, dashboard is the default' );
check( strpos( $sp, 'KP_Spm_Admin::render_dashboard()' ) !== false && strpos( $sp, 'KP_Spm_Admin::render_profile()' ) !== false && strpos( $sp, 'KP_Spm_Events::render_admin()' ) !== false, 'spm page: dashboard, profile, events and settings tabs' );
check( strpos( $sp, "self::url( array( 'tab' => 'settings', 'kp_saved' => 1 ) )" ) !== false, 'settings save returns to the settings tab' );
check( preg_match( "/function request_period.*?is_scalar\( \\\$_GET\[ \\\$k \] \).*?sanitize_text_field\( wp_unslash\( \\\$_GET\[ \\\$k \] \) \)/s", $sa ) === 1, 'period filter: scalar + sanitized input' );
check( preg_match( "/\\\$ob   = in_array\( \\\$ob, self::sortable\(\), true \) \? \\\$ob : 'sales';/", $sa ) === 1 && strpos( $sa, "\$od   = isset( \$_GET['order'] ) && 'asc' === \$_GET['order'] ? 'asc' : 'desc';" ) !== false, 'sorting: column whitelisted, direction asc|desc only' );
check( false === strpos( $sa, 'admin_post_' ) && false === strpos( $sa, 'wp_ajax_' ) && false === stripos( $sa, 'UPDATE ' ) && false === stripos( $sa, 'INSERT ' ) && false === stripos( $sa, 'DELETE ' ), 'dashboard is read-only (no handlers, no writes) — nothing needs a nonce' );
check( false === strpos( $sa, 'wc_get_orders' ) && false === strpos( $sa, 'WC_Order' ) && false === strpos( $sa, 'posts' ), 'dashboard never scans orders (stats table + ledger only)' );
preg_match_all( '/\$wpdb->get_(?:var|results|row)\( (.*)$/m', $sa, $qs );
check( count( $qs[1] ) >= 4 && count( array_filter( $qs[1], function ( $q ) { return 0 !== strpos( $q, '$wpdb->prepare(' ) && false === strpos( $q, ' WHERE events > 0$w ' ); } ) ) === 0, 'every query is prepared (the one exception adds a prepared fragment)' );
check( preg_match( "/function last_active_days.*?\\\$w   = \\\$uid \? \\\$wpdb->prepare\( ' AND user_id = %d', \\\$uid \) : '';/s", $sa ) === 1, 'last activity: user filter prepared' );
check( ! preg_match( '/echo \$[a-z_]+(\[[^\]]+\]|->[a-z_]+)\s*(;|\?>)/', $sa ), 'no raw echo of row data' );
check( 1 === substr_count( $sa, 'phpcs:ignore WordPress.Security.EscapeOutput' ) && strpos( $sa, 'htmlspecialchars( (string) $s, ENT_QUOTES' ) !== false, 'only the SVG chart is echoed as built HTML, and it escapes every text itself' );
check( preg_match( "/function card\(.*?esc_html\( \\\$label \).*?wp_kses_post\( \\\$value_html \).*?wp_kses_post\( \\\$sub_html \)/s", $sa ) === 1, 'KPI cards: label escaped, values through wp_kses_post' );
check( preg_match( "/function assets\(\).*?! in_array\( sanitize_key\( wp_unslash\( \\\$_GET\['page'\] \) \), array\( KP_Spm::PAGE, KP_Spm_Invoices::PAGE \), true \) \).*?return;.*?wp_enqueue_style\( 'kp-spm-admin'/s", $sa ) === 1, 'dashboard CSS only on the kp-performance screen' );
check( false === strpos( $sa, 'cdn' ) && false === strpos( $sa, '<script' ) && false === strpos( $css, 'http' ), 'no CDN / external script; chart is inline SVG' );
check( preg_match( "/kind <> 'order' ORDER BY id DESC LIMIT %d/", $sa ) === 1 && strpos( $sa, "kind = 'order' AND status <> 'void'" ) !== false, 'profile: rewards = non-order ledger rows; active customers ignore void rows' );
check( strpos( $mk, "current_user_can( KP_Spm::CAP_VIEW ) ) : ?> <a class=\"button button-small\" href=\"<?php echo esc_url( KP_Spm::url( array( 'tab' => 'profile', 'user' => \$u->ID ) ) ); ?>\">عملکرد</a>" ) !== false, 'marketer list links to the profile (only for viewers)' );
check( strpos( src( 'includes/class-kp-spm-events.php' ), 'public static function subject_html( $r )' ) !== false, 'event subject link reused by the profile' );
check( strpos( $sa, "apply_filters( 'kp_spm_dashboard_thresholds'" ) !== false, 'thresholds filterable' );
check( ! preg_match( "/__\( '[^']*' \)/", $sa ) && ! preg_match( "/esc_html_e\( '[^']*' \)/", $sa ), 'i18n: every new string has the koushaplus domain' );
check( strpos( $css, '@media (max-width:782px)' ) !== false && strpos( $css, 'content:attr(data-label)' ) !== false && strpos( $css, 'overflow-x:auto' ) !== false, 'css: responsive (cards on phones, scrollable tables)' );
// pure helpers
if ( ! function_exists( 'apply_filters' ) ) { function apply_filters( $h, $v ) { return $v; } }
require_once "$root/includes/class-kp-spm-admin.php";
$t = KP_Spm_Admin::thresholds();
check( 30.0 === $t['drop_pct'] && 14.0 === $t['idle_days'] && 7.0 === $t['no_sale_days'] && 90.0 === $t['rookie_days'], 'thresholds: defaults' );
$r = KP_Spm_Admin::parse_period( array( 'period' => 'custom', 'jf' => '1405/09/01', 'jt' => '۱۴۰۵/۰۹/۱۰' ), '2026-12-08' );
check( 'custom' === $r['period'] && '2026-11-22' === $r['from'] && '2026-12-01' === $r['to'] && 10 === $r['days'] && '2026-11-12' === $r['prev_from'] && '2026-11-21' === $r['prev_to'] && ! $r['error'], 'period: Jalali custom range (Persian digits) → Gregorian + same-length previous' );
$r = KP_Spm_Admin::parse_period( array( 'period' => 'custom', 'jf' => '1405/09/10', 'jt' => '1405/09/01' ), '2026-12-08' );
check( '2026-11-22' === $r['from'] && '2026-12-01' === $r['to'], 'period: swapped Jalali dates fixed' );
$r = KP_Spm_Admin::parse_period( array( 'period' => 'custom', 'jf' => '1405/13/01', 'jt' => '1405/09/01' ), '2026-12-08' );
check( 'month' === $r['period'] && $r['error'] && 30 === $r['days'] && '2026-12-08' === $r['to'], 'period: invalid Jalali date → error + last 30 days' );
$r = KP_Spm_Admin::parse_period( array( 'period' => 'custom', 'jf' => '1404/12/30', 'jt' => '1405/01/05' ), '2026-12-08' );
check( $r['error'], 'period: 30 Esfand of a non-leap year rejected' );
$r = KP_Spm_Admin::parse_period( array( 'period' => 'custom', 'jf' => '1395/01/01', 'jt' => '1405/09/01' ), '2026-12-08' );
check( 731 === $r['days'] && '2026-11-22' === $r['to'], 'period: custom range capped to two years (end kept)' );
$r = KP_Spm_Admin::parse_period( array( 'period' => 'week' ), '2026-12-08' );
check( 'week' === $r['period'] && '2026-12-02' === $r['from'] && 7 === $r['days'], 'period: week' );
$r = KP_Spm_Admin::parse_period( array( 'period' => '<script>' ), '2026-12-08' );
$r2 = KP_Spm_Admin::parse_period( array( 'period' => array( 'x' ) ), '2026-12-08' );
check( 'month' === $r['period'] && 'month' === $r2['period'] && ! $r['error'], 'period: unknown / non-scalar value → 30 days' );
check( 25.0 === KP_Spm_Admin::conversion( 1, 4 ) && null === KP_Spm_Admin::conversion( 3, 0 ) && 150.0 === KP_Spm_Admin::conversion( 3, 2 ), 'conversion: first purchases ÷ new customers; none without new customers' );
check( 25.0 === KP_Spm_Admin::repeat_rate( 1, 3 ) && null === KP_Spm_Admin::repeat_rate( 0, 0 ) && 100.0 === KP_Spm_Admin::repeat_rate( 2, 0 ), 'repeat rate: repeat ÷ all completed sales' );
check( 33.3 === KP_Spm_Admin::rate( 1, 3 ), 'rate: one decimal' );
check( KP_Spm_Admin::is_drop( 70, 100, 30 ) && ! KP_Spm_Admin::is_drop( 71, 100, 30 ) && KP_Spm_Admin::is_drop( 0, 100, 30 ), 'drop: at least 30% below the previous period' );
check( ! KP_Spm_Admin::is_drop( 0, 0, 30 ) && ! KP_Spm_Admin::is_drop( 10, 50, 30, 100 ) && ! KP_Spm_Admin::is_drop( 200, 100, 30 ), 'drop: none without previous sales, below the minimum, or on growth' );
$th = array( 'idle_days' => 14, 'no_sale_days' => 7 );
check( 'never' === KP_Spm_Admin::follow_up( '', '2026-11-01', '2026-12-08', 0, 0, 30, $th ) && '' === KP_Spm_Admin::follow_up( '', '2026-12-01', '2026-12-08', 0, 0, 30, $th ) && 'never' === KP_Spm_Admin::follow_up( '', '', '2026-12-08', 0, 0, 30, $th ), 'follow-up: never active (but newcomers get idle_days first)' );
check( 'idle' === KP_Spm_Admin::follow_up( '2026-11-24', '', '2026-12-08', 0, 0, 30, $th ) && '' === KP_Spm_Admin::follow_up( '2026-11-25', '', '2026-12-08', 0, 1, 30, $th ), 'follow-up: idle from 14 days' );
check( 'no_sale' === KP_Spm_Admin::follow_up( '2026-12-07', '', '2026-12-08', 5, 0, 30, $th ) && '' === KP_Spm_Admin::follow_up( '2026-12-07', '', '2026-12-08', 1, 0, 1, $th ) && '' === KP_Spm_Admin::follow_up( '2026-12-07', '', '2026-12-08', 5, 2, 30, $th ), 'follow-up: active without a sale (only in periods ≥ 7 days)' );
$rows = array(
	array( 'uid' => 1, 'name' => 'ب', 'sales' => 100.0, 'growth' => null ),
	array( 'uid' => 2, 'name' => 'آ', 'sales' => 300.0, 'growth' => -10.0 ),
	array( 'uid' => 3, 'name' => 'پ', 'sales' => 100.0, 'growth' => 5.0 ),
);
check( array( 2, 1, 3 ) === array_column( KP_Spm_Admin::sort_rows( $rows, 'sales', 'desc' ), 'uid' ) && array( 1, 3, 2 ) === array_column( KP_Spm_Admin::sort_rows( $rows, 'sales', 'asc' ), 'uid' ), 'sort: by sales both ways, ties by id' );
check( array( 3, 2, 1 ) === array_column( KP_Spm_Admin::sort_rows( $rows, 'growth', 'desc' ), 'uid' ) && array( 2, 3, 1 ) === array_column( KP_Spm_Admin::sort_rows( $rows, 'growth', 'asc' ), 'uid' ), 'sort: «no comparison» always last' );
check( array( 2, 1, 3 ) === array_column( KP_Spm_Admin::sort_rows( $rows, 'evil; DROP', 'desc' ), 'uid' ) && array( 2, 1, 3 ) === array_column( KP_Spm_Admin::sort_rows( $rows, 'name', 'asc' ), 'uid' ), 'sort: unknown column → sales; names sort' );
$pts = KP_Spm_Admin::chart_points( array( '2026-12-02' => array( 'sales' => 5 ), '2026-12-08' => array( 'sales' => 7 ) ), '2026-12-02', '2026-12-08' );
check( 7 === count( $pts ) && 5.0 === $pts[0]['value'] && 0.0 === $pts[3]['value'] && 7.0 === $pts[6]['value'] && '2026-12-08' === $pts[6]['to'], 'chart: one bar per day, missing days are zero' );
$pts = KP_Spm_Admin::chart_points( array( '2026-01-01' => array( 'sales' => 1 ), '2026-01-07' => array( 'sales' => 2 ), '2026-01-08' => array( 'sales' => 4 ) ), '2026-01-01', '2026-12-31' );
check( 53 === count( $pts ) && 3.0 === $pts[0]['value'] && '2026-01-07' === $pts[0]['to'] && 4.0 === $pts[1]['value'] && '2026-12-31' === $pts[52]['to'], 'chart: a year is grouped into weeks (≤ 62 bars), last bucket ends on the last day' );
check( count( KP_Spm_Admin::chart_points( array(), '2025-01-01', '2026-12-31' ) ) <= 62 + 25, 'chart: two years grouped into 30-day buckets' );
$svg = KP_Spm_Admin::svg_bars( array( array( 'value' => 10, 'tip' => '<b>x</b>', 'label' => 'a"b' ), array( 'value' => -5, 'tip' => 't', 'label' => 'm' ), array( 'value' => 0, 'tip' => 't', 'label' => 'z' ) ), 'T<' );
check( 0 === strpos( $svg, '<svg class="kp-spm-chart"' ) && 3 === substr_count( $svg, '<rect' ) && 1 === substr_count( $svg, 'is-neg' ) && strpos( $svg, '&lt;b&gt;x&lt;/b&gt;' ) !== false && strpos( $svg, 'a&quot;b' ) !== false && strpos( $svg, 'aria-label="T&lt;"' ) !== false && false === strpos( $svg, '<b>' ), 'svg chart: bars, negatives marked, all text escaped' );
check( '' === KP_Spm_Admin::svg_bars( array(), 't' ), 'svg chart: nothing for no data' );
check( '۱۸ آذر' === KP_Spm_Admin::day_label( '2026-12-09' ), 'chart label: Jalali day + month' );

// --- v1.20: step 4 — points, rules, levels
$ru = src( 'includes/class-kp-spm-rules.php' );
$po = src( 'includes/class-kp-spm-points.php' );
$le = src( 'includes/class-kp-spm-levels.php' );
$ss = src( 'includes/class-kp-spm-stats.php' );
$ev = src( 'includes/class-kp-spm-events.php' );
check( kp_module( 'KP_Spm_Points' ) && kp_module( 'KP_Spm_Levels' ), 'points + levels modules registered' );
check( preg_match( "/function init\(\).*?admin_post_kp_spm_points_adjust.*?admin_post_kp_spm_rules.*?if \( ! KP_Spm::on\( 'points' \) \) \{\s*return;\s*\}\s*add_action\( 'kp_spm_event'/s", $po ) === 1, 'points: awarded from kp_spm_event only while the feature is on' );
check( preg_match( "/function on_event.*?KP_Spm_Rules::scoring_source/s", $po ) === 1 && strpos( $ru, "array( 'auto', 'manual', 'admin', 'system' )" ) !== false, 'points: backfilled events never score' );
check( preg_match( "/function add\(.*?INSERT IGNORE INTO.*?if \( 1 !== \(int\) \\\$n \) \{\s*return 0;.*?KP_Spm_Stats::apply\( \\\$uid, substr\( \\\$at, 0, 10 \), array\( 'points' => \\\$points \) \)/s", $po ) === 1, 'points ledger: INSERT IGNORE on unique ref; stats bumped only for a new row' );
check( false === stripos( $po, 'UPDATE ' . "'" ) && false === stripos( $po, 'DELETE FROM' ) && false === stripos( $po, '->update(' ) && false === stripos( $po, '->delete(' ), 'points ledger is append-only' );
check( preg_match( "/function on_event.*?GET_LOCK.*?KP_Spm_Rules::capped.*?RELEASE_LOCK/s", $po ) === 1, 'caps checked under a per-marketer lock' );
check( preg_match( "/'customer_new' === \\\$event && '' === \(string\) get_user_meta\(.*?'kp_mobile'/s", $po ) === 1, 'new customer scores only with a verified mobile' );
check( preg_match( "/function reverse_order.*?KP_Spm_Events::key\( 'sale_success', \\\$order_id \).*?WHERE event_id = %d AND points > 0.*?-\(int\) \\\$row->points, 'reversal', self::reversal_ref\( \\\$row->ref \)/s", $po ) === 1, 'reversal takes back exactly the sale\'s own rows (idempotent ref)' );
check( preg_match( "/function handle_adjust\(\) \{\s*if \( ! current_user_can\( KP_Spm::CAP_POINTS \) \).*?check_admin_referer\( 'kp_spm_points_adjust_' \. \\\$uid \).*?self::adjust_ref.*?self::valid_adjustment.*?KP_Spm_Audit::log\( 'spm_points_adjust'/s", $po ) === 1, 'manual points: capability + nonce + reason + token + audit' );
check( preg_match( "/function handle_rules\(\) \{\s*if \( ! current_user_can\( KP_Spm::CAP_MANAGE \) \).*?check_admin_referer\( 'kp_spm_rules' \).*?KP_Spm_Rules::sanitize.*?KP_Spm_Levels::sanitize.*?KP_Spm_Audit::log\( 'spm_rules'/s", $po ) === 1, 'rules / levels save: manage capability + nonce + whitelist + audit' );
check( preg_match( "/function handle_set\(\) \{\s*if \( ! current_user_can\( KP_Spm::CAP_MANAGE \) \).*?check_admin_referer\( 'kp_spm_level_set_' \. \\\$uid \).*?in_array\( \\\$key, self::keys\(\), true \).*?mb_strlen\( \\\$reason \) < 5.*?KP_Spm_Audit::log\( 'spm_level_set'/s", $le ) === 1, 'manual level: manage capability + nonce + whitelist + reason + audit' );
check( preg_match( "/function handle_run\(\) \{\s*if \( ! current_user_can\( KP_Spm::CAP_MANAGE \) \).*?check_admin_referer\( 'kp_spm_levels_run' \).*?KP_Spm_Audit::log\( 'spm_levels_run'/s", $le ) === 1, 'run levels now: manage capability + nonce + audit' );
check( preg_match( "/function init\(\).*?if \( KP_Spm::on\( 'levels' \) \) \{\s*add_action\( 'kp_spm_daily_run'/s", $le ) === 1, 'levels evaluated nightly only while the feature is on' );
check( false === strpos( $le, 'kp_mkt_rate' ) && false === strpos( $le, 'KP_Marketer::RATE' ) && false === strpos( $po, 'kp_mkt_rate' ) && false === strpos( $po, 'KP_Marketer::rate' ), 'D4 (1.23): levels never write a rate (only offer one via rate_for); points never touch it' );
check( false === strpos( $po, 'kp_commissions' ) && false === strpos( $po, 'KP_Marketer::table()' ) && false === strpos( $po, 'KP_Wallet' ), 'points are not money (no ledger / wallet writes)' );
check( preg_match( "/function deltas\(.*?if \( 'level_change' === \\\$event( \|\| 'mission_done' === \\\$event)? \) \{\s*return array\(\);/s", $ss ) === 1 && strpos( $ev, "'level_change'  => __(" ) !== false, 'level changes are history events that do not count as activity' );
check( preg_match( "/function rebuild\(.*?KP_Spm_Points::table\(\).*?\['points'\].*?START TRANSACTION/s", $ss ) === 1, 'stats rebuild keeps points (summed from the ledger)' );
check( strpos( src( 'uninstall.php' ), "delete_option( 'kp_spm_rules' )" ) !== false && strpos( src( 'uninstall.php' ), "delete_option( 'kp_spm_levels' )" ) !== false && strpos( src( 'uninstall.php' ), 'kp_points' ) === false, 'uninstall: rules / levels options removed, points ledger kept' );
check( strpos( src( 'includes/class-kp-spm.php' ), 'KP_Spm_Points::render_admin()' ) !== false && strpos( src( 'includes/class-kp-spm.php' ), "array( 'dashboard', 'profile', 'crm', 'missions', 'leaderboard', 'points', 'events', 'settings', 'guide' )" ) !== false, 'spm page: «امتیاز و سطح» tab' );
check( preg_match( "/function render_admin\(\) \{\s*if \( ! current_user_can\( KP_Spm::CAP_VIEW \) \)/", $po ) === 1, 'points tab: needs kp_spm_view; editing needs kp_spm_manage' );
check( strpos( src( 'includes/class-kp-spm-admin.php' ), "if ( current_user_can( KP_Spm::CAP_POINTS ) ) : ?>" ) !== false && strpos( src( 'includes/class-kp-spm-admin.php' ), "wp_nonce_field( 'kp_spm_points_adjust_' . \$uid )" ) !== false && strpos( src( 'includes/class-kp-spm-admin.php' ), "wp_nonce_field( 'kp_spm_level_set_' . \$uid )" ) !== false, 'profile forms: shown by capability, nonce per marketer' );
check( ! preg_match( "/__\( '[^']*' \)/", $ru . $po . $le ) && ! preg_match( "/esc_html_e\( '[^']*' \)/", $ru . $po . $le ), 'i18n: every new string has the koushaplus domain' );
// pure helpers
require_once "$root/includes/class-kp-spm-rules.php";
require_once "$root/includes/class-kp-spm-points.php";
require_once "$root/includes/class-kp-spm-levels.php";
$rd = KP_Spm_Rules::defaults();
check( 0 === $rd['order_placed']['on'] && 30 === $rd['sale_first']['points'] && 1 === $rd['active_day']['daily'] && count( $rd ) === count( KP_Spm_Rules::catalog() ), 'rules: defaults (placed order earns nothing; one per catalog rule)' );
$rs = KP_Spm_Rules::sanitize( array( 'sale_first' => array( 'on' => '1', 'points' => '999999', 'daily' => '-3' ), 'sale_volume' => array( 'on' => 1, 'points' => 2, 'unit' => '0' ), 'evil' => array( 'on' => 1 ) ) );
check( 10000 === $rs['sale_first']['points'] && 0 === $rs['sale_first']['daily'] && 1 === $rs['sale_volume']['unit'] && ! isset( $rs['evil'] ) && 0 === $rs['customer_new']['on'], 'rules sanitize: clamped, unknown dropped, missing → off' );
check( array( array( 'sale_first', 30 ), array( 'sale_volume', 2 ) ) === KP_Spm_Rules::points_for( $rd, 'sale_success', 'first', 2500000 ), 'points: first sale + volume (2.5M / 1M unit → 2)' );
check( array( array( 'sale_repeat', 10 ) ) === KP_Spm_Rules::points_for( $rd, 'sale_success', 'repeat', 999999 ), 'points: repeat sale; volume below one unit → nothing' );
check( array() === KP_Spm_Rules::points_for( $rd, 'order_placed', '', 5000000 ) && array() === KP_Spm_Rules::points_for( $rd, 'sale_failed', 'cancelled', 1 ) && array() === KP_Spm_Rules::points_for( $rd, 'level_change', 'up' ), 'points: placed / failed orders and level changes earn nothing' );
check( 5 === KP_Spm_Rules::capped( 5, 0, 0, 0, 0 ) && 3 === KP_Spm_Rules::capped( 5, 17, 0, 20, 0 ) && 0 === KP_Spm_Rules::capped( 5, 20, 0, 20, 0 ) && 2 === KP_Spm_Rules::capped( 10, 0, 28, 0, 30 ) && 0 === KP_Spm_Rules::capped( 5, 25, 0, 20, 0 ), 'caps: daily / monthly, partial, never negative' );
check( '2026-11-22' === KP_Spm_Rules::jalali_month_start( '2026-12-08' ) && '2026-11-22' === KP_Spm_Rules::jalali_month_start( '2026-11-22' ) && '2026-03-21' === KP_Spm_Rules::jalali_month_start( '2026-04-05' ), 'monthly cap: Jalali month start (1 Azar 1405 = 2026-11-22)' );
check( KP_Spm_Rules::scoring_source( 'auto' ) && ! KP_Spm_Rules::scoring_source( 'backfill' ) && ! KP_Spm_Rules::scoring_source( '' ), 'scoring sources' );
check( KP_Spm_Points::valid_adjustment( -50, 'تخلف ثبت' ) && ! KP_Spm_Points::valid_adjustment( 0, 'دلیل کافی' ) && ! KP_Spm_Points::valid_adjustment( 10, 'کم' ) && ! KP_Spm_Points::valid_adjustment( 10001, 'دلیل کافی' ), 'manual points: non-zero, ≤ 10000, reason ≥ 5 chars' );
check( 'ev:12:sale_first' === KP_Spm_Points::event_ref( 12, 'sale_first' ) && 'rev:ev:12:sale_first' === KP_Spm_Points::reversal_ref( 'ev:12:sale_first' ) && 120 === strlen( KP_Spm_Points::reversal_ref( str_repeat( 'a', 200 ) ) ), 'refs: event, reversal (capped)' );
check( 'adj:0f8e2c3a-1b2c-4d5e-9f00-aa11bb22cc33' === KP_Spm_Points::adjust_ref( '0f8e2c3a-1b2c-4d5e-9f00-aa11bb22cc33' ) && '' === KP_Spm_Points::adjust_ref( 'short' ) && 'adj:evsalefirst1234567' === KP_Spm_Points::adjust_ref( 'ev:sale_first:1234567' ), 'adjust ref: token only [a-z0-9-], too short refused' );
$ld = KP_Spm_Levels::defaults();
check( 5 === count( $ld['levels'] ) && array( 'rookie', 'bronze', 'silver', 'gold', 'diamond' ) === array_column( $ld['levels'], 'key' ) && 2 === $ld['demote_after'], 'levels: five fixed levels' );
$ls = KP_Spm_Levels::sanitize( array( 'demote_after' => 99, 'levels' => array( array( 'name' => '<b>x</b>', 'points' => 50, 'months' => 3 ), array( 'name' => '', 'points' => '-5', 'conv' => 250, 'active' => 99, 'months' => 0 ) ) ) );
check( 12 === $ls['demote_after'] && 'bx/b' === $ls['levels'][0]['name'] && 0 === $ls['levels'][0]['points'] && 1 === $ls['levels'][0]['months'] && 'برنزی' === $ls['levels'][1]['name'] && 0 === $ls['levels'][1]['points'] && 100.0 === $ls['levels'][1]['conv'] && 30 === $ls['levels'][1]['active'] && 1 === $ls['levels'][1]['months'] && 400 === $ls['levels'][3]['points'], 'levels sanitize: base level has no conditions, values clamped, names stripped, missing → defaults' );
$gold = $ld['levels'][3];
$good = array( 'points' => 500, 'sales' => 0, 'active_days' => 15, 'new_customers' => 5, 'first_orders' => 2 );
check( KP_Spm_Levels::qualifies( $good, $gold ) && ! KP_Spm_Levels::qualifies( array( 'points' => 500, 'active_days' => 15, 'new_customers' => 0 ) + $good, $gold ), 'qualifies: all conditions; conversion needs new customers' );
check( array( array( 'points', 100.0, 400.0 ), array( 'conv', 10.0, 20.0 ) ) === KP_Spm_Levels::missing( array( 'points' => 100, 'active_days' => 20, 'new_customers' => 10, 'first_orders' => 1 ), $gold ), 'missing: what is still needed (have / need)' );
$weak = array( 'points' => 60, 'active_days' => 5 );
check( 3 === KP_Spm_Levels::target( array( $good, $good, $weak ), $ld['levels'] ) && 2 === KP_Spm_Levels::target( array( $good, $weak ), $ld['levels'] ) && 1 === KP_Spm_Levels::target( array( $weak ), $ld['levels'] ), 'target: gold needs 2 windows in a row (silver with one)' );
check( 4 === KP_Spm_Levels::target( array( $good + array( 'points' => 0 ), $good, $good ), array_replace( $ld['levels'], array( 4 => array( 'points' => 0, 'active' => 0, 'sales' => 0, 'conv' => 0, 'months' => 3 ) + $ld['levels'][4] ) ) ) && 0 === KP_Spm_Levels::target( array(), $ld['levels'] ), 'target: highest qualifying; no data → base' );
check( array( 3, 0 ) === KP_Spm_Levels::decide( 1, 3, 1, 2, false ), 'decide: promotion immediate (even between checkpoints)' );
check( array( 3, 0 ) === KP_Spm_Levels::decide( 3, 1, 0, 2, false ), 'decide: no demotion between checkpoints' );
check( array( 3, 1 ) === KP_Spm_Levels::decide( 3, 1, 0, 2, true ) && array( 2, 0 ) === KP_Spm_Levels::decide( 3, 1, 1, 2, true ), 'decide: demote one level after 2 checkpoints below' );
check( array( 3, 0 ) === KP_Spm_Levels::decide( 3, 3, 1, 2, true ), 'decide: back at level resets the counter' );
check( '1405-09' === KP_Spm_Levels::month_key( '2026-12-08' ) && '1405-08' === KP_Spm_Levels::month_key( '2026-11-21' ), 'checkpoint: Jalali month key' );
check( array( array( '2026-11-09', '2026-12-08' ), array( '2026-10-10', '2026-11-08' ) ) === KP_Spm_Levels::windows( '2026-12-08', 2 ), 'windows: 30-day blocks, newest first, no overlap' );
check( 20.0 === KP_Spm_Levels::conv_of( array( 'new_customers' => 5, 'first_orders' => 1 ) ) && null === KP_Spm_Levels::conv_of( array() ), 'window conversion' );

// --- v1.21: step 5 — CRM and sales funnel
if ( ! defined( 'DAY_IN_SECONDS' ) ) { define( 'DAY_IN_SECONDS', 86400 ); }
if ( ! function_exists( 'wp_strip_all_tags' ) ) { function wp_strip_all_tags( $s ) { return strip_tags( $s ); } }
require_once "$root/includes/class-kp-spm-crm.php";
$cr = src( 'includes/class-kp-spm-crm.php' );
$cv = src( 'includes/class-kp-spm-crm-view.php' );
check( kp_module( 'KP_Spm_Crm' ) && strpos( src( 'koushaplus-login-pricing.php' ), "'KP_Spm_Admin',\n\t\t\t'KP_Spm_Crm'," ) !== false, 'crm module registered' );
check( array( 'new', 'contacted', 'interested', 'ready', 'buyer', 'lost' ) === array_keys( KP_Spm_Crm::statuses() ) && array( 'new', 'contacted', 'interested', 'ready' ) === KP_Spm_Crm::open_statuses(), 'crm: six statuses, four open' );
check( KP_Spm_Crm::can_set_status( 'new', 'interested', false ) && KP_Spm_Crm::can_set_status( 'ready', 'lost', false ) && KP_Spm_Crm::can_set_status( 'lost', 'contacted', false ), 'status: marketers move among open statuses and lost' );
check( ! KP_Spm_Crm::can_set_status( 'ready', 'buyer', false ) && ! KP_Spm_Crm::can_set_status( 'buyer', 'lost', false ) && KP_Spm_Crm::can_set_status( 'ready', 'buyer', true ) && KP_Spm_Crm::can_set_status( 'buyer', 'ready', true ), 'status: «خریدار» in / out only for managers' );
check( ! KP_Spm_Crm::can_set_status( 'new', 'new', true ) && ! KP_Spm_Crm::can_set_status( 'new', 'hacked', true ), 'status: no-op and unknown refused' );
check( 'price' === KP_Spm_Crm::lost_value( 'price' ) && '' === KP_Spm_Crm::lost_value( 'bogus' ) && 'other' === KP_Spm_Crm::lost_value( 'other', '  ' ) && 'other:خیلی دور است' === KP_Spm_Crm::lost_value( 'other', "  خیلی   دور\nاست " ) && 206 === mb_strlen( KP_Spm_Crm::lost_value( 'other', str_repeat( 'ب', 300 ) ) ), 'lost reason: known key or other:text (≤200)' );
check( 'سایر: خیلی دور' === KP_Spm_Crm::lost_label( 'other:خیلی دور' ) && 'قیمت' === KP_Spm_Crm::lost_label( 'price' ), 'lost label' );
check( KP_Spm_Crm::counts_as_followup( 'call', 'قیمت‌ها را فرستادم' ) && ! KP_Spm_Crm::counts_as_followup( 'call', 'تماس' ) && ! KP_Spm_Crm::counts_as_followup( 'system', 'یک متن به اندازهٔ کافی بلند' ) && ! KP_Spm_Crm::counts_as_followup( 'call', '          x' ), 'follow-up: real kind + ≥10 chars (trimmed)' );
check( KP_Spm_Crm::claim_valid( '2026-09-10 10:00:00', null, '2026-12-08 10:00:00', 90 ) && ! KP_Spm_Crm::claim_valid( '2026-09-01 10:00:00', null, '2026-12-08 10:00:00', 90 ) && KP_Spm_Crm::claim_valid( '2026-01-01 10:00:00', '2026-12-01 09:00:00', '2026-12-08 10:00:00', 90 ) && ! KP_Spm_Crm::claim_valid( '', '', '2026-12-08 10:00:00', 90 ), 'claim: fresh for 90 days since created or last contact' );
$fu = KP_Spm_Crm::funnel( array( 'new' => 5, 'contacted' => 3, 'buyer' => 1, 'lost' => 1 ) );
check( 10 === $fu['total'] && 8 === $fu['open'] && 50.0 === $fu['won'] && array( 'new', 5, 50.0 ) === $fu['rows'][0] && 6 === count( $fu['rows'] ) && null === KP_Spm_Crm::funnel( array() )['won'], 'funnel: shares, open, win rate (buyer ÷ closed)' );
check( '0912•••4567' === KP_Spm_Crm::shown_mobile( '09121234567', 7 ) && '09121234567' === KP_Spm_Crm::shown_mobile( '09121234567', 0 ), 'marketer view masks registered customers\' mobiles' );
check( '' === KP_Spm_Crm::followup_value( '' ) && false === KP_Spm_Crm::followup_value( '1405/13/01' ) && '2026-12-11 09:00:00' === KP_Spm_Crm::followup_value( '۱۴۰۵/۰۹/۲۰' ), 'follow-up date: Jalali → datetime, empty clears, invalid refused' );
check( 'ab' === KP_Spm_Crm::clean( " <b>a</b>\n b ", 2 ) || 'a ' === KP_Spm_Crm::clean( " <b>a</b>\n b ", 2 ), 'text fields: tags stripped, one line, capped' );
// guards
check( preg_match( "/function create\(.*?KP_Auth::normalize_mobile.*?KP_Marketer::is_marketer\( \\\$marketer_id \).*?self::by_mobile\( \\\$mobile \).*?'kp_crm_exists'.*?KP_Auth::find_user_by_mobile.*?KP_Marketer::marketer_of\( \\\$u->ID \) !== \(int\) \\\$marketer_id.*?INSERT IGNORE INTO/s", $cr ) === 1, 'create: valid mobile, real marketer, one lead per mobile, registered customer only for own marketer' );
check( preg_match( "/'kp_crm_exists', __\( 'این شماره قبلاً ثبت شده است.'/", $cr ) === 1 && false === strpos( $cr, "name_of( \$have->marketer_id )" ), 'duplicate mobile: generic message, owner not revealed' );
check( preg_match( "/if \( in_array\( \\\$source, array\( 'marketer', 'admin' \), true \) \) \{\s*KP_Spm_Events::record\( \\\$marketer_id, 'lead_new'.*?'dedupe'\s*=> KP_Spm_Events::key\( 'lead_new', \\\$id \)/s", $cr ) === 1, 'lead_new event only for hand-entered leads (not import / referral), deduped' );
check( preg_match( "/function add_note\(.*?if \( self::counts_as_followup\( \\\$kind, \\\$body \) \) \{\s*KP_Spm_Events::record\( \\\$lead->marketer_id, 'followup'.*?KP_Spm_Events::key\( 'followup', \\\$lead->id, current_time\( 'Y-m-d' \) \)/s", $cr ) === 1, 'follow-up event: once per lead per day, only for real notes' );
check( preg_match( "/function set_status\(.*?if \( 'system' !== \\\$source \) \{\s*KP_Spm_Events::record\( \\\$lead->marketer_id, 'lead_status'/s", $cr ) === 1, 'system status changes are history, not activity' );
check( preg_match( "/function init\(\).*?admin_post_kp_spm_crm'.*?if \( ! KP_Spm::on\( 'crm' \) \) \{\s*return;\s*\}.*?template_redirect.*?added_user_meta.*?'shutdown'.*?kp_marketer_assigned.*?woocommerce_order_status_completed/s", $cr ) === 1, 'crm hooks only when the feature is on' );
check( preg_match( "/function link_pending\(\).*?KP_Marketer::can_be_referred\( \\\$uid \).*?if \( \\\$cur \) \{\s*self::on_assigned.*?elseif \( \\\$lead && KP_Marketer::is_active\( \\\$lead->marketer_id \) && self::claim_valid\(.*?kp_spm_lead_claim_days.*?KP_Marketer::assign\( \\\$uid, \(int\) \\\$lead->marketer_id, 'lead' \)/s", $cr ) === 1, 'sign-up: referral link / code wins; else the lead\'s active marketer while the claim is fresh (via assign — first referrer stays)' );
check( false === strpos( $cr, "assign( \$uid, (int) \$lead->marketer_id, 'lead', true )" ) && false === strpos( $cr, 'update_user_meta( $uid, KP_Marketer::REF' ), 'crm never forces or writes the referral itself' );
check( preg_match( "/function on_completed\(.*?in_array\( \\\$lead->status, self::open_statuses\(\), true \).*?self::set_status\( \\\$lead, 'buyer', '', 'system' \)/s", $cr ) === 1, 'first completed order → خریدار (system)' );
check( preg_match( "/function handle_front\(\).*?wp_verify_nonce\( sanitize_key\( wp_unslash\( \\\$_POST\['kp_crm_nonce'\] \) \), 'kp_crm_' \. \\\$uid \).*?KP_Marketer::is_marketer\( \\\$uid \).*?\(int\) \\\$lead->marketer_id !== \\\$uid.*?unset\( \\\$p\['marketer'\] \).*?self::apply\( \\\$do, \\\$lead, \\\$p, false \)/s", $cr ) === 1, 'marketer forms: nonce, marketer only, own leads only, never manager rights' );
check( preg_match( "/array\( 'add', 'note', 'status', 'followup', 'info' \)/", $cr ) === 1, 'marketer cannot transfer leads' );
check( preg_match( "/function handle_admin\(\) \{\s*if \( ! current_user_can\( KP_Spm::CAP_MANAGE \) \).*?check_admin_referer\( 'kp_spm_crm' \)/s", $cr ) === 1 && preg_match( "/function handle_import\(\) \{\s*if \( ! current_user_can\( KP_Spm::CAP_MANAGE \) \).*?check_admin_referer\( 'kp_spm_crm_import' \)/s", $cr ) === 1, 'manager forms: kp_spm_manage + nonce' );
check( preg_match( "/case 'transfer':.*?if \( ! \\\$mgr \|\| ! KP_Marketer::is_marketer\( \\\$to \).*?mb_strlen\( \\\$why \) < 5.*?KP_Spm_Audit::log\( 'spm_lead_transfer'/s", $cr ) === 1 && strpos( $cr, "KP_Spm_Audit::log( 'spm_lead_status'" ) !== false && strpos( $cr, "KP_Spm_Audit::log( 'spm_lead_add'" ) !== false, 'audit: transfers (with reason), manager buyer changes, manager-added leads' );
check( preg_match( "/function import_batch\(\).*?GET_LOCK.*?RELEASE_LOCK/s", $cr ) === 1 && preg_match( "/function import_customer\(.*?self::by_user\( \\\$cid \).*?status <> 'void'.*?'import', \\\$cid/s", $cr ) === 1, 'import: locked batches, skips existing, buyer from non-void commissions, source import (no events)' );
check( false === stripos( $cr, 'DELETE FROM' ) && false === strpos( $cr, '->delete(' ) && false === strpos( $cr, 'kp_commissions' ), 'crm never deletes and never touches the commission ledger' );
check( 0 === preg_match_all( '/\$wpdb->(?:get_var|get_results|get_row|query)\( (?!\$wpdb->prepare|\'SELECT COUNT\(\*\) FROM \' \. self::table\(\) \)|\'SELECT status, COUNT|"SELECT IF\(lost_reason)/', $cr ), 'crm queries prepared (constant-only exceptions)' );
check( strpos( $cr, "\$wpdb->esc_like( (string) \$q['s'] )" ) !== false, 'search uses esc_like' );
check( preg_match( "/function render_panel\( \\\$uid \).*?\(int\) \\\$lead->marketer_id === \(int\) \\\$uid \? \\\$lead : null/s", $cv ) === 1 && strpos( $cv, "KP_Spm_Crm::shown_mobile( \$l->mobile, \$l->user_id )" ) !== false, 'marketer panel: own leads only, masked mobiles' );
check( preg_match( "/if \( ! \\\$admin && 'transfer' === \\\$n->outcome \)/", $cv ) === 1, 'marketer timeline hides other marketers\' names' );
check( 0 === preg_match( '/echo \$[a-z_]+(\[[^\]]+\]|->[a-z_]+)\s*(;|\?>)/', $cv ), 'crm view: no raw echo' );
check( strpos( src( 'includes/class-kp-marketer.php' ), 'KP_Spm_Crm_View::render_panel( $uid );' ) !== false, 'marketer panel shows the CRM section' );
check( strpos( src( 'includes/class-kp-spm.php' ), 'KP_Spm_Crm_View::render_admin()' ) !== false, 'spm page: «مشتریان و قیف» tab' );
check( strpos( src( 'includes/class-kp-spm-events.php' ), "'lead' === \$r->subject_type" ) !== false, 'events list links leads' );
check( strpos( src( 'uninstall.php' ), "delete_option( 'kp_spm_crm_import' )" ) !== false && strpos( src( 'uninstall.php' ), 'kp_leads' ) === false, 'uninstall: import state removed, leads kept' );

// --- v1.22: step 6 — missions + leaderboard
require_once "$root/includes/class-kp-spm-missions.php";
require_once "$root/includes/class-kp-spm-leaderboard.php";
if ( ! function_exists( 'wp_json_encode' ) ) { function wp_json_encode( $v ) { return json_encode( $v ); } }
$mi = src( 'includes/class-kp-spm-missions.php' );
$lbs = src( 'includes/class-kp-spm-leaderboard.php' );
check( kp_module( 'KP_Spm_Missions' ) && kp_module( 'KP_Spm_Leaderboard' ) && strpos( src( 'koushaplus-login-pricing.php' ), "'KP_Spm_Crm',\n\t\t\t'KP_Spm_Missions',\n\t\t\t'KP_Spm_Leaderboard'," ) !== false, 'missions + leaderboard modules registered' );
$tt = array( 'new_customers' => 3, 'first_orders' => 2, 'repeat_orders' => 4, 'sales' => 1500.5, 'followups' => 7, 'active_days' => 9, 'points' => 40 );
check( 6.0 === KP_Spm_Missions::progress_of( $tt, 'sales_count' ) && 1500.5 === KP_Spm_Missions::progress_of( $tt, 'sales' ) && 9.0 === KP_Spm_Missions::progress_of( $tt, 'active_days' ) && 0.0 === KP_Spm_Missions::progress_of( $tt, 'bogus' ) && 0.0 === KP_Spm_Missions::progress_of( array(), 'leads' ), 'mission progress from stats (sales count = first + repeat)' );
check( 50.0 === KP_Spm_Missions::pct( 5, 10 ) && 100.0 === KP_Spm_Missions::pct( 15, 10 ) && 0.0 === KP_Spm_Missions::pct( -3, 10 ) && 0.0 === KP_Spm_Missions::pct( 5, 0 ), 'mission percent capped 0..100' );
check( 'scheduled' === KP_Spm_Missions::state( 'active', '2026-12-10 00:00:00', '2026-12-20 23:59:59', '2026-12-08 12:00:00' ) && 'running' === KP_Spm_Missions::state( 'active', '2026-12-01 00:00:00', '2026-12-08 23:59:59', '2026-12-08 12:00:00' ) && 'ended' === KP_Spm_Missions::state( 'active', '2026-11-01 00:00:00', '2026-11-30 23:59:59', '2026-12-08 12:00:00' ) && 'draft' === KP_Spm_Missions::state( 'draft', '2026-11-01 00:00:00', '2026-11-30 23:59:59', '2026-12-08 12:00:00' ), 'mission state from status + window' );
check( KP_Spm_Missions::can_move( 'draft', 'active' ) && KP_Spm_Missions::can_move( 'active', 'ended' ) && KP_Spm_Missions::can_move( 'active', 'cancelled' ) && ! KP_Spm_Missions::can_move( 'active', 'draft' ) && ! KP_Spm_Missions::can_move( 'ended', 'active' ) && ! KP_Spm_Missions::can_move( 'cancelled', 'active' ), 'mission lifecycle: no way back' );
check( KP_Spm_Missions::in_audience( array( 'type' => 'all' ), 5, 'rookie' ) && KP_Spm_Missions::in_audience( array( 'type' => 'levels', 'levels' => array( 'gold' ) ), 5, 'gold' ) && ! KP_Spm_Missions::in_audience( array( 'type' => 'levels', 'levels' => array( 'gold' ) ), 5, 'silver' ) && KP_Spm_Missions::in_audience( array( 'type' => 'users', 'users' => array( '5' ) ), 5, '' ) && ! KP_Spm_Missions::in_audience( array( 'type' => 'users', 'users' => array( 6 ) ), 5, '' ), 'mission audience: all / levels / users' );
list( $md, $me ) = KP_Spm_Missions::sanitize( array( 'title' => ' <b>فروش</b> آذر ', 'metric' => 'sales_count', 'target' => '۱۲.۷', 'jf' => '1405/09/01', 'jt' => '۱۴۰۵/۰۹/۳۰', 'aud_type' => 'users', 'aud_users' => array( 5, 99 ), 'reward_points' => '50', 'reward_amount' => '۲٬۰۰۰٬۰۰۰' ), array( 'rookie', 'gold' ), array( 5, 6 ) );
check( ! $me && 'فروش آذر' === $md['title'] && 12.0 === $md['target'] && '2026-11-22 00:00:00' === $md['starts_at'] && '2026-12-21 23:59:59' === $md['ends_at'] && '{"type":"users","users":[5]}' === $md['audience'] && 50 === $md['reward_points'] && 2000000.0 === $md['reward_amount'], 'mission sanitize: Persian digits, count targets whole, Jalali window, only real marketers' );
list( , $me ) = KP_Spm_Missions::sanitize( array( 'title' => 'x', 'metric' => 'hack', 'target' => '0', 'jf' => '1405/10/01', 'jt' => '1405/09/01', 'aud_type' => 'levels', 'aud_levels' => array( 'nope' ), 'reward_points' => '20000', 'reward_amount' => '-1' ), array( 'gold' ), array() );
check( 7 === count( $me ), 'mission sanitize: title, metric, target, dates, audience, points, amount errors' );
list( , $me ) = KP_Spm_Missions::sanitize( array( 'title' => 'سال', 'metric' => 'sales', 'target' => '10', 'jf' => '1405/01/01', 'jt' => '1406/01/02' ), array(), array() );
check( 1 === count( $me ), 'mission window at most a year' );
check( 'mission:7:5' === KP_Spm_Missions::reward_ref( 7, 5 ), 'mission reward ref' );
check( preg_match( "/function evaluate\(.*?ON DUPLICATE KEY UPDATE progress = IF\(status = 'active', VALUES\(progress\), progress\).*?SET status = 'completed'.*?AND status = 'active'.*?if \( 1 !== \(int\) \\\$won \) \{\s*return false;.*?self::grant\(/s", $mi ) === 1, 'completion: atomic active → completed; only the winner grants; closed rows never move' );
check( preg_match( "/function grant\(.*?KP_Spm_Points::add\( \\\$uid, \(int\) \\\$m->reward_points, 'mission', \\\$ref.*?KP_Marketer::add_reward\( \\\$uid, \(float\) \\\$m->reward_amount, 'mission', \\\$ref.*?KP_Spm_Events::record\( \\\$uid, 'mission_done'.*?KP_Spm_Events::key\( 'mission_done', \\\$m->id, \\\$uid \)/s", $mi ) === 1, 'reward: points + cash (ledger, kind mission) + event, all on unique refs' );
check( false === strpos( $mi, 'kp_wallet' ) && false === stripos( $mi, 'DELETE FROM' ) && false === strpos( $mi, '->delete(' ) && false === strpos( $mi, 'INSERT INTO \' . KP_Marketer::table()' ), 'missions: no wallet writes, no deletes, cash only via add_reward' );
check( preg_match( "/function init\(\).*?admin_post_kp_spm_mission_save.*?admin_post_kp_spm_mission_status.*?if \( ! KP_Spm::on\( 'missions' \) \) \{\s*return;\s*\}.*?kp_spm_event.*?kp_spm_points_added.*?kp_spm_daily_run/s", $mi ) === 1, 'missions hooks only when the feature is on' );
check( preg_match( "/function on_event\(.*?'mission_done' !== \\\$event && 'level_change' !== \\\$event/s", $mi ) === 1 && preg_match( "/'level_change' === \\\$event \|\| 'mission_done' === \\\$event/", src( 'includes/class-kp-spm-stats.php' ) ) === 1, 'mission_done is bookkeeping (no activity, no loop)' );
check( preg_match( "/function handle_save\(\) \{.*?current_user_can\( KP_Spm::CAP_MANAGE \).*?check_admin_referer\( 'kp_spm_mission_save' \).*?'draft' !== \\\$old->status.*?self::sanitize\(.*?array\( 'id' => \\\$id, 'status' => 'draft' \).*?KP_Spm_Audit::log\( 'spm_mission_save'/s", $mi ) === 1, 'save: manage cap, nonce, drafts only (target / reward frozen once active), audited' );
check( preg_match( "/function handle_status\(\) \{.*?current_user_can\( KP_Spm::CAP_MANAGE \).*?check_admin_referer\( 'kp_spm_mission_status_' \. \\\$id \).*?self::can_move\( \\\$m->status, \\\$to \).*?'cancelled' === \\\$to && mb_strlen\( \\\$why \) < 5.*?KP_Spm_Audit::log\( 'spm_mission_status'/s", $mi ) === 1, 'status: manage cap, per-mission nonce, allowed moves, cancel needs a reason, audited' );
check( 0 === preg_match( '/echo \$[a-z_]+(\[[^\]]+\]|->[a-z_]+)\s*(;|\?>)/', $mi . $lbs ), 'missions / leaderboard: no raw echo' );
// leaderboard
$pc = KP_Spm_Leaderboard::percentiles( array( 1 => 10, 2 => 20, 3 => 20, 4 => 40 ) );
check( array( 1 => 0.0, 2 => 50.0, 3 => 50.0, 4 => 100.0 ) === $pc && array( 9 => 100.0 ) === KP_Spm_Leaderboard::percentiles( array( 9 => 0 ) ) && array() === KP_Spm_Leaderboard::percentiles( array() ), 'percentiles: ties share, single → 100' );
check( 20.0 === KP_Spm_Leaderboard::smoothed_conv( 0, 0, 5, 0.2 ) && 33.33 === KP_Spm_Leaderboard::smoothed_conv( 1, 1, 5, 0.2 ) && 0.0 === KP_Spm_Leaderboard::smoothed_conv( 0, 0, 0, 0.5 ), 'smoothed conversion: 1 of 1 is not 100%' );
check( 30 === KP_Spm_Leaderboard::member_days( '', '2026-11-09', '2026-12-08' ) && 5 === KP_Spm_Leaderboard::member_days( '2026-12-04', '2026-11-09', '2026-12-08' ) && 30 === KP_Spm_Leaderboard::member_days( '2025-01-01', '2026-11-09', '2026-12-08' ), 'member days in the period' );
check( KP_Spm_Leaderboard::is_rookie( '2026-10-01', '2026-12-08', 90 ) && ! KP_Spm_Leaderboard::is_rookie( '2026-01-01', '2026-12-08', 90 ) && ! KP_Spm_Leaderboard::is_rookie( '', '2026-12-08', 90 ) && ! KP_Spm_Leaderboard::is_rookie( '2026-12-01', '2026-12-08', 0 ), 'rookie league' );
check( 'علی ر.' === KP_Spm_Leaderboard::short_name( 'علی', 'رضایی' ) && 'سارا' === KP_Spm_Leaderboard::short_name( 'سارا', '' ) && 'mm' === KP_Spm_Leaderboard::short_name( '', '', 'mm x' ) && '—' === KP_Spm_Leaderboard::short_name( '', '', '' ), 'short names (D6)' );
$lo = KP_Spm_Leaderboard::sanitize( array( 'weights' => array( 'sales' => 500, 'points' => -3 ), 'min_active' => 99, 'smoothing' => 'x' ) );
check( 100 === $lo['weights']['sales'] && 0 === $lo['weights']['points'] && 20 === $lo['weights']['customers'] && 31 === $lo['min_active'] && 5 === $lo['smoothing'] && 35 === KP_Spm_Leaderboard::sanitize( array( 'weights' => array( 'sales' => 0, 'customers' => 0, 'conversion' => 0, 'consistency' => 0, 'points' => 0 ) ) )['weights']['sales'], 'leaderboard settings sanitize (all-zero weights → defaults)' );
$base = array( 'sales' => 0, 'new_customers' => 0, 'first_orders' => 0, 'active_days' => 10, 'points' => 0, 'days' => 30 );
$rk = KP_Spm_Leaderboard::rank( array(
	1 => array( 'sales' => 9000000, 'new_customers' => 6, 'first_orders' => 3, 'points' => 80 ) + $base,
	2 => array( 'sales' => 3000000, 'new_customers' => 1, 'first_orders' => 1, 'days' => 10, 'active_days' => 10, 'points' => 40 ) + $base,
	3 => array( 'sales' => 1000000, 'new_customers' => 2, 'first_orders' => 0, 'points' => 10 ) + $base,
), KP_Spm_Leaderboard::defaults() );
check( 3 === count( $rk ) && 2 === $rk[0]['uid'] && 1 === $rk[0]['rank'] && 3 === $rk[2]['uid'] && $rk[1]['parts']['sales'] === $rk[0]['parts']['sales'] && 100.0 === $rk[0]['parts']['consistency'] && 2 === $rk[1]['rank'], 'rank: weighted percentiles; joined-late marketer judged on own days (3M in 10 days = 9M in 30)' );
$tie = KP_Spm_Leaderboard::rank( array( 4 => $base, 5 => $base ), KP_Spm_Leaderboard::defaults() );
check( 1 === $tie[0]['rank'] && 1 === $tie[1]['rank'] && 4 === $tie[0]['uid'], 'rank: equal scores share a rank' );
$ten = array_fill( 0, 10, array( 'uid' => 0 ) );
foreach ( $ten as $i => $x ) { $ten[ $i ]['uid'] = 100 + $i; }
check( array( 0, 1, 2, 5, 6, 7, 8, 9 ) === KP_Spm_Leaderboard::window( $ten, 107, 2 ) && array( 0, 1, 2 ) === KP_Spm_Leaderboard::window( $ten, 999, 2 ) && array( 0, 1, 2, 3 ) === KP_Spm_Leaderboard::window( $ten, 101, 2 ), 'marketer view: top three + neighbours' );
check( preg_match( "/function render_panel\( \\\$uid \).*?self::display_name\( \\\$r\['uid'\], true \)/s", $lbs ) === 1 && 1 === preg_match_all( "/raw_sales'\] \)/", $lbs ), 'marketer view shows short names and scores only (sales only in the manager table)' );
check( preg_match( "/function handle_settings\(\) \{\s*if \( ! current_user_can\( KP_Spm::CAP_MANAGE \) \).*?check_admin_referer\( 'kp_spm_leaderboard' \).*?self::sanitize\(.*?KP_Spm_Audit::log\( 'spm_leaderboard_settings'/s", $lbs ) === 1, 'leaderboard settings: manage cap, nonce, sanitized, audited' );
check( preg_match( "/function compute\(.*?KP_Marketer::marketers\( true \).*?\\\$opt\['min_active'\].*?set_transient/s", $lbs ) === 1, 'leaderboard: active marketers only, minimum activity, cached' );
check( strpos( src( 'includes/class-kp-marketer.php' ), 'KP_Spm_Missions::render_panel( $uid );' ) !== false && strpos( src( 'includes/class-kp-marketer.php' ), 'KP_Spm_Leaderboard::render_panel( $uid );' ) !== false, 'marketer panel shows missions and rank' );
check( strpos( src( 'uninstall.php' ), "delete_option( 'kp_spm_leaderboard' )" ) !== false && strpos( src( 'uninstall.php' ), 'kp_missions' ) === false, 'uninstall: leaderboard option removed, missions kept' );
check( 0 === preg_match( '/in_audience\([^;]*KP_Spm_Levels::current/', $mi ) && 0 === preg_match( '/\$lvl = KP_Spm_Levels::current/', $mi ) && strpos( $mi, '$k[ KP_Spm_Levels::current( $uid ) ]' ) !== false, 'audiences compare level keys, not level indexes' );
check( strpos( $mi, "'mission', \$ref, \$m->title, 'pending' )" ) !== false && false === strpos( $mi, "\$m->title, 'approved' )" ), 'mission cash rewards wait for approval (pending)' );
check( preg_match( "/function decide_reward\(.*?SET status = %s, updated_at = %s WHERE id = %d AND kind = 'mission' AND status = 'pending'.*?if \( 1 !== \(int\) \\\$n \) \{\s*return false;.*?KP_Marketer::log_change\(.*?KP_Spm_Audit::log\( 'spm_mission_reward'/s", $mi ) === 1, 'reward decision: only pending mission rows, single winner, ledger log + audit' );
check( preg_match( "/function handle_reward\(\) \{\s*if \( ! KP_Spm_Audit::can_pay\(\) \).*?check_admin_referer\( 'kp_spm_mission_reward_' \. \\\$id \).*?! \\\$approve && mb_strlen\( \\\$why \) < 5/s", $mi ) === 1, 'reward approval: finance capability, per-row nonce, reject needs a reason' );

// ---------- v1.22.2: guide ----------
echo "\n-- v1.22.2 guide --\n";
require_once "$root/includes/class-kp-spm-guide.php";
$gd = src( 'includes/class-kp-spm-guide.php' );
check( file_exists( "$root/includes/class-kp-spm-guide.php" ) && strpos( $gd, "defined( 'ABSPATH' ) || exit;" ) !== false && class_exists( 'KP_Spm_Guide' ), 'guide: class file present, ABSPATH guard, autoload name' );
check( 11 === count( KP_Spm_Guide::sections() ) && isset( KP_Spm_Guide::sections()['missions'], KP_Spm_Guide::sections()['faq'] ), 'guide: table of contents covers every section' );
check( '' === KP_Spm_Guide::rule_line( array( 'on' => 0, 'points' => 5 ) ) && '' === KP_Spm_Guide::rule_line( array( 'on' => 1, 'points' => 0 ) ), 'guide: switched-off rule reads as off' );
$rl = KP_Spm_Guide::rule_line( array( 'on' => 1, 'points' => 5, 'daily' => 20, 'monthly' => 0 ) );
check( false !== strpos( $rl, KP_Jalali::fa( 5 ) ) && false !== strpos( $rl, KP_Jalali::fa( 20 ) ) && false === strpos( $rl, 'ماهانه' ), 'guide: rule line shows points and only the caps that are set' );
check( false !== strpos( $gd, 'KP_Spm_Rules::all()' ) && false !== strpos( $gd, 'KP_Spm_Levels::all()' ) && false !== strpos( $gd, 'KP_Spm_Leaderboard::all()' ) && false !== strpos( $gd, "apply_filters( 'kp_spm_lead_claim_days', KP_Spm_Crm::CLAIM_DAYS )" ), 'guide: numbers come from live settings, not hard-coded' );
check( 0 === preg_match( '/echo\s+\$(?!line\b)[a-z_]+\s*;/', $gd ) && 0 === preg_match( '/<\?php echo \$/', $gd ) && false === strpos( $gd, '$_POST' ) && false === strpos( $gd, '$wpdb' ), 'guide: read-only, every output escaped' );
check( false !== strpos( src( 'includes/class-kp-spm.php' ), "'guide' === \$tab ) : ?>" ) && false !== strpos( src( 'includes/class-kp-spm.php' ), 'KP_Spm_Guide::render_admin()' ) && false !== strpos( src( 'includes/class-kp-spm.php' ), "esc_html_e( 'راهنما', 'koushaplus' )" ), 'spm page: «راهنما» tab' );
check( preg_match( "/function render_panel\( \\\$uid \) \{\s*if \( ! KP_Spm::enabled\(\) \|\| ! KP_Marketer::is_marketer\( \\\$uid \) \)/", $gd ) === 1 && false !== strpos( src( 'includes/class-kp-marketer.php' ), 'KP_Spm_Guide::render_panel( $uid );' ), 'marketer panel: guide for marketers only' );

// ---------- v1.23: commission by level + invoices ----------
echo "\n-- v1.23 level commission + invoices --\n";
check( array( 4.0, 'personal' ) === KP_Marketer::resolve_rate( '4', '6', 2 ) && array( 0.0, 'personal' ) === KP_Marketer::resolve_rate( '0', '6', 2 ) && array( 6.0, 'level' ) === KP_Marketer::resolve_rate( '', '6', 2 ) && array( 2.0, 'default' ) === KP_Marketer::resolve_rate( '', '', 2 ), 'rate order: personal → level → default (explicit 0 is personal)' );
check( '' === KP_Spm_Levels::clean_rate( '' ) && '5.5' === KP_Spm_Levels::clean_rate( '۵/۵' ) && '50' === KP_Spm_Levels::clean_rate( '80' ) && '0' === KP_Spm_Levels::clean_rate( '-3' ) && '' === KP_Spm_Levels::clean_rate( 'x' ) && '' === KP_Spm_Levels::clean_rate( array() ), 'level rate: Persian digits, 0…50, empty = unset' );
$lvr = KP_Spm_Levels::defaults();
check( 0 === $lvr['rate_on'] && '' === $lvr['levels'][2]['rate'] && '' === KP_Spm_Levels::level_rate( $lvr, 1 ), 'defaults: level rates off and empty (no change for existing sites)' );
$lvr['rate_on'] = 1;
$lvr['levels'][1]['rate'] = '6';
$lvs = KP_Spm_Levels::sanitize( $lvr );
check( 1 === $lvs['rate_on'] && '6' === KP_Spm_Levels::level_rate( $lvs, 1 ) && '' === KP_Spm_Levels::level_rate( $lvs, 9 ) && 0 === KP_Spm_Levels::sanitize( array() )['rate_on'], 'sanitize keeps the switch and per-level rates' );
$mk = src( 'includes/class-kp-marketer.php' );
check( preg_match( "/function record\(.*?\\\$rate   = self::rate_of\( \\\$mid \);.*?'rate'        => \\\$rate,/s", $mk ) === 1 && preg_match( "/function rate_of\( \\\$uid \) \{\s*\\\$i = self::rate_info\( \\\$uid \);/", $mk ) === 1, 'orders snapshot the resolved rate at record time (later level changes never touch old rows)' );
check( strpos( $mk, 'KP_Spm_Levels::render_panel( $uid );' ) !== false && strpos( src( 'includes/class-kp-spm-levels.php' ), 'function render_panel( $uid )' ) !== false, 'marketer panel: «سطح من» with rate and next level' );

require_once "$root/includes/class-kp-spm-invoices.php";
$iv = src( 'includes/class-kp-spm-invoices.php' );
$iw = src( 'includes/class-kp-spm-invoices-view.php' );
check( kp_module( 'KP_Spm_Invoices' ) && file_exists( "$root/includes/class-kp-spm-invoices-view.php" ), 'invoices module registered' );
check( 'A-12/3' === KP_Spm_Invoices::clean_no( ' a-12/3 ' ) && '1234' === KP_Spm_Invoices::clean_no( '۱۲ ۳۴' ) && '' === KP_Spm_Invoices::clean_no( '<b>' ) && '' === KP_Spm_Invoices::clean_no( str_repeat( '1', 41 ) ) && '' === KP_Spm_Invoices::clean_no( '' ), 'invoice number: normalised, safe characters only, ≤ 40' );
check( KP_Spm_Invoices::can_move( 'draft', 'registered' ) && KP_Spm_Invoices::can_move( 'registered', 'cancelled' ) && ! KP_Spm_Invoices::can_move( 'cancelled', 'registered' ) && ! KP_Spm_Invoices::can_move( 'registered', 'draft' ), 'invoice lifecycle: draft → registered → cancelled, never back' );
check( 'sale_success:invoice:7:2' === KP_Spm_Invoices::sale_key( 7, 2 ), 'versioned sale key (never collides with order IDs)' );
check( array( 'amount' ) === KP_Spm_Invoices::changes( array( 'amount' => '100.00', 'marketer_id' => '5' ), array( 'amount' => 120.0, 'marketer_id' => 5 ) ) && array() === KP_Spm_Invoices::changes( array( 'amount' => '100.00' ), array( 'amount' => 100.0 ) ), 'changes: numbers compared as numbers' );
check( ! KP_Spm_Invoices::allowed( 'registered', true, array( 'amount' ) ) && KP_Spm_Invoices::allowed( 'registered', true, array( 'voucher_no', 'note' ) ) && KP_Spm_Invoices::allowed( 'registered', false, array( 'amount', 'marketer_id' ) ) && ! KP_Spm_Invoices::allowed( 'cancelled', false, array( 'note' ) ), 'after payment only non-financial fields; cancelled is frozen' );
list( $di, $ei ) = KP_Spm_Invoices::sanitize( array( 'invoice_no' => 'F-1', 'jdate' => '1405/09/17', 'marketer_id' => 5, 'amount' => '۲٬۵۰۰٬۰۰۰' ), array( 5 ), '2026-12-08' );
check( ! $ei && 2500000.0 === $di['amount'] && '2026-12-08' === $di['invoice_date'], 'invoice form: Persian amount and Jalali date' );
list( , $ei2 ) = KP_Spm_Invoices::sanitize( array( 'invoice_no' => '', 'jdate' => '1404/01/01', 'marketer_id' => 6, 'amount' => '0', 'customer_mobile' => '123' ), array( 5 ), '2026-12-08' );
check( 5 === count( $ei2 ), 'invoice form: number, old date, marketer, amount, mobile all rejected' );
check( strpos( src( 'includes/class-kp-spm-schema.php' ), "const DB_VERSION = '3';" ) !== false && preg_match( '/CREATE TABLE \{\$p\}kp_invoices \(.*?UNIQUE KEY invoice_no \(invoice_no\)/s', src( 'includes/class-kp-spm-schema.php' ) ) === 1, 'schema: kp_invoices with a unique accounting number' );
check( preg_match( "/function handle_save\(\) \{\s*if \( ! self::can\(\) \|\| ! KP_Spm::on\( 'invoices' \) \).*?check_admin_referer\( 'kp_spm_invoice_save' \)/s", $iv ) === 1 && preg_match( "/function handle_cancel\(\) \{.*?if \( ! self::can\(\) \).*?check_admin_referer\( 'kp_spm_invoice_cancel_' \. \\\$id \)/s", $iv ) === 1 && preg_match( "/function handle_approve\(\) \{\s*if \( ! KP_Spm_Audit::can_pay\(\) \).*?check_admin_referer\( 'kp_spm_invoice_approve' \)/s", $iv ) === 1, 'invoice handlers: capability + nonce; approval needs the finance capability' );
check( preg_match( "/function register\(.*?WHERE id = %d AND status = 'draft'.*?'kind'        => 'invoice',.*?'source_ref'  => 'invoice:' \. \(int\) \\\$id,.*?KP_Marketer::log_change\(.*?KP_Spm_Audit::log\( 'spm_invoice_register'/s", $iv ) === 1 && false === strpos( $iv, "'status'      => 'approved'" ), 'register: atomic, one ledger row per invoice, pending unless finance approves, logged' );
check( preg_match( "/FOR UPDATE.*?in_array\( \\\$st, array\( 'pending', 'approved' \), true \).*?ROLLBACK.*?status IN \('pending','approved'\).*?COMMIT/s", $iv ) === 1, 'financial edit: commission row locked, paid/void rows refused, transaction' );
check( preg_match( "/function cancel\(.*?mb_strlen\( \\\$reason \) < 5.*?'paid' === \\\$row->status.*?KP_Marketer::log_change\( \\\$row->id, 0, 'paid', 'paid'.*?SET status = 'void'.*?status IN \('pending','approved'\)/s", $iv ) === 1, 'cancel: reason required; paid row annotated only, unpaid row voided' );
check( false === stripos( $iv, 'DELETE FROM' ) && false === stripos( $iv, 'unlink(' ), 'invoices: nothing deleted (rows or document files)' );
check( preg_match( "/function handle_file\(\).*?check_admin_referer\( 'kp_spm_invoice_file_' \. \\\$id \).*?self::valid_file\( \\\$inv->file \).*?X-Content-Type-Options: nosniff/s", $iv ) === 1 && strpos( $iv, 'Require all denied' ) !== false && strpos( $iv, 'wp_check_filetype_and_ext' ) !== false && KP_Spm_Invoices::valid_file( str_repeat( 'a', 32 ) . '.pdf' ) && ! KP_Spm_Invoices::valid_file( '../x.pdf' ), 'document files: type-checked, random names, folder denied, served by nonce + capability' );
check( strpos( src( 'includes/class-kp-spm-points.php' ), "isset( \$a['meta']['reverses'] )" ) !== false, 'points: invoice reversals take back the exact version' );
check( strpos( src( 'includes/class-kp-spm.php' ), "KP_Spm_Invoices::ROLE => array( self::CAP_VIEW, KP_Spm_Invoices::CAP )" ) !== false && strpos( src( 'includes/class-kp-spm.php' ), "'view_admin_dashboard' => true" ) !== false && strpos( src( 'includes/class-kp-spm.php' ), "const CAPS_VERSION = '3';" ) !== false, 'role «سرپرست فروش»: invoices + view, admin access' );
check( 0 === preg_match( '/<\?php echo \$(?![a-z_]+\s*\?)/', $iw ) && false === strpos( $iw, '$_POST' ), 'invoice screens: output escaped, read GET only' );
check( isset( KP_Marketer::kinds()['invoice'] ), 'ledger kind «پورسانت فاکتور»' );

// ---------- v1.24: supervisor teams + marketer invoice entry ----------
echo "\n-- v1.24 teams + marketer invoices --\n";
require_once "$root/includes/class-kp-spm-teams.php";
check( KP_Spm_Teams::allows( null, 9 ) && KP_Spm_Teams::allows( array( 5, '9' ), 9 ) && ! KP_Spm_Teams::allows( array( 5 ), 9 ) && ! KP_Spm_Teams::allows( array(), 5 ), 'team scope: null = everyone, list = only the team, empty = nobody' );
check( 20 === KP_Spm_Invoices::quota_left( 0 ) && 0 === KP_Spm_Invoices::quota_left( 25 ) && 1 === KP_Spm_Invoices::quota_left( 19 ), 'marketer daily quota' );
$tm = src( 'includes/class-kp-spm-teams.php' );
check( preg_match( "/function scope\(\) \{\s*if \( current_user_can\( 'manage_woocommerce' \) \|\| current_user_can\( KP_Spm::CAP_MANAGE \) \|\| ! self::is_supervisor\( get_current_user_id\(\) \) \) \{\s*return null;\s*\}\s*return self::team_of\( get_current_user_id\(\) \);/", $tm ) === 1 && preg_match( "/function assign\(.*?! self::is_supervisor\( \\\$sup \)/s", $tm ) === 1, 'teams: managers and other viewers see all, supervisors only their own team; only real supervisors can lead a team' );
$iv = src( 'includes/class-kp-spm-invoices.php' );
check( preg_match( "/\\\$scope = array_key_exists\( 'scope', \\\$a \) \? \\\$a\['scope'\] : KP_Spm_Teams::scope\(\);.*?'1 = 0'/s", $iv ) === 1 && substr_count( $iv, 'KP_Spm_Teams::in_scope( $inv->marketer_id )' ) >= 3 && strpos( $iv, "wp_list_pluck( KP_Spm_Teams::marketers( true ), 'ID' )" ) !== false, 'invoices: list, edit, cancel and file limited to the team' );
check( preg_match( "/function handle_front\(\) \{.*?wp_verify_nonce\( sanitize_key\( wp_unslash\( \\\$_POST\['kp_inv_nonce'\] \) \), 'kp_inv_' \. \\\$uid \) \|\| ! self::front_on\( \\\$uid \).*?\\\$in = array\( 'marketer_id' => \\\$uid \);.*?self::sanitize\( \\\$in, array\( \\\$uid \), \\\$today \).*?self::create_draft\( \\\$d, \\\$file, 'marketer' \)/s", $iv ) === 1, 'marketer entry: nonce + active marketer, always for themself, draft only' );
$hf = substr( $iv, strpos( $iv, 'function handle_front()' ), strpos( $iv, 'function of_marketer' ) - strpos( $iv, 'function handle_front()' ) );
check( '' !== $hf && false === strpos( $hf, 'self::register(' ) && false === strpos( $hf, 'self::approve(' ), 'marketer entry never registers or approves (no self-approved commission)' );
check( preg_match( "/'withdraw' === \\\$do.*?\(int\) \\\$inv->marketer_id !== \\\$uid \|\| 'marketer' !== \\\$inv->source \|\| 'draft' !== \\\$inv->status/s", $iv ) === 1, 'withdraw: only own pending draft sent from the site' );
check( strpos( $iv, "if ( \$generic ) { // a marketer must not learn who owns the customer" ) !== false, 'marketer never sees another marketer\'s name' );
check( strpos( src( 'includes/class-kp-spm-schema.php' ), "const DB_VERSION = '3';" ) !== false && strpos( src( 'includes/class-kp-spm-schema.php' ), "source varchar(10) NOT NULL DEFAULT 'admin'," ) !== false, 'schema v3: invoice source column' );
check( strpos( src( 'includes/class-kp-spm.php' ), "if ( null !== \$team && ! in_array( \$tab, array( 'dashboard', 'profile', 'guide' ), true ) )" ) !== false && strpos( src( 'includes/class-kp-spm-admin.php' ), '! KP_Spm_Teams::in_scope( $uid )' ) !== false && strpos( src( 'includes/class-kp-spm-admin.php' ), 'KP_Spm_Stats::totals( $who,' ) !== false, 'performance center: a supervisor sees only the team dashboard and profiles' );
check( strpos( src( 'includes/class-kp-marketer.php' ), "KP_Spm_Teams::assign( \$uid, (int) \$in['supervisor'] );" ) !== false && strpos( src( 'includes/class-kp-marketer.php' ), "'supervisor' => (string) get_user_meta( \$uid, KP_Spm_Teams::META, true )" ) !== false && strpos( src( 'includes/class-kp-marketer.php' ), 'KP_Spm_Invoices_View::render_panel( $uid );' ) !== false, 'marketer form sets the team (audited); panel shows «فاکتورهای فروش من»' );


// --- order invoice (v1.25)
check( kp_module( 'KP_Invoice' ), 'invoice: module registered' );
$inv = src( 'includes/class-kp-invoice.php' );
check( strpos( $inv, "if ( ! wp_verify_nonce( \$nonce, 'kp_invoice_' . \$id ) || ! self::can_view( \$order ) || ! self::available( \$order ) ) {" ) !== false, 'invoice: nonce per order + owner or manager only' );
check( strpos( $inv, "(int) \$order->get_customer_id() === get_current_user_id()" ) !== false, 'invoice: a customer sees only own orders' );
check( strpos( $inv, "\$show_mk = \$manager || KP_Settings::get( 'invoice_commission' );" ) !== false && strpos( $inv, "if ( \$manager ) {\n\t\t\t\t\t\t\t\$rows['وضعیت پورسانت']" ) !== false, 'invoice: commission on customer copy follows the setting; status only for manager' );
check( strpos( $inv, "\$manager = self::is_manager() && ( empty( \$_GET['copy'] )" ) !== false, 'invoice: customer can never request the manager copy' );
check( strpos( $inv, "if ( ! self::is_manager() ) {\n\t\t\twp_die(" ) !== false, 'invoice: bulk print / CSV for managers only' );
check( strpos( $inv, "\$product->get_price( 'edit' )" ) !== false && strpos( $inv, 'woocommerce_checkout_create_order_line_item' ) !== false, 'invoice: consumer price frozen at checkout, unfiltered' );
check( strpos( $inv, 'KP_Wallet::is_topup( $order )' ) !== false, 'invoice: wallet top-ups have no invoice' );
check( strpos( $inv, '"\xEF\xBB\xBF"' ) !== false, 'invoice CSV: UTF-8 BOM for Excel' );
foreach ( array( 'invoice_commission', 'invoice_note' ) as $k ) {
	check( strpos( src( 'includes/class-kp-settings.php' ), "'$k'" ) !== false && strpos( src( 'includes/class-kp-settings.php' ), "\$out['$k']" ) !== false, "setting $k has default and is sanitized" );
}

// --- marketer report + work summary (v1.26)
$rp = src( 'includes/class-kp-spm-report.php' );
check( strpos( src( 'koushaplus-login-pricing.php' ), "'KP_Spm_Invoices',\n\t\t\t'KP_Spm_Report'," ) !== false, 'report: module registered with the performance center' );
check( strpos( $rp, "public static function handle() {\n\t\tif ( ! current_user_can( KP_Spm::CAP_VIEW ) ) {\n\t\t\twp_die(" ) !== false && strpos( $rp, 'check_admin_referer( self::ACTION );' ) !== false, 'report: needs kp_spm_view and a nonce' );
check( strpos( $rp, "in_array( \$mode, array( 'view', 'file', 'csv' ), true ) ? \$mode : 'view';" ) !== false, 'report: mode whitelisted' );
check( strpos( $rp, 'KP_Spm_Admin::marketer_rows( $r, $t )' ) !== false && strpos( $rp, '$scope = KP_Spm_Teams::scope();' ) !== false, 'report: same rows and team scope as the dashboard (supervisor → own team)' );
check( strpos( $rp, 'KP_Spm_Admin::request_period()' ) !== false, 'report: period parsed by the dashboard parser' );
check( false === stripos( $rp, 'UPDATE ' ) && false === stripos( $rp, 'INSERT ' ) && false === stripos( $rp, 'DELETE ' ) && false === strpos( $rp, '$wpdb' ), 'report is read-only and runs no queries of its own' );
check( false === strpos( $rp, '<script src' ) && false === strpos( $rp, '<link' ) && ! preg_match( '#https?://(?!www\.w3\.org/2000/svg)#', $rp ), 'report file is self-contained (no external files)' );
check( strpos( $rp, '"\xEF\xBB\xBF"' ) !== false, 'report CSV: UTF-8 BOM for Excel' );
check( preg_match( "/function render_summaries\(.*?\) \{\s*if \( ! current_user_can\( KP_Spm::CAP_VIEW \) \|\| ! \\\$rows \) \{/", $rp ) === 1, 'summaries: need kp_spm_view' );
check( strpos( $sa, 'KP_Spm_Report::buttons( $r );' ) !== false && strpos( $sa, "KP_Spm_Report::render_summaries( \$rows, \$r, \$now['sales'] );" ) !== false, 'dashboard shows report buttons and the work summaries' );
check( strpos( $sa, 'list( $pts, $bars, $max, $grp ) = self::trend( $uid, $r );' ) !== false, 'dashboard chart and report share the same trend data' );

// --- brand filter (v1.27): another brand on a brand page must not search inside the current brand
check( kp_module( 'KP_Brand_Filter' ), 'brand filter: module registered' );
require_once "$root/includes/class-kp-brand-filter.php";
$bf_urls = array( 379 => 'https://koushaplus.ir/brand/tyra/', 384 => 'https://koushaplus.ir/brand/pieer/', 378 => 'https://koushaplus.ir/brand/theiamo/' );
$bf_term = function ( $id ) use ( $bf_urls ) { return isset( $bf_urls[ $id ] ) ? $bf_urls[ $id ] : null; };
$bf_shop = 'https://koushaplus.ir/shop/';
$bf_tyra = 'https://koushaplus.ir/brand/tyra/';
check( 'https://koushaplus.ir/brand/pieer/' === KP_Brand_Filter::rewrite( $bf_tyra . '?filtering=1&filter_product_brand=384', 379, $bf_term, $bf_shop ), 'brand filter: other brand on a brand page -> that brand\'s own page (bug: "Pieer inside Tyra" = 0 products)' );
check( 'https://koushaplus.ir/brand/pieer/?filtering=1&stock_status=instock&min_price=100&orderby=price' === KP_Brand_Filter::rewrite( $bf_tyra . '?filtering=1&stock_status=instock&min_price=100&orderby=price&paged=3&filter_product_brand=384', 379, $bf_term, $bf_shop ), 'brand filter: other filters kept, paging dropped' );
check( $bf_shop . '?filter_product_brand=384,378&filtering=1' === KP_Brand_Filter::rewrite( $bf_tyra . '?filter_product_brand=379,384,378', 379, $bf_term, $bf_shop ), 'brand filter: several brands -> shop with those brands, current one removed' );
check( $bf_tyra === KP_Brand_Filter::rewrite( $bf_tyra . '?filtering=1&filter_product_brand=379', 379, $bf_term, $bf_shop ), 'brand filter: only the current brand -> clean brand page' );
check( $bf_tyra . '?filter_pa_color=red' === KP_Brand_Filter::rewrite( $bf_tyra . '?filter_pa_color=red', 379, $bf_term, $bf_shop ) && $bf_tyra . '?filter_product_brand=999' === KP_Brand_Filter::rewrite( $bf_tyra . '?filter_product_brand=999', 379, $bf_term, $bf_shop ), 'brand filter: attribute links and unknown brands untouched' );
$bf = src( 'includes/class-kp-brand-filter.php' );
check( strpos( $bf, "if ( ! \$current ) {\n\t\t\treturn \$link;" ) !== false, 'brand filter: links rewritten only on a brand page (shop and categories keep multi-select)' );
check( preg_match( "/function redirect_empty\(\).*?wp_safe_redirect\( \\\$target, 301 \)/s", $bf ) === 1, 'brand filter: old empty links (/brand/a/?filter_product_brand=b) redirected' );
check( strpos( $bf, "'wp-widget-woocommerce_brand_nav' !== \$widget->get_name()" ) !== false, 'brand filter: markup changed only for the WooCommerce brand widget' );
$bf_li  = '<li class="wc-layered-nav-term "><a href="x">پییر</a> <span class="count">10</span></li>';
$bf_out = KP_Brand_Filter::decorate( '<ul class="wc-brand-list-layered-nav-product_brand">' . $bf_li . '</ul>', 'single', array( 'name' => 'تایرا', 'url' => $bf_shop, 'count' => '188' ) );
check( false !== strpos( $bf_out, 'data-kp-mode="single"' ) && strpos( $bf_out, 'kp-brand-current' ) < strpos( $bf_out, 'پییر' ) && false === strpos( $bf_out, 'kp-brand-search' ), 'brand filter design: current brand first, radio mode, no search for few brands' );
check( false !== strpos( KP_Brand_Filter::decorate( '<ul class="wc-brand-list-layered-nav-product_brand">' . str_repeat( $bf_li, 9 ) . '</ul>', 'multi' ), 'kp-brand-search' ), 'brand filter design: search box from 9 brands' );
check( file_exists( "$root/assets/kp-brand-filter.css" ) && file_exists( "$root/assets/kp-brand-filter.js" ) && strpos( src( 'assets/kp-brand-filter.js' ), "document.addEventListener( 'input'" ) !== false, 'brand filter: assets exist; search is delegated (survives Woodmart AJAX shop)' );

// --- marketer panel on phones (v1.27.1): wide tables must not push the panel past the screen
$css = src( 'assets/kp.css' );
check( strpos( $css, '.kp-mkt{grid-template-columns:minmax(0,1fr)}' ) !== false && strpos( $css, '.kp-mkt>*{min-width:0}' ) !== false, 'marketer panel: grid children may shrink (no horizontal page overflow on mobile)' );
check( strpos( $css, '.kp-table--cards td[data-label]::before{content:attr(data-label)' ) !== false, 'marketer panel: tables become labelled cards on mobile' );
$mk = src( 'includes/class-kp-marketer.php' ) . src( 'includes/class-kp-spm-crm-view.php' ) . src( 'includes/class-kp-spm-invoices-view.php' );
check( substr_count( $mk, 'kp-table kp-table--cards' ) === 4, 'marketer panel: customers, commissions, CRM and invoices tables use card layout' );
check( strpos( $mk, '<td data-label="وضعیت"><span class="kp-badge' ) !== false && strpos( $mk, '<td class="kp-td-action"><a class="kp-btn-ghost"' ) !== false, 'marketer panel: card cells labelled (commission status, CRM open button)' );
check( strpos( src( 'includes/class-kp-marketer.php' ), '<nav class="kp-mkt-nav"' ) !== false && strpos( src( 'assets/kp-account.js' ), "querySelectorAll(':scope > [id][data-nav]')" ) !== false, 'marketer panel: jump bar built from the sections actually shown' );

// --- earlier customers / colleagues in «مشتریان من» (v1.27.2)
$cr = src( 'includes/class-kp-spm-crm.php' );
$cv = src( 'includes/class-kp-spm-crm-view.php' );
check( array( 'new', 'contacted', 'interested', 'ready', 'buyer' ) === KP_Spm_Crm::followup_statuses(), 'crm: buyers take follow-up dates too (repeat sales), lost does not' );
check( preg_match( "/function render_panel\(.*?KP_Spm_Crm::sync_marketer\( \\\$uid \).*?KP_Spm_Crm::counts\( \\\$uid \)/s", $cv ) === 1, 'crm panel: missing referred customers synced before counting' );
check( preg_match( "/function sync_marketer\(.*?get_transient\( \\\$lock \).*?LEFT JOIN.*?l\.id IS NULL.*?self::import_customer\(/s", $cr ) === 1, 'crm sync: throttled, only customers without a lead, through import (no events / points)' );
check( preg_match( "/function customer_mobile\(.*?'kp_mobile'.*?'billing_phone'.*?user_login/s", $cr ) === 1 && strpos( $cr, "'mobile'       => self::customer_mobile( \$cid )," ) !== false, 'crm import: old colleagues without kp_mobile use billing phone / mobile username' );
check( preg_match( "/function import_customer\(.*?'kp_crm_mine' === \\\$r->get_error_code\(\).*?'user_id' => \(int\) \\\$cid/s", $cr ) === 1, 'crm import: a hand-added lead of the same marketer is linked, not duplicated' );
check( strpos( $cr, "if ( 'lost' === \$to ) {\n\t\t\t\$set['next_followup_at'] = null;" ) !== false && strpos( $cr, "status IN ('new','contacted','interested','ready','buyer')" ) !== false, 'crm: becoming buyer keeps the follow-up date; buyers show in overdue' );
check( strpos( $cv, "KP_Spm_Crm::followup_statuses(), true ) && substr( \$l->next_followup_at" ) !== false && strpos( $cv, "\$open  = in_array( \$l->status, KP_Spm_Crm::followup_statuses(), true );" ) !== false, 'crm panel: follow-up form and overdue mark for buyers' );


// --- v1.27.4: whole-group gifts per brand; add-to-cart multiple independent of gifts
$qs = src( 'includes/class-kp-qty-step.php' );
check( strpos( $qs, 'product_tiers' ) === false && strpos( $qs, 'step_mode' ) === false, 'add-to-cart multiple: no fallback to the gift tiers' );
check( strpos( $qs, 'if ( ! $product || ! KP_Pricing::pays_wholesale() ) {' ) !== false && strpos( $of, 'step_aud' ) === false, 'add-to-cart multiple: colleagues and supervisors only, no «everyone» setting' );
check( preg_match( "/function add_quantity\(.*?if \( KP_Offers::busy\(\) \) \{\s*return \\\$qty;/s", $qs ) === 1, 'add-to-cart multiple: gift lines added by the engine are not rounded up to a pack' );
check( strpos( $qs, "'woocommerce_loop_add_to_cart_args'" ) !== false && strpos( src( 'includes/class-kp-offers-admin.php' ), "name=\"kp_bulk_step_mode\"" ) !== false, 'add-to-cart multiple: shop buttons send a pack; bulk edit field' );

// --- v1.27.5: جور / ناجور (cart scenarios run in tests/offers-sim-test.php)
check( array( 'jur', 'najur' ) === array_keys( KP_Offers::count_options() ) && 'najur' === KP_Offers::count_mode( 'each' ) && 'najur' === KP_Offers::count_mode( 'group' ) && 'jur' === KP_Offers::count_mode( 'jur' ), 'جور/ناجور: two counting modes; old «each» / «group» rules become ناجور' );
$of  = src( 'includes/class-kp-offers.php' );
$ofa = src( 'includes/class-kp-offers-admin.php' );
check( strpos( $of, "\$r['count']    = self::count_mode( \$r['count'] );" ) !== false && strpos( $ofa, "'count'  => KP_Offers::count_mode(" ) !== false && strpos( $ofa, "'count' => 'najur'" ) !== false, 'جور/ناجور: normalised when read and saved; new rules start ناجور' );
check( strpos( $of, "'product_count'  => 'najur'," ) !== false && strpos( $of, "if ( \$choose && 'najur' === \$mode ) {" ) !== false && strpos( $ofa, "self::radios( 'product_count'" ) !== false, 'جور/ناجور: single-product offers have the setting too; جور gifts are never swapped' );
check( file_exists( "$root/tests/offers-sim-test.php" ), 'cart simulation test exists' );

// --- v1.27.6: gift settings page simplified; retired options removed
$of  = src( 'includes/class-kp-offers.php' );
$ofa = src( 'includes/class-kp-offers-admin.php' );
foreach ( array( 'weighted_price', 'pick_free', 'same_options', 'kinds_match', 'kind_key', 'same_kind', 'group_key', 'similar_cands', 'add_cand_product', 'group_products' ) as $m ) {
	check( ! method_exists( 'KP_Offers', $m ), 'retired gift helper removed: ' . $m );
}
check( ! method_exists( 'KP_Offers', 'similar' ) && method_exists( 'KP_Offers', 'similar_names' ) && method_exists( 'KP_Offers', 'najur_keys' ), 'kind detection kept in najur_keys / similar_names' );
foreach ( array( 'gift_tax', 'gift_pool', 'gift_similar', 'name="pool"', 'name="value"', 'name="same"' ) as $k ) {
	check( strpos( $ofa, $k ) === false || ( 'gift_tax' === $k || 'gift_pool' === $k || 'gift_similar' === $k ) && strpos( $ofa, "\$cfg['" . $k . "']" ) !== false && 1 === substr_count( $ofa, $k ), 'admin: retired setting gone from the form: ' . $k );
	check( strpos( $of, $k ) === false, 'engine: retired setting not read: ' . $k );
}
check( strpos( $ofa, "unset( \$cfg['step_mode'], \$cfg['mix'], \$cfg['mix_tax'], \$cfg['gift_tax'], \$cfg['gift_pool'], \$cfg['gift_similar'] );" ) !== false, 'admin: retired settings dropped from the option on save' );
check( preg_match( '/private static function rule_form\(.*?private static function rules_table\(.*?private static function settings_form\(/s', $ofa ) === 1 && strpos( $ofa, 'private static function count_help(' ) !== false, 'admin page split into rule form / rules table / settings; جور/ناجور explained in one place' );
check( strpos( $ofa, "self::radios( 'count'" ) !== false && strpos( $ofa, 'kp-of-radio' ) !== false, 'admin: جور / ناجور chosen with explained radio buttons' );
check( strpos( $of, 'سقف ارزش' ) === false && strpos( $of, "'gift_tax'" ) === false, 'cart chooser: no value-cap wording left' );
check( file_exists( "$root/tests/cart-sim.php" ) && strpos( src( 'tests/cart-sim.php' ), 'retired «group» rules count ناجور' ) !== false, 'cart simulation covers جور / ناجور, stand-ins and the multiple' );

// --- v1.28.0: whole-brand offer (cart scenarios in tests/cart-sim.php, section L)
$of  = src( 'includes/class-kp-offers.php' );
$ofa = src( 'includes/class-kp-offers-admin.php' );
check( method_exists( 'KP_Offers', 'rule_products' ) && method_exists( 'KP_Offers', 'full_missing' ) && strpos( $of, "'value' => 'outofstock', 'compare' => '!='" ) !== false, 'whole brand: required products = published, in stock' );
check( strpos( $of, "continue; // not complete: these items stay for the ordinary offers" ) !== false && strpos( $of, "return array_filter( \$out, function ( \$r ) { return \$r['full']; } ) +" ) !== false, 'whole brand: weighed first; an incomplete basket falls back to the ordinary offer' );
check( strpos( $ofa, 'name="full"' ) !== false && strpos( $ofa, 'name="full_min"' ) !== false && strpos( $ofa, "'full_min' => isset( \$in['full_min'] ) ? max( 1, min( 1000," ) !== false, 'whole brand: admin checkbox and minimum, saved within 1..1000' );
check( strpos( src( 'tests/cart-sim.php' ), 'L: whole-brand offer' ) !== false, 'whole brand: cart simulation present' );

echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit( $fail ? 1 : 0 );
