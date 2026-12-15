<?php
defined( 'ABSPATH' ) || exit;

/**
 * رتبه‌بندی منصفانه (روی kp_stats_daily؛ جدول تازه ندارد).
 *
 *  - Score = weighted mean of percentiles (0..100) inside the same league and period of:
 *    sales and new customers per day of membership in the period (someone who joined mid-period
 *    is not punished), conversion with Bayesian smoothing ((first + k·mean) / (new + k), so 1 of 1
 *    is not 100%), consistency (active days ÷ days of membership) and net points. Weights are
 *    settings (kp_spm_leaderboard).
 *  - Only active marketers with at least min_active active days in the period are ranked.
 *    Rookies (joined less than rookie_days before the period end) have their own league.
 *    «بیشترین رشد» compares each marketer's sales with their own previous period.
 *  - Marketers see their own rank, the top three and their neighbours, with others' names shortened
 *    (first name + initial, D6) and only their score — never others' sales or customers.
 *  - Results are cached for 10 minutes per period (the stats table is the source).
 * Pure helpers are unit-tested.
 */
class KP_Spm_Leaderboard {

	const OPT   = 'kp_spm_leaderboard';
	const CACHE = 600;

	/* ---------- settings ---------- */

	public static function parts() {
		return array(
			'sales'       => __( 'فروش (روزانه)', 'koushaplus' ),
			'customers'   => __( 'مشتری جدید (روزانه)', 'koushaplus' ),
			'conversion'  => __( 'نرخ تبدیل (هموارشده)', 'koushaplus' ),
			'consistency' => __( 'استمرار (روزهای فعال)', 'koushaplus' ),
			'points'      => __( 'امتیاز', 'koushaplus' ),
		);
	}

	public static function periods() {
		return array(
			'week'  => __( '۷ روز اخیر', 'koushaplus' ),
			'month' => __( '۳۰ روز اخیر', 'koushaplus' ),
			'year'  => __( '۳۶۵ روز اخیر', 'koushaplus' ),
		);
	}

	public static function defaults() {
		return array(
			'weights'     => array( 'sales' => 35, 'customers' => 20, 'conversion' => 15, 'consistency' => 15, 'points' => 15 ),
			'min_active'  => 3,
			'rookie_days' => 90,
			'smoothing'   => 5,
			'neighbors'   => 2,
		);
	}

	public static function sanitize( $in ) {
		$d   = self::defaults();
		$in  = is_array( $in ) ? $in : array();
		$out = $d;
		$w   = isset( $in['weights'] ) && is_array( $in['weights'] ) ? $in['weights'] : array();
		foreach ( array_keys( $d['weights'] ) as $k ) {
			$out['weights'][ $k ] = isset( $w[ $k ] ) ? max( 0, min( 100, (int) $w[ $k ] ) ) : $d['weights'][ $k ];
		}
		if ( 0 === array_sum( $out['weights'] ) ) {
			$out['weights'] = $d['weights'];
		}
		$lim = array( 'min_active' => array( 0, 31 ), 'rookie_days' => array( 0, 365 ), 'smoothing' => array( 0, 100 ), 'neighbors' => array( 0, 5 ) );
		foreach ( $lim as $k => $mm ) {
			$out[ $k ] = isset( $in[ $k ] ) && is_numeric( $in[ $k ] ) ? max( $mm[0], min( $mm[1], (int) $in[ $k ] ) ) : $d[ $k ];
		}
		return $out;
	}

	public static function all() {
		return self::sanitize( get_option( self::OPT, array() ) );
	}

	/* ---------- pure helpers (unit-tested) ---------- */

	/** uid => value → uid => percentile 0..100 (ties share the average rank; one person → 100). */
	public static function percentiles( array $vals ) {
		$n   = count( $vals );
		$out = array();
		foreach ( $vals as $uid => $v ) {
			if ( 1 === $n ) {
				$out[ $uid ] = 100.0;
				continue;
			}
			$below = 0;
			$equal = 0;
			foreach ( $vals as $w ) {
				if ( $w < $v ) {
					$below++;
				} elseif ( $w == $v ) { // phpcs:ignore WordPress.PHP.StrictComparisons -- floats from SUM
					$equal++;
				}
			}
			$out[ $uid ] = round( ( $below + ( $equal - 1 ) / 2 ) / ( $n - 1 ) * 100, 1 );
		}
		return $out;
	}

	/** Bayesian-smoothed conversion in percent; $mean is the league's rate (0..1). */
	public static function smoothed_conv( $first, $new, $k, $mean ) {
		$den = (float) $new + (float) $k;
		return $den > 0 ? round( ( (float) $first + (float) $k * (float) $mean ) / $den * 100, 2 ) : 0.0;
	}

	/** Days of [from, to] the marketer was a member (joined on $since, '' = before), at least 1. */
	public static function member_days( $since, $from, $to ) {
		$start = '' !== (string) $since && $since > $from ? $since : $from;
		return max( 1, (int) round( ( strtotime( $to ) - strtotime( $start ) ) / DAY_IN_SECONDS ) + 1 );
	}

	public static function is_rookie( $since, $to, $days ) {
		return '' !== (string) $since && (int) $days > 0 && ( strtotime( $to ) - strtotime( $since ) ) / DAY_IN_SECONDS < (int) $days;
	}

	/** «علی رضایی» → «علی ر.» (D6). */
	public static function short_name( $first, $last, $display = '' ) {
		$first = trim( (string) $first );
		$last  = trim( (string) $last );
		if ( '' === $first ) {
			$parts = preg_split( '/\s+/u', trim( (string) $display ) );
			$first = $parts ? (string) $parts[0] : '';
		}
		return '' === $first ? '—' : $first . ( '' !== $last ? ' ' . mb_substr( $last, 0, 1 ) . '.' : '' );
	}

	/**
	 * Rank one league. $rows: uid => array( sales, new_customers, first_orders, active_days, points, days ).
	 * Returns rows ordered by score: array( uid, score, rank, parts => array( key => percentile ), m => metrics ).
	 */
	public static function rank( array $rows, array $opt ) {
		if ( ! $rows ) {
			return array();
		}
		$f = 0.0;
		$n = 0.0;
		foreach ( $rows as $r ) {
			$f += (float) $r['first_orders'];
			$n += (float) $r['new_customers'];
		}
		$mean = $n > 0 ? min( 1.0, $f / $n ) : 0.0;
		$m    = array();
		foreach ( $rows as $uid => $r ) {
			$d         = max( 1, (int) $r['days'] );
			$m[ $uid ] = array(
				'sales'       => (float) $r['sales'] / $d,
				'customers'   => (float) $r['new_customers'] / $d,
				'conversion'  => self::smoothed_conv( $r['first_orders'], $r['new_customers'], $opt['smoothing'], $mean ),
				'consistency' => min( 1.0, (float) $r['active_days'] / $d ),
				'points'      => (float) $r['points'],
			);
		}
		$pct = array();
		foreach ( array_keys( self::parts() ) as $k ) {
			$pct[ $k ] = self::percentiles( array_map( function ( $x ) use ( $k ) { return $x[ $k ]; }, $m ) );
		}
		$wsum = array_sum( $opt['weights'] );
		$out  = array();
		foreach ( $m as $uid => $x ) {
			$parts = array();
			$s     = 0.0;
			foreach ( $opt['weights'] as $k => $w ) {
				$parts[ $k ] = $pct[ $k ][ $uid ];
				$s          += $w * $pct[ $k ][ $uid ];
			}
			$out[] = array( 'uid' => (int) $uid, 'score' => round( $s / $wsum, 1 ), 'parts' => $parts, 'm' => $x + array( 'raw_sales' => (float) $rows[ $uid ]['sales'], 'active_days' => (float) $rows[ $uid ]['active_days'] ) );
		}
		usort( $out, function ( $a, $b ) {
			return $b['score'] <=> $a['score'] ?: $b['m']['raw_sales'] <=> $a['m']['raw_sales'] ?: $a['uid'] <=> $b['uid'];
		} );
		$rank = 0;
		$prev = null;
		foreach ( $out as $i => $r ) {
			$rank             = ( null !== $prev && $r['score'] == $prev ) ? $rank : $i + 1; // phpcs:ignore WordPress.PHP.StrictComparisons
			$out[ $i ]['rank'] = $rank;
			$prev             = $r['score'];
		}
		return $out;
	}

	/** Indexes of ranked rows to show a marketer: top three + $n around them. */
	public static function window( array $ranked, $uid, $n ) {
		$pos = null;
		foreach ( $ranked as $i => $r ) {
			if ( (int) $r['uid'] === (int) $uid ) {
				$pos = $i;
			}
		}
		$keep = array( 0, 1, 2 );
		if ( null !== $pos ) {
			$keep = array_merge( $keep, range( max( 0, $pos - $n ), min( count( $ranked ) - 1, $pos + $n ) ) );
		}
		$keep = array_values( array_unique( array_filter( $keep, function ( $i ) use ( $ranked ) { return $i < count( $ranked ); } ) ) );
		sort( $keep );
		return $keep;
	}

	/* ---------- data ---------- */

	/**
	 * Leagues for a period: array( from, to, main, rookie, growth, excluded => uid => active_days ).
	 */
	public static function compute( $period ) {
		$period = isset( self::periods()[ $period ] ) ? $period : 'month';
		$opt    = self::all();
		$r      = KP_Spm_Admin::parse_period( array( 'period' => $period ), current_time( 'Y-m-d' ) );
		$key    = 'kp_spm_lb_' . md5( $period . $r['from'] . wp_json_encode( $opt ) );
		$hit    = get_transient( $key );
		if ( is_array( $hit ) ) {
			return $hit;
		}
		$now  = KP_Spm_Stats::by_user( $r['from'], $r['to'] );
		$prev = KP_Spm_Stats::by_user( $r['prev_from'], $r['prev_to'] );
		$main = array();
		$rook = array();
		$excl = array();
		$grow = array();
		foreach ( KP_Marketer::marketers( true ) as $u ) {
			$s     = isset( $now[ $u->ID ] ) ? $now[ $u->ID ] : array();
			$since = substr( (string) get_user_meta( $u->ID, 'kp_mkt_since', true ), 0, 10 );
			$ad    = isset( $s['active_days'] ) ? (float) $s['active_days'] : 0.0;
			if ( $ad < $opt['min_active'] || ( '' !== $since && $since > $r['to'] ) ) {
				$excl[ (int) $u->ID ] = $ad;
				continue;
			}
			$row = array(
				'sales'         => isset( $s['sales'] ) ? (float) $s['sales'] : 0.0,
				'new_customers' => isset( $s['new_customers'] ) ? (float) $s['new_customers'] : 0.0,
				'first_orders'  => isset( $s['first_orders'] ) ? (float) $s['first_orders'] : 0.0,
				'active_days'   => $ad,
				'points'        => isset( $s['points'] ) ? (float) $s['points'] : 0.0,
				'days'          => self::member_days( $since, $r['from'], $r['to'] ),
			);
			if ( self::is_rookie( $since, $r['to'], $opt['rookie_days'] ) ) {
				$rook[ (int) $u->ID ] = $row;
			} else {
				$main[ (int) $u->ID ] = $row;
			}
			$ps = isset( $prev[ $u->ID ]['sales'] ) ? (float) $prev[ $u->ID ]['sales'] : 0.0;
			$g  = KP_Spm_Stats::growth( $row['sales'], $ps );
			if ( $ps > 0 && null !== $g ) {
				$grow[] = array( 'uid' => (int) $u->ID, 'growth' => $g, 'sales' => $row['sales'], 'prev' => $ps );
			}
		}
		usort( $grow, function ( $a, $b ) {
			return $b['growth'] <=> $a['growth'];
		} );
		$out = array(
			'period'   => $period,
			'from'     => $r['from'],
			'to'       => $r['to'],
			'main'     => self::rank( $main, $opt ),
			'rookie'   => self::rank( $rook, $opt ),
			'growth'   => array_slice( $grow, 0, 5 ),
			'excluded' => $excl,
		);
		set_transient( $key, $out, self::CACHE );
		return $out;
	}

	public static function display_name( $uid, $short ) {
		$u = get_userdata( $uid );
		if ( ! $u ) {
			return '—';
		}
		return $short ? self::short_name( $u->first_name, $u->last_name, $u->display_name ) : KP_Marketer::name_of( $uid );
	}

	/* ---------- settings form ---------- */

	public static function init() {
		add_action( 'admin_post_kp_spm_leaderboard', array( __CLASS__, 'handle_settings' ) );
	}

	public static function handle_settings() {
		if ( ! current_user_can( KP_Spm::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'دسترسی ندارید.', 'koushaplus' ) );
		}
		check_admin_referer( 'kp_spm_leaderboard' );
		$raw = isset( $_POST['kp_lb'] ) && is_array( $_POST['kp_lb'] ) ? map_deep( wp_unslash( $_POST['kp_lb'] ), 'sanitize_text_field' ) : array();
		$old = self::all();
		$new = self::sanitize( $raw );
		update_option( self::OPT, $new, false );
		KP_Spm_Audit::log( 'spm_leaderboard_settings', 'option', 0, $old, $new );
		wp_safe_redirect( KP_Spm::url( array( 'tab' => 'leaderboard', 'kp_saved' => 1 ) ) );
		exit;
	}

	/* ---------- screens ---------- */

	private static function num( $n, $dec = 0 ) {
		return KP_Jalali::fa( number_format( (float) $n, $dec, '.', '٬' ) );
	}

	private static function period_from_get() {
		$p = isset( $_GET['lb'] ) ? sanitize_key( wp_unslash( $_GET['lb'] ) ) : 'month'; // phpcs:ignore WordPress.Security.NonceVerification
		return isset( self::periods()[ $p ] ) ? $p : 'month';
	}

	private static function admin_table( array $rows, $title ) {
		echo '<div class="kp-hub-panel"><h2>' . esc_html( $title ) . ' <small>(' . esc_html( self::num( count( $rows ) ) ) . ')</small></h2>';
		if ( ! $rows ) {
			echo '<p class="description">' . esc_html__( 'کسی با دادهٔ کافی در این دوره نیست.', 'koushaplus' ) . '</p></div>';
			return;
		}
		echo '<table class="widefat striped kp-spm-table"><thead><tr><th>#</th><th>' . esc_html__( 'بازاریاب', 'koushaplus' ) . '</th><th>' . esc_html__( 'امتیاز رتبه', 'koushaplus' ) . '</th>';
		foreach ( self::parts() as $label ) {
			echo '<th>' . esc_html( $label ) . '</th>';
		}
		echo '<th>' . esc_html__( 'فروش دوره', 'koushaplus' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			echo '<tr><td>' . esc_html( KP_Jalali::fa( $r['rank'] ) ) . '</td><td><a href="' . esc_url( KP_Spm::url( array( 'tab' => 'profile', 'user' => $r['uid'] ) ) ) . '">' . esc_html( KP_Marketer::name_of( $r['uid'] ) ) . '</a></td><td><b>' . esc_html( KP_Jalali::fa( $r['score'] ) ) . '</b></td>';
			foreach ( array_keys( self::parts() ) as $k ) {
				echo '<td title="' . esc_attr__( 'صدک در لیگ', 'koushaplus' ) . '">' . esc_html( KP_Jalali::fa( $r['parts'][ $k ] ) ) . '</td>';
			}
			echo '<td>' . wp_kses_post( wc_price( $r['m']['raw_sales'] ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/** Manager tab «رتبه‌بندی». */
	public static function render_admin() {
		if ( ! KP_Spm::on( 'leaderboard' ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'رتبه‌بندی در «تنظیمات و سلامت» خاموش است و در پنل بازاریابان نمایش داده نمی‌شود. محاسبه برای مدیر همچنان دیده می‌شود.', 'koushaplus' ) . '</p></div>';
		}
		$p   = self::period_from_get();
		$lb  = self::compute( $p );
		$opt = self::all();
		$can = current_user_can( KP_Spm::CAP_MANAGE );
		?>
		<form method="get" class="kp-spm-filter">
			<input type="hidden" name="page" value="<?php echo esc_attr( KP_Spm::PAGE ); ?>"><input type="hidden" name="tab" value="leaderboard">
			<select name="lb"><?php foreach ( self::periods() as $k => $v ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $p, $k ); ?>><?php echo esc_html( $v ); ?></option><?php endforeach; ?></select>
			<button class="button"><?php esc_html_e( 'نمایش', 'koushaplus' ); ?></button>
			<span class="description"><?php echo esc_html( KP_Jalali::from_ymd( $lb['from'] ) . ' ← ' . KP_Jalali::from_ymd( $lb['to'] ) ); ?></span>
		</form>
		<?php
		self::admin_table( $lb['main'], __( 'جدول اصلی', 'koushaplus' ) );
		self::admin_table( $lb['rookie'], sprintf( /* translators: %s: days */ __( 'لیگ تازه‌واردها (کمتر از %s روز عضویت)', 'koushaplus' ), self::num( $opt['rookie_days'] ) ) );
		?>
		<div class="kp-spm-cols">
			<div class="kp-hub-panel">
				<h2><?php esc_html_e( 'بیشترین رشد نسبت به دورهٔ قبلِ خود', 'koushaplus' ); ?></h2>
				<?php if ( ! $lb['growth'] ) : ?>
					<p class="description"><?php esc_html_e( 'برای مقایسه، فروش در دورهٔ قبل لازم است.', 'koushaplus' ); ?></p>
				<?php else : ?>
					<ol>
						<?php foreach ( $lb['growth'] as $g ) : ?>
							<li><?php echo esc_html( KP_Marketer::name_of( $g['uid'] ) ); ?> — <b class="<?php echo $g['growth'] >= 0 ? 'kp-spm-pos' : 'kp-spm-neg'; ?>"><?php echo esc_html( KP_Jalali::fa( $g['growth'] ) ); ?>٪</b></li>
						<?php endforeach; ?>
					</ol>
				<?php endif; ?>
				<p class="description"><?php echo esc_html( sprintf( /* translators: 1: count 2: days */ __( '%1$s بازاریاب فعال کمتر از %2$s روز فعال داشتند و رتبه نگرفتند.', 'koushaplus' ), self::num( count( $lb['excluded'] ) ), self::num( $opt['min_active'] ) ) ); ?></p>
			</div>
			<div class="kp-hub-panel">
				<h2><?php esc_html_e( 'روش و تنظیمات', 'koushaplus' ); ?></h2>
				<p class="description"><?php esc_html_e( 'امتیاز رتبه = میانگین وزنی صدک هر شاخص در همان لیگ و دوره. فروش و مشتری جدید بر روزهای عضویت در دوره تقسیم می‌شوند؛ نرخ تبدیل با هموارسازی (۱ از ۱ صددرصد نمی‌شود)؛ استمرار = روزهای فعال ÷ روزهای عضویت. بازاریابان فقط نام کوچک و حرف اول نام خانوادگی دیگران و امتیاز رتبه را می‌بینند.', 'koushaplus' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="kp_spm_leaderboard">
					<?php wp_nonce_field( 'kp_spm_leaderboard' ); ?>
					<table class="form-table">
						<?php foreach ( self::parts() as $k => $label ) : ?>
							<tr><th><?php echo esc_html( sprintf( /* translators: %s: metric */ __( 'وزن %s', 'koushaplus' ), $label ) ); ?></th><td><input type="number" min="0" max="100" name="kp_lb[weights][<?php echo esc_attr( $k ); ?>]" value="<?php echo (int) $opt['weights'][ $k ]; ?>" <?php disabled( ! $can ); ?>></td></tr>
						<?php endforeach; ?>
						<tr><th><?php esc_html_e( 'حداقل روز فعال برای رتبه', 'koushaplus' ); ?></th><td><input type="number" min="0" max="31" name="kp_lb[min_active]" value="<?php echo (int) $opt['min_active']; ?>" <?php disabled( ! $can ); ?>></td></tr>
						<tr><th><?php esc_html_e( 'تازه‌وارد تا (روز عضویت)', 'koushaplus' ); ?></th><td><input type="number" min="0" max="365" name="kp_lb[rookie_days]" value="<?php echo (int) $opt['rookie_days']; ?>" <?php disabled( ! $can ); ?>></td></tr>
						<tr><th><?php esc_html_e( 'ضریب هموارسازی نرخ تبدیل (k)', 'koushaplus' ); ?></th><td><input type="number" min="0" max="100" name="kp_lb[smoothing]" value="<?php echo (int) $opt['smoothing']; ?>" <?php disabled( ! $can ); ?>></td></tr>
						<tr><th><?php esc_html_e( 'همسایه‌های نمایش داده‌شده به بازاریاب', 'koushaplus' ); ?></th><td><input type="number" min="0" max="5" name="kp_lb[neighbors]" value="<?php echo (int) $opt['neighbors']; ?>" <?php disabled( ! $can ); ?>></td></tr>
					</table>
					<?php if ( $can ) : ?><?php submit_button( __( 'ذخیره', 'koushaplus' ) ); ?><?php else : ?><p class="description"><?php esc_html_e( 'تغییر فقط برای مدیر کل است.', 'koushaplus' ); ?></p><?php endif; ?>
				</form>
			</div>
		</div>
		<?php
	}

	/** «رتبهٔ من» in the marketer panel. */
	public static function render_panel( $uid ) {
		if ( ! KP_Spm::on( 'leaderboard' ) ) {
			return;
		}
		$p    = isset( $_GET['kp_lb'] ) && isset( self::periods()[ sanitize_key( wp_unslash( $_GET['kp_lb'] ) ) ] ) ? sanitize_key( wp_unslash( $_GET['kp_lb'] ) ) : 'month'; // phpcs:ignore WordPress.Security.NonceVerification
		$lb   = self::compute( $p );
		$opt  = self::all();
		$url  = wc_get_account_endpoint_url( KP_Marketer::EP );
		$mine = null;
		$lg   = 'main';
		foreach ( array( 'main', 'rookie' ) as $k ) {
			foreach ( $lb[ $k ] as $r ) {
				if ( (int) $r['uid'] === (int) $uid ) {
					$mine = $r;
					$lg   = $k;
				}
			}
		}
		$rows = $lb[ $lg ];
		?>
		<section class="kp-card kp-spm-rank" id="kp-rank" data-nav="<?php esc_attr_e( 'رتبهٔ من', 'koushaplus' ); ?>">
			<div class="kp-card__head"><h3><?php esc_html_e( 'رتبهٔ من', 'koushaplus' ); ?></h3>
				<span class="kp-crm-chips" style="margin:0">
					<?php foreach ( self::periods() as $k => $v ) : ?>
						<a class="kp-chip<?php echo $p === $k ? ' kp-chip--on' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'kp_lb', $k, $url ) . '#kp-rank' ); ?>"><?php echo esc_html( $v ); ?></a>
					<?php endforeach; ?>
				</span>
			</div>
			<?php if ( ! $mine ) : ?>
				<p class="kp-muted"><?php echo esc_html( sprintf( /* translators: 1: needed 2: have */ __( 'برای ورود به جدول، دست‌کم %1$s روز فعال در این دوره لازم است (شما: %2$s روز).', 'koushaplus' ), self::num( $opt['min_active'] ), self::num( isset( $lb['excluded'][ $uid ] ) ? $lb['excluded'][ $uid ] : 0 ) ) ); ?></p>
			<?php else : ?>
				<div class="kp-stats">
					<div class="kp-stat kp-stat--green"><span class="kp-stat__label"><?php echo 'rookie' === $lg ? esc_html__( 'رتبه در لیگ تازه‌واردها', 'koushaplus' ) : esc_html__( 'رتبه', 'koushaplus' ); ?></span><b class="kp-stat__value"><?php echo esc_html( KP_Jalali::fa( $mine['rank'] ) . ' / ' . KP_Jalali::fa( count( $rows ) ) ); ?></b></div>
					<div class="kp-stat"><span class="kp-stat__label"><?php esc_html_e( 'امتیاز رتبه', 'koushaplus' ); ?></span><b class="kp-stat__value"><?php echo esc_html( KP_Jalali::fa( $mine['score'] ) ); ?></b><small><?php esc_html_e( 'از ۱۰۰', 'koushaplus' ); ?></small></div>
					<?php
					$weak = array_keys( $mine['parts'], min( $mine['parts'] ), true );
					?>
					<div class="kp-stat"><span class="kp-stat__label"><?php esc_html_e( 'بیشترین جای پیشرفت', 'koushaplus' ); ?></span><b class="kp-stat__value" style="font-size:1rem"><?php echo esc_html( self::parts()[ $weak[0] ] ); ?></b></div>
				</div>
				<div class="kp-table-wrap"><table class="kp-table">
					<thead><tr><th>#</th><th><?php esc_html_e( 'بازاریاب', 'koushaplus' ); ?></th><th><?php esc_html_e( 'امتیاز رتبه', 'koushaplus' ); ?></th></tr></thead>
					<tbody>
					<?php $last = -1; foreach ( self::window( $rows, $uid, $opt['neighbors'] ) as $i ) : $r = $rows[ $i ]; $me = (int) $r['uid'] === (int) $uid; ?>
						<?php if ( $i > $last + 1 ) : ?><tr><td colspan="3" class="kp-muted">…</td></tr><?php endif; $last = $i; ?>
						<tr<?php echo $me ? ' class="kp-rank-me"' : ''; ?>><td><?php echo esc_html( KP_Jalali::fa( $r['rank'] ) ); ?></td><td><?php echo $me ? '<b>' . esc_html__( 'شما', 'koushaplus' ) . '</b>' : esc_html( self::display_name( $r['uid'], true ) ); ?></td><td><?php echo esc_html( KP_Jalali::fa( $r['score'] ) ); ?></td></tr>
					<?php endforeach; ?>
					</tbody>
				</table></div>
			<?php endif; ?>
			<p class="kp-muted"><?php esc_html_e( 'رتبه از فروش و مشتری جدید نسبت به روزهای عضویت، نرخ تبدیل، استمرار و امتیاز ساخته می‌شود؛ تازه‌واردها جدول جدا دارند.', 'koushaplus' ); ?></p>
		</section>
		<?php
	}
}
