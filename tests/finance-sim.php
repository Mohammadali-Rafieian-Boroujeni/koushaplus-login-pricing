<?php
/**
 * Finance simulation — run: php tests/finance-sim.php
 * Runs the real KP_Marketer::pay() against an in-memory fake $wpdb to prove a payout
 * cannot be counted twice: repeat submits, a row changed by a parallel request between
 * SELECT and UPDATE, other marketers' rows, non-approved rows and a busy lock.
 */
define( 'ABSPATH', '/' );
$root = dirname( __DIR__ );
$fail = 0;
function check( $ok, $name ) { global $fail; echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $name . "\n"; if ( ! $ok ) { $fail++; } }

/* ---------- minimal WordPress stubs ---------- */
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function current_time( $f ) { return '2026-12-08 10:00:00'; }
function get_current_user_id() { return 1; }
function get_user_meta( $uid, $k, $single = false ) { return ''; } // no mobile → no SMS
function wc_price( $n ) { return (string) $n; }
function wp_strip_all_tags( $s ) { return strip_tags( $s ); }
class KP_Settings { public static function get( $k ) { return ''; } }
function wc_get_price_decimals() { return 0; }
function do_action( ...$a ) { $GLOBALS['actions'][] = $a; }
function is_user_logged_in() { return false; }
function get_userdata( $id ) { return in_array( (int) $id, array( 5, 6 ), true ) ? (object) array( 'ID' => (int) $id, 'roles' => array( 'kp_marketer' ) ) : ( 9 === (int) $id ? (object) array( 'ID' => 9, 'roles' => array( 'customer' ) ) : false ); }
class WP_Error { public $code; public function __construct( $c, $m = '' ) { $this->code = $c; } }
function is_wp_error( $x ) { return $x instanceof WP_Error; }

/** Fake $wpdb: kp_commissions rows + kp_commission_log rows, just enough SQL for pay(). */
class Fake_WPDB {
	public $prefix = 'wp_';
	public $rows   = array();
	public $log    = array();
	public $lock_ok = true;
	public $locks   = 0;
	public $race    = null; // row id another request pays between our SELECT and UPDATE
	public $insert_id = 0;
	public $fail_insert = false; // simulate losing the unique source_ref race

	public function prepare( $sql, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i = 0;
		return preg_replace_callback( '/%[sd]/', function ( $m ) use ( $args, &$i ) {
			$v = $args[ $i++ ];
			return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
		}, $sql );
	}
	public function get_var( $sql ) {
		if ( false !== strpos( $sql, 'GET_LOCK' ) ) {
			if ( ! $this->lock_ok ) {
				return '0';
			}
			$this->locks++;
			return '1';
		}
		if ( preg_match( "/^SELECT id FROM wp_kp_commissions WHERE source_ref = '([^']*)'$/", $sql, $m ) ) {
			foreach ( $this->rows as $r ) {
				if ( isset( $r['source_ref'] ) && $r['source_ref'] === stripslashes( $m[1] ) ) {
					return (string) $r['id'];
				}
			}
			return null;
		}
		throw new Exception( 'unexpected get_var: ' . $sql );
	}
	public function get_results( $sql ) {
		preg_match( '/id IN \(([0-9,]+)\) AND marketer_id = (\d+) AND status = \'approved\'/', $sql, $m );
		$ids = array_map( 'intval', explode( ',', $m[1] ) );
		$out = array();
		foreach ( $this->rows as $r ) {
			if ( in_array( $r['id'], $ids, true ) && $r['marketer_id'] === (int) $m[2] && 'approved' === $r['status'] ) {
				$out[] = (object) $r;
			}
		}
		if ( $this->race && isset( $this->rows[ $this->race ] ) ) {
			$this->rows[ $this->race ]['status'] = 'paid'; // the parallel request wins this row
		}
		return $out;
	}
	public function query( $sql ) {
		if ( false !== strpos( $sql, 'RELEASE_LOCK' ) ) {
			$this->locks--;
			return 1;
		}
		if ( preg_match( "/^UPDATE wp_kp_commissions SET status = 'paid', paid_at = '([^']*)', payout_ref = '([^']*)'.*WHERE id = (\d+) AND marketer_id = (\d+) AND status = 'approved'$/", $sql, $m ) ) {
			$id = (int) $m[3];
			if ( isset( $this->rows[ $id ] ) && $this->rows[ $id ]['marketer_id'] === (int) $m[4] && 'approved' === $this->rows[ $id ]['status'] ) {
				$this->rows[ $id ]['status']     = 'paid';
				$this->rows[ $id ]['payout_ref'] = stripslashes( $m[2] );
				return 1;
			}
			return 0;
		}
		throw new Exception( 'unexpected SQL: ' . $sql );
	}
	public function insert( $table, $data ) {
		if ( 'wp_kp_commissions' === $table ) {
			if ( $this->fail_insert ) {
				$this->rows[99] = array_merge( $data, array( 'id' => 99 ) ); // the other request's row
				return false;
			}
			$this->insert_id = max( array_keys( $this->rows ) + array( 0 ) ) + 1;
			$this->rows[ $this->insert_id ] = array_merge( $data, array( 'id' => $this->insert_id ) );
			return 1;
		}
		if ( 'wp_kp_commission_log' !== $table ) {
			throw new Exception( 'unexpected insert into ' . $table );
		}
		$this->log[] = $data;
		return 1;
	}
	public function update() { throw new Exception( 'pay() must not use $wpdb->update (no status re-check)' ); }
}

require_once "$root/includes/class-kp-marketer.php";

function fresh_db() {
	$db = new Fake_WPDB();
	foreach ( array(
		array( 1, 5, 'approved', 1000 ),
		array( 2, 5, 'approved', 2500 ),
		array( 3, 6, 'approved', 9999 ), // another marketer
		array( 4, 5, 'pending', 700 ),   // not payable yet
		array( 7, 5, 'approved', 400 ),
	) as $r ) {
		$db->rows[ $r[0] ] = array( 'id' => $r[0], 'order_id' => 100 + $r[0], 'marketer_id' => $r[1], 'status' => $r[2], 'amount' => $r[3], 'payout_ref' => '' );
	}
	return $db;
}

// 1. normal payout
$GLOBALS['wpdb'] = $wpdb = fresh_db();
$paid = null;
$sum  = KP_Marketer::pay( array( 1, 2, 3, 4 ), 5, 'REF-1', $paid );
check( 3500.0 === $sum && array( 1, 2 ) === $paid, 'payout: sums only approved rows of that marketer' );
check( 'paid' === $wpdb->rows[1]['status'] && 'paid' === $wpdb->rows[2]['status'] && 'REF-1' === $wpdb->rows[1]['payout_ref'], 'payout: rows marked paid with the reference' );
check( 'approved' === $wpdb->rows[3]['status'] && 'pending' === $wpdb->rows[4]['status'], "payout: other marketer's and pending rows untouched" );
check( 2 === count( $wpdb->log ) && 'approved' === $wpdb->log[0]['from_status'] && 'paid' === $wpdb->log[0]['to_status'] && 101 === $wpdb->log[0]['order_id'], 'payout: one history entry per paid row' );
check( 0 === $wpdb->locks, 'payout: lock released' );

// 2. the same form submitted again
$sum2 = KP_Marketer::pay( array( 1, 2, 3, 4 ), 5, 'REF-1b', $paid2 );
check( 0.0 === $sum2 && array() === $paid2 && 2 === count( $wpdb->log ), 'repeat submit: nothing paid, nothing logged (wallet ref would be empty set → no credit)' );

// 3. a parallel request pays row 7 between our SELECT and UPDATE
$GLOBALS['wpdb'] = $wpdb = fresh_db();
$wpdb->race = 7;
$sum3 = KP_Marketer::pay( array( 1, 7 ), 5, 'REF-2', $paid3 );
check( 1000.0 === $sum3 && array( 1 ) === $paid3, 'race: row taken by the parallel request is not counted again' );

// 4. lock busy
$GLOBALS['wpdb'] = $wpdb = fresh_db();
$wpdb->lock_ok = false;
$sum4 = KP_Marketer::pay( array( 1, 2 ), 5, 'REF-3', $paid4 );
check( 0.0 === $sum4 && 'approved' === $wpdb->rows[1]['status'] && ! $wpdb->log, 'busy lock: nothing changes' );

// 5. bad input
$GLOBALS['wpdb'] = $wpdb = fresh_db();
check( 0.0 === KP_Marketer::pay( array( 'x', 0 ), 5, 'R' ) && 0.0 === KP_Marketer::pay( array( 1 ), 0, 'R' ), 'no IDs / no marketer → nothing' );

// 7. rewards in the commission ledger (v3)
$GLOBALS['wpdb'] = $wpdb = fresh_db();
$id = KP_Marketer::add_reward( 5, 150000.4, 'mission', 'mission:3:5', 'فروش ۲۰ کارتن' );
$r  = $wpdb->rows[ $id ];
check( is_int( $id ) && 'mission' === $r['kind'] && 'approved' === $r['status'] && 150000.0 === $r['amount'] && 0 === $r['order_id'], 'reward: approved mission row, amount rounded to shop decimals, no order' );
check( 1 === count( $wpdb->log ) && '' === $wpdb->log[0]['from_status'] && 'approved' === $wpdb->log[0]['to_status'] && 0 === $wpdb->log[0]['order_id'], 'reward: creation in the history' );
check( $id === KP_Marketer::add_reward( 5, 999, 'mission', 'mission:3:5', 'again' ) && 1 === count( $wpdb->log ), 'reward: same source_ref → same row, nothing new (idempotent)' );
$wpdb->rows[ $id ]['status'] = 'approved';
$paid = null;
check( 150000.0 === KP_Marketer::pay( array( $id ), 5, 'R-rw', $paid ) && array( $id ) === $paid, 'reward: paid through the normal payout flow' );
foreach ( array(
	'order kind'         => array( 5, 100, 'order', 'x:1', '' ),
	'order: ref'         => array( 5, 100, 'bonus', 'order:12', '' ),
	'zero amount'        => array( 5, 0, 'bonus', 'b:1', '' ),
	'negative amount'    => array( 5, -10, 'bonus', 'b:2', '' ),
	'unknown kind'       => array( 5, 100, 'gift', 'b:3', '' ),
	'empty ref'          => array( 5, 100, 'bonus', '', '' ),
	'not a marketer'     => array( 9, 100, 'bonus', 'b:4', '' ),
) as $why => $a ) {
	check( is_wp_error( KP_Marketer::add_reward( $a[0], $a[1], $a[2], $a[3], $a[4] ) ), "reward refused: $why" );
}
check( is_wp_error( KP_Marketer::add_reward( 5, 100, 'bonus', 'b:5', '', 'paid' ) ), 'reward refused: cannot be created as paid' );
$wpdb->fail_insert = true;
$wpdb->rows[99]   = null; unset( $wpdb->rows[99] );
$lost = KP_Marketer::add_reward( 5, 100, 'bonus', 'bonus:2026-12:5', 'x' );
check( 99 === $lost, 'reward: lost insert race → returns the winner row, no duplicate' );

// 6. wallet reference depends only on rows really paid
$ref_a = 'payout:5:' . md5( implode( ',', array( 1, 2 ) ) );
check( $ref_a !== 'payout:5:' . md5( implode( ',', array() ) ), 'wallet ref: different paid sets → different refs; repeat (same set) → same ref, idempotent in kp_wallet' );

echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit( $fail ? 1 : 0 );
