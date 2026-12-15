<?php
defined( 'ABSPATH' ) || exit;

/**
 * Screens of the CRM: the manager tab «مشتریان و قیف» in مرکز عملکرد, and the «مشتریان من (CRM)»
 * section of the marketer panel. Data and rules live in KP_Spm_Crm; everything here only reads
 * and prints (escaped), forms post to KP_Spm_Crm::handle_admin / handle_front with a nonce.
 */
class KP_Spm_Crm_View {

	private static function num( $n ) {
		return KP_Jalali::fa( number_format( (float) $n, 0, '.', '٬' ) );
	}

	private static function date( $dt ) {
		return $dt ? KP_Jalali::from_ymd( substr( (string) $dt, 0, 10 ) ) : '—';
	}

	/** «Y/m/d» Jalali of a stored datetime, for date inputs. */
	private static function jinput( $dt ) {
		if ( ! $dt ) {
			return '';
		}
		list( $y, $m, $d ) = array_map( 'intval', explode( '-', substr( (string) $dt, 0, 10 ) ) );
		list( $jy, $jm, $jd ) = KP_Jalali::gregorian_to_jalali( $y, $m, $d );
		return sprintf( '%04d/%02d/%02d', $jy, $jm, $jd );
	}

	private static function is_overdue( $l ) {
		return $l->next_followup_at && in_array( $l->status, KP_Spm_Crm::followup_statuses(), true ) && substr( $l->next_followup_at, 0, 10 ) <= current_time( 'Y-m-d' );
	}

	/** Lead linked to a colleague (همکار) account. */
	private static function is_colleague( $l ) {
		$u = (int) $l->user_id ? get_userdata( (int) $l->user_id ) : null;
		return $u && in_array( KP_ROLE, (array) $u->roles, true );
	}

	private static function options( array $opts, $sel ) {
		$h = '';
		foreach ( $opts as $k => $v ) {
			$h .= '<option value="' . esc_attr( $k ) . '"' . selected( (string) $sel, (string) $k, false ) . '>' . esc_html( $v ) . '</option>';
		}
		return $h;
	}

	/** Funnel bars (status → count, share). */
	private static function funnel_html( array $counts ) {
		$f   = KP_Spm_Crm::funnel( $counts );
		$max = max( 1, max( array_map( function ( $r ) { return $r[1]; }, $f['rows'] ) ) );
		$h   = '<ul class="kp-spm-progress kp-crm-funnel">';
		foreach ( $f['rows'] as $r ) {
			$h .= '<li class="kp-crm-st--' . esc_attr( $r[0] ) . '"><span>' . esc_html( KP_Spm_Crm::status_label( $r[0] ) ) . '</span><span class="kp-spm-bar"><i style="width:' . (int) round( $r[1] / $max * 100 ) . '%"></i></span><span>' . esc_html( self::num( $r[1] ) . ' (' . KP_Jalali::fa( $r[2] ) . '٪)' ) . '</span></li>';
		}
		$h .= '</ul><p class="description">' . esc_html( sprintf(
			/* translators: 1: total 2: open 3: win rate */
			__( 'کل: %1$s — باز: %2$s — نرخ موفقیت (خریدار ÷ خریدار+منصرف): %3$s', 'koushaplus' ),
			self::num( $f['total'] ),
			self::num( $f['open'] ),
			null === $f['won'] ? '—' : KP_Jalali::fa( $f['won'] ) . '٪'
		) ) . '</p>';
		return $h;
	}

	private static function status_pill( $s ) {
		return '<span class="kp-crm-pill kp-crm-st--' . esc_attr( $s ) . '">' . esc_html( KP_Spm_Crm::status_label( $s ) ) . '</span>';
	}

	/* ================= manager tab ================= */

	public static function render_admin() {
		$uid = get_current_user_id();
		$msg = get_transient( 'kp_crm_msg_' . $uid );
		if ( false !== $msg ) {
			delete_transient( 'kp_crm_msg_' . $uid );
			echo '<div class="notice ' . ( isset( $_GET['kp_err'] ) ? 'notice-error' : 'notice-success' ) . ' is-dismissible"><p>' . esc_html( $msg ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification
		}
		if ( ! KP_Spm::on( 'crm' ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'بخش CRM در «تنظیمات و سلامت» خاموش است: سرنخ تازه وصل نمی‌شود و رویدادی ثبت نمی‌شود؛ داده‌های قبلی دیده می‌شوند.', 'koushaplus' ) . '</p></div>';
		}
		$lead = isset( $_GET['lead'] ) ? KP_Spm_Crm::get( absint( $_GET['lead'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification
		if ( $lead ) {
			self::admin_lead( $lead );
			return;
		}
		$q = array(
			'marketer' => isset( $_GET['marketer'] ) ? absint( $_GET['marketer'] ) : 0, // phpcs:ignore WordPress.Security.NonceVerification
			'status'   => isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification
			's'        => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification
			'overdue'  => ! empty( $_GET['overdue'] ), // phpcs:ignore WordPress.Security.NonceVerification
			'page'     => isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1, // phpcs:ignore WordPress.Security.NonceVerification
		);
		list( $rows, $total ) = KP_Spm_Crm::query( $q );
		$mkts   = KP_Marketer::marketers();
		$mopts  = array();
		foreach ( $mkts as $m ) {
			$mopts[ $m->ID ] = KP_Marketer::name_of( $m->ID );
		}
		$can    = current_user_can( KP_Spm::CAP_MANAGE );
		$lost   = KP_Spm_Crm::lost_breakdown( $q['marketer'] );
		$due    = KP_Spm_Crm::due( $q['marketer'], 10 );
		?>
		<div class="kp-spm-cols">
			<div class="kp-hub-panel">
				<h2><?php esc_html_e( 'قیف فروش', 'koushaplus' ); ?><?php echo $q['marketer'] ? ' — ' . esc_html( KP_Marketer::name_of( $q['marketer'] ) ) : ''; ?></h2>
				<?php echo self::funnel_html( KP_Spm_Crm::counts( $q['marketer'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in funnel_html ?>
			</div>
			<div class="kp-hub-panel">
				<h2><?php esc_html_e( 'دلایل انصراف', 'koushaplus' ); ?></h2>
				<?php if ( ! $lost ) : ?>
					<p class="description"><?php esc_html_e( 'هنوز مشتری منصرفی ثبت نشده.', 'koushaplus' ); ?></p>
				<?php else : $lmax = max( $lost ); ?>
					<ul class="kp-spm-progress">
						<?php foreach ( $lost as $k => $n ) : ?>
							<li><span><?php echo esc_html( KP_Spm_Crm::lost_label( $k ) ); ?></span><span class="kp-spm-bar"><i style="width:<?php echo (int) round( $n / $lmax * 100 ); ?>%"></i></span><span><?php echo esc_html( self::num( $n ) ); ?></span></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>
		</div>

		<div class="kp-hub-panel">
			<h2><?php esc_html_e( 'پیگیری‌های سررسیده', 'koushaplus' ); ?></h2>
			<?php if ( ! $due ) : ?>
				<p class="description"><?php esc_html_e( 'پیگیری عقب‌افتاده‌ای نیست.', 'koushaplus' ); ?></p>
			<?php else : ?>
				<?php self::admin_table( $due, false ); ?>
				<p><a href="<?php echo esc_url( KP_Spm::url( array( 'tab' => 'crm', 'overdue' => 1, 'marketer' => $q['marketer'] ) ) ); ?>"><?php esc_html_e( 'همهٔ سررسیده‌ها', 'koushaplus' ); ?></a></p>
			<?php endif; ?>
		</div>

		<div class="kp-hub-panel">
			<h2><?php esc_html_e( 'فهرست مشتریان و سرنخ‌ها', 'koushaplus' ); ?> <small>(<?php echo esc_html( self::num( $total ) ); ?>)</small></h2>
			<form method="get" class="kp-spm-filter">
				<input type="hidden" name="page" value="<?php echo esc_attr( KP_Spm::PAGE ); ?>">
				<input type="hidden" name="tab" value="crm">
				<select name="marketer"><option value="0"><?php esc_html_e( 'همهٔ بازاریابان', 'koushaplus' ); ?></option><?php echo self::options( $mopts, $q['marketer'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?></select>
				<select name="status"><option value=""><?php esc_html_e( 'همهٔ وضعیت‌ها', 'koushaplus' ); ?></option><?php echo self::options( KP_Spm_Crm::statuses(), $q['status'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?></select>
				<input type="search" name="s" value="<?php echo esc_attr( $q['s'] ); ?>" placeholder="<?php esc_attr_e( 'نام، فروشگاه، موبایل یا شهر', 'koushaplus' ); ?>">
				<label><input type="checkbox" name="overdue" value="1" <?php checked( $q['overdue'] ); ?>> <?php esc_html_e( 'فقط سررسیده', 'koushaplus' ); ?></label>
				<button class="button"><?php esc_html_e( 'نمایش', 'koushaplus' ); ?></button>
			</form>
			<?php self::admin_table( $rows, true ); ?>
			<?php
			$pages = (int) ceil( $total / KP_Spm_Crm::PER_PAGE );
			if ( $pages > 1 ) {
				echo '<p class="kp-spm-pages">';
				for ( $i = 1; $i <= $pages; $i++ ) {
					echo $i === max( 1, $q['page'] ) ? '<b>' . esc_html( KP_Jalali::fa( $i ) ) . '</b> ' : '<a href="' . esc_url( KP_Spm::url( array( 'tab' => 'crm', 'paged' => $i, 'marketer' => $q['marketer'], 'status' => $q['status'], 's' => $q['s'], 'overdue' => $q['overdue'] ? 1 : 0 ) ) ) . '">' . esc_html( KP_Jalali::fa( $i ) ) . '</a> ';
				}
				echo '</p>';
			}
			?>
		</div>

		<?php if ( $can ) : ?>
			<div class="kp-spm-cols">
				<div class="kp-hub-panel">
					<h2><?php esc_html_e( 'ثبت سرنخ برای یک بازاریاب', 'koushaplus' ); ?></h2>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="kp-spm-form">
						<input type="hidden" name="action" value="kp_spm_crm"><input type="hidden" name="do" value="add">
						<?php wp_nonce_field( 'kp_spm_crm' ); ?>
						<select name="marketer" required><option value=""><?php esc_html_e( 'بازاریاب…', 'koushaplus' ); ?></option><?php echo self::options( $mopts, 0 ); // phpcs:ignore WordPress.Security.EscapeOutput ?></select>
						<input name="mobile" required dir="ltr" placeholder="09xxxxxxxxx" inputmode="numeric">
						<input name="store_name" placeholder="<?php esc_attr_e( 'نام فروشگاه', 'koushaplus' ); ?>">
						<input name="contact_name" placeholder="<?php esc_attr_e( 'نام طرف حساب', 'koushaplus' ); ?>">
						<input name="city" placeholder="<?php esc_attr_e( 'شهر', 'koushaplus' ); ?>">
						<input name="followup" dir="ltr" placeholder="<?php esc_attr_e( 'پیگیری: 1405/09/20', 'koushaplus' ); ?>">
						<button class="button button-primary"><?php esc_html_e( 'ثبت', 'koushaplus' ); ?></button>
						<p class="description"><?php esc_html_e( 'هر شماره فقط یک بار ثبت می‌شود. شمارهٔ مشتری‌ای که پیش‌تر ثبت‌نام کرده فقط برای بازاریاب خودش پذیرفته می‌شود.', 'koushaplus' ); ?></p>
					</form>
				</div>
				<div class="kp-hub-panel">
					<h2><?php esc_html_e( 'ورود سوابق گذشته', 'koushaplus' ); ?></h2>
					<?php $st = KP_Spm_Crm::import_state(); ?>
					<p class="description"><?php esc_html_e( 'مشتریانی که پیش از CRM به بازاریاب وصل شده‌اند یک بار به فهرست اضافه می‌شوند (دارای خرید ← «خریدار»، بقیه ← «جدید»). امتیاز یا رویدادی ساخته نمی‌شود، چیزی پاک یا جابه‌جا نمی‌شود و اجرای دوباره چیزی را تکرار نمی‌کند.', 'koushaplus' ); ?></p>
					<p><?php
					if ( 'running' === $st['status'] ) {
						echo esc_html( sprintf( /* translators: 1: seen 2: made */ __( 'در حال اجرا: %1$s مشتری بررسی و %2$s سرنخ ساخته شد…', 'koushaplus' ), self::num( $st['seen'] ), self::num( $st['made'] ) ) );
					} elseif ( 'done' === $st['status'] ) {
						echo esc_html( sprintf( /* translators: 1: made 2: skipped 3: date */ __( 'انجام شد: %1$s سرنخ ساخته شد، %2$s مورد رد شد (بدون موبایل معتبر، تکراری یا موجود) — %3$s', 'koushaplus' ), self::num( $st['made'] ), self::num( $st['skipped'] ), self::date( $st['finished'] ) ) );
					}
					?></p>
					<?php if ( 'running' !== $st['status'] && KP_Spm::on( 'crm' ) ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="kp_spm_crm_import">
							<?php wp_nonce_field( 'kp_spm_crm_import' ); ?>
							<button class="button"><?php echo 'done' === $st['status'] ? esc_html__( 'اجرای دوباره (فقط موارد تازه)', 'koushaplus' ) : esc_html__( 'شروع ورود سوابق', 'koushaplus' ); ?></button>
						</form>
					<?php endif; ?>
				</div>
			</div>
		<?php endif; ?>
		<?php
	}

	private static function admin_table( array $rows, $with_updated ) {
		if ( ! $rows ) {
			echo '<p class="description">' . esc_html__( 'موردی پیدا نشد.', 'koushaplus' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped kp-spm-table">
			<thead><tr>
				<th><?php esc_html_e( 'مشتری', 'koushaplus' ); ?></th>
				<th><?php esc_html_e( 'بازاریاب', 'koushaplus' ); ?></th>
				<th><?php esc_html_e( 'وضعیت', 'koushaplus' ); ?></th>
				<th><?php esc_html_e( 'پیگیری بعدی', 'koushaplus' ); ?></th>
				<th><?php esc_html_e( 'آخرین تماس', 'koushaplus' ); ?></th>
				<?php if ( $with_updated ) : ?><th><?php esc_html_e( 'منبع', 'koushaplus' ); ?></th><?php endif; ?>
			</tr></thead>
			<tbody>
			<?php foreach ( $rows as $l ) : ?>
				<tr>
					<td><a href="<?php echo esc_url( KP_Spm::url( array( 'tab' => 'crm', 'lead' => (int) $l->id ) ) ); ?>"><b><?php echo esc_html( KP_Spm_Crm::label( $l ) ); ?></b></a><br><small><?php echo esc_html( trim( $l->contact_name . ' ' . $l->city ) ); ?> <span dir="ltr"><?php echo esc_html( $l->mobile ); ?></span></small><?php echo (int) $l->user_id ? ' <span class="kp-crm-pill">' . esc_html__( 'ثبت‌نام‌شده', 'koushaplus' ) . '</span>' : ''; ?></td>
					<td><a href="<?php echo esc_url( KP_Spm::url( array( 'tab' => 'crm', 'marketer' => (int) $l->marketer_id ) ) ); ?>"><?php echo esc_html( KP_Marketer::name_of( $l->marketer_id ) ); ?></a></td>
					<td><?php echo self::status_pill( $l->status ); // phpcs:ignore WordPress.Security.EscapeOutput ?><?php echo 'lost' === $l->status && $l->lost_reason ? '<br><small>' . esc_html( KP_Spm_Crm::lost_label( $l->lost_reason ) ) . '</small>' : ''; ?></td>
					<td class="<?php echo self::is_overdue( $l ) ? 'kp-spm-neg' : ''; ?>"><?php echo esc_html( self::date( $l->next_followup_at ) ); ?></td>
					<td><?php echo esc_html( self::date( $l->last_contact_at ) ); ?></td>
					<?php if ( $with_updated ) : ?><td><?php echo esc_html( isset( KP_Spm_Crm::sources()[ $l->source ] ) ? KP_Spm_Crm::sources()[ $l->source ] : $l->source ); ?></td><?php endif; ?>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	private static function admin_form_open( $lead, $do ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="kp-spm-form"><input type="hidden" name="action" value="kp_spm_crm"><input type="hidden" name="do" value="' . esc_attr( $do ) . '"><input type="hidden" name="lead" value="' . (int) $lead->id . '">';
		wp_nonce_field( 'kp_spm_crm' );
	}

	private static function admin_lead( $l ) {
		$can   = current_user_can( KP_Spm::CAP_MANAGE );
		$mopts = array();
		foreach ( KP_Marketer::marketers() as $m ) {
			if ( (int) $m->ID !== (int) $l->marketer_id ) {
				$mopts[ $m->ID ] = KP_Marketer::name_of( $m->ID );
			}
		}
		?>
		<p><a href="<?php echo esc_url( KP_Spm::url( array( 'tab' => 'crm' ) ) ); ?>">→ <?php esc_html_e( 'بازگشت به فهرست', 'koushaplus' ); ?></a></p>
		<div class="kp-hub-panel">
			<h2><?php echo esc_html( KP_Spm_Crm::label( $l ) ); ?> <?php echo self::status_pill( $l->status ); // phpcs:ignore WordPress.Security.EscapeOutput ?></h2>
			<table class="form-table kp-crm-facts">
				<tr><th><?php esc_html_e( 'موبایل', 'koushaplus' ); ?></th><td dir="ltr" style="text-align:right"><?php echo esc_html( $l->mobile ); ?></td></tr>
				<tr><th><?php esc_html_e( 'طرف حساب / شهر', 'koushaplus' ); ?></th><td><?php echo esc_html( trim( $l->contact_name . ' — ' . $l->city, ' —' ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'بازاریاب', 'koushaplus' ); ?></th><td><a href="<?php echo esc_url( KP_Spm::url( array( 'tab' => 'profile', 'user' => (int) $l->marketer_id ) ) ); ?>"><?php echo esc_html( KP_Marketer::name_of( $l->marketer_id ) ); ?></a></td></tr>
				<tr><th><?php esc_html_e( 'حساب کاربری', 'koushaplus' ); ?></th><td><?php echo (int) $l->user_id ? '<a href="' . esc_url( get_edit_user_link( $l->user_id ) ) . '">' . esc_html( KP_Marketer::customer_label( $l->user_id ) ) . '</a>' : esc_html__( 'هنوز ثبت‌نام نکرده', 'koushaplus' ); ?></td></tr>
				<tr><th><?php esc_html_e( 'ثبت', 'koushaplus' ); ?></th><td><?php echo esc_html( self::date( $l->created_at ) . ' — ' . ( isset( KP_Spm_Crm::sources()[ $l->source ] ) ? KP_Spm_Crm::sources()[ $l->source ] : $l->source ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'پیگیری بعدی', 'koushaplus' ); ?></th><td class="<?php echo self::is_overdue( $l ) ? 'kp-spm-neg' : ''; ?>"><?php echo esc_html( self::date( $l->next_followup_at ) ); ?></td></tr>
				<?php if ( 'lost' === $l->status ) : ?><tr><th><?php esc_html_e( 'دلیل انصراف', 'koushaplus' ); ?></th><td><?php echo esc_html( KP_Spm_Crm::lost_label( $l->lost_reason ) ); ?></td></tr><?php endif; ?>
			</table>

			<?php if ( $can ) : ?>
				<?php self::admin_form_open( $l, 'note' ); ?>
					<h3><?php esc_html_e( 'ثبت تماس / یادداشت', 'koushaplus' ); ?></h3>
					<select name="kind"><?php echo self::options( KP_Spm_Crm::note_kinds(), 'call' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></select>
					<textarea name="body" rows="2" cols="50" required></textarea>
					<input name="followup" dir="ltr" placeholder="<?php esc_attr_e( 'پیگیری بعدی: 1405/09/20', 'koushaplus' ); ?>">
					<button class="button"><?php esc_html_e( 'ثبت', 'koushaplus' ); ?></button>
				</form>
				<?php self::admin_form_open( $l, 'status' ); ?>
					<h3><?php esc_html_e( 'تغییر وضعیت', 'koushaplus' ); ?></h3>
					<select name="status"><?php echo self::options( array_diff_key( KP_Spm_Crm::statuses(), array( $l->status => 1 ) ), '' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></select>
					<select name="lost"><option value=""><?php esc_html_e( 'دلیل انصراف (برای «منصرف»)', 'koushaplus' ); ?></option><?php echo self::options( KP_Spm_Crm::lost_reasons(), '' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></select>
					<input name="lost_text" placeholder="<?php esc_attr_e( 'توضیح «سایر»', 'koushaplus' ); ?>">
					<button class="button"><?php esc_html_e( 'ذخیره', 'koushaplus' ); ?></button>
					<p class="description"><?php esc_html_e( 'تغییر به یا از «خریدار» در گزارش حسابرسی ثبت می‌شود.', 'koushaplus' ); ?></p>
				</form>
				<?php self::admin_form_open( $l, 'followup' ); ?>
					<h3><?php esc_html_e( 'تاریخ پیگیری', 'koushaplus' ); ?></h3>
					<input name="followup" dir="ltr" value="<?php echo esc_attr( self::jinput( $l->next_followup_at ) ); ?>" placeholder="1405/09/20">
					<button class="button"><?php esc_html_e( 'ذخیره (خالی = حذف)', 'koushaplus' ); ?></button>
				</form>
				<?php self::admin_form_open( $l, 'info' ); ?>
					<h3><?php esc_html_e( 'مشخصات', 'koushaplus' ); ?></h3>
					<input name="store_name" value="<?php echo esc_attr( $l->store_name ); ?>" placeholder="<?php esc_attr_e( 'نام فروشگاه', 'koushaplus' ); ?>">
					<input name="contact_name" value="<?php echo esc_attr( $l->contact_name ); ?>" placeholder="<?php esc_attr_e( 'نام طرف حساب', 'koushaplus' ); ?>">
					<input name="city" value="<?php echo esc_attr( $l->city ); ?>" placeholder="<?php esc_attr_e( 'شهر', 'koushaplus' ); ?>">
					<button class="button"><?php esc_html_e( 'ذخیره', 'koushaplus' ); ?></button>
				</form>
				<?php self::admin_form_open( $l, 'transfer' ); ?>
					<h3><?php esc_html_e( 'انتقال به بازاریاب دیگر', 'koushaplus' ); ?></h3>
					<select name="marketer" required><option value=""><?php esc_html_e( 'بازاریاب مقصد…', 'koushaplus' ); ?></option><?php echo self::options( $mopts, 0 ); // phpcs:ignore WordPress.Security.EscapeOutput ?></select>
					<input name="reason" required minlength="5" size="40" placeholder="<?php esc_attr_e( 'دلیل (در گزارش حسابرسی ثبت می‌شود)', 'koushaplus' ); ?>">
					<button class="button"><?php esc_html_e( 'انتقال', 'koushaplus' ); ?></button>
					<p class="description"><?php esc_html_e( 'فقط سرنخ منتقل می‌شود؛ بازاریابِ ثبت‌شدهٔ مشتری و پورسانت‌ها تغییر نمی‌کنند (برای آن از صفحهٔ بازاریاب‌ها استفاده کنید).', 'koushaplus' ); ?></p>
				</form>
			<?php endif; ?>
		</div>
		<div class="kp-hub-panel">
			<h2><?php esc_html_e( 'تاریخچه', 'koushaplus' ); ?></h2>
			<?php self::timeline( KP_Spm_Crm::notes( $l->id ), true ); ?>
		</div>
		<?php
	}

	private static function timeline( array $notes, $admin ) {
		if ( ! $notes ) {
			echo '<p class="' . ( $admin ? 'description' : 'kp-muted' ) . '">' . esc_html__( 'هنوز چیزی ثبت نشده.', 'koushaplus' ) . '</p>';
			return;
		}
		echo '<ol class="kp-crm-timeline">';
		foreach ( $notes as $n ) {
			$who = (int) $n->author_id ? KP_Marketer::name_of( $n->author_id ) : __( 'سامانه', 'koushaplus' );
			if ( ! $admin && 'transfer' === $n->outcome ) {
				$n = (object) array_merge( (array) $n, array( 'body' => __( 'این مشتری به فهرست شما منتقل شد.', 'koushaplus' ) ) ); // other marketers' names stay private
			}
			echo '<li class="kp-crm-note--' . esc_attr( $n->kind ) . '"><small>' . esc_html( self::date( $n->created_at ) . ' ' . substr( $n->created_at, 11, 5 ) . ' — ' . KP_Spm_Crm::kind_label( $n->kind ) . ( $admin ? ' — ' . $who : '' ) ) . '</small><div>' . nl2br( esc_html( $n->body ) ) . '</div></li>';
		}
		echo '</ol>';
	}

	/* ================= marketer panel ================= */

	/** «مشتریان من» section inside the marketer panel (front end). */
	public static function render_panel( $uid ) {
		if ( ! KP_Spm::on( 'crm' ) ) {
			return;
		}
		$url    = wc_get_account_endpoint_url( KP_Marketer::EP );
		$lead   = isset( $_GET['kp_lead'] ) ? KP_Spm_Crm::get( absint( $_GET['kp_lead'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification
		$lead   = $lead && (int) $lead->marketer_id === (int) $uid ? $lead : null;
		$status = isset( $_GET['kp_crm_status'] ) ? sanitize_key( wp_unslash( $_GET['kp_crm_status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		KP_Spm_Crm::sync_marketer( $uid ); // earlier customers and colleagues join the list
		$counts = KP_Spm_Crm::counts( $uid );
		$nonce  = wp_nonce_field( 'kp_crm_' . $uid, 'kp_crm_nonce', false, false );
		?>
		<section class="kp-card kp-crm" id="kp-crm" data-nav="<?php esc_attr_e( 'پیگیری فروش', 'koushaplus' ); ?>">
			<div class="kp-card__head"><h3><?php esc_html_e( 'مشتریان من (پیگیری فروش)', 'koushaplus' ); ?></h3><span><?php echo esc_html( sprintf( /* translators: %s: count */ __( '%s مشتری', 'koushaplus' ), self::num( array_sum( $counts ) ) ) ); ?></span></div>
			<div class="kp-crm-chips">
				<a class="kp-chip<?php echo '' === $status ? ' kp-chip--on' : ''; ?>" href="<?php echo esc_url( $url . '#kp-crm' ); ?>"><?php esc_html_e( 'همه', 'koushaplus' ); ?></a>
				<?php foreach ( KP_Spm_Crm::statuses() as $k => $v ) : ?>
					<a class="kp-chip<?php echo $status === $k ? ' kp-chip--on' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'kp_crm_status', $k, $url ) . '#kp-crm' ); ?>"><?php echo esc_html( $v . ' ' . self::num( $counts[ $k ] ) ); ?></a>
				<?php endforeach; ?>
			</div>

			<?php if ( $lead ) : ?>
				<?php self::panel_lead( $lead, $url, $nonce ); ?>
			<?php else : ?>
				<?php $due = KP_Spm_Crm::due( $uid, 20 ); ?>
				<?php if ( $due ) : ?>
					<div class="kp-alert kp-alert--warn"><?php echo esc_html( sprintf( /* translators: %s: count */ __( '%s پیگیری امروز یا عقب‌افتاده دارید.', 'koushaplus' ), self::num( count( $due ) ) ) ); ?></div>
				<?php endif; ?>
				<?php
				list( $rows ) = KP_Spm_Crm::query( array( 'marketer' => $uid, 'status' => $status, 'per' => 200 ) );
				?>
				<?php if ( ! $rows ) : ?>
					<p class="kp-muted"><?php esc_html_e( 'هنوز مشتری‌ای در این فهرست نیست. فروشگاه‌هایی را که با آن‌ها صحبت می‌کنید از فرم زیر اضافه کنید.', 'koushaplus' ); ?></p>
				<?php else : ?>
					<div class="kp-table-wrap"><table class="kp-table kp-table--cards">
						<thead><tr><th><?php esc_html_e( 'مشتری', 'koushaplus' ); ?></th><th><?php esc_html_e( 'وضعیت', 'koushaplus' ); ?></th><th><?php esc_html_e( 'پیگیری بعدی', 'koushaplus' ); ?></th><th></th></tr></thead>
						<tbody>
						<?php foreach ( $rows as $l ) : ?>
							<tr>
								<td class="kp-td-main"><b><?php echo esc_html( KP_Spm_Crm::label( $l ) ); ?></b><?php echo self::is_colleague( $l ) ? ' <span class="kp-chip kp-chip--gold">' . esc_html__( 'همکار', 'koushaplus' ) . '</span>' : ''; ?><?php echo 'import' === $l->source ? ' <span class="kp-chip">' . esc_html__( 'مشتری پیشین', 'koushaplus' ) . '</span>' : ''; ?><br><small class="kp-muted"><?php echo esc_html( $l->city ); ?> <span dir="ltr"><?php echo esc_html( KP_Jalali::fa( KP_Spm_Crm::shown_mobile( $l->mobile, $l->user_id ) ) ); ?></span></small></td>
								<td data-label="<?php esc_attr_e( 'وضعیت', 'koushaplus' ); ?>"><?php echo self::status_pill( $l->status ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
								<td data-label="<?php esc_attr_e( 'پیگیری بعدی', 'koushaplus' ); ?>"<?php echo self::is_overdue( $l ) ? ' class="kp-crm-due"' : ''; ?>><?php echo esc_html( self::date( $l->next_followup_at ) ); ?></td>
								<td class="kp-td-action"><a class="kp-btn-ghost" href="<?php echo esc_url( add_query_arg( 'kp_lead', (int) $l->id, $url ) . '#kp-crm' ); ?>"><?php esc_html_e( 'باز کردن', 'koushaplus' ); ?></a></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table></div>
				<?php endif; ?>

				<details class="kp-crm-add">
					<summary class="kp-btn-primary"><?php esc_html_e( '+ افزودن مشتری', 'koushaplus' ); ?></summary>
					<form method="post" class="kp-form" action="<?php echo esc_url( $url ); ?>">
						<?php echo $nonce; // phpcs:ignore WordPress.Security.EscapeOutput -- wp_nonce_field ?>
						<input type="hidden" name="kp_crm_do" value="add">
						<p><label><?php esc_html_e( 'موبایل', 'koushaplus' ); ?> *<input name="mobile" required dir="ltr" inputmode="numeric" placeholder="09xxxxxxxxx"></label></p>
						<p><label><?php esc_html_e( 'نام فروشگاه', 'koushaplus' ); ?><input name="store_name"></label></p>
						<p><label><?php esc_html_e( 'نام طرف حساب', 'koushaplus' ); ?><input name="contact_name"></label></p>
						<p><label><?php esc_html_e( 'شهر', 'koushaplus' ); ?><input name="city"></label></p>
						<p><label><?php esc_html_e( 'وضعیت', 'koushaplus' ); ?><select name="status"><?php echo self::options( array_intersect_key( KP_Spm_Crm::statuses(), array_flip( KP_Spm_Crm::open_statuses() ) ), 'new' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></select></label></p>
						<p><label><?php esc_html_e( 'پیگیری بعدی (مثلاً 1405/09/20)', 'koushaplus' ); ?><input name="followup" dir="ltr"></label></p>
						<p><label><?php esc_html_e( 'یادداشت اولین گفت‌وگو', 'koushaplus' ); ?><textarea name="body" rows="2"></textarea></label><input type="hidden" name="kind" value="call"></p>
						<p><button class="kp-btn-primary"><?php esc_html_e( 'ثبت', 'koushaplus' ); ?></button></p>
						<p class="kp-muted"><?php esc_html_e( 'اگر این مشتری با این شماره ثبت‌نام کند و پیوند یا کد بازاریاب دیگری به کار نبرد، به شما وصل می‌شود (تا ۹۰ روز پس از ثبت یا آخرین پیگیری). «خریدار» با نخستین خرید تکمیل‌شده خودکار ثبت می‌شود.', 'koushaplus' ); ?></p>
					</form>
				</details>
			<?php endif; ?>
		</section>
		<?php
	}

	private static function panel_lead( $l, $url, $nonce ) {
		$open  = in_array( $l->status, KP_Spm_Crm::followup_statuses(), true );
		$allow = array();
		foreach ( KP_Spm_Crm::statuses() as $k => $v ) {
			if ( KP_Spm_Crm::can_set_status( $l->status, $k, false ) ) {
				$allow[ $k ] = $v;
			}
		}
		$form = function ( $do ) use ( $l, $url, $nonce ) {
			echo '<form method="post" class="kp-form kp-crm-form" action="' . esc_url( $url ) . '">' . $nonce . '<input type="hidden" name="kp_crm_do" value="' . esc_attr( $do ) . '"><input type="hidden" name="lead" value="' . (int) $l->id . '">'; // phpcs:ignore WordPress.Security.EscapeOutput -- nonce field
		};
		?>
		<p><a href="<?php echo esc_url( $url . '#kp-crm' ); ?>">→ <?php esc_html_e( 'بازگشت به فهرست', 'koushaplus' ); ?></a></p>
		<h4><?php echo esc_html( KP_Spm_Crm::label( $l ) ); ?> <?php echo self::status_pill( $l->status ); // phpcs:ignore WordPress.Security.EscapeOutput ?></h4>
		<p class="kp-muted">
			<?php echo esc_html( trim( $l->contact_name . ' — ' . $l->city, ' —' ) ); ?>
			<span dir="ltr"><?php echo esc_html( KP_Jalali::fa( KP_Spm_Crm::shown_mobile( $l->mobile, $l->user_id ) ) ); ?></span>
			<?php echo (int) $l->user_id ? ' — ' . esc_html__( 'ثبت‌نام کرده', 'koushaplus' ) : ''; ?>
			<?php echo 'lost' === $l->status ? ' — ' . esc_html( KP_Spm_Crm::lost_label( $l->lost_reason ) ) : ''; ?>
			— <?php esc_html_e( 'پیگیری بعدی:', 'koushaplus' ); ?> <?php echo esc_html( self::date( $l->next_followup_at ) ); ?>
		</p>

		<?php $form( 'note' ); ?>
			<p><label><?php esc_html_e( 'ثبت تماس یا مراجعه', 'koushaplus' ); ?>
				<select name="kind"><?php echo self::options( KP_Spm_Crm::note_kinds(), 'call' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></select></label></p>
			<p><textarea name="body" rows="3" required placeholder="<?php esc_attr_e( 'چه گفتید و نتیجه چه شد؟', 'koushaplus' ); ?>"></textarea></p>
			<?php if ( $open ) : ?><p><label><?php esc_html_e( 'پیگیری بعدی (مثلاً 1405/09/20)', 'koushaplus' ); ?><input name="followup" dir="ltr"></label></p><?php endif; ?>
			<p><button class="kp-btn-primary"><?php esc_html_e( 'ثبت', 'koushaplus' ); ?></button></p>
		</form>

		<?php if ( $allow ) : ?>
			<?php $form( 'status' ); ?>
				<p><label><?php esc_html_e( 'تغییر وضعیت', 'koushaplus' ); ?><select name="status"><?php echo self::options( $allow, '' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></select></label></p>
				<p><label><?php esc_html_e( 'دلیل انصراف (اگر «منصرف»)', 'koushaplus' ); ?><select name="lost"><option value=""></option><?php echo self::options( KP_Spm_Crm::lost_reasons(), '' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></select></label>
				<input name="lost_text" placeholder="<?php esc_attr_e( 'توضیح «سایر»', 'koushaplus' ); ?>"></p>
				<p><button class="kp-btn-ghost"><?php esc_html_e( 'ذخیره وضعیت', 'koushaplus' ); ?></button></p>
			</form>
		<?php endif; ?>

		<?php if ( $open ) : ?>
			<?php $form( 'followup' ); ?>
				<p><label><?php esc_html_e( 'تاریخ پیگیری', 'koushaplus' ); ?><input name="followup" dir="ltr" value="<?php echo esc_attr( self::jinput( $l->next_followup_at ) ); ?>" placeholder="1405/09/20"></label>
				<button class="kp-btn-ghost"><?php esc_html_e( 'ذخیره', 'koushaplus' ); ?></button></p>
			</form>
		<?php endif; ?>

		<details>
			<summary><?php esc_html_e( 'ویرایش مشخصات', 'koushaplus' ); ?></summary>
			<?php $form( 'info' ); ?>
				<p><label><?php esc_html_e( 'نام فروشگاه', 'koushaplus' ); ?><input name="store_name" value="<?php echo esc_attr( $l->store_name ); ?>"></label></p>
				<p><label><?php esc_html_e( 'نام طرف حساب', 'koushaplus' ); ?><input name="contact_name" value="<?php echo esc_attr( $l->contact_name ); ?>"></label></p>
				<p><label><?php esc_html_e( 'شهر', 'koushaplus' ); ?><input name="city" value="<?php echo esc_attr( $l->city ); ?>"></label></p>
				<p><button class="kp-btn-ghost"><?php esc_html_e( 'ذخیره', 'koushaplus' ); ?></button></p>
			</form>
		</details>

		<h4><?php esc_html_e( 'تاریخچه', 'koushaplus' ); ?></h4>
		<?php self::timeline( KP_Spm_Crm::notes( $l->id, 50 ), false ); ?>
		<?php
	}
}
