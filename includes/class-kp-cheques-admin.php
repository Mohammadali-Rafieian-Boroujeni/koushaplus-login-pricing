<?php
defined( 'ABSPATH' ) || exit;

/**
 * Back office for cheques: one page with KPIs, filters, status changes, CSV export;
 * a cheque box on the order screen; SMS on status change and before the due date.
 */
class KP_Cheques_Admin {

	const CRON = 'kp_cheque_daily';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_post_kp_cheque_status', array( __CLASS__, 'handle_status' ) );
		add_action( 'admin_post_kp_cheque_export', array( __CLASS__, 'export' ) );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'order_box' ), 20 );
		add_action( 'kp_cheque_status_changed', array( __CLASS__, 'on_status' ), 10, 3 );
		add_action( self::CRON, array( __CLASS__, 'daily' ) );
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( strtotime( 'tomorrow 09:00:00' ) - (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ), 'daily', self::CRON );
		}
	}

	public static function menu() {
		$overdue = count( KP_Cheques::query( array( 'window' => 'overdue', 'limit' => 99 ) ) );
		$bubble  = $overdue ? ' <span class="awaiting-mod">' . (int) $overdue . '</span>' : '';
		add_submenu_page( KP_Admin::PARENT, 'چک‌های همکاران', 'چک‌های همکاران' . $bubble, 'manage_woocommerce', 'kp-cheques', array( __CLASS__, 'render' ) );
	}

	private static function filters() {
		return array(
			'status'  => isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : '', // phpcs:ignore
			'window'  => isset( $_GET['window'] ) ? sanitize_key( $_GET['window'] ) : '', // phpcs:ignore
			'q'       => isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : '', // phpcs:ignore
			'user_id' => isset( $_GET['user_id'] ) ? (int) $_GET['user_id'] : 0, // phpcs:ignore
			'limit'   => 500,
		);
	}

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$f    = self::filters();
		$rows = KP_Cheques::query( $f );
		$tot  = KP_Cheques::totals();
		$sum  = function ( $keys ) use ( $tot ) {
			$s = 0;
			$n = 0;
			foreach ( $keys as $k ) {
				if ( isset( $tot[ $k ] ) ) {
					$s += $tot[ $k ]['s'];
					$n += $tot[ $k ]['n'];
				}
			}
			return array( $n, $s );
		};
		$open    = $sum( array( 'pending', 'received', 'confirmed', 'deposited' ) );
		$bounced = $sum( array( 'bounced' ) );
		$week    = KP_Cheques::query( array( 'window' => 'week' ) );
		$overdue = KP_Cheques::query( array( 'window' => 'overdue' ) );
		$base    = admin_url( 'admin.php?page=kp-cheques' );
		?>
		<div class="wrap kp-admin" dir="rtl">
			<h1 class="wp-heading-inline">چک‌های همکاران</h1>
			<a class="page-title-action" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array_merge( array( 'action' => 'kp_cheque_export' ), array_filter( $f ) ), admin_url( 'admin-post.php' ) ), 'kp_cheque_export' ) ); ?>">خروجی CSV</a>
			<?php if ( isset( $_GET['kp_done'] ) ) : // phpcs:ignore ?><div class="notice notice-success is-dismissible"><p>وضعیت چک به‌روز شد.</p></div><?php endif; ?>
			<style>
				.kp-admin .kp-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin:16px 0}
				.kp-admin .kp-kpi{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:14px}
				.kp-admin .kp-kpi b{display:block;font-size:18px;margin-top:4px}
				.kp-admin .kp-kpi--danger{border-color:#d63638;background:#fcf0f1}
				.kp-admin .kp-kpi--warn{border-color:#dba617;background:#fcf9e8}
				.kp-admin .kp-badge{display:inline-block;padding:2px 8px;border-radius:10px;font-size:12px;background:#f0f0f1}
				.kp-admin .kp-badge--cleared{background:#edfaef;color:#00631d}.kp-admin .kp-badge--bounced{background:#fcf0f1;color:#8a2424}
				.kp-admin .kp-badge--received,.kp-admin .kp-badge--confirmed,.kp-admin .kp-badge--deposited{background:#f0f6fc;color:#0a4b78}
				.kp-admin tr.is-overdue td{background:#fff5f5}.kp-admin tr.is-soon td{background:#fffbea}
				.kp-admin .kp-inline{display:flex;gap:4px;align-items:center}
				.kp-admin .kp-inline input[type=text]{width:120px}
			</style>
			<div class="kp-kpis">
				<div class="kp-kpi">چک‌های در جریان<b><?php echo wp_kses_post( wc_price( $open[1] ) ); ?></b><?php echo esc_html( KP_Jalali::fa( $open[0] ) ); ?> فقره</div>
				<div class="kp-kpi kp-kpi--warn">سررسید ۷ روز آینده<b><?php echo wp_kses_post( wc_price( array_sum( wp_list_pluck( $week, 'amount' ) ) ) ); ?></b><?php echo esc_html( KP_Jalali::fa( count( $week ) ) ); ?> فقره</div>
				<div class="kp-kpi kp-kpi--danger">سررسید گذشته و وصول‌نشده<b><?php echo wp_kses_post( wc_price( array_sum( wp_list_pluck( $overdue, 'amount' ) ) ) ); ?></b><?php echo esc_html( KP_Jalali::fa( count( $overdue ) ) ); ?> فقره</div>
				<div class="kp-kpi kp-kpi--danger">برگشتی<b><?php echo wp_kses_post( wc_price( $bounced[1] ) ); ?></b><?php echo esc_html( KP_Jalali::fa( $bounced[0] ) ); ?> فقره</div>
			</div>

			<ul class="subsubsub">
				<li><a href="<?php echo esc_url( $base ); ?>" class="<?php echo ! $f['status'] && ! $f['window'] ? 'current' : ''; ?>">همه</a> |</li>
				<li><a href="<?php echo esc_url( add_query_arg( 'window', 'overdue', $base ) ); ?>" class="<?php echo 'overdue' === $f['window'] ? 'current' : ''; ?>">سررسید گذشته</a> |</li>
				<li><a href="<?php echo esc_url( add_query_arg( 'window', 'week', $base ) ); ?>" class="<?php echo 'week' === $f['window'] ? 'current' : ''; ?>">این هفته</a> |</li>
				<li><a href="<?php echo esc_url( add_query_arg( 'window', 'month', $base ) ); ?>" class="<?php echo 'month' === $f['window'] ? 'current' : ''; ?>">۳۰ روز آینده</a></li>
				<?php foreach ( KP_Cheques::statuses() as $k => $label ) : ?>
					<li> | <a href="<?php echo esc_url( add_query_arg( 'status', $k, $base ) ); ?>" class="<?php echo $k === $f['status'] ? 'current' : ''; ?>"><?php echo esc_html( $label ); ?> <span class="count">(<?php echo esc_html( KP_Jalali::fa( isset( $tot[ $k ] ) ? $tot[ $k ]['n'] : 0 ) ); ?>)</span></a></li>
				<?php endforeach; ?>
			</ul>
			<form method="get" style="float:left;margin:8px 0">
				<input type="hidden" name="page" value="kp-cheques">
				<input type="search" name="q" value="<?php echo esc_attr( $f['q'] ); ?>" placeholder="شناسهٔ صیادی، صاحب حساب، شمارهٔ سپارش">
				<button class="button">جست‌وجو</button>
			</form>
			<table class="widefat striped" style="clear:both">
				<thead><tr><th>سررسید</th><th>مبلغ</th><th>همکار / صاحب حساب</th><th>بانک و شناسهٔ صیادی</th><th>سپارش</th><th>وضعیت</th><th>تغییر وضعیت</th></tr></thead>
				<tbody>
				<?php if ( ! $rows ) : ?>
					<tr><td colspan="7">چکی یافت نشد.</td></tr>
				<?php endif; ?>
				<?php foreach ( $rows as $c ) :
					$dl   = KP_Cheques::days_left( $c->due_date );
					$live = in_array( $c->status, array( 'pending', 'received', 'confirmed', 'deposited' ), true );
					$u    = get_userdata( $c->user_id );
					$st   = KP_Account::store( $c->user_id );
					?>
					<tr class="<?php echo $live ? ( $dl < 0 ? 'is-overdue' : ( $dl <= 7 ? 'is-soon' : '' ) ) : ''; ?>">
						<td><?php echo esc_html( KP_Jalali::from_ymd( $c->due_date ) ); ?><br><small><?php echo $live ? esc_html( $dl >= 0 ? KP_Jalali::fa( $dl ) . ' روز مانده' : KP_Jalali::fa( -$dl ) . ' روز گذشته' ) : ''; ?></small></td>
						<td><b><?php echo wp_kses_post( wc_price( $c->amount ) ); ?></b></td>
						<td><?php if ( $u ) : ?><a href="<?php echo esc_url( add_query_arg( 'user_id', $u->ID, $base ) ); ?>"><?php echo esc_html( '' !== $st['name'] ? $st['name'] : $u->display_name ); ?></a><br><?php endif; ?>
							<small><?php echo esc_html( $c->holder ); ?> — <span dir="ltr"><?php echo esc_html( $c->holder_nid ); ?></span></small></td>
						<td><?php echo esc_html( $c->bank ); ?><br><code dir="ltr"><?php echo esc_html( $c->sayad_id ); ?></code><br><small dir="ltr"><?php echo esc_html( $c->sheba ); ?></small>
							<?php if ( $c->image ) : ?><br><a target="_blank" rel="noopener" href="<?php echo esc_url( add_query_arg( array( 'action' => 'kp_cheque_image_view', 'id' => $c->id, 'nonce' => wp_create_nonce( 'kp_img_' . $c->id ) ), admin_url( 'admin-ajax.php' ) ) ); ?>">تصویر چک</a><?php endif; ?></td>
						<td><?php $o = wc_get_order( $c->order_id ); echo $o ? '<a href="' . esc_url( $o->get_edit_order_url() ) . '">#' . esc_html( $o->get_order_number() ) . '</a>' : '—'; ?></td>
						<td><?php echo KP_Cheques::badge( $c->status ); // phpcs:ignore ?></td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="kp-inline">
								<input type="hidden" name="action" value="kp_cheque_status">
								<input type="hidden" name="id" value="<?php echo (int) $c->id; ?>">
								<input type="hidden" name="back" value="<?php echo esc_attr( remove_query_arg( 'kp_done', wp_unslash( $_SERVER['REQUEST_URI'] ) ) ); // phpcs:ignore ?>">
								<?php wp_nonce_field( 'kp_cheque_status_' . $c->id ); ?>
								<select name="status">
									<?php foreach ( KP_Cheques::statuses() as $k => $label ) : ?>
										<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $c->status, $k ); ?>><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
								<input type="text" name="note" placeholder="یادداشت">
								<button class="button button-small">ثبت</button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	public static function handle_status() {
		$id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0; // phpcs:ignore
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'kp_cheque_status_' . $id );
		$status = isset( $_POST['status'] ) ? sanitize_key( $_POST['status'] ) : ''; // phpcs:ignore
		$note   = isset( $_POST['note'] ) ? sanitize_text_field( wp_unslash( $_POST['note'] ) ) : ''; // phpcs:ignore
		KP_Cheques::set_status( $id, $status, $note );
		$back = isset( $_POST['back'] ) ? esc_url_raw( wp_unslash( $_POST['back'] ) ) : ''; // phpcs:ignore
		wp_safe_redirect( add_query_arg( 'kp_done', 1, wp_validate_redirect( $back, admin_url( 'admin.php?page=kp-cheques' ) ) ) );
		exit;
	}

	public static function export() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'kp_cheque_export' );
		$rows = KP_Cheques::query( array_merge( self::filters(), array( 'limit' => 10000 ) ) );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="kp-cheques-' . current_time( 'Ymd' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // Excel needs the BOM for Persian.
		fputcsv( $out, array( 'شناسه', 'سپارش', 'همکار', 'صاحب حساب', 'کد ملی', 'بانک', 'شناسهٔ صیادی', 'سریال', 'شبا', 'مبلغ', 'سررسید (شمسی)', 'سررسید', 'وضعیت' ) );
		foreach ( $rows as $c ) {
			$st = KP_Account::store( $c->user_id );
			$u  = get_userdata( $c->user_id );
			fputcsv( $out, array( $c->id, $c->order_id, '' !== $st['name'] ? $st['name'] : ( $u ? $u->display_name : '' ), $c->holder, "\t" . $c->holder_nid, $c->bank, "\t" . $c->sayad_id, $c->serial, $c->sheba, $c->amount, KP_Jalali::short( $c->due_date ), $c->due_date, KP_Cheques::status_label( $c->status ) ) );
		}
		fclose( $out ); // phpcs:ignore
		exit;
	}

	public static function order_box( $order ) {
		$rows = KP_Cheques::for_order( $order->get_id() );
		if ( ! $rows ) {
			return;
		}
		echo '<div class="form-field form-field-wide kp-order-cheques"><h3>چک‌های این سپارش</h3><table class="widefat striped"><tbody>';
		foreach ( $rows as $c ) {
			echo '<tr><td>' . wp_kses_post( wc_price( $c->amount ) ) . '</td><td>' . esc_html( KP_Jalali::from_ymd( $c->due_date ) ) . '</td><td>' . esc_html( $c->bank ) . '<br><code dir="ltr">' . esc_html( $c->sayad_id ) . '</code></td><td>' . esc_html( KP_Cheques::status_label( $c->status ) ) . '</td></tr>';
		}
		echo '</tbody></table><p><a href="' . esc_url( admin_url( 'admin.php?page=kp-cheques&q=' . $order->get_id() ) ) . '">مدیریت چک‌ها ←</a></p></div>';
	}

	/* ---------- notifications ---------- */

	private static function mobile_of( $user_id ) {
		$m = get_user_meta( $user_id, 'kp_mobile', true );
		return $m ? $m : KP_Auth::normalize_mobile( get_user_meta( $user_id, 'billing_phone', true ) );
	}

	private static function fill( $tpl, $c ) {
		return strtr( $tpl, array(
			'{sayad}'  => substr( $c->sayad_id, -6 ),
			'{status}' => KP_Cheques::status_label( $c->status ),
			'{amount}' => wp_strip_all_tags( html_entity_decode( wc_price( $c->amount ) ) ),
			'{due}'    => KP_Jalali::short( $c->due_date ),
			'{order}'  => $c->order_id,
		) );
	}

	public static function on_status( $id, $status, $old ) {
		$c = KP_Cheques::get( $id );
		if ( ! $c ) {
			return;
		}
		$order = wc_get_order( $c->order_id );
		if ( $order ) {
			$order->add_order_note( 'چک ' . $c->sayad_id . ': ' . KP_Cheques::status_label( $old ) . ' ← ' . KP_Cheques::status_label( $status ) );
			// All cheques of an on-hold order received/confirmed → start processing.
			if ( 'on-hold' === $order->get_status() && in_array( $status, array( 'received', 'confirmed', 'deposited', 'cleared' ), true ) ) {
				$all = KP_Cheques::for_order( $c->order_id );
				$ok  = ! array_filter( $all, function ( $x ) { return in_array( $x->status, array( 'pending', 'bounced' ), true ); } );
				if ( $ok ) {
					$order->update_status( 'processing', 'همهٔ چک‌های سپارش دریافت شد.' );
				}
			}
		}
		$s = KP_Settings::all();
		if ( ! $s['notify_status'] || ! in_array( $status, array( 'received', 'confirmed', 'cleared', 'bounced', 'returned' ), true ) ) {
			return;
		}
		$mobile = self::mobile_of( $c->user_id );
		if ( $mobile ) {
			KP_SMS::notify( $mobile, $s['sms_status_body'], array( substr( $c->sayad_id, -6 ), KP_Cheques::status_label( $status ), wp_strip_all_tags( html_entity_decode( wc_price( $c->amount ) ) ) ), self::fill( $s['sms_status_text'], $c ) );
		}
	}

	/** Daily: remind colleagues N days before a cheque is due (once per cheque). */
	public static function daily() {
		$days = (int) KP_Settings::get( 'remind_days' );
		if ( $days <= 0 ) {
			return;
		}
		global $wpdb;
		$target = gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' +' . $days . ' days' ) );
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . KP_Cheques::table() . " WHERE reminded = 0 AND status IN ('pending','received','confirmed','deposited') AND due_date BETWEEN %s AND %s", current_time( 'Y-m-d' ), $target ) ); // phpcs:ignore
		$s      = KP_Settings::all();
		foreach ( $rows as $c ) {
			$mobile = self::mobile_of( $c->user_id );
			if ( $mobile ) {
				KP_SMS::notify( $mobile, $s['sms_remind_body'], array( substr( $c->sayad_id, -6 ), wp_strip_all_tags( html_entity_decode( wc_price( $c->amount ) ) ), KP_Jalali::short( $c->due_date ) ), self::fill( $s['sms_remind_text'], $c ) );
			}
			KP_Cheques::mark_reminded( $c->id );
		}
	}
}
