<?php
defined( 'ABSPATH' ) || exit;

/**
 * مدیریت مشتریان و قیف فروش (CRM) — leads (kp_leads) and their notes / calls / visits (kp_lead_notes).
 *
 *  - A lead is a shop a marketer is working on: جدید ← تماس اولیه ← علاقه‌مند ← آماده خرید ← خریدار،
 *    or منصرف (with a reason). One lead per normalized mobile (UNIQUE); a marketer who enters a
 *    mobile another marketer owns only hears «already registered» — nothing about the other side.
 *  - Anti-claim: a mobile that already belongs to a registered customer can be added only by that
 *    customer's own marketer. «خریدار» is set by the system on the first completed order (or by a
 *    manager), never by the marketer.
 *  - Linking: when the lead's mobile signs up, the lead is linked to the new user. At the end of
 *    that request, if no referral link / code claimed the customer, the lead's marketer is assigned
 *    through KP_Marketer::assign() (first referrer stays) — only while the claim is fresh
 *    (CLAIM_DAYS since the lead was created or last contacted). Every customer assigned to a
 *    marketer gets a lead too, so «مشتریان من» is one list.
 *  - Events: lead_new (manual / admin), followup (a note of NOTE_MIN+ characters, once per lead per
 *    day), lead_status (marketer / manager changes). Points come from those events (step 4 rules).
 *  - Off when KP_Spm::on( 'crm' ) is false: nothing is linked or recorded; data is kept.
 * Pure helpers are unit-tested; the screens live in KP_Spm_Crm_View.
 */
class KP_Spm_Crm {

	const CLAIM_DAYS = 90;
	const NOTE_MIN   = 10;
	const PER_PAGE   = 50;
	const IMPORT     = 'kp_spm_crm_import';       // option: import state
	const IMPORT_HOOK = 'kp_spm_crm_import_batch';
	const IMPORT_BATCH = 100;

	/** Users whose mobile was just stored in this request (linked at shutdown). */
	private static $pending = array();

	/* ---------- vocabulary ---------- */

	public static function statuses() {
		return array(
			'new'        => __( 'جدید', 'koushaplus' ),
			'contacted'  => __( 'تماس اولیه', 'koushaplus' ),
			'interested' => __( 'علاقه‌مند', 'koushaplus' ),
			'ready'      => __( 'آماده خرید', 'koushaplus' ),
			'buyer'      => __( 'خریدار', 'koushaplus' ),
			'lost'       => __( 'منصرف', 'koushaplus' ),
		);
	}

	public static function open_statuses() {
		return array( 'new', 'contacted', 'interested', 'ready' );
	}

	/** Statuses that take a next follow-up date: the open funnel plus buyers (repeat sales). */
	public static function followup_statuses() {
		return array_merge( self::open_statuses(), array( 'buyer' ) );
	}

	public static function lost_reasons() {
		return array(
			'price'       => __( 'قیمت', 'koushaplus' ),
			'competitor'  => __( 'تأمین‌کنندهٔ دیگر', 'koushaplus' ),
			'no_need'     => __( 'فعلاً نیاز ندارد', 'koushaplus' ),
			'payment'     => __( 'شرایط پرداخت / اعتبار', 'koushaplus' ),
			'unreachable' => __( 'در دسترس نیست', 'koushaplus' ),
			'closed'      => __( 'فروشگاه تعطیل یا جابه‌جا شده', 'koushaplus' ),
			'other'       => __( 'سایر', 'koushaplus' ),
		);
	}

	public static function note_kinds() {
		return array(
			'call'  => __( 'تماس تلفنی', 'koushaplus' ),
			'visit' => __( 'مراجعهٔ حضوری', 'koushaplus' ),
			'sms'   => __( 'پیامک / پیام‌رسان', 'koushaplus' ),
			'note'  => __( 'یادداشت', 'koushaplus' ),
		);
	}

	public static function sources() {
		return array(
			'marketer' => __( 'ثبت بازاریاب', 'koushaplus' ),
			'admin'    => __( 'ثبت مدیر', 'koushaplus' ),
			'referral' => __( 'مشتری معرفی‌شده', 'koushaplus' ),
			'import'   => __( 'سوابق گذشته', 'koushaplus' ),
		);
	}

	public static function status_label( $s ) {
		$a = self::statuses();
		return isset( $a[ $s ] ) ? $a[ $s ] : $s;
	}

	public static function kind_label( $k ) {
		$a = self::note_kinds() + array( 'system' => __( 'سامانه', 'koushaplus' ) );
		return isset( $a[ $k ] ) ? $a[ $k ] : $k;
	}

	/** Display name of a lead: store, else contact, else masked mobile. */
	public static function label( $l ) {
		if ( '' !== (string) $l->store_name ) {
			return (string) $l->store_name;
		}
		return '' !== (string) $l->contact_name ? (string) $l->contact_name : KP_Marketer::mask_mobile( $l->mobile );
	}

	public static function lost_label( $v ) {
		$a = self::lost_reasons();
		if ( 0 === strpos( (string) $v, 'other:' ) ) {
			return $a['other'] . ': ' . substr( (string) $v, 6 );
		}
		return isset( $a[ $v ] ) ? $a[ $v ] : (string) $v;
	}

	/* ---------- pure helpers (unit-tested) ---------- */

	/**
	 * May $from → $to be set by this actor? «خریدار» (into or out of) is for managers only —
	 * the system sets it on the first completed order. No-op changes are refused.
	 */
	public static function can_set_status( $from, $to, $is_manager ) {
		if ( ! isset( self::statuses()[ $to ] ) || $from === $to ) {
			return false;
		}
		if ( 'buyer' === $to || 'buyer' === $from ) {
			return (bool) $is_manager;
		}
		return true;
	}

	/** Stored lost reason: a known key, or «other:free text» (200 chars). '' when invalid. */
	public static function lost_value( $key, $text = '' ) {
		$key = (string) $key;
		if ( 'other' === $key ) {
			$t = trim( preg_replace( '/\s+/u', ' ', (string) $text ) );
			return '' !== $t ? 'other:' . mb_substr( $t, 0, 200 ) : 'other';
		}
		return isset( self::lost_reasons()[ $key ] ) ? $key : '';
	}

	/** Does a note count as a follow-up (event + points)? A real kind and NOTE_MIN+ characters. */
	public static function counts_as_followup( $kind, $body ) {
		return isset( self::note_kinds()[ $kind ] ) && mb_strlen( trim( (string) $body ) ) >= self::NOTE_MIN;
	}

	/** Is the lead's claim still fresh (created or last contacted within $days before $now)? */
	public static function claim_valid( $created_at, $last_contact_at, $now, $days ) {
		$t = max( (int) strtotime( (string) $created_at ), (int) strtotime( (string) $last_contact_at ) );
		return $t > 0 && strtotime( $now ) - $t <= (int) $days * DAY_IN_SECONDS;
	}

	/**
	 * Funnel rows from counts per status: list of array( status, n, pct of all leads ), plus
	 * 'won' (buyers ÷ closed leads, i.e. buyer + lost) and 'open'.
	 */
	public static function funnel( array $counts ) {
		$total = array_sum( array_map( 'intval', $counts ) );
		$rows  = array();
		foreach ( array_keys( self::statuses() ) as $s ) {
			$n      = isset( $counts[ $s ] ) ? (int) $counts[ $s ] : 0;
			$rows[] = array( $s, $n, $total ? round( $n / $total * 100, 1 ) : 0.0 );
		}
		$b      = isset( $counts['buyer'] ) ? (int) $counts['buyer'] : 0;
		$l      = isset( $counts['lost'] ) ? (int) $counts['lost'] : 0;
		$open   = $total - $b - $l;
		return array( 'rows' => $rows, 'total' => $total, 'open' => $open, 'won' => $b + $l ? round( $b / ( $b + $l ) * 100, 1 ) : null );
	}

	/** Mobile as the marketer sees it: registered customers are masked (as in «مشتریان شما»). */
	public static function shown_mobile( $mobile, $user_id ) {
		return (int) $user_id ? KP_Marketer::mask_mobile( $mobile ) : (string) $mobile;
	}

	/** Jalali date input → «Y-m-d 09:00:00», '' to clear, false when invalid. */
	public static function followup_value( $jalali ) {
		$jalali = trim( (string) $jalali );
		if ( '' === $jalali ) {
			return '';
		}
		$g = KP_Jalali::parse( $jalali );
		return '' === $g ? false : $g . ' 09:00:00';
	}

	/** Text field: one line, no tags, capped. */
	public static function clean( $s, $max ) {
		return mb_substr( trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $s ) ) ), 0, $max );
	}

	/* ---------- storage ---------- */

	public static function table() {
		return KP_Spm_Schema::table( 'kp_leads' );
	}

	public static function notes_table() {
		return KP_Spm_Schema::table( 'kp_lead_notes' );
	}

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) ); // phpcs:ignore
	}

	public static function by_mobile( $mobile ) {
		global $wpdb;
		return '' === (string) $mobile ? null : $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE mobile = %s', $mobile ) ); // phpcs:ignore
	}

	public static function by_user( $uid ) {
		global $wpdb;
		return $uid ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE user_id = %d ORDER BY id LIMIT 1', $uid ) ) : null; // phpcs:ignore
	}

	private static function touch( $id, array $set ) {
		global $wpdb;
		$set['updated_at'] = current_time( 'mysql' );
		$wpdb->update( self::table(), $set, array( 'id' => (int) $id ) ); // phpcs:ignore
	}

	/** A note row (kind 'system' for automatic history). Returns its ID. */
	private static function note( $lead_id, $kind, $body, $outcome = '', $author = null ) {
		global $wpdb;
		$wpdb->insert( self::notes_table(), array( // phpcs:ignore
			'lead_id'    => (int) $lead_id,
			'author_id'  => null === $author ? get_current_user_id() : (int) $author,
			'kind'       => $kind,
			'body'       => mb_substr( (string) $body, 0, 2000 ),
			'outcome'    => mb_substr( (string) $outcome, 0, 16 ),
			'created_at' => current_time( 'mysql' ),
		) );
		return (int) $wpdb->insert_id;
	}

	public static function notes( $lead_id, $limit = 100 ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::notes_table() . ' WHERE lead_id = %d ORDER BY id DESC LIMIT %d', $lead_id, $limit ) ); // phpcs:ignore
	}

	/**
	 * New lead for $marketer_id. $f: mobile, store_name, contact_name, city, status, next_followup_at.
	 * $source: marketer | admin | referral | import. Returns the ID or WP_Error (message safe to show).
	 */
	public static function create( $marketer_id, array $f, $source, $user_id = 0 ) {
		global $wpdb;
		$mobile = KP_Auth::normalize_mobile( isset( $f['mobile'] ) ? $f['mobile'] : '' );
		if ( '' === $mobile ) {
			return new WP_Error( 'kp_crm_mobile', __( 'شمارهٔ موبایل معتبر نیست.', 'koushaplus' ) );
		}
		if ( ! KP_Marketer::is_marketer( $marketer_id ) ) {
			return new WP_Error( 'kp_crm_mkt', __( 'بازاریاب معتبر نیست.', 'koushaplus' ) );
		}
		$have = self::by_mobile( $mobile );
		if ( $have ) {
			return (int) $have->marketer_id === (int) $marketer_id
				? new WP_Error( 'kp_crm_mine', __( 'این شماره در فهرست خودتان هست.', 'koushaplus' ), (int) $have->id )
				: new WP_Error( 'kp_crm_exists', __( 'این شماره قبلاً ثبت شده است.', 'koushaplus' ) );
		}
		if ( ! $user_id ) {
			$u = KP_Auth::find_user_by_mobile( $mobile );
			if ( $u ) {
				if ( KP_Marketer::marketer_of( $u->ID ) !== (int) $marketer_id ) {
					return new WP_Error( 'kp_crm_exists', __( 'این شماره قبلاً ثبت شده است.', 'koushaplus' ) );
				}
				$user_id = (int) $u->ID;
			}
		}
		$status = isset( $f['status'] ) && in_array( $f['status'], self::open_statuses(), true ) ? $f['status'] : 'new';
		if ( 'import' === $source && isset( $f['status'] ) && 'buyer' === $f['status'] ) {
			$status = 'buyer';
		}
		$now = ! empty( $f['created_at'] ) ? (string) $f['created_at'] : current_time( 'mysql' );
		$n   = $wpdb->query( $wpdb->prepare( // phpcs:ignore
			'INSERT IGNORE INTO ' . self::table() . ' (marketer_id, user_id, store_name, contact_name, mobile, city, status, lost_reason, next_followup_at, source, created_by, created_at, updated_at) VALUES (%d, %d, %s, %s, %s, %s, %s, %s, ' . ( empty( $f['next_followup_at'] ) ? 'NULL' : '%s' ) . ', %s, %d, %s, %s)',
			array_merge(
				array( (int) $marketer_id, (int) $user_id, self::clean( isset( $f['store_name'] ) ? $f['store_name'] : '', 190 ), self::clean( isset( $f['contact_name'] ) ? $f['contact_name'] : '', 190 ), $mobile, self::clean( isset( $f['city'] ) ? $f['city'] : '', 100 ), $status, '' ),
				empty( $f['next_followup_at'] ) ? array() : array( (string) $f['next_followup_at'] ),
				array( isset( self::sources()[ $source ] ) ? $source : 'marketer', get_current_user_id(), $now, $now )
			)
		) );
		if ( 1 !== (int) $n ) {
			return new WP_Error( 'kp_crm_exists', __( 'این شماره قبلاً ثبت شده است.', 'koushaplus' ) ); // lost a race on UNIQUE(mobile)
		}
		$id = (int) $wpdb->insert_id;
		if ( in_array( $source, array( 'marketer', 'admin' ), true ) ) {
			KP_Spm_Events::record( $marketer_id, 'lead_new', array(
				'subject_type' => 'lead',
				'subject_id'   => $id,
				'source'       => 'admin' === $source ? 'admin' : 'manual',
				'dedupe'       => KP_Spm_Events::key( 'lead_new', $id ),
			) );
		}
		do_action( 'kp_spm_lead_created', $id, (int) $marketer_id, $source );
		return $id;
	}

	/** Edit name / store / city. */
	public static function update_info( $lead, array $f ) {
		self::touch( $lead->id, array(
			'store_name'   => self::clean( isset( $f['store_name'] ) ? $f['store_name'] : $lead->store_name, 190 ),
			'contact_name' => self::clean( isset( $f['contact_name'] ) ? $f['contact_name'] : $lead->contact_name, 190 ),
			'city'         => self::clean( isset( $f['city'] ) ? $f['city'] : $lead->city, 100 ),
		) );
	}

	/** Status change with history. $source: manual | admin | system (system changes are not activity). */
	public static function set_status( $lead, $to, $lost = '', $source = 'manual' ) {
		$set = array( 'status' => $to, 'lost_reason' => 'lost' === $to ? $lost : '' );
		if ( 'lost' === $to ) {
			$set['next_followup_at'] = null;
		}
		self::touch( $lead->id, $set );
		$txt = self::status_label( $lead->status ) . ' ← ' . self::status_label( $to ) . ( 'lost' === $to && $lost ? ' (' . self::lost_label( $lost ) . ')' : '' );
		self::note( $lead->id, 'system', $txt, $to, 'system' === $source ? 0 : null );
		if ( 'system' !== $source ) {
			KP_Spm_Events::record( $lead->marketer_id, 'lead_status', array(
				'subject_type' => 'lead',
				'subject_id'   => $lead->id,
				'outcome'      => $to,
				'source'       => $source,
				'meta'         => array( 'from' => $lead->status ),
				'dedupe'       => KP_Spm_Events::key( 'lead_status', $lead->id, $to, current_time( 'mysql' ) ),
			) );
		}
		do_action( 'kp_spm_lead_status', (int) $lead->id, $lead->status, $to, $source );
	}

	/** Call / visit / message / note. Returns the note ID; a real follow-up records one event per lead per day. */
	public static function add_note( $lead, $kind, $body, $source = 'manual' ) {
		$body = trim( wp_strip_all_tags( (string) $body ) );
		$id   = self::note( $lead->id, $kind, $body );
		self::touch( $lead->id, array( 'last_contact_at' => current_time( 'mysql' ) ) );
		if ( self::counts_as_followup( $kind, $body ) ) {
			KP_Spm_Events::record( $lead->marketer_id, 'followup', array(
				'subject_type' => 'lead',
				'subject_id'   => $lead->id,
				'outcome'      => $kind,
				'source'       => $source,
				'dedupe'       => KP_Spm_Events::key( 'followup', $lead->id, current_time( 'Y-m-d' ) ),
			) );
		}
		return $id;
	}

	public static function set_followup( $lead, $when ) {
		self::touch( $lead->id, array( 'next_followup_at' => '' === $when ? null : $when ) );
	}

	/** Move a lead to another marketer (manager, or a customer who joined another marketer). */
	public static function transfer( $lead, $to_marketer, $why ) {
		self::touch( $lead->id, array( 'marketer_id' => (int) $to_marketer ) );
		self::note( $lead->id, 'system', sprintf( /* translators: 1: from 2: to 3: reason */ __( 'انتقال از %1$s به %2$s — %3$s', 'koushaplus' ), KP_Marketer::name_of( $lead->marketer_id ), KP_Marketer::name_of( $to_marketer ), $why ), 'transfer', 0 );
	}

	/**
	 * Leads list. $q: marketer, status, s (search), overdue (bool), page. Returns array( rows, total ).
	 */
	public static function query( array $q ) {
		global $wpdb;
		$w = array( '1=1' );
		$v = array();
		if ( ! empty( $q['marketer'] ) ) {
			$w[] = 'marketer_id = %d';
			$v[] = (int) $q['marketer'];
		}
		if ( ! empty( $q['status'] ) && isset( self::statuses()[ $q['status'] ] ) ) {
			$w[] = 'status = %s';
			$v[] = $q['status'];
		}
		if ( ! empty( $q['s'] ) ) {
			$like = '%' . $wpdb->esc_like( (string) $q['s'] ) . '%';
			$w[]  = '(store_name LIKE %s OR contact_name LIKE %s OR mobile LIKE %s OR city LIKE %s)';
			array_push( $v, $like, $like, $like, $like );
		}
		if ( ! empty( $q['overdue'] ) ) {
			$w[] = "next_followup_at IS NOT NULL AND next_followup_at < %s AND status IN ('new','contacted','interested','ready','buyer')";
			$v[] = gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) ) + DAY_IN_SECONDS ) . ' 00:00:00';
		}
		$where = implode( ' AND ', $w );
		$per   = isset( $q['per'] ) ? max( 1, min( 500, (int) $q['per'] ) ) : self::PER_PAGE;
		$page  = max( 1, isset( $q['page'] ) ? (int) $q['page'] : 1 );
		$order = ! empty( $q['overdue'] ) ? 'next_followup_at ASC, id DESC' : 'updated_at DESC, id DESC';
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE $where ORDER BY $order LIMIT %d OFFSET %d", array_merge( $v, array( $per, ( $page - 1 ) * $per ) ) ) ); // phpcs:ignore
		$total = (int) ( $v ? $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE $where", $v ) ) : $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() ) ); // phpcs:ignore
		return array( (array) $rows, $total );
	}

	/** Leads per status (one marketer or everyone). */
	public static function counts( $marketer = 0 ) {
		global $wpdb;
		$w   = $marketer ? $wpdb->prepare( ' WHERE marketer_id = %d', $marketer ) : '';
		$out = array_fill_keys( array_keys( self::statuses() ), 0 );
		foreach ( (array) $wpdb->get_results( 'SELECT status, COUNT(*) n FROM ' . self::table() . "$w GROUP BY status" ) as $r ) { // phpcs:ignore
			$out[ $r->status ] = (int) $r->n;
		}
		return $out;
	}

	/** Lost leads per reason key (free «other:…» texts grouped as other). */
	public static function lost_breakdown( $marketer = 0 ) {
		global $wpdb;
		$w   = $marketer ? $wpdb->prepare( ' AND marketer_id = %d', $marketer ) : '';
		$out = array();
		foreach ( (array) $wpdb->get_results( "SELECT IF(lost_reason LIKE 'other%', 'other', lost_reason) r, COUNT(*) n FROM " . self::table() . " WHERE status = 'lost'$w GROUP BY r ORDER BY n DESC" ) as $x ) { // phpcs:ignore
			$k         = '' === (string) $x->r ? 'other' : (string) $x->r;
			$out[ $k ] = ( isset( $out[ $k ] ) ? $out[ $k ] : 0 ) + (int) $x->n;
		}
		return $out;
	}

	/** Open leads whose follow-up date is today or earlier. */
	public static function due( $marketer = 0, $limit = 20 ) {
		list( $rows ) = self::query( array( 'marketer' => $marketer, 'overdue' => 1, 'per' => $limit ) );
		return $rows;
	}

	/* ---------- linking ---------- */

	public static function init() {
		add_action( 'admin_post_kp_spm_crm', array( __CLASS__, 'handle_admin' ) );
		add_action( 'admin_post_kp_spm_crm_import', array( __CLASS__, 'handle_import' ) );
		add_action( self::IMPORT_HOOK, array( __CLASS__, 'import_batch' ) );
		if ( ! KP_Spm::on( 'crm' ) ) {
			return;
		}
		add_action( 'template_redirect', array( __CLASS__, 'handle_front' ), 8 );
		add_action( 'added_user_meta', array( __CLASS__, 'on_mobile_meta' ), 10, 4 );
		add_action( 'updated_user_meta', array( __CLASS__, 'on_mobile_meta' ), 10, 4 );
		add_action( 'shutdown', array( __CLASS__, 'link_pending' ), 1 );
		add_action( 'kp_marketer_assigned', array( __CLASS__, 'on_assigned' ), 30, 3 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'on_completed' ), 50 );
	}

	/** A user's mobile was stored: link a lead with that mobile at the end of this request. */
	public static function on_mobile_meta( $meta_id, $uid, $key, $value ) {
		if ( 'kp_mobile' === $key && '' !== KP_Auth::normalize_mobile( $value ) ) {
			self::$pending[ (int) $uid ] = KP_Auth::normalize_mobile( $value );
		}
	}

	/**
	 * End of the sign-up request: link the lead; a referral link / code used in this request has
	 * already assigned the customer and wins; otherwise the lead's marketer gets the customer while
	 * the claim is fresh.
	 */
	public static function link_pending() {
		$pending       = self::$pending;
		self::$pending = array();
		foreach ( $pending as $uid => $mobile ) {
			if ( ! KP_Marketer::can_be_referred( $uid ) ) {
				continue;
			}
			$cur  = KP_Marketer::marketer_of( $uid );
			$lead = self::by_mobile( $mobile );
			if ( $lead && $lead->user_id && (int) $lead->user_id !== (int) $uid ) {
				continue;
			}
			if ( $lead && ! (int) $lead->user_id ) {
				self::touch( $lead->id, array( 'user_id' => (int) $uid ) );
				self::note( $lead->id, 'system', __( 'مشتری ثبت‌نام کرد و حسابش به این سرنخ وصل شد.', 'koushaplus' ), 'linked', 0 );
			}
			if ( $cur ) {
				self::on_assigned( $uid, $cur, '' ); // referral link / code won: lead created, linked or moved to that marketer
			} elseif ( $lead && KP_Marketer::is_active( $lead->marketer_id ) && self::claim_valid( $lead->created_at, $lead->last_contact_at, current_time( 'mysql' ), (int) apply_filters( 'kp_spm_lead_claim_days', self::CLAIM_DAYS ) ) ) {
				KP_Marketer::assign( $uid, (int) $lead->marketer_id, 'lead' );
			}
		}
	}

	/**
	 * A customer's mobile: kp_mobile (SMS login), else the billing phone, else a mobile-shaped
	 * username — older colleagues signed up before SMS login and have no kp_mobile. '' when none.
	 */
	public static function customer_mobile( $uid ) {
		foreach ( array( get_user_meta( $uid, 'kp_mobile', true ), get_user_meta( $uid, 'billing_phone', true ) ) as $m ) {
			$m = KP_Auth::normalize_mobile( (string) $m );
			if ( '' !== $m ) {
				return $m;
			}
		}
		$u = get_userdata( $uid );
		return $u ? KP_Auth::normalize_mobile( $u->user_login ) : '';
	}

	/**
	 * «مشتریان من» shows every customer of the marketer: referred customers who have no lead yet
	 * (assigned before the CRM, or the one-time import was never run / skipped them) get one now,
	 * as «سوابق گذشته» — no events, no points. Runs when the marketer opens the panel.
	 */
	public static function sync_marketer( $mid, $limit = 200 ) {
		global $wpdb;
		$lock = 'kp_crm_sync_' . (int) $mid;
		if ( get_transient( $lock ) ) {
			return 0; // at most every 10 minutes: customers that cannot get a lead (no mobile) are not retried on every page view
		}
		set_transient( $lock, 1, 10 * MINUTE_IN_SECONDS );
		$ids = $wpdb->get_col( $wpdb->prepare( // phpcs:ignore
			"SELECT m.user_id FROM {$wpdb->usermeta} m LEFT JOIN " . self::table() . ' l ON l.user_id = m.user_id WHERE m.meta_key = %s AND m.meta_value = %s AND l.id IS NULL ORDER BY m.user_id LIMIT %d',
			KP_Marketer::REF, (string) (int) $mid, (int) $limit
		) );
		$made = 0;
		foreach ( (array) $ids as $cid ) {
			$made += self::import_customer( (int) $cid ) ? 1 : 0;
		}
		return $made;
	}

	/** Every assigned customer has a lead with its marketer (created, linked or transferred). */
	public static function on_assigned( $customer_id, $marketer_id, $via ) {
		$mobile = self::customer_mobile( $customer_id );
		$lead   = self::by_user( $customer_id );
		$lead   = $lead ? $lead : self::by_mobile( $mobile );
		if ( ! $lead ) {
			if ( '' !== $mobile ) {
				$s = KP_Account::store( $customer_id );
				$u = get_userdata( $customer_id );
				self::create( $marketer_id, array( 'mobile' => $mobile, 'store_name' => $s['name'], 'city' => $s['city'], 'contact_name' => $u ? trim( $u->first_name . ' ' . $u->last_name ) : '' ), 'referral', $customer_id );
			}
			return;
		}
		if ( (int) $lead->user_id && (int) $lead->user_id !== (int) $customer_id ) {
			return; // that mobile's lead belongs to another account
		}
		if ( ! (int) $lead->user_id ) {
			self::touch( $lead->id, array( 'user_id' => (int) $customer_id ) );
		}
		if ( (int) $lead->marketer_id !== (int) $marketer_id ) {
			self::transfer( $lead, $marketer_id, __( 'مشتری با پیوند یا کد این بازاریاب ثبت شد', 'koushaplus' ) );
		}
	}

	/** First completed order of a linked customer → خریدار. */
	public static function on_completed( $order_id ) {
		$o = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $o || ! $o->get_customer_id() ) {
			return;
		}
		$lead = self::by_user( $o->get_customer_id() );
		if ( $lead && in_array( $lead->status, self::open_statuses(), true ) ) {
			self::set_status( $lead, 'buyer', '', 'system' );
		}
	}

	/* ---------- actions (marketer panel + manager screen) ---------- */

	/**
	 * Apply one form action. $lead null only for «add». $mgr: manager rights (buyer, transfer, any marketer).
	 * Returns array( lead id, message ) or WP_Error.
	 */
	public static function apply( $do, $lead, array $p, $mgr ) {
		$src = $mgr ? 'admin' : 'manual';
		switch ( $do ) {
			case 'add':
				$mid = $mgr ? ( isset( $p['marketer'] ) ? (int) $p['marketer'] : 0 ) : get_current_user_id();
				$fu  = self::followup_value( isset( $p['followup'] ) ? $p['followup'] : '' );
				if ( false === $fu ) {
					return new WP_Error( 'kp_crm_date', __( 'تاریخ پیگیری نامعتبر است (نمونه: 1405/09/20).', 'koushaplus' ) );
				}
				$id = self::create( $mid, array(
					'mobile'           => isset( $p['mobile'] ) ? $p['mobile'] : '',
					'store_name'       => isset( $p['store_name'] ) ? $p['store_name'] : '',
					'contact_name'     => isset( $p['contact_name'] ) ? $p['contact_name'] : '',
					'city'             => isset( $p['city'] ) ? $p['city'] : '',
					'status'           => isset( $p['status'] ) ? $p['status'] : 'new',
					'next_followup_at' => $fu,
				), $mgr ? 'admin' : 'marketer' );
				if ( is_wp_error( $id ) ) {
					return $id;
				}
				if ( ! empty( $p['body'] ) ) {
					self::add_note( self::get( $id ), isset( $p['kind'] ) && isset( self::note_kinds()[ $p['kind'] ] ) ? $p['kind'] : 'note', $p['body'], $src );
				}
				return array( $id, __( 'مشتری به فهرست افزوده شد.', 'koushaplus' ) );
			case 'note':
				$kind = isset( $p['kind'] ) ? (string) $p['kind'] : '';
				$body = isset( $p['body'] ) ? (string) $p['body'] : '';
				if ( ! isset( self::note_kinds()[ $kind ] ) || '' === trim( $body ) ) {
					return new WP_Error( 'kp_crm_note', __( 'نوع و متن یادداشت را بنویسید.', 'koushaplus' ) );
				}
				self::add_note( $lead, $kind, $body, $src );
				$fu = self::followup_value( isset( $p['followup'] ) ? $p['followup'] : '' );
				if ( false !== $fu && '' !== $fu && in_array( $lead->status, self::followup_statuses(), true ) ) {
					self::set_followup( $lead, $fu );
				}
				return array( (int) $lead->id, self::counts_as_followup( $kind, $body ) ? __( 'پیگیری ثبت شد.', 'koushaplus' ) : __( 'یادداشت ثبت شد (برای شمرده شدن به‌عنوان پیگیری دست‌کم ۱۰ نویسه بنویسید).', 'koushaplus' ) );
			case 'status':
				$to   = isset( $p['status'] ) ? (string) $p['status'] : '';
				$lost = 'lost' === $to ? self::lost_value( isset( $p['lost'] ) ? $p['lost'] : '', isset( $p['lost_text'] ) ? $p['lost_text'] : '' ) : '';
				if ( ! self::can_set_status( $lead->status, $to, $mgr ) || ( 'lost' === $to && '' === $lost ) ) {
					return new WP_Error( 'kp_crm_status', __( 'این تغییر وضعیت مجاز نیست (برای «منصرف» دلیل را انتخاب کنید؛ «خریدار» با نخستین خرید تکمیل‌شده خودکار ثبت می‌شود).', 'koushaplus' ) );
				}
				self::set_status( $lead, $to, $lost, $src );
				return array( (int) $lead->id, __( 'وضعیت به‌روز شد.', 'koushaplus' ) );
			case 'followup':
				$fu = self::followup_value( isset( $p['followup'] ) ? $p['followup'] : '' );
				if ( false === $fu ) {
					return new WP_Error( 'kp_crm_date', __( 'تاریخ پیگیری نامعتبر است (نمونه: 1405/09/20).', 'koushaplus' ) );
				}
				self::set_followup( $lead, $fu );
				return array( (int) $lead->id, __( 'تاریخ پیگیری ذخیره شد.', 'koushaplus' ) );
			case 'info':
				self::update_info( $lead, $p );
				return array( (int) $lead->id, __( 'مشخصات ذخیره شد.', 'koushaplus' ) );
			case 'transfer':
				$to = isset( $p['marketer'] ) ? (int) $p['marketer'] : 0;
				$why = self::clean( isset( $p['reason'] ) ? $p['reason'] : '', 200 );
				if ( ! $mgr || ! KP_Marketer::is_marketer( $to ) || $to === (int) $lead->marketer_id || mb_strlen( $why ) < 5 ) {
					return new WP_Error( 'kp_crm_transfer', __( 'بازاریاب مقصد و دلیل (دست‌کم ۵ نویسه) لازم است.', 'koushaplus' ) );
				}
				self::transfer( $lead, $to, $why );
				KP_Spm_Audit::log( 'spm_lead_transfer', 'lead', $lead->id, array( 'marketer' => (int) $lead->marketer_id ), array( 'marketer' => $to ), $why );
				return array( (int) $lead->id, __( 'سرنخ منتقل شد.', 'koushaplus' ) );
		}
		return new WP_Error( 'kp_crm_do', __( 'درخواست نامعتبر است.', 'koushaplus' ) );
	}

	/** Allowed form fields (strings, unslashed, one line each except the note body). */
	private static function posted() {
		$out = array();
		foreach ( array( 'mobile', 'store_name', 'contact_name', 'city', 'status', 'lost', 'lost_text', 'followup', 'kind', 'body', 'marketer', 'reason' ) as $k ) {
			if ( isset( $_POST[ $k ] ) && is_scalar( $_POST[ $k ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- verified by the callers
				$out[ $k ] = 'body' === $k ? sanitize_textarea_field( wp_unslash( $_POST[ $k ] ) ) : sanitize_text_field( wp_unslash( $_POST[ $k ] ) ); // phpcs:ignore WordPress.Security.NonceVerification
			}
		}
		return $out;
	}

	/** Marketer panel forms (front end, own leads only). */
	public static function handle_front() {
		if ( empty( $_POST['kp_crm_do'] ) || ! is_user_logged_in() ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$uid = get_current_user_id();
		$url = wc_get_account_endpoint_url( KP_Marketer::EP );
		if ( ! isset( $_POST['kp_crm_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['kp_crm_nonce'] ) ), 'kp_crm_' . $uid ) || ! KP_Marketer::is_marketer( $uid ) ) {
			wc_add_notice( __( 'نشست منقضی شده؛ دوباره تلاش کنید.', 'koushaplus' ), 'error' );
			wp_safe_redirect( $url );
			exit;
		}
		$do   = sanitize_key( wp_unslash( $_POST['kp_crm_do'] ) );
		$lead = null;
		if ( 'add' !== $do ) {
			$lead = self::get( isset( $_POST['lead'] ) ? absint( $_POST['lead'] ) : 0 );
			if ( ! $lead || (int) $lead->marketer_id !== $uid ) {
				wc_add_notice( __( 'مشتری پیدا نشد.', 'koushaplus' ), 'error' );
				wp_safe_redirect( $url );
				exit;
			}
		}
		$p = self::posted();
		unset( $p['marketer'] );
		$r = in_array( $do, array( 'add', 'note', 'status', 'followup', 'info' ), true ) ? self::apply( $do, $lead, $p, false ) : new WP_Error( 'kp', __( 'درخواست نامعتبر است.', 'koushaplus' ) );
		if ( is_wp_error( $r ) ) {
			wc_add_notice( $r->get_error_message(), 'error' );
			$back = 'kp_crm_mine' === $r->get_error_code() ? add_query_arg( 'kp_lead', (int) $r->get_error_data(), $url ) : ( $lead ? add_query_arg( 'kp_lead', (int) $lead->id, $url ) : $url );
		} else {
			wc_add_notice( $r[1], 'success' );
			$back = add_query_arg( 'kp_lead', (int) $r[0], $url );
		}
		wp_safe_redirect( $back . '#kp-crm' );
		exit;
	}

	/** Manager screen forms. */
	public static function handle_admin() {
		if ( ! current_user_can( KP_Spm::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'دسترسی ندارید.', 'koushaplus' ) );
		}
		check_admin_referer( 'kp_spm_crm' );
		$do   = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$lead = 'add' === $do ? null : self::get( isset( $_POST['lead'] ) ? absint( $_POST['lead'] ) : 0 );
		if ( 'add' !== $do && ! $lead ) {
			wp_safe_redirect( KP_Spm::url( array( 'tab' => 'crm', 'kp_err' => 'crm' ) ) );
			exit;
		}
		$before = $lead ? $lead->status : '';
		$r      = self::apply( $do, $lead, self::posted(), true );
		if ( is_wp_error( $r ) ) {
			set_transient( 'kp_crm_msg_' . get_current_user_id(), $r->get_error_message(), 60 );
			wp_safe_redirect( KP_Spm::url( array( 'tab' => 'crm', 'kp_err' => 'crm' ) + ( $lead ? array( 'lead' => (int) $lead->id ) : array() ) ) );
			exit;
		}
		if ( 'add' === $do ) {
			KP_Spm_Audit::log( 'spm_lead_add', 'lead', $r[0], null, array( 'marketer' => (int) self::get( $r[0] )->marketer_id ) );
		} elseif ( 'status' === $do && ( 'buyer' === $before || 'buyer' === self::get( $lead->id )->status ) ) {
			KP_Spm_Audit::log( 'spm_lead_status', 'lead', $lead->id, array( 'status' => $before ), array( 'status' => self::get( $lead->id )->status ) );
		}
		set_transient( 'kp_crm_msg_' . get_current_user_id(), $r[1], 60 );
		wp_safe_redirect( KP_Spm::url( array( 'tab' => 'crm', 'lead' => (int) $r[0], 'kp_saved' => 1 ) ) );
		exit;
	}

	/* ---------- one-time import of existing referred customers ---------- */

	public static function import_state() {
		return wp_parse_args( (array) get_option( self::IMPORT, array() ), array( 'status' => 'idle', 'offset' => 0, 'seen' => 0, 'made' => 0, 'skipped' => 0, 'finished' => '' ) );
	}

	public static function handle_import() {
		if ( ! current_user_can( KP_Spm::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'دسترسی ندارید.', 'koushaplus' ) );
		}
		check_admin_referer( 'kp_spm_crm_import' );
		$s = self::import_state();
		if ( 'running' !== $s['status'] && KP_Spm::on( 'crm' ) ) {
			update_option( self::IMPORT, array( 'status' => 'running', 'offset' => 0, 'seen' => 0, 'made' => 0, 'skipped' => 0, 'finished' => '' ), false );
			KP_Spm_Audit::log( 'spm_crm_import', 'option', 0, null, array( 'start' => 1 ) );
			self::enqueue();
		}
		wp_safe_redirect( KP_Spm::url( array( 'tab' => 'crm', 'kp_saved' => 1 ) ) );
		exit;
	}

	private static function enqueue() {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::IMPORT_HOOK, array(), 'koushaplus' );
		} else {
			wp_schedule_single_event( time() + 1, self::IMPORT_HOOK );
		}
	}

	/** One batch of referred customers → leads (no events, no points; re-running creates nothing twice). */
	public static function import_batch() {
		global $wpdb;
		$s = self::import_state();
		if ( 'running' !== $s['status'] ) {
			return;
		}
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::IMPORT ) ) ) {
			return;
		}
		$ids = get_users( array( 'meta_key' => KP_Marketer::REF, 'orderby' => 'ID', 'order' => 'ASC', 'number' => self::IMPORT_BATCH, 'offset' => (int) $s['offset'], 'fields' => 'ID' ) ); // phpcs:ignore
		foreach ( $ids as $cid ) {
			$s['made']    += self::import_customer( (int) $cid ) ? 1 : 0;
			$s['seen']++;
		}
		$s['offset']  += count( $ids );
		$s['skipped']  = $s['seen'] - $s['made'];
		if ( count( $ids ) < self::IMPORT_BATCH ) {
			$s['status']   = 'done';
			$s['finished'] = current_time( 'mysql' );
		}
		update_option( self::IMPORT, $s, false );
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::IMPORT ) );
		if ( 'running' === $s['status'] ) {
			self::enqueue();
		}
	}

	/** Lead for one referred customer: «خریدار» if a non-void order commission exists. */
	public static function import_customer( $cid ) {
		global $wpdb;
		$mid = KP_Marketer::marketer_of( $cid );
		if ( ! $mid || ! KP_Marketer::is_marketer( $mid ) || self::by_user( $cid ) ) {
			return false;
		}
		$bought = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . KP_Marketer::table() . " WHERE customer_id = %d AND kind = 'order' AND status <> 'void'", $cid ) ); // phpcs:ignore
		$st     = KP_Account::store( $cid );
		$u      = get_userdata( $cid );
		$r      = self::create( $mid, array(
			'mobile'       => self::customer_mobile( $cid ),
			'store_name'   => $st['name'],
			'city'         => $st['city'],
			'contact_name' => $u ? trim( $u->first_name . ' ' . $u->last_name ) : '',
			'status'       => $bought ? 'buyer' : 'new',
			'created_at'   => (string) get_user_meta( $cid, KP_Marketer::REF . '_at', true ),
		), 'import', $cid );
		if ( is_wp_error( $r ) && 'kp_crm_mine' === $r->get_error_code() ) {
			$have = self::get( (int) $r->get_error_data() );
			if ( $have && ! (int) $have->user_id ) { // the marketer had added this shop by hand before it signed up
				self::touch( $have->id, array( 'user_id' => (int) $cid ) );
				self::note( $have->id, 'system', __( 'حساب مشتری به این سرنخ وصل شد.', 'koushaplus' ), 'linked', 0 );
				return true;
			}
		}
		return ! is_wp_error( $r );
	}
}
