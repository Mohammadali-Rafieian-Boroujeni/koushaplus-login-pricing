<?php
/**
 * KP_Activity pure helpers + structure — run: php tests/activity-test.php
 */
define( 'ABSPATH', '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
$root = dirname( __DIR__ );
$fail = 0;
function check( $ok, $name ) { global $fail; echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $name . "\n"; if ( ! $ok ) { $fail++; } }
require_once "$root/includes/class-kp-jalali.php";
require_once "$root/includes/class-kp-activity.php";

$now = 1800000000;
check( '—' === KP_Activity::ago( 0, $now ), 'ago: never seen' );
check( 'همین الان' === KP_Activity::ago( $now - 30, $now ), 'ago: under a minute' );
check( '۵ دقیقه پیش' === KP_Activity::ago( $now - 300, $now ), 'ago: minutes' );
check( '۳ ساعت پیش' === KP_Activity::ago( $now - 3 * 3600, $now ), 'ago: hours' );
check( '۲ روز پیش' === KP_Activity::ago( $now - 2 * 86400 - 5, $now ), 'ago: days' );
check( 'همین الان' === KP_Activity::ago( $now + 100, $now ), 'ago: clock skew never negative' );

check( 'fresh' === KP_Activity::cart_bucket( $now - 600, $now ), 'cart: fresh under an hour' );
check( 'waiting' === KP_Activity::cart_bucket( $now - 5 * 3600, $now ), 'cart: waiting' );
check( 'abandoned' === KP_Activity::cart_bucket( $now - 25 * 3600, $now ), 'cart: abandoned after 24h' );
check( 'abandoned' === KP_Activity::cart_bucket( 0, $now ), 'cart: unknown time counts as abandoned' );
check( 'waiting' === KP_Activity::cart_bucket( $now - 25 * 3600, $now, 48 ), 'cart: threshold configurable' );

$s = KP_Activity::cart_summary( array(
	'a' => array( 'product_id' => 10, 'variation_id' => 0, 'quantity' => 2, 'line_total' => 200000, 'line_tax' => 18000 ),
	'b' => array( 'product_id' => 11, 'variation_id' => 15, 'quantity' => 3, 'line_total' => 90000 ),
	'c' => 'junk',
	'd' => array( 'quantity' => 1 ),
) );
check( 2 === $s['lines'] && 5.0 === (float) $s['qty'], 'cart summary: lines and quantity, junk rows skipped' );
check( 308000.0 === $s['value'], 'cart summary: value includes tax' );
check( 15 === $s['items'][1]['id'], 'cart summary: variation id used for the item' );
check( 0 === KP_Activity::cart_summary( null )['lines'], 'cart summary: empty / missing cart' );

$src = file_get_contents( "$root/includes/class-kp-activity.php" );
check( preg_match( '/function handle_logout.*?manage_woocommerce.*?check_admin_referer\( \'kp_activity_logout_\' \. \$uid \).*?is_staff/s', $src ) === 1, 'logout action: capability + nonce, never staff' );
check( preg_match( '/function track\(\).*?tracked\( \$uid \).*?MINUTE_IN_SECONDS/s', $src ) === 1, 'tracking: customers only, throttled' );
check( preg_match( '/function on_login.*?is_staff/s', $src ) === 1, 'login tracking skips staff' );
check( strpos( file_get_contents( "$root/includes/class-kp-auth.php" ), 'KP_Activity::mark_sms_login();' ) !== false, 'SMS login recorded as sms' );
check( (bool) preg_match( "/function modules\(\).*?'KP_Activity',/s", file_get_contents( "$root/koushaplus-login-pricing.php" ) ), 'activity module is started' );

echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit( $fail ? 1 : 0 );
