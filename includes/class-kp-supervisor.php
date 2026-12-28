<?php
defined( 'ABSPATH' ) || exit;

/**
 * سرپرست فروش — the supervisor as a person: who they are, their team and their own panel.
 *
 *  - Admin: «بازاریابان ← سرپرستان» creates a supervisor (by mobile), picks the marketers of the
 *    team, the region and a monthly sales target. Creating / removing a supervisor needs
 *    KP_Spm::CAP_MANAGE, because the role may register invoices; the team itself can be changed by
 *    anyone who manages the shop (as in the marketer form).
 *  - Account: «پنل سرپرست» shows the team's month: sales against the target, customer coverage,
 *    each marketer's result, overdue follow-ups and invoices waiting for review.
 *  - A marketer may be promoted: the marketer role, code and customers stay and the supervisor role
 *    is added. A supervisor is never a member of a team (two levels only).
 * Access to other marketers' data is decided by KP_Spm_Teams (scope), not here.
 */
class KP_Supervisor {

	const EP     = 'kp-supervisor';
	const REGION = 'kp_sup_region';   // supervisor meta
	const TARGET = 'kp_sup_target';   // supervisor meta: monthly team sales target
	const SINCE  = 'kp_sup_since';

	/* ---------- pure helpers (unit-tested) ---------- */

	/** Percent of a target reached (null = no target). */
	public static function target_pct( $sales, $target ) {
		return (float) $target > 0 ? (int) round( 100 * max( 0, (float) $sales ) / (float) $target ) : null;
	}

	/** Share of the customers that bought in the period (null = no customers). */
	public static function coverage( $active, $all ) {
		return (int) $all > 0 ? (int) min( 100, round( 100 * (int) $active / (int) $all ) ) : null;
	}

	/** Amount typed by the manager («۵۰۰٬۰۰۰٬۰۰۰») → '' or a positive number as string. */
	public static function clean_amount( $raw ) {
		$n = preg_replace( '/[^0-9]/', '', KP_Auth::normalize_digits( (string) $raw ) );
		$n = ltrim( substr( $n, 0, 15 ), '0' );
		return $n;
	}

	/** What a save changes: array( ids to add, ids to release ). */
	public static function team_diff( array $current, array $wanted ) {
		$current = array_map( 'intval', $current );
		$wanted  = array_values( array_unique( array_filter( array_map( 'intval', $wanted ) ) ) );
		return array( array_values( array_diff( $wanted, $current ) ), array_values( array_diff( $current, $wanted ) ) );
	}

	/* ---------- the supervisor ---------- */

	public static function is_supervisor( $uid = 0 ) {
		$uid = $uid ? $uid : get_current_user_id();
		return $uid && KP_Spm_Teams::is_supervisor( $uid );
	}

	/** Turn a customer or a marketer into a supervisor. */
	public static function make( $uid ) {
		$u = get_userdata( $uid );
		if ( ! $u ) {
			return new WP_Error( 'kp', 'کاربر یافت نشد.' );
		}
		if ( self::is_supervisor( $uid ) ) {
			return true;
		}
		if ( KP_Auth::is_staff( $u ) ) {
			return new WP_Error( 'kp', 'حساب کارکنان را نمی‌توان سرپرست کرد؛ برای سرپرست حساب جدا با شمارهٔ موبایل بسازید.' );
		}
		if ( in_array( KP_ROLE, (array) $u->roles, true ) ) {
			return new WP_Error( 'kp', 'این کاربر همکار (فروشگاه) است؛ سرپرست باید حساب جدا داشته باشد.' );
		}
		if ( KP_Marketer::is_marketer( $uid ) ) {
			$u->add_role( KP_Spm_Invoices::ROLE ); // keeps the code, customers and commissions
		} else {
			$u->set_role( KP_Spm_Invoices::ROLE );
		}
		KP_Marketer::unassign( $uid );                     // a supervisor is nobody's customer
		delete_user_meta( $uid, KP_Spm_Teams::META );      // … and in nobody's team
		delete_user_meta( $uid, KP_Colleague_Request::META );
		update_user_meta( $uid, self::SINCE, current_time( 'mysql' ) );
		return true;
	}

	/** Take the role back: the team is released, a marketer stays a marketer, others become customers. */
	public static function remove( $uid ) {
		$u = get_userdata( $uid );
		if ( ! $u || ! self::is_supervisor( $uid ) ) {
			return new WP_Error( 'kp', 'این کاربر سرپرست نیست.' );
		}
		self::release_team( $uid );
		if ( count( (array) $u->roles ) > 1 ) {
			$u->remove_role( KP_Spm_Invoices::ROLE );
		} else {
			$u->set_role( 'customer' );
		}
		return true;
	}

	/** Also runs when the account is deleted, so no marketer points to a missing supervisor. */
	public static function release_team( $uid ) {
		delete_metadata( 'user', 0, KP_Spm_Teams::META, (string) (int) $uid, true );
	}

	/** Set the whole team. Returns the IDs really in the team afterwards. */
	public static function set_team( $uid, array $wanted ) {
		list( $add, $drop ) = self::team_diff( KP_Spm_Teams::team_of( $uid ), $wanted );
		foreach ( $drop as $mid ) {
			KP_Spm_Teams::assign( $mid, 0 );
		}
		foreach ( $add as $mid ) {
			if ( KP_Marketer::is_marketer( $mid ) ) {
				KP_Spm_Teams::assign( $mid, $uid );
			}
		}
		return KP_Spm_Teams::team_of( $uid );
	}

	/** Marketers that may be in a team: every marketer who is not a supervisor. */
	private static function candidates() {
		return array_values( array_filter( KP_Marketer::marketers(), function ( $m ) {
			return ! KP_Spm_Teams::is_supervisor( $m->ID );
		} ) );
	}

	/** The team's supervisor if they still hold the role, else 0. */
	public static function valid_supervisor_of( $mid ) {
		$s = KP_Spm_Teams::supervisor_of( $mid );
		return $s && KP_Spm_Teams::is_supervisor( $s ) ? $s : 0;
	}

	/** This Jalali month until today, compared with the same days of the month before. */
	public static function month_period() {
		$today = current_time( 'Y-m-d' );
		list( $jy, $jm ) = KP_Jalali::gregorian_to_jalali( (int) substr( $today, 0, 4 ), (int) substr( $today, 5, 2 ), (int) substr( $today, 8, 2 ) );
		$from = KP_Jalali::parse( sprintf( '%04d/%02d/01', $jy, $jm ) );
		$pf   = KP_Jalali::parse( 1 === (int) $jm ? sprintf( '%04d/12/01', $jy - 1 ) : sprintf( '%04d/%02d/01', $jy, $jm - 1 ) );
		$days = KP_Spm_Admin::days_between( $from, $today ) + 1;
		$last = gmdate( 'Y-m-d', strtotime( $from . ' 00:00:00 UTC' ) - DAY_IN_SECONDS );
		$to   = gmdate( 'Y-m-d', strtotime( $pf . ' 00:00:00 UTC' ) + ( $days - 1 ) * DAY_IN_SECONDS );
		$name = KP_Jalali::months();
		return array(
			'period'    => 'custom',
			'from'      => $from,
			'to'        => $today,
			'prev_from' => $pf,
			'prev_to'   => min( $to, $last ),
			'days'      => $days,
			'error'     => false,
			'label'     => $name[ $jm - 1 ] . ' ' . KP_Jalali::fa( $jy ),
		);
	}

	/* ---------- hooks ---------- */

	public static function init() {
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'menu' ), 26 );
		add_filter( 'woocommerce_endpoint_' . self::EP . '_title', function () { return 'پنل سرپرست فروش'; } );
		add_action( 'woocommerce_account_' . self::EP . '_endpoint', array( __CLASS__, 'page' ) );
		add_action( 'woocommerce_account_dashboard', array( __CLASS__, 'dashboard_card' ), 2 );
		add_action( 'deleted_user', array( __CLASS__, 'release_team' ) );
		add_action( 'admin_post_kp_sup_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_kp_sup_remove', array( __CLASS__, 'handle_remove' ) );
	}

	public static function url() {
		return wc_get_account_endpoint_url( self::EP );
	}

	public static function menu( $items ) {
		if ( ! self::is_supervisor() ) {
			return $items;
		}
		$out = array();
		foreach ( $items as $k => $v ) {
			$out[ $k ] = $v;
			if ( 'dashboard' === $k ) {
				$out[ self::EP ] = 'پنل سرپرست';
			}
		}
		return $out;
	}

	/* ---------- account: card and panel ---------- */

	public static function dashboard_card() {
		$uid = get_current_user_id();
		if ( ! self::is_supervisor( $uid ) ) {
			return;
		}
		$team = KP_Spm_Teams::team_of( $uid );
		$r    = self::month_period();
		$now  = KP_Spm_Stats::totals( $team, $r['from'], $r['to'] );
		echo '<section class="kp-card kp-mkt-mini kp-acc"><div><h3>🧭 سرپرست فروش</h3><p class="kp-muted">تیم شما: <b>' . esc_html( KP_Jalali::fa( count( $team ) ) ) . ' بازاریاب</b> · فروش ' . esc_html( $r['label'] ) . ': <b>' . wp_kses_post( wc_price( $now['sales'] ) ) . '</b></p></div><a class="kp-btn-primary" href="' . esc_url( self::url() ) . '">ورود به پنل</a></section>';
	}

	/** Invoices the team sent that wait for this supervisor. */
	private static function waiting_invoices( array $team ) {
		return KP_Spm::on( 'invoices' ) ? KP_Spm_Invoices::query( array( 'review' => 1, 'page' => 1, 'scope' => $team ) ) : array( array(), 0, null );
	}

	public static function waiting_count( $uid ) {
		$w = self::waiting_invoices( KP_Spm_Teams::team_of( $uid ) );
		return (int) $w[1];
	}

	private static function growth_html( $g ) {
		if ( null === $g ) {
			return '';
		}
		return '<small class="' . ( $g < 0 ? 'kp-sup-down' : 'kp-sup-up' ) . '">' . ( $g < 0 ? '▼ ' : '▲ ' ) . esc_html( KP_Jalali::fa( abs( $g ) ) ) . '٪</small>';
	}

	public static function page() {
		$uid = get_current_user_id();
		if ( ! self::is_supervisor( $uid ) ) {
			echo '<div class="kp-empty">این بخش ویژهٔ سرپرستان فروش است.</div>';
			return;
		}
		$r    = self::month_period();
		$team = KP_Spm_Teams::team_of( $uid );
		$now  = KP_Spm_Stats::totals( $team, $r['from'], $r['to'] );
		$prev = KP_Spm_Stats::totals( $team, $r['prev_from'], $r['prev_to'] );
		$rows = KP_Spm_Admin::sort_rows( KP_Spm_Admin::marketer_rows( $r, KP_Spm_Admin::thresholds(), $team ), 'sales', 'desc' );
		$crm  = KP_Spm::on( 'crm' );
		$all  = 0;
		$act  = 0;
		$late = 0;
		foreach ( $rows as $i => $x ) {
			$rows[ $i ]['cust']   = KP_Spm_Admin::referred_count( $x['uid'] );
			$rows[ $i ]['bought'] = KP_Spm_Admin::active_customers( $x['uid'], $r['from'], $r['to'] );
			$rows[ $i ]['late']   = 0;
			if ( $crm ) {
				list( , $rows[ $i ]['late'] ) = KP_Spm_Crm::query( array( 'marketer' => $x['uid'], 'overdue' => 1, 'per' => 1 ) );
			}
			$all  += $rows[ $i ]['cust'];
			$act  += $rows[ $i ]['bought'];
			$late += $rows[ $i ]['late'];
		}
		$follow = array_filter( $rows, function ( $x ) { return $x['on'] && ( '' !== $x['follow'] || $x['late'] ); } );
		$target = (float) get_user_meta( $uid, self::TARGET, true );
		$pct    = self::target_pct( $now['sales'], $target );
		$cov    = self::coverage( $act, $all );
		$region = (string) get_user_meta( $uid, self::REGION, true );
		list( $inv, $inv_n ) = self::waiting_invoices( $team );
		?>
		<div class="kp-acc kp-mkt kp-sup">
			<section class="kp-mkt-hero">
				<div class="kp-mkt-hero__main">
					<span class="kp-mkt-hero__label">سرپرست فروش<?php echo '' !== $region ? ' — ' . esc_html( $region ) : ''; ?></span>
					<b class="kp-sup-name"><?php echo esc_html( KP_Marketer::name_of( $uid ) ); ?></b>
					<span class="kp-mkt-hero__rate"><?php echo esc_html( KP_Jalali::fa( count( $team ) ) ); ?> بازاریاب در تیم شما</span>
				</div>
				<div class="kp-sup-target">
					<span>فروش تیم در <?php echo esc_html( $r['label'] ); ?></span>
					<b><?php echo wp_kses_post( wc_price( $now['sales'] ) ); ?></b>
					<?php if ( null !== $pct ) : ?>
						<div class="kp-bar kp-bar--light"><span style="width:<?php echo (int) min( 100, $pct ); ?>%"></span></div>
						<small><?php echo esc_html( KP_Jalali::fa( $pct ) ); ?>٪ از هدف <?php echo wp_kses_post( wc_price( $target ) ); ?></small>
					<?php else : ?>
						<small>هدف ماهانه هنوز تعیین نشده است.</small>
					<?php endif; ?>
				</div>
			</section>
			<?php if ( ! $team ) : ?>
				<div class="kp-alert kp-alert--warn">هنوز بازاریابی به تیم شما وصل نشده است. مدیر فروشگاه باید در «بازاریابان ← سرپرستان» تیم شما را بچیند.</div>
			<?php endif; ?>

			<nav class="kp-mkt-nav" aria-label="بخش‌های پنل" hidden></nav>

			<section class="kp-stats kp-mkt-stats" id="kp-sup-summary" data-nav="خلاصه">
				<div class="kp-stat kp-stat--green"><span class="kp-stat__label">فروش این ماه</span><b class="kp-stat__value"><?php echo wp_kses_post( wc_price( $now['sales'] ) ); ?></b><?php echo wp_kses_post( self::growth_html( KP_Spm_Stats::growth( $now['sales'], $prev['sales'] ) ) ); ?><small>نسبت به همین روزها در ماه پیش</small></div>
				<div class="kp-stat"><span class="kp-stat__label">سپارش‌ها</span><b class="kp-stat__value"><?php echo esc_html( KP_Jalali::fa( (int) $now['orders'] ) ); ?></b><small>ماه پیش: <?php echo esc_html( KP_Jalali::fa( (int) $prev['orders'] ) ); ?></small></div>
				<div class="kp-stat"><span class="kp-stat__label">مشتری تازه</span><b class="kp-stat__value"><?php echo esc_html( KP_Jalali::fa( (int) $now['new_customers'] ) ); ?></b><small>ماه پیش: <?php echo esc_html( KP_Jalali::fa( (int) $prev['new_customers'] ) ); ?></small></div>
				<div class="kp-stat"><span class="kp-stat__label">پوشش مشتریان</span><b class="kp-stat__value"><?php echo null === $cov ? '—' : esc_html( KP_Jalali::fa( $cov ) ) . '٪'; ?></b><small><?php echo esc_html( KP_Jalali::fa( $act ) . ' از ' . KP_Jalali::fa( $all ) ); ?> مشتری این ماه خرید کرده</small></div>
				<div class="kp-stat"><span class="kp-stat__label">نیازمند پیگیری</span><b class="kp-stat__value"><?php echo esc_html( KP_Jalali::fa( count( $follow ) ) ); ?></b><small>بازاریاب<?php echo $late ? '، ' . esc_html( KP_Jalali::fa( $late ) ) . ' پیگیری عقب‌افتاده' : ''; ?></small></div>
			</section>

			<section class="kp-card" id="kp-sup-team" data-nav="بازاریابان من">
				<div class="kp-card__head"><h3>بازاریابان زیرگروه شما</h3><span><?php echo esc_html( $r['label'] ); ?></span></div>
				<?php if ( ! $rows ) : ?>
					<p class="kp-muted">بازاریابی در تیم شما نیست.</p>
				<?php else : ?>
					<div class="kp-table-wrap"><table class="kp-table kp-table--cards">
						<thead><tr><th>بازاریاب</th><th>فروش ماه</th><th>سپارش</th><th>مشتری تازه</th><th>پوشش</th><th>وضعیت</th><th></th></tr></thead>
						<tbody>
						<?php foreach ( $rows as $x ) : $mob = (string) get_user_meta( $x['uid'], 'kp_mobile', true ); $c = self::coverage( $x['bought'], $x['cust'] ); ?>
							<tr>
								<td class="kp-td-main"><b><?php echo esc_html( $x['name'] ); ?></b><br><small class="kp-muted">کد <span dir="ltr"><?php echo esc_html( KP_Marketer::code_of( $x['uid'] ) ); ?></span><?php echo $x['on'] ? '' : ' — غیرفعال'; ?></small></td>
								<td data-label="فروش ماه"><b><?php echo wp_kses_post( wc_price( $x['sales'] ) ); ?></b> <?php echo wp_kses_post( self::growth_html( $x['growth'] ) ); ?></td>
								<td data-label="سپارش"><?php echo esc_html( KP_Jalali::fa( (int) $x['orders'] ) ); ?></td>
								<td data-label="مشتری تازه"><?php echo esc_html( KP_Jalali::fa( (int) $x['new_customers'] ) ); ?></td>
								<td data-label="پوشش"><?php echo null === $c ? '—' : esc_html( KP_Jalali::fa( $c ) ) . '٪ <small class="kp-muted">(' . esc_html( KP_Jalali::fa( $x['bought'] ) . ' از ' . KP_Jalali::fa( $x['cust'] ) ) . ')</small>'; ?></td>
								<td data-label="وضعیت"><?php
									if ( ! $x['on'] ) {
										echo '<span class="kp-chip kp-chip--off">کد غیرفعال</span>';
									} elseif ( '' !== $x['follow'] ) {
										echo '<span class="kp-chip kp-chip--off">' . esc_html( KP_Spm_Admin::follow_label( $x['follow'] ) ) . '</span>';
									} else {
										echo '<span class="kp-chip kp-chip--on">در جریان</span>';
									}
									echo $x['late'] ? '<br><small class="kp-sup-down">' . esc_html( KP_Jalali::fa( $x['late'] ) ) . ' پیگیری عقب‌افتاده</small>' : '';
								?></td>
								<td class="kp-td-action"><?php if ( $mob ) : ?><a class="kp-btn-ghost" href="tel:<?php echo esc_attr( $mob ); ?>">تماس</a> <?php endif; ?><?php if ( current_user_can( KP_Spm::CAP_VIEW ) ) : ?><a class="kp-btn-ghost" href="<?php echo esc_url( KP_Spm::url( array( 'tab' => 'profile', 'user' => $x['uid'] ) ) ); ?>">جزئیات</a><?php endif; ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table></div>
				<?php endif; ?>
				<?php if ( current_user_can( KP_Spm::CAP_VIEW ) ) : ?><p><a class="kp-btn-ghost" href="<?php echo esc_url( KP_Spm::url() ); ?>">گزارش کامل تیم در مرکز عملکرد</a></p><?php endif; ?>
			</section>

			<?php if ( KP_Spm::on( 'invoices' ) && current_user_can( KP_Spm_Invoices::CAP ) ) : ?>
			<section class="kp-card" id="kp-sup-inv" data-nav="فاکتورها">
				<div class="kp-card__head"><h3>فاکتورهای در انتظار بررسی</h3><span><?php echo esc_html( KP_Jalali::fa( $inv_n ) ); ?> فاکتور</span></div>
				<?php if ( ! $inv ) : ?>
					<p class="kp-muted">فاکتوری از تیم شما در انتظار بررسی نیست.</p>
				<?php else : ?>
					<div class="kp-table-wrap"><table class="kp-table kp-table--cards">
						<thead><tr><th>فاکتور</th><th>بازاریاب</th><th>مشتری</th><th>مبلغ</th><th></th></tr></thead>
						<tbody>
						<?php foreach ( array_slice( $inv, 0, 10 ) as $i ) : ?>
							<tr>
								<td class="kp-td-main"><b dir="ltr"><?php echo esc_html( $i->invoice_no ); ?></b><br><small class="kp-muted"><?php echo esc_html( KP_Jalali::from_ymd( $i->invoice_date ) ); ?></small></td>
								<td data-label="بازاریاب"><?php echo esc_html( KP_Marketer::name_of( $i->marketer_id ) ); ?></td>
								<td data-label="مشتری"><?php echo esc_html( '' !== (string) $i->customer_name ? $i->customer_name : '—' ); ?></td>
								<td data-label="مبلغ"><?php echo wp_kses_post( wc_price( $i->amount ) ); ?></td>
								<td class="kp-td-action"><a class="kp-btn-ghost" href="<?php echo esc_url( KP_Spm_Invoices::url( array( 'view' => (int) $i->id ) ) ); ?>">بررسی</a></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table></div>
				<?php endif; ?>
				<p><a class="kp-btn-primary" href="<?php echo esc_url( KP_Spm_Invoices::url( array( 'edit' => 'new' ) ) ); ?>">+ ثبت فاکتور فروش</a> <a class="kp-btn-ghost" href="<?php echo esc_url( KP_Spm_Invoices::url() ); ?>">همهٔ فاکتورهای تیم</a></p>
			</section>
			<?php endif; ?>
		</div>
		<?php
	}

	/* ---------- admin: «بازاریابان ← سرپرستان» ---------- */

	public static function admin_url( array $args = array() ) {
		return KP_Marketer::admin_url( array( 'tab' => 'supervisors' ) + $args );
	}

	/** Creating or removing a supervisor hands out invoice rights. */
	private static function can_manage() {
		return current_user_can( KP_Spm::CAP_MANAGE );
	}

	public static function render_admin() {
		$uid = isset( $_GET['user'] ) ? absint( $_GET['user'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- read-only view
		if ( ( $uid && self::is_supervisor( $uid ) ) || ( isset( $_GET['new'] ) && self::can_manage() ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::render_form( isset( $_GET['new'] ) ? 0 : $uid ); // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$r    = self::month_period();
		$list = KP_Spm_Teams::supervisors();
		$free = array_filter( self::candidates(), function ( $m ) { return ! self::valid_supervisor_of( $m->ID ); } );
		?>
		<p style="margin:14px 0"><?php if ( self::can_manage() ) : ?><a class="button button-primary" href="<?php echo esc_url( self::admin_url( array( 'new' => 1 ) ) ); ?>">+ افزودن سرپرست فروش</a><?php else : ?><span class="description">افزودن و برداشتن سرپرست فقط برای مدیر کل است؛ تیم‌ها را می‌توانید بچینید.</span><?php endif; ?></p>
		<?php if ( $list && $free ) : ?>
			<div class="notice notice-warning inline"><p><?php echo esc_html( KP_Jalali::fa( count( $free ) ) ); ?> بازاریاب در تیم هیچ سرپرستی نیست: <?php echo esc_html( implode( '، ', array_map( function ( $m ) { return KP_Marketer::name_of( $m->ID ); }, array_slice( $free, 0, 10 ) ) ) . ( count( $free ) > 10 ? ' …' : '' ) ); ?></p></div>
		<?php endif; ?>
		<table class="widefat striped">
			<thead><tr><th>سرپرست</th><th>منطقه</th><th>بازاریابان زیرگروه</th><th>فروش تیم در <?php echo esc_html( $r['label'] ); ?></th><th>هدف ماهانه</th><th>فاکتور در انتظار</th><th></th></tr></thead>
			<tbody>
			<?php if ( ! $list ) : ?><tr><td colspan="7">هنوز سرپرستی تعریف نشده است. با «افزودن سرپرست فروش» شروع کنید.</td></tr><?php endif; ?>
			<?php
			foreach ( $list as $u ) :
				$team   = KP_Spm_Teams::team_of( $u->ID );
				$now    = KP_Spm_Stats::totals( $team, $r['from'], $r['to'] );
				$target = (float) get_user_meta( $u->ID, self::TARGET, true );
				$pct    = self::target_pct( $now['sales'], $target );
				$region = (string) get_user_meta( $u->ID, self::REGION, true );
				$wait   = self::waiting_invoices( $team );
				?>
				<tr>
					<td><b><?php echo esc_html( KP_Marketer::name_of( $u->ID ) ); ?></b><?php echo KP_Marketer::is_marketer( $u->ID ) ? ' <span class="kp-badge">بازاریاب هم هست</span>' : ''; ?><br><small dir="ltr"><?php echo esc_html( get_user_meta( $u->ID, 'kp_mobile', true ) ); ?></small></td>
					<td><?php echo esc_html( '' !== $region ? $region : '—' ); ?></td>
					<td><b><?php echo esc_html( KP_Jalali::fa( count( $team ) ) ); ?></b><?php echo $team ? '<br><small>' . esc_html( implode( '، ', array_map( array( 'KP_Marketer', 'name_of' ), $team ) ) ) . '</small>' : ''; ?></td>
					<td><?php echo wp_kses_post( wc_price( $now['sales'] ) ); ?></td>
					<td><?php echo $target > 0 ? wp_kses_post( wc_price( $target ) ) . ' <small>(' . esc_html( KP_Jalali::fa( $pct ) ) . '٪)</small>' : '—'; ?></td>
					<td><?php echo esc_html( KP_Jalali::fa( (int) $wait[1] ) ); ?></td>
					<td><a class="button button-small" href="<?php echo esc_url( self::admin_url( array( 'user' => $u->ID ) ) ); ?>">تیم و ویرایش</a></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description">سرپرست با شمارهٔ موبایل و کد پیامکی وارد می‌شود، در «حساب من ← پنل سرپرست» فقط تیم خودش را می‌بیند، قیمت همکار را می‌بیند و با همان خرید می‌کند و فاکتورهای تیمش را بررسی و ثبت می‌کند.</p>
		<?php
	}

	private static function render_form( $uid ) {
		$team = $uid ? KP_Spm_Teams::team_of( $uid ) : array();
		?>
		<div class="kp-box">
			<h2><?php echo $uid ? 'سرپرست فروش — ' . esc_html( KP_Marketer::name_of( $uid ) ) : 'افزودن سرپرست فروش'; ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="kp_sup_save"><input type="hidden" name="user" value="<?php echo (int) $uid; ?>">
				<?php wp_nonce_field( 'kp_sup_save' ); ?>
				<table class="form-table">
					<?php if ( ! $uid ) : ?>
						<tr><th>شمارهٔ موبایل <span style="color:#b32d2e">*</span></th><td><input type="text" name="mobile" class="regular-text" dir="ltr" placeholder="09123456789" required><p class="description">اگر حسابی با این شماره نباشد ساخته می‌شود. مشتری عادی به سرپرست تبدیل می‌شود؛ بازاریاب با حفظ کد و مشتریانش سرپرست هم می‌شود. حساب کارکنان و همکاران پذیرفته نیست.</p></td></tr>
						<tr><th>نام و نام خانوادگی</th><td><input type="text" name="first_name" placeholder="نام" class="regular-text"> <input type="text" name="last_name" placeholder="نام خانوادگی" class="regular-text"></td></tr>
					<?php endif; ?>
					<tr><th>منطقه / مسیر</th><td><input type="text" name="region" class="regular-text" maxlength="120" value="<?php echo esc_attr( $uid ? get_user_meta( $uid, self::REGION, true ) : '' ); ?>" placeholder="مثلاً غرب تهران"></td></tr>
					<tr><th>هدف فروش ماهانهٔ تیم (<?php echo esc_html( get_woocommerce_currency_symbol() ); ?>)</th><td><input type="text" name="target" dir="ltr" inputmode="numeric" value="<?php echo esc_attr( $uid ? get_user_meta( $uid, self::TARGET, true ) : '' ); ?>"><p class="description">پیشرفت هدف در پنل سرپرست دیده می‌شود. خالی = بدون هدف.</p></td></tr>
					<tr><th>بازاریابان زیرگروه</th><td>
						<?php $c = self::candidates(); ?>
						<?php if ( ! $c ) : ?><p class="description">هنوز بازاریابی نیست.</p><?php endif; ?>
						<fieldset style="max-height:320px;overflow:auto">
						<?php foreach ( $c as $m ) : $s = self::valid_supervisor_of( $m->ID ); ?>
							<label style="display:block;margin:4px 0"><input type="checkbox" name="team[]" value="<?php echo (int) $m->ID; ?>" <?php checked( in_array( (int) $m->ID, $team, true ) ); ?>> <?php echo esc_html( KP_Marketer::name_of( $m->ID ) ); ?> <code dir="ltr"><?php echo esc_html( KP_Marketer::code_of( $m->ID ) ); ?></code><?php echo $s && $s !== (int) $uid ? ' <small style="color:#8a6d00">اکنون در تیم ' . esc_html( KP_Marketer::name_of( $s ) ) . '</small>' : ''; ?></label>
						<?php endforeach; ?>
						</fieldset>
						<p class="description">هر بازاریاب فقط یک سرپرست دارد؛ انتخاب بازاریابِ تیم دیگر، او را به این تیم می‌آورد.</p>
					</td></tr>
				</table>
				<?php submit_button( $uid ? 'ذخیره' : 'افزودن سرپرست' ); ?>
			</form>
			<?php if ( $uid && self::can_manage() ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('سرپرستی این کاربر برداشته شود؟ بازاریابان تیم بدون سرپرست می‌شوند.');">
					<input type="hidden" name="action" value="kp_sup_remove"><input type="hidden" name="user" value="<?php echo (int) $uid; ?>">
					<?php wp_nonce_field( 'kp_sup_remove_' . $uid ); ?>
					<button class="button-link-delete">برداشتن سرپرستی</button>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function back( $msg, array $args = array(), $err = false ) {
		$args['kp_msg'] = rawurlencode( $msg );
		if ( $err ) {
			$args['kp_err'] = 1;
		}
		wp_safe_redirect( self::admin_url( $args ) );
		exit;
	}

	private static function audit_state( $uid ) {
		$team = KP_Spm_Teams::team_of( $uid );
		sort( $team );
		return array( 'team' => $team, 'region' => (string) get_user_meta( $uid, self::REGION, true ), 'target' => (string) get_user_meta( $uid, self::TARGET, true ) );
	}

	public static function handle_save() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'kp_sup_save' );
		$in  = wp_unslash( $_POST ); // phpcs:ignore
		$txt = function ( $k ) use ( $in ) {
			return isset( $in[ $k ] ) && is_scalar( $in[ $k ] ) ? sanitize_text_field( $in[ $k ] ) : '';
		};
		$uid = absint( $txt( 'user' ) );
		$new = ! $uid;
		if ( $new ) {
			if ( ! self::can_manage() ) {
				wp_die( 'افزودن سرپرست فقط برای مدیر کل است.' );
			}
			$u = KP_Marketer::account_for_mobile( $txt( 'mobile' ), $txt( 'first_name' ), $txt( 'last_name' ) );
			if ( is_wp_error( $u ) ) {
				self::back( $u->get_error_message(), array( 'new' => 1 ), true );
			}
			$uid = (int) $u->ID;
			$was = self::is_supervisor( $uid );
			$r   = self::make( $uid );
			if ( is_wp_error( $r ) ) {
				self::back( $r->get_error_message(), array( 'new' => 1 ), true );
			}
			if ( $was ) { // already a supervisor: never overwrite their team with an empty form
				self::back( 'این کاربر از پیش سرپرست است؛ تیمش را همین‌جا ویرایش کنید.', array( 'user' => $uid ) );
			}
		} elseif ( ! self::is_supervisor( $uid ) ) {
			self::back( 'این کاربر سرپرست نیست.', array(), true );
		}
		$before = $new ? null : self::audit_state( $uid );
		update_user_meta( $uid, self::REGION, mb_substr( $txt( 'region' ), 0, 120 ) );
		update_user_meta( $uid, self::TARGET, self::clean_amount( $txt( 'target' ) ) );
		$team  = self::set_team( $uid, isset( $in['team'] ) && is_array( $in['team'] ) ? $in['team'] : array() );
		$after = self::audit_state( $uid );
		if ( $after !== $before ) {
			KP_Spm_Audit::log( $new ? 'supervisor_create' : 'supervisor_update', 'user', $uid, $before, $after );
		}
		self::back( 'سرپرست ذخیره شد — ' . KP_Jalali::fa( count( $team ) ) . ' بازاریاب در تیم.', array( 'user' => $uid ) );
	}

	public static function handle_remove() {
		$uid = isset( $_POST['user'] ) ? absint( $_POST['user'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- checked below
		if ( ! current_user_can( 'manage_woocommerce' ) || ! self::can_manage() ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'kp_sup_remove_' . $uid );
		$before = self::audit_state( $uid );
		$r      = self::remove( $uid );
		if ( is_wp_error( $r ) ) {
			self::back( $r->get_error_message(), array(), true );
		}
		KP_Spm_Audit::log( 'supervisor_remove', 'user', $uid, $before, null );
		self::back( 'سرپرستی برداشته شد و تیم آزاد شد.' );
	}
}
