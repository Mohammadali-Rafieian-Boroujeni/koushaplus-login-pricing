<?php
defined( 'ABSPATH' ) || exit;

/**
 * Brand filter ("سرند برند") for the WooCommerce brand widget (woocommerce_brand_nav).
 *
 * The bug it fixes (1.26.0): on a brand archive (/brand/tyra/) WooCommerce builds the link of
 * every other brand as /brand/tyra/?filter_product_brand=384 — "brand 384 inside Tyra", which
 * is always empty ("هیچ محصولی یافت نشد"). Here:
 *  - On a brand archive, picking another brand goes to that brand's own archive (/brand/pieer/),
 *    keeping the other filters (price, stock, order, attributes). Picking two or more
 *    (old or hand-made links) goes to the shop with those brands, which WooCommerce ORs.
 *  - An old link of that empty shape that is opened directly is redirected (301) the same way.
 *  - On the shop and on category pages nothing changes in behaviour: brands are multi-select.
 *
 * Design: the current brand is shown at the top as chosen (WooCommerce hides it), brands look
 * like radio buttons on a brand archive (one brand at a time) and like checkboxes elsewhere
 * (several at once), counts are pills, the list scrolls past a height, and a search box
 * appears when there are more than SEARCH_FROM brands.
 */
class KP_Brand_Filter {

	const TAX         = 'product_brand';
	const ARG         = 'filter_product_brand';
	const SEARCH_FROM = 9;

	/** Query args that belong to the brand filter or to paging and are dropped when moving. */
	const DROP = array( 'filter_product_brand', 'query_type_product_brand', 'paged', 'product-page' );

	/**
	 * Where a brand-filter link on a brand archive should really go. Pure; unit-tested.
	 *
	 * @param string   $link       Link WooCommerce built (base URL + query).
	 * @param int      $current_id Brand of the archive being viewed.
	 * @param callable $term_url   fn( int $term_id ): string|null — archive URL of a brand.
	 * @param string   $shop_url   Shop URL (used when several brands are chosen).
	 * @return string The link to use; $link unchanged when it is not a brand-filter link.
	 */
	public static function rewrite( $link, $current_id, $term_url, $shop_url ) {
		$parts = parse_url( (string) $link );
		if ( empty( $parts['query'] ) ) {
			return $link;
		}
		parse_str( $parts['query'], $args );
		if ( ! isset( $args[ self::ARG ] ) || is_array( $args[ self::ARG ] ) ) {
			return $link;
		}

		$ids = array_map( 'intval', explode( ',', (string) $args[ self::ARG ] ) );
		$ids = array_values( array_unique( array_filter( $ids, function ( $id ) use ( $current_id ) {
			return $id > 0 && $id !== (int) $current_id;
		} ) ) );

		foreach ( self::DROP as $k ) {
			unset( $args[ $k ] );
		}
		$fragment = isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '';

		if ( 1 === count( $ids ) ) {
			$base = call_user_func( $term_url, $ids[0] );
			if ( ! $base ) {
				return $link;
			}
		} elseif ( count( $ids ) > 1 ) {
			$base                = $shop_url;
			$args[ self::ARG ]   = implode( ',', $ids );
			$args['filtering']   = 1;
		} else {
			$base = call_user_func( $term_url, (int) $current_id );
			if ( ! $base ) {
				return $link;
			}
		}

		// Woodmart's "filtering" flag only means something while another filter is still on.
		if ( isset( $args['filtering'] ) && 1 === count( $args ) ) {
			unset( $args['filtering'] );
		}
		return self::with_query( $base, $args ) . $fragment;
	}

	/** $base with $args appended (keeps commas readable, like WooCommerce's own links). */
	public static function with_query( $base, array $args ) {
		$base = (string) $base;
		if ( ! $args ) {
			return $base;
		}
		$q = str_replace( '%2C', ',', http_build_query( $args, '', '&', PHP_QUERY_RFC3986 ) );
		return $base . ( false === strpos( $base, '?' ) ? '?' : '&' ) . $q;
	}

	/**
	 * Adds the chosen current brand, the mode flag and the search box to the widget's HTML.
	 * Pure (no WordPress calls); unit-tested.
	 *
	 * @param string     $html    Widget HTML.
	 * @param string     $mode    'single' (brand archive) or 'multi'.
	 * @param array|null $current array( 'name' => , 'url' => , 'count' => ) or null.
	 */
	public static function decorate( $html, $mode, $current = null ) {
		$needle = 'class="wc-brand-list-layered-nav-' . self::TAX . '"';
		$pos    = strpos( (string) $html, $needle );
		if ( false === $pos ) {
			return $html;
		}
		$open_end = strpos( $html, '>', $pos );
		if ( false === $open_end ) {
			return $html;
		}

		$items = substr_count( $html, 'wc-layered-nav-term' ) + ( $current ? 1 : 0 );
		$attr  = 'class="wc-brand-list-layered-nav-' . self::TAX . ' kp-brand-nav" data-kp-mode="' . ( 'single' === $mode ? 'single' : 'multi' ) . '"';

		$first = '';
		if ( $current ) {
			$first = '<li class="wc-layered-nav-term chosen kp-brand-current"><a href="' . self::esc_attr( $current['url'] ) . '" title="' . self::esc_attr( 'نمایش همهٔ برندها' ) . '">'
				. self::esc_html( $current['name'] ) . '</a> <span class="count">' . self::esc_html( $current['count'] ) . '</span></li>';
		}

		$search = '';
		if ( $items >= self::SEARCH_FROM ) {
			$search = '<div class="kp-brand-search"><input type="search" placeholder="' . self::esc_attr( 'جست‌وجوی برند…' ) . '" aria-label="' . self::esc_attr( 'جست‌وجوی برند' ) . '" autocomplete="off"></div>';
		}

		$ul_start = strrpos( substr( $html, 0, $pos ), '<ul' );
		if ( false === $ul_start ) {
			return $html;
		}

		return substr( $html, 0, $ul_start )
			. $search
			. substr( $html, $ul_start, $pos - $ul_start ) . $attr . substr( $html, $pos + strlen( $needle ), $open_end + 1 - $pos - strlen( $needle ) )
			. $first
			. substr( $html, $open_end + 1 )
			. ( $search ? '<p class="kp-brand-empty" hidden>' . self::esc_html( 'برندی یافت نشد.' ) . '</p>' : '' );
	}

	private static function esc_attr( $s ) {
		return function_exists( 'esc_attr' ) ? esc_attr( $s ) : htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
	}

	private static function esc_html( $s ) {
		return function_exists( 'esc_html' ) ? esc_html( $s ) : htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
	}

	/* ------------------------------------------------------------------ WordPress side */

	public static function init() {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		add_filter( 'woocommerce_layered_nav_link', array( __CLASS__, 'filter_link' ), 20 );
		add_filter( 'woocommerce_layered_nav_count', array( __CLASS__, 'filter_count' ), 20, 3 );
		add_filter( 'elementor/widget/render_content', array( __CLASS__, 'elementor_widget' ), 20, 2 );
		add_action( 'template_redirect', array( __CLASS__, 'redirect_empty' ), 5 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/** Brand of the archive being viewed, or 0. */
	public static function current_id() {
		if ( ! taxonomy_exists( self::TAX ) || ! is_tax( self::TAX ) ) {
			return 0;
		}
		$term = get_queried_object();
		return ( $term instanceof WP_Term ) ? (int) $term->term_id : 0;
	}

	private static function term_url( $id ) {
		$url = get_term_link( (int) $id, self::TAX );
		return is_wp_error( $url ) ? null : $url;
	}

	private static function shop_url() {
		$url = get_post_type_archive_link( 'product' );
		return $url ? $url : home_url( '/' );
	}

	public static function filter_link( $link ) {
		$current = self::current_id();
		if ( ! $current ) {
			return $link;
		}
		return self::rewrite( $link, $current, array( __CLASS__, 'term_url' ), self::shop_url() );
	}

	/** Count as a plain number (the pill draws the shape); only for brand terms. */
	public static function filter_count( $html, $count = 0, $term = null ) {
		if ( ! ( $term instanceof WP_Term ) || self::TAX !== $term->taxonomy ) {
			return $html;
		}
		return '<span class="count">' . esc_html( number_format_i18n( absint( $count ) ) ) . '</span>';
	}

	/** Old links of the empty shape (/brand/a/?filter_product_brand=b) → the right page. */
	public static function redirect_empty() {
		if ( empty( $_GET[ self::ARG ] ) || is_admin() || wp_doing_ajax() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$current = self::current_id();
		if ( ! $current ) {
			return;
		}
		$base = self::term_url( $current );
		if ( ! $base ) {
			return;
		}
		$args   = wc_clean( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$from   = self::with_query( $base, is_array( $args ) ? $args : array() );
		$target = self::rewrite( $from, $current, array( __CLASS__, 'term_url' ), self::shop_url() );
		if ( $target && $target !== $from ) {
			wp_safe_redirect( $target, 301 );
			exit;
		}
	}

	/** Elementor's "WordPress widget" wrapper for the WooCommerce brand filter. */
	public static function elementor_widget( $content, $widget ) {
		if ( ! is_object( $widget ) || ! method_exists( $widget, 'get_name' ) || 'wp-widget-woocommerce_brand_nav' !== $widget->get_name() ) {
			return $content;
		}
		return self::decorate_for_request( $content );
	}

	public static function decorate_for_request( $html ) {
		$current_id = self::current_id();
		$current    = null;
		if ( $current_id ) {
			$term    = get_term( $current_id, self::TAX );
			$args    = wc_clean( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$args    = is_array( $args ) ? array_diff_key( $args, array_flip( self::DROP ) ) : array();
			if ( isset( $args['filtering'] ) && 1 === count( $args ) ) {
				unset( $args['filtering'] );
			}
			global $wp_query;
			$current = array(
				'name'  => $term && ! is_wp_error( $term ) ? $term->name : '',
				'url'   => self::with_query( self::shop_url(), $args ),
				'count' => number_format_i18n( $wp_query ? (int) $wp_query->found_posts : 0 ),
			);
		}
		return self::decorate( $html, $current_id ? 'single' : 'multi', $current );
	}

	public static function assets() {
		if ( ! function_exists( 'is_woocommerce' ) || ! ( is_shop() || is_product_taxonomy() ) ) {
			return;
		}
		wp_enqueue_style( 'kp-brand-filter', KP_URL . 'assets/kp-brand-filter.css', array(), KP_VERSION );
		wp_enqueue_script( 'kp-brand-filter', KP_URL . 'assets/kp-brand-filter.js', array(), KP_VERSION, true );
	}
}
