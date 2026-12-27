<?php
/**
 * App and alerts (v1.29.0) — run: php tests/app-test.php
 * Pure parts of KP_App: settings, cheque alerts, announcements, unread count; plus wiring checks.
 */
define( 'ABSPATH', '/' );
define( 'KP_ROLE', 'kp_colleague' );
$root = dirname( __DIR__ );
$fail = 0;
function check( $ok, $name ) { global $fail; echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $name . "\n"; if ( ! $ok ) { $fail++; } }
function wp_strip_all_tags( $s ) { return strip_tags( $s ); }
function get_option( $k, $d = false ) { return $d; }
function wp_parse_args( $a, $d ) { return array_merge( $d, (array) $a ); }
class KP_Auth { static function normalize_digits( $s ) { return strtr( $s, array( '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9' ) ); } }
require "$root/includes/class-kp-jalali.php";
require "$root/includes/class-kp-app.php";

/* settings */
$s = KP_App::sanitize( array( 'enabled' => 1, 'name' => '<b>کوشا</b>', 'short' => 'یک نام خیلی خیلی بلند', 'color' => '#ABCDEF', 'prompt_aud' => 'hacker', 'prompt_after' => 99, 'snooze' => 0, 'cheque_days' => 'x' ), array( 'notices' => array( 'a1' => array( 'title' => 't' ) ) ) );
check( 1 === $s['enabled'] && 'کوشا' === $s['name'] && 12 === mb_strlen( $s['short'] ) && '#abcdef' === $s['color'], 'settings: tags stripped, short name cut to 12, colour lower-cased' );
check( 'all' === $s['prompt_aud'] && 20 === $s['prompt_after'] && 1 === $s['snooze'] && 7 === $s['cheque_days'] && 0 === $s['prompt'] && 0 === $s['bell'], 'settings: unknown audience → all; numbers clamped; junk → default; unticked boxes off' );
check( isset( $s['notices']['a1'] ), 'settings: saving settings keeps the announcements' );
check( '' === KP_App::sanitize( array( 'color' => 'red' ), array() )['color'], 'settings: invalid colour → follows the login page colour' );

/* cheque alerts, today = 2026-12-16 */
$rows = array(
	array( 'id' => 1, 'order_id' => 4521, 'amount' => 12000000, 'due_date' => '2026-12-14', 'status' => 'deposited' ),
	array( 'id' => 2, 'order_id' => 4602, 'amount' => 8500000, 'due_date' => '2026-12-21', 'status' => 'confirmed' ),
	array( 'id' => 3, 'order_id' => 4700, 'amount' => 5000000, 'due_date' => '2027-02-01', 'status' => 'pending' ),
	array( 'id' => 4, 'order_id' => 0, 'amount' => 3000000, 'due_date' => '2026-11-01', 'status' => 'bounced' ),
	array( 'id' => 5, 'order_id' => 1, 'amount' => 1000000, 'due_date' => '2026-12-10', 'status' => 'cleared' ),
	array( 'id' => 6, 'order_id' => 2, 'amount' => 1000000, 'due_date' => '2027-01-30', 'status' => 'received' ),
	array( 'id' => 7, 'order_id' => 3, 'amount' => 1000000, 'due_date' => '2026-12-16', 'status' => 'received' ),
);
$a = KP_App::cheque_alerts( $rows, '2026-12-16', 7 );
check( isset( $a['chq1o'] ) && 'danger' === $a['chq1o'][0] && false !== strpos( $a['chq1o'][2], '۲ روز پیش' ), 'cheque past due and not cleared → urgent, «۲ روز پیش»' );
check( isset( $a['chq2d2026-12-21'] ) && 'warn' === $a['chq2d2026-12-21'][0] && false !== strpos( $a['chq2d2026-12-21'][2], '۵ روز دیگر' ), 'cheque due in 5 days (window 7) → reminder' );
check( isset( $a['chq3p'] ) && ! isset( $a['chq3d2027-02-01'] ), 'cheque not delivered → «چک تحویل نشده», no due reminder yet' );
check( isset( $a['chq4b'] ) && 'danger' === $a['chq4b'][0] && ! isset( $a['chq4o'] ), 'bounced cheque → one urgent alert' );
check( ! array_filter( array_keys( $a ), function ( $k ) { return 0 === strpos( $k, 'chq5' ) || 0 === strpos( $k, 'chq6' ); } ), 'cleared and far-off cheques give no alert' );
check( isset( $a['chq7d2026-12-16'] ) && 'سررسید چک امروز است' === $a['chq7d2026-12-16'][1], 'due today → «سررسید چک امروز است»' );
check( 5 === count( $a ), 'seven cheques → five alerts' );

/* announcements */
$n = array( 'title' => 'جشنواره', 'aud' => 'colleague', 'start' => '2026-12-01', 'end' => '2026-12-31' );
check( KP_App::notice_live( $n, '2026-12-16', array( 'user', 'colleague' ) ) && ! KP_App::notice_live( $n, '2026-12-16', array( 'user' ) ), 'announcement for colleagues: shown to colleagues only' );
check( ! KP_App::notice_live( $n, '2027-01-01', array( 'user', 'colleague' ) ) && ! KP_App::notice_live( $n, '2026-11-30', array( 'user', 'colleague' ) ), 'announcement outside its dates hidden' );
check( KP_App::notice_live( array( 'title' => 'x', 'aud' => 'all' ), '2026-12-16', array( 'user' ) ) && ! KP_App::notice_live( array( 'title' => '' ), '2026-12-16', array( 'user' ) ), 'announcement for all; empty title never shown' );

/* unread */
check( 2 === KP_App::unread( array( 'a' => 1, 'b' => 1, 'c' => 1 ), array( 'a', 'z' ) ) && 0 === KP_App::unread( array(), array( 'a' ) ), 'unread = alerts not yet seen' );

/* wiring */
$src = file_get_contents( "$root/includes/class-kp-app.php" );
$js  = file_get_contents( "$root/assets/kp-app.js" );
check( false !== strpos( file_get_contents( "$root/koushaplus-login-pricing.php" ), "'KP_App'," ), 'module registered' );
check( false !== strpos( $src, "header( 'Service-Worker-Allowed: /' );" ) && false !== strpos( $src, "e.request.mode !== 'navigate'" ) && false === strpos( $src, 'cache.put(e.request' ), 'service worker: scope /, only an offline page — pages are never cached' );
check( false !== strpos( $src, "check_ajax_referer( 'kp_app', 'nonce' )" ) && false !== strpos( $src, "if ( ! is_user_logged_in() ) {\n\t\t\twp_send_json_error( null, 401 );" ), 'ajax: alerts only for the logged-in user; marking read needs a nonce' );
check( false !== strpos( $src, 'is_checkout() || is_cart()' ), 'install prompt never on cart / checkout' );
check( false !== strpos( $js, "'beforeinstallprompt'" ) && false !== strpos( $js, 'kp-app-install__ios' ) && false !== strpos( $js, "store.set('snooze'" ), 'install: one-tap on Android / desktop, steps on iPhone, «بعداً» snoozes' );
check( false !== strpos( $js, 'periodicSync' ) && false !== strpos( $js, 'setAppBadge' ) && false !== strpos( $src, "addEventListener('notificationclick'" ), 'notifications: periodic sync, icon badge, tap opens the alert' );
check( false !== strpos( $js, 'esc(a.title)' ) && false !== strpos( $js, 'esc(a.url)' ), 'alert panel escapes every text' );
check( false !== strpos( $src, 'handle_notice_delete' ) && false !== strpos( $src, "check_admin_referer( 'kp_app_notice_del_' . \$id )" ), 'admin: announcement delete checks its nonce' );

echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit( $fail ? 1 : 0 );
