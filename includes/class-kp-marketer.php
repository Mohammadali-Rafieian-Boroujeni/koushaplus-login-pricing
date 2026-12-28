<?php
defined( 'ABSPATH' ) || exit;

/**
 * بازاریاب: marketers bring shops (colleagues) to the site and earn a commission on
 * every order those shops place, for as long as the marketer works with the company.
 *
 * - Role «بازاریاب» (kp_marketer): sees colleague prices next to retail prices.
 * - Each marketer has a code that the shop manager can switch on and off.
 * - A customer is tied to one marketer (first referrer stays) through the referral link
 *   (?mkt=CODE), the code field on the login page, the dashboard box, or by the manager.
 * - Commission ledger (kp_commissions): one row per order, rate frozen at order time.
 *   pending → approved (order completed and, optionally, every cheque cleared) → paid.
 *   Cancelled / refunded / failed orders → void. Partial refunds lower the amount.
 * - Every change to a ledger row (created, status, amount, paid) is appended to
 *   kp_commission_log, so a row's history can always be traced.
 * - Orders created by the manager in wp-admin (phone orders) earn commission too
 *   (setting mkt_admin_orders), but only if placed after the customer was referred.
 * - v3: the same ledger also holds rewards that have no order (kind bonus / mission,
 *   add_reward()); uniqueness moved from order_id to source_ref («order:123», «mission:5:42»).
 * Pure helpers (code, base, amount, status, migration plan) are unit-tested.
 */
class KP_Marketer {

	const ROLE       = 'kp_marketer';
	const DB_VERSION = '3';
	const COOKIE     = 'kp_mkt';
	const EP         = 'kp-marketer';
	const PAGE       = 'kp-marketers';
	const REF        = 'kp_marketer';      // customer meta: marketer user ID
	const CODE       = 'kp_mkt_code';      // marketer meta
	const ACTIVE     = 'kp_mkt_active';    // marketer meta '1' / '0'
	const RATE       = 'kp_mkt_rate';      // marketer meta, '' = default

	/* ---------- pure helpers (unit-tested) ---------- */

	/** «vk-12 ab» → «VK12AB»; Persian digits allowed. */
	public static function normalize_code( $raw ) {
		return strtoupper( preg_replace( '/[^0-9A-Za-z]/', '', KP_Auth::normalize_digits( (string) $raw ) ) );
	}

	public static function valid_code( $code ) {
		return 1 === preg_match( '/^[A-Z0-9]{4,16}$/', (string) $code );
	}

	/** Commission base: what the shop really pays for goods (no shipping, no tax, minus refunds). */
	public static function base_of( $total, $shipping, $tax, $refunded ) {
		return max( 0.0, round( (float) $total - (float) $shipping - (float) $tax - (float) $refunded, 2 ) );
	}

	public static function amount_of( $base, $rate, $decimals = 0 ) {
		return round( max( 0, (float) $base ) * max( 0, (float) $rate ) / 100, (int) $decimals );
	}

	/**
	 * Ledger status an order should have.
	 * $cheques: statuses of the order's cheques (empty = not a cheque order).
	 */
	public static function target_status( $order_status, array $cheques, $wait_cheques ) {
		if ( in_array( $order_status, array( 'cancelled', 'refunded', 'failed', 'trash', 'checkout-draft' ), true ) ) {
			return 'void';
		}
		if ( 'completed' !== $order_status ) {
			return 'pending';
		}
		if ( $wait_cheques ) {
			foreach ( $cheques as $c ) {
				if ( ! in_array( $c, array( 'cleared', 'cancelled', 'returned' ), true ) ) {
					return 'pending';
				}
			}
		}
		return 'approved';
	}

	/** Is a customer referred on $since still inside the commission window? ($months 0 = no limit). */
	public static function in_window( $since, $months, $now ) {
		if ( (int) $months <= 0 || '' === (string) $since ) {
			return true;
		}
		return strtotime( $since . ' +' . (int) $months . ' months' ) >= strtotime( $now );
	}

	/**
	 * May an order created outside checkout (wp-admin) open a ledger row?
	 * Only orders created by the manager, and only after the customer was tied to the marketer.
	 */
	public static function late_eligible( $created_via, $order_created, $referred_at ) {
		if ( 'admin' !== (string) $created_via ) {
			return false; // checkout orders are recorded at checkout; imports / API orders never retro-actively
		}
		if ( '' === (string) $referred_at || '' === (string) $order_created ) {
			return false;
		}
		return strtotime( $order_created ) >= strtotime( $referred_at );
	}

	public static function statuses() {
		return array(
			'pending'  => 'در انتظار تکمیل سپارش',
			'approved' => 'قابل پرداخت',
			'paid'     => 'پرداخت شد',
			'void'     => 'باطل (لغو / بازپرداخت)',
		);
	}

	public static function status_label( $s ) {
		$all = self::statuses();
		return isset( $all[ $s ] ) ? $all[ $s ] : $s;
	}

	/** «09121234567» → «0912•••4567» for the marketer's customer list. */
	public static function mask_mobile( $m ) {
		$m = (string) $m;
		return strlen( $m ) >= 8 ? substr( $m, 0, 4 ) . '•••' . substr( $m, -4 ) : $m;
	}

	/* ---------- marketers ---------- */

	public static function enabled() {
		return (bool) KP_Settings::get( 'mkt_enabled' );
	}

	public static function is_marketer( $uid = 0 ) {
		$u = $uid ? get_userdata( $uid ) : ( is_user_logged_in() ? wp_get_current_user() : null );
		return $u && in_array( self::ROLE, (array) $u->roles, true );
	}

	public static function code_of( $uid ) {
		return (string) get_user_meta( $uid, self::CODE, true );
	}

	public static function is_active( $uid ) {
		return self::is_marketer( $uid ) && '1' === get_user_meta( $uid, self::ACTIVE, true );
	}

	/**
	 * Which rate applies (pure): the marketer's personal rate, else the rate of their level
	 * (when level rates are on and that level has one), else the default.
	 * Returns array( rate, source ) with source 'personal' | 'level' | 'default'.
	 */
	public static function resolve_rate( $personal, $level, $default ) {
		if ( '' !== (string) $personal ) {
			return array( (float) $personal, 'personal' );
		}
		if ( '' !== (string) $level ) {
			return array( (float) $level, 'level' );
		}
		return array( (float) $default, 'default' );
	}

	/** array( rate, source ) for a marketer now. */
	public static function rate_info( $uid ) {
		$level = class_exists( 'KP_Spm_Levels' ) && KP_Spm::enabled() ? KP_Spm_Levels::rate_for( $uid ) : '';
		return self::resolve_rate( get_user_meta( $uid, self::RATE, true ), $level, KP_Settings::get( 'mkt_rate' ) );
	}

	public static function rate_of( $uid ) {
		$i = self::rate_info( $uid );
		return $i[0];
	}

	public static function rate_source_label( $source ) {
		$m = array( 'personal' => 'اختصاصی', 'level' => 'بر اساس سطح', 'default' => 'پیش‌فرض' );
		return isset( $m[ $source ] ) ? $m[ $source ] : '';
	}

	/** Marketer user for a code (active or not), or null. */
	public static function find_by_code( $code ) {
		$code = self::normalize_code( $code );
		if ( ! self::valid_code( $code ) ) {
			return null;
		}
		$u = get_users( array( 'meta_key' => self::CODE, 'meta_value' => $code, 'number' => 1, 'role' => self::ROLE ) ); // phpcs:ignore
		return $u ? $u[0] : null;
	}

	public static function generate_code( $uid ) {
		do {
			$code = 'VK' . strtoupper( base_convert( (string) ( (int) $uid + 100 ), 10, 36 ) ) . strtoupper( wp_generate_password( 2, false ) );
			$code = self::normalize_code( $code );
		} while ( self::find_by_code( $code ) );
		return $code;
	}

	public static function marketers( $only_active = false ) {
		$args = array( 'role' => self::ROLE, 'number' => 500, 'orderby' => 'display_name' );
		if ( $only_active ) {
			$args['meta_key']   = self::ACTIVE; // phpcs:ignore
			$args['meta_value'] = '1'; // phpcs:ignore
		}
		return get_users( $args );
	}

	public static function name_of( $uid ) {
		$u = get_userdata( $uid );
		if ( ! $u ) {
			return '—';
		}
		$n = trim( $u->first_name . ' ' . $u->last_name );
		return '' !== $n ? $n : $u->display_name;
	}

	public static function set_active( $uid, $on, $note = '' ) {
		update_user_meta( $uid, self::ACTIVE, $on ? '1' : '0' );
		$log   = get_user_meta( $uid, 'kp_mkt_log', true );
		$log   = is_array( $log ) ? $log : array();
		$log[] = array( 'a' => $on ? 'on' : 'off', 't' => current_time( 'mysql' ), 'by' => get_current_user_id(), 'n' => sanitize_text_field( $note ) );
		update_user_meta( $uid, 'kp_mkt_log', array_slice( $log, -50 ) );
	}

	/** The account with this mobile, created as a customer if there is none. WP_User or WP_Error. */
	public static function account_for_mobile( $raw, $first = '', $last = '' ) {
		$mobile = KP_Auth::normalize_mobile( $raw );
		if ( '' === $mobile ) {
			return new WP_Error( 'kp', 'شمارهٔ موبایل درست نیست.' );
		}
		$u = KP_Auth::find_user_by_mobile( $mobile );
		if ( $u ) {
			return $u;
		}
		$first = sanitize_text_field( $first );
		$last  = sanitize_text_field( $last );
		$name  = trim( $first . ' ' . $last );
		$id    = wp_insert_user( array(
			'user_login'   => $mobile,
			'user_pass'    => wp_generate_password( 24 ),
			'first_name'   => $first,
			'last_name'    => $last,
			'display_name' => '' !== $name ? $name : $mobile,
			'role'         => 'customer',
		) );
		if ( is_wp_error( $id ) ) {
			return new WP_Error( 'kp', 'ساخت حساب ناموفق بود: ' . $id->get_error_message() );
		}
		update_user_meta( $id, 'kp_mobile', $mobile );
		update_user_meta( $id, 'billing_phone', $mobile );
		return get_userdata( $id );
	}

	/** Turn a user into a marketer (customers / subscribers only; never staff or colleagues). */
	public static function make_marketer( $uid ) {
		$u = get_userdata( $uid );
		if ( ! $u ) {
			return new WP_Error( 'kp', 'کاربر یافت نشد.' );
		}
		if ( ! self::is_marketer( $uid ) ) {
			if ( KP_Auth::is_staff( $u ) ) {
				return new WP_Error( 'kp', 'حساب کارکنان را نمی‌توان بازاریاب کرد؛ برای بازاریاب حساب جدا با شمارهٔ موبایل بسازید.' );
			}
			if ( in_array( KP_ROLE, (array) $u->roles, true ) ) {
				return new WP_Error( 'kp', 'این کاربر همکار (فروشگاه) است؛ بازاریاب باید حساب جدا داشته باشد.' );
			}
			if ( KP_Spm_Teams::is_supervisor( $uid ) ) {
				$u->add_role( self::ROLE ); // a supervisor who also sells keeps the team
			} else {
				$u->set_role( self::ROLE );
			}
		}
		if ( '' === self::code_of( $uid ) ) {
			update_user_meta( $uid, self::CODE, self::generate_code( $uid ) );
		}
		if ( '' === (string) get_user_meta( $uid, self::ACTIVE, true ) ) {
			self::set_active( $uid, true, 'ایجاد بازاریاب' );
			update_user_meta( $uid, 'kp_mkt_since', current_time( 'mysql' ) );
		}
		delete_user_meta( $uid, self::REF ); // a marketer is nobody's customer
		return true;
	}

	/* ---------- attribution ---------- */

	public static function marketer_of( $customer_id ) {
		return (int) get_user_meta( $customer_id, self::REF, true );
	}

	/** Customers that can be tied to a marketer: not staff, not marketers, not sales supervisors. */
	public static function can_be_referred( $uid ) {
		$u = get_userdata( $uid );
		return $u && ! self::is_marketer( $uid ) && ! KP_Spm_Teams::is_supervisor( $uid ) && ! KP_Auth::is_staff( $u );
	}

	/**
	 * Tie a customer to the marketer that owns $code. First referrer stays, unless $force (manager).
	 * Returns true, or WP_Error with a message for the customer.
	 */
	public static function apply_code( $customer_id, $code, $via, $force = false ) {
		if ( ! self::enabled() ) {
			return new WP_Error( 'kp', 'کد بازاریاب در حال حاضر پذیرفته نمی‌شود.' );
		}
		$code = self::normalize_code( $code );
		if ( '' === $code ) {
			return new WP_Error( 'kp', 'کد بازاریاب را بنویسید.' );
		}
		$m = self::find_by_code( $code );
		if ( ! $m || ! self::is_active( $m->ID ) ) {
			return new WP_Error( 'kp', 'این کد بازاریاب معتبر یا فعال نیست.' );
		}
		return self::assign( $customer_id, $m->ID, $via, $force );
	}

	public static function assign( $customer_id, $marketer_id, $via, $force = false ) {
		if ( (int) $customer_id === (int) $marketer_id || ! self::can_be_referred( $customer_id ) ) {
			return new WP_Error( 'kp', 'این حساب نمی‌تواند به بازاریاب وصل شود.' );
		}
		$cur = self::marketer_of( $customer_id );
		if ( $cur && ! $force ) {
			return $cur === (int) $marketer_id ? true : new WP_Error( 'kp', 'برای حساب شما پیش‌تر بازاریاب ثبت شده است.' );
		}
		update_user_meta( $customer_id, self::REF, (int) $marketer_id );
		update_user_meta( $customer_id, self::REF . '_at', current_time( 'mysql' ) );
		update_user_meta( $customer_id, self::REF . '_via', sanitize_key( $via ) );
		if ( ! $cur ) {
			self::sms( $marketer_id, KP_Settings::get( 'sms_mkt_join_text' ), array( '{customer}' => self::customer_label( $customer_id ) ) );
		}
		do_action( 'kp_marketer_assigned', (int) $customer_id, (int) $marketer_id, $via );
		return true;
	}

	public static function unassign( $customer_id ) {
		delete_user_meta( $customer_id, self::REF );
		delete_user_meta( $customer_id, self::REF . '_at' );
		delete_user_meta( $customer_id, self::REF . '_via' );
	}

	/** Does an order by this customer earn commission for its marketer right now? */
	public static function eligible( $marketer_id, $customer_id ) {
		return $marketer_id && self::is_active( $marketer_id )
			&& self::in_window( (string) get_user_meta( $customer_id, self::REF . '_at', true ), (int) KP_Settings::get( 'mkt_months' ), current_time( 'mysql' ) );
	}

	public static function customer_label( $uid ) {
		$s = KP_Account::store( $uid );
		if ( '' !== $s['name'] ) {
			return $s['name'];
		}
		$u = get_userdata( $uid );
		return $u ? ( trim( $u->first_name . ' ' . $u->last_name ) ? trim( $u->first_name . ' ' . $u->last_name ) : $u->display_name ) : '—';
	}

	/* ---------- storage ---------- */

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'kp_commissions';
	}

	/** Ledger row kinds: order commission, and rewards that are not tied to an order. */
	public static function kinds() {
		return array(
			'order'   => 'پورسانت سپارش',
			'bonus'   => 'پاداش عملکرد',
			'mission' => 'پاداش مأموریت',
			'invoice' => 'پورسانت فاکتور',
		);
	}

	public static function kind_label( $k ) {
		$all = self::kinds();
		return isset( $all[ $k ] ) ? $all[ $k ] : $k;
	}

	/**
	 * Which v3 migration steps are still needed (pure, unit-tested; each step is re-run safe).
	 * v3: rewards live in the same ledger, so order_id can no longer be unique; uniqueness
	 * (and the double-insert guard) moves to source_ref = «order:123», «mission:5:42» …
	 */
	public static function migration_steps( $exists, $has_kind, $has_ref, $ref_unique, $order_unique, $backup_exists ) {
		if ( ! $exists ) {
			return array(); // fresh install: dbDelta creates the final table
		}
		$s = array();
		if ( ! $has_kind && ! $backup_exists ) {
			$s[] = 'backup';
		}
		if ( ! $has_kind || ! $has_ref ) {
			$s[] = 'add_columns';
		}
		$s[] = 'backfill';
		if ( ! $ref_unique ) {
			$s[] = 'ref_unique';
		}
		if ( $order_unique ) {
			$s[] = 'order_index';
		}
		return $s;
	}

	/** Run the v3 migration on an existing ledger. Returns true, or WP_Error (version stays old → retried). */
	public static function migrate_v3() {
		global $wpdb;
		$t   = self::table();
		$bak = $t . '_bak_v2';
		$ex  = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t; // phpcs:ignore
		if ( ! $ex ) {
			return true;
		}
		$cols = (array) $wpdb->get_col( "SHOW COLUMNS FROM $t" ); // phpcs:ignore
		$idx  = array();
		foreach ( (array) $wpdb->get_results( "SHOW INDEX FROM $t" ) as $i ) { // phpcs:ignore
			$idx[ $i->Key_name ] = ! (int) $i->Non_unique; // phpcs:ignore
		}
		$steps = self::migration_steps(
			true,
			in_array( 'kind', $cols, true ),
			in_array( 'source_ref', $cols, true ),
			! empty( $idx['source_ref'] ),
			! empty( $idx['order_id'] ),
			$wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $bak ) ) === $bak // phpcs:ignore
		);
		if ( '1' !== (string) $wpdb->get_var( "SELECT GET_LOCK('kp_mkt_migrate', 30)" ) ) { // phpcs:ignore
			return new WP_Error( 'kp_migrate_busy', 'migration busy' );
		}
		$sql = array(
			'backup'      => "CREATE TABLE $bak AS SELECT * FROM $t",
			'add_columns' => "ALTER TABLE $t ADD COLUMN kind varchar(12) NOT NULL DEFAULT 'order' AFTER id, ADD COLUMN source_ref varchar(80) NOT NULL DEFAULT '' AFTER kind",
			'backfill'    => "UPDATE $t SET source_ref = CONCAT('order:', order_id) WHERE kind = 'order' AND source_ref = ''",
			'ref_unique'  => "ALTER TABLE $t ADD UNIQUE KEY source_ref (source_ref)",
			'order_index' => "ALTER TABLE $t DROP INDEX order_id, ADD KEY order_id (order_id)",
		);
		$err = null;
		foreach ( $steps as $s ) {
			if ( 'add_columns' === $s && in_array( 'kind', $cols, true ) ) {
				$sql[ $s ] = "ALTER TABLE $t ADD COLUMN source_ref varchar(80) NOT NULL DEFAULT '' AFTER kind";
			}
			if ( false === $wpdb->query( $sql[ $s ] ) ) { // phpcs:ignore
				$err = new WP_Error( 'kp_migrate', 'commission ledger migration failed at ' . $s . ': ' . $wpdb->last_error );
				break;
			}
		}
		$wpdb->query( "SELECT RELEASE_LOCK('kp_mkt_migrate')" ); // phpcs:ignore
		return $err ? $err : true;
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		$m = self::migrate_v3(); // existing ledger first: dbDelta below can't drop the old unique index
		if ( is_wp_error( $m ) ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error( $m->get_error_message(), array( 'source' => 'koushaplus' ) );
			}
			return; // version not saved → tried again on the next load; old schema keeps working
		}
		dbDelta( "CREATE TABLE $t (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			kind varchar(12) NOT NULL DEFAULT 'order',
			source_ref varchar(80) NOT NULL DEFAULT '',
			marketer_id bigint(20) unsigned NOT NULL DEFAULT 0,
			customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			base decimal(20,2) NOT NULL DEFAULT 0,
			rate decimal(6,3) NOT NULL DEFAULT 0,
			amount decimal(20,2) NOT NULL DEFAULT 0,
			status varchar(12) NOT NULL DEFAULT 'pending',
			note varchar(255) NOT NULL DEFAULT '',
			payout_ref varchar(80) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			paid_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY source_ref (source_ref),
			KEY order_id (order_id),
			KEY marketer_status (marketer_id, status),
			KEY customer_id (customer_id)
		) {$wpdb->get_charset_collate()};" );
		$l = self::log_table();
		dbDelta( "CREATE TABLE $l (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			commission_id bigint(20) unsigned NOT NULL DEFAULT 0,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			from_status varchar(12) NOT NULL DEFAULT '',
			to_status varchar(12) NOT NULL DEFAULT '',
			old_amount decimal(20,2) NOT NULL DEFAULT 0,
			new_amount decimal(20,2) NOT NULL DEFAULT 0,
			reason varchar(255) NOT NULL DEFAULT '',
			actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY commission_id (commission_id),
			KEY order_id (order_id)
		) {$wpdb->get_charset_collate()};" );
		update_option( 'kp_commissions_db', self::DB_VERSION );
	}

	public static function maybe_install() {
		if ( get_option( 'kp_commissions_db' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	public static function log_table() {
		global $wpdb;
		return $wpdb->prefix . 'kp_commission_log';
	}

	/** Append one entry to a ledger row's history (never updated or deleted). */
	public static function log_change( $commission_id, $order_id, $from, $to, $old_amount, $new_amount, $reason ) {
		global $wpdb;
		$wpdb->insert( self::log_table(), array( // phpcs:ignore
			'commission_id' => (int) $commission_id,
			'order_id'      => (int) $order_id,
			'from_status'   => (string) $from,
			'to_status'     => (string) $to,
			'old_amount'    => (float) $old_amount,
			'new_amount'    => (float) $new_amount,
			'reason'        => sanitize_text_field( substr( (string) $reason, 0, 255 ) ),
			'actor_id'      => get_current_user_id(),
			'created_at'    => current_time( 'mysql' ),
		) );
	}

	/** History of one ledger row, oldest first. */
	public static function history( $commission_id ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::log_table() . ' WHERE commission_id = %d ORDER BY id ASC', $commission_id ) ); // phpcs:ignore
	}

	public static function row_for_order( $order_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE kind = 'order' AND order_id = %d", $order_id ) ); // phpcs:ignore
	}

	/** Totals by status for one marketer (or all): array( status => array( n, sum, base ) ). */
	public static function totals( $marketer_id = 0 ) {
		global $wpdb;
		$where = $marketer_id ? $wpdb->prepare( ' WHERE marketer_id = %d', $marketer_id ) : '';
		$out   = array_fill_keys( array_keys( self::statuses() ), array( 'n' => 0, 's' => 0.0, 'b' => 0.0 ) );
		foreach ( (array) $wpdb->get_results( 'SELECT status, COUNT(*) n, SUM(amount) s, SUM(base) b FROM ' . self::table() . $where . ' GROUP BY status' ) as $r ) { // phpcs:ignore
			$out[ $r->status ] = array( 'n' => (int) $r->n, 's' => (float) $r->s, 'b' => (float) $r->b );
		}
		return $out;
	}

	public static function query( array $a = array() ) {
		global $wpdb;
		$w = array( '1=1' );
		$v = array();
		if ( ! empty( $a['marketer_id'] ) ) {
			$w[] = 'marketer_id = %d';
			$v[] = (int) $a['marketer_id'];
		}
		if ( ! empty( $a['status'] ) && isset( self::statuses()[ $a['status'] ] ) ) {
			$w[] = 'status = %s';
			$v[] = $a['status'];
		}
		if ( ! empty( $a['kind'] ) && isset( self::kinds()[ $a['kind'] ] ) ) {
			$w[] = 'kind = %s';
			$v[] = $a['kind'];
		}
		if ( ! empty( $a['from'] ) ) {
			$w[] = 'created_at >= %s';
			$v[] = $a['from'];
		}
		$limit = isset( $a['limit'] ) ? max( 1, (int) $a['limit'] ) : 300;
		$sql   = 'SELECT * FROM ' . self::table() . ' WHERE ' . implode( ' AND ', $w ) . ' ORDER BY id DESC LIMIT ' . $limit;
		return (array) ( $v ? $wpdb->get_results( $wpdb->prepare( $sql, $v ) ) : $wpdb->get_results( $sql ) ); // phpcs:ignore
	}

	/* ---------- commission ledger ---------- */

	/** Money paid from the customer's wallet is real money too, so it counts toward the base. */
	public static function order_base( $order ) {
		return self::base_of( (float) $order->get_total() + (float) $order->get_meta( KP_Wallet::USED ), $order->get_shipping_total(), $order->get_total_tax(), $order->get_total_refunded() );
	}

	private static function cheque_statuses( $order_id ) {
		return array_map( function ( $c ) { return $c->status; }, KP_Cheques::for_order( $order_id ) );
	}

	/** New order from a referred customer: open a ledger row with the marketer's current rate. */
	public static function record( $order, $via = '' ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order );
		if ( ! $order || ! self::enabled() || KP_Wallet::is_topup( $order ) || self::row_for_order( $order->get_id() ) ) {
			return;
		}
		$cid = (int) $order->get_customer_id();
		$mid = $cid ? self::marketer_of( $cid ) : 0;
		if ( ! $mid || ! self::eligible( $mid, $cid ) ) {
			return;
		}
		global $wpdb;
		$now    = current_time( 'mysql' );
		$rate   = self::rate_of( $mid );
		$base   = self::order_base( $order );
		$amount = self::amount_of( $base, $rate, wc_get_price_decimals() );
		$ok     = $wpdb->insert( self::table(), array( // phpcs:ignore
			'kind'        => 'order',
			'source_ref'  => 'order:' . $order->get_id(),
			'marketer_id' => $mid,
			'customer_id' => $cid,
			'order_id'    => $order->get_id(),
			'base'        => $base,
			'rate'        => $rate,
			'amount'      => $amount,
			'status'      => 'pending',
			'created_at'  => $now,
			'updated_at'  => $now,
		) );
		if ( ! $ok ) {
			return; // lost a race on the unique source_ref — the other request recorded it
		}
		$row_id = (int) $wpdb->insert_id;
		self::log_change( $row_id, $order->get_id(), '', 'pending', 0, $amount, '' !== $via ? $via : 'ثبت سپارش' );
		do_action( 'kp_commission_recorded', $row_id, $order->get_id(), $mid, $amount );
		$order->update_meta_data( '_kp_marketer', $mid );
		$order->update_meta_data( '_kp_mkt_rate', $rate );
		$order->save_meta_data();
		$order->add_order_note( 'پورسانت بازاریاب ' . self::name_of( $mid ) . ' (' . self::code_of( $mid ) . ') — ' . KP_Jalali::fa( $rate ) . '٪ ثبت شد.' );
		self::sync( $order->get_id() );
	}

	/**
	 * Reward that is not tied to an order (performance bonus, mission reward). It lives in the
	 * same ledger, so it is paid through the same payout / wallet flow as order commission.
	 * Idempotent on $source_ref («mission:5:42»): a second call returns the existing row ID.
	 * $status: 'approved' (payable now) or 'pending' (waits for a manager).
	 */
	public static function add_reward( $marketer_id, $amount, $kind, $source_ref, $note, $status = 'approved' ) {
		global $wpdb;
		$amount     = round( (float) $amount, (int) wc_get_price_decimals() );
		$source_ref = substr( sanitize_text_field( (string) $source_ref ), 0, 80 );
		if ( ! self::is_marketer( $marketer_id ) || $amount <= 0 || 'order' === $kind || ! isset( self::kinds()[ $kind ] ) || '' === $source_ref || 0 === strpos( $source_ref, 'order:' ) || ! in_array( $status, array( 'approved', 'pending' ), true ) ) {
			return new WP_Error( 'kp_reward_bad', 'پاداش نامعتبر است.' );
		}
		$done = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE source_ref = %s', $source_ref ) ); // phpcs:ignore
		if ( $done ) {
			return (int) $done;
		}
		$now = current_time( 'mysql' );
		$ok  = $wpdb->insert( self::table(), array( // phpcs:ignore
			'kind'        => $kind,
			'source_ref'  => $source_ref,
			'marketer_id' => (int) $marketer_id,
			'customer_id' => 0,
			'order_id'    => 0,
			'amount'      => $amount,
			'status'      => $status,
			'note'        => sanitize_text_field( substr( (string) $note, 0, 255 ) ),
			'created_at'  => $now,
			'updated_at'  => $now,
		) );
		if ( ! $ok ) {
			$again = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE source_ref = %s', $source_ref ) ); // phpcs:ignore
			return $again ? (int) $again : new WP_Error( 'kp_reward_db', 'ثبت پاداش ناموفق بود.' );
		}
		$id = (int) $wpdb->insert_id;
		self::log_change( $id, 0, '', $status, 0, $amount, self::kind_label( $kind ) . ' — ' . $note );
		do_action( 'kp_reward_added', $id, (int) $marketer_id, $amount, $kind, $source_ref );
		return $id;
	}

	public static function on_checkout( $order_id, $posted = null, $order = null ) {
		self::record( $order ? $order : $order_id );
	}

	public static function on_store_api_order( $order ) {
		self::record( $order );
	}

	/** Bring a ledger row in line with its order (status, refunds, cheques). Paid rows are never changed. */
	public static function sync( $order_id ) {
		global $wpdb;
		$row   = self::row_for_order( $order_id );
		$order = wc_get_order( $order_id );
		if ( ! $row ) {
			return;
		}
		if ( 'paid' === $row->status ) {
			if ( $order && in_array( $order->get_status(), array( 'cancelled', 'refunded' ), true ) && false === strpos( $row->note, 'پس از پرداخت' ) ) {
				$wpdb->update( self::table(), array( 'note' => 'سپارش پس از پرداخت پورسانت لغو / بازپرداخت شد', 'updated_at' => current_time( 'mysql' ) ), array( 'id' => $row->id ) ); // phpcs:ignore
				self::log_change( $row->id, $order_id, 'paid', 'paid', $row->amount, $row->amount, 'سپارش پس از پرداخت لغو / بازپرداخت شد (' . $order->get_status() . ')' );
			}
			return;
		}
		$status = $order ? self::target_status( $order->get_status(), self::cheque_statuses( $order_id ), (bool) KP_Settings::get( 'mkt_wait_cheques' ) ) : 'void';
		$base   = $order ? self::order_base( $order ) : (float) $row->base;
		$amount = self::amount_of( $base, $row->rate, wc_get_price_decimals() );
		if ( $status !== $row->status || abs( $amount - (float) $row->amount ) > 0.001 ) {
			$wpdb->update( self::table(), array( 'status' => $status, 'base' => $base, 'amount' => $amount, 'updated_at' => current_time( 'mysql' ) ), array( 'id' => $row->id ) ); // phpcs:ignore
			self::log_change( $row->id, $order_id, $row->status, $status, $row->amount, $amount, $order ? 'وضعیت سپارش: ' . $order->get_status() : 'سپارش یافت نشد' );
		}
	}

	public static function on_order_status( $order_id ) {
		self::maybe_record_admin_order( $order_id );
		self::sync( $order_id );
	}

	/** Manager-created order (phone order): open a ledger row if it qualifies (idempotent). */
	public static function maybe_record_admin_order( $order_id ) {
		if ( ! self::enabled() || ! KP_Settings::get( 'mkt_admin_orders' ) || self::row_for_order( $order_id ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || 'shop_order' !== $order->get_type() || ! $order->get_customer_id() ) {
			return;
		}
		$created = $order->get_date_created();
		$ref_at  = (string) get_user_meta( $order->get_customer_id(), self::REF . '_at', true );
		if ( ! $created || ! self::late_eligible( $order->get_created_via(), $created->date_i18n( 'Y-m-d H:i:s' ), $ref_at ) ) {
			return;
		}
		self::record( $order, 'سپارش ثبت‌شده توسط مدیر' );
	}

	public static function on_admin_order_save( $order_id ) {
		self::maybe_record_admin_order( $order_id );
		self::sync( $order_id );
	}

	public static function on_cheque_status( $cheque_id ) {
		$c = KP_Cheques::get( $cheque_id );
		if ( $c && $c->order_id ) {
			self::sync( (int) $c->order_id );
		}
	}

	/**
	 * Mark approved rows as paid (one payout). Returns the paid sum; $paid receives the IDs
	 * this call really changed. Runs under a per-marketer lock and every UPDATE re-checks
	 * status = 'approved', so a double submit can never pay (or credit the wallet) twice.
	 */
	public static function pay( array $ids, $marketer_id, $ref, &$paid = null ) {
		global $wpdb;
		$paid = array();
		$ids  = array_filter( array_map( 'intval', $ids ) );
		if ( ! $ids || ! $marketer_id ) {
			return 0.0;
		}
		$lock = 'kp_mkt_pay_' . (int) $marketer_id;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
			return 0.0;
		}
		$in   = implode( ',', $ids );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, order_id, amount FROM ' . self::table() . " WHERE id IN ($in) AND marketer_id = %d AND status = 'approved'", $marketer_id ) ); // phpcs:ignore
		$sum  = 0.0;
		$now  = current_time( 'mysql' );
		$ref  = sanitize_text_field( $ref );
		foreach ( $rows as $r ) {
			$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET status = 'paid', paid_at = %s, payout_ref = %s, updated_at = %s WHERE id = %d AND marketer_id = %d AND status = 'approved'", $now, $ref, $now, $r->id, $marketer_id ) ); // phpcs:ignore
			if ( 1 !== (int) $n ) {
				continue; // changed meanwhile — not paid by this call
			}
			self::log_change( $r->id, $r->order_id, 'approved', 'paid', $r->amount, $r->amount, 'پرداخت: ' . $ref );
			$paid[] = (int) $r->id;
			$sum   += (float) $r->amount;
		}
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		if ( $sum > 0 ) {
			self::sms( $marketer_id, KP_Settings::get( 'sms_mkt_paid_text' ), array( '{amount}' => wp_strip_all_tags( html_entity_decode( wc_price( $sum ) ) ), '{ref}' => $ref ) );
		}
		return $sum;
	}

	private static function sms( $uid, $tpl, array $vars ) {
		$m = get_user_meta( $uid, 'kp_mobile', true );
		if ( $m && '' !== trim( (string) $tpl ) ) {
			KP_SMS::notify( $m, '', array(), strtr( (string) $tpl, $vars ) );
		}
	}

	/* ---------- hooks ---------- */

	public static function init() {
		add_action( 'init', array( __CLASS__, 'capture_link' ), 5 );
		add_action( 'wp_login', array( __CLASS__, 'apply_cookie_on_login' ), 20, 2 );
		add_action( 'user_register', array( __CLASS__, 'apply_cookie' ), 20 );
		add_action( 'template_redirect', array( __CLASS__, 'handle_self_entry' ) );

		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'on_checkout' ), 30, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'on_store_api_order' ), 30 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_order_status' ), 30 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'on_order_status' ), 30 );
		add_action( 'woocommerce_process_shop_order_meta', array( __CLASS__, 'on_admin_order_save' ), 70 );
		add_action( 'kp_cheque_status_changed', array( __CLASS__, 'on_cheque_status' ), 30 );

		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'menu' ), 25 );
		add_filter( 'woocommerce_endpoint_' . self::EP . '_title', function () { return 'پنل بازاریاب'; } );
		add_action( 'woocommerce_account_' . self::EP . '_endpoint', array( __CLASS__, 'page' ) );
		add_action( 'woocommerce_account_dashboard', array( __CLASS__, 'dashboard_card' ), 3 );

		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 62 );
		add_action( 'admin_post_kp_mkt_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_kp_mkt_toggle', array( __CLASS__, 'handle_toggle' ) );
		add_action( 'admin_post_kp_mkt_pay', array( __CLASS__, 'handle_pay' ) );
		add_action( 'admin_post_kp_mkt_export', array( __CLASS__, 'handle_export' ) );
		add_action( 'show_user_profile', array( __CLASS__, 'user_fields' ), 20 );
		add_action( 'edit_user_profile', array( __CLASS__, 'user_fields' ), 20 );
		add_action( 'personal_options_update', array( __CLASS__, 'user_fields_save' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'user_fields_save' ) );
		add_filter( 'manage_users_columns', array( __CLASS__, 'users_column' ) );
		add_filter( 'manage_users_custom_column', array( __CLASS__, 'users_column_value' ), 10, 3 );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'order_box' ), 30 );
		add_action( 'pre_get_users', array( __CLASS__, 'filter_users' ) );
	}

	/** Users list: ?kp_marketer=ID shows that marketer's customers. */
	public static function filter_users( $q ) {
		if ( ! is_admin() || empty( $_GET['kp_marketer'] ) || ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore
			return;
		}
		$q->set( 'meta_key', self::REF );
		$q->set( 'meta_value', (int) $_GET['kp_marketer'] ); // phpcs:ignore
	}

	/* ---------- referral link ---------- */

	public static function capture_link() {
		if ( empty( $_GET['mkt'] ) || ! self::enabled() || is_admin() ) { // phpcs:ignore
			return;
		}
		$code = self::normalize_code( wp_unslash( $_GET['mkt'] ) ); // phpcs:ignore
		$m    = self::find_by_code( $code );
		if ( ! $m || ! self::is_active( $m->ID ) ) {
			return;
		}
		if ( is_user_logged_in() ) {
			self::apply_code( get_current_user_id(), $code, 'link' );
			return;
		}
		$days = (int) KP_Settings::get( 'mkt_cookie_days' );
		setcookie( self::COOKIE, $code, array( 'expires' => time() + $days * DAY_IN_SECONDS, 'path' => COOKIEPATH ? COOKIEPATH : '/', 'domain' => COOKIE_DOMAIN, 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
		$_COOKIE[ self::COOKIE ] = $code;
	}

	public static function cookie_code() {
		return isset( $_COOKIE[ self::COOKIE ] ) ? self::normalize_code( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : ''; // phpcs:ignore
	}

	public static function apply_cookie( $uid ) {
		$code = self::cookie_code();
		if ( '' !== $code && ! self::marketer_of( $uid ) && true === self::apply_code( $uid, $code, 'link' ) ) {
			setcookie( self::COOKIE, '', time() - DAY_IN_SECONDS, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN );
		}
	}

	public static function apply_cookie_on_login( $login, $user ) {
		if ( $user instanceof WP_User ) {
			self::apply_cookie( $user->ID );
		}
	}

	/* ---------- customer: enter a code in the dashboard ---------- */

	public static function handle_self_entry() {
		if ( empty( $_POST['kp_mkt_nonce'] ) || ! is_user_logged_in() ) { // phpcs:ignore
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( $_POST['kp_mkt_nonce'] ), 'kp_mkt_entry' ) || ! KP_Settings::get( 'mkt_self_entry' ) ) { // phpcs:ignore
			return;
		}
		$r = self::apply_code( get_current_user_id(), isset( $_POST['kp_mkt_code'] ) ? sanitize_text_field( wp_unslash( $_POST['kp_mkt_code'] ) ) : '', 'dashboard' ); // phpcs:ignore
		if ( is_wp_error( $r ) ) {
			wc_add_notice( $r->get_error_message(), 'error' );
		} else {
			wc_add_notice( 'کد بازاریاب ثبت شد. بازاریاب شما: ' . self::name_of( self::marketer_of( get_current_user_id() ) ), 'success' );
		}
		wp_safe_redirect( wc_get_account_endpoint_url( 'dashboard' ) );
		exit;
	}

	public static function dashboard_card() {
		if ( ! self::enabled() ) {
			return;
		}
		$uid = get_current_user_id();
		if ( self::is_marketer( $uid ) ) {
			$t = self::totals( $uid );
			echo '<section class="kp-card kp-mkt-mini kp-acc"><div><h3>📣 پنل بازاریاب</h3><p class="kp-muted">کد شما: <b dir="ltr">' . esc_html( self::code_of( $uid ) ) . '</b> · قابل پرداخت: <b>' . wp_kses_post( wc_price( $t['approved']['s'] ) ) . '</b></p></div><a class="kp-btn-primary" href="' . esc_url( wc_get_account_endpoint_url( self::EP ) ) . '">ورود به پنل</a></section>';
			return;
		}
		if ( self::marketer_of( $uid ) || ! KP_Settings::get( 'mkt_self_entry' ) || ! self::can_be_referred( $uid ) ) {
			return;
		}
		echo '<form method="post" class="kp-card kp-acc kp-mkt-entry">';
		wp_nonce_field( 'kp_mkt_entry', 'kp_mkt_nonce' );
		echo '<div><b>کد بازاریاب دارید؟</b><p class="kp-muted">اگر بازاریاب ما شما را معرفی کرده، کد او را وارد کنید تا پیگیری سفارش‌هایتان به او سپرده شود.</p></div>';
		echo '<div class="kp-mkt-entry__row"><input name="kp_mkt_code" dir="ltr" maxlength="20" placeholder="VK1234" value="' . esc_attr( self::cookie_code() ) . '" aria-label="کد بازاریاب"><button type="submit" class="kp-btn-primary">ثبت کد</button></div></form>';
	}

	/* ---------- marketer panel ---------- */

	public static function menu( $items ) {
		if ( ! self::is_marketer() ) {
			return $items;
		}
		$out = array();
		foreach ( $items as $k => $v ) {
			$out[ $k ] = $v;
			if ( 'dashboard' === $k ) {
				$out[ self::EP ] = 'پنل بازاریاب';
			}
		}
		return $out;
	}

	public static function share_url( $code ) {
		return add_query_arg( 'mkt', $code, home_url( '/' ) );
	}

	/** Customers of a marketer with their order count, sales and last order (from the ledger). */
	public static function customers_of( $mid ) {
		global $wpdb;
		$users = get_users( array( 'meta_key' => self::REF, 'meta_value' => (int) $mid, 'number' => 500 ) ); // phpcs:ignore
		$stats = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT customer_id, COUNT(*) n, SUM(base) b, MAX(created_at) last FROM ' . self::table() . " WHERE marketer_id = %d AND status <> 'void' GROUP BY customer_id", $mid ) ) as $r ) { // phpcs:ignore
			$stats[ (int) $r->customer_id ] = $r;
		}
		$out = array();
		foreach ( $users as $u ) {
			$s     = isset( $stats[ $u->ID ] ) ? $stats[ $u->ID ] : null;
			$store = KP_Account::store( $u->ID );
			$out[] = array(
				'id'     => $u->ID,
				'name'   => self::customer_label( $u->ID ),
				'city'   => $store['city'],
				'mobile' => self::mask_mobile( get_user_meta( $u->ID, 'kp_mobile', true ) ),
				'since'  => (string) get_user_meta( $u->ID, self::REF . '_at', true ),
				'coll'   => in_array( KP_ROLE, (array) $u->roles, true ),
				'n'      => $s ? (int) $s->n : 0,
				'sales'  => $s ? (float) $s->b : 0.0,
				'last'   => $s ? $s->last : '',
			);
		}
		usort( $out, function ( $a, $b ) { return $b['sales'] <=> $a['sales']; } );
		return $out;
	}

	/** Commission per Jalali month for the last $n months: array( label => amount ). */
	public static function monthly( $mid, $n = 6 ) {
		$tz  = wp_timezone();
		$now = new DateTimeImmutable( 'now', $tz );
		list( $jy, $jm ) = KP_Jalali::gregorian_to_jalali( (int) $now->format( 'Y' ), (int) $now->format( 'n' ), (int) $now->format( 'j' ) );
		$months = KP_Jalali::months();
		$out    = array();
		for ( $i = $n - 1; $i >= 0; $i-- ) {
			$y = $jy;
			$m = $jm - $i;
			while ( $m < 1 ) {
				$m += 12;
				$y--;
			}
			$out[ sprintf( '%04d-%02d', $y, $m ) ] = array( 'label' => $months[ $m - 1 ], 's' => 0.0 );
		}
		$keys = array_keys( $out );
		$from = KP_Jalali::parse( str_replace( '-', '/', $keys[0] ) . '/01' );
		foreach ( self::query( array( 'marketer_id' => $mid, 'from' => $from . ' 00:00:00', 'limit' => 2000 ) ) as $r ) {
			if ( 'void' === $r->status ) {
				continue;
			}
			$d = new DateTimeImmutable( $r->created_at, $tz );
			list( $ry, $rm ) = KP_Jalali::gregorian_to_jalali( (int) $d->format( 'Y' ), (int) $d->format( 'n' ), (int) $d->format( 'j' ) );
			$k = sprintf( '%04d-%02d', $ry, $rm );
			if ( isset( $out[ $k ] ) ) {
				$out[ $k ]['s'] += (float) $r->amount;
			}
		}
		return $out;
	}

	public static function page() {
		$uid = get_current_user_id();
		if ( ! self::is_marketer( $uid ) ) {
			echo '<div class="kp-empty">این بخش ویژهٔ بازاریابان است.</div>';
			return;
		}
		$code   = self::code_of( $uid );
		$active = self::is_active( $uid );
		$t      = self::totals( $uid );
		$custs  = self::customers_of( $uid );
		$rows   = self::query( array( 'marketer_id' => $uid, 'limit' => 100 ) );
		$month  = self::monthly( $uid );
		$max    = max( 1, max( wp_list_pluck( $month, 's' ) ) );
		$link   = self::share_url( $code );
		$msg    = 'برای خرید عمده با قیمت همکار از ' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '، از این پیوند ثبت‌نام کنید یا کد ' . $code . ' را وارد کنید: ' . $link;
		$sales  = $t['pending']['b'] + $t['approved']['b'] + $t['paid']['b'];
		?>
		<div class="kp-acc kp-mkt">
			<section class="kp-mkt-hero<?php echo $active ? '' : ' is-off'; ?>">
				<div class="kp-mkt-hero__main">
					<span class="kp-mkt-hero__label">کد بازاریاب شما</span>
					<b class="kp-mkt-hero__code" dir="ltr"><?php echo esc_html( $code ); ?></b>
					<span class="kp-chip <?php echo $active ? 'kp-chip--on' : 'kp-chip--off'; ?>"><?php echo $active ? '● فعال' : '● غیرفعال'; ?></span>
					<?php $ri = self::rate_info( $uid ); ?><span class="kp-mkt-hero__rate">پورسانت: <b><?php echo esc_html( KP_Jalali::fa( $ri[0] ) ); ?>٪</b> از هر خرید مشتریان شما<?php echo 'level' === $ri[1] ? ' <a href="#kp-level">(بر اساس سطح)</a>' : ''; ?></span>
				</div>
				<div class="kp-mkt-share">
					<label for="kp-mkt-link">پیوند معرفی</label>
					<div class="kp-mkt-share__row"><input id="kp-mkt-link" value="<?php echo esc_attr( $link ); ?>" readonly dir="ltr"><button type="button" class="kp-btn-ghost" data-copy="<?php echo esc_attr( $link ); ?>">کپی پیوند</button></div>
					<div class="kp-mkt-share__btns">
						<button type="button" class="kp-btn-ghost" data-copy="<?php echo esc_attr( $code ); ?>">کپی کد</button>
						<a class="kp-btn-ghost" target="_blank" rel="noopener" href="<?php echo esc_url( 'https://wa.me/?text=' . rawurlencode( $msg ) ); ?>">واتس‌اپ</a>
						<a class="kp-btn-ghost" target="_blank" rel="noopener" href="<?php echo esc_url( 'https://t.me/share/url?url=' . rawurlencode( $link ) . '&text=' . rawurlencode( $msg ) ); ?>">تلگرام</a>
						<button type="button" class="kp-btn-ghost kp-mkt-native" data-text="<?php echo esc_attr( $msg ); ?>" data-url="<?php echo esc_attr( $link ); ?>" hidden>اشتراک…</button>
					</div>
				</div>
			</section>
			<?php if ( ! $active ) : ?>
				<div class="kp-alert kp-alert--warn">کد شما غیرفعال است؛ از این پس برای خرید مشتریان پورسانتی ثبت نمی‌شود. پورسانت‌های پیشین طبق روال پرداخت می‌شوند.</div>
			<?php endif; ?>

			<nav class="kp-mkt-nav" aria-label="بخش‌های پنل" hidden></nav>

			<section class="kp-stats kp-mkt-stats" id="kp-summary" data-nav="خلاصه">
				<div class="kp-stat"><span class="kp-stat__label">مشتریان معرفی‌شده</span><b class="kp-stat__value"><?php echo esc_html( KP_Jalali::fa( count( $custs ) ) ); ?></b><small><?php echo esc_html( KP_Jalali::fa( count( array_filter( $custs, function ( $c ) { return $c['n'] > 0; } ) ) ) ); ?> مشتری خرید کرده</small></div>
				<div class="kp-stat"><span class="kp-stat__label">فروش ایجادشده</span><b class="kp-stat__value"><?php echo wp_kses_post( wc_price( $sales ) ); ?></b><small>مبلغ خالص خرید مشتریان</small></div>
				<div class="kp-stat kp-stat--green"><span class="kp-stat__label">قابل پرداخت</span><b class="kp-stat__value"><?php echo wp_kses_post( wc_price( $t['approved']['s'] ) ); ?></b><small><?php echo esc_html( KP_Jalali::fa( $t['approved']['n'] ) ); ?> سپارش</small></div>
				<div class="kp-stat"><span class="kp-stat__label">در انتظار</span><b class="kp-stat__value"><?php echo wp_kses_post( wc_price( $t['pending']['s'] ) ); ?></b><small>تا تکمیل سپارش و وصول چک</small></div>
				<div class="kp-stat"><span class="kp-stat__label">پرداخت‌شده تاکنون</span><b class="kp-stat__value"><?php echo wp_kses_post( wc_price( $t['paid']['s'] ) ); ?></b></div>
			</section>

			<section class="kp-card" id="kp-chart" data-nav="نمودار">
				<div class="kp-card__head"><h3>پورسانت شش ماه اخیر</h3></div>
				<div class="kp-bars" role="img" aria-label="نمودار پورسانت ماهانه">
					<?php foreach ( $month as $m ) : $h = (int) round( 100 * $m['s'] / $max ); ?>
						<div class="kp-bars__col"><span class="kp-bars__val"><?php echo $m['s'] > 0 ? wp_kses_post( wc_price( $m['s'] ) ) : '—'; ?></span><span class="kp-bars__bar" style="height:<?php echo max( 2, $h ); ?>%"></span><span class="kp-bars__label"><?php echo esc_html( $m['label'] ); ?></span></div>
					<?php endforeach; ?>
				</div>
			</section>

			<?php KP_Spm_Guide::render_panel( $uid ); ?>
			<?php KP_Spm_Levels::render_panel( $uid ); ?>
			<?php KP_Spm_Missions::render_panel( $uid ); ?>
			<?php KP_Spm_Leaderboard::render_panel( $uid ); ?>
			<?php KP_Spm_Crm_View::render_panel( $uid ); ?>
			<?php KP_Spm_Invoices_View::render_panel( $uid ); ?>

			<section class="kp-card" id="kp-customers" data-nav="مشتریان">
				<div class="kp-card__head"><h3>مشتریان شما</h3><span><?php echo esc_html( KP_Jalali::fa( count( $custs ) ) ); ?> مشتری</span></div>
				<?php if ( ! $custs ) : ?>
					<p class="kp-muted">هنوز مشتری‌ای با کد شما ثبت‌نام نکرده است. پیوند معرفی را برای فروشگاه‌ها بفرستید.</p>
				<?php else : ?>
					<div class="kp-table-wrap"><table class="kp-table kp-table--cards">
						<thead><tr><th>مشتری</th><th>تاریخ معرفی</th><th>سپارش</th><th>خرید</th><th>آخرین خرید</th></tr></thead>
						<tbody>
						<?php foreach ( $custs as $c ) : ?>
							<tr>
								<td class="kp-td-main"><b><?php echo esc_html( $c['name'] ); ?></b><?php echo $c['coll'] ? ' <span class="kp-chip kp-chip--gold">همکار</span>' : ''; ?><br><small class="kp-muted"><?php echo esc_html( trim( $c['city'] . ' ' ) ); ?> <span dir="ltr"><?php echo esc_html( KP_Jalali::fa( $c['mobile'] ) ); ?></span></small></td>
								<td data-label="تاریخ معرفی"><?php echo esc_html( $c['since'] ? KP_Jalali::from_ymd( substr( $c['since'], 0, 10 ) ) : '—' ); ?></td>
								<td data-label="سپارش"><?php echo esc_html( KP_Jalali::fa( $c['n'] ) ); ?></td>
								<td data-label="خرید"><?php echo wp_kses_post( wc_price( $c['sales'] ) ); ?></td>
								<td data-label="آخرین خرید"><?php echo esc_html( $c['last'] ? KP_Jalali::from_ymd( substr( $c['last'], 0, 10 ) ) : '—' ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table></div>
				<?php endif; ?>
			</section>

			<section class="kp-card" id="kp-commissions" data-nav="پورسانت‌ها">
				<div class="kp-card__head"><h3>ریز پورسانت‌ها</h3><span>۱۰۰ مورد اخیر</span></div>
				<?php if ( ! $rows ) : ?>
					<p class="kp-muted">هنوز پورسانتی ثبت نشده است.</p>
				<?php else : ?>
					<div class="kp-table-wrap"><table class="kp-table kp-table--cards">
						<thead><tr><th>تاریخ</th><th>سپارش</th><th>مشتری</th><th>مبلغ خرید</th><th>پورسانت</th><th>وضعیت</th></tr></thead>
						<tbody>
						<?php foreach ( $rows as $r ) : ?>
							<tr class="is-<?php echo esc_attr( $r->status ); ?>">
								<td data-label="تاریخ"><?php echo esc_html( KP_Jalali::from_ymd( substr( $r->created_at, 0, 10 ) ) ); ?></td>
								<?php if ( 'order' !== $r->kind ) : ?>
									<td colspan="3" class="kp-td-wide"><b><?php echo esc_html( self::kind_label( $r->kind ) ); ?></b><?php echo $r->note ? ' — ' . esc_html( $r->note ) : ''; ?></td>
									<td data-label="پورسانت"><b><?php echo wp_kses_post( wc_price( $r->amount ) ); ?></b></td>
								<?php else : ?>
								<td data-label="سپارش"><span dir="ltr">#<?php echo esc_html( KP_Jalali::fa( $r->order_id ) ); ?></span></td>
								<td class="kp-td-wide" data-label="مشتری"><?php echo esc_html( self::customer_label( $r->customer_id ) ); ?></td>
								<td data-label="مبلغ خرید"><?php echo wp_kses_post( wc_price( $r->base ) ); ?></td>
								<td data-label="پورسانت"><b><?php echo wp_kses_post( wc_price( $r->amount ) ); ?></b> <small class="kp-muted">(<?php echo esc_html( KP_Jalali::fa( (float) $r->rate ) ); ?>٪)</small></td>
								<?php endif; ?>
								<td data-label="وضعیت"><span class="kp-badge kp-badge--mkt-<?php echo esc_attr( $r->status ); ?>"><?php echo esc_html( self::status_label( $r->status ) ); ?></span><?php echo 'paid' === $r->status && $r->paid_at ? '<br><small class="kp-muted">' . esc_html( KP_Jalali::from_ymd( substr( $r->paid_at, 0, 10 ) ) . ( $r->payout_ref ? ' — ' . $r->payout_ref : '' ) ) . '</small>' : ''; ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table></div>
				<?php endif; ?>
			</section>
			<p class="kp-muted">پورسانت هر سپارش هنگام ثبت سپارش با درصد همان روز ثبت می‌شود و پس از تکمیل سپارش<?php echo KP_Settings::get( 'mkt_wait_cheques' ) ? ' و وصول همهٔ چک‌های آن' : ''; ?> «قابل پرداخت» می‌گردد. سپارش لغو یا بازپرداخت‌شده پورسانت ندارد. قیمت همکار کالاها برای شما کنار قیمت مصرف‌کننده نمایش داده می‌شود.</p>
		</div>
		<?php
	}

	/* ---------- admin ---------- */

	public static function admin_menu() {
		$t = self::totals();
		$n = $t['approved']['n'];
		add_submenu_page( KP_Admin::PARENT, 'بازاریابان و پورسانت', 'بازاریابان' . ( $n ? ' <span class="awaiting-mod">' . (int) $n . '</span>' : '' ), 'manage_woocommerce', self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function admin_url( $args = array() ) {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::PAGE ) );
	}

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'list'; // phpcs:ignore
		?>
		<div class="wrap kp-admin" dir="rtl">
			<h1 class="wp-heading-inline">بازاریابان و پورسانت</h1>
			<?php if ( isset( $_GET['kp_msg'] ) ) : // phpcs:ignore ?><div class="notice notice-<?php echo isset( $_GET['kp_err'] ) ? 'error' : 'success'; // phpcs:ignore ?> is-dismissible"><p><?php echo esc_html( wp_unslash( $_GET['kp_msg'] ) ); // phpcs:ignore ?></p></div><?php endif; ?>
			<?php if ( ! self::enabled() ) : ?><div class="notice notice-warning"><p>کد بازاریاب در تنظیمات خاموش است؛ پیوندها و کدها پذیرفته نمی‌شوند و پورسانتی ثبت نمی‌شود. <a href="<?php echo esc_url( KP_Settings::url( 'marketers' ) ); ?>">تنظیمات</a></p></div><?php endif; ?>
			<nav class="nav-tab-wrapper">
				<a class="nav-tab <?php echo 'list' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( self::admin_url() ); ?>">بازاریابان</a>
				<a class="nav-tab <?php echo 'supervisors' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( KP_Supervisor::admin_url() ); ?>">سرپرستان</a>
				<a class="nav-tab <?php echo 'commissions' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( self::admin_url( array( 'tab' => 'commissions' ) ) ); ?>">پورسانت‌ها و پرداخت</a>
				<a class="nav-tab <?php echo 'add' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( self::admin_url( array( 'tab' => 'add' ) ) ); ?>">+ افزودن بازاریاب</a>
			</nav>
			<style>
				.kp-admin .kp-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin:16px 0}
				.kp-admin .kp-kpi{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:14px}.kp-admin .kp-kpi b{display:block;font-size:18px;margin-top:4px}
				.kp-admin .kp-kpi--ok{border-color:#68de7c;background:#edfaef}
				.kp-admin .kp-on{color:#00631d;font-weight:600}.kp-admin .kp-off{color:#b32d2e;font-weight:600}
				.kp-admin code.kp-code{font-size:14px;padding:2px 8px}
				.kp-admin .kp-badge{display:inline-block;padding:2px 10px;border-radius:10px;font-size:12px;background:#f0f0f1}
				.kp-admin .kp-badge--approved{background:#edfaef;color:#00631d}.kp-admin .kp-badge--pending{background:#fcf9e8;color:#8a6d00}
				.kp-admin .kp-badge--paid{background:#f0f6fc;color:#0a4b78}.kp-admin .kp-badge--void{background:#fcf0f1;color:#8a2424}
				.kp-admin .kp-box{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px 20px;margin-top:16px;max-width:760px}
			</style>
			<?php
			if ( 'add' === $tab || ( 'edit' === $tab && ! empty( $_GET['user'] ) ) ) { // phpcs:ignore
				self::render_form( 'edit' === $tab ? (int) $_GET['user'] : 0 ); // phpcs:ignore
			} elseif ( 'supervisors' === $tab ) {
				KP_Supervisor::render_admin();
			} elseif ( 'commissions' === $tab ) {
				self::render_commissions();
			} else {
				self::render_list();
			}
			?>
		</div>
		<?php
	}

	private static function render_list() {
		global $wpdb;
		$list  = self::marketers();
		$tot   = self::totals();
		$cust  = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT meta_value m, COUNT(*) n FROM {$wpdb->usermeta} WHERE meta_key = %s GROUP BY meta_value", self::REF ) ) as $r ) { // phpcs:ignore
			$cust[ (int) $r->m ] = (int) $r->n;
		}
		$by = array();
		foreach ( (array) $wpdb->get_results( 'SELECT marketer_id m, status, SUM(amount) s, SUM(base) b FROM ' . self::table() . ' GROUP BY marketer_id, status' ) as $r ) { // phpcs:ignore
			$by[ (int) $r->m ][ $r->status ] = array( 's' => (float) $r->s, 'b' => (float) $r->b );
		}
		$g = function ( $m, $st, $k ) use ( $by ) {
			return isset( $by[ $m ][ $st ] ) ? $by[ $m ][ $st ][ $k ] : 0.0;
		};
		?>
		<div class="kp-kpis">
			<div class="kp-kpi">بازاریابان فعال<b><?php echo esc_html( KP_Jalali::fa( count( array_filter( $list, function ( $u ) { return '1' === get_user_meta( $u->ID, self::ACTIVE, true ); } ) ) ) ); ?> از <?php echo esc_html( KP_Jalali::fa( count( $list ) ) ); ?></b></div>
			<div class="kp-kpi">مشتریان معرفی‌شده<b><?php echo esc_html( KP_Jalali::fa( array_sum( $cust ) ) ); ?></b></div>
			<div class="kp-kpi kp-kpi--ok">قابل پرداخت<b><?php echo wp_kses_post( wc_price( $tot['approved']['s'] ) ); ?></b></div>
			<div class="kp-kpi">در انتظار<b><?php echo wp_kses_post( wc_price( $tot['pending']['s'] ) ); ?></b></div>
			<div class="kp-kpi">پرداخت‌شده<b><?php echo wp_kses_post( wc_price( $tot['paid']['s'] ) ); ?></b></div>
		</div>
		<table class="widefat striped">
			<thead><tr><th>بازاریاب</th><th>کد</th><th>وضعیت</th><th>درصد / سرپرست</th><th>مشتریان</th><th>فروش ایجادشده</th><th>قابل پرداخت</th><th>پرداخت‌شده</th><th></th></tr></thead>
			<tbody>
			<?php if ( ! $list ) : ?><tr><td colspan="9">هنوز بازاریابی نیست. از «افزودن بازاریاب» شروع کنید یا در ویرایش کاربر، نقش را «بازاریاب» بگذارید.</td></tr><?php endif; ?>
			<?php foreach ( $list as $u ) :
				$on   = '1' === get_user_meta( $u->ID, self::ACTIVE, true );
				$tog  = wp_nonce_url( admin_url( 'admin-post.php?action=kp_mkt_toggle&user=' . $u->ID ), 'kp_mkt_toggle_' . $u->ID );
				?>
				<tr>
					<td><b><?php echo esc_html( self::name_of( $u->ID ) ); ?></b><br><small dir="ltr"><?php echo esc_html( get_user_meta( $u->ID, 'kp_mobile', true ) ); ?></small></td>
					<td><code class="kp-code" dir="ltr"><?php echo esc_html( self::code_of( $u->ID ) ); ?></code></td>
					<td><span class="<?php echo $on ? 'kp-on' : 'kp-off'; ?>"><?php echo $on ? '● فعال' : '● غیرفعال'; ?></span><br><a href="<?php echo esc_url( $tog ); ?>" onclick="return confirm('<?php echo $on ? 'کد غیرفعال شود؟ از این پس پورسانتی ثبت نمی‌شود.' : 'کد فعال شود؟'; ?>');"><?php echo $on ? 'غیرفعال کردن' : 'فعال کردن'; ?></a></td>
					<td><?php $ri = self::rate_info( $u->ID ); echo esc_html( KP_Jalali::fa( $ri[0] ) ); ?>٪ <small>(<?php echo esc_html( self::rate_source_label( $ri[1] ) ); ?>)</small><?php $sp = KP_Supervisor::valid_supervisor_of( $u->ID ); echo $sp ? '<br><small>تیم <a href="' . esc_url( KP_Supervisor::admin_url( array( 'user' => $sp ) ) ) . '">' . esc_html( self::name_of( $sp ) ) . '</a></small>' : ''; ?></td>
					<td><a href="<?php echo esc_url( admin_url( 'users.php?kp_marketer=' . $u->ID ) ); ?>"><?php echo esc_html( KP_Jalali::fa( isset( $cust[ $u->ID ] ) ? $cust[ $u->ID ] : 0 ) ); ?></a></td>
					<td><?php echo wp_kses_post( wc_price( $g( $u->ID, 'pending', 'b' ) + $g( $u->ID, 'approved', 'b' ) + $g( $u->ID, 'paid', 'b' ) ) ); ?></td>
					<td><b><?php echo wp_kses_post( wc_price( $g( $u->ID, 'approved', 's' ) ) ); ?></b><?php if ( $g( $u->ID, 'approved', 's' ) > 0 ) : ?><br><a href="<?php echo esc_url( self::admin_url( array( 'tab' => 'commissions', 'marketer' => $u->ID, 'status' => 'approved' ) ) ); ?>">ثبت پرداخت</a><?php endif; ?></td>
					<td><?php echo wp_kses_post( wc_price( $g( $u->ID, 'paid', 's' ) ) ); ?></td>
					<td><a class="button button-small" href="<?php echo esc_url( self::admin_url( array( 'tab' => 'edit', 'user' => $u->ID ) ) ); ?>">ویرایش</a> <a class="button button-small" href="<?php echo esc_url( self::admin_url( array( 'tab' => 'commissions', 'marketer' => $u->ID ) ) ); ?>">پورسانت‌ها</a><?php if ( current_user_can( KP_Spm::CAP_VIEW ) ) : ?> <a class="button button-small" href="<?php echo esc_url( KP_Spm::url( array( 'tab' => 'profile', 'user' => $u->ID ) ) ); ?>">عملکرد</a><?php endif; ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description">غیرفعال کردن کد: پیوند و کد دیگر پذیرفته نمی‌شود و از سپارش‌های بعدی مشتریانش پورسانتی ثبت نمی‌شود؛ مشتریان به او وصل می‌مانند و پورسانت‌های پیشین پرداختنی‌اند. برای سپردن مشتریان به بازاریاب دیگر، کاربر را ویرایش کنید.</p>
		<?php
	}

	private static function render_form( $uid ) {
		$u    = $uid ? get_userdata( $uid ) : null;
		$edit = $u && self::is_marketer( $uid );
		?>
		<div class="kp-box">
			<h2><?php echo $edit ? 'ویرایش بازاریاب — ' . esc_html( self::name_of( $uid ) ) : 'افزودن بازاریاب'; ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="kp_mkt_save">
				<input type="hidden" name="user" value="<?php echo (int) $uid; ?>">
				<?php wp_nonce_field( 'kp_mkt_save' ); ?>
				<table class="form-table">
					<?php if ( ! $edit ) : ?>
						<tr><th>شمارهٔ موبایل <span style="color:#b32d2e">*</span></th><td><input type="text" name="mobile" class="regular-text" dir="ltr" placeholder="09123456789" required><p class="description">اگر حسابی با این شماره نباشد ساخته می‌شود؛ بازاریاب با همین شماره و کد پیامکی وارد پنل می‌شود. حساب مشتری عادی به بازاریاب تبدیل می‌شود؛ حساب کارکنان و همکاران پذیرفته نیست.</p></td></tr>
						<tr><th>نام و نام خانوادگی</th><td><input type="text" name="first_name" placeholder="نام" class="regular-text"> <input type="text" name="last_name" placeholder="نام خانوادگی" class="regular-text"></td></tr>
					<?php endif; ?>
					<tr><th>کد بازاریاب</th><td><input type="text" name="code" value="<?php echo esc_attr( $edit ? self::code_of( $uid ) : '' ); ?>" dir="ltr" maxlength="16" style="text-transform:uppercase"><p class="description">۴ تا ۱۶ حرف لاتین یا رقم (مثلاً ALI20). خالی = ساخت خودکار.<?php echo $edit ? ' تغییر کد، پیوند پیشین را از کار می‌اندازد؛ مشتریان قبلی وصل می‌مانند.' : ''; ?></p></td></tr>
					<tr><th>درصد پورسانت</th><td><input type="text" name="rate" value="<?php echo esc_attr( $edit ? get_user_meta( $uid, self::RATE, true ) : '' ); ?>" dir="ltr" size="6"> ٪ <p class="description">خالی = بر اساس سطح بازاریاب (اگر در «مرکز عملکرد ← امتیاز و سطح» روشن باشد) وگرنه پیش‌فرض (<?php echo esc_html( KP_Jalali::fa( (float) KP_Settings::get( 'mkt_rate' ) ) ); ?>٪).<?php if ( $edit ) : $ri = self::rate_info( $uid ); ?> درصد فعلی: <b><?php echo esc_html( KP_Jalali::fa( $ri[0] ) ); ?>٪</b> (<?php echo esc_html( self::rate_source_label( $ri[1] ) ); ?>).<?php endif; ?> تغییر درصد فقط روی سپارش‌ها و فاکتورهای تازه اثر دارد.</p></td></tr>
					<?php $sups = KP_Spm_Teams::supervisors(); if ( ! $sups ) : ?><tr><th>سرپرست فروش (تیم)</th><td>هنوز سرپرستی تعریف نشده است. <a href="<?php echo esc_url( KP_Supervisor::admin_url( array( 'new' => 1 ) ) ); ?>">افزودن سرپرست فروش</a></td></tr><?php elseif ( ! $edit || ! KP_Spm_Teams::is_supervisor( $uid ) ) : $cur = $edit ? KP_Spm_Teams::supervisor_of( $uid ) : 0; ?><tr><th>سرپرست فروش (تیم)</th><td><select name="supervisor"><option value="0">— بدون سرپرست —</option><?php foreach ( $sups as $sp ) : ?><option value="<?php echo (int) $sp->ID; ?>" <?php selected( $cur, (int) $sp->ID ); ?>><?php echo esc_html( self::name_of( $sp->ID ) ); ?></option><?php endforeach; ?></select><p class="description">سرپرست فقط بازاریابان تیم خودش را در فاکتورها و مرکز عملکرد می‌بیند.</p></td></tr><?php endif; ?>
					<tr><th>وضعیت</th><td><label><input type="checkbox" name="active" value="1" <?php checked( ! $edit || '1' === get_user_meta( $uid, self::ACTIVE, true ) ); ?>> کد فعال است</label></td></tr>
					<tr><th>یادداشت</th><td><input type="text" name="note" class="large-text" placeholder="مثلاً منطقه یا شمارهٔ کارت برای واریز"></td></tr>
				</table>
				<?php submit_button( $edit ? 'ذخیره' : 'افزودن بازاریاب' ); ?>
			</form>
			<?php if ( $edit ) : $log = get_user_meta( $uid, 'kp_mkt_log', true ); if ( is_array( $log ) && $log ) : ?>
				<h3>سابقهٔ فعال‌سازی</h3><ul>
				<?php foreach ( array_reverse( $log ) as $l ) : $by = get_userdata( (int) $l['by'] ); ?>
					<li><?php echo 'on' === $l['a'] ? '<span class="kp-on">فعال</span>' : '<span class="kp-off">غیرفعال</span>'; ?> — <?php echo esc_html( KP_Jalali::from_ymd( substr( $l['t'], 0, 10 ) ) ); ?><?php echo $by ? ' — ' . esc_html( $by->display_name ) : ''; ?><?php echo ! empty( $l['n'] ) ? ' — ' . esc_html( $l['n'] ) : ''; ?></li>
				<?php endforeach; ?></ul>
			<?php endif; endif; ?>
		</div>
		<?php
	}

	private static function render_commissions() {
		$mid    = isset( $_GET['marketer'] ) ? (int) $_GET['marketer'] : 0; // phpcs:ignore
		$status = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : ''; // phpcs:ignore
		$rows   = self::query( array( 'marketer_id' => $mid, 'status' => $status, 'limit' => 500 ) );
		$can    = $mid && 'approved' === $status && $rows && KP_Spm_Audit::can_pay();
		?>
		<form method="get" style="margin:14px 0">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>"><input type="hidden" name="tab" value="commissions">
			<select name="marketer"><option value="">همهٔ بازاریابان</option>
				<?php foreach ( self::marketers() as $m ) : ?><option value="<?php echo (int) $m->ID; ?>" <?php selected( $mid, $m->ID ); ?>><?php echo esc_html( self::name_of( $m->ID ) . ' — ' . self::code_of( $m->ID ) ); ?></option><?php endforeach; ?>
			</select>
			<select name="status"><option value="">همهٔ وضعیت‌ها</option>
				<?php foreach ( self::statuses() as $k => $l ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $status, $k ); ?>><?php echo esc_html( $l ); ?></option><?php endforeach; ?>
			</select>
			<button class="button">نمایش</button>
			<a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'kp_mkt_export', 'marketer' => $mid, 'status' => $status ), admin_url( 'admin-post.php' ) ), 'kp_mkt_export' ) ); ?>">خروجی CSV</a>
		</form>
		<?php if ( ! KP_Spm_Audit::can_pay() ) : ?><p class="description">ثبت پرداخت پورسانت فقط برای مدیر کل (دسترسی مالی) فعال است.</p><?php elseif ( ! $can ) : ?><p class="description">برای ثبت پرداخت، یک بازاریاب و وضعیت «قابل پرداخت» را برگزینید.</p><?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="kp_mkt_pay"><input type="hidden" name="marketer" value="<?php echo (int) $mid; ?>">
			<?php wp_nonce_field( 'kp_mkt_pay' ); ?>
			<table class="widefat striped">
				<thead><tr><?php if ( $can ) : ?><td class="check-column"><input type="checkbox" checked onclick="document.querySelectorAll('.kp-pay-id').forEach(function(c){c.checked=this.checked}.bind(this))"></td><?php endif; ?><th>تاریخ</th><th>بازاریاب</th><th>مشتری</th><th>سپارش</th><th>مبلغ خالص</th><th>درصد</th><th>پورسانت</th><th>وضعیت</th></tr></thead>
				<tbody>
				<?php if ( ! $rows ) : ?><tr><td colspan="9">موردی نیست.</td></tr><?php endif; ?>
				<?php $sum = 0; foreach ( $rows as $r ) : $sum += (float) $r->amount; $o = $r->order_id ? wc_get_order( $r->order_id ) : null; ?>
					<tr>
						<?php if ( $can ) : ?><th class="check-column"><input type="checkbox" class="kp-pay-id" name="ids[]" value="<?php echo (int) $r->id; ?>" checked></th><?php endif; ?>
						<td><?php echo esc_html( KP_Jalali::from_ymd( substr( $r->created_at, 0, 10 ) ) ); ?></td>
						<td><?php echo esc_html( self::name_of( $r->marketer_id ) ); ?></td>
						<?php if ( 'order' !== $r->kind ) : ?>
						<td colspan="2"><b><?php echo esc_html( self::kind_label( $r->kind ) ); ?></b><br><small><?php echo esc_html( $r->note ); ?></small></td>
						<?php else : ?>
						<td><?php echo esc_html( self::customer_label( $r->customer_id ) ); ?></td>
						<td><?php echo $o ? '<a href="' . esc_url( $o->get_edit_order_url() ) . '">#' . esc_html( $o->get_order_number() ) . '</a> <small>' . esc_html( wc_get_order_status_name( $o->get_status() ) ) . '</small>' : '#' . (int) $r->order_id; ?></td>
						<?php endif; ?>
						<td><?php echo wp_kses_post( wc_price( $r->base ) ); ?></td>
						<td><?php echo esc_html( KP_Jalali::fa( (float) $r->rate ) ); ?>٪</td>
						<td><b><?php echo wp_kses_post( wc_price( $r->amount ) ); ?></b></td>
						<td><span class="kp-badge kp-badge--<?php echo esc_attr( $r->status ); ?>"><?php echo esc_html( self::status_label( $r->status ) ); ?></span><?php echo $r->payout_ref ? '<br><small>' . esc_html( $r->payout_ref ) . '</small>' : ''; ?><?php echo $r->note ? '<br><small style="color:#b32d2e">' . esc_html( $r->note ) . '</small>' : ''; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
				<?php if ( $rows ) : ?><tfoot><tr><td colspan="<?php echo $can ? 7 : 6; ?>">جمع</td><td colspan="2"><b><?php echo wp_kses_post( wc_price( $sum ) ); ?></b></td></tr></tfoot><?php endif; ?>
			</table>
			<?php if ( $can ) : ?>
				<p><input type="text" name="ref" class="regular-text" placeholder="شمارهٔ پیگیری واریز / توضیح" required>
					<?php if ( KP_Wallet::enabled() ) : ?><label style="margin:0 8px"><input type="checkbox" name="to_wallet" value="1"> واریز به کیف پول بازاریاب (به‌جای حساب بانکی)</label><?php endif; ?>
					<button class="button button-primary" onclick="return confirm('پورسانت‌های انتخاب‌شده «پرداخت شد» ثبت شوند؟');">ثبت پرداخت انتخاب‌شده‌ها</button></p>
			<?php endif; ?>
		</form>
		<?php
	}

	private static function back( $msg, $args = array(), $err = false ) {
		$args['kp_msg'] = rawurlencode( $msg );
		if ( $err ) {
			$args['kp_err'] = 1;
		}
		wp_safe_redirect( self::admin_url( $args ) );
		exit;
	}

	public static function handle_save() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'kp_mkt_save' );
		$in     = wp_unslash( $_POST ); // phpcs:ignore
		$uid    = isset( $in['user'] ) ? (int) $in['user'] : 0;
		$is_new = ! $uid;
		$before = $uid ? self::audit_state( $uid ) : null;
		if ( ! $uid ) {
			$u = self::account_for_mobile( isset( $in['mobile'] ) ? $in['mobile'] : '', isset( $in['first_name'] ) ? $in['first_name'] : '', isset( $in['last_name'] ) ? $in['last_name'] : '' );
			if ( is_wp_error( $u ) ) {
				self::back( $u->get_error_message(), array( 'tab' => 'add' ), true );
			}
			$uid = $u->ID;
			$r   = self::make_marketer( $uid );
			if ( is_wp_error( $r ) ) {
				self::back( $r->get_error_message(), array( 'tab' => 'add' ), true );
			}
		} elseif ( ! self::is_marketer( $uid ) ) {
			self::back( 'این کاربر بازاریاب نیست.', array(), true );
		}
		$code = self::normalize_code( isset( $in['code'] ) ? $in['code'] : '' );
		if ( '' !== $code && $code !== self::code_of( $uid ) ) {
			$other = self::find_by_code( $code );
			if ( ! self::valid_code( $code ) || ( $other && (int) $other->ID !== $uid ) ) {
				self::back( 'کد «' . $code . '» درست نیست یا متعلق به بازاریاب دیگری است.', array( 'tab' => 'edit', 'user' => $uid ), true );
			}
			update_user_meta( $uid, self::CODE, $code );
		}
		$rate = preg_replace( '/[^0-9.]/', '', KP_Auth::normalize_digits( isset( $in['rate'] ) ? $in['rate'] : '' ) );
		if ( '' === $rate ) {
			delete_user_meta( $uid, self::RATE );
		} else {
			update_user_meta( $uid, self::RATE, (string) min( 50, max( 0, (float) $rate ) ) );
		}
		if ( isset( $in['supervisor'] ) ) {
			KP_Spm_Teams::assign( $uid, (int) $in['supervisor'] );
		}
		$on = ! empty( $in['active'] );
		if ( $on !== ( '1' === get_user_meta( $uid, self::ACTIVE, true ) ) ) {
			self::set_active( $uid, $on, isset( $in['note'] ) ? $in['note'] : '' );
		}
		if ( ! empty( $in['note'] ) ) {
			update_user_meta( $uid, 'kp_mkt_note', sanitize_text_field( $in['note'] ) );
		}
		$after = self::audit_state( $uid );
		if ( $is_new || $after !== $before ) {
			KP_Spm_Audit::log( $is_new ? 'marketer_create' : 'marketer_update', 'user', $uid, $before, $after, isset( $in['note'] ) ? $in['note'] : '' );
		}
		self::back( 'بازاریاب ذخیره شد — کد: ' . self::code_of( $uid ), array( 'tab' => 'edit', 'user' => $uid ) );
	}

	/** What the audit log keeps for a marketer: code, own rate, status. */
	private static function audit_state( $uid ) {
		return array( 'code' => self::code_of( $uid ), 'rate' => (string) get_user_meta( $uid, self::RATE, true ), 'active' => (string) get_user_meta( $uid, self::ACTIVE, true ), 'supervisor' => (string) get_user_meta( $uid, KP_Spm_Teams::META, true ) );
	}

	public static function handle_toggle() {
		$uid = isset( $_GET['user'] ) ? (int) $_GET['user'] : 0; // phpcs:ignore
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'kp_mkt_toggle_' . $uid );
		if ( self::is_marketer( $uid ) ) {
			$on = '1' !== get_user_meta( $uid, self::ACTIVE, true );
			self::set_active( $uid, $on );
			KP_Spm_Audit::log( 'marketer_toggle', 'user', $uid, array( 'active' => $on ? '0' : '1' ), array( 'active' => $on ? '1' : '0' ) );
			self::back( 'کد ' . self::code_of( $uid ) . ( $on ? ' فعال شد.' : ' غیرفعال شد.' ) );
		}
		self::back( 'بازاریاب یافت نشد.', array(), true );
	}

	public static function handle_pay() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! KP_Spm_Audit::can_pay() ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'kp_mkt_pay' );
		$mid  = isset( $_POST['marketer'] ) ? (int) $_POST['marketer'] : 0; // phpcs:ignore
		$ids  = isset( $_POST['ids'] ) ? (array) wp_unslash( $_POST['ids'] ) : array(); // phpcs:ignore
		$ref  = isset( $_POST['ref'] ) ? sanitize_text_field( wp_unslash( $_POST['ref'] ) ) : ''; // phpcs:ignore
		$paid = array();
		$sum  = self::pay( $ids, $mid, $ref, $paid );
		$wal  = $sum > 0 && ! empty( $_POST['to_wallet'] ) && KP_Wallet::enabled(); // phpcs:ignore
		if ( $wal ) {
			// Ref built from the rows this request really paid, so a repeat can never credit twice.
			KP_Wallet::post( $mid, $sum, 'commission', 'payout:' . $mid . ':' . md5( implode( ',', $paid ) ), 'پورسانت — ' . $ref );
		}
		if ( $sum > 0 ) {
			KP_Spm_Audit::log( 'commission_pay', 'user', $mid, null, array( 'ids' => $paid, 'sum' => $sum, 'wallet' => $wal ), $ref );
		}
		self::back( $sum > 0 ? 'پرداخت ' . wp_strip_all_tags( html_entity_decode( wc_price( $sum ) ) ) . ' ثبت شد.' : 'موردی ثبت نشد.', array( 'tab' => 'commissions', 'marketer' => $mid, 'status' => 'paid' ), $sum <= 0 );
	}

	public static function handle_export() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'kp_mkt_export' );
		$rows = self::query( array( 'marketer_id' => isset( $_GET['marketer'] ) ? (int) $_GET['marketer'] : 0, 'status' => isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : '', 'limit' => 20000 ) ); // phpcs:ignore
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="kp-commissions-' . current_time( 'Ymd' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, array( 'شناسه', 'نوع', 'تاریخ (شمسی)', 'بازاریاب', 'کد', 'مشتری', 'سپارش', 'مبلغ خالص', 'درصد', 'پورسانت', 'وضعیت', 'تاریخ پرداخت', 'شمارهٔ پیگیری' ) );
		foreach ( $rows as $r ) {
			fputcsv( $out, array( $r->id, self::kind_label( $r->kind ), KP_Jalali::short( substr( $r->created_at, 0, 10 ) ), self::name_of( $r->marketer_id ), self::code_of( $r->marketer_id ), self::customer_label( $r->customer_id ), $r->order_id, $r->base, $r->rate, $r->amount, self::status_label( $r->status ), $r->paid_at ? KP_Jalali::short( substr( $r->paid_at, 0, 10 ) ) : '', $r->payout_ref ) );
		}
		fclose( $out ); // phpcs:ignore
		exit;
	}

	/* ---------- user profile, users list, order screen ---------- */

	public static function user_fields( $user ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		echo '<h2>بازاریاب (کوشا پلاس)</h2><table class="form-table">';
		if ( self::is_marketer( $user->ID ) ) {
			echo '<tr><th>کد و وضعیت</th><td><code dir="ltr">' . esc_html( self::code_of( $user->ID ) ) . '</code> — ' . ( self::is_active( $user->ID ) ? '<b style="color:#00631d">فعال</b>' : '<b style="color:#b32d2e">غیرفعال</b>' ) . ' — ' . esc_html( KP_Jalali::fa( self::rate_of( $user->ID ) ) ) . '٪ <a href="' . esc_url( self::admin_url( array( 'tab' => 'edit', 'user' => $user->ID ) ) ) . '">ویرایش</a></td></tr>';
			$sp = KP_Supervisor::valid_supervisor_of( $user->ID );
			echo '<tr><th>سرپرست فروش</th><td>' . ( $sp ? '<a href="' . esc_url( KP_Supervisor::admin_url( array( 'user' => $sp ) ) ) . '">' . esc_html( self::name_of( $sp ) ) . '</a>' : '—' ) . '</td></tr>';
		} elseif ( self::can_be_referred( $user->ID ) ) {
			$cur = self::marketer_of( $user->ID );
			wp_nonce_field( 'kp_mkt_user', 'kp_mkt_user_nonce' );
			echo '<tr><th><label for="kp_marketer">بازاریاب معرف</label></th><td><select name="kp_marketer" id="kp_marketer"><option value="0">— ندارد —</option>';
			foreach ( self::marketers() as $m ) {
				echo '<option value="' . (int) $m->ID . '" ' . selected( $cur, $m->ID, false ) . '>' . esc_html( self::name_of( $m->ID ) . ' — ' . self::code_of( $m->ID ) . ( self::is_active( $m->ID ) ? '' : ' (غیرفعال)' ) ) . '</option>';
			}
			echo '</select>';
			if ( $cur ) {
				$at  = get_user_meta( $user->ID, self::REF . '_at', true );
				$via = array( 'link' => 'پیوند معرفی', 'login' => 'برگهٔ ورود', 'dashboard' => 'پیشخوان', 'admin' => 'مدیر' );
				$v   = (string) get_user_meta( $user->ID, self::REF . '_via', true );
				echo '<p class="description">از ' . esc_html( $at ? KP_Jalali::from_ymd( substr( $at, 0, 10 ) ) : '—' ) . ' از راه ' . esc_html( isset( $via[ $v ] ) ? $via[ $v ] : $v ) . '. تغییر، فقط روی سپارش‌های بعدی اثر دارد.</p>';
			}
			echo '</td></tr>';
		}
		if ( KP_Spm_Teams::is_supervisor( $user->ID ) ) {
			echo '<tr><th>سرپرست فروش</th><td>' . esc_html( KP_Jalali::fa( count( KP_Spm_Teams::team_of( $user->ID ) ) ) ) . ' بازاریاب در تیم <a href="' . esc_url( KP_Supervisor::admin_url( array( 'user' => $user->ID ) ) ) . '">تیم و ویرایش</a></td></tr>';
		}
		echo '</table>';
	}

	public static function user_fields_save( $uid ) {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! isset( $_POST['kp_marketer'], $_POST['kp_mkt_user_nonce'] ) ) { // phpcs:ignore
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( $_POST['kp_mkt_user_nonce'] ), 'kp_mkt_user' ) ) { // phpcs:ignore
			return;
		}
		$mid = (int) $_POST['kp_marketer']; // phpcs:ignore
		$cur = self::marketer_of( $uid );
		if ( 0 === $mid && $cur ) {
			self::unassign( $uid );
			KP_Spm_Audit::log( 'marketer_reassign', 'user', $uid, array( 'marketer' => $cur ), array( 'marketer' => 0 ) );
		} elseif ( $mid && self::is_marketer( $mid ) && $mid !== $cur && true === self::assign( $uid, $mid, 'admin', true ) ) {
			KP_Spm_Audit::log( 'marketer_reassign', 'user', $uid, array( 'marketer' => $cur ), array( 'marketer' => $mid ) );
		}
	}

	public static function users_column( $cols ) {
		$cols['kp_mkt'] = 'بازاریاب / سرپرست';
		return $cols;
	}

	public static function users_column_value( $val, $col, $uid ) {
		if ( 'kp_mkt' !== $col ) {
			return $val;
		}
		if ( KP_Spm_Teams::is_supervisor( $uid ) ) {
			return '<a href="' . esc_url( KP_Supervisor::admin_url( array( 'user' => $uid ) ) ) . '"><b>سرپرست فروش</b></a> (' . esc_html( KP_Jalali::fa( count( KP_Spm_Teams::team_of( $uid ) ) ) ) . ' بازاریاب)';
		}
		if ( self::is_marketer( $uid ) ) {
			return '<code dir="ltr">' . esc_html( self::code_of( $uid ) ) . '</code> ' . ( self::is_active( $uid ) ? '<span style="color:#00631d">●</span>' : '<span style="color:#b32d2e">●</span>' );
		}
		$m = self::marketer_of( $uid );
		return $m ? esc_html( self::name_of( $m ) ) : '—';
	}

	public static function order_box( $order ) {
		$row = self::row_for_order( $order->get_id() );
		if ( ! $row ) {
			return;
		}
		echo '<div class="form-field form-field-wide"><h3>پورسانت بازاریاب</h3><p>' . esc_html( self::name_of( $row->marketer_id ) ) . ' (<code dir="ltr">' . esc_html( self::code_of( $row->marketer_id ) ) . '</code>) — ' . esc_html( KP_Jalali::fa( (float) $row->rate ) ) . '٪ = <b>' . wp_kses_post( wc_price( $row->amount ) ) . '</b> — ' . esc_html( self::status_label( $row->status ) ) . '</p>';
		$log = self::history( $row->id );
		if ( $log ) {
			echo '<details><summary>سابقهٔ تغییرات (' . esc_html( KP_Jalali::fa( count( $log ) ) ) . ')</summary><ul style="margin:6px 0">';
			foreach ( $log as $l ) {
				$step = ( '' !== $l->from_status && $l->from_status !== $l->to_status ? self::status_label( $l->from_status ) . ' ← ' : '' ) . self::status_label( $l->to_status );
				echo '<li><small>' . esc_html( KP_Jalali::from_ymd( substr( $l->created_at, 0, 10 ) ) . ' ' . substr( $l->created_at, 11, 5 ) . ' — ' . $step ) . ( abs( (float) $l->old_amount - (float) $l->new_amount ) > 0.001 ? ' — ' . wp_kses_post( wc_price( $l->new_amount ) ) : '' ) . ' — ' . esc_html( $l->reason ) . '</small></li>';
			}
			echo '</ul></details>';
		}
		echo '</div>';
	}
}
