<?php
/**
 * Cart simulation of the gift engine (KP_Offers::compute) with WooCommerce stubs.
 * Run: php tests/offers-sim-test.php
 * Scenarios: جور / ناجور group rules (Hotsa pancake + cream, shampoo with unequal prices).
 */
define( 'ABSPATH', '/' );
define( 'KP_ROLE', 'kp_colleague' );
$root = dirname( __DIR__ );
$fail = 0;
function check( $ok, $name ) { global $fail; echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $name . "\n"; if ( ! $ok ) { $fail++; } }

/* ---------- WordPress / WooCommerce stubs ---------- */
$GLOBALS['kp_opt']   = array();
$GLOBALS['kp_terms'] = array(); // product id => taxonomy => term ids
$GLOBALS['kp_prod']  = array(); // id => SimProduct
function get_option( $k, $d = false ) { return 'kp_offers' === $k ? $GLOBALS['kp_opt'] : ( 'default_product_cat' === $k ? 15 : $d ); }
function wp_parse_args( $a, $d ) { return array_merge( $d, (array) $a ); }
function current_time( $f ) { return gmdate( 'Y-m-d' === $f ? 'Y-m-d' : 'Y-m-d H:i:s' ); }
function apply_filters( $h, $v ) { return $v; }
function taxonomy_exists( $t ) { return in_array( $t, array( 'product_brand', 'product_cat' ), true ); }
function is_wp_error( $x ) { return false; }
function wp_get_post_terms( $pid, $tax, $a = array() ) { return isset( $GLOBALS['kp_terms'][ $pid ][ $tax ] ) ? $GLOBALS['kp_terms'][ $pid ][ $tax ] : array(); }
function has_term( $terms, $tax, $pid ) { return (bool) array_intersect( (array) $terms, wp_get_post_terms( $pid, $tax ) ); }
function get_term( $id, $tax ) { return (object) array( 'name' => $tax . '#' . $id, 'parent' => 0 ); }
function wc_get_product( $id ) { return isset( $GLOBALS['kp_prod'][ $id ] ) ? $GLOBALS['kp_prod'][ $id ] : null; }
function wc_get_price_decimals() { return 0; }
function WC() { static $w; if ( ! $w ) { $w = new stdClass(); $w->session = null; } return $w; }
class KP_Pricing { public static function is_colleague() { return true; } }
class KP_Auth { public static function normalize_digits( $s ) { return str_replace( array( '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹' ), range( 0, 9 ), (string) $s ); } }
class KP_Jalali { public static function fa( $s ) { return (string) $s; } public static function from_ymd( $s ) { return $s; } }

class SimProduct {
	public $id, $parent, $name, $price, $meta;
	public function __construct( $id, $name, $price, $parent = 0, $meta = array() ) { $this->id = $id; $this->name = $name; $this->price = $price; $this->parent = $parent; $this->meta = $meta; $GLOBALS['kp_prod'][ $id ] = $this; }
	public function get_id() { return $this->id; }
	public function get_parent_id() { return $this->parent; }
	public function is_type( $t ) { return 'variation' === $t ? (bool) $this->parent : 'simple' === $t && ! $this->parent; }
	public function get_name() { return $this->name; }
	public function get_price() { return $this->price; }
	public function get_meta( $k, $s = true ) { return isset( $this->meta[ $k ] ) ? $this->meta[ $k ] : ''; }
}
class SimCart {
	public $items = array();
	public function add( $p, $qty ) {
		$this->items[ 'k' . $p->get_id() ] = array( 'data' => $p, 'quantity' => $qty, 'product_id' => $p->parent ? $p->parent : $p->id, 'variation_id' => $p->parent ? $p->id : 0, 'variation' => array() );
		return $this;
	}
	public function get_cart() { return $this->items; }
}
require "$root/includes/class-kp-offers.php";

function terms( $pid, $brand, $cat ) { $GLOBALS['kp_terms'][ $pid ] = array( 'product_brand' => array( $brand ), 'product_cat' => array( $cat ) ); }
function rule( $count, $tiers = array( array( 12, 1 ) ) ) {
	$GLOBALS['kp_opt'] = array( 'gift_choose' => 1, 'product_aud' => 'colleague', 'rules' => array( 'r1' => array( 'active' => 1, 'tax' => 'product_brand', 'terms' => array( 7 ), 'tiers' => $tiers, 'repeat' => 1, 'count' => $count ) ) );
}
/** Gifts of a compute() result as "product name × qty" sorted. */
function gifts( $res ) {
	$o = array();
	foreach ( $res['free'] as $f ) {
		$o[] = wc_get_product( $f['variation_id'] ? $f['variation_id'] : $f['product_id'] )->get_name() . ' x' . $f['qty'];
	}
	sort( $o );
	return $o;
}

/* ---------- catalogue: brand 7 = Hotsa, cat 40 = makeup, 50 = hair ---------- */
new SimProduct( 100, 'پنکیک هوتسا', 0 );          // variable parent
new SimProduct( 101, 'پنکیک هوتسا - 01', 90000, 100 );
new SimProduct( 102, 'پنکیک هوتسا - 02', 90000, 100 );
new SimProduct( 200, 'کرم پودر هوتسا', 0 );       // variable parent
new SimProduct( 201, 'کرم پودر هوتسا - 1', 150000, 200 );
new SimProduct( 202, 'کرم پودر هوتسا - 2', 150000, 200 );
new SimProduct( 203, 'کرم پودر هوتسا - 3', 150000, 200 );
new SimProduct( 301, 'شامپو سر هوتسا مو چرب ۴۰۰ میل', 120000 );
new SimProduct( 302, 'شامپو سر هوتسا مو خشک ۴۰۰ میل', 135000 );
foreach ( array( 100, 200 ) as $p ) { terms( $p, 7, 40 ); }
foreach ( array( 301, 302 ) as $p ) { terms( $p, 7, 50 ); }

// 1) ناجور: 12 assorted pancakes + 12 assorted creams -> one pancake AND one cream, not two pancakes.
rule( 'najur' );
$cart = ( new SimCart() )->add( wc_get_product( 101 ), 7 )->add( wc_get_product( 102 ), 5 )->add( wc_get_product( 201 ), 4 )->add( wc_get_product( 202 ), 4 )->add( wc_get_product( 203 ), 4 );
$g    = gifts( KP_Offers::compute( $cart ) );
check( 2 === count( $g ) && 1 === count( preg_grep( '/^پنکیک/u', $g ) ) && 1 === count( preg_grep( '/^کرم پودر/u', $g ) ), 'ناجور: 12 pancakes + 12 creams -> 1 pancake + 1 cream (' . implode( ', ', $g ) . ')' );

// 2) ناجور: 11 creams + 13 pancakes -> only the pancakes earn; creams do not borrow from pancakes.
$cart = ( new SimCart() )->add( wc_get_product( 101 ), 13 )->add( wc_get_product( 201 ), 6 )->add( wc_get_product( 202 ), 5 );
$g    = gifts( KP_Offers::compute( $cart ) );
check( array( 'پنکیک هوتسا - 01 x1' ) === $g, 'ناجور: kinds never add up across products (' . implode( ', ', $g ) . ')' );

// 3) ناجور: shampoos with different prices add up; the gift is the cheaper one.
$cart = ( new SimCart() )->add( wc_get_product( 301 ), 5 )->add( wc_get_product( 302 ), 7 );
$g    = gifts( KP_Offers::compute( $cart ) );
check( array( 'شامپو سر هوتسا مو چرب ۴۰۰ میل x1' ) === $g, 'ناجور: unequal shampoo prices -> gift from the lower price (' . implode( ', ', $g ) . ')' );

// 4) جور: 7 + 5 of two pancake colours -> nothing; 12 of colour 01 -> one colour 01.
rule( 'jur' );
$cart = ( new SimCart() )->add( wc_get_product( 101 ), 7 )->add( wc_get_product( 102 ), 5 );
check( array() === gifts( KP_Offers::compute( $cart ) ), 'جور: assorted colours do not add up' );
$cart = ( new SimCart() )->add( wc_get_product( 101 ), 12 )->add( wc_get_product( 202 ), 12 )->add( wc_get_product( 203 ), 3 );
$g    = gifts( KP_Offers::compute( $cart ) );
check( array( 'پنکیک هوتسا - 01 x1', 'کرم پودر هوتسا - 2 x1' ) === $g, 'جور: each colour reaching 12 gets one of itself (' . implode( ', ', $g ) . ')' );

// 5) جور with repeat: 24 of one cream -> 2 of the same cream.
$cart = ( new SimCart() )->add( wc_get_product( 201 ), 24 );
check( array( 'کرم پودر هوتسا - 1 x2' ) === gifts( KP_Offers::compute( $cart ) ), 'جور: 24 -> 2 of the same item' );

// 6) An old rule saved as «each» behaves as ناجور.
rule( 'each' );
$cart = ( new SimCart() )->add( wc_get_product( 101 ), 7 )->add( wc_get_product( 102 ), 5 );
check( 1 === count( gifts( KP_Offers::compute( $cart ) ) ), 'old «each» rules count as ناجور' );

// 7) ناجور: similar names in different categories stay apart (foundation ≠ hand cream).
rule( 'najur' );
new SimProduct( 401, 'کرم پودر هوتسا', 150000 );
new SimProduct( 402, 'کرم دست هوتسا', 60000 );
terms( 401, 7, 40 );
terms( 402, 7, 60 );
$cart = ( new SimCart() )->add( wc_get_product( 401 ), 6 )->add( wc_get_product( 402 ), 6 );
check( array() === gifts( KP_Offers::compute( $cart ) ), 'ناجور: «کرم پودر» and «کرم دست» (other category) do not add up' );
$k = KP_Offers::najur_keys( array(
	'a' => array( 'family' => '', 'base' => 1, 'name' => 'کرم پودر هوتسا', 'brand' => array( 7 ), 'cat' => array( 40 ) ),
	'b' => array( 'family' => '', 'base' => 2, 'name' => 'کرم پودر هوتسا شماره ۲', 'brand' => array( 7 ), 'cat' => array( 40 ) ),
	'c' => array( 'family' => '', 'base' => 3, 'name' => 'پنکیک هوتسا', 'brand' => array( 7 ), 'cat' => array( 40 ) ),
	'd' => array( 'family' => 'ست', 'base' => 4, 'name' => 'رژ لب', 'brand' => array( 7 ), 'cat' => array( 40 ) ),
	'e' => array( 'family' => 'ست', 'base' => 5, 'name' => 'مداد لب', 'brand' => array( 7 ), 'cat' => array( 40 ) ),
) );
check( $k['a'] === $k['b'] && 'n:1' === $k['a'] && $k['c'] !== $k['a'] && 'f:ست' === $k['d'] && $k['d'] === $k['e'], 'najur keys: similar names join, other types apart, gift family joins regardless of name' );

// 8) Single-product offer (tiers on the product): ناجور pools colours, جور does not.
$GLOBALS['kp_prod'][100]->meta = array( '_kp_offer_tiers' => '12:1' );
$GLOBALS['kp_opt'] = array( 'gift_choose' => 1, 'product_aud' => 'colleague', 'product_count' => 'najur', 'rules' => array() );
$cart = ( new SimCart() )->add( wc_get_product( 101 ), 7 )->add( wc_get_product( 102 ), 5 );
check( 1 === count( gifts( KP_Offers::compute( $cart ) ) ), 'تک‌کالا ناجور: 7 + 5 colours -> 1 gift' );
$GLOBALS['kp_opt']['product_count'] = 'jur';
check( array() === gifts( KP_Offers::compute( $cart ) ), 'تک‌کالا جور: 7 + 5 colours -> nothing' );
$cart = ( new SimCart() )->add( wc_get_product( 102 ), 12 );
check( array( 'پنکیک هوتسا - 02 x1' ) === gifts( KP_Offers::compute( $cart ) ), 'تک‌کالا جور: 12 of colour 02 -> colour 02' );

echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit( $fail ? 1 : 0 );
