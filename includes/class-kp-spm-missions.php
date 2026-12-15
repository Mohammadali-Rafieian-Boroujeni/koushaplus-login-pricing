<?php
defined( 'ABSPATH' ) || exit;

/**
 * مأموریت‌ها و چالش‌ها (kp_missions, kp_mission_progress).
 *
 *  - A mission: one metric (new customers, first sales, sales count / amount, follow-ups, leads,
 *    active days, points), a target, a Jalali date window, an audience (everyone, some levels or
 *    named marketers) and a reward (points and / or cash).
 *  - Progress is read from kp_stats_daily over the window — the same numbers as the dashboards, so
 *    a refund or a stats rebuild moves it the same way. Re-evaluated after each event / points row
 *    of that marketer and nightly for everyone.
 *  - Completion is one atomic UPDATE … WHERE status = 'active'; only the request that wins it grants
 *    the reward: points (kp_points, ref mission:{id}:{uid}), cash (KP_Marketer::add_reward, kind
 *    mission, same ref) and a mission_done event. Cash is created «pending»: someone with the
 *    finance capability (kp_spm_payouts) approves it (→ payable through the normal payout flow) or
 *    rejects it with a reason (→ void). Both are logged in kp_commission_log and audited. Unique
 *    refs make a repeat grant impossible. A completed mission stays completed.
 *  - Lifecycle: draft (editable) → active → ended (after its last day, or ended early) /
 *    cancelled (with a reason). Target and reward are frozen once active, so nobody moves the goal
 *    posts. Nothing is deleted. Manager actions need kp_spm_manage + nonce and are audited.
 * Pure helpers are unit-tested.
 */
class KP_Spm_Missions {

	const MAX_DAYS   = 366;
	const MAX_POINTS = 10000;

	private static $running = null;

	/* ---------- vocabulary ---------- */

	/** metric => array( label, unit: n | money ) */
	public static function metrics() {
		return array(
			'new_customers' => array( __( 'مشتری جدید', 'koushaplus' ), 'n' ),
			'first_orders'  => array( __( 'اولین خرید مشتری', 'koushaplus' ), 'n' ),
			'sales_count'   => array( __( 'تعداد فروش موفق', 'koushaplus' ), 'n' ),
			'sales'         => array( __( 'مبلغ فروش موفق', 'koushaplus' ), 'money' ),
			'leads'         => array( __( 'ثبت سرنخ', 'koushaplus' ), 'n' ),
			'followups'     => array( __( 'پیگیری مشتری', 'koushaplus' ), 'n' ),
			'active_days'   => array( __( 'روز فعال', 'koushaplus' ), 'n' ),
			'points'        => array( __( 'امتیاز خالص', 'koushaplus' ), 'n' ),
		);
	}

	public static function metric_label( $m ) {
		$a = self::metrics();
		return isset( $a[ $m ] ) ? $a[ $m ][0] : $m;
	}

	public static function states() {
		return array(
			'draft'     => __( 'پیش‌نویس', 'koushaplus' ),
			'scheduled' => __( 'زمان‌بندی‌شده', 'koushaplus' ),
			'running'   => __( 'در جریان', 'koushaplus' ),
			'ended'     => __( 'پایان‌یافته', 'koushaplus' ),
			'cancelled' => __( 'لغوشده', 'koushaplus' ),
		);
	}

	public static function progress_labels() {
		return array(
			'active'    => __( 'در جریان', 'koushaplus' ),
			'completed' => __( 'انجام شد', 'koushaplus' ),
			'expired'   => __( 'به هدف نرسید', 'koushaplus' ),
			'cancelled' => __( 'لغو شد', 'koushaplus' ),
		);
	}

	public static function max_reward() {
		return (float) apply_filters( 'kp_spm_mission_max_reward', 100000000 );
	}

	/* ---------- pure helpers (unit-tested) ---------- */

	/** Progress value of $metric from stats totals (fields + active_days). */
	public static function progress_of( array $t, $metric ) {
		$g = function ( $k ) use ( $t ) {
			return isset( $t[ $k ] ) ? (float) $t[ $k ] : 0.0;
		};
		if ( 'sales_count' === $metric ) {
			return $g( 'first_orders' ) + $g( 'repeat_orders' );
		}
		return isset( self::metrics()[ $metric ] ) ? $g( $metric ) : 0.0;
	}

	/** 0..100 (capped), one decimal. */
	public static function pct( $progress, $target ) {
		return (float) $target > 0 ? min( 100.0, max( 0.0, round( (float) $progress / (float) $target * 100, 1 ) ) ) : 0.0;
	}

	/** Display state from stored status and dates (Y-m-d H:i:s). */
	public static function state( $status, $starts_at, $ends_at, $now ) {
		if ( in_array( $status, array( 'draft', 'cancelled', 'ended' ), true ) ) {
			return $status;
		}
		if ( $now < $starts_at ) {
			return 'scheduled';
		}
		return $now > $ends_at ? 'ended' : 'running';
	}

	/** Allowed manager status moves. */
	public static function can_move( $from, $to ) {
		$ok = array(
			'draft'  => array( 'active', 'cancelled' ),
			'active' => array( 'ended', 'cancelled' ),
		);
		return isset( $ok[ $from ] ) && in_array( $to, $ok[ $from ], true );
	}

	/** Is a marketer (uid, level key) in the audience (decoded JSON)? */
	public static function in_audience( array $aud, $uid, $level ) {
		$type = isset( $aud['type'] ) ? $aud['type'] : 'all';
		if ( 'levels' === $type ) {
			return in_array( (string) $level, array_map( 'strval', isset( $aud['levels'] ) ? (array) $aud['levels'] : array() ), true );
		}
		if ( 'users' === $type ) {
			return in_array( (int) $uid, array_map( 'intval', isset( $aud['users'] ) ? (array) $aud['users'] : array() ), true );
		}
		return true;
	}

	/**
	 * Form → row values. $in: title, description, metric, target, jf, jt (Jalali), aud_type,
	 * aud_levels[], aud_users[], reward_points, reward_amount. Returns array( $data, $errors ).
	 */
	public static function sanitize( array $in, array $level_keys, array $marketer_ids ) {
		$e     = array();
		$title = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( isset( $in['title'] ) ? (string) $in['title'] : '' ) ) );
		if ( mb_strlen( $title ) < 3 ) {
			$e[] = __( 'عنوان دست‌کم ۳ نویسه باشد.', 'koushaplus' );
		}
		$metric = isset( $in['metric'] ) ? (string) $in['metric'] : '';
		if ( ! isset( self::metrics()[ $metric ] ) ) {
			$e[]    = __( 'شاخص مأموریت را انتخاب کنید.', 'koushaplus' );
			$metric = 'new_customers';
		}
		$target = (float) KP_Auth::normalize_digits( isset( $in['target'] ) ? str_replace( array( ',', '٬' ), '', (string) $in['target'] ) : 0 );
		$target = 'money' === self::metrics()[ $metric ][1] ? round( $target, 2 ) : floor( $target );
		if ( $target <= 0 || $target > 1e12 ) {
			$e[] = __( 'هدف باید عددی مثبت باشد.', 'koushaplus' );
		}
		$from = KP_Jalali::parse( isset( $in['jf'] ) ? (string) $in['jf'] : '' );
		$to   = KP_Jalali::parse( isset( $in['jt'] ) ? (string) $in['jt'] : '' );
		if ( '' === $from || '' === $to ) {
			$e[] = __( 'تاریخ شروع و پایان را به شمسی بنویسید (نمونه: 1405/09/20).', 'koushaplus' );
		} elseif ( $from > $to ) {
			$e[] = __( 'تاریخ پایان پیش از شروع است.', 'koushaplus' );
		} elseif ( ( strtotime( $to ) - strtotime( $from ) ) / DAY_IN_SECONDS + 1 > self::MAX_DAYS ) {
			$e[] = __( 'بازهٔ مأموریت حداکثر یک سال است.', 'koushaplus' );
		}
		$type = isset( $in['aud_type'] ) && in_array( $in['aud_type'], array( 'all', 'levels', 'users' ), true ) ? $in['aud_type'] : 'all';
		$aud  = array( 'type' => $type );
		if ( 'levels' === $type ) {
			$aud['levels'] = array_values( array_intersect( $level_keys, array_map( 'strval', isset( $in['aud_levels'] ) ? (array) $in['aud_levels'] : array() ) ) );
			if ( ! $aud['levels'] ) {
				$e[] = __( 'دست‌کم یک سطح را انتخاب کنید.', 'koushaplus' );
			}
		} elseif ( 'users' === $type ) {
			$aud['users'] = array_values( array_intersect( array_map( 'intval', $marketer_ids ), array_map( 'intval', isset( $in['aud_users'] ) ? (array) $in['aud_users'] : array() ) ) );
			if ( ! $aud['users'] ) {
				$e[] = __( 'دست‌کم یک بازاریاب را انتخاب کنید.', 'koushaplus' );
			}
		}
		$rp = (int) KP_Auth::normalize_digits( isset( $in['reward_points'] ) ? (string) $in['reward_points'] : '0' );
		$ra = round( (float) KP_Auth::normalize_digits( isset( $in['reward_amount'] ) ? str_replace( array( ',', '٬' ), '', (string) $in['reward_amount'] ) : '0' ), 2 );
		if ( $rp < 0 || $rp > self::MAX_POINTS ) {
			$e[] = __( 'امتیاز پاداش بین ۰ و ۱۰٬۰۰۰ باشد.', 'koushaplus' );
		}
		if ( $ra < 0 || $ra > self::max_reward() ) {
			$e[] = __( 'مبلغ پاداش خارج از محدودهٔ مجاز است.', 'koushaplus' );
		}
		$data = array(
			'title'         => mb_substr( $title, 0, 190 ),
			'description'   => mb_substr( trim( wp_strip_all_tags( isset( $in['description'] ) ? (string) $in['description'] : '' ) ), 0, 2000 ),
			'metric'        => $metric,
			'target'        => $target,
			'params'        => '{}',
			'audience'      => (string) wp_json_encode( $aud ),
			'reward_points' => max( 0, min( self::MAX_POINTS, $rp ) ),
			'reward_amount' => max( 0.0, $ra ),
			'starts_at'     => $from ? $from . ' 00:00:00' : '',
			'ends_at'       => $to ? $to . ' 23:59:59' : '',
		);
		return array( $data, $e );
	}

	/** Level key of a marketer («rookie» … «diamond»), as stored in mission audiences. */
	public static function level_key( $uid ) {
		$k = KP_Spm_Levels::keys();
		return $k[ KP_Spm_Levels::current( $uid ) ];
	}

	public static function reward_ref( $mission_id, $uid ) {
		return 'mission:' . (int) $mission_id . ':' . (int) $uid;
	}

	/* ---------- storage ---------- */

	public static function table() {
		return KP_Spm_Schema::table( 'kp_missions' );
	}

	public static function progress_table() {
		return KP_Spm_Schema::table( 'kp_mission_progress' );
	}

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) ); // phpcs:ignore
	}

	public static function audience( $m ) {
		$a = json_decode( (string) $m->audience, true );
		return is_array( $a ) ? $a : array( 'type' => 'all' );
	}

	public static function all( $limit = 200 ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' ORDER BY id DESC LIMIT %d', $limit ) ); // phpcs:ignore
	}

	/** Active missions whose window includes now (cached per request). */
	public static function running() {
		global $wpdb;
		if ( null === self::$running ) {
			$now           = current_time( 'mysql' );
			self::$running = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE status = 'active' AND starts_at <= %s AND ends_at >= %s ORDER BY ends_at", $now, $now ) ); // phpcs:ignore
		}
		return self::$running;
	}

	public static function flush() {
		self::$running = null;
	}

	public static function progress_row( $mid, $uid ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::progress_table() . ' WHERE mission_id = %d AND user_id = %d', $mid, $uid ) ); // phpcs:ignore
	}

	public static function progress_rows( $mid ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::progress_table() . ' WHERE mission_id = %d ORDER BY status = %s DESC, progress DESC', $mid, 'completed' ) ); // phpcs:ignore
	}

	/** Participants / completed per mission: array( id => array( n, done ) ). */
	public static function counts() {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( "SELECT mission_id, COUNT(*) n, SUM(status = 'completed') d FROM " . self::progress_table() . ' GROUP BY mission_id' ) as $r ) { // phpcs:ignore
			$out[ (int) $r->mission_id ] = array( (int) $r->n, (int) $r->d );
		}
		return $out;
	}

	/** Missions a marketer takes part in (running ones from the audience + their progress rows). */
	public static function for_marketer( $uid, $limit = 10 ) {
		global $wpdb;
		$lvl = self::level_key( $uid );
		$run = array();
		foreach ( self::running() as $m ) {
			if ( self::in_audience( self::audience( $m ), $uid, $lvl ) ) {
				$run[] = $m;
			}
		}
		$past = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT m.*, p.progress p_progress, p.status p_status, p.completed_at FROM ' . self::progress_table() . ' p JOIN ' . self::table() . " m ON m.id = p.mission_id WHERE p.user_id = %d AND (m.status <> 'active' OR m.ends_at < %s) ORDER BY p.updated_at DESC LIMIT %d", $uid, current_time( 'mysql' ), $limit ) ); // phpcs:ignore
		return array( $run, $past );
	}

	/** Live progress for one marketer (read-only). */
	public static function measure( $m, $uid ) {
		$to = min( substr( $m->ends_at, 0, 10 ), current_time( 'Y-m-d' ) );
		return self::progress_of( KP_Spm_Stats::totals( $uid, substr( $m->starts_at, 0, 10 ), $to ), $m->metric );
	}

	/* ---------- evaluation ---------- */

	/**
	 * Store progress of $uid in $m and complete it when the target is reached. Completed / closed
	 * rows are never moved. Returns true when this call completed the mission.
	 */
	public static function evaluate( $m, $uid ) {
		global $wpdb;
		$val = self::measure( $m, $uid );
		$now = current_time( 'mysql' );
		$wpdb->query( $wpdb->prepare( // phpcs:ignore
			'INSERT INTO ' . self::progress_table() . " (mission_id, user_id, progress, target, status, updated_at) VALUES (%d, %d, %f, %f, 'active', %s) ON DUPLICATE KEY UPDATE progress = IF(status = 'active', VALUES(progress), progress), updated_at = IF(status = 'active', VALUES(updated_at), updated_at)",
			$m->id,
			$uid,
			$val,
			$m->target,
			$now
		) );
		if ( $val < (float) $m->target ) {
			return false;
		}
		$won = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::progress_table() . " SET status = 'completed', completed_at = %s, reward_ref = %s WHERE mission_id = %d AND user_id = %d AND status = 'active'", $now, self::reward_ref( $m->id, $uid ), $m->id, $uid ) ); // phpcs:ignore
		if ( 1 !== (int) $won ) {
			return false; // already completed / closed, or another request won
		}
		self::grant( $m, $uid );
		return true;
	}

	/** Reward for a completed mission (each part idempotent on its unique ref). */
	private static function grant( $m, $uid ) {
		$ref = self::reward_ref( $m->id, $uid );
		if ( (int) $m->reward_points > 0 ) {
			KP_Spm_Points::add( $uid, (int) $m->reward_points, 'mission', $ref, array( 'reason' => $m->title ) );
		}
		if ( (float) $m->reward_amount > 0 ) {
			$r = KP_Marketer::add_reward( $uid, (float) $m->reward_amount, 'mission', $ref, $m->title, 'pending' ); // waits for finance approval
			if ( is_wp_error( $r ) && function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error( 'mission reward ' . $ref . ': ' . $r->get_error_message(), array( 'source' => 'koushaplus' ) );
			}
		}
		KP_Spm_Events::record( $uid, 'mission_done', array(
			'subject_type' => 'mission',
			'subject_id'   => $m->id,
			'source'       => 'system',
			'amount'       => (float) $m->reward_amount,
			'meta'         => array( 'points' => (int) $m->reward_points ),
			'dedupe'       => KP_Spm_Events::key( 'mission_done', $m->id, $uid ),
		) );
		do_action( 'kp_spm_mission_completed', (int) $m->id, (int) $uid );
	}

	/** Re-evaluate one marketer's running missions (after an event / points row). */
	public static function for_user( $uid ) {
		$uid = (int) $uid;
		if ( ! $uid || ! KP_Marketer::is_marketer( $uid ) ) {
			return;
		}
		$lvl = self::level_key( $uid );
		foreach ( self::running() as $m ) {
			if ( self::in_audience( self::audience( $m ), $uid, $lvl ) ) {
				self::evaluate( $m, $uid );
			}
		}
	}

	public static function on_event( $event_id, $uid, $event ) {
		if ( 'mission_done' !== $event && 'level_change' !== $event ) {
			self::for_user( $uid );
		}
	}

	public static function on_points( $id, $uid ) {
		self::for_user( $uid );
	}

	/** Nightly: everyone in running missions; close missions past their last day. */
	public static function daily() {
		global $wpdb;
		self::flush();
		$mkts = KP_Marketer::marketers( true );
		foreach ( self::running() as $m ) {
			$aud = self::audience( $m );
			foreach ( $mkts as $u ) {
				if ( self::in_audience( $aud, $u->ID, self::level_key( $u->ID ) ) ) {
					self::evaluate( $m, (int) $u->ID );
				}
			}
		}
		$now = current_time( 'mysql' );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE status = 'active' AND ends_at < %s", $now ) ) as $m ) { // phpcs:ignore
			self::close( $m, 'ended' );
		}
		self::flush();
	}

	/** End (after a final evaluation of existing participants) or cancel. */
	private static function close( $m, $to ) {
		global $wpdb;
		if ( 'ended' === $to ) {
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT user_id FROM ' . self::progress_table() . " WHERE mission_id = %d AND status = 'active'", $m->id ) ) as $uid ) { // phpcs:ignore
				self::evaluate( $m, (int) $uid );
			}
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::progress_table() . " SET status = %s, updated_at = %s WHERE mission_id = %d AND status = 'active'", 'ended' === $to ? 'expired' : 'cancelled', current_time( 'mysql' ), $m->id ) ); // phpcs:ignore
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET status = %s, updated_at = %s WHERE id = %d AND status = 'active'", $to, current_time( 'mysql' ), $m->id ) ); // phpcs:ignore
		self::flush();
	}

	/* ---------- manager actions ---------- */

	public static function init() {
		add_action( 'admin_post_kp_spm_mission_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_kp_spm_mission_status', array( __CLASS__, 'handle_status' ) );
		add_action( 'admin_post_kp_spm_mission_reward', array( __CLASS__, 'handle_reward' ) );
		if ( ! KP_Spm::on( 'missions' ) ) {
			return;
		}
		add_action( 'kp_spm_event', array( __CLASS__, 'on_event' ), 30, 3 );
		add_action( 'kp_spm_points_added', array( __CLASS__, 'on_points' ), 30, 2 );
		add_action( 'kp_spm_daily_run', array( __CLASS__, 'daily' ), 30 );
	}

	private static function back( array $args ) {
		wp_safe_redirect( KP_Spm::url( array( 'tab' => 'missions' ) + $args ) );
		exit;
	}

	public static function handle_save() {
		global $wpdb;
		if ( ! current_user_can( KP_Spm::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'دسترسی ندارید.', 'koushaplus' ) );
		}
		check_admin_referer( 'kp_spm_mission_save' );
		$id  = isset( $_POST['mission'] ) ? absint( $_POST['mission'] ) : 0;
		$old = $id ? self::get( $id ) : null;
		if ( $id && ( ! $old || 'draft' !== $old->status ) ) {
			set_transient( 'kp_spm_msg_' . get_current_user_id(), __( 'فقط پیش‌نویس قابل ویرایش است.', 'koushaplus' ), 60 );
			self::back( array( 'kp_err' => 'mission' ) );
		}
		$in = array();
		foreach ( array( 'title', 'metric', 'target', 'jf', 'jt', 'aud_type', 'reward_points', 'reward_amount' ) as $k ) {
			$in[ $k ] = isset( $_POST[ $k ] ) && is_scalar( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : '';
		}
		$in['description'] = isset( $_POST['description'] ) && is_scalar( $_POST['description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['description'] ) ) : '';
		$in['aud_levels']  = isset( $_POST['aud_levels'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['aud_levels'] ) ) : array();
		$in['aud_users']   = isset( $_POST['aud_users'] ) ? array_map( 'absint', (array) $_POST['aud_users'] ) : array();
		$ids               = array_map( function ( $u ) { return (int) $u->ID; }, KP_Marketer::marketers() );
		list( $data, $err ) = self::sanitize( $in, KP_Spm_Levels::keys(), $ids );
		if ( $err ) {
			set_transient( 'kp_spm_msg_' . get_current_user_id(), implode( ' ', $err ), 60 );
			self::back( array( 'kp_err' => 'mission', 'edit' => $id ? $id : 'new' ) );
		}
		$now                = current_time( 'mysql' );
		$data['updated_at'] = $now;
		if ( $old ) {
			$wpdb->update( self::table(), $data, array( 'id' => $id, 'status' => 'draft' ) ); // phpcs:ignore
		} else {
			$data += array( 'status' => 'draft', 'created_by' => get_current_user_id(), 'created_at' => $now );
			$wpdb->insert( self::table(), $data ); // phpcs:ignore
			$id = (int) $wpdb->insert_id;
		}
		KP_Spm_Audit::log( 'spm_mission_save', 'mission', $id, $old ? (array) $old : null, $data );
		set_transient( 'kp_spm_msg_' . get_current_user_id(), __( 'پیش‌نویس ذخیره شد. برای شروع، آن را «فعال» کنید.', 'koushaplus' ), 60 );
		self::back( array( 'view' => $id ) );
	}

	public static function handle_status() {
		global $wpdb;
		if ( ! current_user_can( KP_Spm::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'دسترسی ندارید.', 'koushaplus' ) );
		}
		$id = isset( $_POST['mission'] ) ? absint( $_POST['mission'] ) : 0;
		check_admin_referer( 'kp_spm_mission_status_' . $id );
		$m  = self::get( $id );
		$to = isset( $_POST['to'] ) ? sanitize_key( wp_unslash( $_POST['to'] ) ) : '';
		$why = isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : '';
		if ( ! $m || ! self::can_move( $m->status, $to ) || ( 'cancelled' === $to && mb_strlen( $why ) < 5 ) ) {
			set_transient( 'kp_spm_msg_' . get_current_user_id(), __( 'این تغییر مجاز نیست (برای لغو، دلیل دست‌کم ۵ نویسه لازم است).', 'koushaplus' ), 60 );
			self::back( array( 'kp_err' => 'mission', 'view' => $id ) );
		}
		if ( 'active' === $to ) {
			if ( $m->ends_at < current_time( 'mysql' ) ) {
				set_transient( 'kp_spm_msg_' . get_current_user_id(), __( 'تاریخ پایان این مأموریت گذشته است؛ پیش‌نویس را ویرایش کنید.', 'koushaplus' ), 60 );
				self::back( array( 'kp_err' => 'mission', 'view' => $id ) );
			}
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET status = 'active', updated_at = %s WHERE id = %d AND status = 'draft'", current_time( 'mysql' ), $id ) ); // phpcs:ignore
			self::flush();
			if ( KP_Spm::on( 'missions' ) && $m->starts_at <= current_time( 'mysql' ) ) {
				self::daily(); // count what was already done since the start day
			}
		} elseif ( 'cancelled' === $to && 'draft' === $m->status ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET status = 'cancelled', updated_at = %s WHERE id = %d AND status = 'draft'", current_time( 'mysql' ), $id ) ); // phpcs:ignore
		} else {
			self::close( $m, $to );
		}
		KP_Spm_Audit::log( 'spm_mission_status', 'mission', $id, array( 'status' => $m->status ), array( 'status' => $to ), $why );
		set_transient( 'kp_spm_msg_' . get_current_user_id(), __( 'وضعیت مأموریت به‌روز شد.', 'koushaplus' ), 60 );
		self::back( array( 'view' => $id ) );
	}

	/* ---------- cash reward approval ---------- */

	/** Cash mission rewards waiting for approval (oldest first). */
	public static function pending_rewards( $limit = 100 ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . KP_Marketer::table() . " WHERE kind = 'mission' AND status = 'pending' ORDER BY id ASC LIMIT %d", $limit ) ); // phpcs:ignore
	}

	/** Ledger status of each marketer's cash reward in a mission: uid => status. */
	public static function reward_statuses( $mid ) {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT marketer_id, status FROM ' . KP_Marketer::table() . " WHERE kind = 'mission' AND source_ref LIKE %s", $wpdb->esc_like( 'mission:' . (int) $mid . ':' ) . '%' ) ) as $r ) { // phpcs:ignore
			$out[ (int) $r->marketer_id ] = $r->status;
		}
		return $out;
	}

	/**
	 * Approve (→ approved, payable) or reject (→ void) one pending mission reward. Only a pending
	 * row of kind mission moves, in one conditional UPDATE, so a double submit does nothing.
	 */
	public static function decide_reward( $row_id, $approve, $why = '' ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . KP_Marketer::table() . " WHERE id = %d AND kind = 'mission'", $row_id ) ); // phpcs:ignore
		if ( ! $row ) {
			return false;
		}
		$to = $approve ? 'approved' : 'void';
		$n  = $wpdb->query( $wpdb->prepare( 'UPDATE ' . KP_Marketer::table() . " SET status = %s, updated_at = %s WHERE id = %d AND kind = 'mission' AND status = 'pending'", $to, current_time( 'mysql' ), $row_id ) ); // phpcs:ignore
		if ( 1 !== (int) $n ) {
			return false;
		}
		KP_Marketer::log_change( $row_id, 0, 'pending', $to, $row->amount, $row->amount, ( $approve ? __( 'تأیید پاداش مأموریت', 'koushaplus' ) : __( 'رد پاداش مأموریت', 'koushaplus' ) ) . ( '' !== $why ? ' — ' . $why : '' ) );
		KP_Spm_Audit::log( 'spm_mission_reward', 'commission', $row_id, array( 'status' => 'pending' ), array( 'status' => $to, 'amount' => (float) $row->amount, 'marketer' => (int) $row->marketer_id ), $why );
		do_action( 'kp_spm_mission_reward_decided', (int) $row_id, $to );
		return true;
	}

	public static function handle_reward() {
		if ( ! KP_Spm_Audit::can_pay() ) {
			wp_die( esc_html__( 'دسترسی ندارید.', 'koushaplus' ) );
		}
		$id = isset( $_POST['row'] ) ? absint( $_POST['row'] ) : 0;
		check_admin_referer( 'kp_spm_mission_reward_' . $id );
		$approve = isset( $_POST['decision'] ) && 'approve' === sanitize_key( wp_unslash( $_POST['decision'] ) );
		$why     = isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : '';
		if ( ! $approve && mb_strlen( $why ) < 5 ) {
			set_transient( 'kp_spm_msg_' . get_current_user_id(), __( 'برای رد پاداش، دلیل دست‌کم ۵ نویسه لازم است.', 'koushaplus' ), 60 );
			self::back( array( 'kp_err' => 'reward' ) );
		}
		$ok = self::decide_reward( $id, $approve, $why );
		set_transient( 'kp_spm_msg_' . get_current_user_id(), $ok ? ( $approve ? __( 'پاداش تأیید شد و قابل پرداخت است.', 'koushaplus' ) : __( 'پاداش رد شد.', 'koushaplus' ) ) : __( 'این پاداش پیش‌تر بررسی شده است.', 'koushaplus' ), 60 );
		self::back( $ok ? array() : array( 'kp_err' => 'reward' ) );
	}

	private static function render_pending_rewards() {
		$rows = self::pending_rewards();
		if ( ! $rows ) {
			return;
		}
		$pay = KP_Spm_Audit::can_pay();
		?>
		<div class="kp-hub-panel kp-spm-pending">
			<h2><?php esc_html_e( 'پاداش‌های نقدی در انتظار تأیید', 'koushaplus' ); ?> <small>(<?php echo esc_html( self::num( count( $rows ) ) ); ?>)</small></h2>
			<?php if ( ! $pay ) : ?><p class="description"><?php esc_html_e( 'تأیید یا رد پاداش نقدی با دسترسی مالی (kp_spm_payouts) است.', 'koushaplus' ); ?></p><?php endif; ?>
			<table class="widefat striped kp-spm-table">
				<thead><tr><th><?php esc_html_e( 'بازاریاب', 'koushaplus' ); ?></th><th><?php esc_html_e( 'مأموریت', 'koushaplus' ); ?></th><th><?php esc_html_e( 'مبلغ', 'koushaplus' ); ?></th><th><?php esc_html_e( 'ثبت', 'koushaplus' ); ?></th><?php if ( $pay ) : ?><th></th><?php endif; ?></tr></thead>
				<tbody>
				<?php foreach ( $rows as $r ) : $mid = (int) explode( ':', $r->source_ref . '::' )[1]; ?>
					<tr>
						<td><a href="<?php echo esc_url( KP_Spm::url( array( 'tab' => 'profile', 'user' => (int) $r->marketer_id ) ) ); ?>"><?php echo esc_html( KP_Marketer::name_of( $r->marketer_id ) ); ?></a></td>
						<td><a href="<?php echo esc_url( KP_Spm::url( array( 'tab' => 'missions', 'view' => $mid ) ) ); ?>"><?php echo esc_html( $r->note ); ?></a></td>
						<td><b><?php echo wp_kses_post( wc_price( $r->amount ) ); ?></b></td>
						<td><?php echo esc_html( self::jdate( $r->created_at ) ); ?></td>
						<?php if ( $pay ) : ?>
							<td>
								<?php foreach ( array( 'approve', 'reject' ) as $d ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-flex;gap:4px;margin-inline-end:6px">
										<input type="hidden" name="action" value="kp_spm_mission_reward"><input type="hidden" name="row" value="<?php echo (int) $r->id; ?>"><input type="hidden" name="decision" value="<?php echo esc_attr( $d ); ?>">
										<?php wp_nonce_field( 'kp_spm_mission_reward_' . (int) $r->id ); ?>
										<?php if ( 'reject' === $d ) : ?><input name="reason" required minlength="5" size="18" placeholder="<?php esc_attr_e( 'دلیل رد', 'koushaplus' ); ?>"><?php endif; ?>
										<button class="button<?php echo 'approve' === $d ? ' button-primary' : ''; ?>"><?php echo 'approve' === $d ? esc_html__( 'تأیید', 'koushaplus' ) : esc_html__( 'رد', 'koushaplus' ); ?></button>
									</form>
								<?php endforeach; ?>
							</td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/* ---------- screens ---------- */

	private static function num( $n ) {
		return KP_Jalali::fa( number_format( (float) $n, 0, '.', '٬' ) );
	}

	public static function value_html( $metric, $v ) {
		return isset( self::metrics()[ $metric ] ) && 'money' === self::metrics()[ $metric ][1] ? wp_kses_post( wc_price( $v ) ) : esc_html( self::num( $v ) );
	}

	private static function jdate( $dt ) {
		return $dt ? KP_Jalali::from_ymd( substr( (string) $dt, 0, 10 ) ) : '';
	}

	private static function jinput( $dt ) {
		if ( ! $dt ) {
			return '';
		}
		list( $y, $mo, $d ) = array_map( 'intval', explode( '-', substr( (string) $dt, 0, 10 ) ) );
		list( $jy, $jm, $jd ) = KP_Jalali::gregorian_to_jalali( $y, $mo, $d );
		return sprintf( '%04d/%02d/%02d', $jy, $jm, $jd );
	}

	public static function reward_html( $m ) {
		$p = array();
		if ( (int) $m->reward_points > 0 ) {
			$p[] = esc_html( sprintf( /* translators: %s: points */ __( '%s امتیاز', 'koushaplus' ), self::num( $m->reward_points ) ) );
		}
		if ( (float) $m->reward_amount > 0 ) {
			$p[] = wp_kses_post( wc_price( $m->reward_amount ) );
		}
		return $p ? implode( ' + ', $p ) : esc_html__( 'بدون پاداش', 'koushaplus' );
	}

	private static function audience_text( $m ) {
		$a = self::audience( $m );
		if ( 'levels' === $a['type'] ) {
			$lv = KP_Spm_Levels::all();
			return __( 'سطح‌ها: ', 'koushaplus' ) . implode( '، ', array_map( function ( $k ) use ( $lv ) { return KP_Spm_Levels::name( KP_Spm_Levels::index_of( $k ), $lv ); }, (array) $a['levels'] ) );
		}
		if ( 'users' === $a['type'] ) {
			return implode( '، ', array_map( array( 'KP_Marketer', 'name_of' ), (array) $a['users'] ) );
		}
		return __( 'همهٔ بازاریابان فعال', 'koushaplus' );
	}

	private static function bar( $pct ) {
		return '<span class="kp-spm-bar"><i style="width:' . (int) round( $pct ) . '%"></i></span>';
	}

	/** Manager tab «مأموریت‌ها». */
	public static function render_admin() {
		$uid = get_current_user_id();
		$msg = get_transient( 'kp_spm_msg_' . $uid );
		if ( false !== $msg ) {
			delete_transient( 'kp_spm_msg_' . $uid );
			echo '<div class="notice ' . ( isset( $_GET['kp_err'] ) ? 'notice-error' : 'notice-success' ) . ' is-dismissible"><p>' . esc_html( $msg ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification
		}
		if ( ! KP_Spm::on( 'missions' ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'بخش مأموریت‌ها در «تنظیمات و سلامت» خاموش است: پیشرفت ثبت نمی‌شود و پاداشی داده نمی‌شود.', 'koushaplus' ) . '</p></div>';
		}
		$can  = current_user_can( KP_Spm::CAP_MANAGE );
		$view = isset( $_GET['view'] ) ? self::get( absint( $_GET['view'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification
		$edit = isset( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( $can && '' !== $edit ) {
			$m = 'new' === $edit ? null : self::get( absint( $edit ) );
			if ( 'new' === $edit || ( $m && 'draft' === $m->status ) ) {
				self::render_form( $m );
				return;
			}
		}
		if ( $view ) {
			self::render_view( $view, $can );
			return;
		}
		$now  = current_time( 'mysql' );
		$cnt  = self::counts();
		$rows = self::all();
		self::render_pending_rewards();
		?>
		<div class="kp-hub-panel">
			<h2><?php esc_html_e( 'مأموریت‌ها و چالش‌ها', 'koushaplus' ); ?>
				<?php if ( $can ) : ?><a class="page-title-action" href="<?php echo esc_url( KP_Spm::url( array( 'tab' => 'missions', 'edit' => 'new' ) ) ); ?>"><?php esc_html_e( 'مأموریت تازه', 'koushaplus' ); ?></a><?php endif; ?>
			</h2>
			<p class="description"><?php esc_html_e( 'پیشرفت از آمار روزانه (همان اعداد داشبورد) در بازهٔ مأموریت شمرده می‌شود. با رسیدن به هدف، پاداش یک بار داده می‌شود: امتیاز در دفتر امتیاز و مبلغ به‌صورت ردیف «پاداش مأموریت» در دفتر پورسانت که پس از تأیید مالی قابل پرداخت می‌شود.', 'koushaplus' ); ?></p>
			<?php if ( ! $rows ) : ?>
				<p><?php esc_html_e( 'هنوز مأموریتی تعریف نشده.', 'koushaplus' ); ?></p>
			<?php else : ?>
				<table class="widefat striped kp-spm-table">
					<thead><tr>
						<th><?php esc_html_e( 'عنوان', 'koushaplus' ); ?></th>
						<th><?php esc_html_e( 'هدف', 'koushaplus' ); ?></th>
						<th><?php esc_html_e( 'بازه', 'koushaplus' ); ?></th>
						<th><?php esc_html_e( 'پاداش', 'koushaplus' ); ?></th>
						<th><?php esc_html_e( 'وضعیت', 'koushaplus' ); ?></th>
						<th><?php esc_html_e( 'شرکت‌کننده / انجام‌شده', 'koushaplus' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $rows as $m ) : $st = self::state( $m->status, $m->starts_at, $m->ends_at, $now ); $c = isset( $cnt[ (int) $m->id ] ) ? $cnt[ (int) $m->id ] : array( 0, 0 ); ?>
						<tr>
							<td><a href="<?php echo esc_url( KP_Spm::url( array( 'tab' => 'missions', 'view' => (int) $m->id ) ) ); ?>"><b><?php echo esc_html( $m->title ); ?></b></a><br><small><?php echo esc_html( self::audience_text( $m ) ); ?></small></td>
							<td><?php echo self::value_html( $m->metric, $m->target ); // phpcs:ignore WordPress.Security.EscapeOutput ?> <small><?php echo esc_html( self::metric_label( $m->metric ) ); ?></small></td>
							<td><?php echo esc_html( self::jdate( $m->starts_at ) . ' ← ' . self::jdate( $m->ends_at ) ); ?></td>
							<td><?php echo self::reward_html( $m ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
							<td><span class="kp-crm-pill kp-spm-mst--<?php echo esc_attr( $st ); ?>"><?php echo esc_html( self::states()[ $st ] ); ?></span></td>
							<td><?php echo esc_html( self::num( $c[0] ) . ' / ' . self::num( $c[1] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_form( $m ) {
		$aud   = $m ? self::audience( $m ) : array( 'type' => 'all' );
		$lv    = KP_Spm_Levels::all();
		$mkts  = KP_Marketer::marketers();
		?>
		<p><a href="<?php echo esc_url( KP_Spm::url( array( 'tab' => 'missions' ) ) ); ?>">→ <?php esc_html_e( 'بازگشت به فهرست', 'koushaplus' ); ?></a></p>
		<div class="kp-hub-panel" style="max-width:820px">
			<h2><?php echo $m ? esc_html__( 'ویرایش پیش‌نویس مأموریت', 'koushaplus' ) : esc_html__( 'مأموریت تازه', 'koushaplus' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="kp_spm_mission_save">
				<input type="hidden" name="mission" value="<?php echo (int) ( $m ? $m->id : 0 ); ?>">
				<?php wp_nonce_field( 'kp_spm_mission_save' ); ?>
				<table class="form-table">
					<tr><th><?php esc_html_e( 'عنوان', 'koushaplus' ); ?></th><td><input name="title" class="regular-text" required value="<?php echo esc_attr( $m ? $m->title : '' ); ?>"></td></tr>
					<tr><th><?php esc_html_e( 'توضیح برای بازاریاب', 'koushaplus' ); ?></th><td><textarea name="description" rows="3" class="large-text"><?php echo esc_textarea( $m ? $m->description : '' ); ?></textarea></td></tr>
					<tr><th><?php esc_html_e( 'شاخص و هدف', 'koushaplus' ); ?></th><td>
						<select name="metric"><?php foreach ( self::metrics() as $k => $x ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $m ? $m->metric : 'new_customers', $k ); ?>><?php echo esc_html( $x[0] ); ?></option><?php endforeach; ?></select>
						<input name="target" dir="ltr" required size="14" value="<?php echo esc_attr( $m ? (float) $m->target : '' ); ?>">
						<p class="description"><?php esc_html_e( 'فروش‌ها در روز تکمیل سفارش شمرده می‌شوند؛ لغو یا بازپرداخت پیش از رسیدن به هدف از پیشرفت کم می‌شود.', 'koushaplus' ); ?></p>
					</td></tr>
					<tr><th><?php esc_html_e( 'بازه (شمسی)', 'koushaplus' ); ?></th><td>
						<input name="jf" dir="ltr" required placeholder="1405/09/20" value="<?php echo esc_attr( $m ? self::jinput( $m->starts_at ) : '' ); ?>"> ←
						<input name="jt" dir="ltr" required placeholder="1405/10/20" value="<?php echo esc_attr( $m ? self::jinput( $m->ends_at ) : '' ); ?>">
					</td></tr>
					<tr><th><?php esc_html_e( 'شرکت‌کنندگان', 'koushaplus' ); ?></th><td>
						<p><label><input type="radio" name="aud_type" value="all" <?php checked( $aud['type'], 'all' ); ?>> <?php esc_html_e( 'همهٔ بازاریابان فعال', 'koushaplus' ); ?></label></p>
						<p><label><input type="radio" name="aud_type" value="levels" <?php checked( $aud['type'], 'levels' ); ?>> <?php esc_html_e( 'سطح‌های:', 'koushaplus' ); ?></label>
							<?php foreach ( KP_Spm_Levels::keys() as $i => $k ) : ?>
								<label><input type="checkbox" name="aud_levels[]" value="<?php echo esc_attr( $k ); ?>" <?php checked( in_array( $k, isset( $aud['levels'] ) ? (array) $aud['levels'] : array(), true ) ); ?>> <?php echo esc_html( KP_Spm_Levels::name( $i, $lv ) ); ?></label>
							<?php endforeach; ?></p>
						<p><label><input type="radio" name="aud_type" value="users" <?php checked( $aud['type'], 'users' ); ?>> <?php esc_html_e( 'این بازاریابان:', 'koushaplus' ); ?></label><br>
							<select name="aud_users[]" multiple size="6" style="min-width:260px"><?php foreach ( $mkts as $u ) : ?><option value="<?php echo (int) $u->ID; ?>" <?php selected( in_array( (int) $u->ID, array_map( 'intval', isset( $aud['users'] ) ? (array) $aud['users'] : array() ), true ) ); ?>><?php echo esc_html( KP_Marketer::name_of( $u->ID ) ); ?></option><?php endforeach; ?></select></p>
						<p class="description"><?php esc_html_e( 'سطح هر بازاریاب در لحظهٔ ارزیابی بررسی می‌شود.', 'koushaplus' ); ?></p>
					</td></tr>
					<tr><th><?php esc_html_e( 'پاداش', 'koushaplus' ); ?></th><td>
						<label><?php esc_html_e( 'امتیاز', 'koushaplus' ); ?> <input name="reward_points" dir="ltr" size="8" value="<?php echo esc_attr( $m ? (int) $m->reward_points : 0 ); ?>"></label>
						<label><?php esc_html_e( 'مبلغ', 'koushaplus' ); ?> <input name="reward_amount" dir="ltr" size="14" value="<?php echo esc_attr( $m ? (float) $m->reward_amount : 0 ); ?>"></label>
						<p class="description"><?php esc_html_e( 'مبلغ برای هر بازاریابی که به هدف برسد یک بار در دفتر پورسانت (قابل پرداخت) ثبت می‌شود. پس از فعال شدن، هدف و پاداش قابل تغییر نیستند.', 'koushaplus' ); ?></p>
					</td></tr>
				</table>
				<?php submit_button( __( 'ذخیرهٔ پیش‌نویس', 'koushaplus' ) ); ?>
			</form>
		</div>
		<?php
	}

	private static function status_form( $m, $to, $label, $reason = false, $class = 'button' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="kp-spm-form" style="display:inline-flex;border:0;margin:0 0 0 8px"><input type="hidden" name="action" value="kp_spm_mission_status"><input type="hidden" name="mission" value="' . (int) $m->id . '"><input type="hidden" name="to" value="' . esc_attr( $to ) . '">';
		wp_nonce_field( 'kp_spm_mission_status_' . (int) $m->id );
		if ( $reason ) {
			echo '<input name="reason" required minlength="5" placeholder="' . esc_attr__( 'دلیل لغو', 'koushaplus' ) . '">';
		}
		echo '<button class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	private static function render_view( $m, $can ) {
		$st   = self::state( $m->status, $m->starts_at, $m->ends_at, current_time( 'mysql' ) );
		$rows = self::progress_rows( $m->id );
		$cash = (float) $m->reward_amount > 0 ? self::reward_statuses( $m->id ) : array();
		?>
		<p><a href="<?php echo esc_url( KP_Spm::url( array( 'tab' => 'missions' ) ) ); ?>">→ <?php esc_html_e( 'بازگشت به فهرست', 'koushaplus' ); ?></a></p>
		<div class="kp-hub-panel">
			<h2><?php echo esc_html( $m->title ); ?> <span class="kp-crm-pill kp-spm-mst--<?php echo esc_attr( $st ); ?>"><?php echo esc_html( self::states()[ $st ] ); ?></span></h2>
			<?php if ( '' !== $m->description ) : ?><p><?php echo nl2br( esc_html( $m->description ) ); ?></p><?php endif; ?>
			<p>
				<?php esc_html_e( 'هدف:', 'koushaplus' ); ?> <b><?php echo self::value_html( $m->metric, $m->target ); // phpcs:ignore WordPress.Security.EscapeOutput ?></b> <?php echo esc_html( self::metric_label( $m->metric ) ); ?>
				— <?php echo esc_html( self::jdate( $m->starts_at ) . ' ← ' . self::jdate( $m->ends_at ) ); ?>
				— <?php esc_html_e( 'پاداش:', 'koushaplus' ); ?> <?php echo self::reward_html( $m ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				— <?php echo esc_html( self::audience_text( $m ) ); ?>
			</p>
			<?php if ( $can ) : ?>
				<p>
					<?php if ( 'draft' === $m->status ) : ?>
						<a class="button" href="<?php echo esc_url( KP_Spm::url( array( 'tab' => 'missions', 'edit' => (int) $m->id ) ) ); ?>"><?php esc_html_e( 'ویرایش', 'koushaplus' ); ?></a>
						<?php self::status_form( $m, 'active', __( 'فعال کردن', 'koushaplus' ), false, 'button button-primary' ); ?>
					<?php endif; ?>
					<?php if ( 'active' === $m->status ) : ?>
						<?php self::status_form( $m, 'ended', __( 'پایان زودهنگام', 'koushaplus' ) ); ?>
					<?php endif; ?>
					<?php if ( self::can_move( $m->status, 'cancelled' ) ) : ?>
						<?php self::status_form( $m, 'cancelled', __( 'لغو', 'koushaplus' ), true ); ?>
					<?php endif; ?>
				</p>
				<?php if ( 'active' === $m->status ) : ?><p class="description"><?php esc_html_e( 'پایان یا لغو، پاداش‌های داده‌شده را پس نمی‌گیرد؛ پیشرفت دیگران متوقف می‌شود.', 'koushaplus' ); ?></p><?php endif; ?>
			<?php endif; ?>
		</div>
		<div class="kp-hub-panel">
			<h2><?php esc_html_e( 'پیشرفت بازاریابان', 'koushaplus' ); ?></h2>
			<?php if ( ! $rows ) : ?>
				<p class="description"><?php esc_html_e( 'هنوز پیشرفتی ثبت نشده (پس از نخستین فعالیت یا اجرای شبانه دیده می‌شود).', 'koushaplus' ); ?></p>
			<?php else : ?>
				<table class="widefat striped kp-spm-table">
					<thead><tr><th><?php esc_html_e( 'بازاریاب', 'koushaplus' ); ?></th><th><?php esc_html_e( 'پیشرفت', 'koushaplus' ); ?></th><th></th><th><?php esc_html_e( 'وضعیت', 'koushaplus' ); ?></th><th><?php esc_html_e( 'انجام', 'koushaplus' ); ?></th><?php if ( (float) $m->reward_amount > 0 ) : ?><th><?php esc_html_e( 'پاداش نقدی', 'koushaplus' ); ?></th><?php endif; ?></tr></thead>
					<tbody>
					<?php foreach ( $rows as $p ) : $pc = self::pct( $p->progress, $p->target ); ?>
						<tr>
							<td><a href="<?php echo esc_url( KP_Spm::url( array( 'tab' => 'profile', 'user' => (int) $p->user_id ) ) ); ?>"><?php echo esc_html( KP_Marketer::name_of( $p->user_id ) ); ?></a></td>
							<td style="min-width:160px"><?php echo self::bar( $pc ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
							<td><?php echo self::value_html( $m->metric, $p->progress ); // phpcs:ignore WordPress.Security.EscapeOutput ?> <small>(<?php echo esc_html( KP_Jalali::fa( $pc ) ); ?>٪)</small></td>
							<td><?php echo esc_html( self::progress_labels()[ $p->status ] ?? $p->status ); ?></td>
							<td><?php echo esc_html( self::jdate( $p->completed_at ) ); ?></td>
							<?php if ( (float) $m->reward_amount > 0 ) : ?><td><?php echo isset( $cash[ (int) $p->user_id ] ) ? esc_html( 'pending' === $cash[ (int) $p->user_id ] ? __( 'در انتظار تأیید', 'koushaplus' ) : ( 'void' === $cash[ (int) $p->user_id ] ? __( 'رد شد', 'koushaplus' ) : KP_Marketer::status_label( $cash[ (int) $p->user_id ] ) ) ) : '—'; ?></td><?php endif; ?>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/** «مأموریت‌های من» in the marketer panel. */
	public static function render_panel( $uid ) {
		if ( ! KP_Spm::on( 'missions' ) ) {
			return;
		}
		list( $run, $past ) = self::for_marketer( $uid, 5 );
		if ( ! $run && ! $past ) {
			return;
		}
		$today = current_time( 'Y-m-d' );
		?>
		<section class="kp-card kp-spm-missions" id="kp-missions" data-nav="<?php esc_attr_e( 'مأموریت‌ها', 'koushaplus' ); ?>">
			<div class="kp-card__head"><h3><?php esc_html_e( 'مأموریت‌های من', 'koushaplus' ); ?></h3><span><?php echo esc_html( sprintf( /* translators: %s: count */ __( '%s مأموریت فعال', 'koushaplus' ), self::num( count( $run ) ) ) ); ?></span></div>
			<?php foreach ( $run as $m ) : ?>
				<?php
				$row  = self::progress_row( $m->id, $uid );
				$done = $row && 'completed' === $row->status;
				$val  = $done ? (float) $row->progress : self::measure( $m, $uid );
				$pc   = self::pct( $val, $m->target );
				$left = max( 0, (int) round( ( strtotime( substr( $m->ends_at, 0, 10 ) ) - strtotime( $today ) ) / DAY_IN_SECONDS ) );
				?>
				<div class="kp-mission<?php echo $done ? ' is-done' : ''; ?>">
					<div class="kp-mission__head"><b><?php echo esc_html( $m->title ); ?></b><span class="kp-chip<?php echo $done ? ' kp-chip--on' : ''; ?>"><?php echo $done ? esc_html__( '✔ انجام شد', 'koushaplus' ) : esc_html( sprintf( /* translators: %s: days */ __( '%s روز مانده', 'koushaplus' ), self::num( $left ) ) ); ?></span></div>
					<?php if ( '' !== $m->description ) : ?><p class="kp-muted"><?php echo esc_html( $m->description ); ?></p><?php endif; ?>
					<div class="kp-mission__bar"><i style="width:<?php echo (int) round( $pc ); ?>%"></i></div>
					<small><?php echo self::value_html( $m->metric, $val ); // phpcs:ignore WordPress.Security.EscapeOutput ?> / <?php echo self::value_html( $m->metric, $m->target ); // phpcs:ignore WordPress.Security.EscapeOutput ?> <?php echo esc_html( self::metric_label( $m->metric ) ); ?> — <?php esc_html_e( 'پاداش:', 'koushaplus' ); ?> <?php echo self::reward_html( $m ); // phpcs:ignore WordPress.Security.EscapeOutput ?></small>
					<?php if ( $done && (float) $m->reward_amount > 0 ) : ?><small class="kp-muted"> — <?php esc_html_e( 'پاداش نقدی پس از تأیید مدیر قابل پرداخت می‌شود.', 'koushaplus' ); ?></small><?php endif; ?>
					<?php if ( ! $done && $val >= (float) $m->target ) : ?><small class="kp-muted"> — <?php esc_html_e( 'به هدف رسیدید؛ پاداش به‌زودی ثبت می‌شود.', 'koushaplus' ); ?></small><?php endif; ?>
				</div>
			<?php endforeach; ?>
			<?php if ( $past ) : ?>
				<details><summary><?php esc_html_e( 'مأموریت‌های گذشته', 'koushaplus' ); ?></summary>
					<ul class="kp-mission-past">
						<?php foreach ( $past as $m ) : ?>
							<li><?php echo esc_html( $m->title ); ?> — <?php echo esc_html( self::progress_labels()[ $m->p_status ] ?? $m->p_status ); ?><?php echo 'completed' === $m->p_status ? ' (' . self::reward_html( $m ) . ')' : ''; // phpcs:ignore WordPress.Security.EscapeOutput ?></li>
						<?php endforeach; ?>
					</ul>
				</details>
			<?php endif; ?>
		</section>
		<?php
	}
}
