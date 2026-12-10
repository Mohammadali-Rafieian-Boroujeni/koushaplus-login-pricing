<?php
defined( 'ABSPATH' ) || exit;

/**
 * آمار روزانه — kp_stats_daily, one row per marketer per day. Dashboards, rankings and alerts
 * read only this table (a few hundred rows per month), never orders or raw events.
 *
 *  - Incremental: every new event bumps its day with INSERT … ON DUPLICATE KEY UPDATE.
 *  - Commission per day comes from the commission ledger (non-void order rows by created day).
 *  - Rebuild: the table is a derived cache, so a day range can be recomputed from kp_events +
 *    kp_commissions at any time (daily cron: last 35 days, to absorb voids and late changes;
 *    full rebuild after the backfill or from the admin button). Runs in one transaction.
 * Pure helpers (deltas, period ranges, sums) are unit-tested.
 */
class KP_Spm_Stats {

	const REBUILD_DAYS = 35;

	/** Counter columns (all numeric). */
	public static function fields() {
		return array( 'leads', 'new_customers', 'followups', 'orders', 'first_orders', 'repeat_orders', 'failed_orders', 'sales', 'commission', 'points', 'events' );
	}

	/* ---------- pure helpers (unit-tested) ---------- */

	/** What one event adds to its day. */
	public static function deltas( $event, $outcome = '', $amount = 0 ) {
		if ( 'level_change' === $event || 'mission_done' === $event ) {
			return array(); // bookkeeping, not activity
		}
		$d = array( 'events' => 1 );
		switch ( $event ) {
			case 'customer_new':
				$d['new_customers'] = 1;
				break;
			case 'order_placed':
				$d['orders'] = 1;
				break;
			case 'sale_success':
				$d[ 'repeat' === $outcome ? 'repeat_orders' : 'first_orders' ] = 1;
				$d['sales'] = round( (float) $amount, 2 );
				break;
			case 'sale_failed':
				$d['failed_orders'] = 1;
				break;
			case 'sale_reversed':
				$d['sales'] = -round( (float) $amount, 2 );
				break;
			case 'lead_new':
				$d['leads'] = 1;
				break;
			case 'followup':
				$d['followups'] = 1;
				break;
		}
		return $d;
	}

	/** Add $d into $acc (both field => number). */
	public static function add( array $acc, array $d, $times = 1 ) {
		foreach ( $d as $k => $v ) {
			$acc[ $k ] = ( isset( $acc[ $k ] ) ? $acc[ $k ] : 0 ) + $v * $times;
		}
		return $acc;
	}

	/**
	 * Gregorian date range for a period ending on $today (Y-m-d):
	 * day | week (last 7 days) | month (last 30) | year (last 365) | custom ($from, $to).
	 * Returns array( from, to ) and the previous period of the same length (for growth).
	 */
	public static function range( $period, $today, $from = '', $to = '' ) {
		$len = array( 'day' => 1, 'week' => 7, 'month' => 30, 'year' => 365 );
		if ( 'custom' === $period && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ) {
			if ( $from > $to ) {
				list( $from, $to ) = array( $to, $from );
			}
			$n = (int) round( ( strtotime( $to ) - strtotime( $from ) ) / DAY_IN_SECONDS ) + 1;
		} else {
			$n    = isset( $len[ $period ] ) ? $len[ $period ] : 30;
			$to   = $today;
			$from = gmdate( 'Y-m-d', strtotime( $today ) - ( $n - 1 ) * DAY_IN_SECONDS );
		}
		$pto   = gmdate( 'Y-m-d', strtotime( $from ) - DAY_IN_SECONDS );
		$pfrom = gmdate( 'Y-m-d', strtotime( $pto ) - ( $n - 1 ) * DAY_IN_SECONDS );
		return array( 'from' => $from, 'to' => $to, 'days' => $n, 'prev_from' => $pfrom, 'prev_to' => $pto );
	}

	/** Growth in percent ( null when the previous value is 0 ). */
	public static function growth( $now, $prev ) {
		$prev = (float) $prev;
		return abs( $prev ) < 0.0001 ? null : round( ( (float) $now - $prev ) / abs( $prev ) * 100, 1 );
	}

	/* ---------- storage ---------- */

	public static function table() {
		return KP_Spm_Schema::table( 'kp_stats_daily' );
	}

	/** Bump one marketer-day by $d. */
	public static function apply( $uid, $day, array $d ) {
		global $wpdb;
		$cols = array();
		$vals = array();
		$upd  = array();
		foreach ( $d as $k => $v ) {
			if ( ! in_array( $k, self::fields(), true ) ) {
				continue;
			}
			$cols[] = $k;
			$vals[] = (float) $v;
			$upd[]  = "$k = $k + VALUES($k)";
		}
		if ( ! $cols || ! $uid || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $day ) ) {
			return;
		}
		$sql = 'INSERT INTO ' . self::table() . ' (user_id, day, ' . implode( ', ', $cols ) . ') VALUES (%d, %s' . str_repeat( ', %f', count( $cols ) ) . ') ON DUPLICATE KEY UPDATE ' . implode( ', ', $upd );
		$wpdb->query( $wpdb->prepare( $sql, array_merge( array( (int) $uid, $day ), $vals ) ) ); // phpcs:ignore
	}

	/** Recompute [from, to] (Y-m-d) from events + commission ledger. Returns rows written. */
	public static function rebuild( $from, $to ) {
		global $wpdb;
		$t   = self::table();
		$e   = KP_Spm_Events::table();
		$c   = KP_Marketer::table();
		$acc = array();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, DATE(created_at) d, event, outcome, COUNT(*) n, SUM(amount) s FROM $e WHERE created_at >= %s AND created_at < %s GROUP BY user_id, d, event, outcome", $from . ' 00:00:00', gmdate( 'Y-m-d', strtotime( $to ) + DAY_IN_SECONDS ) . ' 00:00:00' ) ); // phpcs:ignore
		foreach ( (array) $rows as $r ) {
			$k     = (int) $r->user_id . '|' . $r->d;
			$per   = self::deltas( $r->event, $r->outcome, 0 );
			$amt   = self::deltas( $r->event, $r->outcome, 1 );
			$acc[ $k ] = isset( $acc[ $k ] ) ? $acc[ $k ] : array();
			foreach ( $per as $f => $v ) {
				// counters scale with the number of events; money uses the summed amount
				$acc[ $k ][ $f ] = ( isset( $acc[ $k ][ $f ] ) ? $acc[ $k ][ $f ] : 0 ) + ( 'sales' === $f ? $amt[ $f ] * (float) $r->s : $v * (int) $r->n );
			}
		}
		$com = $wpdb->get_results( $wpdb->prepare( "SELECT marketer_id, DATE(created_at) d, SUM(amount) s FROM $c WHERE status <> 'void' AND created_at >= %s AND created_at < %s GROUP BY marketer_id, d", $from . ' 00:00:00', gmdate( 'Y-m-d', strtotime( $to ) + DAY_IN_SECONDS ) . ' 00:00:00' ) ); // phpcs:ignore
		foreach ( (array) $com as $r ) {
			$k = (int) $r->marketer_id . '|' . $r->d;
			$acc[ $k ]['commission'] = ( isset( $acc[ $k ]['commission'] ) ? $acc[ $k ]['commission'] : 0 ) + (float) $r->s;
		}
		$pts = $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, DATE(created_at) d, SUM(points) s FROM ' . KP_Spm_Points::table() . ' WHERE created_at >= %s AND created_at < %s GROUP BY user_id, d', $from . ' 00:00:00', gmdate( 'Y-m-d', strtotime( $to ) + DAY_IN_SECONDS ) . ' 00:00:00' ) ); // phpcs:ignore
		foreach ( (array) $pts as $r ) {
			$k = (int) $r->user_id . '|' . $r->d;
			$acc[ $k ]['points'] = ( isset( $acc[ $k ]['points'] ) ? $acc[ $k ]['points'] : 0 ) + (float) $r->s;
		}
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore
		$wpdb->query( $wpdb->prepare( "DELETE FROM $t WHERE day BETWEEN %s AND %s", $from, $to ) ); // phpcs:ignore -- derived cache, recomputed below
		$fields = self::fields();
		$batch  = array();
		$n      = 0;
		foreach ( $acc as $k => $vals ) {
			list( $uid, $day ) = explode( '|', $k );
			$row = array( (int) $uid, $day );
			foreach ( $fields as $f ) {
				$row[] = isset( $vals[ $f ] ) ? (float) $vals[ $f ] : 0;
			}
			$batch[] = $row;
			if ( count( $batch ) >= 200 ) {
				$n    += self::insert_rows( $batch );
				$batch = array();
			}
		}
		$n += self::insert_rows( $batch );
		$wpdb->query( 'COMMIT' ); // phpcs:ignore
		update_option( 'kp_spm_stats_rebuilt', current_time( 'mysql' ), false );
		return $n;
	}

	private static function insert_rows( array $rows ) {
		global $wpdb;
		if ( ! $rows ) {
			return 0;
		}
		$fields = self::fields();
		$ph     = '(%d, %s' . str_repeat( ', %f', count( $fields ) ) . ')';
		$args   = array();
		foreach ( $rows as $r ) {
			$args = array_merge( $args, $r );
		}
		$sql = 'INSERT INTO ' . self::table() . ' (user_id, day, ' . implode( ', ', $fields ) . ') VALUES ' . implode( ', ', array_fill( 0, count( $rows ), $ph ) );
		$wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore
		return count( $rows );
	}

	/** Full rebuild: from the first event (or ledger row) to today, month by month. */
	public static function rebuild_all() {
		global $wpdb;
		$first = min( array_filter( array(
			(string) $wpdb->get_var( 'SELECT MIN(created_at) FROM ' . KP_Spm_Events::table() ), // phpcs:ignore
			(string) $wpdb->get_var( 'SELECT MIN(created_at) FROM ' . KP_Marketer::table() ), // phpcs:ignore
			current_time( 'mysql' ),
		) ) );
		$day   = substr( $first, 0, 10 );
		$today = current_time( 'Y-m-d' );
		$n     = 0;
		while ( $day <= $today ) {
			$end = min( $today, gmdate( 'Y-m-d', strtotime( $day . ' +30 days' ) ) );
			$n  += self::rebuild( $day, $end );
			$day = gmdate( 'Y-m-d', strtotime( $end ) + DAY_IN_SECONDS );
		}
		return $n;
	}

	public static function daily() {
		$today = current_time( 'Y-m-d' );
		self::rebuild( gmdate( 'Y-m-d', strtotime( $today ) - ( self::REBUILD_DAYS - 1 ) * DAY_IN_SECONDS ), $today );
	}

	public static function on_commission( $row_id, $order_id, $marketer_id, $amount ) {
		self::apply( $marketer_id, current_time( 'Y-m-d' ), array( 'commission' => $amount ) );
	}

	/* ---------- reading API (for dashboards, profiles, rankings, alerts) ---------- */

	/** SQL filter for one marketer (int), a team (array of IDs; empty = nobody) or everyone (0). */
	public static function user_where( $uid ) {
		global $wpdb;
		if ( is_array( $uid ) ) {
			$ids = array_filter( array_map( 'intval', $uid ) );
			return $ids ? ' AND user_id IN (' . implode( ',', $ids ) . ')' : ' AND 1 = 0';
		}
		return $uid ? $wpdb->prepare( ' AND user_id = %d', $uid ) : '';
	}

	/** Sums for one marketer, a team (array) or everyone (0) over [from, to]. */
	public static function totals( $uid, $from, $to ) {
		global $wpdb;
		$sel = implode( ', ', array_map( function ( $f ) { return "COALESCE(SUM($f),0) $f"; }, self::fields() ) );
		$w   = self::user_where( $uid );
		$r   = $wpdb->get_row( $wpdb->prepare( "SELECT $sel, COUNT(DISTINCT CASE WHEN events > 0 THEN CONCAT(user_id, '|', day) END) active_days FROM " . self::table() . " WHERE day BETWEEN %s AND %s$w", $from, $to ), ARRAY_A ); // phpcs:ignore
		return array_map( 'floatval', (array) $r );
	}

	/** Per-marketer sums over [from, to]: array( uid => fields + active_days ). */
	public static function by_user( $from, $to ) {
		global $wpdb;
		$sel = implode( ', ', array_map( function ( $f ) { return "SUM($f) $f"; }, self::fields() ) );
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT user_id, $sel, SUM(events > 0) active_days FROM " . self::table() . ' WHERE day BETWEEN %s AND %s GROUP BY user_id', $from, $to ), ARRAY_A ) as $r ) { // phpcs:ignore
			$uid         = (int) $r['user_id'];
			unset( $r['user_id'] );
			$out[ $uid ] = array_map( 'floatval', $r );
		}
		return $out;
	}

	/** Day series for charts: array( day => fields ). */
	public static function series( $uid, $from, $to ) {
		global $wpdb;
		$sel = implode( ', ', array_map( function ( $f ) { return "SUM($f) $f"; }, self::fields() ) );
		$w   = self::user_where( $uid );
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT day, $sel FROM " . self::table() . " WHERE day BETWEEN %s AND %s$w GROUP BY day ORDER BY day", $from, $to ), ARRAY_A ) as $r ) { // phpcs:ignore
			$d         = $r['day'];
			unset( $r['day'] );
			$out[ $d ] = array_map( 'floatval', $r );
		}
		return $out;
	}

	public static function summary() {
		global $wpdb;
		$r = $wpdb->get_row( 'SELECT COUNT(*) n, MIN(day) f, MAX(day) l FROM ' . self::table() ); // phpcs:ignore
		return array( 'rows' => $r ? (int) $r->n : 0, 'first' => $r ? (string) $r->f : '', 'last' => $r ? (string) $r->l : '' );
	}

	public static function init() {
		if ( ! KP_Spm::on( 'events' ) ) {
			return;
		}
		add_action( 'kp_spm_daily_run', array( __CLASS__, 'daily' ) );
		add_action( 'kp_commission_recorded', array( __CLASS__, 'on_commission' ), 20, 4 );
	}
}
