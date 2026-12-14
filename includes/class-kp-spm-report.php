<?php
defined( 'ABSPATH' ) || exit;

/**
 * گزارش عملکرد بازاریابان — downloadable report and per-marketer work summary for the manager.
 *
 *  - Dashboard: three buttons (download report file, print / PDF, Excel) and a «خلاصهٔ کارکرد»
 *    card per marketer: verdict, plain-language summary of the period and a suggestion.
 *  - Report file: a self-contained HTML page (no external files) built from the same metrics and
 *    charts as the dashboard: KPI cards with growth, sales trend, sales by marketer against the
 *    previous period, status mix, top / drop / follow-up lists, the full table, every summary.
 *  - Excel: CSV (UTF-8 BOM) with one row per marketer, all metrics and the summary text.
 *  - Access: kp_spm_view + nonce. Data comes from KP_Spm_Admin::marketer_rows(), so a sales
 *    supervisor gets only their own team — the same scope as the dashboard.
 *  - Read-only: reads the stats table and ledger through KP_Spm_Admin / KP_Spm_Stats.
 * Pure helpers (verdict, summarize, share, svg_hbars) are unit-tested.
 */
class KP_Spm_Report {

	const ACTION = 'kp_spm_report';
	const HBARS  = 15; // marketers drawn in «sales by marketer»
	const GROWTH = 20; // «رو به رشد» from this growth percent (or first sales ever)

	/* ---------- pure helpers (unit-tested) ---------- */

	/** Verdict key => array( label, css modifier ). Order = order of urgency. */
	public static function verdicts() {
		return array(
			'off'     => array( 'کد غیرفعال', 'r' ),
			'follow'  => array( 'نیازمند پیگیری', 'y' ),
			'drop'    => array( 'افت فروش', 'r' ),
			'no_sale' => array( 'بدون فروش', 'y' ),
			'growth'  => array( 'رو به رشد', 'g' ),
			'steady'  => array( 'پایدار', 'b' ),
		);
	}

	/** One verdict for a marketer row (see KP_Spm_Admin::marketer_rows) and thresholds. */
	public static function verdict( array $x, array $t ) {
		if ( empty( $x['on'] ) ) {
			return 'off';
		}
		if ( '' !== (string) $x['follow'] ) {
			return 'follow';
		}
		$g = $x['growth'];
		if ( (float) $x['prev_sales'] > 0 && (float) $x['prev_sales'] >= (float) $t['drop_min_prev'] && null !== $g && $g <= -abs( (float) $t['drop_pct'] ) ) {
			return 'drop';
		}
		if ( (float) $x['sales'] <= 0 ) {
			return 'no_sale';
		}
		return ( null === $g || $g >= self::GROWTH ) ? 'growth' : 'steady';
	}

	/** $part as percent of $whole, 1 decimal; null when $whole is 0. */
	public static function share( $part, $whole ) {
		return (float) $whole > 0 ? round( (float) $part / (float) $whole * 100, 1 ) : null;
	}

	/**
	 * Plain-language summary of one marketer.
	 * $c: days, total_sales, today, t (thresholds), money (callable amount → text), level (name).
	 * Returns array( verdict, lines (facts), advice (suggestions) ).
	 */
	public static function summarize( array $x, array $c ) {
		$fa    = array( 'KP_Jalali', 'fa' );
		$money = isset( $c['money'] ) && is_callable( $c['money'] ) ? $c['money'] : function ( $v ) { return number_format( (float) $v ); };
		$n     = function ( $v ) use ( $fa ) { return call_user_func( $fa, number_format( (float) $v, 0, '.', '٬' ) ); };
		$p     = function ( $v ) use ( $fa ) { return call_user_func( $fa, ( $v > 0 ? '+' : '' ) . $v ) . '٪'; };
		$v     = self::verdict( $x, $c['t'] );
		$lines = array();
		$adv   = array();

		$lines[] = sprintf( 'در %s روز این دوره، %s روز فعال بوده است%s.', $n( $c['days'] ), $n( $x['active_days'] ), '' !== (string) $c['level'] ? ' (سطح ' . $c['level'] . ')' : '' );
		$lines[] = sprintf( '%s مشتری جدید، %s سفارش و %s فروش موفق (%s خرید اول، %s خرید مجدد) ثبت کرده است.', $n( $x['new_customers'] ), $n( $x['orders'] ), $n( $x['sales_count'] ), $n( $x['first_orders'] ), $n( $x['repeat_orders'] ) );
		$sh      = self::share( $x['sales'], $c['total_sales'] );
		$lines[] = 'مبلغ فروش: ' . call_user_func( $money, $x['sales'] ) . ( null !== $sh && $x['sales'] > 0 ? ' — ' . call_user_func( $fa, $sh ) . '٪ از فروش کل' : '' ) . '.';
		if ( null !== $x['growth'] ) {
			$lines[] = 'تغییر فروش نسبت به دورهٔ قبل: ' . $p( $x['growth'] ) . ' (دورهٔ قبل: ' . call_user_func( $money, $x['prev_sales'] ) . ').';
		} elseif ( $x['sales'] > 0 ) {
			$lines[] = 'دورهٔ قبل فروشی نداشت؛ فروش این دوره تازه است.';
		}
		$lines[] = 'پورسانت دوره: ' . call_user_func( $money, $x['commission'] ) . ' — امتیاز خالص: ' . $n( $x['points'] ) . ( null !== $x['conversion'] ? ' — نرخ تبدیل: ' . call_user_func( $fa, $x['conversion'] ) . '٪' : '' ) . '.';
		if ( '' !== (string) $x['last'] && ! empty( $c['last_label'] ) ) {
			$lines[] = 'آخرین فعالیت: ' . $c['last_label'] . '.';
		}

		switch ( $v ) {
			case 'off':
				$adv[] = 'کد معرفی غیرفعال است و از سفارش‌های تازه پورسانتی ثبت نمی‌شود.';
				break;
			case 'follow':
				if ( 'never' === $x['follow'] ) {
					$adv[] = 'هنوز هیچ فعالیتی نداشته؛ آموزش و همراهی در شروع کار پیشنهاد می‌شود.';
				} elseif ( 'idle' === $x['follow'] ) {
					$adv[] = sprintf( 'دست‌کم %s روز بدون فعالیت؛ تماس و پیگیری پیشنهاد می‌شود.', $n( $c['t']['idle_days'] ) );
				} else {
					$adv[] = 'فعال است ولی فروشی نداشته؛ بررسی سرنخ‌ها و قیف فروش او پیشنهاد می‌شود.';
				}
				break;
			case 'drop':
				$adv[] = sprintf( 'فروش %s نسبت به دورهٔ قبل کم شده؛ علت را با او بررسی کنید.', $p( $x['growth'] ) );
				break;
			case 'no_sale':
				$adv[] = 'در این دوره فروشی نداشته است.';
				break;
			case 'growth':
				$adv[] = 'عملکرد رو به رشد است؛ تشویق یا پاداش پیشنهاد می‌شود.';
				break;
		}
		if ( $x['new_customers'] >= 3 && null !== $x['conversion'] && $x['conversion'] < 20 ) {
			$adv[] = 'نرخ تبدیل پایین است: بیشتر مشتریان تازه هنوز خرید اول نکرده‌اند.';
		}
		if ( $x['sales_count'] >= 3 && $x['repeat_orders'] <= 0 ) {
			$adv[] = 'خرید مجددی ندارد؛ پیگیری مشتریان قبلی پیشنهاد می‌شود.';
		}
		return array( 'verdict' => $v, 'lines' => $lines, 'advice' => $adv );
	}

	/**
	 * Horizontal bar chart (RTL: names on the right, bars grow to the left).
	 * $items: list of array( label, value, prev (optional), text ). Every text is escaped here.
	 */
	public static function svg_hbars( array $items, $title, $w = 760, $prev_label = '' ) {
		if ( ! $items ) {
			return '';
		}
		$e      = function ( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); };
		$has_p  = (bool) array_filter( $items, function ( $i ) { return isset( $i['prev'] ); } );
		$row    = $has_p ? 30 : 24;
		$top    = $has_p && '' !== $prev_label ? 22 : 4;
		$lab_w  = 170;
		$val_w  = 120;
		$x0     = $w - $lab_w - 8;
		$span   = $x0 - $val_w;
		$max    = 0.0;
		foreach ( $items as $i ) {
			$max = max( $max, (float) $i['value'], isset( $i['prev'] ) ? (float) $i['prev'] : 0.0 );
		}
		$max = $max > 0 ? $max : 1.0;
		$h   = $top + $row * count( $items ) + 4;
		$svg = '<svg class="kpr-hbars" viewBox="0 0 ' . (int) $w . ' ' . (int) $h . '" role="img" aria-label="' . $e( $title ) . '" xmlns="http://www.w3.org/2000/svg">';
		if ( $top > 4 ) {
			$svg .= '<rect x="' . ( $w - 12 ) . '" y="4" width="10" height="10" class="kpr-hb-now"/><text x="' . ( $w - 16 ) . '" y="13" text-anchor="end" class="kpr-hb-t">این دوره</text>';
			$svg .= '<rect x="' . ( $w - 92 ) . '" y="4" width="10" height="10" class="kpr-hb-prev"/><text x="' . ( $w - 96 ) . '" y="13" text-anchor="end" class="kpr-hb-t">' . $e( $prev_label ) . '</text>';
		}
		foreach ( array_values( $items ) as $k => $i ) {
			$y    = $top + $k * $row;
			$len  = max( 0.0, (float) $i['value'] ) / $max * $span;
			$bh   = $has_p ? 13 : 16;
			$svg .= '<text x="' . (int) $w . '" y="' . ( $y + ( $has_p ? 16 : 13 ) ) . '" text-anchor="end" class="kpr-hb-l">' . $e( $i['label'] ) . '</text>';
			$svg .= '<rect x="' . round( $x0 - $len, 1 ) . '" y="' . ( $y + 2 ) . '" width="' . round( max( (float) $i['value'] > 0 ? 1.0 : 0.0, $len ), 1 ) . '" height="' . $bh . '" class="kpr-hb-now"><title>' . $e( $i['label'] . ': ' . $i['text'] ) . '</title></rect>';
			$svg .= '<text x="' . round( $x0 - $len - 4, 1 ) . '" y="' . ( $y + 13 ) . '" text-anchor="end" class="kpr-hb-v">' . $e( $i['text'] ) . '</text>';
			if ( isset( $i['prev'] ) ) {
				$pl   = max( 0.0, (float) $i['prev'] ) / $max * $span;
				$svg .= '<rect x="' . round( $x0 - $pl, 1 ) . '" y="' . ( $y + 17 ) . '" width="' . round( max( (float) $i['prev'] > 0 ? 1.0 : 0.0, $pl ), 1 ) . '" height="7" class="kpr-hb-prev"/>';
			}
		}
		return $svg . '</svg>';
	}

	/* ---------- hooks ---------- */

	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	public static function url( array $r, $mode ) {
		return wp_nonce_url( add_query_arg( array_merge( array( 'action' => self::ACTION, 'mode' => $mode ), KP_Spm_Admin::period_args( $r ) ), admin_url( 'admin-post.php' ) ), self::ACTION );
	}

	/** Buttons above the dashboard (current period is kept). */
	public static function buttons( array $r ) {
		echo '<p class="kp-spm-report-btns">'
			. '<a class="button button-primary" href="' . esc_url( self::url( $r, 'file' ) ) . '">⬇ دانلود فایل گزارش</a> '
			. '<a class="button" target="_blank" rel="noopener" href="' . esc_url( self::url( $r, 'view' ) ) . '">نمایش و چاپ / PDF</a> '
			. '<a class="button" href="' . esc_url( self::url( $r, 'csv' ) ) . '">خروجی اکسل</a>'
			. ' <span class="description">گزارش همین دوره، با معیارها، نمودارها و خلاصهٔ کارکرد هر بازاریاب.</span></p>';
	}

	public static function handle() {
		if ( ! current_user_can( KP_Spm::CAP_VIEW ) ) {
			wp_die( 'دسترسی ندارید.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		$mode = isset( $_GET['mode'] ) ? sanitize_key( wp_unslash( $_GET['mode'] ) ) : 'view';
		$mode = in_array( $mode, array( 'view', 'file', 'csv' ), true ) ? $mode : 'view';
		$d    = self::collect( KP_Spm_Admin::request_period() );
		if ( 'csv' === $mode ) {
			self::csv( $d );
		}
		self::html( $d, 'file' === $mode );
	}

	/* ---------- data ---------- */

	public static function money_text( $v ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( $v ) ), ENT_QUOTES, 'UTF-8' );
	}

	/** Everything the report needs, with the dashboard's scope (supervisor → own team). */
	public static function collect( array $r ) {
		$t     = KP_Spm_Admin::thresholds();
		$rows  = KP_Spm_Admin::sort_rows( KP_Spm_Admin::marketer_rows( $r, $t ), 'sales', 'desc' );
		$scope = KP_Spm_Teams::scope();
		$who   = null === $scope ? 0 : $scope;
		$now   = KP_Spm_Stats::totals( $who, $r['from'], $r['to'] );
		$prev  = KP_Spm_Stats::totals( $who, $r['prev_from'], $r['prev_to'] );
		$lv    = KP_Spm_Levels::all();
		$today = current_time( 'Y-m-d' );
		foreach ( $rows as &$x ) {
			$x['level_name'] = KP_Spm_Levels::name( $x['level'], $lv );
			$x['code']       = KP_Marketer::code_of( $x['uid'] );
			$x['summary']    = self::summarize( $x, array(
				'days'        => $r['days'],
				'total_sales' => $now['sales'],
				'today'       => $today,
				't'           => $t,
				'money'       => array( __CLASS__, 'money_text' ),
				'level'       => $x['level_name'],
				'last_label'  => '' !== $x['last'] ? KP_Jalali::from_ymd( $x['last'] ) : '',
			) );
		}
		unset( $x );
		return array( 'r' => $r, 't' => $t, 'rows' => $rows, 'now' => $now, 'prev' => $prev, 'who' => $who, 'team' => null !== $scope );
	}

	/* ---------- dashboard: per-marketer summaries ---------- */

	public static function render_summaries( array $rows, array $r, $total_sales ) {
		if ( ! current_user_can( KP_Spm::CAP_VIEW ) || ! $rows ) {
			return;
		}
		$t     = KP_Spm_Admin::thresholds();
		$lv    = KP_Spm_Levels::all();
		$vd    = self::verdicts();
		$order = array_flip( array_keys( $vd ) );
		$items = array();
		foreach ( $rows as $x ) {
			$s       = self::summarize( $x, array( 'days' => $r['days'], 'total_sales' => $total_sales, 't' => $t, 'money' => array( __CLASS__, 'money_text' ), 'level' => KP_Spm_Levels::name( $x['level'], $lv ), 'last_label' => '' !== $x['last'] ? KP_Jalali::from_ymd( $x['last'] ) : '' ) );
			$items[] = array( $x, $s );
		}
		// urgent first (follow-up, drop …), then by sales
		usort( $items, function ( $a, $b ) use ( $order ) {
			$c = $order[ $a[1]['verdict'] ] <=> $order[ $b[1]['verdict'] ];
			return $c ? $c : ( $b[0]['sales'] <=> $a[0]['sales'] );
		} );
		$count = array_count_values( wp_list_pluck( wp_list_pluck( $items, 1 ), 'verdict' ) );
		?>
		<details class="kp-hub-panel kp-spm-sums" open>
			<summary><h2 style="display:inline">خلاصهٔ کارکرد بازاریابان</h2>
				<?php foreach ( $vd as $k => $l ) : ?>
					<?php if ( ! empty( $count[ $k ] ) ) : ?><span class="kp-pill kp-pill--<?php echo esc_attr( $l[1] ); ?>"><?php echo esc_html( $l[0] . ': ' . KP_Jalali::fa( $count[ $k ] ) ); ?></span><?php endif; ?>
				<?php endforeach; ?>
			</summary>
			<p class="description">برای هر بازاریاب، کارکرد همین دوره به زبان ساده و یک پیشنهاد. نیازمند پیگیری و افت فروش بالاتر آمده‌اند.</p>
			<div class="kp-spm-sumgrid">
				<?php foreach ( $items as $it ) : list( $x, $s ) = $it; $l = $vd[ $s['verdict'] ]; ?>
					<div class="kp-spm-sum kp-spm-sum--<?php echo esc_attr( $l[1] ); ?>">
						<h3><a href="<?php echo esc_url( KP_Spm::url( array( 'tab' => 'profile', 'user' => (int) $x['uid'] ) + KP_Spm_Admin::period_args( $r ) ) ); ?>"><?php echo esc_html( $x['name'] ); ?></a>
							<span class="kp-pill kp-pill--<?php echo esc_attr( $l[1] ); ?>"><?php echo esc_html( $l[0] ); ?></span></h3>
						<ul>
							<?php foreach ( $s['lines'] as $line ) : ?><li><?php echo esc_html( $line ); ?></li><?php endforeach; ?>
						</ul>
						<?php foreach ( $s['advice'] as $a ) : ?><p class="kp-spm-sum__adv">◄ <?php echo esc_html( $a ); ?></p><?php endforeach; ?>
					</div>
				<?php endforeach; ?>
			</div>
		</details>
		<?php
	}

	/* ---------- report file (HTML) ---------- */

	private static function css() {
		return '*{box-sizing:border-box}body{font-family:Vazirmatn,Vazir,IRANSans,Tahoma,sans-serif;color:#1d2327;background:#f3f4f5;margin:0;font-size:13px;line-height:1.75}'
			. '.kpr-bar{position:sticky;top:0;background:#1d2327;color:#fff;padding:10px 16px;display:flex;gap:12px;align-items:center;flex-wrap:wrap;z-index:2}.kpr-bar button{background:#2e7d32;color:#fff;border:0;padding:7px 14px;border-radius:4px;font:inherit;cursor:pointer}.kpr-bar small{opacity:.8}'
			. '.kpr{max-width:1060px;margin:18px auto;background:#fff;padding:26px 30px;box-shadow:0 1px 4px rgba(0,0,0,.1)}'
			. '.kpr-head{display:flex;justify-content:space-between;gap:20px;border-bottom:3px solid #2e7d32;padding-bottom:10px;margin-bottom:16px}.kpr-head h1{margin:0;font-size:21px}.kpr-head img{max-height:56px}.kpr-muted{color:#646970;font-size:12px}'
			. 'h2{font-size:16px;margin:22px 0 10px;padding-right:8px;border-right:4px solid #2e7d32}'
			. '.kpr-kpis{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:10px}.kpr-kpi{border:1px solid #dcdcde;border-top:3px solid #2271b1;border-radius:8px;padding:8px 12px}.kpr-kpi span{display:block;color:#646970;font-size:12px}.kpr-kpi b{font-size:17px;display:block}.kpr-kpi small{color:#646970}'
			. '.kpr-kpi--ok{border-top-color:#68de7c}.kpr-kpi--warn{border-top-color:#dba617}.kpr-kpi--danger{border-top-color:#d63638}'
			. '.kpr-g{display:inline-block;font-size:11px;padding:0 7px;border-radius:999px;background:#f0f0f1;direction:ltr;unicode-bidi:isolate}.kpr-g--up{background:#e8f5e9;color:#1b5e20}.kpr-g--down{background:#fff1e8;color:#c2410c}'
			. '.kpr-box{border:1px solid #dcdcde;border-radius:8px;padding:12px 14px;margin-bottom:12px;page-break-inside:avoid}'
			. '.kp-spm-chart{display:block;width:100%;height:auto}.kp-spm-chart__bar{fill:#2e7d32}.kp-spm-chart__bar.is-neg{fill:#c2410c}.kp-spm-chart__axis{stroke:#8c8f94}.kp-spm-chart__grid{stroke:#dcdcde;stroke-dasharray:4 4}.kp-spm-chart__lbl,.kp-spm-chart__max{fill:#646970;font-size:12px;font-family:inherit}'
			. '.kpr-hbars{display:block;width:100%;height:auto;font-family:inherit}.kpr-hb-now{fill:#2e7d32}.kpr-hb-prev{fill:#b0bec5}.kpr-hb-l{font-size:12px;fill:#1d2327}.kpr-hb-v,.kpr-hb-t{font-size:11px;fill:#646970}'
			. '.kpr-cols{display:grid;grid-template-columns:repeat(3,1fr);gap:12px}.kpr-cols ol,.kpr-cols ul{margin:0;padding-right:18px}'
			. 'table{width:100%;border-collapse:collapse}th,td{border:1px solid #dcdcde;padding:5px 6px;text-align:center}th{background:#eef5ee}td.t{text-align:right}'
			. '.kpr-pill{display:inline-block;font-size:11px;padding:0 8px;border-radius:999px}.kpr-pill--g{background:#edfaef;color:#00631d}.kpr-pill--b{background:#f0f6fc;color:#0a4b78}.kpr-pill--y{background:#fcf9e8;color:#8a6100}.kpr-pill--r{background:#fcf0f1;color:#b32d2e}'
			. '.kpr-sums{display:grid;grid-template-columns:1fr 1fr;gap:10px}.kpr-sum{border:1px solid #dcdcde;border-right:4px solid #2271b1;border-radius:6px;padding:8px 12px;page-break-inside:avoid}.kpr-sum--g{border-right-color:#68de7c}.kpr-sum--y{border-right-color:#dba617}.kpr-sum--r{border-right-color:#d63638}'
			. '.kpr-sum h3{margin:0 0 4px;font-size:14px}.kpr-sum ul{margin:0;padding-right:18px}.kpr-adv{margin:4px 0 0;color:#0a4b78;font-weight:600}'
			. '@media print{body{background:#fff}.kpr-bar{display:none}.kpr{box-shadow:none;margin:0;max-width:none;padding:0}th,.kpr-kpi,.kpr-pill,.kpr-g,rect{-webkit-print-color-adjust:exact;print-color-adjust:exact}h2{page-break-after:avoid}}'
			. '@page{size:A4;margin:12mm}@media(max-width:760px){.kpr{padding:14px}.kpr-cols,.kpr-sums{grid-template-columns:1fr}.kpr-scroll{overflow-x:auto}}';
	}

	private static function g( $g, $up_is_good = true ) {
		if ( null === $g ) {
			return '<span class="kpr-g">بدون مقایسه</span>';
		}
		$good = $up_is_good ? $g > 0 : $g < 0;
		$cls  = 0.0 === (float) $g ? '' : ( $good ? ' kpr-g--up' : ' kpr-g--down' );
		return '<span class="kpr-g' . $cls . '">' . ( $g > 0 ? '▲ +' : ( $g < 0 ? '▼ ' : '■ ' ) ) . esc_html( KP_Jalali::fa( $g ) ) . '٪</span>';
	}

	private static function kpi( $label, $value, $sub = '', $mod = '' ) {
		echo '<div class="kpr-kpi' . ( $mod ? ' kpr-kpi--' . esc_attr( $mod ) : '' ) . '"><span>' . esc_html( $label ) . '</span><b>' . esc_html( $value ) . '</b>' . ( '' !== $sub ? '<small>' . wp_kses_post( $sub ) . '</small>' : '' ) . '</div>';
	}

	private static function n( $v ) {
		return KP_Jalali::fa( number_format( (float) $v, 0, '.', '٬' ) );
	}

	private static function pct( $v ) {
		return null === $v ? '—' : KP_Jalali::fa( $v ) . '٪';
	}

	private static function html( array $d, $download ) {
		$r     = $d['r'];
		$t     = $d['t'];
		$rows  = $d['rows'];
		$now   = $d['now'];
		$prev  = $d['prev'];
		$vd    = self::verdicts();
		$today = current_time( 'Y-m-d' );
		$name  = KP_Settings::get( 'company_name' ) ? KP_Settings::get( 'company_name' ) : get_bloginfo( 'name' );
		$logo  = KP_Settings::get( 'portal_logo' );
		$file  = 'kp-marketers-report-' . str_replace( '/', '', KP_Jalali::short( $r['from'] ) ) . '-' . str_replace( '/', '', KP_Jalali::short( $r['to'] ) ) . '.html';

		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		if ( $download ) {
			header( 'Content-Disposition: attachment; filename="' . $file . '"' );
		}

		$total   = count( $rows );
		$active  = count( array_filter( $rows, function ( $x ) { return $x['active_days'] > 0; } ) );
		$p_act   = count( array_filter( $rows, function ( $x ) { return $x['prev_active'] > 0; } ) );
		$on      = count( array_filter( $rows, function ( $x ) { return $x['on']; } ) );
		$new_m   = count( array_filter( $rows, function ( $x ) use ( $r ) { return '' !== $x['since'] && $x['since'] >= $r['from'] && $x['since'] <= $r['to']; } ) );
		$conv    = KP_Spm_Admin::conversion( $now['first_orders'], $now['new_customers'] );
		$p_conv  = KP_Spm_Admin::conversion( $prev['first_orders'], $prev['new_customers'] );
		$rep     = KP_Spm_Admin::repeat_rate( $now['repeat_orders'], $now['first_orders'] );
		$growth  = KP_Spm_Stats::growth( $now['sales'], $prev['sales'] );
		$avg     = $active > 0 ? $now['sales'] / $active : 0;
		$count   = array_count_values( array_map( function ( $x ) { return $x['summary']['verdict']; }, $rows ) );
		?>
<!DOCTYPE html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>گزارش عملکرد بازاریابان</title><style><?php echo self::css(); // phpcs:ignore ?></style></head><body>
<?php if ( ! $download ) : ?><div class="kpr-bar"><button type="button" onclick="window.print()">چاپ / ذخیره به‌صورت PDF</button><small>برای فایل PDF، در پنجرهٔ چاپ مقصد را «Save as PDF» بگذارید.</small></div><?php endif; ?>
<div class="kpr">
	<div class="kpr-head">
		<div>
			<h1>گزارش عملکرد بازاریابان</h1>
			<div><b><?php echo esc_html( $name ); ?></b><?php echo $d['team'] ? ' — ' . esc_html( 'تیم ' . wp_get_current_user()->display_name ) : ''; ?></div>
			<div class="kpr-muted">دوره: <?php echo esc_html( KP_Jalali::from_ymd( $r['from'] ) . ' تا ' . KP_Jalali::from_ymd( $r['to'] ) . ' (' . KP_Jalali::fa( $r['days'] ) . ' روز)' ); ?> — مقایسه با <?php echo esc_html( KP_Jalali::from_ymd( $r['prev_from'] ) . ' تا ' . KP_Jalali::from_ymd( $r['prev_to'] ) ); ?></div>
			<div class="kpr-muted">تهیه: <?php echo esc_html( KP_Jalali::from_ymd( $today ) . ' ' . KP_Jalali::fa( current_time( 'H:i' ) ) . ' — ' . wp_get_current_user()->display_name ); ?></div>
		</div>
		<?php if ( $logo ) : ?><img src="<?php echo esc_url( $logo ); ?>" alt=""><?php endif; ?>
	</div>

	<h2>معیارهای کلیدی</h2>
	<div class="kpr-kpis">
		<?php
		self::kpi( 'کل بازاریابان', self::n( $total ), esc_html( self::n( $on ) . ' کد فعال — ' . self::n( $new_m ) . ' تازه‌وارد در دوره' ) );
		self::kpi( 'بازاریابان فعال', self::n( $active ), self::g( KP_Spm_Stats::growth( $active, $p_act ) ) . ' ' . esc_html( 'سهم: ' . self::pct( self::share( $active, $total ) ) ), 'ok' );
		self::kpi( 'بازاریابان غیرفعال', self::n( $total - $active ), '', $total - $active > 0 ? 'warn' : '' );
		self::kpi( 'فروش کل', self::money_text( $now['sales'] ), self::g( $growth ) . ' ' . esc_html( 'قبلی: ' . self::money_text( $prev['sales'] ) ), 'ok' );
		self::kpi( 'میانگین فروش هر بازاریاب فعال', self::money_text( $avg ) );
		self::kpi( 'پورسانت', self::money_text( $now['commission'] ), self::g( KP_Spm_Stats::growth( $now['commission'], $prev['commission'] ) ) . ' ' . esc_html( 'سهم از فروش: ' . self::pct( self::share( $now['commission'], $now['sales'] ) ) ) );
		self::kpi( 'مشتریان جدید', self::n( $now['new_customers'] ), self::g( KP_Spm_Stats::growth( $now['new_customers'], $prev['new_customers'] ) ) );
		self::kpi( 'سفارش‌ها / فروش موفق', self::n( $now['orders'] ) . ' / ' . self::n( $now['first_orders'] + $now['repeat_orders'] ), esc_html( self::n( $now['first_orders'] ) . ' خرید اول، ' . self::n( $now['repeat_orders'] ) . ' مجدد' ) );
		self::kpi( 'نرخ تبدیل', self::pct( $conv ), esc_html( 'قبلی: ' . self::pct( $p_conv ) ) );
		self::kpi( 'نرخ خرید مجدد', self::pct( $rep ) );
		self::kpi( 'امتیاز خالص دوره', self::n( $now['points'] ), self::g( KP_Spm_Stats::growth( $now['points'], $prev['points'] ) ) );
		?>
	</div>

	<h2>نمودارها</h2>
	<?php list( $pts, $bars, $max, $grp ) = KP_Spm_Admin::trend( $d['who'], $r ); ?>
	<div class="kpr-box"><b>روند فروش</b> <span class="kpr-muted">(<?php echo esc_html( $grp ); ?>)</span>
		<?php echo array_filter( wp_list_pluck( $pts, 'value' ) ) ? KP_Spm_Admin::svg_bars( $bars, 'روند فروش', $max > 0 ? self::money_text( $max ) : '' ) : '<p class="kpr-muted">در این دوره فروشی ثبت نشده است.</p>'; // phpcs:ignore -- escaped inside svg_bars ?>
	</div>
	<?php
	$sold = array_slice( array_filter( $rows, function ( $x ) { return $x['sales'] > 0 || $x['prev_sales'] > 0; } ), 0, self::HBARS );
	$hb   = array();
	foreach ( $sold as $x ) {
		$hb[] = array( 'label' => $x['name'], 'value' => $x['sales'], 'prev' => $x['prev_sales'], 'text' => self::money_text( $x['sales'] ) . ( null !== $x['growth'] ? ' (' . KP_Jalali::fa( ( $x['growth'] > 0 ? '+' : '' ) . $x['growth'] ) . '٪)' : '' ) );
	}
	?>
	<div class="kpr-box"><b>فروش به تفکیک بازاریاب</b> <span class="kpr-muted">(<?php echo esc_html( KP_Jalali::fa( count( $hb ) ) ); ?> بازاریاب برتر، مقایسه با دورهٔ قبل)</span>
		<?php echo $hb ? self::svg_hbars( $hb, 'فروش به تفکیک بازاریاب', 760, 'دورهٔ قبل' ) : '<p class="kpr-muted">فروشی نیست.</p>'; // phpcs:ignore -- escaped inside svg_hbars ?>
	</div>
	<?php
	$mix = array();
	foreach ( $vd as $k => $l ) {
		if ( ! empty( $count[ $k ] ) ) {
			$mix[] = array( 'label' => $l[0], 'value' => $count[ $k ], 'text' => KP_Jalali::fa( $count[ $k ] ) . ' نفر (' . self::pct( self::share( $count[ $k ], $total ) ) . ')' );
		}
	}
	$com = array();
	foreach ( array_slice( KP_Spm_Admin::sort_rows( array_filter( $rows, function ( $x ) { return $x['commission'] > 0; } ), 'commission', 'desc' ), 0, 10 ) as $x ) {
		$com[] = array( 'label' => $x['name'], 'value' => $x['commission'], 'text' => self::money_text( $x['commission'] ) );
	}
	?>
	<div class="kpr-box"><b>وضعیت بازاریابان</b>
		<?php echo $mix ? self::svg_hbars( $mix, 'وضعیت بازاریابان' ) : ''; // phpcs:ignore ?>
	</div>
	<?php if ( $com ) : ?>
	<div class="kpr-box"><b>پورسانت دوره</b> <span class="kpr-muted">(۱۰ بازاریاب نخست)</span>
		<?php echo self::svg_hbars( $com, 'پورسانت دوره' ); // phpcs:ignore ?>
	</div>
	<?php endif; ?>

	<?php
	$top  = array_slice( array_filter( $rows, function ( $x ) { return $x['sales'] > 0; } ), 0, (int) $t['top_n'] );
	$drop = KP_Spm_Admin::sort_rows( array_filter( $rows, function ( $x ) { return 'drop' === $x['summary']['verdict']; } ), 'growth', 'asc' );
	$fol  = array_filter( $rows, function ( $x ) { return 'follow' === $x['summary']['verdict']; } );
	?>
	<h2>برترین‌ها، افت و پیگیری</h2>
	<div class="kpr-cols">
		<div class="kpr-box"><b>برترین‌ها (فروش)</b><ol><?php foreach ( $top as $x ) : ?><li><?php echo esc_html( $x['name'] . ' — ' . self::money_text( $x['sales'] ) ); ?> <?php echo self::g( $x['growth'] ); // phpcs:ignore ?></li><?php endforeach; ?></ol><?php echo $top ? '' : '<p class="kpr-muted">فروشی نیست.</p>'; ?></div>
		<div class="kpr-box"><b>افت محسوس (≥ <?php echo esc_html( KP_Jalali::fa( $t['drop_pct'] ) ); ?>٪)</b><ul><?php foreach ( $drop as $x ) : ?><li><?php echo esc_html( $x['name'] . ': ' . self::money_text( $x['prev_sales'] ) . ' ← ' . self::money_text( $x['sales'] ) ); ?></li><?php endforeach; ?></ul><?php echo $drop ? '' : '<p class="kpr-muted">افت محسوسی نیست.</p>'; ?></div>
		<div class="kpr-box"><b>نیازمند پیگیری</b><ul><?php foreach ( $fol as $x ) : ?><li><?php echo esc_html( $x['name'] . ' — ' . KP_Spm_Admin::follow_label( $x['follow'] ) . ( $x['last'] ? ' (آخرین فعالیت ' . KP_Jalali::from_ymd( $x['last'] ) . ')' : '' ) ); ?></li><?php endforeach; ?></ul><?php echo $fol ? '' : '<p class="kpr-muted">همه در جریان‌اند.</p>'; ?></div>
	</div>

	<h2>جدول عملکرد</h2>
	<div class="kpr-scroll"><table>
		<thead><tr><th>#</th><th>بازاریاب</th><th>کد</th><th>سطح</th><th>وضعیت</th><th>روز فعال</th><th>مشتری جدید</th><th>سفارش</th><th>فروش موفق</th><th>مبلغ فروش</th><th>سهم</th><th>رشد</th><th>پورسانت</th><th>امتیاز</th><th>نرخ تبدیل</th></tr></thead>
		<tbody>
		<?php foreach ( $rows as $i => $x ) : $l = $vd[ $x['summary']['verdict'] ]; ?>
			<tr><td><?php echo esc_html( KP_Jalali::fa( $i + 1 ) ); ?></td><td class="t"><?php echo esc_html( $x['name'] ); ?></td><td dir="ltr"><?php echo esc_html( $x['code'] ); ?></td><td><?php echo esc_html( $x['level_name'] ); ?></td>
				<td><span class="kpr-pill kpr-pill--<?php echo esc_attr( $l[1] ); ?>"><?php echo esc_html( $l[0] ); ?></span></td>
				<td><?php echo esc_html( self::n( $x['active_days'] ) ); ?></td><td><?php echo esc_html( self::n( $x['new_customers'] ) ); ?></td><td><?php echo esc_html( self::n( $x['orders'] ) ); ?></td>
				<td><?php echo esc_html( self::n( $x['sales_count'] ) ); ?></td><td><?php echo esc_html( self::money_text( $x['sales'] ) ); ?></td><td><?php echo esc_html( self::pct( self::share( $x['sales'], $now['sales'] ) ) ); ?></td>
				<td><?php echo self::g( $x['growth'] ); // phpcs:ignore ?></td><td><?php echo esc_html( self::money_text( $x['commission'] ) ); ?></td><td><?php echo esc_html( self::n( $x['points'] ) ); ?></td><td><?php echo esc_html( self::pct( $x['conversion'] ) ); ?></td></tr>
		<?php endforeach; ?>
		<?php if ( ! $rows ) : ?><tr><td colspan="15">هنوز بازاریابی نیست.</td></tr><?php endif; ?>
		</tbody>
	</table></div>

	<h2>خلاصهٔ کارکرد هر بازاریاب</h2>
	<div class="kpr-sums">
		<?php foreach ( $rows as $x ) : $s = $x['summary']; $l = $vd[ $s['verdict'] ]; ?>
			<div class="kpr-sum kpr-sum--<?php echo esc_attr( $l[1] ); ?>">
				<h3><?php echo esc_html( $x['name'] ); ?> <span class="kpr-pill kpr-pill--<?php echo esc_attr( $l[1] ); ?>"><?php echo esc_html( $l[0] ); ?></span></h3>
				<ul><?php foreach ( $s['lines'] as $line ) : ?><li><?php echo esc_html( $line ); ?></li><?php endforeach; ?></ul>
				<?php foreach ( $s['advice'] as $a ) : ?><p class="kpr-adv">◄ <?php echo esc_html( $a ); ?></p><?php endforeach; ?>
			</div>
		<?php endforeach; ?>
	</div>

	<p class="kpr-muted" style="margin-top:18px">تعریف‌ها: «فعال» یعنی دست‌کم یک فعالیت ثبت‌شده در دوره. «فروش» مبلغ خالص سفارش‌های تکمیل‌شده (منهای حمل، مالیات و بازپرداخت) است. «نرخ تبدیل» = اولین خریدهای تکمیل‌شده ÷ مشتریان جدید همان دوره. «رشد» با دورهٔ قبلیِ هم‌اندازه مقایسه می‌شود. «نیازمند پیگیری»: بی‌فعالیت <?php echo esc_html( KP_Jalali::fa( $t['idle_days'] ) ); ?> روز یا بیشتر، یا فعال ولی بدون فروش. «افت فروش»: دست‌کم <?php echo esc_html( KP_Jalali::fa( $t['drop_pct'] ) ); ?>٪ کمتر از دورهٔ قبل. «رو به رشد»: رشد <?php echo esc_html( KP_Jalali::fa( self::GROWTH ) ); ?>٪ یا بیشتر، یا فروش تازه.</p>
</div>
</body></html>
		<?php
		exit;
	}

	/* ---------- Excel (CSV) ---------- */

	public static function csv_header() {
		return array( 'بازاریاب', 'کد', 'کد فعال', 'سطح', 'وضعیت', 'عضویت', 'آخرین فعالیت', 'روز فعال', 'مشتری جدید', 'سفارش', 'خرید اول', 'خرید مجدد', 'فروش موفق', 'مبلغ فروش', 'فروش دورهٔ قبل', 'رشد ٪', 'سهم از فروش ٪', 'پورسانت', 'امتیاز', 'نرخ تبدیل ٪', 'خلاصه', 'پیشنهاد' );
	}

	private static function csv( array $d ) {
		$r = $d['r'];
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="kp-marketers-' . str_replace( '/', '', KP_Jalali::short( $r['from'] ) ) . '-' . str_replace( '/', '', KP_Jalali::short( $r['to'] ) ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, array( 'گزارش عملکرد بازاریابان', KP_Jalali::short( $r['from'] ) . ' تا ' . KP_Jalali::short( $r['to'] ) ) );
		fputcsv( $out, self::csv_header() );
		$vd = self::verdicts();
		foreach ( $d['rows'] as $x ) {
			fputcsv( $out, array(
				$x['name'], $x['code'], $x['on'] ? 'بله' : 'خیر', $x['level_name'], $vd[ $x['summary']['verdict'] ][0],
				$x['since'] ? KP_Jalali::short( $x['since'] ) : '', $x['last'] ? KP_Jalali::short( $x['last'] ) : '',
				$x['active_days'], $x['new_customers'], $x['orders'], $x['first_orders'], $x['repeat_orders'], $x['sales_count'],
				$x['sales'], $x['prev_sales'], null === $x['growth'] ? '' : $x['growth'], (string) self::share( $x['sales'], $d['now']['sales'] ),
				$x['commission'], $x['points'], null === $x['conversion'] ? '' : $x['conversion'],
				implode( ' ', $x['summary']['lines'] ), implode( ' ', $x['summary']['advice'] ),
			) );
		}
		fclose( $out ); // phpcs:ignore
		exit;
	}
}
