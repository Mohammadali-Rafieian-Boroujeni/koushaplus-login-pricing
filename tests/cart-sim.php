<?php
/**
 * Cart simulation — run: php tests/cart-sim.php
 * Runs the real KP_Offers::compute() / sync() against a stubbed WooCommerce cart with
 * realistic products: Glama brand rule 4:1, 8:3 and Tiamo brand rule 4:1.
 */
define( 'ABSPATH', '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'KP_ROLE', 'kp_colleague' );
$root = dirname( __DIR__ );
$fail = 0;
function check( $ok, $name ) { global $fail; echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $name . "\n"; if ( ! $ok ) { $fail++; } }

/* ---------- minimal WordPress / WooCommerce stubs ---------- */
$GLOBALS['opts']    = array();
$GLOBALS['session'] = array();
$GLOBALS['terms']   = array(); // product id => brand term ids
$GLOBALS['catalog'] = array();
function wp_parse_args( $a, $d ) { return array_merge( $d, (array) $a ); }
function get_option( $k, $d = false ) { return isset( $GLOBALS['opts'][ $k ] ) ? $GLOBALS['opts'][ $k ] : $d; }
function apply_filters( $h, $v ) { return $v; }
function taxonomy_exists( $t ) { return 'product_brand' === $t; }
function current_time( $f ) { return '2026-11-22'; }
function wc_get_price_decimals() { return 0; }
function is_user_logged_in() { return true; }
function wp_get_current_user() { return (object) array( 'roles' => array( KP_ROLE ) ); }
function has_term( $ids, $tax, $pid ) { return (bool) array_intersect( (array) $ids, isset( $GLOBALS['terms'][ $pid ] ) ? $GLOBALS['terms'][ $pid ] : array() ); }
function wp_get_post_terms( $pid, $tax, $a ) { return isset( $GLOBALS['terms'][ $pid ] ) ? $GLOBALS['terms'][ $pid ] : array(); }
function get_term( $id, $tax ) { return (object) array( 'name' => 7 === $id ? 'گلاما' : 'تیامو', 'parent' => 0 ); }
function is_wp_error( $x ) { return false; }
function get_the_title( $id ) { return 'P' . $id; }
function get_transient( $k ) { return false; }
function set_transient( $k, $v, $t ) { return true; }
function wp_json_encode( $v ) { return json_encode( $v ); }
function get_posts( $a ) {
	$term = $a['tax_query'][0]['terms'];
	return array_keys( array_filter( $GLOBALS['terms'], function ( $t ) use ( $term ) { return (bool) array_intersect( $t, $term ); } ) );
}
function wc_get_product( $id ) { return isset( $GLOBALS['catalog'][ $id ] ) ? $GLOBALS['catalog'][ $id ] : null; }
function is_admin() { return false; }
function wp_doing_ajax() { return true; }
function wp_list_pluck( $a, $k ) { return array_map( function ( $x ) use ( $k ) { return $x[ $k ]; }, $a ); }
if ( ! function_exists( 'mb_strlen' ) ) { function mb_strlen( $s ) { return preg_match_all( '/./us', (string) $s ); } }

class P {
	public $id, $name, $price, $meta = array(), $stock = null;
	function __construct( $id, $name, $price ) { $this->id = $id; $this->name = $name; $this->price = $price; }
	function get_id() { return $this->id; }
	function get_name() { return $this->name; }
	function get_price( $c = 'view' ) { return $this->price; }
	function is_type( $t ) { return 'simple' === $t; }
	function get_parent_id() { return 0; }
	function get_meta( $k, $s = true ) { return isset( $this->meta[ $k ] ) ? $this->meta[ $k ] : ''; }
	function is_purchasable() { return true; }
	function managing_stock() { return null !== $this->stock; }
	function backorders_allowed() { return null === $this->stock; }
	function is_in_stock() { return null === $this->stock || $this->stock > 0; }
	function get_stock_quantity() { return $this->stock; }
}
class Session {
	function get( $k, $d = null ) { return isset( $GLOBALS['session'][ $k ] ) ? $GLOBALS['session'][ $k ] : $d; }
	function set( $k, $v ) { $GLOBALS['session'][ $k ] = $v; }
}
class Cart {
	public $cart_contents = array();
	function get_cart() { return $this->cart_contents; }
	function add( $p, $q ) { $this->cart_contents[ 'k' . $p->id ] = array( 'product_id' => $p->id, 'variation_id' => 0, 'variation' => array(), 'quantity' => $q, 'data' => $p ); }
	function add_to_cart( $pid, $q, $vid, $var, $data ) {
		$key = 'f' . substr( md5( $pid . json_encode( $data ) ), 0, 6 );
		$this->cart_contents[ $key ] = array_merge( array( 'product_id' => $pid, 'variation_id' => $vid, 'variation' => $var, 'quantity' => $q, 'data' => wc_get_product( $pid ) ), $data );
		return $key;
	}
}
class WCStub { public $session, $cart; }
$GLOBALS['wc'] = new WCStub();
$GLOBALS['wc']->session = new Session();
function WC() { return $GLOBALS['wc']; }

class KP_Pricing { static function is_colleague() { return true; } }
require "$root/includes/class-kp-auth.php";
require "$root/includes/class-kp-jalali.php";
require "$root/includes/class-kp-offers.php";

/* ---------- catalog ---------- */
$items = array(
	1 => array( 'ژل آبرسان و ضدجوش گلاما پلاس ۵۰ میلی‌لیتر', 1265000, 7 ),
	2 => array( 'ژل آبرسان ۲۴ ساعته گلاما پلاس ۵۰ میلی‌لیتر', 1265000, 7 ),
	3 => array( 'کرم سفت‌کننده پوست چهره گلاما ۵۰ میلی‌لیتر', 1265000, 7 ),
	4 => array( 'رژ لب مات تیامو شماره ۱۲', 300000, 8 ),
	5 => array( 'رژ لب مات تیامو شماره ۱۵', 300000, 8 ),
	6 => array( 'پنکیک تیامو شماره ۲', 250000, 8 ),
	7 => array( 'شامپو موی سر گلاما ضد ریزش', 400000, 7 ),
	8 => array( 'شامپو موی سر گلاما موهای چرب', 380000, 7 ),
	9 => array( 'شامپو بدن گلاما', 200000, 7 ),
);
$P = array();
foreach ( $items as $id => $x ) {
	$P[ $id ]                  = new P( $id, $x[0], $x[1] );
	$GLOBALS['catalog'][ $id ] = $P[ $id ];
	$GLOBALS['terms'][ $id ]   = array( $x[2] );
}
$rule = function ( $term, $tiers ) {
	return array( 'title' => '', 'active' => 1, 'tax' => 'product_brand', 'terms' => array( $term ), 'tiers' => $tiers, 'repeat' => 1, 'pool' => 'group', 'value' => 'avg', 'aud' => 'colleague', 'start' => '', 'end' => '' );
};
$GLOBALS['opts']['kp_offers'] = array( 'rules' => array(
	'r1' => $rule( 7, array( array( 4, 1 ), array( 8, 3 ) ) ), // saved before v1.7.2: no 'count' key
	'r2' => $rule( 8, array( array( 4, 1 ) ) ),
) );
$cart     = new Cart();
WC()->cart = $cart;
$fresh = function () use ( $cart ) { $cart->cart_contents = array(); WC()->session->set( 'kp_gift_alloc', array() ); };

/* ---------- A: Glama Plus gels 4 + 8 ---------- */
$fresh();
$cart->add( $P[1], 4 );
$cart->add( $P[2], 8 );
$res = KP_Offers::compute( $cart );
check( 1 === $res['free']['g:r1:1']['qty'] && 'k1' === $res['free']['g:r1:1']['parent'] && 1 === $res['free']['g:r1:1']['product_id'], 'gel A × 4 -> 1 gift of gel A, attached to gel A' );
check( 3 === $res['free']['g:r1:2']['qty'] && 'k2' === $res['free']['g:r1:2']['parent'] && 2 === $res['free']['g:r1:2']['product_id'], 'gel B × 8 -> 3 gifts of gel B, attached to gel B' );
check( array_keys( $res['alloc']['gr1_2']['options'] ) == array( 1, 2 ), 'gel B can swap only with Glama Plus gels (no cream, no shampoo)' );
check( 'gr1_1' === $res['line']['k1']['arid'] && 1 === $res['line']['k1']['n'], 'chip under gel A: 1 gift + chooser' );

/* ---------- B: customer splits gel B's 3 gifts: 2 × gel A + 1 × gel B ---------- */
WC()->session->set( 'kp_gift_alloc', array( 'gr1_2' => array( 1 => 2, 2 => 1 ) ) );
$res = KP_Offers::compute( $cart );
check( 2 === $res['free']['a:gr1_2:1']['qty'] && 1 === $res['free']['a:gr1_2:2']['qty'] && 'k2' === $res['free']['a:gr1_2:1']['parent'], 'split 2 + 1 kept on gel B\'s line' );
WC()->session->set( 'kp_gift_alloc', array( 'gr1_2' => array( 3 => 3 ) ) );
$res = KP_Offers::compute( $cart );
check( isset( $res['free']['g:r1:2'] ) && ! $res['alloc']['gr1_2']['custom'], 'forged split to cream (not same kind) rejected -> default' );

/* ---------- C: sync puts each gift right under its product ---------- */
WC()->session->set( 'kp_gift_alloc', array( 'gr1_2' => array( 1 => 2, 2 => 1 ) ) );
KP_Offers::sync( $cart );
$order = array();
foreach ( $cart->cart_contents as $k => $it ) {
	$order[] = empty( $it['kp_offer'] ) ? $k : 'gift>' . $it['kp_parent'];
}
check( array( 'k1', 'gift>k1', 'k2', 'gift>k2', 'gift>k2' ) === $order, 'cart order: product, its gift(s), next product, its gift(s)' );

/* ---------- D: Tiamo lipstick never offers pancake ---------- */
$fresh();
$cart->add( $P[4], 4 );
$res = KP_Offers::compute( $cart );
$o   = array_keys( $res['alloc']['gr2_4']['options'] );
sort( $o );
check( array( 4, 5 ) === $o, 'lipstick × 4 -> gift from lipsticks only (shade 12 / 15), no pancake' );
check( 4 === $res['free']['g:r2:4']['product_id'], 'default gift is the same lipstick' );

/* ---------- E: hair shampoo only offers hair shampoo ---------- */
$fresh();
$cart->add( $P[7], 4 );
$res = KP_Offers::compute( $cart );
$o   = array_keys( $res['alloc']['gr1_7']['options'] );
sort( $o );
check( array( 7, 8 ) === $o, 'hair shampoo × 4 -> hair shampoos only (no body shampoo, no gels)' );

/* ---------- F: manual gift family overrides the name match ---------- */
$P[9]->meta['_kp_gift_family'] = 'شامپو گلاما';
$P[7]->meta['_kp_gift_family'] = 'شامپو گلاما';
$res = KP_Offers::compute( $cart );
$o   = array_keys( $res['alloc']['gr1_7']['options'] );
sort( $o );
check( array( 7, 9 ) === $o, 'gift family: body shampoo allowed, unlabelled hair shampoo not' );
unset( $P[9]->meta['_kp_gift_family'], $P[7]->meta['_kp_gift_family'] );

/* ---------- G: per-product counting and hints ---------- */
$fresh();
$cart->add( $P[1], 3 );
$cart->add( $P[2], 3 );
$res = KP_Offers::compute( $cart );
check( ! $res['free'], '3 + 3 -> no gift' );
check( false !== strpos( $res['line']['k1']['hint'], '۱ عدد دیگر' ) && false !== strpos( $res['line']['k2']['hint'], '۱ عدد دیگر' ), 'hint under each product: "۱ عدد دیگر…"' );

/* ---------- H: pure ordering helper ---------- */
$c = array( 'a' => array(), 'g1' => array( 'kp_offer' => 'x', 'kp_parent' => 'b' ), 'b' => array(), 'g2' => array( 'kp_offer' => 'y', 'kp_parent' => 'gone' ) );
check( array( 'a', 'b', 'g1', 'g2' ) === array_keys( KP_Offers::ordered( $c ) ), 'ordered(): gift after its parent; orphan gift stays at the end' );

/* ---------- I: whole-group counting still works ---------- */
$GLOBALS['opts']['kp_offers']['rules']['r1']['count'] = 'group';
$res = KP_Offers::compute( $cart );
check( 1 === array_sum( wp_list_pluck( $res['free'], 'qty' ) ) && isset( $res['alloc']['gr1'] ), 'count as group: 3 + 3 = 6 -> 1 gift, group chooser' );

/* ---------- J: gift item out of stock -> a same-kind stand-in, else an honest shortage ---------- */
$GLOBALS['opts']['kp_offers']['rules']['r1']['count'] = 'each';
$gifts = function () use ( $cart ) { return array_values( array_filter( $cart->cart_contents, function ( $it ) { return ! empty( $it['kp_offer'] ); } ) ); };
$fresh();
$P[4]->stock = 4; // all four are in the cart: none left to give
$cart->add( $P[4], 4 );
KP_Offers::sync( $cart );
$g = $gifts();
check( 1 === count( $g ) && 5 === $g[0]['product_id'] && 1 === $g[0]['quantity'] && 'k4' === $g[0]['kp_parent'], 'lipstick 12 sold out -> gift is lipstick 15 (stand-in), still under lipstick 12' );
check( 0 === KP_Offers::short_for( 'k4' ), 'no shortage when a stand-in covers it' );
KP_Offers::sync( $cart );
$g = $gifts();
check( 1 === count( $g ) && 5 === $g[0]['product_id'], 'second sync keeps the stand-in line (no flapping)' );
$P[5]->stock = 0;
KP_Offers::sync( $cart );
check( ! $gifts() && 1 === KP_Offers::short_for( 'k4' ) && array( 'k4' => 1 ) === WC()->session->get( 'kp_gift_short' ), 'nothing in stock -> no gift line, shortage of 1 recorded under the product' );
$P[4]->stock = 5;
KP_Offers::sync( $cart );
$g = $gifts();
check( 1 === count( $g ) && 4 === $g[0]['product_id'] && 0 === KP_Offers::short_for( 'k4' ), 'stock back -> gift from the same lipstick again' );
$P[4]->stock = null;
$P[5]->stock = null;

/* ---------- K: colleague quantity multiple ---------- */
require "$root/includes/class-kp-qty-step.php";
check( 6 === KP_Qty_Step::round_up( 1, 6 ) && 6 === KP_Qty_Step::round_up( 6, 6 ) && 12 === KP_Qty_Step::round_up( 7, 6 ) && 0 === KP_Qty_Step::round_up( 0, 6 ) && 5 === KP_Qty_Step::round_up( 5, 1 ), 'round_up: 1->6, 6->6, 7->12, 0 stays 0, step 1 untouched' );
$P[1]->meta['_kp_offer_tiers'] = '6:1';
check( 6 === KP_Qty_Step::step_for( $P[1] ), 'multiple defaults to the first gift tier (6:1 -> 6)' );
$P[1]->meta['_kp_qty_step'] = '۱۲';
check( 12 === KP_Qty_Step::step_for( $P[1] ), 'product field (Persian digits) overrides the tier' );
$P[1]->meta['_kp_qty_step'] = '1';
check( 1 === KP_Qty_Step::step_for( $P[1] ), 'field 1 = no multiple' );
$P[1]->meta['_kp_qty_step'] = '6';
$P[1]->stock = 4;
check( 1 === KP_Qty_Step::step_for( $P[1] ), 'less than one pack in stock -> no multiple' );
$P[1]->stock = null;
$GLOBALS['opts']['kp_offers']['step_mode'] = 'off';
unset( $P[1]->meta['_kp_qty_step'] );
check( 1 === KP_Qty_Step::step_for( $P[1] ), 'mode off: no multiple without the product field' );
unset( $P[1]->meta['_kp_offer_tiers'], $GLOBALS['opts']['kp_offers']['step_mode'] );
echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit( $fail ? 1 : 0 );
