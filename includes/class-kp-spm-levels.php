<?php
defined( 'ABSPATH' ) || exit;

/**
 * سطح‌بندی — تازه‌وارد، برنزی، نقره‌ای، طلایی، الماسی. Motivational only (D4): no effect on commission.
 *
 *  - Each level has combined conditions over a 30-day window: points, sales, active days and
 *    conversion, met for N consecutive 30-day windows («months»). Stored in option kp_spm_levels.
 *  - Nightly (kp_spm_daily_run): promotion is immediate when the conditions are met. Demotion only
 *    at the first run of each Jalali month (checkpoint), after «demote_after» checkpoints in a row
 *    below the current level, and one level at a time.
 *  - Current level in user meta (kp_spm_level, _at, _below); history as level_change events
 *    (they do not count as activity). A manager can set a level with a reason (kp_spm_manage,
 *    nonce, audit).
 * Pure helpers (sanitize, qualifies, target, decide, missing) are unit-tested.
 */
class KP_Spm_Levels {

	const OPT        = 'kp_spm_levels';
	const MONTH_OPT  = 'kp_spm_levels_month';
	const META       = 'kp_spm_level';
	const META_AT    = 'kp_spm_level_at';
	const META_BELOW = 'kp_spm_level_below';
	const BLOCK      = 30;
	const MAX_RATE   = 50; // same ceiling as a marketer's personal rate

	public static function keys() {
		return array( 'rookie', 'bronze', 'silver', 'gold', 'diamond' );
	}

	/* ---------- pure helpers (unit-tested) ---------- */

	public static function defaults() {
		$l = array(
			array( 'key' => 'rookie', 'name' => __( 'تازه‌وارد', 'koushaplus' ), 'points' => 0, 'sales' => 0, 'active' => 0, 'conv' => 0, 'months' => 1 ),
			array( 'key' => 'bronze', 'name' => __( 'برنزی', 'koushaplus' ), 'points' => 50, 'sales' => 0, 'active' => 4, 'conv' => 0, 'months' => 1 ),
			array( 'key' => 'silver', 'name' => __( 'نقره‌ای', 'koushaplus' ), 'points' => 150, 'sales' => 0, 'active' => 8, 'conv' => 0, 'months' => 1 ),
			array( 'key' => 'gold', 'name' => __( 'طلایی', 'koushaplus' ), 'points' => 400, 'sales' => 0, 'active' => 12, 'conv' => 20, 'months' => 2 ),
			array( 'key' => 'diamond', 'name' => __( 'الماسی', 'koushaplus' ), 'points' => 1000, 'sales' => 0, 'active' => 16, 'conv' => 30, 'months' => 3 ),
		);
		foreach ( $l as $i => $x ) {
			$l[ $i ]['rate'] = '';
		}
		return array( 'demote_after' => 2, 'rate_on' => 0, 'levels' => $l );
	}

	/**
	 * Fixed keys in fixed order; names trimmed to 30 characters (empty → default); points 0…10^7,
	 * sales 0…10^13, active days 0…30, conversion 0…100, months 1…12, demote_after 1…12.
	 * The first level is the base level: its conditions are always 0.
	 */
	public static function sanitize( $in ) {
		$in  = is_array( $in ) ? $in : array();
		$d   = self::defaults();
		$src = isset( $in['levels'] ) && is_array( $in['levels'] ) ? $in['levels'] : array();
		$out = array( 'demote_after' => max( 1, min( 12, (int) ( isset( $in['demote_after'] ) ? $in['demote_after'] : $d['demote_after'] ) ) ), 'rate_on' => empty( $in['rate_on'] ) ? 0 : 1, 'levels' => array() );
		foreach ( $d['levels'] as $i => $def ) {
			$v    = isset( $src[ $i ] ) && is_array( $src[ $i ] ) ? $src[ $i ] : array();
			$name = isset( $v['name'] ) && is_scalar( $v['name'] ) ? trim( preg_replace( '/[\x00-\x1F<>"]/u', '', (string) $v['name'] ) ) : '';
			$lvl  = array(
				'key'    => $def['key'],
				'name'   => '' !== $name ? mb_substr( $name, 0, 30 ) : $def['name'],
				'points' => max( 0, min( 10000000, (int) ( isset( $v['points'] ) ? $v['points'] : $def['points'] ) ) ),
				'sales'  => max( 0.0, min( 1e13, round( (float) ( isset( $v['sales'] ) ? $v['sales'] : $def['sales'] ), 2 ) ) ),
				'active' => max( 0, min( self::BLOCK, (int) ( isset( $v['active'] ) ? $v['active'] : $def['active'] ) ) ),
				'conv'   => max( 0.0, min( 100.0, round( (float) ( isset( $v['conv'] ) ? $v['conv'] : $def['conv'] ), 1 ) ) ),
				'months' => max( 1, min( 12, (int) ( isset( $v['months'] ) ? $v['months'] : $def['months'] ) ) ),
				'rate'   => self::clean_rate( isset( $v['rate'] ) ? $v['rate'] : '' ),
			);
			if ( 0 === $i ) {
				$lvl = array_merge( $lvl, array( 'points' => 0, 'sales' => 0.0, 'active' => 0, 'conv' => 0.0, 'months' => 1 ) );
			}
			$out['levels'][] = $lvl;
		}
		return $out;
	}

	/** Commission % of a level: '' (= not set, use the default) or 0…MAX_RATE with 3 decimals. */
	public static function clean_rate( $v ) {
		if ( ! is_scalar( $v ) ) {
			return '';
		}
		$v = trim( str_replace( array( '٫', ',', '/' ), '.', KP_Auth::normalize_digits( (string) $v ) ) );
		if ( '' === $v || ! is_numeric( $v ) ) {
			return '';
		}
		return (string) round( max( 0.0, min( self::MAX_RATE, (float) $v ) ), 3 );
	}

	/** Commission % for level index $idx under config $lv: '' when level rates are off or unset. */
	public static function level_rate( array $lv, $idx ) {
		if ( empty( $lv['rate_on'] ) || ! isset( $lv['levels'][ $idx ] ) ) {
			return '';
		}
		return (string) $lv['levels'][ $idx ]['rate'];
	}

	/** Conversion of one window (first purchases ÷ new customers, %), null without new customers. */
	public static function conv_of( array $m ) {
		$n = isset( $m['new_customers'] ) ? (float) $m['new_customers'] : 0.0;
		return $n > 0 ? round( ( isset( $m['first_orders'] ) ? (float) $m['first_orders'] : 0.0 ) / $n * 100, 1 ) : null;
	}

	/** Unmet conditions of $lvl for window $m: list of array( field, have, need ). Empty = qualifies. */
	public static function missing( array $m, array $lvl ) {
		$have = array(
			'points' => isset( $m['points'] ) ? (float) $m['points'] : 0.0,
			'sales'  => isset( $m['sales'] ) ? (float) $m['sales'] : 0.0,
			'active' => isset( $m['active_days'] ) ? (float) $m['active_days'] : 0.0,
			'conv'   => self::conv_of( $m ),
		);
		$out = array();
		foreach ( array( 'points', 'sales', 'active', 'conv' ) as $f ) {
			$need = (float) $lvl[ $f ];
			if ( $need > 0 && ( null === $have[ $f ] || $have[ $f ] < $need ) ) {
				$out[] = array( $f, null === $have[ $f ] ? 0.0 : $have[ $f ], $need );
			}
		}
		return $out;
	}

	public static function qualifies( array $m, array $lvl ) {
		return ! self::missing( $m, $lvl );
	}

	/** Highest level index whose conditions hold in its last «months» windows ($windows newest first). */
	public static function target( array $windows, array $levels ) {
		for ( $i = count( $levels ) - 1; $i > 0; $i-- ) {
			$need = (int) $levels[ $i ]['months'];
			if ( count( $windows ) < $need ) {
				continue;
			}
			$ok = true;
			for ( $w = 0; $w < $need; $w++ ) {
				if ( ! self::qualifies( $windows[ $w ], $levels[ $i ] ) ) {
					$ok = false;
					break;
				}
			}
			if ( $ok ) {
				return $i;
			}
		}
		return 0;
	}

	/**
	 * New level index and «below» counter. Promotion is immediate; without a checkpoint nothing else
	 * changes; at a checkpoint, being below counts up and demotes one level after $demote_after in a row.
	 */
	public static function decide( $cur, $target, $below, $demote_after, $checkpoint ) {
		if ( $target > $cur ) {
			return array( $target, 0 );
		}
		if ( ! $checkpoint ) {
			return array( $cur, $below );
		}
		if ( $target >= $cur ) {
			return array( $cur, 0 );
		}
		return $below + 1 >= $demote_after ? array( $cur - 1, 0 ) : array( $cur, $below + 1 );
	}

	/** Jalali «Y-m» of a Gregorian day (the demotion checkpoint key). */
	public static function month_key( $ymd ) {
		$t = strtotime( $ymd );
		list( $jy, $jm ) = KP_Jalali::gregorian_to_jalali( (int) gmdate( 'Y', $t ), (int) gmdate( 'n', $t ), (int) gmdate( 'j', $t ) );
		return sprintf( '%04d-%02d', $jy, $jm );
	}

	/** 30-day windows ending on $today, newest first: list of array( from, to ). */
	public static function windows( $today, $n ) {
		$out = array();
		$t   = strtotime( $today );
		for ( $i = 0; $i < $n; $i++ ) {
			$out[] = array( gmdate( 'Y-m-d', $t - ( self::BLOCK * ( $i + 1 ) - 1 ) * DAY_IN_SECONDS ), gmdate( 'Y-m-d', $t - self::BLOCK * $i * DAY_IN_SECONDS ) );
		}
		return $out;
	}

	/* ---------- storage ---------- */

	public static function all() {
		$s = get_option( self::OPT, array() );
		return is_array( $s ) && $s ? self::sanitize( $s ) : self::defaults();
	}

	public static function index_of( $key ) {
		$i = array_search( (string) $key, self::keys(), true );
		return false === $i ? 0 : (int) $i;
	}

	/** Current level index of a marketer (no level yet → base level). */
	public static function current( $uid ) {
		return self::index_of( get_user_meta( $uid, self::META, true ) );
	}

	public static function name( $idx, $lv = null ) {
		$lv = $lv ? $lv : self::all();
		return isset( $lv['levels'][ $idx ] ) ? $lv['levels'][ $idx ]['name'] : '';
	}

	/** Commission % the marketer's current level gives ('' = none: switched off, levels off or not set). */
	public static function rate_for( $uid ) {
		if ( ! KP_Spm::on( 'levels' ) ) {
			return '';
		}
		return self::level_rate( self::all(), self::current( $uid ) );
	}

	/** Marketers per level key. */
	public static function distribution() {
		$out = array_fill_keys( self::keys(), 0 );
		$ids = array_map( function ( $u ) { return (int) $u->ID; }, KP_Marketer::marketers() );
		if ( $ids ) {
			update_meta_cache( 'user', $ids );
		}
		foreach ( $ids as $id ) {
			$out[ self::keys()[ self::current( $id ) ] ]++;
		}
		return $out;
	}

	/** Change a level; history as a level_change event. $source: system | admin. */
	public static function set_level( $uid, $idx, $source = 'system', $reason = '' ) {
		$from = self::current( $uid );
		$keys = self::keys();
		$idx  = max( 0, min( count( $keys ) - 1, (int) $idx ) );
		$had  = '' !== (string) get_user_meta( $uid, self::META, true );
		if ( $had && $from === $idx ) {
			return false;
		}
		$now = current_time( 'mysql' );
		update_user_meta( $uid, self::META, $keys[ $idx ] );
		update_user_meta( $uid, self::META_AT, $now );
		update_user_meta( $uid, self::META_BELOW, 0 );
		if ( $had || $idx > 0 ) {
			KP_Spm_Events::record( $uid, 'level_change', array(
				'subject_type' => 'level',
				'outcome'      => 'admin' === $source ? 'admin' : ( $idx > $from ? 'up' : 'down' ),
				'source'       => 'admin' === $source ? 'admin' : 'system',
				'meta'         => array( 'from' => $keys[ $from ], 'to' => $keys[ $idx ], 'reason' => $reason ),
				'dedupe'       => KP_Spm_Events::key( 'level_change', $uid, 'admin' === $source ? $now : substr( $now, 0, 10 ), $keys[ $idx ] ),
			) );
		}
		do_action( 'kp_spm_level_changed', $uid, $keys[ $from ], $keys[ $idx ], $source );
		return true;
	}

	/** Stats of the 30-day windows for everyone: list (newest first) of array( uid => fields ). */
	public static function window_stats( $today, $n ) {
		$out = array();
		foreach ( self::windows( $today, $n ) as $w ) {
			$out[] = KP_Spm_Stats::by_user( $w[0], $w[1] );
		}
		return $out;
	}

	/** Nightly evaluation. Returns the number of changes. */
	public static function daily( $force = false ) {
		if ( ! $force && ! KP_Spm::on( 'levels' ) ) {
			return 0;
		}
		$lv     = self::all();
		$today  = current_time( 'Y-m-d' );
		$n      = max( array_map( function ( $l ) { return (int) $l['months']; }, $lv['levels'] ) );
		$stats  = self::window_stats( $today, $n );
		$key    = self::month_key( $today );
		$check  = get_option( self::MONTH_OPT ) !== $key;
		$users  = KP_Marketer::marketers();
		$ids    = array_map( function ( $u ) { return (int) $u->ID; }, $users );
		$change = 0;
		if ( $ids ) {
			update_meta_cache( 'user', $ids );
		}
		foreach ( $ids as $uid ) {
			$win = array();
			foreach ( $stats as $s ) {
				$win[] = isset( $s[ $uid ] ) ? $s[ $uid ] : array();
			}
			$cur   = self::current( $uid );
			$below = (int) get_user_meta( $uid, self::META_BELOW, true );
			list( $new, $b2 ) = self::decide( $cur, self::target( $win, $lv['levels'] ), $below, $lv['demote_after'], $check );
			if ( $new !== $cur || '' === (string) get_user_meta( $uid, self::META, true ) ) {
				$change += self::set_level( $uid, $new, 'system' ) && $new !== $cur ? 1 : 0;
			} elseif ( $b2 !== $below ) {
				update_user_meta( $uid, self::META_BELOW, $b2 );
			}
		}
		if ( $check ) {
			update_option( self::MONTH_OPT, $key, false );
		}
		return $change;
	}

	/* ---------- hooks + admin ---------- */

	public static function init() {
		add_action( 'admin_post_kp_spm_level_set', array( __CLASS__, 'handle_set' ) );
		add_action( 'admin_post_kp_spm_levels_run', array( __CLASS__, 'handle_run' ) );
		if ( KP_Spm::on( 'levels' ) ) {
			add_action( 'kp_spm_daily_run', array( __CLASS__, 'daily' ), 20 );
		}
	}

	public static function handle_set() {
		if ( ! current_user_can( KP_Spm::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'دسترسی ندارید.', 'koushaplus' ) );
		}
		$uid = isset( $_POST['user'] ) ? absint( $_POST['user'] ) : 0;
		check_admin_referer( 'kp_spm_level_set_' . $uid );
		$key    = isset( $_POST['level'] ) ? sanitize_key( wp_unslash( $_POST['level'] ) ) : '';
		$reason = isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : '';
		$back   = array( 'tab' => 'profile', 'user' => $uid );
		if ( ! KP_Marketer::is_marketer( $uid ) || ! in_array( $key, self::keys(), true ) || mb_strlen( $reason ) < 5 ) {
			wp_safe_redirect( KP_Spm::url( $back + array( 'kp_err' => 'level' ) ) );
			exit;
		}
		$from = self::keys()[ self::current( $uid ) ];
		if ( self::set_level( $uid, self::index_of( $key ), 'admin', $reason ) ) {
			KP_Spm_Audit::log( 'spm_level_set', 'user', $uid, array( 'level' => $from ), array( 'level' => $key ), $reason );
		}
		wp_safe_redirect( KP_Spm::url( $back + array( 'kp_saved' => 1 ) ) );
		exit;
	}

	public static function handle_run() {
		if ( ! current_user_can( KP_Spm::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'دسترسی ندارید.', 'koushaplus' ) );
		}
		check_admin_referer( 'kp_spm_levels_run' );
		$n = KP_Spm::on( 'levels' ) ? self::daily( true ) : 0;
		KP_Spm_Audit::log( 'spm_levels_run', 'option', 0, null, array( 'changes' => $n ) );
		wp_safe_redirect( KP_Spm::url( array( 'tab' => 'points', 'kp_saved' => 1 ) ) );
		exit;
	}

	/** Levels table inside the rules form. */
	public static function render_config( array $lv, $can ) {
		?>
		<div class="kp-hub-panel" style="margin-top:14px">
			<h2><?php esc_html_e( 'سطح‌ها', 'koushaplus' ); ?> <span class="kp-pill"><?php echo ! empty( $lv['rate_on'] ) ? esc_html__( 'درصد پورسانت بر اساس سطح: روشن', 'koushaplus' ) : esc_html__( 'درصد پورسانت بر اساس سطح: خاموش', 'koushaplus' ); ?></span></h2>
			<p class="description"><?php esc_html_e( 'شرط‌ها روی بازه‌های ۳۰ روزه سنجیده می‌شوند و همه باید برقرار باشند (صفر = بدون شرط). «ماه‌های پیاپی» یعنی شرط در چند بازهٔ ۳۰ روزهٔ پشت‌سرهم برقرار باشد. ارتقا فوری است؛ تنزل فقط در آغاز هر ماه شمسی، پس از چند ماه پیاپی زیر آستانه و هر بار یک سطح.', 'koushaplus' ); ?></p>
			<div class="kp-spm-scroll">
				<table class="widefat striped kp-spm-table">
					<thead><tr><th><?php esc_html_e( 'نام سطح', 'koushaplus' ); ?></th><th><?php esc_html_e( 'امتیاز ۳۰ روز', 'koushaplus' ); ?></th><th><?php esc_html_e( 'فروش ۳۰ روز', 'koushaplus' ); ?></th><th><?php esc_html_e( 'روز فعال', 'koushaplus' ); ?></th><th><?php esc_html_e( 'نرخ تبدیل ٪', 'koushaplus' ); ?></th><th><?php esc_html_e( 'ماه‌های پیاپی', 'koushaplus' ); ?></th><th><?php esc_html_e( 'پورسانت ٪', 'koushaplus' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $lv['levels'] as $i => $l ) : $base = 0 === $i; ?>
						<tr>
							<td><input type="text" name="kp_levels[levels][<?php echo (int) $i; ?>][name]" value="<?php echo esc_attr( $l['name'] ); ?>" maxlength="30" <?php disabled( ! $can ); ?> style="width:9em"></td>
							<?php foreach ( array( 'points' => 1, 'sales' => 1, 'active' => 1, 'conv' => 0.1, 'months' => 1 ) as $f => $step ) : ?>
								<td><input type="number" min="<?php echo 'months' === $f ? 1 : 0; ?>" step="<?php echo esc_attr( $step ); ?>" name="kp_levels[levels][<?php echo (int) $i; ?>][<?php echo esc_attr( $f ); ?>]" value="<?php echo esc_attr( 'sales' === $f ? (string) (float) $l[ $f ] : $l[ $f ] ); ?>" <?php disabled( ! $can || $base ); ?> style="width:<?php echo 'sales' === $f ? '10em' : '6em'; ?>" dir="ltr"></td>
							<?php endforeach; ?>
							<td><input type="text" inputmode="decimal" name="kp_levels[levels][<?php echo (int) $i; ?>][rate]" value="<?php echo esc_attr( $l['rate'] ); ?>" placeholder="<?php echo esc_attr( KP_Jalali::fa( (float) KP_Settings::get( 'mkt_rate' ) ) ); ?>" <?php disabled( ! $can ); ?> style="width:5em" dir="ltr"></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<div class="kp-spm-rate-box">
				<p><label><input type="checkbox" name="kp_levels[rate_on]" value="1" <?php checked( ! empty( $lv['rate_on'] ) ); ?> <?php disabled( ! $can ); ?>> <b><?php esc_html_e( 'درصد پورسانت هر بازاریاب بر اساس سطح او تعیین شود', 'koushaplus' ); ?></b></label></p>
				<p class="description"><?php echo esc_html( sprintf( /* translators: %s: default rate */ __( 'ستون «پورسانت ٪» درصد هر سطح است (خالی = درصد پیش‌فرض %s٪). اولویت: ۱) درصد اختصاصی که در فرم بازاریاب وارد شده، ۲) درصد سطح، ۳) درصد پیش‌فرض. درصد در لحظهٔ ثبت سفارش یا فاکتور روی همان ردیف ثبت می‌شود؛ پس تغییر سطح یا این جدول فقط روی فروش‌های بعدی اثر دارد و پورسانت‌های قبلی تغییر نمی‌کنند. حداکثر ۵۰٪.', 'koushaplus' ), KP_Jalali::fa( (float) KP_Settings::get( 'mkt_rate' ) ) ) ); ?></p>
			</div>
			<p><label><?php esc_html_e( 'تنزل پس از چند ماه پیاپی زیر آستانه:', 'koushaplus' ); ?> <input type="number" min="1" max="12" name="kp_levels[demote_after]" value="<?php echo esc_attr( $lv['demote_after'] ); ?>" <?php disabled( ! $can ); ?> style="width:5em" dir="ltr"></label></p>
		</div>
		<?php
	}

	/** Conditions of a level as one short line, e.g. «۱۵۰ امتیاز، ۸ روز فعال». */
	public static function conditions_line( array $l ) {
		$p = array();
		if ( (int) $l['points'] > 0 ) {
			$p[] = sprintf( /* translators: %s: points */ __( '%s امتیاز', 'koushaplus' ), KP_Jalali::fa( (int) $l['points'] ) );
		}
		if ( (float) $l['sales'] > 0 ) {
			$p[] = sprintf( /* translators: %s: amount */ __( '%s فروش', 'koushaplus' ), KP_Jalali::fa( number_format( (float) $l['sales'], 0, '.', '٬' ) ) );
		}
		if ( (int) $l['active'] > 0 ) {
			$p[] = sprintf( /* translators: %s: days */ __( '%s روز فعال', 'koushaplus' ), KP_Jalali::fa( (int) $l['active'] ) );
		}
		if ( (float) $l['conv'] > 0 ) {
			$p[] = sprintf( /* translators: %s: percent */ __( 'نرخ تبدیل %s٪', 'koushaplus' ), KP_Jalali::fa( (float) $l['conv'] ) );
		}
		if ( ! $p ) {
			return __( 'بدون شرط', 'koushaplus' );
		}
		$s = implode( '، ', $p ) . ' ' . __( 'در ۳۰ روز', 'koushaplus' );
		if ( (int) $l['months'] > 1 ) {
			$s .= ' — ' . sprintf( /* translators: %s: months */ __( '%s دورهٔ پیاپی', 'koushaplus' ), KP_Jalali::fa( (int) $l['months'] ) );
		}
		return $s;
	}

	/** «سطح من» in the marketer panel: current level, its commission, what the next level needs and gives. */
	public static function render_panel( $uid ) {
		if ( ! KP_Spm::on( 'levels' ) ) {
			return;
		}
		$lv    = self::all();
		$idx   = self::current( $uid );
		$keys  = self::keys();
		$w0    = self::windows( current_time( 'Y-m-d' ), 1 );
		$m30   = KP_Spm_Stats::totals( $uid, $w0[0][0], $w0[0][1] );
		$next  = isset( $lv['levels'][ $idx + 1 ] ) ? $lv['levels'][ $idx + 1 ] : null;
		$miss  = $next ? self::missing( $m30, $next ) : array();
		$ri    = KP_Marketer::rate_info( $uid );
		$def   = (float) KP_Settings::get( 'mkt_rate' );
		$rates = ! empty( $lv['rate_on'] ) && 'personal' !== $ri[1];
		$rate  = function ( $i ) use ( $lv, $def ) {
			$r = self::level_rate( $lv, $i );
			return KP_Jalali::fa( '' !== $r ? (float) $r : $def ) . '٪';
		};
		?>
		<section class="kp-card kp-spm-level" id="kp-level" data-nav="<?php esc_attr_e( 'سطح من', 'koushaplus' ); ?>">
			<div class="kp-card__head"><h3><?php esc_html_e( 'سطح من', 'koushaplus' ); ?></h3><span class="kp-spm-lvl kp-spm-lvl--<?php echo esc_attr( $keys[ $idx ] ); ?>"><?php echo esc_html( self::name( $idx, $lv ) ); ?></span></div>
			<p><?php echo esc_html( sprintf( /* translators: 1: rate 2: source */ __( 'درصد پورسانت فعلی شما: %1$s (%2$s)', 'koushaplus' ), KP_Jalali::fa( $ri[0] ) . '٪', KP_Marketer::rate_source_label( $ri[1] ) ) ); ?></p>
			<?php if ( $next ) : ?>
				<p><b><?php echo esc_html( sprintf( /* translators: %s: level */ __( 'تا سطح %s', 'koushaplus' ), $next['name'] ) ); ?></b>
				<?php if ( $rates ) : ?> — <?php echo esc_html( sprintf( /* translators: %s: rate */ __( 'پورسانت شما %s می‌شود', 'koushaplus' ), $rate( $idx + 1 ) ) ); ?><?php endif; ?></p>
				<?php if ( ! $miss ) : ?>
					<p class="kp-muted"><?php echo esc_html( (int) $next['months'] > 1 ? sprintf( /* translators: %s: count */ __( 'شرط‌ها در ۳۰ روز اخیر برقرار است؛ باید %s دورهٔ ۳۰ روزهٔ پیاپی برقرار بماند.', 'koushaplus' ), KP_Jalali::fa( (int) $next['months'] ) ) : __( 'شرط‌ها برقرار است؛ در ارزیابی امشب ارتقا می‌یابید.', 'koushaplus' ) ); ?></p>
				<?php else : ?>
					<ul class="kp-level-need">
						<?php foreach ( $miss as $m ) : list( $f, $have, $need ) = $m; $pc = $need > 0 ? min( 100, round( $have / $need * 100 ) ) : 100; ?>
							<li><span><?php echo esc_html( self::field_label( $f ) ); ?></span><span class="kp-mission__bar"><i style="width:<?php echo (int) $pc; ?>%"></i></span>
								<small><?php echo 'sales' === $f ? wp_kses_post( wc_price( $have ) . ' / ' . wc_price( $need ) ) : esc_html( KP_Jalali::fa( round( $have, 1 ) ) . ( 'conv' === $f ? '٪' : '' ) . ' / ' . KP_Jalali::fa( round( $need, 1 ) ) . ( 'conv' === $f ? '٪' : '' ) ); ?></small></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			<?php else : ?>
				<p class="kp-muted"><?php esc_html_e( 'شما در بالاترین سطح هستید.', 'koushaplus' ); ?></p>
			<?php endif; ?>
			<details>
				<summary><?php esc_html_e( 'همهٔ سطح‌ها و شرط‌ها', 'koushaplus' ); ?></summary>
				<table class="kp-level-table">
					<tbody>
					<?php foreach ( $lv['levels'] as $i => $l ) : ?>
						<tr<?php echo $i === $idx ? ' class="is-me"' : ''; ?>><td><b><?php echo esc_html( $l['name'] ); ?></b></td><td><?php echo esc_html( self::conditions_line( $l ) ); ?></td><?php if ( $rates ) : ?><td><?php echo esc_html( $rate( $i ) ); ?></td><?php endif; ?></tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p class="kp-muted"><?php echo esc_html( sprintf( /* translators: %s: months */ __( 'ارزیابی هر شب انجام می‌شود و ارتقا فوری است. اگر %s ماه پیاپی زیر شرط سطح خود بمانید، در آغاز ماه شمسی یک سطح پایین می‌آیید. درصد جدید فقط روی فروش‌های بعد از تغییر سطح اعمال می‌شود.', 'koushaplus' ), KP_Jalali::fa( (int) $lv['demote_after'] ) ) ); ?></p>
			</details>
		</section>
		<?php
	}

	/** Field labels for «what is missing for the next level». */
	public static function field_label( $f ) {
		$m = array(
			'points' => __( 'امتیاز ۳۰ روز', 'koushaplus' ),
			'sales'  => __( 'فروش ۳۰ روز', 'koushaplus' ),
			'active' => __( 'روز فعال در ۳۰ روز', 'koushaplus' ),
			'conv'   => __( 'نرخ تبدیل ۳۰ روز', 'koushaplus' ),
		);
		return isset( $m[ $f ] ) ? $m[ $f ] : $f;
	}
}
