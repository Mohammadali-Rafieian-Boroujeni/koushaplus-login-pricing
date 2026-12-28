<?php
/**
 * Cart simulation — run: php tests/cart-sim.php
 * Runs the real KP_Offers::compute() / sync() against a stubbed WooCommerce cart with
 * realistic products: Glama brand rule 4:1, 8:3 and Tiamo brand rule 4:1, counted ناجور
 * (rules saved without a count) or جور; stock stand-ins; the add-to-cart multiple.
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

class KP_Pricing { static $coll = true; static function is_colleague() { return self::$coll; } static function pays_wholesale() { return self::$coll; } }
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
	return array( 'title' => '', 'active' => 1, 'tax' => 'product_brand', 'terms' => array( $term ), 'tiers' => $tiers, 'repeat' => 1, 'aud' => 'colleague', 'start' => '', 'end' => '' );
};
$GLOBALS['opts']['kp_offers'] = array( 'rules' => array(
	'r1' => $rule( 7, array( array( 4, 1 ), array( 8, 3 ) ) ), // saved before v1.27.5: no 'count' key -> ناجور
	'r2' => $rule( 8, array( array( 4, 1 ) ) ),
) );
$cart     = new Cart();
WC()->cart = $cart;
$fresh = function () use ( $cart ) { $cart->cart_contents = array(); WC()->session->set( 'kp_gift_alloc', array() ); };
$under = function ( $res, $parent ) { return array_values( array_filter( $res['free'], function ( $f ) use ( $parent ) { return $parent === $f['parent']; } ) ); };
$gifts = function () use ( $cart ) { return array_values( array_filter( $cart->cart_contents, function ( $it ) { return ! empty( $it['kp_offer'] ); } ) ); };

/* ---------- A: ناجور — Glama Plus gels 4 + 8 count together (12 -> 4 gifts) ---------- */
$fresh();
$cart->add( $P[1], 4 );
$cart->add( $P[2], 8 );
$cart->add( $P[3], 3 );
$res = KP_Offers::compute( $cart );
$g   = $under( $res, 'k1' );
check( 1 === count( $g ) && 4 === $g[0]['qty'] && 1 === $g[0]['product_id'] && ! $under( $res, 'k2' ), 'ناجور: gel A 4 + gel B 8 = 12 -> 4 gifts, under the first cheapest gel' );
$arid = $res['line']['k1']['arid'];
$o    = array_keys( $res['alloc'][ $arid ]['options'] );
sort( $o );
check( '' !== $arid && array( 1, 2 ) === $o, 'gift may be swapped between the two gels only (no cream)' );
check( 0 === $res['line']['k3']['n'] && false !== strpos( $res['line']['k3']['hint'], '۱ عدد دیگر' ), 'cream (another kind) counted alone: 3 -> hint «۱ عدد دیگر»' );

/* ---------- B: customer splits the 4 gifts 2 + 2; a forged split to cream is rejected ---------- */
WC()->session->set( 'kp_gift_alloc', array( $arid => array( 1 => 2, 2 => 2 ) ) );
$res = KP_Offers::compute( $cart );
check( 2 === $res['free'][ 'a:' . $arid . ':1' ]['qty'] && 2 === $res['free'][ 'a:' . $arid . ':2' ]['qty'], 'split 2 × gel A + 2 × gel B kept' );
WC()->session->set( 'kp_gift_alloc', array( $arid => array( 3 => 4 ) ) );
$res = KP_Offers::compute( $cart );
check( ! $res['alloc'][ $arid ]['custom'] && 1 === $under( $res, 'k1' )[0]['product_id'], 'forged split to cream rejected -> default gift' );

/* ---------- C: sync puts the gifts right under their product ---------- */
WC()->session->set( 'kp_gift_alloc', array( $arid => array( 1 => 2, 2 => 2 ) ) );
KP_Offers::sync( $cart );
$order = array();
foreach ( $cart->cart_contents as $k => $it ) {
	$order[] = empty( $it['kp_offer'] ) ? $k : 'gift>' . $it['kp_parent'];
}
check( array( 'k1', 'gift>k1', 'gift>k1', 'k2', 'k3' ) === $order, 'cart order: product, its gifts, then the next products' );

/* ---------- D: Tiamo lipstick never gives pancake ---------- */
$fresh();
$cart->add( $P[4], 4 );
$cart->add( $P[6], 3 );
$res = KP_Offers::compute( $cart );
$g   = $under( $res, 'k4' );
check( 1 === count( $g ) && 4 === $g[0]['product_id'] && 1 === $g[0]['qty'] && ! $under( $res, 'k6' ), 'lipstick × 4 -> 1 lipstick; pancake × 3 counted alone, no gift' );

/* ---------- E: shampoos of unequal price -> the cheaper one ---------- */
$fresh();
$cart->add( $P[7], 2 );
$cart->add( $P[8], 2 );
$cart->add( $P[9], 4 );
$res = KP_Offers::compute( $cart );
$hair = array_merge( $under( $res, 'k7' ), $under( $res, 'k8' ) );
check( 1 === count( $hair ) && 8 === $hair[0]['product_id'] && 1 === $hair[0]['qty'], 'ناجور: hair shampoo 2 + 2 -> 1 gift of the cheaper hair shampoo' );
check( 1 === count( $under( $res, 'k9' ) ) && 9 === $under( $res, 'k9' )[0]['product_id'], 'body shampoo is another kind: its own 4 -> its own gift' );

/* ---------- F: a manual gift family decides the kind ---------- */
$P[9]->meta['_kp_gift_family'] = 'شامپو گلاما';
$P[7]->meta['_kp_gift_family'] = 'شامپو گلاما';
$fresh();
$cart->add( $P[7], 2 );
$cart->add( $P[9], 2 );
$cart->add( $P[8], 4 );
$res = KP_Offers::compute( $cart );
$fam = array_merge( $under( $res, 'k7' ), $under( $res, 'k9' ) );
check( 1 === count( $fam ) && 9 === $fam[0]['product_id'], 'gift family: hair 2 + body 2 -> 1 body shampoo (cheaper)' );
check( 8 === $under( $res, 'k8' )[0]['product_id'], 'gift family: the unlabelled hair shampoo stays its own kind' );
unset( $P[9]->meta['_kp_gift_family'], $P[7]->meta['_kp_gift_family'] );

/* ---------- G: جور — each item reaches the tiers on its own ---------- */
$GLOBALS['opts']['kp_offers']['rules']['r1']['count'] = 'jur';
$fresh();
$cart->add( $P[1], 3 );
$cart->add( $P[2], 3 );
$res = KP_Offers::compute( $cart );
check( ! $res['free'] && false !== strpos( $res['line']['k1']['hint'], '۱ عدد دیگر' ) && false !== strpos( $res['line']['k2']['hint'], '۱ عدد دیگر' ), 'جور: gel A 3 + gel B 3 -> no gift, a hint under each' );
$cart->add( $P[2], 8 );
$res = KP_Offers::compute( $cart );
check( ! $under( $res, 'k1' ) && 3 === $under( $res, 'k2' )[0]['qty'] && 2 === $under( $res, 'k2' )[0]['product_id'] && '' === $res['line']['k2']['arid'], 'جور: gel B × 8 -> 3 × gel B, never swapped' );
$GLOBALS['opts']['kp_offers']['rules']['r1']['count'] = 'group'; // retired mode
$res = KP_Offers::compute( $cart );
check( 1 === count( $res['free'] ) && 3 === array_values( $res['free'] )[0]['qty'], 'retired «group» rules count ناجور (3 + 8 = 11 -> 3)' );
unset( $GLOBALS['opts']['kp_offers']['rules']['r1']['count'] );

/* ---------- H: pure ordering helper ---------- */
$c = array( 'a' => array(), 'g1' => array( 'kp_offer' => 'x', 'kp_parent' => 'b' ), 'b' => array(), 'g2' => array( 'kp_offer' => 'y', 'kp_parent' => 'gone' ) );
check( array( 'a', 'b', 'g1', 'g2' ) === array_keys( KP_Offers::ordered( $c ) ), 'ordered(): gift after its parent; orphan gift stays at the end' );

/* ---------- J: gift item out of stock -> a same-kind, same-price stand-in, else an honest shortage ---------- */
$fresh();
$cart->add( $P[4], 2 );
$cart->add( $P[5], 2 );
$P[4]->stock = 2; // both are in the cart: none left to give
KP_Offers::sync( $cart );
$g = $gifts();
check( 1 === count( $g ) && 5 === $g[0]['product_id'] && 1 === $g[0]['quantity'] && 'k4' === $g[0]['kp_parent'], 'lipstick 12 sold out -> gift is lipstick 15 (stand-in), still under lipstick 12' );
check( 0 === KP_Offers::short_for( 'k4' ), 'no shortage when a stand-in covers it' );
KP_Offers::sync( $cart );
check( 5 === $gifts()[0]['product_id'], 'second sync keeps the stand-in line (no flapping)' );
$P[5]->stock = 2;
KP_Offers::sync( $cart );
check( ! $gifts() && 1 === KP_Offers::short_for( 'k4' ), 'nothing in stock -> no gift line, shortage of 1 recorded under the product' );
$P[4]->stock = null;
$P[5]->stock = null;
KP_Offers::sync( $cart );
$g = $gifts();
check( 1 === count( $g ) && 4 === $g[0]['product_id'] && 0 === KP_Offers::short_for( 'k4' ), 'stock back -> gift from the same lipstick again' );

/* ---------- L: whole-brand offer (v1.28.0): only when every Tiamo product is in the cart ---------- */
check( array( 6 ) === KP_Offers::full_missing( array( 4, 5, 6 ), array( 4 => 4, 5 => 1 ) ) && array( 5, 6 ) === KP_Offers::full_missing( array( 4, 5, 6 ), array( 4 => 4, 5 => 1 ), 2 ) && array() === KP_Offers::full_missing( array( 4, 5 ), array( 4 => 2, 5 => 2, 9 => 1 ), 2 ), 'full_missing(): what the basket still lacks, with a minimum of each' );
$GLOBALS['opts']['kp_offers']['rules']['rfull'] = array_merge( $rule( 8, array( array( 4, 2 ) ) ), array( 'title' => 'کل تیامو', 'full' => 1 ) );
check( 'rfull' === array_keys( KP_Offers::active_rules() )[0], 'whole-brand rules are weighed before the ordinary ones' );
$fresh();
$cart->add( $P[4], 4 );
$res = KP_Offers::compute( $cart );
check( 1 === count( $res['free'] ) && 1 === array_values( $res['free'] )[0]['qty'] && false === strpos( array_values( $res['free'] )[0]['label'], 'خرید کامل' ), 'incomplete Tiamo basket -> the ordinary Tiamo offer (4:1 -> 1)' );
check( 1 === count( $res['hints'] ) && false !== strpos( $res['hints'][0], '۲ کالای دیگر' ) && false !== strpos( $res['hints'][0], 'پنکیک تیامو' ), 'hint under the cart names what is missing' );
$cart->add( $P[5], 1 );
$cart->add( $P[6], 1 );
$res = KP_Offers::compute( $cart );
$g   = array_values( $res['free'] );
check( 1 === count( $g ) && 2 === $g[0]['qty'] && false !== strpos( $g[0]['label'], 'خرید کامل «کل تیامو»' ) && ! $res['hints'], 'complete basket -> the whole-brand offer (lipsticks 5 -> 2), ordinary offer not added on top' );
$GLOBALS['opts']['kp_offers']['rules']['rfull']['full_min'] = 2;
$res = KP_Offers::compute( $cart );
check( 1 === array_values( $res['free'] )[0]['qty'] && false !== strpos( $res['hints'][0], 'از هر کدام ۲ عدد' ), 'minimum 2 of each not met -> ordinary offer and the hint says «از هر کدام ۲ عدد»' );
unset( $GLOBALS['opts']['kp_offers']['rules']['rfull'] );

/* ---------- K: add-to-cart multiple: only the product's own field, never the gift tiers ---------- */
require "$root/includes/class-kp-qty-step.php";
check( 6 === KP_Qty_Step::round_up( 1, 6 ) && 6 === KP_Qty_Step::round_up( 6, 6 ) && 12 === KP_Qty_Step::round_up( 7, 6 ) && 0 === KP_Qty_Step::round_up( 0, 6 ) && 5 === KP_Qty_Step::round_up( 5, 1 ), 'round_up: 1->6, 6->6, 7->12, 0 stays 0, step 1 untouched' );
$P[1]->meta['_kp_offer_tiers'] = '6:1';
check( 1 === KP_Qty_Step::step_for( $P[1] ), 'gift tier 6:1 alone does not set a multiple' );
$P[1]->meta['_kp_qty_step'] = '۱۲';
check( 12 === KP_Qty_Step::step_for( $P[1] ), 'product field (Persian digits) sets the multiple' );
$GLOBALS['opts']['kp_offers']['step_aud'] = 'all'; // left over from an older version
KP_Pricing::$coll = false;
check( 1 === KP_Qty_Step::step_for( $P[1] ), 'ordinary customer: always one by one, also with the old «everyone» setting' );
KP_Pricing::$coll = true;
unset( $GLOBALS['opts']['kp_offers']['step_aud'] );
$P[1]->meta['_kp_qty_step'] = '6';
$P[1]->stock = 4;
check( 1 === KP_Qty_Step::step_for( $P[1] ), 'less than one pack in stock -> no multiple' );
$P[1]->stock = null;
unset( $P[1]->meta['_kp_offer_tiers'], $P[1]->meta['_kp_qty_step'] );

echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit( $fail ? 1 : 0 );
