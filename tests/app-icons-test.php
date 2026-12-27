<?php
/**
 * Phone icons (v1.31.0) — run: php tests/app-icons-test.php  (the picture checks need GD)
 */
define( 'ABSPATH', '/' );
define( 'KP_URL', 'https://x.test/kp/' );
$root = dirname( __DIR__ );
$fail = 0;
function check( $ok, $name ) { global $fail; echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $name . "\n"; if ( ! $ok ) { $fail++; } }
$GLOBALS['opt'] = array();
$GLOBALS['att'] = array();
function get_option( $k, $d = false ) { return isset( $GLOBALS['opt'][ $k ] ) ? $GLOBALS['opt'][ $k ] : $d; }
function get_attached_file( $id ) { return isset( $GLOBALS['att'][ $id ] ) ? $GLOBALS['att'][ $id ] : false; }
class KP_App { static function cfg() { return array(); } }
require "$root/includes/class-kp-app-icons.php";

/* ready-made icons */
foreach ( array( 'kp-app-icon-180' => 180, 'kp-app-icon-192' => 192, 'kp-app-icon-512' => 512, 'kp-app-badge' => 96 ) as $f => $n ) {
	$i = @getimagesize( "$root/assets/$f.png" );
	check( $i && $n === $i[0] && $n === $i[1] && 'image/png' === $i['mime'], "assets/$f.png is a real {$n}×{$n} PNG" );
}
$m = KP_App_Icons::manifest_icons();
check( array( 'any192x192', 'any512x512', 'maskable192x192', 'maskable512x512' ) === array_map( function ( $i ) { return $i['purpose'] . $i['sizes']; }, $m ) && ! array_filter( $m, function ( $i ) { return 'image/png' !== $i['type'] || '.png' !== substr( $i['src'], -4 ); } ), 'manifest: 192 and 512, plain and maskable, PNG only' );

/* source and background */
$GLOBALS['opt']['site_icon'] = 5;
$GLOBALS['att']              = array( 5 => __FILE__, 7 => "$root/readme.txt" );
check( 'site' === KP_App_Icons::source( array( 'icon' => 0 ) )['from'] && 'app' === KP_App_Icons::source( array( 'icon' => 7 ) )['from'] && 'site' === KP_App_Icons::source( array( 'icon' => 99 ) )['from'], 'source: app icon, else site icon; a deleted picture falls back' );
$GLOBALS['opt'] = array();
check( 'default' === KP_App_Icons::source( array() )['from'], 'source: nothing set → ready-made icons' );
check( '#ffffff' === KP_App_Icons::background( array( 'icon_bg' => 'red' ) ) && '#00aa00' === KP_App_Icons::background( array( 'icon_bg' => '#00AA00' ) ), 'background: checked, white by default' );
check( array( 'a' ) === array_values( KP_App_Icons::drop_core_apple( array( 'a', '<link rel="apple-touch-icon" href="x">' ) ) ), 'the raw site icon is not offered to iPhone' );

/* pictures */
if ( function_exists( 'imagecreatetruecolor' ) ) {
	$t  = sys_get_temp_dir() . '/kpicon' . getmypid();
	$px = function ( $f, $x, $y ) { $i = imagecreatefrompng( $f ); return imagecolorsforindex( $i, imagecolorat( $i, $x, $y ) ); };
	$im = imagecreatetruecolor( 400, 300 );
	imagealphablending( $im, false );
	imagesavealpha( $im, true );
	imagefill( $im, 0, 0, imagecolorallocatealpha( $im, 0, 0, 0, 127 ) );
	imagefilledrectangle( $im, 20, 20, 219, 119, imagecolorallocate( $im, 255, 0, 0 ) ); // off-centre logo
	imagepng( $im, "$t-src.png" );
	check( KP_App_Icons::build( "$t-src.png", '#ffffff', "$t-a" ), 'transparent logo: built' );
	$ok = true;
	foreach ( KP_App_Icons::FILES as $k => $n ) {
		$i  = getimagesize( "$t-a-$k.png" );
		$ok = $ok && $n === $i[0] && $n === $i[1];
	}
	check( $ok, 'every file has exactly the size the manifest promises' );
	$c = $px( "$t-a-maskable-512.png", 0, 0 );
	$d = $px( "$t-a-apple-180.png", 2, 2 );
	check( array( 255, 255, 255, 0 ) === array_values( $c ) && array( 255, 255, 255, 0 ) === array_values( $d ), 'Android and iPhone icons: solid background, no transparency' );
	check( 127 === $px( "$t-a-any-512.png", 0, 0 )['alpha'], 'plain icon keeps the transparency' );
	$i   = imagecreatefrompng( "$t-a-maskable-512.png" );
	$far = 0;
	for ( $y = 0; $y < 512; $y += 2 ) {
		for ( $x = 0; $x < 512; $x += 2 ) {
			if ( ( imagecolorat( $i, $x, $y ) & 255 ) < 200 ) { $far = max( $far, hypot( $x - 256, $y - 256 ) ); }
		}
	}
	check( $far > 100 && $far <= 205, 'maskable: the logo is centred and inside the safe circle (radius ' . round( $far ) . ' of 205)' );
	$im = imagecreatetruecolor( 300, 300 );
	imagefill( $im, 0, 0, imagecolorallocate( $im, 0, 80, 160 ) );
	imagejpeg( $im, "$t-src.jpg", 95 );
	KP_App_Icons::build( "$t-src.jpg", '#ffffff', "$t-b" );
	$c = $px( "$t-b-maskable-192.png", 0, 0 );
	check( $c['blue'] > 150 && $c['red'] < 10, 'picture with its own background: that colour fills the icon' );
	check( ! KP_App_Icons::build( "$root/assets/kp-app-icon.svg", '#ffffff', "$t-c" ) && ! KP_App_Icons::build( __FILE__, '#ffffff', "$t-c" ), 'SVG or a broken file: refused, the ready-made icon is used' );
	array_map( 'unlink', glob( "$t-*" ) );
} else {
	echo "SKIP  picture checks (no GD)\n";
}

/* wiring */
$src = file_get_contents( "$root/includes/class-kp-app.php" );
check( false === strpos( $src, 'kp-app-icon.svg' ) && false !== strpos( $src, 'KP_App_Icons::manifest_icons()' ) && false !== strpos( $src, "'site_icon_meta_tags'" ), 'app: no SVG icon left; manifest and iPhone tag use the PNG files' );
check( 2 === substr_count( $src, 'badge: BADGE' ), 'notifications use the one-colour badge' );

echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit( $fail ? 1 : 0 );
