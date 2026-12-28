<?php
defined( 'ABSPATH' ) || exit;

/** Screens of «فاکتورهای فروش»: list, form (new / edit), detail with history. */
class KP_Spm_Invoices_View {

	private static function money( $v ) {
		return wp_kses_post( wc_price( (float) $v ) );
	}

	private static function notice() {
		$k = 'kp_spm_inv_msg_' . get_current_user_id();
		$m = get_transient( $k );
		if ( is_array( $m ) ) {
			delete_transient( $k );
			echo '<div class="notice notice-' . esc_attr( 'error' === $m[0] ? 'error' : 'success' ) . ' is-dismissible"><p>' . esc_html( $m[1] ) . '</p></div>';
		}
	}

	private static function commission_badge( $row ) {
		if ( ! $row ) {
			return '<span class="description">—</span>';
		}
		return '<span class="kp-inv-c kp-inv-c--' . esc_attr( $row->status ) . '">' . esc_html( KP_Marketer::status_label( $row->status ) ) . '</span>';
	}

	public static function render() {
		if ( ! KP_Spm_Invoices::can() ) {
			return;
		}
		?>
		<div class="wrap kp-admin kp-spm kp-inv" dir="rtl">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'فاکتورهای فروش بازاریابان', 'koushaplus' ); ?></h1>
			<a class="page-title-action" href="<?php echo esc_url( KP_Spm_Invoices::url( array( 'edit' => 'new' ) ) ); ?>"><?php esc_html_e( '+ فاکتور تازه', 'koushaplus' ); ?></a>
			<hr class="wp-header-end">
			<?php self::notice(); ?>
			<?php if ( ! KP_Marketer::enabled() ) : ?><div class="notice notice-warning"><p><?php esc_html_e( 'کد بازاریاب در تنظیمات خاموش است؛ پیش‌نویس ذخیره می‌شود اما ثبت نهایی و پورسانت ممکن نیست.', 'koushaplus' ); ?></p></div><?php endif; ?>
			<?php
			$edit = isset( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : ''; // phpcs:ignore
			$view = isset( $_GET['view'] ) ? (int) $_GET['view'] : 0; // phpcs:ignore
			if ( '' !== $edit ) {
				$inv = 'new' === $edit ? null : KP_Spm_Invoices::get( (int) $edit );
				if ( $inv && ! KP_Spm_Teams::in_scope( $inv->marketer_id ) ) {
					echo '<p>' . esc_html__( 'این فاکتور مربوط به تیم شما نیست.', 'koushaplus' ) . '</p>';
				} else {
					self::form( $inv );
				}
			} elseif ( $view && ( $inv = KP_Spm_Invoices::get( $view ) ) && KP_Spm_Teams::in_scope( $inv->marketer_id ) ) {
				self::detail( $inv );
			} else {
				self::listing();
			}
			?>
		</div>
		<?php
	}

	private static function listing() {
		$f = array(
			'status'   => isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '', // phpcs:ignore
			'marketer' => isset( $_GET['marketer'] ) ? (int) $_GET['marketer'] : 0, // phpcs:ignore
			's'        => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '', // phpcs:ignore
			'jf'       => isset( $_GET['jf'] ) ? sanitize_text_field( wp_unslash( $_GET['jf'] ) ) : '', // phpcs:ignore
			'jt'       => isset( $_GET['jt'] ) ? sanitize_text_field( wp_unslash( $_GET['jt'] ) ) : '', // phpcs:ignore
			'page'     => isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1, // phpcs:ignore
			'review'   => ! empty( $_GET['review'] ), // phpcs:ignore
		);
		$f['from'] = KP_Jalali::parse( $f['jf'] );
		$f['to']   = KP_Jalali::parse( $f['jt'] );
		list( $rows, $total, $sum ) = KP_Spm_Invoices::query( $f );
		$pend = KP_Spm_Audit::can_pay() ? KP_Spm_Invoices::pending_approval() : array();
		$rev  = KP_Spm_Invoices::to_review();
		$scp  = KP_Spm_Teams::scope();
		?>
		<?php if ( null !== $scp ) : ?><p class="description"><?php echo esc_html( sprintf( /* translators: %s: count */ __( 'تیم شما: %s بازاریاب. فقط فاکتورهای تیم خودتان را می‌بینید و ثبت می‌کنید.', 'koushaplus' ), KP_Jalali::fa( count( $scp ) ) ) ); ?><?php if ( ! $scp ) : ?> <b><?php esc_html_e( 'هنوز بازاریابی به تیم شما وصل نشده است؛ مدیر باید در «بازاریابان ← سرپرستان» تیم شما را بچیند.', 'koushaplus' ); ?></b><?php endif; ?></p><?php endif; ?>
		<?php if ( $rev && ! $f['review'] ) : ?><div class="notice notice-info inline"><p><?php echo esc_html( sprintf( /* translators: %s: count */ __( '%s فاکتور از بازاریابان در انتظار بررسی است.', 'koushaplus' ), KP_Jalali::fa( $rev ) ) ); ?> <a href="<?php echo esc_url( KP_Spm_Invoices::url( array( 'review' => 1 ) ) ); ?>"><?php esc_html_e( 'بررسی', 'koushaplus' ); ?></a></p></div><?php endif; ?>
		<?php if ( $pend ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="kp-hub-panel kp-inv-pending">
				<h2><?php echo esc_html( sprintf( /* translators: %s: count */ __( 'پورسانت فاکتورهای در انتظار تأیید مالی (%s)', 'koushaplus' ), KP_Jalali::fa( count( $pend ) ) ) ); ?></h2>
				<input type="hidden" name="action" value="kp_spm_invoice_approve">
				<?php wp_nonce_field( 'kp_spm_invoice_approve' ); ?>
				<table class="widefat striped kp-spm-table">
					<thead><tr><th><input type="checkbox" onclick="document.querySelectorAll('.kp-inv-pending input[name=&quot;ids[]&quot;]').forEach(function(c){c.checked=this.checked}.bind(this))"></th><th><?php esc_html_e( 'فاکتور', 'koushaplus' ); ?></th><th><?php esc_html_e( 'سند', 'koushaplus' ); ?></th><th><?php esc_html_e( 'بازاریاب', 'koushaplus' ); ?></th><th><?php esc_html_e( 'مبلغ فاکتور', 'koushaplus' ); ?></th><th><?php esc_html_e( 'پورسانت', 'koushaplus' ); ?></th><th><?php esc_html_e( 'ثبت‌کننده', 'koushaplus' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $pend as $p ) : ?>
						<tr>
							<td><input type="checkbox" name="ids[]" value="<?php echo (int) $p->id; ?>"></td>
							<td><a href="<?php echo esc_url( KP_Spm_Invoices::url( array( 'view' => (int) $p->id ) ) ); ?>"><?php echo esc_html( $p->invoice_no ); ?></a> <small><?php echo esc_html( KP_Jalali::from_ymd( $p->invoice_date ) ); ?></small></td>
							<td><?php echo esc_html( '' !== $p->voucher_no ? $p->voucher_no : '—' ); ?><?php echo KP_Spm_Invoices::valid_file( $p->file ) ? ' <a href="' . esc_url( KP_Spm_Invoices::file_url( $p ) ) . '" target="_blank">' . esc_html__( 'فایل', 'koushaplus' ) . '</a>' : ''; ?></td>
							<td><?php echo esc_html( KP_Marketer::name_of( $p->marketer_id ) ); ?></td>
							<td><?php echo self::money( $p->amount ); // phpcs:ignore ?></td>
							<td><b><?php echo self::money( $p->c_amount ); // phpcs:ignore ?></b> <small>(<?php echo esc_html( KP_Jalali::fa( (float) $p->rate ) ); ?>٪)</small></td>
							<td><?php echo esc_html( KP_Marketer::name_of( $p->created_by ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p><button class="button button-primary" onclick="return confirm('<?php echo esc_js( __( 'پورسانت فاکتورهای انتخاب‌شده قابل پرداخت شود؟', 'koushaplus' ) ); ?>');"><?php esc_html_e( 'تأیید مالی انتخاب‌شده‌ها', 'koushaplus' ); ?></button></p>
			</form>
		<?php endif; ?>

		<form method="get" class="kp-filterbar">
			<input type="hidden" name="page" value="<?php echo esc_attr( KP_Spm_Invoices::PAGE ); ?>">
			<select name="status"><option value=""><?php esc_html_e( 'همهٔ وضعیت‌ها', 'koushaplus' ); ?></option>
				<?php foreach ( KP_Spm_Invoices::statuses() as $k => $l ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $f['status'], $k ); ?>><?php echo esc_html( $l ); ?></option><?php endforeach; ?>
			</select>
			<select name="marketer"><option value="0"><?php esc_html_e( 'همهٔ بازاریابان', 'koushaplus' ); ?></option>
				<?php foreach ( KP_Spm_Teams::marketers( false ) as $u ) : ?><option value="<?php echo (int) $u->ID; ?>" <?php selected( $f['marketer'], $u->ID ); ?>><?php echo esc_html( KP_Marketer::name_of( $u->ID ) ); ?></option><?php endforeach; ?>
			</select>
			<input type="text" name="jf" value="<?php echo esc_attr( $f['jf'] ); ?>" placeholder="<?php esc_attr_e( 'از ۱۴۰۵/۰۹/۰۱', 'koushaplus' ); ?>" size="11" dir="ltr">
			<input type="text" name="jt" value="<?php echo esc_attr( $f['jt'] ); ?>" placeholder="<?php esc_attr_e( 'تا', 'koushaplus' ); ?>" size="11" dir="ltr">
			<label><input type="checkbox" name="review" value="1" <?php checked( $f['review'] ); ?>> <?php esc_html_e( 'فقط ارسال‌های بازاریاب در انتظار بررسی', 'koushaplus' ); ?></label>
			<input type="search" name="s" value="<?php echo esc_attr( $f['s'] ); ?>" placeholder="<?php esc_attr_e( 'شمارهٔ فاکتور، سند، مشتری', 'koushaplus' ); ?>">
			<button class="button"><?php esc_html_e( 'نمایش', 'koushaplus' ); ?></button>
		</form>

		<p class="kp-inv-sum"><?php echo esc_html( sprintf( /* translators: %s: count */ __( '%s فاکتور', 'koushaplus' ), KP_Jalali::fa( $total ) ) ); ?> — <?php esc_html_e( 'جمع فاکتورهای ثبت‌شده:', 'koushaplus' ); ?> <?php echo self::money( $sum ? $sum->amount : 0 ); // phpcs:ignore ?> — <?php esc_html_e( 'پورسانت:', 'koushaplus' ); ?> <?php echo self::money( $sum ? $sum->commission : 0 ); // phpcs:ignore ?></p>

		<div class="kp-spm-scroll">
		<table class="widefat striped kp-spm-table">
			<thead><tr><th><?php esc_html_e( 'شمارهٔ فاکتور', 'koushaplus' ); ?></th><th><?php esc_html_e( 'تاریخ', 'koushaplus' ); ?></th><th><?php esc_html_e( 'شمارهٔ سند', 'koushaplus' ); ?></th><th><?php esc_html_e( 'بازاریاب', 'koushaplus' ); ?></th><th><?php esc_html_e( 'مشتری', 'koushaplus' ); ?></th><th><?php esc_html_e( 'مبلغ', 'koushaplus' ); ?></th><th><?php esc_html_e( 'پورسانت', 'koushaplus' ); ?></th><th><?php esc_html_e( 'وضعیت', 'koushaplus' ); ?></th><th></th></tr></thead>
			<tbody>
			<?php if ( ! $rows ) : ?><tr><td colspan="9"><?php esc_html_e( 'فاکتوری نیست. از «+ فاکتور تازه» شروع کنید.', 'koushaplus' ); ?></td></tr><?php endif; ?>
			<?php foreach ( $rows as $r ) : $c = KP_Spm_Invoices::commission_row( $r ); ?>
				<tr>
					<td><a href="<?php echo esc_url( KP_Spm_Invoices::url( array( 'view' => (int) $r->id ) ) ); ?>"><b dir="ltr"><?php echo esc_html( $r->invoice_no ); ?></b></a></td>
					<td><?php echo esc_html( KP_Jalali::from_ymd( $r->invoice_date ) ); ?></td>
					<td dir="ltr"><?php echo esc_html( '' !== $r->voucher_no ? $r->voucher_no : '—' ); ?><?php echo KP_Spm_Invoices::valid_file( $r->file ) ? ' 📎' : ''; ?></td>
					<td><?php echo esc_html( KP_Marketer::name_of( $r->marketer_id ) ); ?></td>
					<td><?php echo esc_html( '' !== $r->customer_name ? $r->customer_name : '—' ); ?><?php echo '' !== $r->customer_mobile ? '<br><small dir="ltr">' . esc_html( $r->customer_mobile ) . '</small>' : ''; ?></td>
					<td><?php echo self::money( $r->amount ); // phpcs:ignore ?></td>
					<td><?php echo 'draft' === $r->status ? '—' : self::money( $r->commission ) . ' <small>(' . esc_html( KP_Jalali::fa( (float) $r->rate ) ) . '٪)</small><br>' . self::commission_badge( $c ); // phpcs:ignore ?></td>
					<td><span class="kp-inv-s kp-inv-s--<?php echo esc_attr( $r->status ); ?>"><?php echo esc_html( KP_Spm_Invoices::status_label( $r->status ) ); ?></span><?php echo 'marketer' === $r->source ? '<br><small class="kp-inv-src">' . esc_html__( 'ارسال بازاریاب', 'koushaplus' ) . '</small>' : ''; ?></td>
					<td><?php if ( 'cancelled' !== $r->status ) : ?><a href="<?php echo esc_url( KP_Spm_Invoices::url( array( 'edit' => (int) $r->id ) ) ); ?>"><?php esc_html_e( 'ویرایش', 'koushaplus' ); ?></a><?php endif; ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php
		$pages = (int) ceil( $total / KP_Spm_Invoices::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $f['page'], 'total' => $pages ) ) ) . '</div></div>';
		}
	}

	private static function form( $inv ) {
		if ( $inv && 'cancelled' === $inv->status ) {
			echo '<p>' . esc_html__( 'فاکتور لغوشده قابل ویرایش نیست.', 'koushaplus' ) . '</p>';
			return;
		}
		$k    = 'kp_spm_inv_form_' . get_current_user_id();
		$old  = get_transient( $k );
		delete_transient( $k );
		$v    = is_array( $old ) ? $old : array(
			'invoice_no'      => $inv ? $inv->invoice_no : '',
			'voucher_no'      => $inv ? $inv->voucher_no : '',
			'jdate'           => $inv ? KP_Jalali::short( $inv->invoice_date ) : KP_Jalali::short( current_time( 'Y-m-d' ) ),
			'marketer_id'     => $inv ? (int) $inv->marketer_id : 0,
			'amount'          => $inv ? (string) (float) $inv->amount : '',
			'customer_mobile' => $inv ? $inv->customer_mobile : '',
			'customer_name'   => $inv ? $inv->customer_name : '',
			'note'            => $inv ? $inv->note : '',
		);
		$row  = $inv ? KP_Spm_Invoices::commission_row( $inv ) : null;
		$paid = $row && 'paid' === $row->status;
		$lock = $paid ? 'readonly' : '';
		$list = KP_Spm_Teams::marketers( true );
		$ids  = wp_list_pluck( $list, 'ID' );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="kp-hub-panel kp-inv-form">
			<h2><?php echo $inv ? esc_html( sprintf( /* translators: %s: number */ __( 'ویرایش فاکتور %s', 'koushaplus' ), $inv->invoice_no ) ) . ' <span class="kp-inv-s kp-inv-s--' . esc_attr( $inv->status ) . '">' . esc_html( KP_Spm_Invoices::status_label( $inv->status ) ) . '</span>' : esc_html__( 'فاکتور تازه', 'koushaplus' ); ?></h2>
			<?php if ( $inv && 'draft' === $inv->status && 'marketer' === $inv->source ) : ?>
				<p class="notice notice-info inline" style="padding:8px 12px"><?php esc_html_e( 'این فاکتور را بازاریاب از سایت فرستاده است. شماره، مبلغ و سند را با حسابداری تطبیق دهید و سپس «ثبت نهایی» کنید؛ برای رد کردن، آن را با ذکر دلیل لغو کنید (دلیل را بازاریاب می‌بیند).', 'koushaplus' ); ?></p>
			<?php endif; ?>
			<?php if ( $inv && 'registered' === $inv->status ) : ?>
				<p class="notice notice-warning inline" style="padding:8px 12px"><?php echo $paid ? esc_html__( 'پورسانت این فاکتور پرداخت شده است؛ فقط شمارهٔ سند، نام مشتری، توضیح و فایل سند قابل تغییر است.', 'koushaplus' ) : esc_html__( 'این فاکتور ثبت شده است. تغییر مبلغ، تاریخ، بازاریاب یا مشتری، پورسانت را از نو حساب می‌کند و دوباره به تأیید مالی نیاز دارد. همهٔ تغییرات در تاریخچه می‌مانند.', 'koushaplus' ); ?></p>
			<?php endif; ?>
			<input type="hidden" name="action" value="kp_spm_invoice_save">
			<input type="hidden" name="id" value="<?php echo $inv ? (int) $inv->id : 0; ?>">
			<?php wp_nonce_field( 'kp_spm_invoice_save' ); ?>
			<table class="form-table" role="presentation">
				<tr><th><label for="kp-inv-no"><?php esc_html_e( 'شمارهٔ فاکتور', 'koushaplus' ); ?> *</label></th><td><input id="kp-inv-no" type="text" name="invoice_no" value="<?php echo esc_attr( $v['invoice_no'] ); ?>" required maxlength="40" dir="ltr" <?php echo esc_attr( $lock ); ?>><p class="description"><?php esc_html_e( 'دقیقاً همان شمارهٔ فاکتور در نرم‌افزار حسابداری. تکراری پذیرفته نمی‌شود.', 'koushaplus' ); ?></p></td></tr>
				<tr><th><label for="kp-inv-v"><?php esc_html_e( 'شمارهٔ سند حسابداری', 'koushaplus' ); ?></label></th><td><input id="kp-inv-v" type="text" name="voucher_no" value="<?php echo esc_attr( $v['voucher_no'] ); ?>" maxlength="40" dir="ltr"></td></tr>
				<tr><th><label for="kp-inv-d"><?php esc_html_e( 'تاریخ فاکتور', 'koushaplus' ); ?> *</label></th><td><input id="kp-inv-d" type="text" name="jdate" value="<?php echo esc_attr( $v['jdate'] ); ?>" required placeholder="1405/09/18" size="12" dir="ltr" <?php echo esc_attr( $lock ); ?>></td></tr>
				<tr><th><label for="kp-inv-m"><?php esc_html_e( 'بازاریاب', 'koushaplus' ); ?> *</label></th><td>
					<?php if ( $paid ) : ?>
						<input type="hidden" name="marketer_id" value="<?php echo (int) $inv->marketer_id; ?>"><b><?php echo esc_html( KP_Marketer::name_of( $inv->marketer_id ) ); ?></b>
					<?php else : ?>
						<select id="kp-inv-m" name="marketer_id" required><option value=""><?php esc_html_e( '— انتخاب —', 'koushaplus' ); ?></option>
							<?php if ( $inv && ! in_array( (int) $inv->marketer_id, array_map( 'intval', $ids ), true ) ) : ?><option value="<?php echo (int) $inv->marketer_id; ?>" selected><?php echo esc_html( KP_Marketer::name_of( $inv->marketer_id ) . ' (' . __( 'غیرفعال', 'koushaplus' ) . ')' ); ?></option><?php endif; ?>
							<?php foreach ( $list as $u ) : $ri = KP_Marketer::rate_info( $u->ID ); ?><option value="<?php echo (int) $u->ID; ?>" <?php selected( (int) $v['marketer_id'], (int) $u->ID ); ?>><?php echo esc_html( KP_Marketer::name_of( $u->ID ) . ' — ' . KP_Marketer::code_of( $u->ID ) . ' — ' . KP_Jalali::fa( $ri[0] ) . '٪' ); ?></option><?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'درصد کنار نام، درصد فعلی بازاریاب است (اختصاصی، سطح یا پیش‌فرض) و در لحظهٔ ثبت نهایی روی فاکتور می‌ماند.', 'koushaplus' ); ?></p>
					<?php endif; ?>
				</td></tr>
				<tr><th><label for="kp-inv-a"><?php esc_html_e( 'مبلغ مبنای پورسانت', 'koushaplus' ); ?> *</label></th><td><input id="kp-inv-a" type="text" inputmode="numeric" name="amount" value="<?php echo esc_attr( $v['amount'] ); ?>" required dir="ltr" size="16" <?php echo esc_attr( $lock ); ?>> <?php echo esc_html( get_woocommerce_currency_symbol() ); ?><p class="description"><?php esc_html_e( 'مبلغ خالص کالا (بدون حمل و مالیات)، همان مبنایی که برای سفارش‌های سایت به کار می‌رود.', 'koushaplus' ); ?></p></td></tr>
				<tr><th><label for="kp-inv-cm"><?php esc_html_e( 'موبایل مشتری', 'koushaplus' ); ?></label></th><td><input id="kp-inv-cm" type="text" name="customer_mobile" value="<?php echo esc_attr( $v['customer_mobile'] ); ?>" maxlength="15" dir="ltr" <?php echo esc_attr( $lock ); ?>><p class="description"><?php esc_html_e( 'اختیاری. اگر این شماره در سایت ثبت‌نام کرده باشد، فاکتور به حساب او وصل می‌شود؛ مشتریِ وابسته به بازاریاب دیگر پذیرفته نمی‌شود.', 'koushaplus' ); ?></p></td></tr>
				<tr><th><label for="kp-inv-cn"><?php esc_html_e( 'نام مشتری / فروشگاه', 'koushaplus' ); ?></label></th><td><input id="kp-inv-cn" type="text" name="customer_name" value="<?php echo esc_attr( $v['customer_name'] ); ?>" maxlength="120" style="width:22em"></td></tr>
				<tr><th><label for="kp-inv-f"><?php esc_html_e( 'فایل سند / فاکتور', 'koushaplus' ); ?></label></th><td><input id="kp-inv-f" type="file" name="doc" accept=".jpg,.jpeg,.png,.pdf">
					<?php if ( $inv && KP_Spm_Invoices::valid_file( $inv->file ) ) : ?><p><a href="<?php echo esc_url( KP_Spm_Invoices::file_url( $inv ) ); ?>" target="_blank"><?php echo esc_html( __( 'فایل فعلی:', 'koushaplus' ) . ' ' . $inv->file_name ); ?></a> — <?php esc_html_e( 'فایل تازه جایگزین می‌شود؛ فایل قبلی پاک نمی‌شود.', 'koushaplus' ); ?></p><?php endif; ?>
					<p class="description"><?php esc_html_e( 'JPG، PNG یا PDF تا ۵ مگابایت. فایل‌ها بیرون از کتابخانهٔ رسانه و فقط برای کاربران مجاز قابل دیدن‌اند.', 'koushaplus' ); ?></p></td></tr>
				<tr><th><label for="kp-inv-n"><?php esc_html_e( 'توضیح', 'koushaplus' ); ?></label></th><td><input id="kp-inv-n" type="text" name="note" value="<?php echo esc_attr( $v['note'] ); ?>" maxlength="255" style="width:30em"></td></tr>
			</table>
			<p class="submit">
				<?php if ( ! $inv || 'draft' === $inv->status ) : ?>
					<button class="button" name="do" value="draft"><?php esc_html_e( 'ذخیرهٔ پیش‌نویس', 'koushaplus' ); ?></button>
					<button class="button button-primary" name="do" value="register" onclick="return confirm('<?php echo esc_js( __( 'فاکتور ثبت نهایی شود؟ پورسانت آن در دفتر پورسانت ثبت می‌شود.', 'koushaplus' ) ); ?>');"><?php esc_html_e( 'ذخیره و ثبت نهایی', 'koushaplus' ); ?></button>
					<?php if ( KP_Spm_Audit::can_pay() ) : ?><label style="margin-inline-start:10px"><input type="checkbox" name="approve" value="1"> <?php esc_html_e( 'تأیید مالی هم‌زمان (پورسانت بی‌درنگ قابل پرداخت شود)', 'koushaplus' ); ?></label><?php endif; ?>
				<?php else : ?>
					<button class="button button-primary" name="do" value="save"><?php esc_html_e( 'ذخیرهٔ تغییرات', 'koushaplus' ); ?></button>
				<?php endif; ?>
				<a class="button-link" href="<?php echo esc_url( $inv ? KP_Spm_Invoices::url( array( 'view' => (int) $inv->id ) ) : KP_Spm_Invoices::url() ); ?>"><?php esc_html_e( 'انصراف', 'koushaplus' ); ?></a>
			</p>
		</form>
		<?php
	}

	private static function detail( $inv ) {
		$row  = KP_Spm_Invoices::commission_row( $inv );
		$hist = $row ? KP_Marketer::history( $row->id ) : array();
		$aud  = KP_Spm_Audit::for_object( 'invoice', $inv->id, 30 );
		?>
		<p><a href="<?php echo esc_url( KP_Spm_Invoices::url() ); ?>">→ <?php esc_html_e( 'همهٔ فاکتورها', 'koushaplus' ); ?></a></p>
		<div class="kp-spm-cols">
			<div class="kp-hub-panel">
				<h2><?php echo esc_html( sprintf( /* translators: %s: number */ __( 'فاکتور %s', 'koushaplus' ), $inv->invoice_no ) ); ?> <span class="kp-inv-s kp-inv-s--<?php echo esc_attr( $inv->status ); ?>"><?php echo esc_html( KP_Spm_Invoices::status_label( $inv->status ) ); ?></span></h2>
				<table class="widefat striped kp-spm-table">
					<tbody>
						<tr><th><?php esc_html_e( 'تاریخ', 'koushaplus' ); ?></th><td><?php echo esc_html( KP_Jalali::from_ymd( $inv->invoice_date ) ); ?></td></tr>
						<tr><th><?php esc_html_e( 'شمارهٔ سند', 'koushaplus' ); ?></th><td dir="ltr"><?php echo esc_html( '' !== $inv->voucher_no ? $inv->voucher_no : '—' ); ?></td></tr>
						<tr><th><?php esc_html_e( 'فایل سند', 'koushaplus' ); ?></th><td><?php echo KP_Spm_Invoices::valid_file( $inv->file ) ? '<a href="' . esc_url( KP_Spm_Invoices::file_url( $inv ) ) . '" target="_blank">' . esc_html( $inv->file_name ) . '</a>' : '—'; ?></td></tr>
						<tr><th><?php esc_html_e( 'بازاریاب', 'koushaplus' ); ?></th><td><?php echo esc_html( KP_Marketer::name_of( $inv->marketer_id ) . ' (' . KP_Marketer::code_of( $inv->marketer_id ) . ')' ); ?></td></tr>
						<tr><th><?php esc_html_e( 'مشتری', 'koushaplus' ); ?></th><td><?php echo esc_html( '' !== $inv->customer_name ? $inv->customer_name : '—' ); ?> <span dir="ltr"><?php echo esc_html( $inv->customer_mobile ); ?></span><?php echo (int) $inv->customer_id ? ' — <a href="' . esc_url( get_edit_user_link( $inv->customer_id ) ) . '">' . esc_html__( 'حساب در سایت', 'koushaplus' ) . '</a>' : ''; ?></td></tr>
						<tr><th><?php esc_html_e( 'مبلغ مبنای پورسانت', 'koushaplus' ); ?></th><td><?php echo self::money( $inv->amount ); // phpcs:ignore ?></td></tr>
						<tr><th><?php esc_html_e( 'پورسانت', 'koushaplus' ); ?></th><td><?php echo 'draft' === $inv->status ? esc_html__( 'پس از ثبت نهایی', 'koushaplus' ) : self::money( $inv->commission ) . ' (' . esc_html( KP_Jalali::fa( (float) $inv->rate ) ) . '٪) ' . self::commission_badge( $row ); // phpcs:ignore ?></td></tr>
						<?php if ( '' !== $inv->note ) : ?><tr><th><?php esc_html_e( 'توضیح', 'koushaplus' ); ?></th><td><?php echo esc_html( $inv->note ); ?></td></tr><?php endif; ?>
						<?php if ( 'cancelled' === $inv->status ) : ?><tr><th><?php esc_html_e( 'دلیل لغو', 'koushaplus' ); ?></th><td><?php echo esc_html( $inv->cancel_reason ); ?></td></tr><?php endif; ?>
						<tr><th><?php esc_html_e( 'ثبت‌کننده', 'koushaplus' ); ?></th><td><?php echo esc_html( KP_Marketer::name_of( $inv->created_by ) . ' — ' . KP_Jalali::from_ymd( substr( $inv->created_at, 0, 10 ) ) . ( 'marketer' === $inv->source ? ' — ' . __( 'ارسال بازاریاب از سایت', 'koushaplus' ) : '' ) ); ?></td></tr>
						<?php $sup = KP_Spm_Teams::supervisor_of( $inv->marketer_id ); if ( $sup ) : ?><tr><th><?php esc_html_e( 'سرپرست تیم', 'koushaplus' ); ?></th><td><?php echo esc_html( KP_Spm_Teams::name( $sup ) ); ?></td></tr><?php endif; ?>
					</tbody>
				</table>
				<p class="kp-inv-actions">
					<?php if ( 'cancelled' !== $inv->status ) : ?><a class="button" href="<?php echo esc_url( KP_Spm_Invoices::url( array( 'edit' => (int) $inv->id ) ) ); ?>"><?php esc_html_e( 'ویرایش', 'koushaplus' ); ?></a><?php endif; ?>
				</p>
				<?php if ( $row && 'pending' === $row->status && 'registered' === $inv->status && KP_Spm_Audit::can_pay() ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="kp-spm-form">
						<input type="hidden" name="action" value="kp_spm_invoice_approve"><input type="hidden" name="single" value="1"><input type="hidden" name="ids[]" value="<?php echo (int) $inv->id; ?>">
						<?php wp_nonce_field( 'kp_spm_invoice_approve' ); ?>
						<button class="button button-primary"><?php esc_html_e( 'تأیید مالی پورسانت', 'koushaplus' ); ?></button>
					</form>
				<?php endif; ?>
				<?php if ( KP_Spm_Invoices::can_move( $inv->status, 'cancelled' ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="kp-spm-form">
						<h3 class="kp-spm-h3"><?php esc_html_e( 'لغو فاکتور', 'koushaplus' ); ?></h3>
						<input type="hidden" name="action" value="kp_spm_invoice_cancel"><input type="hidden" name="id" value="<?php echo (int) $inv->id; ?>">
						<?php wp_nonce_field( 'kp_spm_invoice_cancel_' . (int) $inv->id ); ?>
						<label><?php esc_html_e( 'دلیل (اجباری)', 'koushaplus' ); ?> <input type="text" name="reason" required minlength="5" maxlength="255" style="width:20em"></label>
						<button class="button button-link-delete" onclick="return confirm('<?php echo esc_js( $row && 'paid' === $row->status ? __( 'پورسانت این فاکتور پرداخت شده است. فاکتور لغو شود؟ بازپس‌گیری مبلغ با واحد مالی است.', 'koushaplus' ) : __( 'فاکتور لغو شود؟ پورسانت پرداخت‌نشدهٔ آن باطل می‌شود. این کار برگشت‌پذیر نیست.', 'koushaplus' ) ); ?>');"><?php esc_html_e( 'لغو فاکتور', 'koushaplus' ); ?></button>
					</form>
				<?php endif; ?>
			</div>
			<div class="kp-hub-panel">
				<h2><?php esc_html_e( 'تاریخچه', 'koushaplus' ); ?></h2>
				<?php if ( $hist ) : ?>
					<h3 class="kp-spm-h3"><?php esc_html_e( 'دفتر پورسانت', 'koushaplus' ); ?></h3>
					<ul class="kp-spm-rank">
						<?php foreach ( $hist as $h ) : ?>
							<li><span><?php echo esc_html( KP_Jalali::from_ymd( substr( $h->created_at, 0, 10 ) ) ); ?></span> <b><?php echo esc_html( ( '' !== $h->from_status ? KP_Marketer::status_label( $h->from_status ) . ' ← ' : '' ) . KP_Marketer::status_label( $h->to_status ) ); ?></b> <?php echo self::money( $h->new_amount ); // phpcs:ignore ?> <small><?php echo esc_html( $h->reason . ' — ' . KP_Marketer::name_of( $h->actor_id ) ); ?></small></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<h3 class="kp-spm-h3"><?php esc_html_e( 'تغییرات فاکتور', 'koushaplus' ); ?></h3>
				<ul class="kp-spm-rank">
					<?php foreach ( $aud as $a ) : ?>
						<li><span><?php echo esc_html( KP_Jalali::from_ymd( substr( $a->created_at, 0, 10 ) ) . ' ' . substr( $a->created_at, 11, 5 ) ); ?></span> <b><?php echo esc_html( KP_Spm_Audit::label( $a->action ) ); ?></b> <small><?php echo esc_html( KP_Marketer::name_of( $a->actor_id ) . ( '' !== $a->note ? ' — ' . implode( '، ', array_map( array( 'KP_Spm_Invoices', 'field_label' ), explode( ',', $a->note ) ) ) : '' ) ); ?></small></li>
					<?php endforeach; ?>
				</ul>
			</div>
		</div>
		<?php
	}
	/** Marketer status text of one invoice (what they need to know, nothing internal). */
	public static function marketer_status( $inv, $row ) {
		if ( 'draft' === $inv->status ) {
			return __( 'در انتظار بررسی سرپرست', 'koushaplus' );
		}
		if ( 'cancelled' === $inv->status ) {
			return __( 'رد / لغو شد', 'koushaplus' ) . ( '' !== (string) $inv->cancel_reason ? ': ' . $inv->cancel_reason : '' );
		}
		$m = array(
			'pending'  => __( 'ثبت شد — در انتظار تأیید مالی', 'koushaplus' ),
			'approved' => __( 'تأیید شد — قابل پرداخت', 'koushaplus' ),
			'paid'     => __( 'پورسانت پرداخت شد', 'koushaplus' ),
			'void'     => __( 'باطل', 'koushaplus' ),
		);
		return $row && isset( $m[ $row->status ] ) ? $m[ $row->status ] : __( 'ثبت شد', 'koushaplus' );
	}

	/** «فاکتورهای من» in the marketer panel: send a sales invoice for review, follow its status. */
	public static function render_panel( $uid ) {
		if ( ! KP_Spm::on( 'invoices' ) || ! KP_Marketer::is_marketer( $uid ) ) {
			return;
		}
		$can  = KP_Spm_Invoices::front_on( $uid );
		$list = KP_Spm_Invoices::of_marketer( $uid, 20 );
		if ( ! $can && ! $list ) {
			return;
		}
		$ri = KP_Marketer::rate_info( $uid );
		?>
		<section class="kp-card kp-spm-inv" id="kp-invoices" data-nav="<?php esc_attr_e( 'فاکتورها', 'koushaplus' ); ?>">
			<div class="kp-card__head"><h3><?php esc_html_e( 'فاکتورهای فروش من', 'koushaplus' ); ?></h3><span><?php echo esc_html( sprintf( /* translators: %s: rate */ __( 'درصد فعلی شما %s', 'koushaplus' ), KP_Jalali::fa( $ri[0] ) . '٪' ) ); ?></span></div>
			<?php if ( $can ) : ?>
				<details<?php echo $list ? '' : ' open'; ?>>
					<summary><b><?php esc_html_e( '+ ثبت فاکتور فروش حضوری', 'koushaplus' ); ?></b></summary>
					<p class="kp-muted"><?php esc_html_e( 'فروشی که بیرون از سایت انجام داده‌اید و در حسابداری فاکتور خورده را اینجا بفرستید. سرپرست فروش آن را با حسابداری تطبیق می‌دهد و ثبت نهایی می‌کند؛ پس از تأیید مالی پورسانت آن قابل پرداخت می‌شود.', 'koushaplus' ); ?></p>
					<form method="post" enctype="multipart/form-data" class="kp-inv-front">
						<input type="hidden" name="kp_inv_do" value="add">
						<input type="hidden" name="kp_inv_nonce" value="<?php echo esc_attr( wp_create_nonce( 'kp_inv_' . $uid ) ); ?>">
						<label><?php esc_html_e( 'شمارهٔ فاکتور حسابداری *', 'koushaplus' ); ?><input type="text" name="kp_inv_invoice_no" required maxlength="40" dir="ltr"></label>
						<label><?php esc_html_e( 'تاریخ فاکتور *', 'koushaplus' ); ?><input type="text" name="kp_inv_jdate" required value="<?php echo esc_attr( KP_Jalali::short( current_time( 'Y-m-d' ) ) ); ?>" dir="ltr" placeholder="1405/09/18"></label>
						<label><?php esc_html_e( 'مبلغ کالا (بدون حمل و مالیات) *', 'koushaplus' ); ?><input type="text" name="kp_inv_amount" required inputmode="numeric" dir="ltr"></label>
						<label><?php esc_html_e( 'نام مشتری / فروشگاه', 'koushaplus' ); ?><input type="text" name="kp_inv_customer_name" maxlength="120"></label>
						<label><?php esc_html_e( 'موبایل مشتری', 'koushaplus' ); ?><input type="tel" name="kp_inv_customer_mobile" maxlength="15" dir="ltr"></label>
						<label><?php esc_html_e( 'شمارهٔ سند (اگر دارید)', 'koushaplus' ); ?><input type="text" name="kp_inv_voucher_no" maxlength="40" dir="ltr"></label>
						<label class="kp-inv-front__wide"><?php esc_html_e( 'عکس یا PDF فاکتور (تا ۵ مگابایت)', 'koushaplus' ); ?><input type="file" name="kp_inv_doc" accept=".jpg,.jpeg,.png,.pdf"></label>
						<label class="kp-inv-front__wide"><?php esc_html_e( 'توضیح', 'koushaplus' ); ?><input type="text" name="kp_inv_note" maxlength="255"></label>
						<button type="submit" class="kp-btn"><?php esc_html_e( 'ارسال برای بررسی', 'koushaplus' ); ?></button>
					</form>
				</details>
			<?php endif; ?>
			<?php if ( $list ) : ?>
				<div class="kp-table-wrap">
					<table class="kp-table kp-table--cards kp-inv-mine">
						<thead><tr><th><?php esc_html_e( 'فاکتور', 'koushaplus' ); ?></th><th><?php esc_html_e( 'تاریخ', 'koushaplus' ); ?></th><th><?php esc_html_e( 'مبلغ', 'koushaplus' ); ?></th><th><?php esc_html_e( 'پورسانت', 'koushaplus' ); ?></th><th><?php esc_html_e( 'وضعیت', 'koushaplus' ); ?></th></tr></thead>
						<tbody>
						<?php foreach ( $list as $inv ) : $row = KP_Spm_Invoices::commission_row( $inv ); ?>
							<tr>
								<td data-label="<?php esc_attr_e( 'فاکتور', 'koushaplus' ); ?>"><span dir="ltr"><?php echo esc_html( $inv->invoice_no ); ?></span></td>
								<td data-label="<?php esc_attr_e( 'تاریخ', 'koushaplus' ); ?>"><?php echo esc_html( KP_Jalali::from_ymd( $inv->invoice_date ) ); ?></td>
								<td data-label="<?php esc_attr_e( 'مبلغ', 'koushaplus' ); ?>"><?php echo self::money( $inv->amount ); // phpcs:ignore ?></td>
								<td data-label="<?php esc_attr_e( 'پورسانت', 'koushaplus' ); ?>"><?php echo 'registered' === $inv->status ? self::money( $inv->commission ) : '—'; // phpcs:ignore ?></td>
								<td class="kp-td-wide" data-label="<?php esc_attr_e( 'وضعیت', 'koushaplus' ); ?>"><?php echo esc_html( self::marketer_status( $inv, $row ) ); ?>
									<?php if ( $can && 'draft' === $inv->status && 'marketer' === $inv->source ) : ?>
										<form method="post" class="kp-inline-form">
											<input type="hidden" name="kp_inv_do" value="withdraw"><input type="hidden" name="id" value="<?php echo (int) $inv->id; ?>">
											<input type="hidden" name="kp_inv_nonce" value="<?php echo esc_attr( wp_create_nonce( 'kp_inv_' . $uid ) ); ?>">
											<button type="submit" class="kp-link" onclick="return confirm('<?php echo esc_js( __( 'این فاکتور پس گرفته شود؟', 'koushaplus' ) ); ?>');"><?php esc_html_e( 'پس گرفتن', 'koushaplus' ); ?></button>
										</form>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}
}
