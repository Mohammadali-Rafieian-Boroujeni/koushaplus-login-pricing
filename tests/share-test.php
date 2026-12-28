<?php
/**
 * Share button and light link-preview image (v1.33.0) — run: php tests/share-test.php  (needs GD)
 * Optional: php tests/share-test.php photo.png  also prints what a real photo becomes.
 */
define( 'ABSPATH', '/' );
define( 'DAY_IN_SECONDS', 86400 );
$root = dirname( __DIR__ );
$tmp  = str_replace( '\\', '/', sys_get_temp_dir() ) . '/kpshare' . getmypid();
$fail = 0;
$tr   = array();
$prod = true;
function check( $ok, $name ) { global $fail; echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $name . "\n"; if ( ! $ok ) { $fail++; } }
function wp_upload_dir() { return array( 'basedir' => $GLOBALS['tmp'], 'baseurl' => 'http://x.test/up' ); }
function wp_mkdir_p( $d ) { return is_dir( $d ) || mkdir( $d, 0777, true ); }
function set_url_scheme( $u ) { return str_replace( 'http://', 'https://', $u ); }
function get_transient( $k ) { return isset( $GLOBALS['tr'][ $k ] ) ? $GLOBALS['tr'][ $k ] : false; }
function set_transient( $k, $v ) { $GLOBALS['tr'][ $k ] = $v; }
function is_product() { return $GLOBALS['prod']; }
require "$root/includes/class-kp-share.php";

if ( ! function_exists( 'imagecreatetruecolor' ) ) { echo "SKIP  no GD\n"; exit( 0 ); }
mkdir( $tmp );
$im = imagecreatetruecolor( 1000, 500 );
imagealphablending( $im, false );
imagesavealpha( $im, true );
mt_srand( 1 );
for ( $x = 0; $x < 1000; $x++ ) { for ( $y = 0; $y < 500; $y++ ) { imagesetpixel( $im, $x, $y, $x < 200 ? 127 << 24 : mt_rand( 0, 0xffffff ) ); } }
imagepng( $im, "$tmp/کالا.png" );
imagepng( imagecreatetruecolor( 50, 50 ), "$tmp/small.png" );
file_put_contents( "$tmp/broken.png", str_repeat( 'x', 300000 ) );

$in  = array( 'url' => 'https://x.test/up/کالا.png', 'width' => 1000, 'height' => 500, 'type' => 'image/png', 'id' => 7 );
$out = KP_Share::light( $in );
$f   = $tmp . '/kp-share/' . basename( $out['url'] );
check( 0 === strpos( $out['url'], 'https://x.test/up/kp-share/' ) && is_file( $f ), 'heavy photo with a Persian name: light file made, https address' );
$s = getimagesize( $f );
check( 800 === $s[0] && 400 === $s[1] && 'image/jpeg' === $s['mime'] && 800 === $out['width'] && 400 === $out['height'] && 'image/jpeg' === $out['type'] && 7 === $out['id'], 'JPEG, 800 px, proportions kept, tags match the file' );
check( ( imagecolorat( imagecreatefromjpeg( $f ), 40, 200 ) & 255 ) > 245, 'transparent part is white, not black' );
$t = filemtime( $f ); touch( $f, $t - 100 ); clearstatcache();
$enc = KP_Share::light( array( 'url' => 'https://x.test/up/' . rawurlencode( 'کالا.png' ) ) + $in );
check( KP_Share::light( $in ) === $out && filemtime( $f ) === $t - 100, 'second view: same file, not built again' );
check( 'image/jpeg' === $enc['type'], 'percent-encoded address works too' );
touch( "$tmp/کالا.png", time() - 5000 ); clearstatcache();
check( KP_Share::light( $in )['url'] !== $out['url'], 'photo replaced: new address, so chat apps fetch it again' );
foreach ( array( 'small.png' => 'light photo', 'none.png' => 'missing file', '../x.png' => 'path outside uploads' ) as $n => $l ) {
	$i = array( 'url' => "https://x.test/up/$n" );
	check( KP_Share::light( $i ) === $i, "$l: left as it is" );
}
$i = array( 'url' => 'https://cdn.test/a.png' );
check( KP_Share::light( $i ) === $i, 'image on another site: left as it is' );
$i = array( 'url' => 'https://x.test/up/broken.png' );
check( KP_Share::light( $i ) === $i && 1 === count( $tr ) && ! glob( "$tmp/kp-share/*.tmp" ), 'broken file: original stays, failure remembered, no leftovers' );

$p = (object) array( 'open_graph_images' => array( 'k' => $in ) );
check( 'image/jpeg' === KP_Share::presentation( $p )->open_graph_images['k']['type'], 'Yoast data: image swapped' );
$prod = false;
$p    = (object) array( 'open_graph_images' => array( $in ) );
check( KP_Share::presentation( $p )->open_graph_images === array( $in ), 'other pages: not touched' );

if ( isset( $argv[1] ) ) {
	copy( $argv[1], "$tmp/real.png" );
	$m = microtime( true );
	$r = KP_Share::light( array( 'url' => 'https://x.test/up/real.png' ) );
	$g = $tmp . '/kp-share/' . basename( $r['url'] );
	printf( "real photo: %d → %d bytes, %d×%d, %.2f s\n", filesize( $argv[1] ), filesize( $g ), $r['width'], $r['height'], microtime( true ) - $m );
	copy( $g, $argv[1] . '.light.jpg' );
}
array_map( 'unlink', array_merge( glob( "$tmp/kp-share/*" ), glob( "$tmp/*.png" ) ) );
rmdir( "$tmp/kp-share" );
rmdir( $tmp );
echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit( $fail ? 1 : 0 );
