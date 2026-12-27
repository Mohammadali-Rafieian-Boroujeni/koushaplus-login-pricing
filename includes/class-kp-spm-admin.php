<?php
defined( 'ABSPATH' ) || exit;

/**
 * مرکز عملکرد — manager dashboard and per-marketer analytical profile (roadmap step 3).
 *
 *  - Reads only kp_stats_daily (through KP_Spm_Stats) and the commission ledger; never scans orders.
 *  - Read-only GET screens (filters and sorting only): capability kp_spm_view, every request value
 *    whitelisted or parsed, every output escaped. Nothing is changed here, so there are no forms
 *    that need a nonce.
 *  - Thresholds for «drop» and «needs follow-up» are constants, filterable with
 *    kp_spm_dashboard_thresholds (configurable alerts come in step 9).
 *  - Charts: hand-written inline SVG, no library.
 * Pure helpers (period parsing, rates, drop / follow-up detection, sorting, chart) are unit-tested.
 */
class KP_Spm_Admin {

	const DROP_PCT      = 30;  // sales fell by at least this percent vs. the previous period
	const DROP_MIN_PREV = 0;   // … and the previous period's sales were at least this much
	const IDLE_DAYS     = 14;  // no activity for this many days → needs follow-up
	const NO_SALE_DAYS  = 7;   // «active but no sale» is judged only for periods this long or longer
	const ROOKIE_DAYS   = 90;  // newcomer window (rookie league in step 6)
	const TOP_N         = 5;
	const MAX_DAYS      = 731; // longest custom range
	const CHART_POINTS  = 62;  // more days than this are grouped into weeks / months

	/* ---------- settings ---------- */

	public static function thresholds() {
		$d = array(
			'drop_pct'      => self::DROP_PCT,
			'drop_min_prev' => self::DROP_MIN_PREV,
			'idle_days'     => self::IDLE_DAYS,
			'no_sale_days'  => self::NO_SALE_DAYS,
			'rookie_days'   => self::ROOKIE_DAYS,
			'top_n'         => self::TOP_N,
		);
		$t = array_merge( $d, (array) apply_filters( 'kp_spm_dashboard_thresholds', $d ) );
		return array_map( 'floatval', array_intersect_key( $t, $d ) );
	}

	public static function periods() {
		return array(
			'day'    => __( 'امروز', 'koushaplus' ),
			'week'   => __( '۷ روز', 'koushaplus' ),
			'month'  => __( '۳۰ روز', 'koushaplus' ),
			'year'   => __( '۳۶۵ روز', 'koushaplus' ),
			'custom' => __( 'بازهٔ دلخواه', 'koushaplus' ),
		);
	}

	/* ---------- pure helpers (unit-tested) ---------- */

	/**
	 * Period from request values: period (day|week|month|year|custom), jf / jt (Jalali «1405/09/01»,
	 * Persian digits allowed). Returns KP_Spm_Stats::range() + period + error (custom dates invalid →
	 * last 30 days). A custom range longer than MAX_DAYS keeps its end and is cut to MAX_DAYS.
	 */
	public static function parse_period( array $q, $today ) {
		$p    = isset( $q['period'] ) && is_scalar( $q['period'] ) ? strtolower( (string) $q['period'] ) : 'month';
		$p    = isset( self::periods()[ $p ] ) ? $p : 'month';
		$from = '';
		$to   = '';
		$err  = false;
		if ( 'custom' === $p ) {
			$from = KP_Jalali::parse( isset( $q['jf'] ) && is_scalar( $q['jf'] ) ? (string) $q['jf'] : '' );
			$to   = KP_Jalali::parse( isset( $q['jt'] ) && is_scalar( $q['jt'] ) ? (string) $q['jt'] : '' );
			if ( '' === $from || '' === $to ) {
				$err = true;
				$p   = 'month';
			} else {
				if ( $from > $to ) {
					list( $from, $to ) = array( $to, $from );
				}
				if ( self::days_between( $from, $to ) + 1 > self::MAX_DAYS ) {
					$from = gmdate( 'Y-m-d', strtotime( $to ) - ( self::MAX_DAYS - 1 ) * DAY_IN_SECONDS );
				}
			}
		}
		$r           = KP_Spm_Stats::range( $p, $today, $from, $to );
		$r['period'] = $p;
		$r['error']  = $err;
		return $r;
	}

	/** Whole days from $a to $b (Y-m-d). */
	public static function days_between( $a, $b ) {
		return (int) round( ( strtotime( $b ) - strtotime( $a ) ) / DAY_IN_SECONDS );
	}

	/** $part as a percent of $whole (1 decimal); null when $whole is 0. */
	public static function rate( $part, $whole ) {
		return (float) $whole > 0 ? round( (float) $part / (float) $whole * 100, 1 ) : null;
	}

	/** Conversion: first purchases in the period ÷ new customers in the same period. */
	public static function conversion( $first_orders, $new_customers ) {
		return self::rate( $first_orders, $new_customers );
	}

	/** Repeat-purchase rate: repeat sales ÷ all completed sales. */
	public static function repeat_rate( $repeat_orders, $first_orders ) {
		return self::rate( $repeat_orders, (float) $first_orders + (float) $repeat_orders );
	}

	/** Notable drop: previous sales > 0 and ≥ $min_prev, and sales fell by at least $pct percent. */
	public static function is_drop( $now, $prev, $pct, $min_prev = 0 ) {
		$g = KP_Spm_Stats::growth( $now, $prev );
		return (float) $prev > 0 && (float) $prev >= (float) $min_prev && null !== $g && $g <= -abs( (float) $pct );
	}

	/**
	 * Why a marketer needs follow-up ('' = no):
	 *  never   — no activity ever, and joined at least idle_days ago (or join date unknown);
	 *  idle    — last active day is idle_days or more before $today;
	 *  no_sale — active in the period but no completed sale (periods of no_sale_days days or more).
	 */
	public static function follow_up( $last_day, $since_day, $today, $active_days, $sales_count, $period_days, array $t ) {
		if ( '' === (string) $last_day ) {
			return ( '' === (string) $since_day || self::days_between( $since_day, $today ) >= $t['idle_days'] ) ? 'never' : '';
		}
		if ( self::days_between( $last_day, $today ) >= $t['idle_days'] ) {
			return 'idle';
		}
		if ( $active_days > 0 && $sales_count <= 0 && $period_days >= $t['no_sale_days'] ) {
			return 'no_sale';
		}
		return '';
	}

	/** Columns the per-marketer table can be sorted by. */
	public static function sortable() {
		return array( 'name', 'level', 'active_days', 'new_customers', 'orders', 'sales_count', 'sales', 'commission', 'points', 'conversion', 'growth' );
	}

	/** Sort rows by a whitelisted key (unknown → sales), asc|desc; null values always last; ties by uid. */
	public static function sort_rows( array $rows, $key, $dir ) {
		$key = in_array( $key, self::sortable(), true ) ? $key : 'sales';
		$m   = 'asc' === $dir ? 1 : -1;
		usort( $rows, function ( $a, $b ) use ( $key, $m ) {
			$x = $a[ $key ];
			$y = $b[ $key ];
			if ( null === $x || null === $y ) {
				return null === $x && null === $y ? $a['uid'] <=> $b['uid'] : ( null === $x ? 1 : -1 );
			}
			$c = 'name' === $key ? strcmp( (string) $x, (string) $y ) : ( (float) $x <=> (float) $y );
			return $c ? $c * $m : $a['uid'] <=> $b['uid'];
		} );
		return $rows;
	}

	/**
	 * Chart points over [from, to]: missing days are 0; more than CHART_POINTS days are grouped into
	 * 7-day (or, beyond 7 × CHART_POINTS days, 30-day) buckets. List of array( from, to, value ).
	 */
	public static function chart_points( array $series, $from, $to, $field = 'sales' ) {
		$n    = self::days_between( $from, $to ) + 1;
		$size = $n <= self::CHART_POINTS ? 1 : ( $n <= self::CHART_POINTS * 7 ? 7 : 30 );
		$t0   = strtotime( $from );
		$out  = array();
		for ( $i = 0; $i < $n; $i += $size ) {
			$last = min( $n - 1, $i + $size - 1 );
			$v    = 0.0;
			for ( $j = $i; $j <= $last; $j++ ) {
				$d  = gmdate( 'Y-m-d', $t0 + $j * DAY_IN_SECONDS );
				$v += isset( $series[ $d ][ $field ] ) ? (float) $series[ $d ][ $field ] : 0.0;
			}
			$out[] = array( 'from' => gmdate( 'Y-m-d', $t0 + $i * DAY_IN_SECONDS ), 'to' => gmdate( 'Y-m-d', $t0 + $last * DAY_IN_SECONDS ), 'value' => round( $v, 2 ) );
		}
		return $out;
	}

	/** «۱۸ آذر» for chart labels. */
	public static function day_label( $ymd ) {
		$t = strtotime( $ymd );
		list( , $jm, $jd ) = KP_Jalali::gregorian_to_jalali( (int) gmdate( 'Y', $t ), (int) gmdate( 'n', $t ), (int) gmdate( 'j', $t ) );
		$m = KP_Jalali::months();
		return KP_Jalali::fa( $jd ) . ' ' . $m[ $jm - 1 ];
	}

	/**
	 * Inline SVG bar chart. $bars: list of array( value, tip, label ). Only the first, middle and last
	 * labels are drawn. Every text is escaped here; negative values (reversals) go below the zero line.
	 */
	public static function svg_bars( array $bars, $title, $top_label = '', $w = 720, $h = 220 ) {
		if ( ! $bars ) {
			return '';
		}
		$e     = function ( $s ) {
			return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
		};
		$pad_t = 22;
		$pad_b = 26;
		$vals  = array_map( function ( $b ) { return (float) $b['value']; }, $bars );
		$max   = max( 0.0, max( $vals ) );
		$min   = min( 0.0, min( $vals ) );
		$span  = $max - $min > 0 ? $max - $min : 1.0;
		$ph    = $h - $pad_t - $pad_b;
		$zero  = $pad_t + $ph * $max / $span;
		$n     = count( $bars );
		$slot  = $w / $n;
		$bw    = max( 1.0, $slot * 0.7 );
		$show  = array_unique( array( 0, (int) floor( ( $n - 1 ) / 2 ), $n - 1 ) );
		$svg   = '<svg class="kp-spm-chart" viewBox="0 0 ' . (int) $w . ' ' . (int) $h . '" role="img" aria-label="' . $e( $title ) . '" xmlns="http://www.w3.org/2000/svg" dir="ltr">';
		$svg  .= '<line class="kp-spm-chart__axis" x1="0" x2="' . (int) $w . '" y1="' . round( $zero, 1 ) . '" y2="' . round( $zero, 1 ) . '"/>';
		if ( '' !== (string) $top_label ) {
			$svg .= '<line class="kp-spm-chart__grid" x1="0" x2="' . (int) $w . '" y1="' . $pad_t . '" y2="' . $pad_t . '"/><text class="kp-spm-chart__max" x="4" y="' . ( $pad_t - 6 ) . '">' . $e( $top_label ) . '</text>';
		}
		foreach ( $bars as $i => $b ) {
			$v   = (float) $b['value'];
			$bh  = abs( $v ) / $span * $ph;
			$y   = $v >= 0 ? $zero - $bh : $zero;
			$x   = $i * $slot + ( $slot - $bw ) / 2;
			$svg .= '<rect class="kp-spm-chart__bar' . ( $v < 0 ? ' is-neg' : '' ) . '" x="' . round( $x, 1 ) . '" y="' . round( $y, 1 ) . '" width="' . round( $bw, 1 ) . '" height="' . round( max( $v ? 1.0 : 0.0, $bh ), 1 ) . '"><title>' . $e( $b['tip'] ) . '</title></rect>';
			if ( in_array( $i, $show, true ) && '' !== (string) $b['label'] ) {
				$anchor = 0 === $i ? 'start' : ( $n - 1 === $i ? 'end' : 'middle' );
				$tx     = 0 === $i ? 0 : ( $n - 1 === $i ? $w : $x + $bw / 2 );
				$svg   .= '<text class="kp-spm-chart__lbl" x="' . round( $tx, 1 ) . '" y="' . ( $h - 6 ) . '" text-anchor="' . $anchor . '">' . $e( $b['label'] ) . '</text>';
			}
		}
		return $svg . '</svg>';
	}

	/* ---------- hooks ---------- */

	public static function init() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/** Styles only on the kp-performance screen. */
	public static function assets() {
		if ( ! isset( $_GET['page'] ) || ! in_array( sanitize_key( wp_unslash( $_GET['page'] ) ), array( KP_Spm::PAGE, KP_Spm_Invoices::PAGE ), true ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		wp_enqueue_style( 'kp-spm-admin', KP_URL . 'assets/kp-spm-admin.css', array(), KP_VERSION );
	}

	/* ---------- data (kp_stats_daily + ledger only) ---------- */

	/** Read-only filter values from the request. */
	public static function request_period() {
		$q = array();
		foreach ( array( 'period', 'jf', 'jt' ) as $k ) {
			if ( isset( $_GET[ $k ] ) && is_scalar( $_GET[ $k ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- read-only filter
				$q[ $k ] = sanitize_text_field( wp_unslash( $_GET[ $k ] ) ); // phpcs:ignore WordPress.Security.NonceVerification
			}
		}
		return self::parse_period( $q, current_time( 'Y-m-d' ) );
	}

	/** URL args that keep the chosen period. */
	public static function period_args( array $r ) {
		$a = array( 'period' => $r['period'] );
		if ( 'custom' === $r['period'] ) {
			$a['jf'] = KP_Jalali::short( $r['from'] );
			$a['jt'] = KP_Jalali::short( $r['to'] );
		}
		return $a;
	}

	/** Last day with any activity, per marketer: array( uid => Y-m-d ). */
	public static function last_active_days( $uid = 0 ) {
		global $wpdb;
		$w   = $uid ? $wpdb->prepare( ' AND user_id = %d', $uid ) : '';
		$out = array();
		foreach ( (array) $wpdb->get_results( 'SELECT user_id, MAX(day) d FROM ' . KP_Spm_Stats::table() . " WHERE events > 0$w GROUP BY user_id" ) as $r ) { // phpcs:ignore
			$out[ (int) $r->user_id ] = (string) $r->d;
		}
		return $out;
	}

	/**
	 * One row per marketer with this period, the previous one and follow-up status.
	 * $only: IDs of one team (supervisor panel); by default what the current user may see.
	 */
	public static function marketer_rows( array $r, array $t, $only = null ) {
		$scope = is_array( $only ) ? $only : KP_Spm_Teams::scope();
		$users = array_values( array_filter( KP_Marketer::marketers(), function ( $u ) use ( $scope ) { return KP_Spm_Teams::allows( $scope, $u->ID ); } ) );
		$ids   = array_map( function ( $u ) { return (int) $u->ID; }, $users );
		if ( $ids ) {
			update_meta_cache( 'user', $ids );
		}
		$now   = KP_Spm_Stats::by_user( $r['from'], $r['to'] );
		$prev  = KP_Spm_Stats::by_user( $r['prev_from'], $r['prev_to'] );
		$last  = self::last_active_days();
		$today = current_time( 'Y-m-d' );
		$g     = function ( $a, $k ) {
			return isset( $a[ $k ] ) ? (float) $a[ $k ] : 0.0;
		};
		$rows  = array();
		foreach ( $users as $u ) {
			$s     = isset( $now[ $u->ID ] ) ? $now[ $u->ID ] : array();
			$p     = isset( $prev[ $u->ID ] ) ? $prev[ $u->ID ] : array();
			$since = substr( (string) get_user_meta( $u->ID, 'kp_mkt_since', true ), 0, 10 );
			$lst   = isset( $last[ $u->ID ] ) ? $last[ $u->ID ] : '';
			$sc    = $g( $s, 'first_orders' ) + $g( $s, 'repeat_orders' );
			$rows[] = array(
				'uid'           => (int) $u->ID,
				'name'          => KP_Marketer::name_of( $u->ID ),
				'on'            => '1' === get_user_meta( $u->ID, KP_Marketer::ACTIVE, true ),
				'since'         => $since,
				'last'          => $lst,
				'active_days'   => $g( $s, 'active_days' ),
				'new_customers' => $g( $s, 'new_customers' ),
				'orders'        => $g( $s, 'orders' ),
				'first_orders'  => $g( $s, 'first_orders' ),
				'repeat_orders' => $g( $s, 'repeat_orders' ),
				'sales_count'   => $sc,
				'sales'         => $g( $s, 'sales' ),
				'commission'    => $g( $s, 'commission' ),
				'points'        => $g( $s, 'points' ),
				'level'         => KP_Spm_Levels::current( $u->ID ),
				'prev_sales'    => $g( $p, 'sales' ),
				'prev_active'   => $g( $p, 'active_days' ),
				'conversion'    => self::conversion( $g( $s, 'first_orders' ), $g( $s, 'new_customers' ) ),
				'growth'        => KP_Spm_Stats::growth( $g( $s, 'sales' ), $g( $p, 'sales' ) ),
				'follow'        => self::follow_up( $lst, $since, $today, $g( $s, 'active_days' ), $sc, $r['days'], $t ),
			);
		}
		return $rows;
	}

	/** Distinct customers with a non-void order commission in [from, to] (ledger). */
	public static function active_customers( $uid, $from, $to ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT customer_id) FROM ' . KP_Marketer::table() . " WHERE marketer_id = %d AND kind = 'order' AND status <> 'void' AND customer_id > 0 AND created_at >= %s AND created_at < %s", $uid, $from . ' 00:00:00', gmdate( 'Y-m-d', strtotime( $to ) + DAY_IN_SECONDS ) . ' 00:00:00' ) ); // phpcs:ignore
	}

	/** Customers ever referred by the marketer (currently attached). */
	public static function referred_count( $uid ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value = %s", KP_Marketer::REF, (string) (int) $uid ) ); // phpcs:ignore
	}

	/** Reward rows (bonus / mission) from the ledger, newest first. */
	public static function rewards( $uid, $limit = 50 ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . KP_Marketer::table() . " WHERE marketer_id = %d AND kind <> 'order' ORDER BY id DESC LIMIT %d", $uid, $limit ) ); // phpcs:ignore
	}

	/* ---------- rendering helpers ---------- */

	private static function num( $n ) {
		return KP_Jalali::fa( number_format( (float) $n, 0, '.', '٬' ) );
	}

	private static function pct( $p ) {
		return null === $p ? '—' : KP_Jalali::fa( $p ) . '٪';
	}

	private static function money( $v ) {
		return wc_price( $v );
	}

	/** Money as plain text (chart tooltips). */
	private static function money_text( $v ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( $v ) ), ENT_QUOTES, 'UTF-8' );
	}

	/** Growth chip. $up_is_good false → a rise is shown in the warning colour (e.g. inactive marketers). */
	private static function chip( $g, $up_is_good = true, $unit = '٪' ) {
		if ( null === $g ) {
			return '<span class="kp-spm-g kp-spm-g--na">' . esc_html__( 'بدون مقایسه', 'koushaplus' ) . '</span>';
		}
		$good = $up_is_good ? $g > 0 : $g < 0;
		$cls  = 0.0 === (float) $g ? 'flat' : ( $good ? 'up' : 'down' );
		$arr  = $g > 0 ? '▲' : ( $g < 0 ? '▼' : '■' );
		return '<span class="kp-spm-g kp-spm-g--' . $cls . '" dir="ltr">' . $arr . ' ' . esc_html( KP_Jalali::fa( ( $g > 0 ? '+' : '' ) . $g ) . $unit ) . '</span>';
	}

	private static function card( $label, $value_html, $sub_html = '', $mod = '', $hint = '' ) {
		echo '<div class="kp-hub-card kp-spm-kpi' . ( $mod ? ' kp-hub-card--' . esc_attr( $mod ) : '' ) . '"' . ( $hint ? ' title="' . esc_attr( $hint ) . '"' : '' ) . '>';
		echo '<span class="kp-hub-card__label">' . esc_html( $label ) . '</span>';
		echo '<b class="kp-hub-card__value">' . wp_kses_post( $value_html ) . '</b>';
		if ( '' !== $sub_html ) {
			echo '<span class="kp-hub-card__sub">' . wp_kses_post( $sub_html ) . '</span>';
		}
		echo '</div>';
	}

	private static function profile_url( $uid, array $r ) {
		return KP_Spm::url( array( 'tab' => 'profile', 'user' => (int) $uid ) + self::period_args( $r ) );
	}

	/** Period switch (day … year) + Jalali custom range. $base: tab / user args to keep. */
	private static function filter_bar( array $r, array $base ) {
		$labels = self::periods();
		?>
		<div class="kp-spm-filter">
			<nav class="kp-seg" aria-label="<?php esc_attr_e( 'دوره', 'koushaplus' ); ?>">
				<?php foreach ( array( 'day', 'week', 'month', 'year' ) as $p ) : ?>
					<a class="<?php echo $r['period'] === $p ? 'is-on' : ''; ?>" href="<?php echo esc_url( KP_Spm::url( $base + array( 'period' => $p ) ) ); ?>"><?php echo esc_html( $labels[ $p ] ); ?></a>
				<?php endforeach; ?>
			</nav>
			<form method="get" class="kp-spm-range<?php echo 'custom' === $r['period'] ? ' is-on' : ''; ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( KP_Spm::PAGE ); ?>">
				<?php foreach ( $base as $k => $v ) : ?>
					<input type="hidden" name="<?php echo esc_attr( $k ); ?>" value="<?php echo esc_attr( $v ); ?>">
				<?php endforeach; ?>
				<input type="hidden" name="period" value="custom">
				<label><?php esc_html_e( 'از', 'koushaplus' ); ?> <input type="text" name="jf" value="<?php echo esc_attr( KP_Jalali::short( $r['from'] ) ); ?>" placeholder="1405/09/01" inputmode="numeric" dir="ltr" size="10" maxlength="10"></label>
				<label><?php esc_html_e( 'تا', 'koushaplus' ); ?> <input type="text" name="jt" value="<?php echo esc_attr( KP_Jalali::short( $r['to'] ) ); ?>" placeholder="1405/09/30" inputmode="numeric" dir="ltr" size="10" maxlength="10"></label>
				<button class="button"><?php esc_html_e( 'نمایش بازه', 'koushaplus' ); ?></button>
			</form>
		</div>
		<?php if ( $r['error'] ) : ?>
			<div class="notice notice-error inline"><p><?php esc_html_e( 'تاریخ بازه نامعتبر است (نمونهٔ درست: 1405/09/01). ۳۰ روز اخیر نمایش داده می‌شود.', 'koushaplus' ); ?></p></div>
		<?php endif; ?>
		<p class="kp-spm-period">
			<?php
			echo esc_html( sprintf(
				/* translators: 1: from 2: to 3: days 4: previous from 5: previous to */
				__( 'دوره: %1$s تا %2$s (%3$s روز) — مقایسه با %4$s تا %5$s', 'koushaplus' ),
				KP_Jalali::from_ymd( $r['from'] ),
				KP_Jalali::from_ymd( $r['to'] ),
				KP_Jalali::fa( $r['days'] ),
				KP_Jalali::from_ymd( $r['prev_from'] ),
				KP_Jalali::from_ymd( $r['prev_to'] )
			) );
			?>
		</p>
		<?php
	}

	/**
	 * Bars of the sales trend for one marketer (or $uid 0 / a team array): array( pts, bars, max, group label ).
	 * Shared by the dashboard chart and the downloadable report.
	 */
	public static function trend( $uid, array $r ) {
		$pts  = self::chart_points( KP_Spm_Stats::series( $uid, $r['from'], $r['to'] ), $r['from'], $r['to'], 'sales' );
		$bars = array();
		$max  = 0.0;
		foreach ( $pts as $p ) {
			$max    = max( $max, $p['value'] );
			$when   = $p['from'] === $p['to'] ? KP_Jalali::from_ymd( $p['from'] ) : self::day_label( $p['from'] ) . ' – ' . self::day_label( $p['to'] );
			$bars[] = array( 'value' => $p['value'], 'tip' => $when . ': ' . self::money_text( $p['value'] ), 'label' => self::day_label( $p['from'] ) );
		}
		$grp = count( $pts ) && $pts[0]['from'] !== $pts[0]['to'] ? ( self::days_between( $pts[0]['from'], $pts[0]['to'] ) + 1 >= 30 ? __( 'هر ستون = ۳۰ روز', 'koushaplus' ) : __( 'هر ستون = ۷ روز', 'koushaplus' ) ) : __( 'هر ستون = یک روز', 'koushaplus' );
		return array( $pts, $bars, $max, $grp );
	}

	/** Daily (or grouped) sales chart for one marketer or everyone. */
	private static function sales_chart( $uid, array $r ) {
		list( $pts, $bars, $max, $grp ) = self::trend( $uid, $r );
		?>
		<div class="kp-hub-panel kp-spm-chartbox">
			<h2><?php esc_html_e( 'روند فروش', 'koushaplus' ); ?> <span class="kp-pill"><?php echo esc_html( $grp ); ?></span></h2>
			<?php if ( ! array_filter( wp_list_pluck( $pts, 'value' ) ) ) : ?>
				<p class="description"><?php esc_html_e( 'در این دوره فروشی ثبت نشده است.', 'koushaplus' ); ?></p>
			<?php else : ?>
				<?php echo self::svg_bars( $bars, __( 'نمودار فروش روزانه', 'koushaplus' ), $max > 0 ? self::money_text( $max ) : '' ); // phpcs:ignore WordPress.Security.EscapeOutput -- every text is escaped inside svg_bars ?>
				<p class="description"><?php esc_html_e( 'نشانگر را روی هر ستون نگه دارید تا تاریخ و مبلغ دیده شود. ستون نارنجی: برگشت فروش بیش از فروش همان روز.', 'koushaplus' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function follow_label( $why ) {
		$m = array(
			'never'   => __( 'هنوز هیچ فعالیتی ثبت نشده', 'koushaplus' ),
			'idle'    => __( 'بدون فعالیت', 'koushaplus' ),
			'no_sale' => __( 'فعال ولی بدون فروش در این دوره', 'koushaplus' ),
		);
		return isset( $m[ $why ] ) ? $m[ $why ] : '';
	}

	private static function notices() {
		if ( ! KP_Spm::on( 'events' ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'ثبت رویداد خاموش است؛ آمار تازه‌ای ثبت نمی‌شود و ارقام فقط تا زمان خاموش شدن معتبرند.', 'koushaplus' ) . '</p></div>';
		}
		$sum = KP_Spm_Stats::summary();
		if ( ! $sum['rows'] ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'هنوز آماری نیست. برای افزودن معرفی‌ها و سفارش‌های پیشین، از زبانهٔ «رویدادها و آمار» دکمهٔ «افزودن سوابق گذشته» را بزنید.', 'koushaplus' ) . '</p></div>';
		}
	}

	/* ---------- dashboard ---------- */

	public static function render_dashboard() {
		if ( ! current_user_can( KP_Spm::CAP_VIEW ) ) {
			return;
		}
		$t     = self::thresholds();
		$r     = self::request_period();
		$rows  = self::marketer_rows( $r, $t );
		$who   = null === KP_Spm_Teams::scope() ? 0 : KP_Spm_Teams::scope(); // a supervisor's totals cover only their team
		$now   = KP_Spm_Stats::totals( $who, $r['from'], $r['to'] );
		$prev  = KP_Spm_Stats::totals( $who, $r['prev_from'], $r['prev_to'] );
		$today = current_time( 'Y-m-d' );
		$pa    = self::period_args( $r );

		$total   = count( $rows );
		$p_total = count( array_filter( $rows, function ( $x ) use ( $r ) { return '' === $x['since'] || $x['since'] <= $r['prev_to']; } ) );
		$active  = count( array_filter( $rows, function ( $x ) { return $x['active_days'] > 0; } ) );
		$p_act   = count( array_filter( $rows, function ( $x ) { return $x['prev_active'] > 0; } ) );
		$new_m   = count( array_filter( $rows, function ( $x ) use ( $r ) { return '' !== $x['since'] && $x['since'] >= $r['from'] && $x['since'] <= $r['to']; } ) );
		$p_new_m = count( array_filter( $rows, function ( $x ) use ( $r ) { return '' !== $x['since'] && $x['since'] >= $r['prev_from'] && $x['since'] <= $r['prev_to']; } ) );
		$rookies = count( array_filter( $rows, function ( $x ) use ( $today, $t ) { return '' !== $x['since'] && self::days_between( $x['since'], $today ) < $t['rookie_days']; } ) );
		$conv    = self::conversion( $now['first_orders'], $now['new_customers'] );
		$p_conv  = self::conversion( $prev['first_orders'], $prev['new_customers'] );
		$growth  = KP_Spm_Stats::growth( $now['sales'], $prev['sales'] );

		self::notices();
		self::filter_bar( $r, array( 'tab' => 'dashboard' ) );
		KP_Spm_Report::buttons( $r );
		?>
		<section class="kp-hub-grid kp-spm-kpis">
			<?php
			self::card( __( 'کل بازاریابان', 'koushaplus' ), esc_html( self::num( $total ) ), self::chip( KP_Spm_Stats::growth( $total, $p_total ) ) . ' ' . esc_html( sprintf( /* translators: %s: count */ __( '%s کد فعال', 'koushaplus' ), self::num( count( array_filter( $rows, function ( $x ) { return $x['on']; } ) ) ) ) ), 'info' );
			self::card( __( 'بازاریابان فعال', 'koushaplus' ), esc_html( self::num( $active ) ), self::chip( KP_Spm_Stats::growth( $active, $p_act ) ), 'ok', __( 'هر فعالیتی در دوره: ورود، ثبت مشتری، سفارش، فروش یا پاداش.', 'koushaplus' ) );
			self::card( __( 'بازاریابان غیرفعال', 'koushaplus' ), esc_html( self::num( $total - $active ) ), self::chip( KP_Spm_Stats::growth( $total - $active, $p_total - $p_act ), false ), $total - $active > 0 ? 'warn' : '' );
			self::card( __( 'تازه‌واردها', 'koushaplus' ), esc_html( self::num( $new_m ) ), self::chip( KP_Spm_Stats::growth( $new_m, $p_new_m ) ) . ' ' . esc_html( sprintf( /* translators: 1: count 2: days */ __( '%1$s نفر در %2$s روز نخست', 'koushaplus' ), self::num( $rookies ), self::num( $t['rookie_days'] ) ) ), '', __( 'بازاریابانی که تاریخ عضویتشان در این دوره است.', 'koushaplus' ) );
			self::card( __( 'فروش کل', 'koushaplus' ), self::money( $now['sales'] ), self::chip( $growth ) . ' ' . esc_html__( 'قبلی:', 'koushaplus' ) . ' ' . self::money( $prev['sales'] ), 'ok', __( 'مبلغ خالص سفارش‌های تکمیل‌شده (منهای حمل، مالیات و بازپرداخت) در روز تکمیل؛ برگشت پس از تکمیل کم می‌شود.', 'koushaplus' ) );
			self::card( __( 'رشد فروش', 'koushaplus' ), null === $growth ? '—' : self::chip( $growth ), esc_html__( 'نسبت به دورهٔ قبلی هم‌اندازه', 'koushaplus' ), null === $growth ? '' : ( $growth >= 0 ? 'ok' : 'danger' ) );
			self::card( __( 'پورسانت', 'koushaplus' ), self::money( $now['commission'] ), self::chip( KP_Spm_Stats::growth( $now['commission'], $prev['commission'] ) ), 'info', __( 'ردیف‌های غیرباطل دفتر پورسانت (سفارش و پاداش) به تاریخ ثبت.', 'koushaplus' ) );
			self::card( __( 'مشتریان جدید', 'koushaplus' ), esc_html( self::num( $now['new_customers'] ) ), self::chip( KP_Spm_Stats::growth( $now['new_customers'], $prev['new_customers'] ) ) );
			self::card( __( 'امتیاز خالص دوره', 'koushaplus' ), esc_html( self::num( $now['points'] ) ), self::chip( KP_Spm_Stats::growth( $now['points'], $prev['points'] ) ), '', __( 'امتیازهای داده‌شده منهای امتیازهای برگشتی در این دوره.', 'koushaplus' ) );
			self::card( __( 'نرخ تبدیل', 'koushaplus' ), esc_html( self::pct( $conv ) ), ( null === $conv || null === $p_conv ? self::chip( null ) : self::chip( round( $conv - $p_conv, 1 ), true, ' ' . __( 'واحد', 'koushaplus' ) ) ) . ' ' . esc_html( sprintf( /* translators: 1: first purchases 2: new customers */ __( '%1$s اولین خرید ÷ %2$s مشتری جدید', 'koushaplus' ), self::num( $now['first_orders'] ), self::num( $now['new_customers'] ) ) ), '', __( 'تعداد اولین خریدهای تکمیل‌شده در دوره ÷ مشتریان جدید همان دوره. اگر مشتریان دورهٔ قبل در این دوره خرید اول کنند، می‌تواند از ۱۰۰٪ بیشتر شود.', 'koushaplus' ) );
			?>
		</section>
		<p class="kp-spm-defs"><?php esc_html_e( 'تعریف‌ها: «فعال» یعنی دست‌کم یک فعالیت ثبت‌شده در دوره. «نرخ تبدیل» = اولین خریدهای تکمیل‌شدهٔ دوره ÷ مشتریان جدید همان دوره. رشدها با دورهٔ قبلی به همین طول مقایسه می‌شوند؛ رشد نرخ تبدیل به «واحد درصد» است.', 'koushaplus' ); ?></p>

		<?php self::sales_chart( $who, $r ); ?>

		<?php
		$top = array_slice( array_filter( self::sort_rows( $rows, 'sales', 'desc' ), function ( $x ) { return $x['sales'] > 0; } ), 0, (int) $t['top_n'] );
		$drop = array_filter( $rows, function ( $x ) use ( $t ) { return self::is_drop( $x['sales'], $x['prev_sales'], $t['drop_pct'], $t['drop_min_prev'] ); } );
		$drop = self::sort_rows( $drop, 'growth', 'asc' );
		$fol  = array_filter( $rows, function ( $x ) { return $x['on'] && '' !== $x['follow']; } );
		?>
		<section class="kp-spm-lists">
			<div class="kp-hub-panel">
				<h2><?php esc_html_e( 'برترین‌ها', 'koushaplus' ); ?> <span class="kp-pill kp-pill--g"><?php esc_html_e( 'بر پایهٔ فروش', 'koushaplus' ); ?></span></h2>
				<?php if ( ! $top ) : ?><p class="description"><?php esc_html_e( 'در این دوره فروشی نیست.', 'koushaplus' ); ?></p><?php endif; ?>
				<ol class="kp-spm-rank">
					<?php foreach ( $top as $x ) : ?>
						<li><a href="<?php echo esc_url( self::profile_url( $x['uid'], $r ) ); ?>"><?php echo esc_html( $x['name'] ); ?></a> <b><?php echo wp_kses_post( self::money( $x['sales'] ) ); ?></b> <?php echo wp_kses_post( self::chip( $x['growth'] ) ); ?></li>
					<?php endforeach; ?>
				</ol>
			</div>
			<div class="kp-hub-panel">
				<h2><?php esc_html_e( 'افت محسوس', 'koushaplus' ); ?> <span class="kp-pill kp-pill--r"><?php echo esc_html( sprintf( /* translators: %s: percent */ __( 'دست‌کم %s٪ کمتر از دورهٔ قبل', 'koushaplus' ), KP_Jalali::fa( $t['drop_pct'] ) ) ); ?></span></h2>
				<?php if ( ! $drop ) : ?><p class="description"><?php esc_html_e( 'افت محسوسی نیست.', 'koushaplus' ); ?></p><?php endif; ?>
				<ul class="kp-spm-rank">
					<?php foreach ( array_slice( $drop, 0, 10 ) as $x ) : ?>
						<li><a href="<?php echo esc_url( self::profile_url( $x['uid'], $r ) ); ?>"><?php echo esc_html( $x['name'] ); ?></a> <span><?php echo wp_kses_post( self::money( $x['prev_sales'] ) ); ?> ← <?php echo wp_kses_post( self::money( $x['sales'] ) ); ?></span> <?php echo wp_kses_post( self::chip( $x['growth'] ) ); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>
			<div class="kp-hub-panel">
				<h2><?php esc_html_e( 'نیازمند پیگیری', 'koushaplus' ); ?> <span class="kp-pill kp-pill--y"><?php echo esc_html( sprintf( /* translators: %s: days */ __( 'بی‌فعالیت %s روز یا بدون فروش', 'koushaplus' ), self::num( $t['idle_days'] ) ) ); ?></span></h2>
				<?php if ( ! $fol ) : ?><p class="description"><?php esc_html_e( 'همهٔ بازاریابان فعال در جریان‌اند.', 'koushaplus' ); ?></p><?php endif; ?>
				<ul class="kp-spm-rank">
					<?php foreach ( array_slice( $fol, 0, 15 ) as $x ) : ?>
						<li><a href="<?php echo esc_url( self::profile_url( $x['uid'], $r ) ); ?>"><?php echo esc_html( $x['name'] ); ?></a> <span class="kp-pill kp-pill--y"><?php echo esc_html( self::follow_label( $x['follow'] ) ); ?></span> <small><?php echo $x['last'] ? esc_html( sprintf( /* translators: %s: date */ __( 'آخرین فعالیت: %s', 'koushaplus' ), KP_Jalali::from_ymd( $x['last'] ) ) ) : ''; ?></small></li>
					<?php endforeach; ?>
				</ul>
				<p class="description"><?php esc_html_e( 'فقط بازاریابانی که کدشان فعال است. «بدون فروش» برای دوره‌های ۷ روز و بیشتر بررسی می‌شود. وضعیت بی‌فعالیتی نسبت به امروز است.', 'koushaplus' ); ?></p>
			</div>
		</section>

		<?php KP_Spm_Report::render_summaries( $rows, $r, $now['sales'] ); ?>

		<?php
		$ob   = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'sales'; // phpcs:ignore WordPress.Security.NonceVerification -- read-only sorting
		$ob   = in_array( $ob, self::sortable(), true ) ? $ob : 'sales';
		$od   = isset( $_GET['order'] ) && 'asc' === $_GET['order'] ? 'asc' : 'desc'; // phpcs:ignore WordPress.Security.NonceVerification
		$list = self::sort_rows( $rows, $ob, $od );
		$lv   = KP_Spm_Levels::all();
		$cols = array(
			'name'          => __( 'بازاریاب', 'koushaplus' ),
			'level'         => __( 'سطح', 'koushaplus' ),
			'active_days'   => __( 'روز فعال', 'koushaplus' ),
			'new_customers' => __( 'مشتری جدید', 'koushaplus' ),
			'orders'        => __( 'سفارش', 'koushaplus' ),
			'sales_count'   => __( 'فروش موفق', 'koushaplus' ),
			'sales'         => __( 'مبلغ فروش', 'koushaplus' ),
			'commission'    => __( 'پورسانت', 'koushaplus' ),
			'points'        => __( 'امتیاز', 'koushaplus' ),
			'conversion'    => __( 'نرخ تبدیل', 'koushaplus' ),
			'growth'        => __( 'رشد فروش', 'koushaplus' ),
		);
		?>
		<div class="kp-hub-panel kp-spm-tablebox">
			<h2><?php esc_html_e( 'فروش به تفکیک بازاریاب', 'koushaplus' ); ?></h2>
			<div class="kp-spm-scroll">
				<table class="widefat striped kp-spm-table">
					<thead><tr>
						<?php foreach ( $cols as $k => $l ) : ?>
							<?php $dir = $ob === $k && 'desc' === $od ? 'asc' : ( $ob === $k ? 'desc' : ( 'name' === $k ? 'asc' : 'desc' ) ); ?>
							<th class="<?php echo $ob === $k ? 'is-sorted is-' . esc_attr( $od ) : ''; ?>"><a href="<?php echo esc_url( KP_Spm::url( array( 'tab' => 'dashboard' ) + $pa + array( 'orderby' => $k, 'order' => $dir ) ) ); ?>"><?php echo esc_html( $l ); ?><?php echo $ob === $k ? ( 'asc' === $od ? ' ▲' : ' ▼' ) : ''; ?></a></th>
						<?php endforeach; ?>
					</tr></thead>
					<tbody>
					<?php if ( ! $list ) : ?><tr><td colspan="<?php echo count( $cols ); ?>"><?php esc_html_e( 'هنوز بازاریابی نیست.', 'koushaplus' ); ?></td></tr><?php endif; ?>
					<?php foreach ( $list as $x ) : ?>
						<tr>
							<td data-label="<?php echo esc_attr( $cols['name'] ); ?>"><a href="<?php echo esc_url( self::profile_url( $x['uid'], $r ) ); ?>"><b><?php echo esc_html( $x['name'] ); ?></b></a><?php echo $x['on'] ? '' : ' <span class="kp-pill kp-pill--r">' . esc_html__( 'کد غیرفعال', 'koushaplus' ) . '</span>'; ?></td>
							<td data-label="<?php echo esc_attr( $cols['level'] ); ?>"><span class="kp-spm-lvl kp-spm-lvl--<?php echo esc_attr( KP_Spm_Levels::keys()[ $x['level'] ] ); ?>"><?php echo esc_html( KP_Spm_Levels::name( $x['level'], $lv ) ); ?></span></td>
							<td data-label="<?php echo esc_attr( $cols['active_days'] ); ?>"><?php echo esc_html( self::num( $x['active_days'] ) ); ?></td>
							<td data-label="<?php echo esc_attr( $cols['new_customers'] ); ?>"><?php echo esc_html( self::num( $x['new_customers'] ) ); ?></td>
							<td data-label="<?php echo esc_attr( $cols['orders'] ); ?>"><?php echo esc_html( self::num( $x['orders'] ) ); ?></td>
							<td data-label="<?php echo esc_attr( $cols['sales_count'] ); ?>"><?php echo esc_html( self::num( $x['sales_count'] ) ); ?> <small><?php echo esc_html( sprintf( /* translators: 1: first 2: repeat */ __( '(%1$s اول / %2$s مجدد)', 'koushaplus' ), self::num( $x['first_orders'] ), self::num( $x['repeat_orders'] ) ) ); ?></small></td>
							<td data-label="<?php echo esc_attr( $cols['sales'] ); ?>"><?php echo wp_kses_post( self::money( $x['sales'] ) ); ?></td>
							<td data-label="<?php echo esc_attr( $cols['commission'] ); ?>"><?php echo wp_kses_post( self::money( $x['commission'] ) ); ?></td>
							<td data-label="<?php echo esc_attr( $cols['points'] ); ?>"><?php echo esc_html( self::num( $x['points'] ) ); ?></td>
							<td data-label="<?php echo esc_attr( $cols['conversion'] ); ?>"><?php echo esc_html( self::pct( $x['conversion'] ) ); ?></td>
							<td data-label="<?php echo esc_attr( $cols['growth'] ); ?>"><?php echo wp_kses_post( self::chip( $x['growth'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</div>
		<?php
	}

	/** Profile: points balance, level, progress to the next level, points history, manager forms. */
	private static function points_section( $uid, array $r, array $now, array $prev, array $lv, $lvl ) {
		$today = current_time( 'Y-m-d' );
		$w0    = KP_Spm_Levels::windows( $today, 1 );
		$m30   = KP_Spm_Stats::totals( $uid, $w0[0][0], $w0[0][1] );
		$next  = isset( $lv['levels'][ $lvl + 1 ] ) ? $lv['levels'][ $lvl + 1 ] : null;
		$miss  = $next ? KP_Spm_Levels::missing( $m30, $next ) : array();
		$at    = (string) get_user_meta( $uid, KP_Spm_Levels::META_AT, true );
		$hist  = KP_Spm_Events::recent( array( 'user_id' => $uid, 'event' => 'level_change', 'limit' => 10 ) );
		?>
		<div class="kp-spm-cols">
			<div class="kp-hub-panel">
				<h2><?php esc_html_e( 'امتیاز و سطح', 'koushaplus' ); ?> <span class="kp-pill"><?php echo ! empty( $lv['rate_on'] ) ? esc_html__( 'امتیاز پول نیست؛ درصد پورسانت بر اساس سطح است', 'koushaplus' ) : esc_html__( 'امتیاز پول نیست؛ سطح فعلاً بر پورسانت اثر ندارد', 'koushaplus' ); ?></span></h2>
				<?php if ( ! KP_Spm::on( 'points' ) || ! KP_Spm::on( 'levels' ) ) : ?><p class="description"><?php esc_html_e( 'امتیازدهی یا سطح‌بندی خاموش است؛ ارقام تا زمان خاموش شدن معتبرند.', 'koushaplus' ); ?></p><?php endif; ?>
				<section class="kp-spm-ledger">
					<?php
					self::card( __( 'مانده امتیاز', 'koushaplus' ), esc_html( self::num( KP_Spm_Points::balance( $uid ) ) ), esc_html__( 'از آغاز', 'koushaplus' ), 'ok' );
					self::card( __( 'امتیاز خالص دوره', 'koushaplus' ), esc_html( self::num( $now['points'] ) ), self::chip( KP_Spm_Stats::growth( $now['points'], $prev['points'] ) ) );
					self::card( __( 'سطح فعلی', 'koushaplus' ), esc_html( KP_Spm_Levels::name( $lvl, $lv ) ), '' !== $at ? esc_html( sprintf( /* translators: %s: date */ __( 'از %s', 'koushaplus' ), KP_Jalali::from_ymd( substr( $at, 0, 10 ) ) ) ) : esc_html__( 'هنوز ارزیابی نشده', 'koushaplus' ), 'info' );
					?>
				</section>
				<?php if ( $next ) : ?>
					<h3 class="kp-spm-h3"><?php echo esc_html( sprintf( /* translators: %s: level */ __( 'تا سطح %s (۳۰ روز اخیر)', 'koushaplus' ), $next['name'] ) ); ?></h3>
					<?php if ( ! $miss ) : ?>
						<p><?php echo esc_html( (int) $next['months'] > 1 ? sprintf( /* translators: %s: months */ __( 'شرط‌ها در ۳۰ روز اخیر برقرار است؛ برای ارتقا باید %s بازهٔ پیاپی برقرار بماند.', 'koushaplus' ), self::num( $next['months'] ) ) : __( 'شرط‌ها برقرار است؛ در ارزیابی شبانه ارتقا می‌یابد.', 'koushaplus' ) ); ?></p>
					<?php else : ?>
						<ul class="kp-spm-progress">
							<?php foreach ( $miss as $m ) : list( $f, $have, $need ) = $m; $pc = $need > 0 ? min( 100, round( $have / $need * 100 ) ) : 100; ?>
								<li><span><?php echo esc_html( KP_Spm_Levels::field_label( $f ) ); ?></span>
									<span class="kp-spm-bar"><i style="width:<?php echo (int) $pc; ?>%"></i></span>
									<b><?php echo 'sales' === $f ? wp_kses_post( self::money( $have ) . ' / ' . self::money( $need ) ) : esc_html( self::num( $have ) . ( 'conv' === $f ? '٪' : '' ) . ' / ' . self::num( $need ) . ( 'conv' === $f ? '٪' : '' ) ); ?></b></li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				<?php else : ?>
					<p><?php esc_html_e( 'بالاترین سطح.', 'koushaplus' ); ?></p>
				<?php endif; ?>
				<?php if ( $hist ) : ?>
					<h3 class="kp-spm-h3"><?php esc_html_e( 'تاریخچهٔ سطح', 'koushaplus' ); ?></h3>
					<ul class="kp-spm-rank">
						<?php foreach ( $hist as $e ) : $mm = json_decode( (string) $e->meta, true ); $mm = is_array( $mm ) ? $mm : array(); ?>
							<li><span><?php echo esc_html( KP_Jalali::from_ymd( substr( $e->created_at, 0, 10 ) ) ); ?></span>
								<b><?php echo esc_html( KP_Spm_Levels::name( KP_Spm_Levels::index_of( isset( $mm['from'] ) ? $mm['from'] : '' ), $lv ) . ' ← ' . KP_Spm_Levels::name( KP_Spm_Levels::index_of( isset( $mm['to'] ) ? $mm['to'] : '' ), $lv ) ); ?></b>
								<span class="kp-pill"><?php echo esc_html( KP_Spm_Events::outcome_label( $e->outcome ) ); ?></span>
								<?php if ( ! empty( $mm['reason'] ) ) : ?><small><?php echo esc_html( $mm['reason'] ); ?></small><?php endif; ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<?php if ( current_user_can( KP_Spm::CAP_POINTS ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="kp-spm-form">
						<h3 class="kp-spm-h3"><?php esc_html_e( 'اصلاح دستی امتیاز', 'koushaplus' ); ?></h3>
						<input type="hidden" name="action" value="kp_spm_points_adjust">
						<input type="hidden" name="user" value="<?php echo (int) $uid; ?>">
						<input type="hidden" name="token" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
						<?php wp_nonce_field( 'kp_spm_points_adjust_' . $uid ); ?>
						<label><?php esc_html_e( 'امتیاز (منفی برای کسر)', 'koushaplus' ); ?> <input type="number" name="points" required step="1" min="<?php echo (int) -KP_Spm_Rules::MAX_POINTS; ?>" max="<?php echo (int) KP_Spm_Rules::MAX_POINTS; ?>" dir="ltr" style="width:7em"></label>
						<label><?php esc_html_e( 'دلیل (اجباری)', 'koushaplus' ); ?> <input type="text" name="reason" required minlength="5" maxlength="200" style="width:18em"></label>
						<button class="button" onclick="return confirm('<?php echo esc_js( __( 'امتیاز ثبت شود؟ این ردیف ویرایش یا حذف نمی‌شود و در ممیزی ثبت می‌شود.', 'koushaplus' ) ); ?>');"><?php esc_html_e( 'ثبت', 'koushaplus' ); ?></button>
					</form>
				<?php endif; ?>
				<?php if ( current_user_can( KP_Spm::CAP_MANAGE ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="kp-spm-form">
						<h3 class="kp-spm-h3"><?php esc_html_e( 'تغییر دستی سطح', 'koushaplus' ); ?></h3>
						<input type="hidden" name="action" value="kp_spm_level_set">
						<input type="hidden" name="user" value="<?php echo (int) $uid; ?>">
						<?php wp_nonce_field( 'kp_spm_level_set_' . $uid ); ?>
						<select name="level"><?php foreach ( $lv['levels'] as $i => $l ) : ?><option value="<?php echo esc_attr( $l['key'] ); ?>" <?php selected( $i, $lvl ); ?>><?php echo esc_html( $l['name'] ); ?></option><?php endforeach; ?></select>
						<label><?php esc_html_e( 'دلیل (اجباری)', 'koushaplus' ); ?> <input type="text" name="reason" required minlength="5" maxlength="200" style="width:18em"></label>
						<button class="button"><?php esc_html_e( 'ذخیره', 'koushaplus' ); ?></button>
						<p class="description"><?php esc_html_e( 'ارزیابی شبانه می‌تواند بعداً سطح را بالا ببرد؛ تنزل همچنان طبق قانون ماه‌های پیاپی است.', 'koushaplus' ); ?></p>
					</form>
				<?php endif; ?>
			</div>
			<div class="kp-hub-panel">
				<h2><?php esc_html_e( 'دفتر امتیاز', 'koushaplus' ); ?></h2>
				<?php KP_Spm_Points::render_rows( KP_Spm_Points::history( $uid, 30 ) ); ?>
			</div>
		</div>
		<?php
	}

	/* ---------- marketer profile ---------- */

	public static function render_profile() {
		if ( ! current_user_can( KP_Spm::CAP_VIEW ) ) {
			return;
		}
		$uid = isset( $_GET['user'] ) ? absint( $_GET['user'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- read-only view
		$r   = self::request_period();
		if ( ! $uid || ! KP_Marketer::is_marketer( $uid ) || ! KP_Spm_Teams::in_scope( $uid ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'بازاریاب پیدا نشد.', 'koushaplus' ) . ' <a href="' . esc_url( KP_Spm::url( self::period_args( $r ) ) ) . '">' . esc_html__( 'بازگشت به داشبورد', 'koushaplus' ) . '</a></p></div>';
			return;
		}
		$now    = KP_Spm_Stats::totals( $uid, $r['from'], $r['to'] );
		$prev   = KP_Spm_Stats::totals( $uid, $r['prev_from'], $r['prev_to'] );
		$last   = self::last_active_days( $uid );
		$last   = isset( $last[ $uid ] ) ? $last[ $uid ] : '';
		$since  = substr( (string) get_user_meta( $uid, 'kp_mkt_since', true ), 0, 10 );
		$on     = '1' === get_user_meta( $uid, KP_Marketer::ACTIVE, true );
		$ledger = KP_Marketer::totals( $uid );
		$act_c  = self::active_customers( $uid, $r['from'], $r['to'] );
		$p_actc = self::active_customers( $uid, $r['prev_from'], $r['prev_to'] );
		$sc     = $now['first_orders'] + $now['repeat_orders'];
		$p_sc   = $prev['first_orders'] + $prev['repeat_orders'];
		$conv   = self::conversion( $now['first_orders'], $now['new_customers'] );
		$p_conv = self::conversion( $prev['first_orders'], $prev['new_customers'] );
		$rep    = self::repeat_rate( $now['repeat_orders'], $now['first_orders'] );
		$p_rep  = self::repeat_rate( $prev['repeat_orders'], $prev['first_orders'] );
		$t      = self::thresholds();
		$lv     = KP_Spm_Levels::all();
		$lvl    = KP_Spm_Levels::current( $uid );
		$why    = self::follow_up( $last, $since, current_time( 'Y-m-d' ), $now['active_days'], $sc, $r['days'], $t );
		$pp     = function ( $a, $b ) {
			return null === $a || null === $b ? self::chip( null ) : self::chip( round( $a - $b, 1 ), true, ' ' . __( 'واحد', 'koushaplus' ) );
		};

		self::notices();
		?>
		<div class="kp-spm-head">
			<div>
				<p class="kp-spm-back"><a href="<?php echo esc_url( KP_Spm::url( array( 'tab' => 'dashboard' ) + self::period_args( $r ) ) ); ?>">→ <?php esc_html_e( 'داشبورد', 'koushaplus' ); ?></a></p>
				<h2 class="kp-spm-name"><?php echo esc_html( KP_Marketer::name_of( $uid ) ); ?>
					<span class="kp-pill <?php echo $on ? 'kp-pill--g' : 'kp-pill--r'; ?>"><?php echo $on ? esc_html__( 'کد فعال', 'koushaplus' ) : esc_html__( 'کد غیرفعال', 'koushaplus' ); ?></span>
					<span class="kp-spm-lvl kp-spm-lvl--<?php echo esc_attr( KP_Spm_Levels::keys()[ $lvl ] ); ?>"><?php echo esc_html( KP_Spm_Levels::name( $lvl, $lv ) ); ?></span>
					<?php if ( '' !== $since && self::days_between( $since, current_time( 'Y-m-d' ) ) < $t['rookie_days'] ) : ?><span class="kp-pill kp-pill--b"><?php esc_html_e( 'تازه‌وارد', 'koushaplus' ); ?></span><?php endif; ?>
					<?php if ( '' !== $why ) : ?><span class="kp-pill kp-pill--y"><?php echo esc_html( self::follow_label( $why ) ); ?></span><?php endif; ?>
				</h2>
				<ul class="kp-spm-facts">
					<li><?php esc_html_e( 'کد معرف:', 'koushaplus' ); ?> <code dir="ltr"><?php echo esc_html( KP_Marketer::code_of( $uid ) ); ?></code></li>
					<li><?php esc_html_e( 'موبایل:', 'koushaplus' ); ?> <span dir="ltr"><?php echo esc_html( (string) get_user_meta( $uid, 'kp_mobile', true ) ); ?></span></li>
					<li><?php esc_html_e( 'عضویت:', 'koushaplus' ); ?> <?php echo '' !== $since ? esc_html( KP_Jalali::from_ymd( $since ) ) : esc_html__( 'نامشخص', 'koushaplus' ); ?></li>
					<li><?php esc_html_e( 'آخرین فعالیت:', 'koushaplus' ); ?> <?php echo '' !== $last ? esc_html( KP_Jalali::from_ymd( $last ) ) : esc_html__( 'ثبت نشده', 'koushaplus' ); ?></li>
					<li><?php esc_html_e( 'درصد پورسانت:', 'koushaplus' ); ?> <?php $ri = KP_Marketer::rate_info( $uid ); echo esc_html( KP_Jalali::fa( $ri[0] ) . '٪ (' . KP_Marketer::rate_source_label( $ri[1] ) . ')' ); ?></li>
				</ul>
			</div>
			<div class="kp-spm-actions">
				<a class="button" href="<?php echo esc_url( KP_Spm::url( array( 'tab' => 'events', 'marketer' => $uid ) ) ); ?>"><?php esc_html_e( 'همهٔ رویدادها', 'koushaplus' ); ?></a>
				<?php if ( current_user_can( 'manage_woocommerce' ) ) : ?>
					<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . KP_Marketer::PAGE . '&tab=commissions&marketer=' . $uid ) ); ?>"><?php esc_html_e( 'پورسانت‌ها', 'koushaplus' ); ?></a>
					<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . KP_Marketer::PAGE . '&tab=edit&user=' . $uid ) ); ?>"><?php esc_html_e( 'ویرایش بازاریاب', 'koushaplus' ); ?></a>
				<?php endif; ?>
			</div>
		</div>

		<?php self::filter_bar( $r, array( 'tab' => 'profile', 'user' => $uid ) ); ?>

		<section class="kp-hub-grid kp-spm-kpis">
			<?php
			self::card( __( 'روزهای فعال', 'koushaplus' ), esc_html( self::num( $now['active_days'] ) . ' / ' . self::num( $r['days'] ) ), self::chip( KP_Spm_Stats::growth( $now['active_days'], $prev['active_days'] ) ), 'ok' );
			self::card( __( 'مشتریان معرفی‌شده', 'koushaplus' ), esc_html( self::num( $now['new_customers'] ) ), self::chip( KP_Spm_Stats::growth( $now['new_customers'], $prev['new_customers'] ) ) . ' ' . esc_html( sprintf( /* translators: %s: count */ __( 'کل: %s', 'koushaplus' ), self::num( self::referred_count( $uid ) ) ) ), '', __( 'مشتریان تازه‌ای که در این دوره به این بازاریاب وصل شدند. «کل» مشتریانی است که اکنون به او وصل‌اند.', 'koushaplus' ) );
			self::card( __( 'مشتریان فعال', 'koushaplus' ), esc_html( self::num( $act_c ) ), self::chip( KP_Spm_Stats::growth( $act_c, $p_actc ) ), '', __( 'مشتریانی که در این دوره سفارشِ دارای پورسانت (غیرباطل) داشتند.', 'koushaplus' ) );
			self::card( __( 'پیگیری‌ها', 'koushaplus' ), esc_html( self::num( $now['followups'] ) ), esc_html( sprintf( /* translators: 1: leads 2: open */ __( '%1$s سرنخ تازه — %2$s مشتری باز در قیف', 'koushaplus' ), self::num( $now['leads'] ), self::num( array_sum( array_intersect_key( KP_Spm_Crm::counts( $uid ), array_flip( KP_Spm_Crm::open_statuses() ) ) ) ) ) ), '', __( 'تماس، مراجعه یا پیام ثبت‌شده در CRM (هر مشتری روزی یک بار شمرده می‌شود).', 'koushaplus' ) );
			self::card( __( 'سفارش‌ها', 'koushaplus' ), esc_html( self::num( $now['orders'] ) ), self::chip( KP_Spm_Stats::growth( $now['orders'], $prev['orders'] ) ) . ' ' . esc_html( sprintf( /* translators: %s: count */ __( '%s ناموفق', 'koushaplus' ), self::num( $now['failed_orders'] ) ) ) );
			self::card( __( 'فروش موفق', 'koushaplus' ), esc_html( self::num( $sc ) ), self::chip( KP_Spm_Stats::growth( $sc, $p_sc ) ) . ' ' . esc_html( sprintf( /* translators: 1: first 2: repeat */ __( '%1$s اول / %2$s مجدد', 'koushaplus' ), self::num( $now['first_orders'] ), self::num( $now['repeat_orders'] ) ) ) );
			self::card( __( 'مبلغ فروش', 'koushaplus' ), self::money( $now['sales'] ), self::chip( KP_Spm_Stats::growth( $now['sales'], $prev['sales'] ) ) . ' ' . esc_html__( 'قبلی:', 'koushaplus' ) . ' ' . self::money( $prev['sales'] ), 'ok' );
			self::card( __( 'پورسانت دوره', 'koushaplus' ), self::money( $now['commission'] ), self::chip( KP_Spm_Stats::growth( $now['commission'], $prev['commission'] ) ), 'info' );
			self::card( __( 'نرخ تبدیل', 'koushaplus' ), esc_html( self::pct( $conv ) ), $pp( $conv, $p_conv ), '', __( 'اولین خریدهای تکمیل‌شدهٔ دوره ÷ مشتریان جدید همان دوره.', 'koushaplus' ) );
			self::card( __( 'نرخ خرید مجدد', 'koushaplus' ), esc_html( self::pct( $rep ) ), $pp( $rep, $p_rep ), '', __( 'خریدهای مجدد ÷ همهٔ فروش‌های موفق دوره.', 'koushaplus' ) );
			?>
		</section>

		<section class="kp-spm-ledger">
			<?php
			foreach ( array( 'pending' => '', 'approved' => 'ok', 'paid' => 'info' ) as $st => $mod ) {
				self::card( KP_Marketer::status_label( $st ), self::money( $ledger[ $st ]['s'] ), esc_html( sprintf( /* translators: %s: rows */ __( '%s ردیف — کل دوره‌ها', 'koushaplus' ), self::num( $ledger[ $st ]['n'] ) ) ), $mod );
			}
			?>
		</section>

		<?php self::points_section( $uid, $r, $now, $prev, $lv, $lvl ); ?>

		<?php self::sales_chart( $uid, $r ); ?>

		<div class="kp-spm-cols">
			<div class="kp-hub-panel">
				<h2><?php esc_html_e( 'رویدادهای اخیر', 'koushaplus' ); ?></h2>
				<div class="kp-spm-scroll">
					<table class="widefat striped kp-spm-table">
						<thead><tr><th><?php esc_html_e( 'زمان', 'koushaplus' ); ?></th><th><?php esc_html_e( 'رویداد', 'koushaplus' ); ?></th><th><?php esc_html_e( 'موضوع', 'koushaplus' ); ?></th><th><?php esc_html_e( 'نتیجه', 'koushaplus' ); ?></th><th><?php esc_html_e( 'مبلغ', 'koushaplus' ); ?></th></tr></thead>
						<tbody>
						<?php $events = KP_Spm_Events::recent( array( 'user_id' => $uid, 'limit' => 25 ) ); ?>
						<?php if ( ! $events ) : ?><tr><td colspan="5"><?php esc_html_e( 'رویدادی نیست.', 'koushaplus' ); ?></td></tr><?php endif; ?>
						<?php foreach ( $events as $e ) : ?>
							<tr>
								<td><?php echo esc_html( KP_Jalali::from_ymd( substr( $e->created_at, 0, 10 ) ) . ' ' . substr( $e->created_at, 11, 5 ) ); ?></td>
								<td><?php echo esc_html( KP_Spm_Events::label( $e->event ) ); ?></td>
								<td><?php echo wp_kses_post( KP_Spm_Events::subject_html( $e ) ); ?></td>
								<td><?php echo esc_html( KP_Spm_Events::outcome_label( $e->outcome ) ); ?></td>
								<td><?php echo (float) $e->amount ? wp_kses_post( self::money( $e->amount ) ) : '—'; ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			</div>
			<div class="kp-hub-panel">
				<h2><?php esc_html_e( 'پاداش‌های نقدی', 'koushaplus' ); ?></h2>
				<p class="description"><?php esc_html_e( 'ردیف‌های پاداش عملکرد و مأموریت در دفتر پورسانت (پول؛ جدا از امتیاز).', 'koushaplus' ); ?></p>
				<div class="kp-spm-scroll">
					<table class="widefat striped kp-spm-table">
						<thead><tr><th><?php esc_html_e( 'تاریخ', 'koushaplus' ); ?></th><th><?php esc_html_e( 'نوع', 'koushaplus' ); ?></th><th><?php esc_html_e( 'مبلغ', 'koushaplus' ); ?></th><th><?php esc_html_e( 'وضعیت', 'koushaplus' ); ?></th><th><?php esc_html_e( 'توضیح', 'koushaplus' ); ?></th></tr></thead>
						<tbody>
						<?php $rw = self::rewards( $uid ); ?>
						<?php if ( ! $rw ) : ?><tr><td colspan="5"><?php esc_html_e( 'هنوز پاداشی ثبت نشده.', 'koushaplus' ); ?></td></tr><?php endif; ?>
						<?php foreach ( $rw as $x ) : ?>
							<tr>
								<td><?php echo esc_html( KP_Jalali::from_ymd( substr( $x->created_at, 0, 10 ) ) ); ?></td>
								<td><?php echo esc_html( KP_Marketer::kind_label( $x->kind ) ); ?></td>
								<td><?php echo wp_kses_post( self::money( $x->amount ) ); ?></td>
								<td><?php echo esc_html( KP_Marketer::status_label( $x->status ) ); ?></td>
								<td><?php echo esc_html( $x->note ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			</div>
		</div>
		<?php
	}
}
