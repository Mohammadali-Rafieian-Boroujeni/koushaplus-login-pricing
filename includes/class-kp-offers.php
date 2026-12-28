<?php
defined( 'ABSPATH' ) || exit;

/**
 * Colleague offers ("هدیه"): free goods added to the cart automatically.
 *
 * Every offer is tiers ("12:1, 24:3") counted جور or ناجور:
 *  - جور: each exact item (a colour / variation) reaches the tiers on its own; the gift is that item.
 *  - ناجور: items of one kind add up (variations of a product; for group offers also similar names
 *    of one brand and deepest category, or one manual «خانوادهٔ هدیه»); the gift is the cheapest item
 *    of that kind in the cart, and the customer may swap it for another of the same price.
 * Offers come from tiers on the product (single-product) or from group rules (brand / category /
 * attribute, with audience and dates). A «whole brand» group rule is given only when the cart holds
 * every in-stock product of the rule (at least full_min of each); it is weighed before the ordinary
 * rules, so a complete basket counts in it and an incomplete one falls back to the ordinary offer. Lines that earned a product offer are not counted again in
 * a group offer. Free lines are separate cart lines (cart item key "kp_offer"), priced 0, not editable.
 */
class KP_Offers {

	const META = '_kp_offer_tiers';
	const OPT    = 'kp_offers';
	const FAMILY = '_kp_gift_family';

	private static $busy = false;

	/** True while the offer engine is adding or changing gift lines (they keep their exact quantity). */
	public static function busy() {
		return self::$busy;
	}

	/* ---------- pure helpers (unit-tested) ---------- */

	/** "4:1, 8:3" / "۴+۱ ۸+۳" -> array( array(4,1), array(8,3) ), sorted, invalid pairs dropped. */
	public static function parse_tiers( $raw ) {
		$s = KP_Auth::normalize_digits( (string) $raw );
		preg_match_all( '/(\d+)\s*[:+=\/]\s*(\d+)/', $s, $m, PREG_SET_ORDER );
		$out = array();
		foreach ( $m as $x ) {
			$q = (int) $x[1];
			$f = (int) $x[2];
			if ( $q > 0 && $f > 0 && $q <= 100000 && $f <= 100000 ) {
				$out[ $q ] = $f;
			}
		}
		ksort( $out );
		$tiers = array();
		foreach ( $out as $q => $f ) {
			$tiers[] = array( $q, $f );
		}
		return $tiers;
	}

	public static function format_tiers( array $tiers ) {
		return implode( ', ', array_map( function ( $t ) { return $t[0] . ':' . $t[1]; }, $tiers ) );
	}

	/**
	 * Free units for $qty. Without repeat: best tier reached. With repeat: the top tier
	 * applies once per full multiple, and the remainder earns the best lower tier.
	 */
	public static function free_for( $qty, array $tiers, $repeat = true ) {
		$qty = (int) $qty;
		if ( $qty <= 0 || ! $tiers ) {
			return 0;
		}
		$best = function ( $q ) use ( $tiers ) {
			$f = 0;
			foreach ( $tiers as $t ) {
				if ( $q >= $t[0] ) {
					$f = $t[1];
				}
			}
			return $f;
		};
		if ( ! $repeat ) {
			return $best( $qty );
		}
		$top = end( $tiers );
		return (int) floor( $qty / $top[0] ) * $top[1] + $best( $qty % $top[0] );
	}

	/** array( more_needed, free_then ) for the next quantity that earns more, or null. */
	public static function next_tier( $qty, array $tiers, $repeat = true ) {
		if ( ! $tiers ) {
			return null;
		}
		$now = self::free_for( $qty, $tiers, $repeat );
		$top = end( $tiers );
		for ( $q = (int) $qty + 1; $q <= (int) $qty + $top[0]; $q++ ) {
			$f = self::free_for( $q, $tiers, $repeat );
			if ( $f > $now ) {
				return array( $q - (int) $qty, $f );
			}
		}
		return null;
	}

	/**
	 * The customer's own split of $n gift units over $options (id => [name, price]):
	 * every id must be an option, quantities whole and >= 0, the sum exactly $n, and the
	 * total value of the chosen gifts within $budget (= $n × the gift price).
	 * Returns the cleaned id => qty map, or null when the split is not acceptable.
	 */
	public static function clean_alloc( $alloc, $n, array $options, $budget = INF ) {
		if ( ! is_array( $alloc ) || (int) $n <= 0 ) {
			return null;
		}
		$out   = array();
		$sum   = 0;
		$value = 0.0;
		foreach ( $alloc as $id => $q ) {
			$id = (int) $id;
			if ( ! is_numeric( $q ) || (int) $q != $q || (int) $q < 0 ) { // phpcs:ignore
				return null;
			}
			$q = (int) $q;
			if ( 0 === $q ) {
				continue;
			}
			if ( ! isset( $options[ $id ] ) ) {
				return null;
			}
			$out[ $id ] = $q;
			$sum       += $q;
			$value     += $q * (float) $options[ $id ][1];
		}
		if ( $sum !== (int) $n || $value > $budget + 0.01 ) {
			return null;
		}
		return $out;
	}

	/**
	 * Items a gift may be taken from: candidates of the group that fit in the value budget
	 * at least once (price <= budget), dearest first.
	 */
	public static function eligible( array $cands, $budget ) {
		$out = array();
		foreach ( $cands as $id => $c ) {
			if ( (float) $c[1] <= $budget + 0.0001 ) {
				$out[ $id ] = $c;
			}
		}
		uasort( $out, function ( $a, $b ) { return $b[1] <=> $a[1]; } );
		return $out;
	}

	/** How a group rule counts. */
	public static function count_options() {
		return array(
			'jur'   => 'جور',
			'najur' => 'ناجور',
		);
	}

	/** A stored count value as one of count_options() — older «each» / «group» rules are ناجور. */
	public static function count_mode( $c ) {
		return isset( self::count_options()[ $c ] ) ? (string) $c : 'najur';
	}

	/**
	 * ناجور piles: which items count together. $items: key => array( family, base, name, brand, cat ).
	 * Same pile when: the same manual gift family (a family, when set, decides alone); or variations
	 * of one product (same base); or similar names (similar_names) of a shared brand and deepest category (either may be missing).
	 * Returns key => pile id ('f:family' or 'n:' + smallest base id). Pure; unit-tested.
	 */
	public static function najur_keys( array $items ) {
		$keys = array_keys( $items );
		$root = array_combine( $keys, $keys );
		$find = function ( $k ) use ( &$root ) {
			while ( $root[ $k ] !== $k ) {
				$k = $root[ $k ];
			}
			return $k;
		};
		foreach ( $keys as $i => $a ) {
			foreach ( array_slice( $keys, $i + 1 ) as $b ) {
				$x = $items[ $a ];
				$y = $items[ $b ];
				if ( '' !== (string) $x['family'] || '' !== (string) $y['family'] ) {
					$same = (string) $x['family'] === (string) $y['family'];
				} else {
					$same = (int) $x['base'] === (int) $y['base']
						|| ( ( ! $x['brand'] || ! $y['brand'] || array_intersect( $x['brand'], $y['brand'] ) )
							&& ( empty( $x['cat'] ) || empty( $y['cat'] ) || array_intersect( $x['cat'], $y['cat'] ) )
							&& self::similar_names( $x['name'], $y['name'] ) );
				}
				if ( $same ) {
					$ra = $find( $a );
					$rb = $find( $b );
					if ( $ra !== $rb ) {
						$root[ $rb ] = $ra;
					}
				}
			}
		}
		$id = array();
		foreach ( $keys as $k ) {
			$r = $find( $k );
			if ( '' !== (string) $items[ $k ]['family'] ) {
				$id[ $r ] = 'f:' . $items[ $k ]['family'];
			} elseif ( ! isset( $id[ $r ] ) || ( 0 === strpos( $id[ $r ], 'n:' ) && (int) $items[ $k ]['base'] < (int) substr( $id[ $r ], 2 ) ) ) {
				$id[ $r ] = 'n:' . (int) $items[ $k ]['base'];
			}
		}
		$out = array();
		foreach ( $keys as $k ) {
			$out[ $k ] = $id[ $find( $k ) ];
		}
		return $out;
	}

	/**
	 * Cart lines $keys in piles: جور = each exact item (variation or product), ناجور = najur_keys().
	 * Returns pile id => array( lines, qty ).
	 */
	private static function piles( array $paid, array $keys, $mode ) {
		$ids   = array();
		$items = array();
		$names = array();
		foreach ( $keys as $k ) {
			$it = $paid[ $k ];
			if ( 'jur' === $mode ) {
				$ids[ $k ] = 'i:' . ( $it['variation_id'] ? (int) $it['variation_id'] : (int) $it['product_id'] );
				continue;
			}
			$p    = $it['data'];
			$base = $p->is_type( 'variation' ) ? $p->get_parent_id() : $p->get_id();
			if ( ! isset( $names[ $base ] ) ) {
				$bp             = $base === $p->get_id() ? $p : wc_get_product( $base );
				$names[ $base ] = $bp ? $bp->get_name() : $p->get_name();
			}
			$items[ $k ] = array( 'family' => self::family( $p ), 'base' => $base, 'name' => $names[ $base ], 'brand' => self::brand_ids( $p ), 'cat' => self::leaf_cats( $p ) );
		}
		if ( 'jur' !== $mode ) {
			$ids = self::najur_keys( $items );
		}
		$out = array();
		foreach ( $ids as $k => $pk ) {
			if ( ! isset( $out[ $pk ] ) ) {
				$out[ $pk ] = array( 'lines' => array(), 'qty' => 0 );
			}
			$out[ $pk ]['lines'][] = $k;
			$out[ $pk ]['qty']    += (int) $paid[ $k ]['quantity'];
		}
		return $out;
	}

	/** Brand term IDs of a product (variations use the parent's). */
	private static function brand_ids( $product ) {
		if ( ! taxonomy_exists( 'product_brand' ) ) {
			return array();
		}
		$pid = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		$ids = wp_get_post_terms( $pid, 'product_brand', array( 'fields' => 'ids' ) );
		return is_wp_error( $ids ) ? array() : array_map( 'intval', $ids );
	}

	/* ---------- configuration ---------- */

	public static function config() {
		$c = get_option( self::OPT, array() );
		return wp_parse_args( is_array( $c ) ? $c : array(), array(
			'repeat_product' => 1,
			'product_aud'    => 'colleague',
			'notify'         => 1,
			'gift_choose'    => 1,
			'product_count'  => 'najur',
			'rules'          => array(),
		) );
	}

	public static function audience_ok( $aud ) {
		return 'all' === $aud ? true : KP_Pricing::is_colleague();
	}

	/** Group rules that are on and within their dates, for the current user. */
	public static function active_rules() {
		$today = current_time( 'Y-m-d' );
		$out   = array();
		foreach ( self::config()['rules'] as $id => $r ) {
			$r = wp_parse_args( $r, array( 'title' => '', 'active' => 0, 'tax' => '', 'terms' => array(), 'tiers' => array(), 'repeat' => 1, 'count' => 'najur', 'full' => 0, 'full_min' => 1, 'aud' => 'colleague', 'start' => '', 'end' => '' ) );
			if ( empty( $r['active'] ) || ! self::audience_ok( $r['aud'] ) ) {
				continue;
			}
			if ( ( $r['start'] && $today < $r['start'] ) || ( $r['end'] && $today > $r['end'] ) ) {
				continue;
			}
			if ( ! $r['tiers'] || ! $r['terms'] ) {
				continue;
			}
			$r['count']    = self::count_mode( $r['count'] );
			$r['full']     = empty( $r['full'] ) ? 0 : 1;
			$r['full_min'] = max( 1, (int) $r['full_min'] );
			$out[ $id ]    = $r;
		}
		// Whole-brand rules first: a complete basket is counted there, not in the ordinary offer.
		return array_filter( $out, function ( $r ) { return $r['full']; } ) + array_filter( $out, function ( $r ) { return ! $r['full']; } );
	}

	/**
	 * Products a «whole brand» rule requires: published, in-stock products of its terms (parent ids;
	 * any variation counts for its product). Filter «kp_offer_full_products» to adjust.
	 */
	public static function rule_products( array $r ) {
		static $cache = array();
		$key = $r['tax'] . ':' . implode( ',', array_map( 'intval', $r['terms'] ) );
		if ( ! isset( $cache[ $key ] ) ) {
			$ids = get_posts( array(
				'post_type'        => 'product',
				'post_status'      => 'publish',
				'fields'           => 'ids',
				'numberposts'      => 500,
				'suppress_filters' => true,
				'tax_query'        => array( array( 'taxonomy' => $r['tax'], 'field' => 'term_id', 'terms' => array_map( 'intval', $r['terms'] ) ) ), // phpcs:ignore
				'meta_query'       => array( array( 'key' => '_stock_status', 'value' => 'outofstock', 'compare' => '!=' ) ), // phpcs:ignore
			) );
			$cache[ $key ] = array_values( array_unique( array_map( 'intval', (array) apply_filters( 'kp_offer_full_products', $ids, $r ) ) ) );
		}
		return $cache[ $key ];
	}

	/** Required product ids the cart does not yet hold $min of ($have: product id => quantity). */
	public static function full_missing( array $required, array $have, $min = 1 ) {
		$out = array();
		foreach ( $required as $id ) {
			if ( ( isset( $have[ $id ] ) ? (int) $have[ $id ] : 0 ) < max( 1, (int) $min ) ) {
				$out[] = (int) $id;
			}
		}
		return $out;
	}

	/** «Add these too» for an incomplete whole-brand basket: count and up to three names. */
	private static function full_hint( array $r, array $missing ) {
		$names = array();
		foreach ( array_slice( $missing, 0, 3 ) as $id ) {
			$p = wc_get_product( $id );
			if ( $p ) {
				$names[] = $p->get_name();
			}
		}
		$more = count( $missing ) - count( $names );
		return 'برای آفر خرید کامل «' . self::rule_label( $r ) . '»، ' . KP_Jalali::fa( count( $missing ) ) . ' کالای دیگر' . ( $r['full_min'] > 1 ? ' (از هر کدام ' . KP_Jalali::fa( $r['full_min'] ) . ' عدد)' : '' ) . ' را هم بردارید: ' . implode( '، ', $names ) . ( $more > 0 ? ' و ' . KP_Jalali::fa( $more ) . ' کالای دیگر' : '' ) . '.';
	}

	/** Tiers of a product and the id quantities are pooled under (variation or parent). */
	public static function product_tiers( $product ) {
		$own = self::parse_tiers( $product->get_meta( self::META, true ) );
		if ( $own ) {
			return array( $own, $product->get_id() );
		}
		if ( $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( $parent ) {
				$pt = self::parse_tiers( $parent->get_meta( self::META, true ) );
				if ( $pt ) {
					return array( $pt, $parent->get_id() );
				}
			}
		}
		return array( array(), 0 );
	}

	public static function in_rule( $product, array $rule ) {
		$pid = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		return has_term( array_map( 'intval', $rule['terms'] ), $rule['tax'], $pid );
	}

	public static function rule_label( array $r ) {
		if ( '' !== $r['title'] ) {
			return $r['title'];
		}
		$names = array();
		foreach ( array_slice( $r['terms'], 0, 3 ) as $tid ) {
			$t = get_term( (int) $tid, $r['tax'] );
			if ( $t && ! is_wp_error( $t ) ) {
				$names[] = $t->name;
			}
		}
		return implode( '، ', $names );
	}

	/** "با خرید ۴ عدد ۱ هدیه، ۸ عدد ۳ هدیه" */
	public static function tiers_text( array $tiers ) {
		$p = array();
		foreach ( $tiers as $t ) {
			$p[] = KP_Jalali::fa( $t[0] ) . ' عدد ← ' . KP_Jalali::fa( $t[1] ) . ' هدیه';
		}
		return implode( '، ', $p );
	}

	/* ---------- "same kind of product" (unit-tested parts are pure) ---------- */

	/** Words that say nothing about what the product is (units, fillers). */
	private static function stopwords() {
		return array( 'و', 'با', 'برای', 'مناسب', 'مدل', 'حجم', 'شماره', 'عدد', 'میلی', 'لیتر', 'میلیلیتر', 'میل', 'گرم', 'گرمی', 'کیلو', 'سی', 'ml', 'gr', 'cc', 'کد', 'سری', 'بسته', 'اصل', 'اورجینال', 'از', 'به', 'در' );
	}

	/** Meaningful words of a product name: Persian letters normalised, digits and units dropped. */
	public static function name_tokens( $name ) {
		$s = KP_Auth::normalize_digits( (string) $name );
		$s = str_replace( array( 'ي', 'ك', 'ة', "\u{200C}", '‌' ), array( 'ی', 'ک', 'ه', ' ', ' ' ), $s );
		$s = function_exists( 'mb_strtolower' ) ? mb_strtolower( $s ) : strtolower( $s );
		$s = preg_replace( '/[^\p{L}]+/u', ' ', $s );
		$out = array();
		foreach ( preg_split( '/\s+/u', trim( $s ) ) as $w ) {
			if ( '' !== $w && mb_strlen( $w ) >= 2 && ! in_array( $w, self::stopwords(), true ) && ! in_array( $w, $out, true ) ) {
				$out[] = $w;
			}
		}
		return $out;
	}

	/**
	 * Same kind of product by name: the first meaningful word (the product type: ژل، رژ، شامپو…)
	 * must match, and at least half of the words of the longer name must be shared.
	 * «ژل آبرسان و ضدجوش گلاما پلاس» ~ «ژل آبرسان ۲۴ ساعته گلاما پلاس»; «رژ لب تیامو» ≁ «پنکیک تیامو».
	 */
	public static function similar_names( $a, $b ) {
		$ta = self::name_tokens( $a );
		$tb = self::name_tokens( $b );
		if ( ! $ta || ! $tb || $ta[0] !== $tb[0] ) {
			return false;
		}
		$shared = count( array_intersect( $ta, $tb ) );
		return $shared / max( count( $ta ), count( $tb ) ) >= (float) apply_filters( 'kp_gift_name_similarity', 0.5 );
	}

	/** Optional manual "gift family" set on the product (variations inherit the parent's). */
	public static function family( $product ) {
		$f = trim( (string) $product->get_meta( self::FAMILY, true ) );
		if ( '' === $f && $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			$f      = $parent ? trim( (string) $parent->get_meta( self::FAMILY, true ) ) : '';
		}
		return $f;
	}

	/** Deepest product categories of a product (ancestors of its other categories dropped). */
	private static function leaf_cats( $product ) {
		$pid  = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		$ids  = wp_get_post_terms( $pid, 'product_cat', array( 'fields' => 'ids' ) );
		$ids  = is_wp_error( $ids ) ? array() : array_map( 'intval', $ids );
		$skip = array( (int) get_option( 'default_product_cat' ) );
		foreach ( $ids as $id ) {
			$t = get_term( $id, 'product_cat' );
			if ( $t && ! is_wp_error( $t ) && $t->parent ) {
				$skip[] = (int) $t->parent;
			}
		}
		return array_values( array_diff( $ids, $skip ) );
	}

	/* ---------- the engine ---------- */

	/**
	 * Work out the free lines the cart deserves.
	 * Returns array(
	 *   'free'  => offer_key => array( product_id, variation_id, variation, qty, value, label, name, parent ),
	 *   'line'  => paid cart key => array( n, arid, hint ) — what to show under that cart line,
	 *   'alloc' => chooser id => array( n, cap, budget, options, current, custom, label ),
	 *   'hints' => array( text ) — under the cart table: what an incomplete whole-brand basket lacks,
	 * )
	 */
	public static function compute( $cart ) {
		$cfg  = self::config();
		$res  = array( 'free' => array(), 'line' => array(), 'alloc' => array(), 'hints' => array() );
		$paid = array();
		foreach ( $cart->get_cart() as $k => $it ) {
			if ( empty( $it['kp_offer'] ) && ! empty( $it['data'] ) ) {
				$paid[ $k ] = $it;
			}
		}
		if ( ! $paid ) {
			return $res;
		}
		$used    = array();
		$choose  = ! empty( $cfg['gift_choose'] );
		$alloc_s = WC()->session ? (array) WC()->session->get( 'kp_gift_alloc', array() ) : array();

		// Single-product offers: tiers on the product; ناجور pools its variations, جور counts each.
		if ( self::audience_ok( $cfg['product_aud'] ) ) {
			$jur = 'jur' === $cfg['product_count'];
			$src = array();
			foreach ( $paid as $k => $it ) {
				list( $tiers, $sid ) = self::product_tiers( $it['data'] );
				if ( ! $tiers ) {
					continue;
				}
				if ( $jur ) {
					$sid = $it['variation_id'] ? (int) $it['variation_id'] : (int) $it['product_id'];
				}
				if ( ! isset( $src[ $sid ] ) ) {
					$src[ $sid ] = array( 'tiers' => $tiers, 'qty' => 0, 'lines' => array() );
				}
				$src[ $sid ]['qty']    += (int) $it['quantity'];
				$src[ $sid ]['lines'][] = $k;
				$used[ $k ]             = 1;
			}
			foreach ( $src as $sid => $s ) {
				self::give( $res, 'p' . $sid, $paid, $s['lines'], $s['qty'], $s['tiers'], ! empty( $cfg['repeat_product'] ), $jur ? 'jur' : 'najur', 'هدیهٔ خرید ' . KP_Jalali::fa( $s['qty'] ) . ' عدد', 'از همین کالا', $choose, $alloc_s );
			}
		}

		// Group offers (brand / category / attribute).
		foreach ( self::active_rules() as $rid => $r ) {
			$all  = array();
			$have = array();
			foreach ( $paid as $k => $it ) {
				if ( ! isset( $used[ $k ] ) && self::in_rule( $it['data'], $r ) ) {
					$all[]            = $k;
					$have[ (int) $it['product_id'] ] = ( isset( $have[ (int) $it['product_id'] ] ) ? $have[ (int) $it['product_id'] ] : 0 ) + (int) $it['quantity'];
				}
			}
			if ( ! $all ) {
				continue;
			}
			if ( $r['full'] ) {
				$required = self::rule_products( $r );
				$missing  = self::full_missing( $required, $have, $r['full_min'] );
				if ( ! $required || $missing ) {
					if ( $required ) {
						$res['hints'][] = self::full_hint( $r, $missing );
					}
					continue; // not complete: these items stay for the ordinary offers
				}
			}
			foreach ( $all as $k ) {
				$used[ $k ] = 1;
			}
			$najur = 'najur' === $r['count'];
			foreach ( self::piles( $paid, $all, $r['count'] ) as $pk => $pile ) {
				$label = 'هدیهٔ ' . ( $r['full'] ? 'خرید کامل ' : '' ) . '«' . self::rule_label( $r ) . '»' . ( $najur ? ' (' . KP_Jalali::fa( $pile['qty'] ) . ' عدد ناجور)' : '' );
				self::give( $res, 'g' . $rid . '_' . substr( md5( $pk ), 0, 8 ), $paid, $pile['lines'], $pile['qty'], $r['tiers'], ! empty( $r['repeat'] ), $r['count'], $label, $najur ? 'از همین کالا یا هم‌نوع‌هایش' : 'از همین کالا', $choose, $alloc_s );
			}
		}
		return $res;
	}

	/**
	 * Gifts of one pile (cart lines $lines, $qty units): the hint under its cheapest line, and
	 * $n gifts of that cheapest item. ناجور lets the customer swap among pile items of the same
	 * (lowest) price; جور never swaps. $id: 'p…' / 'g…' — free key "$id[0]:rest", chooser id $id.
	 */
	private static function give( array &$res, $id, array $paid, array $lines, $qty, array $tiers, $rep, $mode, $label, $more, $choose, array $alloc_s ) {
		list( $first, $line, $price ) = self::cheapest( $paid, $lines );
		$n    = self::free_for( $qty, $tiers, $rep );
		$next = self::next_tier( $qty, $tiers, $rep );
		$res['line'][ $first ] = array(
			'n'    => $n,
			'arid' => '',
			'hint' => $next ? 'با افزودن ' . KP_Jalali::fa( $next[0] ) . ' عدد دیگر ' . $more . '، ' . ( $n > 0 ? 'در مجموع ' : '' ) . KP_Jalali::fa( $next[1] ) . ' هدیه می‌گیرید.' : '',
		);
		if ( $n <= 0 ) {
			return;
		}
		$default = array( $id[0] . ':' . substr( $id, 1 ) => self::free_line( $line, $n, $price, $label, $first ) );
		$cands   = array();
		$meta    = array();
		if ( $choose && 'najur' === $mode ) {
			foreach ( $lines as $k ) {
				if ( abs( (float) $paid[ $k ]['data']->get_price() - $price ) < 0.0001 ) {
					self::add_cand( $cands, $meta, $paid[ $k ] );
				}
			}
		}
		if ( count( $cands ) < 2 ) {
			$res['free'] += $default;
			return;
		}
		self::allocate( $res, $id, $n, $cands, $meta, $price, $default, $line['data']->get_name(), $alloc_s, $first );
		$res['line'][ $first ]['arid'] = $id;
	}

	/** The cheapest cart line among $keys: array( key, line, price ). */
	private static function cheapest( array $paid, array $keys ) {
		$best = null;
		foreach ( $keys as $k ) {
			$p = (float) $paid[ $k ]['data']->get_price();
			if ( null === $best || $p < $best[2] ) {
				$best = array( $k, $paid[ $k ], $p );
			}
		}
		return $best;
	}

	private static function free_line( array $line, $n, $price, $label, $parent ) {
		return array(
			'product_id'   => (int) $line['product_id'],
			'variation_id' => (int) $line['variation_id'],
			'variation'    => isset( $line['variation'] ) ? (array) $line['variation'] : array(),
			'qty'          => (int) $n,
			'value'        => (float) $price,
			'label'        => $label,
			'name'         => $line['data'] ? $line['data']->get_name() : '',
			'parent'       => $parent,
		);
	}

	/** Add a cart line as a gift candidate: $cands id => [name, price], $meta id => [product, variation, attrs]. */
	private static function add_cand( array &$cands, array &$meta, array $it ) {
		$id = $it['variation_id'] ? (int) $it['variation_id'] : (int) $it['product_id'];
		if ( ! isset( $cands[ $id ] ) ) {
			$cands[ $id ] = array( $it['data']->get_name(), (float) $it['data']->get_price() );
			$meta[ $id ]  = array( (int) $it['product_id'], (int) $it['variation_id'], isset( $it['variation'] ) ? (array) $it['variation'] : array() );
		}
	}

	/**
	 * Place $n gift units: the customer's saved split ($alloc_s[$arid]) when it is still valid
	 * (sum = $n, value <= $n × $cap), otherwise the default lines. Publishes the chooser data.
	 */
	private static function allocate( array &$res, $arid, $n, array $cands, array $meta, $cap, array $default, $label, array $alloc_s, $parent ) {
		$budget  = round( $cap * $n, wc_get_price_decimals() );
		$options = self::eligible( $cands, $budget );
		$alloc   = self::clean_alloc( isset( $alloc_s[ $arid ] ) ? $alloc_s[ $arid ] : null, $n, $options, $budget );
		$current = array();
		if ( $alloc ) {
			foreach ( $alloc as $id => $q ) {
				$res['free'][ 'a:' . $arid . ':' . $id ] = array(
					'product_id'   => $meta[ $id ][0],
					'variation_id' => $meta[ $id ][1],
					'variation'    => $meta[ $id ][2],
					'qty'          => $q,
					'value'        => $options[ $id ][1],
					'label'        => 'هدیهٔ انتخابی «' . $label . '»',
					'name'         => $options[ $id ][0],
					'parent'       => $parent,
					'alts'         => self::alts( $options, $meta, $id, $options[ $id ][1] ),
				);
			}
			$current = $alloc;
		} else {
			foreach ( $default as $key => $free ) {
				$fid                 = $free['variation_id'] ? $free['variation_id'] : $free['product_id'];
				$free['alts']        = self::alts( $options, $meta, $fid, $free['value'] );
				$res['free'][ $key ] = $free;
				$id                  = $free['variation_id'] ? $free['variation_id'] : $free['product_id'];
				$current[ $id ]      = ( isset( $current[ $id ] ) ? $current[ $id ] : 0 ) + $free['qty'];
			}
		}
		if ( $options ) {
			$res['alloc'][ $arid ] = array( 'n' => $n, 'cap' => $cap, 'budget' => $budget, 'options' => $options, 'current' => $current, 'custom' => (bool) $alloc, 'label' => $label );
		}
	}

	/**
	 * Stand-ins for a gift item that cannot be added (out of stock, not enough stock):
	 * other eligible options that cost no more than it, dearest first — so the value
	 * budget still holds whichever of them is given.
	 */
	private static function alts( array $options, array $meta, $id, $value ) {
		$out = array();
		foreach ( $options as $oid => $o ) {
			if ( (int) $oid === (int) $id || (float) $o[1] > (float) $value + 0.0001 || ! isset( $meta[ $oid ] ) ) {
				continue;
			}
			$out[] = array(
				'product_id'   => (int) $meta[ $oid ][0],
				'variation_id' => (int) $meta[ $oid ][1],
				'variation'    => (array) $meta[ $oid ][2],
				'value'        => (float) $o[1],
				'name'         => $o[0],
			);
		}
		return $out;
	}

	/* ---------- cart integration ---------- */

	public static function init() {
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'sync' ), 5 );
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'zero_prices' ), 50 );
		add_filter( 'woocommerce_cart_item_name', array( __CLASS__, 'item_name' ), 20, 3 );
		add_filter( 'woocommerce_cart_item_price', array( __CLASS__, 'item_price' ), 20, 3 );
		add_filter( 'woocommerce_cart_item_subtotal', array( __CLASS__, 'item_subtotal' ), 20, 3 );
		add_filter( 'woocommerce_cart_item_quantity', array( __CLASS__, 'item_quantity' ), 20, 3 );
		add_filter( 'woocommerce_cart_item_remove_link', array( __CLASS__, 'remove_link' ), 20, 2 );
		add_filter( 'woocommerce_cart_item_class', array( __CLASS__, 'row_class' ), 20, 3 );
		add_filter( 'woocommerce_widget_cart_item_quantity', array( __CLASS__, 'mini_quantity' ), 20, 3 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'order_item' ), 10, 3 );
		add_filter( 'woocommerce_order_again_cart_item_data', array( __CLASS__, 'order_again_data' ), 10, 2 );
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'order_again_skip' ), 99, 6 );

		// Under each product in the cart: its gift chip + chooser + "add N more" hint.
		add_action( 'woocommerce_after_cart_item_name', array( __CLASS__, 'line_ui' ), 20, 2 );
		add_action( 'woocommerce_cart_totals_before_order_total', array( __CLASS__, 'totals_row' ) );
		add_action( 'woocommerce_review_order_before_order_total', array( __CLASS__, 'totals_row' ) );
		add_action( 'woocommerce_after_cart_table', array( __CLASS__, 'box' ) );
		add_action( 'woocommerce_single_product_summary', array( __CLASS__, 'product_ticker' ), 11 );
		add_action( 'woocommerce_single_product_summary', array( __CLASS__, 'product_box' ), 12 );
		add_action( 'woocommerce_before_shop_loop_item_title', array( __CLASS__, 'card_ticker' ), 20 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'ticker_style' ) );
		add_filter( 'woocommerce_get_price_html', array( __CLASS__, 'loop_badge' ), 30, 2 );
		add_action( 'wp_ajax_kp_gift_alloc', array( __CLASS__, 'ajax_alloc' ) );
		add_action( 'wp_ajax_nopriv_kp_gift_alloc', array( __CLASS__, 'ajax_alloc' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function is_free( $item ) {
		return ! empty( $item['kp_offer'] );
	}

	/** compute() once per page render (sync() clears it whenever the cart changes). */
	private static $result = null;

	public static function result() {
		if ( null === self::$result && WC()->cart ) {
			self::$result = self::compute( WC()->cart );
		}
		return self::$result ? self::$result : array( 'free' => array(), 'line' => array(), 'alloc' => array(), 'hints' => array() );
	}

	/** Bring the free lines in line with what compute() says. Idempotent; guarded against re-entry. */
	public static function sync( $cart ) {
		if ( self::$busy || ( is_admin() && ! wp_doing_ajax() ) ) {
			return;
		}
		self::$busy   = true;
		self::$result = null;
		$want  = self::compute( $cart )['free'];
		$cfg   = self::config();
		$short = array();
		$plan  = self::plan( $cart->cart_contents, $want, $short );
		$seen  = array();
		foreach ( $cart->cart_contents as $ck => $it ) {
			if ( ! self::is_free( $it ) ) {
				continue;
			}
			$okey = $it['kp_offer'];
			$w    = isset( $plan[ $okey ] ) && ! isset( $seen[ $okey ] ) ? $plan[ $okey ] : null;
			if ( ! $w || (int) $it['product_id'] !== $w['product_id'] || (int) $it['variation_id'] !== $w['variation_id'] ) {
				unset( $cart->cart_contents[ $ck ] );
				continue;
			}
			$seen[ $okey ] = 1;
			$cart->cart_contents[ $ck ]['quantity']       = $w['qty'];
			$cart->cart_contents[ $ck ]['kp_offer_value'] = $w['value'];
			$cart->cart_contents[ $ck ]['kp_offer_label'] = $w['label'];
			$cart->cart_contents[ $ck ]['kp_parent']      = $w['parent'];
			unset( $plan[ $okey ] );
		}
		foreach ( $plan as $okey => $w ) {
			try {
				$key = $cart->add_to_cart( $w['product_id'], $w['qty'], $w['variation_id'], $w['variation'], array(
					'kp_offer'       => $okey,
					'kp_offer_value' => $w['value'],
					'kp_offer_label' => $w['label'],
				) );
			} catch ( Exception $e ) {
				$key = false;
				error_log( '[koushaplus] offer add failed: ' . $e->getMessage() );
			}
			if ( ! $key ) {
				// WooCommerce refused the line (stock, another plugin's rule…): say so under the product.
				$short[ $w['parent'] ] = ( isset( $short[ $w['parent'] ] ) ? $short[ $w['parent'] ] : 0 ) + $w['qty'];
				continue;
			}
			$cart->cart_contents[ $key ]['kp_parent'] = $w['parent'];
			if ( ! empty( $cfg['notify'] ) && ! wp_doing_ajax() && function_exists( 'wc_add_notice' ) ) {
				wc_add_notice( '🎁 ' . KP_Jalali::fa( $w['qty'] ) . ' عدد «' . $w['name'] . '» به‌عنوان هدیه به سبد شما افزوده شد.', 'success' );
			}
		}
		self::$short = $short;
		if ( WC()->session ) {
			WC()->session->set( 'kp_gift_short', $short );
		}
		$cart->cart_contents = self::ordered( $cart->cart_contents );
		self::$busy          = false;
	}

	/** Gift units each paid line earned but could not get (parent cart key => units). */
	private static $short = null;

	public static function short_for( $key ) {
		if ( null === self::$short ) {
			self::$short = WC()->session ? (array) WC()->session->get( 'kp_gift_short', array() ) : array();
		}
		return isset( self::$short[ $key ] ) ? (int) self::$short[ $key ] : 0;
	}

	/**
	 * Concrete gift lines for what compute() wants, within stock: each gift is taken from its
	 * item first, then — when that is out of stock or short — from its stand-ins (alts).
	 * Line keys: the offer key for the item itself, "offer~id" for a stand-in.
	 * Units nothing can cover go to $short (parent cart key => units). Pure apart from wc_get_product().
	 */
	public static function plan( array $contents, array $want, &$short ) {
		$short = array();
		$plan  = array();
		$taken = array();
		$paid  = array();
		foreach ( $contents as $it ) {
			if ( ! self::is_free( $it ) ) {
				$id          = (int) ( $it['variation_id'] ? $it['variation_id'] : $it['product_id'] );
				$paid[ $id ] = ( isset( $paid[ $id ] ) ? $paid[ $id ] : 0 ) + (int) $it['quantity'];
			}
		}
		foreach ( $want as $okey => $w ) {
			$left = (int) $w['qty'];
			$opts = array_merge( array( $w ), isset( $w['alts'] ) ? (array) $w['alts'] : array() );
			foreach ( $opts as $i => $o ) {
				if ( $left <= 0 ) {
					break;
				}
				$id = (int) ( $o['variation_id'] ? $o['variation_id'] : $o['product_id'] );
				$p  = wc_get_product( $id );
				if ( ! $p || ! $p->is_purchasable() || ! $p->is_in_stock() ) {
					continue;
				}
				$room = PHP_INT_MAX;
				if ( $p->managing_stock() && ! $p->backorders_allowed() ) {
					$room = (int) $p->get_stock_quantity() - ( isset( $paid[ $id ] ) ? $paid[ $id ] : 0 ) - ( isset( $taken[ $id ] ) ? $taken[ $id ] : 0 );
				}
				$q = min( $left, $room );
				if ( $q <= 0 ) {
					continue;
				}
				$line = $w;
				unset( $line['alts'] );
				$line['product_id']   = (int) $o['product_id'];
				$line['variation_id'] = (int) $o['variation_id'];
				$line['variation']    = isset( $o['variation'] ) ? (array) $o['variation'] : array();
				$line['value']        = (float) $o['value'];
				$line['name']         = $o['name'];
				$line['qty']          = $q;
				$plan[ 0 === $i ? $okey : $okey . '~' . $id ] = $line;
				$taken[ $id ] = ( isset( $taken[ $id ] ) ? $taken[ $id ] : 0 ) + $q;
				$left        -= $q;
			}
			if ( $left > 0 ) {
				$short[ $w['parent'] ] = ( isset( $short[ $w['parent'] ] ) ? $short[ $w['parent'] ] : 0 ) + $left;
				defined( 'WP_DEBUG' ) && WP_DEBUG && error_log( '[koushaplus] gift short: ' . $left . ' × "' . $w['name'] . '" (' . $okey . ') — not enough stock in the gift item or its stand-ins' );
			}
		}
		return $plan;
	}

	/** Each gift line right after the product that earned it (pure; unit-tested). */
	public static function ordered( array $contents ) {
		$gifts = array();
		$out   = array();
		foreach ( $contents as $k => $it ) {
			if ( ! empty( $it['kp_offer'] ) && ! empty( $it['kp_parent'] ) && isset( $contents[ $it['kp_parent'] ] ) ) {
				$gifts[ $it['kp_parent'] ][ $k ] = $it;
			}
		}
		foreach ( $contents as $k => $it ) {
			if ( ! empty( $it['kp_offer'] ) && ! empty( $it['kp_parent'] ) && isset( $contents[ $it['kp_parent'] ] ) ) {
				continue; // placed with its parent
			}
			$out[ $k ] = $it;
			if ( isset( $gifts[ $k ] ) ) {
				$out += $gifts[ $k ];
			}
		}
		return $out;
	}

	public static function zero_prices( $cart ) {
		foreach ( $cart->get_cart() as $it ) {
			if ( self::is_free( $it ) && ! empty( $it['data'] ) ) {
				$it['data']->add_meta_data( '_kp_offer_free', 1, true );
				$it['data']->set_price( 0 );
			}
		}
	}

	private static function tag( $item ) {
		return '<span class="kp-offer-tag" title="' . esc_attr( isset( $item['kp_offer_label'] ) ? $item['kp_offer_label'] : '' ) . '">🎁 هدیه</span>';
	}

	public static function item_name( $name, $item, $key ) {
		return self::is_free( $item ) ? '<span class="kp-gift-arrow" aria-hidden="true">↲</span> ' . $name . ' ' . self::tag( $item ) : $name;
	}

	/** A gift whose product is in the cart is shown small under that product, so its own row hides. */
	public static function row_class( $class, $item, $key ) {
		if ( ! self::is_free( $item ) ) {
			return $class;
		}
		return $class . ' kp-gift-row' . ( self::nested( $item ) ? ' kp-gift-row--nested' : '' );
	}

	private static function nested( $item ) {
		return function_exists( 'is_cart' ) && is_cart() && ! empty( $item['kp_parent'] ) && WC()->cart && WC()->cart->get_cart_item( $item['kp_parent'] );
	}

	/** Gift lines in the cart that $key earned. */
	private static function gifts_of( $key ) {
		$out = array();
		foreach ( WC()->cart ? WC()->cart->get_cart() : array() as $it ) {
			if ( self::is_free( $it ) && isset( $it['kp_parent'] ) && $it['kp_parent'] === $key && ! empty( $it['data'] ) ) {
				$out[] = $it;
			}
		}
		return $out;
	}

	public static function item_price( $html, $item, $key ) {
		if ( ! self::is_free( $item ) ) {
			return $html;
		}
		return '<del>' . wc_price( (float) $item['kp_offer_value'] ) . '</del> <ins class="kp-free">رایگان</ins>';
	}

	public static function item_subtotal( $html, $item, $key ) {
		if ( ! self::is_free( $item ) ) {
			return $html;
		}
		return '<del>' . wc_price( (float) $item['kp_offer_value'] * (int) $item['quantity'] ) . '</del> <ins class="kp-free">رایگان</ins>';
	}

	public static function item_quantity( $html, $key, $item = null ) {
		if ( null === $item && WC()->cart ) {
			$item = WC()->cart->get_cart_item( $key );
		}
		return ( $item && self::is_free( $item ) ) ? '<span class="kp-offer-qty">' . esc_html( KP_Jalali::fa( (int) $item['quantity'] ) ) . '</span>' : $html;
	}

	public static function remove_link( $link, $key ) {
		$item = WC()->cart ? WC()->cart->get_cart_item( $key ) : null;
		return ( $item && self::is_free( $item ) ) ? '' : $link;
	}

	public static function mini_quantity( $html, $item, $key ) {
		return self::is_free( $item ) ? self::tag( $item ) . ' ' . $html : $html;
	}

	public static function order_item( $item, $key, $values ) {
		if ( ! self::is_free( $values ) ) {
			return;
		}
		$item->add_meta_data( 'هدیه', isset( $values['kp_offer_label'] ) ? $values['kp_offer_label'] : 'هدیه', true );
		$item->add_meta_data( '_kp_offer', $values['kp_offer'], true );
		$item->add_meta_data( '_kp_offer_value', (float) $values['kp_offer_value'], true );
	}

	/** "Order again" must not re-add old bonus lines as paid items (the engine re-adds bonuses). */
	public static function order_again_data( $data, $item ) {
		if ( $item->get_meta( '_kp_offer' ) ) {
			$data['kp_offer_skip'] = 1;
		}
		return $data;
	}

	public static function order_again_skip( $ok, $product_id = 0, $qty = 0, $variation_id = 0, $variations = array(), $data = array() ) {
		return ! empty( $data['kp_offer_skip'] ) ? false : $ok;
	}

	/* ---------- customer-facing ---------- */

	public static function assets() {
		if ( ! function_exists( 'is_cart' ) || ! ( is_cart() || is_checkout() || is_product() ) ) {
			return;
		}
		wp_enqueue_style( 'kp-login', KP_URL . 'assets/kp.css', array(), KP_VERSION );
		wp_enqueue_script( 'kp-offers', KP_URL . 'assets/kp-offers.js', array( 'jquery' ), KP_VERSION, true );
		wp_localize_script( 'kp-offers', 'KPOffer', array(
			'ajax'   => admin_url( 'admin-ajax.php' ),
			'nonce'  => wp_create_nonce( 'kp_offer' ),
			'symbol' => html_entity_decode( get_woocommerce_currency_symbol() ),
		) );
	}

	/** Under a product in the cart: "🎁 N هدیه" + "تغییر هدیه" (chooser), or "add N more" hint. */
	public static function line_ui( $item, $key ) {
		if ( self::is_free( $item ) || ! is_cart() ) {
			return;
		}
		$res   = self::result();
		$gifts = self::gifts_of( $key );
		$l     = isset( $res['line'][ $key ] ) ? $res['line'][ $key ] : array( 'n' => 0, 'arid' => '', 'hint' => '' );
		if ( ! $gifts && $l['n'] <= 0 && '' === $l['hint'] ) {
			return;
		}
		$a     = '' !== $l['arid'] && isset( $res['alloc'][ $l['arid'] ] ) ? $res['alloc'][ $l['arid'] ] : null;
		$got   = 0;
		foreach ( $gifts as $g ) {
			$got += (int) $g['quantity'];
		}
		$short = max( 0, min( (int) $l['n'], self::short_for( $key ) ) );
		echo '<div class="kp-line-gift">';
		if ( $l['n'] > 0 || $gifts ) {
			echo '<div class="kp-line-gift__head"><span class="kp-line-gift__chip">🎁 ' . esc_html( KP_Jalali::fa( max( $got, (int) $l['n'] - $short ) ) ) . ' هدیهٔ رایگان' . ( $a && $a['custom'] ? ' · انتخاب شما' : '' ) . '</span>';
			if ( $a && count( $a['options'] ) > 1 ) {
				echo '<button type="button" class="kp-line-gift__toggle" aria-expanded="false">تغییر هدیه</button>';
			}
			echo '</div>';
		}
		if ( $gifts ) {
			$own = (int) ( $item['variation_id'] ? $item['variation_id'] : $item['product_id'] );
			echo '<ul class="kp-gift-mini">';
			foreach ( $gifts as $g ) {
				$p    = $g['data'];
				$same = (int) ( $g['variation_id'] ? $g['variation_id'] : $g['product_id'] ) === $own;
				echo '<li class="kp-gift-mini__item" title="' . esc_attr( $p->get_name() ) . '">';
				echo '<span class="kp-gift-mini__img">' . $p->get_image( array( 36, 36 ) ) . '</span>'; // phpcs:ignore -- WooCommerce image HTML
				echo '<span class="kp-gift-mini__name">' . esc_html( $same ? 'از همین کالا' : $p->get_name() ) . '</span>';
				echo '<span class="kp-gift-mini__qty">× ' . esc_html( KP_Jalali::fa( (int) $g['quantity'] ) ) . '</span>';
				echo '<span class="kp-gift-mini__price"><del>' . wp_kses_post( wc_price( (float) $g['kp_offer_value'] * (int) $g['quantity'] ) ) . '</del> <b>رایگان</b></span>';
				echo '</li>';
			}
			echo '</ul>';
		}
		if ( $short > 0 ) {
			echo '<div class="kp-line-gift__warn">⚠️ موجودی کالای هدیه برای ' . esc_html( KP_Jalali::fa( $short ) ) . ' هدیه کافی نیست' . ( $a && count( $a['options'] ) > 1 ? '؛ با «تغییر هدیه» کالای دیگری بردارید.' : '؛ به‌محض تأمین موجودی افزوده می‌شود.' ) . '</div>';
		}
		if ( $a && count( $a['options'] ) > 1 ) {
			self::alloc_form( $l['arid'], $a, true );
		}
		if ( '' !== $l['hint'] ) {
			echo '<div class="kp-line-gift__hint">' . esc_html( $l['hint'] ) . '</div>';
		}
		echo '</div>';
	}

	/** One line in the totals: what the gifts are worth. */
	public static function totals_row() {
		if ( ! WC()->cart ) {
			return;
		}
		$value = 0.0;
		foreach ( WC()->cart->get_cart() as $it ) {
			if ( self::is_free( $it ) ) {
				$value += (float) $it['kp_offer_value'] * (int) $it['quantity'];
			}
		}
		if ( $value > 0 ) {
			echo '<tr class="kp-gift-total"><th>🎁 ارزش هدیه‌های شما</th><td data-title="هدیه">' . wp_kses_post( wc_price( $value ) ) . ' <small>رایگان</small></td></tr>';
		}
	}

	/** Only for rules that count a whole group together: their chooser and hint below the table. */
	public static function box() {
		$res      = self::result();
		$attached = array_filter( wp_list_pluck( $res['line'], 'arid' ) );
		$loose    = array_diff_key( $res['alloc'], array_flip( $attached ) );
		if ( ! $loose && ! $res['hints'] ) {
			return;
		}
		echo '<div class="kp-offers-box">';
		foreach ( $loose as $rid => $a ) {
			if ( count( $a['options'] ) > 1 ) {
				self::alloc_form( $rid, $a, false );
			}
		}
		foreach ( $res['hints'] as $h ) {
			echo '<p class="kp-offers-box__hint">💡 ' . esc_html( $h ) . '</p>';
		}
		echo '</div>';
	}

	/** The gift chooser: split N gifts over same-kind items of the gift's (lowest) price. */
	private static function alloc_form( $rid, array $a, $compact ) {
		printf(
			'<div class="kp-alloc%s" data-rule="%s" data-n="%d" data-budget="%s"%s>',
			$compact ? ' kp-alloc--line' : '',
			esc_attr( $rid ),
			(int) $a['n'],
			esc_attr( $a['budget'] ),
			$compact ? ' hidden' : ''
		);
		if ( ! $compact ) {
			echo '<p class="kp-alloc__title">🎯 ' . esc_html( KP_Jalali::fa( $a['n'] ) ) . ' هدیهٔ «' . esc_html( $a['label'] ) . '»</p>';
		}
		echo '<p class="kp-alloc__help">' . esc_html( KP_Jalali::fa( $a['n'] ) ) . ' هدیه را میان این کالاهای هم‌نوع و هم‌قیمت بچینید.</p>';
		echo '<ul class="kp-alloc__list">';
		foreach ( $a['options'] as $id => $o ) {
			$q = isset( $a['current'][ $id ] ) ? (int) $a['current'][ $id ] : 0;
			echo '<li><span class="kp-alloc__name">' . esc_html( $o[0] ) . '<small>' . wp_kses_post( wc_price( $o[1] ) ) . '</small></span>';
			echo '<span class="kp-alloc__qty"><button type="button" class="kp-alloc__minus" aria-label="یکی کمتر">−</button><input type="number" min="0" max="' . (int) $a['n'] . '" value="' . (int) $q . '" data-id="' . (int) $id . '" data-price="' . esc_attr( $o[1] ) . '" inputmode="numeric" aria-label="' . esc_attr( 'شمار هدیه از ' . $o[0] ) . '"><button type="button" class="kp-alloc__plus" aria-label="یکی بیشتر">+</button></span></li>';
		}
		echo '</ul>';
		echo '<p class="kp-alloc__sum" aria-live="polite"></p>';
		echo '<p class="kp-alloc__actions"><button type="button" class="button kp-alloc__save">ثبت</button>';
		if ( $a['custom'] ) {
			echo ' <button type="button" class="kp-link kp-alloc__reset">هدیه از همین کالا</button>';
		}
		echo ' <button type="button" class="kp-link kp-alloc__clear">از نو</button></p></div>';
	}

	public static function ajax_alloc() {
		check_ajax_referer( 'kp_offer', 'nonce' );
		$rid = isset( $_POST['rule'] ) ? sanitize_key( wp_unslash( $_POST['rule'] ) ) : ''; // phpcs:ignore
		if ( ! WC()->session || '' === $rid ) {
			wp_send_json_error();
		}
		$all = (array) WC()->session->get( 'kp_gift_alloc', array() );
		if ( ! empty( $_POST['reset'] ) ) { // phpcs:ignore
			unset( $all[ $rid ] );
		} else {
			$raw   = isset( $_POST['alloc'] ) ? json_decode( wp_unslash( $_POST['alloc'] ), true ) : array(); // phpcs:ignore
			$clean = array();
			foreach ( (array) $raw as $id => $q ) {
				if ( (int) $q > 0 ) {
					$clean[ (int) $id ] = min( 1000, (int) $q );
				}
			}
			$all[ $rid ] = $clean; // compute() checks the sum and the price cap again
		}
		WC()->session->set( 'kp_gift_alloc', $all );
		wp_send_json_success();
	}

	/** Offers that apply to $product, as display lines. */
	public static function offers_for( $product ) {
		$lines = array();
		$cfg   = self::config();
		if ( self::audience_ok( $cfg['product_aud'] ) ) {
			list( $tiers ) = self::product_tiers( $product );
			if ( ! $tiers && $product->is_type( 'variable' ) ) {
				foreach ( $product->get_children() as $vid ) {
					$v = wc_get_product( $vid );
					if ( $v && self::parse_tiers( $v->get_meta( self::META, true ) ) ) {
						$lines[] = 'برخی گونه‌های این کالا هدیه دارند؛ گونه را انتخاب کنید.';
						break;
					}
				}
			}
			if ( $tiers ) {
				$lines[] = 'خرید ' . self::tiers_text( $tiers ) . ( ! empty( $cfg['repeat_product'] ) ? ' (تکرارشونده)' : '' );
			}
		}
		foreach ( self::active_rules() as $r ) {
			if ( self::in_rule( $product, $r ) ) {
				$lines[] = ( $r['full'] ? 'با خرید همهٔ کالاهای «' . self::rule_label( $r ) . '»' . ( $r['full_min'] > 1 ? ' (از هر کدام ' . KP_Jalali::fa( $r['full_min'] ) . ' عدد)' : '' ) . ' — ' : '' ) . ( 'jur' === $r['count'] ? 'از هر کالای «' . self::rule_label( $r ) . '» (جور، هر رنگ جداگانه)' : 'از کالاهای هم‌نوع «' . self::rule_label( $r ) . '» (ناجور)' ) . ': ' . self::tiers_text( $r['tiers'] ) . ( $r['end'] ? ' — تا ' . KP_Jalali::from_ymd( $r['end'] ) : '' );
			}
		}
		return $lines;
	}

	public static function product_box() {
		global $product;
		if ( ! $product ) {
			return;
		}
		$lines = self::offers_for( $product );
		if ( ! $lines ) {
			return;
		}
		$cfg = self::config();
		list( $tiers, $sid ) = self::audience_ok( $cfg['product_aud'] ) ? self::product_tiers( $product ) : array( array(), 0 );
		$rep = ! empty( $cfg['repeat_product'] );
		echo '<div class="kp-offer-product"><b>🎁 هدیهٔ کالایی ویژهٔ همکار</b>';
		if ( $tiers ) {
			// Table of counts: every tier, plus a couple of repeats of the top tier.
			$rows = array();
			foreach ( $tiers as $t ) {
				$rows[ $t[0] ] = self::free_for( $t[0], $tiers, $rep );
			}
			if ( $rep ) {
				$top = end( $tiers );
				for ( $m = 2; $m <= 3; $m++ ) {
					$rows[ $top[0] * $m ] = self::free_for( $top[0] * $m, $tiers, $rep );
				}
			}
			echo '<table class="kp-gift-table"><thead><tr><th>تعداد خرید</th><th>هدیه</th><th>جمع دریافتی</th></tr></thead><tbody>';
			foreach ( $rows as $q => $f ) {
				echo '<tr><td>' . esc_html( KP_Jalali::fa( $q ) ) . ' عدد</td><td><b>' . esc_html( KP_Jalali::fa( $f ) ) . '</b> عدد رایگان</td><td>' . esc_html( KP_Jalali::fa( $q + $f ) ) . ' عدد</td></tr>';
			}
			echo '</tbody></table>';

			$in_cart = 0;
			if ( WC()->cart ) {
				foreach ( WC()->cart->get_cart() as $it ) {
					if ( ! self::is_free( $it ) && ! empty( $it['data'] ) ) {
						list( , $other ) = self::product_tiers( $it['data'] );
						if ( $other === $sid ) {
							$in_cart += (int) $it['quantity'];
						}
					}
				}
			}
			printf(
				'<p class="kp-gift-live" data-tiers="%s" data-repeat="%d" data-incart="%d" aria-live="polite"></p>',
				esc_attr( wp_json_encode( $tiers ) ),
				$rep ? 1 : 0,
				(int) $in_cart
			);
			if ( $in_cart ) {
				echo '<p class="kp-gift-cart">در سبد شما: ' . esc_html( KP_Jalali::fa( $in_cart ) ) . ' عدد ← <b>' . esc_html( KP_Jalali::fa( self::free_for( $in_cart, $tiers, $rep ) ) ) . '</b> هدیه</p>';
			}
			if ( ! empty( $cfg['gift_choose'] ) ) {
				echo '<p class="kp-gift-mix">💡 ' . ( 'jur' === $cfg['product_count'] ? 'هر رنگ جداگانه شمرده می‌شود و هدیه از همان رنگ است.' : 'رنگ‌ها با هم شمرده می‌شوند و هدیه از ارزان‌ترین رنگی است که برداشته‌اید؛ در سبد می‌توانید رنگ هدیه را عوض کنید.' ) . '</p>';
			}
			array_shift( $lines ); // the tier line is already shown as a table
		}
		if ( $lines ) {
			echo '<ul>';
			foreach ( $lines as $l ) {
				echo '<li>' . esc_html( $l ) . '</li>';
			}
			echo '</ul>';
		}
		echo '<small>کالای هدیه خودکار و رایگان به سبد افزوده می‌شود.</small></div>';
	}

	/* ---------- moving offer ribbon (single product + shop cards) ---------- */

	/** Products that already show the ribbon on this page (their small price badge is then redundant). */
	private static $ticked = array();

	/** Short phrases for the ribbon: «خرید ۶ عدد = ۱ هدیهٔ رایگان», … */
	public static function ticker_items( $product ) {
		static $cache = array();
		$id = $product->get_id();
		if ( isset( $cache[ $id ] ) ) {
			return $cache[ $id ];
		}
		$items = array();
		$cfg   = self::config();
		if ( self::audience_ok( $cfg['product_aud'] ) ) {
			list( $tiers ) = self::product_tiers( $product );
			if ( ! $tiers && $product->is_type( 'variable' ) ) {
				foreach ( $product->get_children() as $vid ) {
					$v  = wc_get_product( $vid );
					$vt = $v ? self::parse_tiers( $v->get_meta( self::META, true ) ) : array();
					if ( $vt ) {
						$tiers   = $vt;
						$items[] = 'برخی گونه‌ها هدیه دارند';
						break;
					}
				}
			}
			foreach ( $tiers as $t ) {
				$items[] = 'خرید ' . KP_Jalali::fa( $t[0] ) . ' عدد = ' . KP_Jalali::fa( $t[1] ) . ' هدیهٔ رایگان';
			}
			if ( $tiers && ! empty( $cfg['repeat_product'] ) ) {
				$top     = end( $tiers );
				$items[] = 'تکرارشونده: خرید ' . KP_Jalali::fa( $top[0] * 2 ) . ' عدد = ' . KP_Jalali::fa( self::free_for( $top[0] * 2, $tiers, true ) ) . ' هدیه';
			}
		}
		foreach ( self::active_rules() as $r ) {
			if ( ! self::in_rule( $product, $r ) ) {
				continue;
			}
			$label = self::rule_label( $r );
			foreach ( $r['tiers'] as $t ) {
				$items[] = ( $r['full'] ? 'خرید کامل «' . $label . '»: ' : '' ) . KP_Jalali::fa( $t[0] ) . ' عدد از «' . $label . '»' . ( 'jur' === $r['count'] ? ' (جور)' : ' (ناجور)' ) . ' = ' . KP_Jalali::fa( $t[1] ) . ' هدیه';
			}
			if ( $r['end'] ) {
				$items[] = 'آفر «' . $label . '» تا ' . KP_Jalali::from_ymd( $r['end'] );
			}
		}
		if ( $items && KP_Pricing::is_colleague() ) {
			$items[] = 'ویژهٔ همکاران';
		}
		return $cache[ $id ] = $items;
	}

	/** The ribbon: a fixed «🎁 آفر» label and the phrases running past it; still for reduced motion. */
	public static function ticker_html( array $items, $mod ) {
		$one = '';
		foreach ( $items as $t ) {
			$one .= '<span class="kp-ticker__item">' . esc_html( $t ) . '</span><span class="kp-ticker__sep" aria-hidden="true">✦</span>';
		}
		// Long enough that one group fills the strip, then twice for a seamless loop.
		$group = str_repeat( $one, max( 1, (int) ceil( 4 / count( $items ) ) ) );
		$len   = mb_strlen( wp_strip_all_tags( $group ) );
		return sprintf(
			'<div class="kp-ticker kp-ticker--%1$s" role="note" aria-label="%2$s" style="--kp-ticker-dur:%3$ss"><span class="kp-ticker__label" aria-hidden="true">🎁 آفر</span><div class="kp-ticker__viewport" aria-hidden="true"><div class="kp-ticker__track"><span class="kp-ticker__group">%4$s</span><span class="kp-ticker__group">%4$s</span></div></div></div>',
			esc_attr( $mod ),
			esc_attr( 'آفر هدیه: ' . implode( '، ', $items ) ),
			esc_attr( max( 10, round( $len * ( 'card' === $mod ? 0.16 : 0.2 ) ) ) ),
			$group
		);
	}

	/** Small stylesheet on every front page: product cards appear on home, shop, categories, related… */
	public static function ticker_style() {
		wp_enqueue_style( 'kp-ticker', KP_URL . 'assets/kp-ticker.css', array(), KP_VERSION );
	}

	/** Single product: right under the price, before the gift table and the buy button. */
	public static function product_ticker() {
		global $product;
		if ( ! $product instanceof WC_Product ) {
			return;
		}
		$items = self::ticker_items( $product );
		if ( $items ) {
			echo self::ticker_html( $items, 'single' ); // phpcs:ignore -- escaped in ticker_html()
		}
	}

	/** Shop / category / related cards: a thin ribbon across the bottom of the photo. */
	public static function card_ticker() {
		global $product;
		if ( ! $product instanceof WC_Product ) {
			return;
		}
		$items = self::ticker_items( $product );
		if ( $items ) {
			self::$ticked[ $product->get_id() ] = 1;
			echo self::ticker_html( $items, 'card' ); // phpcs:ignore -- escaped in ticker_html()
		}
	}

	public static function loop_badge( $html, $product ) {
		if ( is_admin() || isset( self::$ticked[ $product->get_id() ] ) || ( is_product() && get_queried_object_id() === $product->get_id() ) ) {
			return $html;
		}
		static $cache = array();
		$id = $product->get_id();
		if ( ! isset( $cache[ $id ] ) ) {
			$cache[ $id ] = (bool) self::offers_for( $product );
		}
		return $cache[ $id ] ? $html . ' <span class="kp-offer-tag">🎁 هدیه</span>' : $html;
	}
}
