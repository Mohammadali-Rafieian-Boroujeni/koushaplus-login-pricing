<?php
defined( 'ABSPATH' ) || exit;

/**
 * دفتر امتیاز — append-only points ledger (kp_points). Points are not money (D2/D4).
 *
 *  - Every row has a UNIQUE ref («ev:{event id}:{rule}», «rev:{ref}», «adj:{token}») and is written
 *    with INSERT IGNORE, so a hook that fires twice or a double form submit never doubles points.
 *  - Rows are never edited or deleted. A cancelled / refunded sale gets negative rows that take back
 *    exactly what its sale event earned («rev:» + original ref).
 *  - Manual adjustment: capability kp_spm_adjust_points, nonce, a reason of 5+ characters, audit log.
 *  - Each row also bumps kp_stats_daily.points of its day (rebuild sums this table).
 *  - Off when KP_Spm::on( 'points' ) is false: nothing is awarded; balances stay readable.
 * Pure helpers (adjustment validation, refs) are unit-tested.
 */
class KP_Spm_Points {

	public static function table() {
		return KP_Spm_Schema::table( 'kp_points' );
	}

	/* ---------- pure helpers (unit-tested) ---------- */

	/** Manual adjustment: non-zero, within ±MAX_POINTS, reason of at least 5 characters. */
	public static function valid_adjustment( $points, $reason ) {
		$p = (int) $points;
		return 0 !== $p && abs( $p ) <= KP_Spm_Rules::MAX_POINTS && mb_strlen( trim( (string) $reason ) ) >= 5;
	}

	public static function event_ref( $event_id, $rule ) {
		return 'ev:' . (int) $event_id . ':' . $rule;
	}

	/** Reversal ref of an original ref, capped to the column. */
	public static function reversal_ref( $ref ) {
		return substr( 'rev:' . $ref, 0, 120 );
	}

	/** Adjustment form token → ref (only [a-z0-9-], so a forged token cannot collide with ev: / rev: refs). */
	public static function adjust_ref( $token ) {
		$t = preg_replace( '/[^a-z0-9\-]/', '', strtolower( (string) $token ) );
		return strlen( $t ) >= 16 ? 'adj:' . substr( $t, 0, 64 ) : '';
	}

	/* ---------- storage ---------- */

	/**
	 * Append one row. Returns the new ID, or 0 for a duplicate ref / zero points / no user.
	 * $a: event_id, reason, approved_by, at (Y-m-d H:i:s).
	 */
	public static function add( $uid, $points, $rule, $ref, array $a = array() ) {
		global $wpdb;
		$uid    = (int) $uid;
		$points = (int) $points;
		$ref    = substr( (string) $ref, 0, 120 );
		if ( ! $uid || 0 === $points || '' === $ref ) {
			return 0;
		}
		$at = ! empty( $a['at'] ) ? (string) $a['at'] : current_time( 'mysql' );
		$n  = $wpdb->query( $wpdb->prepare( // phpcs:ignore
			'INSERT IGNORE INTO ' . self::table() . ' (user_id, points, rule, event_id, ref, reason, approved_by, created_by, created_at) VALUES (%d, %d, %s, %d, %s, %s, %d, %d, %s)',
			$uid,
			$points,
			sanitize_key( $rule ),
			isset( $a['event_id'] ) ? (int) $a['event_id'] : 0,
			$ref,
			isset( $a['reason'] ) ? sanitize_text_field( mb_substr( (string) $a['reason'], 0, 255 ) ) : '',
			isset( $a['approved_by'] ) ? (int) $a['approved_by'] : 0,
			get_current_user_id(),
			$at
		) );
		if ( 1 !== (int) $n ) {
			return 0;
		}
		$id = (int) $wpdb->insert_id;
		KP_Spm_Stats::apply( $uid, substr( $at, 0, 10 ), array( 'points' => $points ) );
		do_action( 'kp_spm_points_added', $id, $uid, $points, $rule );
		return $id;
	}

	/** Positive points of one rule for a marketer over [from, to] (days, inclusive). */
	public static function used( $uid, $rule, $from, $to ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(points),0) FROM ' . self::table() . ' WHERE user_id = %d AND rule = %s AND points > 0 AND created_at >= %s AND created_at < %s', $uid, $rule, $from . ' 00:00:00', gmdate( 'Y-m-d', strtotime( $to ) + DAY_IN_SECONDS ) . ' 00:00:00' ) ); // phpcs:ignore
	}

	public static function balance( $uid ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(points),0) FROM ' . self::table() . ' WHERE user_id = %d', $uid ) ); // phpcs:ignore
	}

	/** Latest rows for one marketer (or everyone with 0). */
	public static function history( $uid = 0, $limit = 50 ) {
		global $wpdb;
		$limit = max( 1, min( 500, (int) $limit ) );
		if ( $uid ) {
			return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE user_id = %d ORDER BY id DESC LIMIT %d', $uid, $limit ) ); // phpcs:ignore
		}
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' ORDER BY id DESC LIMIT %d', $limit ) ); // phpcs:ignore
	}

	/** Points per rule over [from, to]: array( rule => array( n, s ) ). */
	public static function by_rule( $from, $to ) {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT rule, COUNT(*) n, SUM(points) s FROM ' . self::table() . ' WHERE created_at >= %s AND created_at < %s GROUP BY rule', $from . ' 00:00:00', gmdate( 'Y-m-d', strtotime( $to ) + DAY_IN_SECONDS ) . ' 00:00:00' ) ) as $r ) { // phpcs:ignore
			$out[ $r->rule ] = array( 'n' => (int) $r->n, 's' => (int) $r->s );
		}
		return $out;
	}

	/* ---------- awarding ---------- */

	public static function init() {
		add_action( 'admin_post_kp_spm_points_adjust', array( __CLASS__, 'handle_adjust' ) );
		add_action( 'admin_post_kp_spm_rules', array( __CLASS__, 'handle_rules' ) );
		if ( ! KP_Spm::on( 'points' ) ) {
			return;
		}
		add_action( 'kp_spm_event', array( __CLASS__, 'on_event' ), 10, 4 );
	}

	/** A new event was written (never fires for duplicates). */
	public static function on_event( $event_id, $uid, $event, $a ) {
		global $wpdb;
		$a = (array) $a;
		if ( ! KP_Spm::on( 'points' ) || ! KP_Spm_Rules::scoring_source( isset( $a['source'] ) ? $a['source'] : 'auto' ) ) {
			return;
		}
		$at = ! empty( $a['at'] ) ? (string) $a['at'] : current_time( 'mysql' );
		if ( 'sale_reversed' === $event ) {
			self::reverse_order( isset( $a['subject_id'] ) ? (int) $a['subject_id'] : 0, $event_id, $at, isset( $a['meta']['reverses'] ) ? (string) $a['meta']['reverses'] : '' );
			return;
		}
		if ( 'customer_new' === $event && '' === (string) get_user_meta( isset( $a['subject_id'] ) ? (int) $a['subject_id'] : 0, 'kp_mobile', true ) ) {
			return; // only customers with a verified mobile earn points
		}
		$rules = KP_Spm_Rules::all();
		$list  = KP_Spm_Rules::points_for( $rules, $event, isset( $a['outcome'] ) ? (string) $a['outcome'] : '', isset( $a['amount'] ) ? $a['amount'] : 0 );
		if ( ! $list ) {
			return;
		}
		$day  = substr( $at, 0, 10 );
		$lock = 'kp_spm_pts_' . (int) $uid; // caps are read-then-write: one award per marketer at a time
		$got  = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) );
		foreach ( $list as $item ) {
			list( $rule, $p ) = $item;
			$r  = $rules[ $rule ];
			$ud = $r['daily'] ? self::used( $uid, $rule, $day, $day ) : 0;
			$um = $r['monthly'] ? self::used( $uid, $rule, KP_Spm_Rules::jalali_month_start( $day ), $day ) : 0;
			$p  = KP_Spm_Rules::capped( $p, $ud, $um, $r['daily'], $r['monthly'] );
			if ( $p > 0 ) {
				self::add( $uid, $p, $rule, self::event_ref( $event_id, $rule ), array( 'event_id' => $event_id, 'at' => $at, 'reason' => KP_Spm_Events::label( $event ) ) );
			}
		}
		if ( $got ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/** Take back exactly what the order's sale event earned. Returns rows written. */
	public static function reverse_order( $order_id, $event_id, $at, $sale_key = '' ) {
		global $wpdb;
		// $sale_key: the exact sale event to reverse (invoices are versioned); orders use their order ID.
		$sale = '' !== $sale_key ? KP_Spm_Events::by_key( $sale_key ) : ( $order_id ? KP_Spm_Events::by_key( KP_Spm_Events::key( 'sale_success', $order_id ) ) : null );
		if ( ! $sale ) {
			return 0;
		}
		$n = 0;
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE event_id = %d AND points > 0', $sale->id ) ) as $row ) { // phpcs:ignore
			$n += self::add( $row->user_id, -(int) $row->points, 'reversal', self::reversal_ref( $row->ref ), array( 'event_id' => $event_id, 'at' => $at, 'reason' => KP_Spm_Rules::label( $row->rule ) . ' — #' . (int) $order_id ) ) ? 1 : 0;
		}
		return $n;
	}

	/* ---------- admin actions ---------- */

	public static function handle_adjust() {
		if ( ! current_user_can( KP_Spm::CAP_POINTS ) ) {
			wp_die( esc_html__( 'دسترسی ندارید.', 'koushaplus' ) );
		}
		$uid = isset( $_POST['user'] ) ? absint( $_POST['user'] ) : 0;
		check_admin_referer( 'kp_spm_points_adjust_' . $uid );
		$pts    = isset( $_POST['points'] ) ? (int) $_POST['points'] : 0;
		$reason = isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : '';
		$ref    = self::adjust_ref( isset( $_POST['token'] ) ? sanitize_key( wp_unslash( $_POST['token'] ) ) : '' );
		$back   = array( 'tab' => 'profile', 'user' => $uid );
		if ( ! KP_Marketer::is_marketer( $uid ) || ! self::valid_adjustment( $pts, $reason ) || '' === $ref ) {
			wp_safe_redirect( KP_Spm::url( $back + array( 'kp_err' => 'points' ) ) );
			exit;
		}
		$id = self::add( $uid, $pts, 'manual', $ref, array( 'reason' => $reason, 'approved_by' => get_current_user_id() ) );
		if ( $id ) {
			KP_Spm_Audit::log( 'spm_points_adjust', 'user', $uid, null, array( 'points' => $pts, 'row' => $id ), $reason );
		}
		wp_safe_redirect( KP_Spm::url( $back + array( 'kp_saved' => 1 ) ) );
		exit;
	}

	/** Save rules + levels (one form on the «امتیاز و سطح» tab). */
	public static function handle_rules() {
		if ( ! current_user_can( KP_Spm::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'دسترسی ندارید.', 'koushaplus' ) );
		}
		check_admin_referer( 'kp_spm_rules' );
		$before = array( 'rules' => KP_Spm_Rules::all(), 'levels' => KP_Spm_Levels::all() );
		$after  = array(
			'rules'  => KP_Spm_Rules::sanitize( isset( $_POST['kp_rules'] ) ? wp_unslash( $_POST['kp_rules'] ) : array() ), // phpcs:ignore -- whitelisted and clamped in sanitize()
			'levels' => KP_Spm_Levels::sanitize( isset( $_POST['kp_levels'] ) ? wp_unslash( $_POST['kp_levels'] ) : array() ), // phpcs:ignore -- whitelisted and clamped in sanitize()
		);
		update_option( KP_Spm_Rules::OPT, $after['rules'] );
		update_option( KP_Spm_Levels::OPT, $after['levels'] );
		if ( $after !== $before ) {
			KP_Spm_Audit::log( 'spm_rules', 'option', 0, $before, $after );
		}
		wp_safe_redirect( KP_Spm::url( array( 'tab' => 'points', 'kp_saved' => 1 ) ) );
		exit;
	}

	/* ---------- admin tab «امتیاز و سطح» ---------- */

	public static function render_admin() {
		if ( ! current_user_can( KP_Spm::CAP_VIEW ) ) {
			return;
		}
		$can    = current_user_can( KP_Spm::CAP_MANAGE );
		$rules  = KP_Spm_Rules::all();
		$lv     = KP_Spm_Levels::all();
		$today  = current_time( 'Y-m-d' );
		$from   = gmdate( 'Y-m-d', strtotime( $today ) - 29 * DAY_IN_SECONDS );
		$by     = self::by_rule( $from, $today );
		$dist   = KP_Spm_Levels::distribution();
		$given  = array_sum( array_map( function ( $x ) { return max( 0, $x['s'] ); }, $by ) );
		$back   = isset( $by['reversal'] ) ? -$by['reversal']['s'] : 0;
		?>
		<?php foreach ( array( 'points' => __( 'امتیازدهی خاموش است؛ امتیاز تازه‌ای داده نمی‌شود (مانده‌ها می‌مانند).', 'koushaplus' ), 'levels' => __( 'سطح‌بندی خاموش است؛ سطح‌ها ارزیابی نمی‌شوند.', 'koushaplus' ) ) as $f => $msg ) : ?>
			<?php if ( ! KP_Spm::on( $f ) ) : ?><div class="notice notice-warning inline"><p><?php echo esc_html( $msg ); ?></p></div><?php endif; ?>
		<?php endforeach; ?>
		<section class="kp-hub-grid kp-spm-kpis" style="margin-top:14px">
			<div class="kp-hub-card kp-hub-card--ok"><span class="kp-hub-card__label"><?php esc_html_e( 'امتیاز داده‌شده', 'koushaplus' ); ?></span><b class="kp-hub-card__value"><?php echo esc_html( KP_Jalali::fa( $given ) ); ?></b><span class="kp-hub-card__sub"><?php esc_html_e( '۳۰ روز اخیر', 'koushaplus' ); ?></span></div>
			<div class="kp-hub-card kp-hub-card--warn"><span class="kp-hub-card__label"><?php esc_html_e( 'امتیاز برگشتی', 'koushaplus' ); ?></span><b class="kp-hub-card__value"><?php echo esc_html( KP_Jalali::fa( $back ) ); ?></b><span class="kp-hub-card__sub"><?php esc_html_e( 'لغو / بازپرداخت پس از تکمیل', 'koushaplus' ); ?></span></div>
			<?php foreach ( $lv['levels'] as $l ) : ?>
				<div class="kp-hub-card"><span class="kp-hub-card__label"><?php echo esc_html( sprintf( /* translators: %s: level name */ __( 'سطح %s', 'koushaplus' ), $l['name'] ) ); ?></span><b class="kp-hub-card__value"><?php echo esc_html( KP_Jalali::fa( isset( $dist[ $l['key'] ] ) ? $dist[ $l['key'] ] : 0 ) ); ?></b><span class="kp-hub-card__sub"><?php esc_html_e( 'بازاریاب', 'koushaplus' ); ?></span></div>
			<?php endforeach; ?>
		</section>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="kp_spm_rules">
			<?php wp_nonce_field( 'kp_spm_rules' ); ?>
			<div class="kp-hub-panel" style="margin-top:14px">
				<h2><?php esc_html_e( 'قوانین امتیازدهی', 'koushaplus' ); ?></h2>
				<p class="description"><?php esc_html_e( 'امتیاز فقط از رویدادهای تأییدشده داده می‌شود و هر رویداد یک بار شمرده می‌شود. سوابق گذشته امتیاز نمی‌گیرند. سقف صفر یعنی بدون سقف؛ سقف ماهانه بر پایهٔ ماه شمسی است. لغو یا بازپرداخت پس از تکمیل، امتیاز همان فروش را برمی‌گرداند.', 'koushaplus' ); ?></p>
				<div class="kp-spm-scroll">
					<table class="widefat striped kp-spm-table">
						<thead><tr><th><?php esc_html_e( 'قانون', 'koushaplus' ); ?></th><th><?php esc_html_e( 'روشن', 'koushaplus' ); ?></th><th><?php esc_html_e( 'امتیاز', 'koushaplus' ); ?></th><th><?php esc_html_e( 'سقف روزانه', 'koushaplus' ); ?></th><th><?php esc_html_e( 'سقف ماهانه', 'koushaplus' ); ?></th><th><?php esc_html_e( '۳۰ روز اخیر', 'koushaplus' ); ?></th></tr></thead>
						<tbody>
						<?php foreach ( KP_Spm_Rules::catalog() as $k => $c ) : $r = $rules[ $k ]; ?>
							<tr>
								<td><?php echo esc_html( $c[0] ); ?>
									<?php if ( isset( $r['unit'] ) ) : ?><br><label><small><?php esc_html_e( 'یک واحد = مبلغ', 'koushaplus' ); ?></small> <input type="number" min="1" step="1" name="kp_rules[<?php echo esc_attr( $k ); ?>][unit]" value="<?php echo esc_attr( $r['unit'] ); ?>" <?php disabled( ! $can ); ?> style="width:9em" dir="ltr"></label><?php endif; ?></td>
								<td><input type="checkbox" name="kp_rules[<?php echo esc_attr( $k ); ?>][on]" value="1" <?php checked( $r['on'] ); ?> <?php disabled( ! $can ); ?>></td>
								<td><input type="number" min="0" max="<?php echo (int) KP_Spm_Rules::MAX_POINTS; ?>" name="kp_rules[<?php echo esc_attr( $k ); ?>][points]" value="<?php echo esc_attr( $r['points'] ); ?>" <?php disabled( ! $can ); ?> style="width:6em" dir="ltr"></td>
								<td><input type="number" min="0" name="kp_rules[<?php echo esc_attr( $k ); ?>][daily]" value="<?php echo esc_attr( $r['daily'] ); ?>" <?php disabled( ! $can ); ?> style="width:6em" dir="ltr"></td>
								<td><input type="number" min="0" name="kp_rules[<?php echo esc_attr( $k ); ?>][monthly]" value="<?php echo esc_attr( $r['monthly'] ); ?>" <?php disabled( ! $can ); ?> style="width:6em" dir="ltr"></td>
								<td><?php echo esc_html( KP_Jalali::fa( isset( $by[ $k ] ) ? $by[ $k ]['s'] : 0 ) ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			</div>
			<?php KP_Spm_Levels::render_config( $lv, $can ); ?>
			<?php if ( $can ) : ?>
				<?php submit_button( __( 'ذخیرهٔ قوانین و سطح‌ها', 'koushaplus' ) ); ?>
			<?php else : ?>
				<p class="description"><?php esc_html_e( 'تغییر قوانین فقط برای مدیر کل است.', 'koushaplus' ); ?></p>
			<?php endif; ?>
		</form>

		<?php if ( $can ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:-6px 0 14px">
				<input type="hidden" name="action" value="kp_spm_levels_run">
				<?php wp_nonce_field( 'kp_spm_levels_run' ); ?>
				<button class="button" <?php disabled( ! KP_Spm::on( 'levels' ) ); ?>><?php esc_html_e( 'ارزیابی سطح‌ها همین حالا', 'koushaplus' ); ?></button>
				<span class="description"><?php esc_html_e( 'به‌طور خودکار هر شب انجام می‌شود.', 'koushaplus' ); ?></span>
			</form>
		<?php endif; ?>

		<div class="kp-hub-panel">
			<h2><?php esc_html_e( 'آخرین ردیف‌های دفتر امتیاز', 'koushaplus' ); ?></h2>
			<?php self::render_rows( self::history( 0, 100 ), true ); ?>
		</div>
		<?php
	}

	/** Ledger rows table (escaped). */
	public static function render_rows( array $rows, $with_user = false ) {
		?>
		<div class="kp-spm-scroll">
			<table class="widefat striped kp-spm-table">
				<thead><tr><th><?php esc_html_e( 'زمان', 'koushaplus' ); ?></th><?php if ( $with_user ) : ?><th><?php esc_html_e( 'بازاریاب', 'koushaplus' ); ?></th><?php endif; ?><th><?php esc_html_e( 'قانون', 'koushaplus' ); ?></th><th><?php esc_html_e( 'امتیاز', 'koushaplus' ); ?></th><th><?php esc_html_e( 'توضیح', 'koushaplus' ); ?></th><th><?php esc_html_e( 'ثبت / تأیید', 'koushaplus' ); ?></th></tr></thead>
				<tbody>
				<?php if ( ! $rows ) : ?><tr><td colspan="<?php echo $with_user ? 6 : 5; ?>"><?php esc_html_e( 'هنوز امتیازی ثبت نشده.', 'koushaplus' ); ?></td></tr><?php endif; ?>
				<?php foreach ( $rows as $x ) : ?>
					<tr>
						<td><?php echo esc_html( KP_Jalali::from_ymd( substr( $x->created_at, 0, 10 ) ) . ' ' . substr( $x->created_at, 11, 5 ) ); ?></td>
						<?php if ( $with_user ) : ?><td><a href="<?php echo esc_url( KP_Spm::url( array( 'tab' => 'profile', 'user' => (int) $x->user_id ) ) ); ?>"><?php echo esc_html( KP_Marketer::name_of( $x->user_id ) ); ?></a></td><?php endif; ?>
						<td><?php echo esc_html( KP_Spm_Rules::label( $x->rule ) ); ?></td>
						<td dir="ltr" class="<?php echo (int) $x->points < 0 ? 'kp-spm-neg' : 'kp-spm-pos'; ?>"><?php echo esc_html( KP_Jalali::fa( ( (int) $x->points > 0 ? '+' : '' ) . (int) $x->points ) ); ?></td>
						<td><?php echo esc_html( $x->reason ); ?></td>
						<td><?php echo (int) $x->approved_by ? esc_html( KP_Marketer::name_of( $x->approved_by ) ) : esc_html__( 'خودکار', 'koushaplus' ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}
}
