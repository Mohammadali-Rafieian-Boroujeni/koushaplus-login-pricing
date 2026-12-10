<?php
defined( 'ABSPATH' ) || exit;

/**
 * موتور ثبت رویداد — every sales-related action of a marketer becomes one row in kp_events.
 *
 *  - Idempotent: every event carries a dedupe_key (UNIQUE in the table) and is written with
 *    INSERT IGNORE, so a hook that fires twice, a page refresh or a backfill over live data
 *    can never count anything twice. Stats are bumped only when the row was really inserted.
 *  - Attribution: an order belongs to the marketer of its commission row, else to the
 *    customer's marketer if the order was placed after the referral. It is frozen in order
 *    meta (_kp_spm_mkt) the first time it is decided, so later reassignments don't move history.
 *  - Sources: auto (hooks), manual (marketer), admin (manager), system (cron), backfill.
 *  - Off when KP_Spm::on( 'events' ) is false: nothing is hooked, nothing is written.
 * Pure helpers (keys, first / repeat, transitions) are unit-tested.
 */
class KP_Spm_Events {

	const META_MKT  = '_kp_spm_mkt';      // order meta: attributed marketer (0 = nobody)
	const ACTIVE    = 'kp_spm_active_day'; // user meta: last day an active_day event was written
	const BACKFILL  = 'kp_spm_backfill';   // option: backfill state
	const BF_HOOK   = 'kp_spm_backfill_batch';
	const BF_BATCH  = 25;

	/* ---------- vocabulary ---------- */

	public static function types() {
		return array(
			'customer_new'  => __( 'ثبت مشتری جدید', 'koushaplus' ),
			'order_placed'  => __( 'ثبت سفارش', 'koushaplus' ),
			'sale_success'  => __( 'فروش موفق', 'koushaplus' ),
			'sale_failed'   => __( 'فروش ناموفق', 'koushaplus' ),
			'sale_reversed' => __( 'برگشت فروش پس از تکمیل', 'koushaplus' ),
			'reward'        => __( 'پاداش', 'koushaplus' ),
			'active_day'    => __( 'روز فعال', 'koushaplus' ),
			'lead_new'      => __( 'ثبت سرنخ', 'koushaplus' ),
			'followup'      => __( 'پیگیری مشتری', 'koushaplus' ),
			'lead_status'   => __( 'تغییر وضعیت مشتری', 'koushaplus' ),
			'mission_done'  => __( 'انجام مأموریت', 'koushaplus' ),
			'training'      => __( 'شرکت در آموزش', 'koushaplus' ),
			'cooperation'   => __( 'فعالیت همکاری', 'koushaplus' ),
			'level_change'  => __( 'تغییر سطح', 'koushaplus' ),
		);
	}

	public static function sources() {
		return array(
			'auto'     => __( 'خودکار', 'koushaplus' ),
			'manual'   => __( 'ثبت بازاریاب', 'koushaplus' ),
			'admin'    => __( 'ثبت مدیر', 'koushaplus' ),
			'system'   => __( 'سامانه', 'koushaplus' ),
			'backfill' => __( 'سوابق گذشته', 'koushaplus' ),
		);
	}

	public static function label( $type ) {
		$t = self::types();
		return isset( $t[ $type ] ) ? $t[ $type ] : $type;
	}

	/* ---------- pure helpers (unit-tested) ---------- */

	/** dedupe key: «sale_success:123», «active_day:5:2026-12-08». */
	public static function key( $event, ...$parts ) {
		return substr( $event . ':' . implode( ':', array_map( 'strval', $parts ) ), 0, 120 );
	}

	/** First purchase of the customer or a repeat one, from the number of earlier completed orders. */
	public static function first_or_repeat( $earlier_completed ) {
		return (int) $earlier_completed > 0 ? 'repeat' : 'first';
	}

	/**
	 * Which event an order status change produces: '' (none), sale_success, sale_failed, sale_reversed.
	 * $was_success: a sale_success event already exists for this order.
	 */
	public static function transition_event( $to, $was_success ) {
		if ( 'completed' === $to ) {
			return $was_success ? '' : 'sale_success';
		}
		if ( in_array( $to, array( 'cancelled', 'failed', 'refunded' ), true ) ) {
			return $was_success ? 'sale_reversed' : 'sale_failed';
		}
		return '';
	}

	/** Should an order (placed $order_created) count for a customer referred on $referred_at? */
	public static function placed_after_referral( $order_created, $referred_at ) {
		return '' !== (string) $referred_at && '' !== (string) $order_created && strtotime( $order_created ) >= strtotime( $referred_at );
	}

	/* ---------- storage ---------- */

	public static function table() {
		return KP_Spm_Schema::table( 'kp_events' );
	}

	/**
	 * Write one event. Returns the new row ID, or 0 when it was a duplicate / invalid / module off.
	 * $a: subject_type, subject_id, outcome, source, amount, meta (array), dedupe (required), at (Y-m-d H:i:s).
	 */
	public static function record( $uid, $event, array $a = array() ) {
		global $wpdb;
		$uid = (int) $uid;
		if ( ! $uid || ! isset( self::types()[ $event ] ) || empty( $a['dedupe'] ) || ! KP_Spm::on( 'events' ) ) {
			return 0;
		}
		$src = isset( $a['source'] ) && isset( self::sources()[ $a['source'] ] ) ? $a['source'] : 'auto';
		$at  = ! empty( $a['at'] ) ? (string) $a['at'] : current_time( 'mysql' );
		$n   = $wpdb->query( $wpdb->prepare( // phpcs:ignore
			'INSERT IGNORE INTO ' . self::table() . ' (user_id, event, subject_type, subject_id, outcome, source, amount, meta, dedupe_key, created_by, created_at) VALUES (%d, %s, %s, %d, %s, %s, %f, %s, %s, %d, %s)',
			$uid,
			$event,
			isset( $a['subject_type'] ) ? sanitize_key( $a['subject_type'] ) : '',
			isset( $a['subject_id'] ) ? (int) $a['subject_id'] : 0,
			isset( $a['outcome'] ) ? sanitize_key( $a['outcome'] ) : '',
			$src,
			isset( $a['amount'] ) ? round( (float) $a['amount'], 2 ) : 0,
			! empty( $a['meta'] ) ? (string) wp_json_encode( $a['meta'], JSON_UNESCAPED_UNICODE ) : '',
			substr( (string) $a['dedupe'], 0, 120 ),
			get_current_user_id(),
			$at
		) );
		if ( 1 !== (int) $n ) {
			return 0; // duplicate (or DB error): nothing counted
		}
		$id = (int) $wpdb->insert_id;
		KP_Spm_Stats::apply( $uid, substr( $at, 0, 10 ), KP_Spm_Stats::deltas( $event, isset( $a['outcome'] ) ? $a['outcome'] : '', isset( $a['amount'] ) ? $a['amount'] : 0 ) );
		do_action( 'kp_spm_event', $id, $uid, $event, $a );
		return $id;
	}

	public static function by_key( $key ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE dedupe_key = %s', $key ) ); // phpcs:ignore
	}

	/** Latest events (manager list / marketer history). */
	public static function recent( array $q = array() ) {
		global $wpdb;
		$w = array( '1=1' );
		$v = array();
		if ( ! empty( $q['user_id'] ) ) {
			$w[] = 'user_id = %d';
			$v[] = (int) $q['user_id'];
		}
		if ( ! empty( $q['event'] ) && isset( self::types()[ $q['event'] ] ) ) {
			$w[] = 'event = %s';
			$v[] = $q['event'];
		}
		$limit = isset( $q['limit'] ) ? min( 500, max( 1, (int) $q['limit'] ) ) : 100;
		$sql   = 'SELECT * FROM ' . self::table() . ' WHERE ' . implode( ' AND ', $w ) . ' ORDER BY created_at DESC, id DESC LIMIT ' . $limit;
		return (array) ( $v ? $wpdb->get_results( $wpdb->prepare( $sql, $v ) ) : $wpdb->get_results( $sql ) ); // phpcs:ignore
	}

	/** Counts per event type since $since. */
	public static function counts( $since ) {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT event, COUNT(*) n FROM ' . self::table() . ' WHERE created_at >= %s GROUP BY event', $since ) ) as $r ) { // phpcs:ignore
			$out[ $r->event ] = (int) $r->n;
		}
		return $out;
	}

	/* ---------- hooks ---------- */

	public static function init() {
		add_action( self::BF_HOOK, array( __CLASS__, 'backfill_batch' ) );
		add_action( 'admin_post_kp_spm_backfill', array( __CLASS__, 'handle_backfill' ) );
		if ( ! KP_Spm::on( 'events' ) ) {
			return;
		}
		add_action( 'kp_marketer_assigned', array( __CLASS__, 'on_assigned' ), 20, 3 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'on_new_order' ), 40, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'on_new_order' ), 40 );
		add_action( 'woocommerce_process_shop_order_meta', array( __CLASS__, 'on_new_order' ), 80 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status' ), 40, 3 );
		add_action( 'kp_reward_added', array( __CLASS__, 'on_reward' ), 20, 5 );
		add_action( 'wp_login', array( __CLASS__, 'on_login' ), 30, 2 );
		add_action( 'template_redirect', array( __CLASS__, 'on_visit' ), 50 );
	}

	public static function on_assigned( $customer_id, $marketer_id, $via ) {
		self::record( $marketer_id, 'customer_new', array(
			'subject_type' => 'user',
			'subject_id'   => $customer_id,
			'outcome'      => sanitize_key( $via ),
			'source'       => 'admin' === $via ? 'admin' : 'auto',
			'dedupe'       => self::key( 'customer_new', $customer_id, $marketer_id ),
		) );
	}

	/**
	 * Marketer an order belongs to (0 = none). Frozen in order meta on first decision.
	 * Commission row wins; else the customer's marketer if the order was placed after the referral.
	 */
	public static function marketer_for( $order ) {
		if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() || KP_Wallet::is_topup( $order ) ) {
			return 0;
		}
		$frozen = $order->get_meta( self::META_MKT );
		if ( '' !== (string) $frozen ) {
			return (int) $frozen;
		}
		$row = KP_Marketer::row_for_order( $order->get_id() );
		$mid = $row ? (int) $row->marketer_id : 0;
		if ( ! $mid && $order->get_customer_id() ) {
			$cand    = KP_Marketer::marketer_of( $order->get_customer_id() );
			$created = $order->get_date_created();
			$ref_at  = (string) get_user_meta( $order->get_customer_id(), KP_Marketer::REF . '_at', true );
			if ( $cand && KP_Marketer::is_marketer( $cand ) && $created && self::placed_after_referral( $created->date_i18n( 'Y-m-d H:i:s' ), $ref_at ) ) {
				$mid = $cand;
			}
		}
		$order->update_meta_data( self::META_MKT, (string) $mid );
		$order->save_meta_data();
		return $mid;
	}

	private static function order_meta( $order ) {
		return array( 'customer' => (int) $order->get_customer_id() );
	}

	/** order_placed, dated when the order was created. */
	public static function placed( $order, $source = 'auto' ) {
		$mid = self::marketer_for( $order );
		if ( ! $mid ) {
			return 0;
		}
		$created = $order->get_date_created();
		return self::record( $mid, 'order_placed', array(
			'subject_type' => 'order',
			'subject_id'   => $order->get_id(),
			'source'       => $source,
			'amount'       => KP_Marketer::order_base( $order ),
			'meta'         => self::order_meta( $order ),
			'dedupe'       => self::key( 'order_placed', $order->get_id() ),
			'at'           => $created ? $created->date_i18n( 'Y-m-d H:i:s' ) : '',
		) );
	}

	public static function on_new_order( $order_id, $posted = null, $order = null ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id instanceof WC_Order ? $order_id->get_id() : $order_id );
		if ( $order ) {
			self::placed( $order );
		}
	}

	/** Number of the customer's completed orders created before $order. */
	private static function earlier_completed( $order ) {
		$created = $order->get_date_created();
		if ( ! $order->get_customer_id() || ! $created ) {
			return 0;
		}
		return count( wc_get_orders( array(
			'customer_id'  => $order->get_customer_id(),
			'status'       => array( 'wc-completed' ),
			'type'         => 'shop_order',
			'date_created' => '<' . $created->getTimestamp(),
			'exclude'      => array( $order->get_id() ),
			'limit'        => 1,
			'return'       => 'ids',
		) ) );
	}

	/** Sale outcome events on status changes (and order_placed if it was missed). */
	public static function on_status( $order_id, $from, $to ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		self::placed( $order );
		$mid = self::marketer_for( $order );
		if ( ! $mid ) {
			return;
		}
		$success = self::by_key( self::key( 'sale_success', $order_id ) );
		$event   = self::transition_event( $to, (bool) $success );
		if ( '' === $event ) {
			return;
		}
		$a = array(
			'subject_type' => 'order',
			'subject_id'   => $order_id,
			'meta'         => self::order_meta( $order ) + array( 'from' => $from, 'to' => $to ),
			'dedupe'       => self::key( $event, $order_id ),
		);
		if ( 'sale_success' === $event ) {
			$a['amount']  = KP_Marketer::order_base( $order );
			$a['outcome'] = self::first_or_repeat( self::earlier_completed( $order ) );
		} elseif ( 'sale_reversed' === $event ) {
			$a['amount']  = (float) $success->amount; // take back exactly what was counted
			$a['outcome'] = $to;
		} else {
			$a['amount']  = KP_Marketer::order_base( $order );
			$a['outcome'] = $to;
		}
		self::record( $mid, $event, $a );
	}

	public static function on_reward( $row_id, $marketer_id, $amount, $kind, $source_ref ) {
		self::record( $marketer_id, 'reward', array(
			'subject_type' => 'commission',
			'subject_id'   => $row_id,
			'outcome'      => $kind,
			'source'       => 'system',
			'amount'       => $amount,
			'dedupe'       => self::key( 'reward', $source_ref ),
		) );
	}

	/** One active_day per marketer per day; a user-meta check keeps it to one DB write a day. */
	public static function mark_active( $uid ) {
		$today = current_time( 'Y-m-d' );
		if ( ! $uid || get_user_meta( $uid, self::ACTIVE, true ) === $today || ! KP_Marketer::is_marketer( $uid ) ) {
			return;
		}
		update_user_meta( $uid, self::ACTIVE, $today );
		self::record( $uid, 'active_day', array( 'dedupe' => self::key( 'active_day', $uid, $today ) ) );
	}

	public static function on_login( $login, $user ) {
		if ( $user instanceof WP_User ) {
			self::mark_active( $user->ID );
		}
	}

	public static function on_visit() {
		if ( is_user_logged_in() && ! wp_doing_ajax() ) {
			self::mark_active( get_current_user_id() );
		}
	}

	/* ---------- backfill (past referrals and orders) ---------- */

	public static function backfill_state() {
		return wp_parse_args( (array) get_option( self::BACKFILL, array() ), array( 'status' => 'idle', 'offset' => 0, 'customers' => 0, 'events' => 0, 'started' => '', 'finished' => '', 'error' => '' ) );
	}

	private static function save_state( array $s ) {
		update_option( self::BACKFILL, $s, false );
	}

	private static function enqueue( $delay = 0 ) {
		if ( function_exists( 'as_enqueue_async_action' ) && ! $delay ) {
			as_enqueue_async_action( self::BF_HOOK, array(), 'koushaplus' );
		} else {
			wp_schedule_single_event( time() + max( 1, (int) $delay ), self::BF_HOOK );
		}
	}

	public static function handle_backfill() {
		if ( ! current_user_can( KP_Spm::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'دسترسی ندارید.', 'koushaplus' ) );
		}
		check_admin_referer( 'kp_spm_backfill' );
		$do = isset( $_POST['do'] ) ? sanitize_key( $_POST['do'] ) : ''; // phpcs:ignore
		if ( 'rebuild' === $do ) {
			$n = KP_Spm_Stats::rebuild_all();
			KP_Spm_Audit::log( 'spm_stats_rebuild', 'option', 0, null, array( 'rows' => $n ) );
		} elseif ( 'start' === $do && KP_Spm::on( 'events' ) ) {
			$s = self::backfill_state();
			if ( 'running' !== $s['status'] ) {
				self::save_state( array( 'status' => 'running', 'offset' => 0, 'customers' => 0, 'events' => 0, 'started' => current_time( 'mysql' ), 'finished' => '', 'error' => '' ) );
				KP_Spm_Audit::log( 'spm_backfill', 'option', 0, null, array( 'start' => 1 ) );
				self::enqueue();
			}
		}
		wp_safe_redirect( KP_Spm::url( array( 'tab' => 'events', 'kp_saved' => 1 ) ) );
		exit;
	}

	/** One batch: BF_BATCH referred customers, their referral and all their orders. Re-queues itself. */
	public static function backfill_batch() {
		$s = self::backfill_state();
		if ( 'running' !== $s['status'] || ! KP_Spm::on( 'events' ) ) {
			return;
		}
		$lock = 'kp_spm_backfill';
		global $wpdb;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return; // another batch is running
		}
		$users = get_users( array( 'meta_key' => KP_Marketer::REF, 'orderby' => 'ID', 'order' => 'ASC', 'number' => self::BF_BATCH, 'offset' => (int) $s['offset'], 'fields' => 'ID' ) ); // phpcs:ignore
		$made  = 0;
		foreach ( $users as $cid ) {
			$made += self::backfill_customer( (int) $cid );
		}
		$s['offset']    += count( $users );
		$s['customers'] += count( $users );
		$s['events']    += $made;
		if ( count( $users ) < self::BF_BATCH ) {
			$s['status']   = 'done';
			$s['finished'] = current_time( 'mysql' );
			self::save_state( $s );
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			KP_Spm_Stats::rebuild_all();
			return;
		}
		self::save_state( $s );
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		self::enqueue();
	}

	/** Referral + orders of one customer, with their historical dates. Returns events written. */
	public static function backfill_customer( $cid ) {
		$mid    = KP_Marketer::marketer_of( $cid );
		$ref_at = (string) get_user_meta( $cid, KP_Marketer::REF . '_at', true );
		$made   = 0;
		if ( $mid && $ref_at ) {
			$made += self::record( $mid, 'customer_new', array(
				'subject_type' => 'user',
				'subject_id'   => $cid,
				'outcome'      => sanitize_key( (string) get_user_meta( $cid, KP_Marketer::REF . '_via', true ) ),
				'source'       => 'backfill',
				'dedupe'       => self::key( 'customer_new', $cid, $mid ),
				'at'           => $ref_at,
			) ) ? 1 : 0;
		}
		$orders = wc_get_orders( array( 'customer_id' => $cid, 'type' => 'shop_order', 'status' => array_keys( wc_get_order_statuses() ), 'orderby' => 'date', 'order' => 'ASC', 'limit' => -1 ) );
		$done   = 0; // completed orders seen so far (any marketer) → first / repeat
		foreach ( $orders as $o ) {
			$om = self::marketer_for( $o );
			if ( $om ) {
				$made += self::placed( $o, 'backfill' ) ? 1 : 0;
				$st    = $o->get_status();
				$ev    = self::transition_event( $st, false );
				if ( $ev ) {
					$when  = 'completed' === $st && $o->get_date_completed() ? $o->get_date_completed() : $o->get_date_modified();
					$made += self::record( $om, $ev, array(
						'subject_type' => 'order',
						'subject_id'   => $o->get_id(),
						'outcome'      => 'sale_success' === $ev ? self::first_or_repeat( $done ) : $st,
						'source'       => 'backfill',
						'amount'       => KP_Marketer::order_base( $o ),
						'meta'         => self::order_meta( $o ),
						'dedupe'       => self::key( $ev, $o->get_id() ),
						'at'           => $when ? $when->date_i18n( 'Y-m-d H:i:s' ) : '',
					) ) ? 1 : 0;
				}
			}
			if ( 'completed' === $o->get_status() ) {
				$done++;
			}
		}
		return $made;
	}

	/* ---------- admin tab ---------- */

	public static function render_admin() {
		$mid   = isset( $_GET['marketer'] ) ? (int) $_GET['marketer'] : 0; // phpcs:ignore
		$ev    = isset( $_GET['event'] ) ? sanitize_key( $_GET['event'] ) : ''; // phpcs:ignore
		$rows  = self::recent( array( 'user_id' => $mid, 'event' => $ev, 'limit' => 200 ) );
		$c30   = self::counts( gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) . ' -30 days' ) ) );
		$bf    = self::backfill_state();
		$can   = current_user_can( KP_Spm::CAP_MANAGE );
		$srcs  = self::sources();
		$stats = KP_Spm_Stats::summary();
		?>
		<?php if ( ! KP_Spm::on( 'events' ) ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'ثبت رویداد خاموش است؛ رویداد تازه‌ای ثبت نمی‌شود.', 'koushaplus' ); ?></p></div>
		<?php endif; ?>
		<section class="kp-hub-grid" style="margin:12px 0 16px">
			<?php foreach ( array( 'customer_new', 'order_placed', 'sale_success', 'sale_failed', 'active_day' ) as $t ) : ?>
				<div class="kp-hub-card"><span class="kp-hub-card__label"><?php echo esc_html( self::label( $t ) ); ?></span><b class="kp-hub-card__value"><?php echo esc_html( KP_Jalali::fa( isset( $c30[ $t ] ) ? $c30[ $t ] : 0 ) ); ?></b><span class="kp-hub-card__sub"><?php esc_html_e( '۳۰ روز اخیر', 'koushaplus' ); ?></span></div>
			<?php endforeach; ?>
		</section>

		<div class="kp-hub-panel" style="max-width:960px">
			<h2><?php esc_html_e( 'سوابق گذشته و آمار روزانه', 'koushaplus' ); ?></h2>
			<p class="description"><?php esc_html_e( 'سوابق گذشته: معرفی مشتریان و سفارش‌های پیشین مشتریان معرفی‌شده با تاریخ واقعی خودشان به رویدادها افزوده می‌شوند. اجرای دوباره چیزی را دوبار نمی‌شمارد. کار در پس‌زمینه و دسته‌های ۲۵ مشتری انجام می‌شود.', 'koushaplus' ); ?></p>
			<p>
				<?php
				$labels = array( 'idle' => __( 'اجرا نشده', 'koushaplus' ), 'running' => __( 'در حال اجرا', 'koushaplus' ), 'done' => __( 'انجام شد', 'koushaplus' ) );
				echo esc_html( sprintf( /* translators: 1: status 2: customers 3: events */ __( 'وضعیت: %1$s — مشتریان بررسی‌شده: %2$s — رویدادهای افزوده: %3$s', 'koushaplus' ), isset( $labels[ $bf['status'] ] ) ? $labels[ $bf['status'] ] : $bf['status'], KP_Jalali::fa( $bf['customers'] ), KP_Jalali::fa( $bf['events'] ) ) );
				echo $bf['finished'] ? ' — ' . esc_html( KP_Jalali::from_ymd( substr( $bf['finished'], 0, 10 ) ) ) : '';
				?>
			</p>
			<p><?php echo esc_html( sprintf( /* translators: 1: rows 2: first day 3: last day */ __( 'آمار روزانه: %1$s ردیف، از %2$s تا %3$s', 'koushaplus' ), KP_Jalali::fa( $stats['rows'] ), $stats['first'] ? KP_Jalali::from_ymd( $stats['first'] ) : '—', $stats['last'] ? KP_Jalali::from_ymd( $stats['last'] ) : '—' ) ); ?></p>
			<?php if ( $can ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
					<input type="hidden" name="action" value="kp_spm_backfill"><input type="hidden" name="do" value="start">
					<?php wp_nonce_field( 'kp_spm_backfill' ); ?>
					<button class="button button-primary" <?php disabled( 'running' === $bf['status'] || ! KP_Spm::on( 'events' ) ); ?>><?php echo 'done' === $bf['status'] ? esc_html__( 'اجرای دوبارهٔ سوابق گذشته', 'koushaplus' ) : esc_html__( 'افزودن سوابق گذشته', 'koushaplus' ); ?></button>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
					<input type="hidden" name="action" value="kp_spm_backfill"><input type="hidden" name="do" value="rebuild">
					<?php wp_nonce_field( 'kp_spm_backfill' ); ?>
					<button class="button"><?php esc_html_e( 'بازسازی آمار روزانه', 'koushaplus' ); ?></button>
				</form>
			<?php endif; ?>
		</div>

		<form method="get" class="kp-filterbar" style="margin-top:16px">
			<input type="hidden" name="page" value="<?php echo esc_attr( KP_Spm::PAGE ); ?>"><input type="hidden" name="tab" value="events">
			<select name="marketer"><option value=""><?php esc_html_e( 'همهٔ بازاریابان', 'koushaplus' ); ?></option>
				<?php foreach ( KP_Marketer::marketers() as $m ) : ?><option value="<?php echo (int) $m->ID; ?>" <?php selected( $mid, $m->ID ); ?>><?php echo esc_html( KP_Marketer::name_of( $m->ID ) ); ?></option><?php endforeach; ?>
			</select>
			<select name="event"><option value=""><?php esc_html_e( 'همهٔ رویدادها', 'koushaplus' ); ?></option>
				<?php foreach ( self::types() as $k => $l ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $ev, $k ); ?>><?php echo esc_html( $l ); ?></option><?php endforeach; ?>
			</select>
			<button class="button"><?php esc_html_e( 'نمایش', 'koushaplus' ); ?></button>
		</form>
		<table class="widefat striped">
			<thead><tr><th><?php esc_html_e( 'زمان', 'koushaplus' ); ?></th><th><?php esc_html_e( 'بازاریاب', 'koushaplus' ); ?></th><th><?php esc_html_e( 'رویداد', 'koushaplus' ); ?></th><th><?php esc_html_e( 'موضوع', 'koushaplus' ); ?></th><th><?php esc_html_e( 'نتیجه', 'koushaplus' ); ?></th><th><?php esc_html_e( 'مبلغ', 'koushaplus' ); ?></th><th><?php esc_html_e( 'منبع', 'koushaplus' ); ?></th></tr></thead>
			<tbody>
			<?php if ( ! $rows ) : ?><tr><td colspan="7"><?php esc_html_e( 'رویدادی نیست.', 'koushaplus' ); ?></td></tr><?php endif; ?>
			<?php foreach ( $rows as $r ) : ?>
				<tr>
					<td><?php echo esc_html( KP_Jalali::from_ymd( substr( $r->created_at, 0, 10 ) ) . ' ' . substr( $r->created_at, 11, 5 ) ); ?></td>
					<td><?php echo esc_html( KP_Marketer::name_of( $r->user_id ) ); ?></td>
					<td><?php echo esc_html( self::label( $r->event ) ); ?></td>
					<td><?php echo wp_kses_post( self::subject_html( $r ) ); ?></td>
					<td><?php echo esc_html( self::outcome_label( $r->outcome ) ); ?></td>
					<td><?php echo (float) $r->amount ? wp_kses_post( wc_price( $r->amount ) ) : '—'; ?></td>
					<td><?php echo esc_html( isset( $srcs[ $r->source ] ) ? $srcs[ $r->source ] : $r->source ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/** Linked order / customer for an event row (escaped HTML). */
	public static function subject_html( $r ) {
		if ( 'order' === $r->subject_type ) {
			$o = wc_get_order( $r->subject_id );
			return $o ? '<a href="' . esc_url( $o->get_edit_order_url() ) . '">#' . esc_html( $o->get_order_number() ) . '</a> — ' . esc_html( KP_Marketer::customer_label( $o->get_customer_id() ) ) : '#' . (int) $r->subject_id;
		}
		if ( 'user' === $r->subject_type ) {
			return '<a href="' . esc_url( get_edit_user_link( $r->subject_id ) ) . '">' . esc_html( KP_Marketer::customer_label( $r->subject_id ) ) . '</a>';
		}
		if ( 'level' === $r->subject_type ) {
			$m = json_decode( (string) $r->meta, true );
			$m = is_array( $m ) ? $m : array();
			return esc_html( KP_Spm_Levels::name( KP_Spm_Levels::index_of( isset( $m['from'] ) ? $m['from'] : '' ) ) . ' ← ' . KP_Spm_Levels::name( KP_Spm_Levels::index_of( isset( $m['to'] ) ? $m['to'] : '' ) ) );
		}
		if ( 'mission' === $r->subject_type ) {
			$m = class_exists( 'KP_Spm_Missions' ) ? KP_Spm_Missions::get( $r->subject_id ) : null;
			return $m ? '<a href="' . esc_url( KP_Spm::url( array( 'tab' => 'missions', 'view' => (int) $m->id ) ) ) . '">' . esc_html( $m->title ) . '</a>' : '#' . (int) $r->subject_id;
		}
		if ( 'invoice' === $r->subject_type ) {
			$i = class_exists( 'KP_Spm_Invoices' ) ? KP_Spm_Invoices::get( $r->subject_id ) : null;
			return $i ? '<a href="' . esc_url( KP_Spm_Invoices::url( array( 'view' => (int) $i->id ) ) ) . '">' . esc_html( sprintf( /* translators: %s: number */ __( 'فاکتور %s', 'koushaplus' ), $i->invoice_no ) ) . '</a>' . ( '' !== $i->customer_name ? ' — ' . esc_html( $i->customer_name ) : '' ) : '#' . (int) $r->subject_id;
		}
		if ( 'lead' === $r->subject_type ) {
			$l = class_exists( 'KP_Spm_Crm' ) ? KP_Spm_Crm::get( $r->subject_id ) : null;
			return $l ? '<a href="' . esc_url( KP_Spm::url( array( 'tab' => 'crm', 'lead' => (int) $l->id ) ) ) . '">' . esc_html( KP_Spm_Crm::label( $l ) ) . '</a>' : '#' . (int) $r->subject_id;
		}
		return '—';
	}

	public static function outcome_label( $o ) {
		$map = array(
			'first'     => __( 'اولین خرید', 'koushaplus' ),
			'repeat'    => __( 'خرید مجدد', 'koushaplus' ),
			'cancelled' => __( 'لغو', 'koushaplus' ),
			'edited'    => __( 'اصلاح فاکتور', 'koushaplus' ),
			'failed'    => __( 'ناموفق', 'koushaplus' ),
			'refunded'  => __( 'بازپرداخت', 'koushaplus' ),
			'link'      => __( 'پیوند معرفی', 'koushaplus' ),
			'login'     => __( 'برگهٔ ورود', 'koushaplus' ),
			'dashboard' => __( 'پیشخوان', 'koushaplus' ),
			'admin'     => __( 'مدیر', 'koushaplus' ),
			'bonus'     => __( 'پاداش عملکرد', 'koushaplus' ),
			'mission'   => __( 'پاداش مأموریت', 'koushaplus' ),
			'up'        => __( 'ارتقا', 'koushaplus' ),
			'down'      => __( 'تنزل', 'koushaplus' ),
		);
		if ( class_exists( 'KP_Spm_Crm' ) ) {
			$map += KP_Spm_Crm::statuses() + KP_Spm_Crm::note_kinds();
		}
		return isset( $map[ $o ] ) ? $map[ $o ] : ( '' === (string) $o ? '—' : $o );
	}
}
