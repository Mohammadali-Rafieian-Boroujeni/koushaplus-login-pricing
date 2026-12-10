<?php
defined( 'ABSPATH' ) || exit;

/**
 * "همکار هستم": a customer asks for colleague pricing (on the login page or in the dashboard);
 * the shop manager approves, the role becomes "همکار" and colleague prices switch on.
 */
class KP_Colleague_Request {

	const META = 'kp_colleague_req';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 63 );
		add_action( 'admin_post_kp_colleague_decide', array( __CLASS__, 'handle_decide' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle_request' ) );
		add_action( 'woocommerce_account_dashboard', array( __CLASS__, 'dashboard_card' ), 4 );
	}

	public static function status( $uid ) {
		return (string) get_user_meta( $uid, self::META, true ); // '' | pending | approved | rejected
	}

	/** Only plain customers can ask; staff and existing colleagues cannot. */
	public static function can_request( $uid ) {
		$u = get_userdata( $uid );
		if ( ! $u || in_array( KP_ROLE, (array) $u->roles, true ) ) {
			return false;
		}
		if ( KP_Auth::is_staff( $u ) ) {
			return false;
		}
		return ! array_diff( (array) $u->roles, array( 'customer', 'subscriber' ) );
	}

	public static function request( $uid ) {
		if ( ! self::can_request( $uid ) || 'pending' === self::status( $uid ) ) {
			return false;
		}
		update_user_meta( $uid, self::META, 'pending' );
		update_user_meta( $uid, self::META . '_at', current_time( 'mysql' ) );
		$u = get_userdata( $uid );
		wp_mail(
			get_option( 'admin_email' ),
			'درخواست همکاری تازه — ' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'کاربر ' . $u->display_name . ' (' . get_user_meta( $uid, 'kp_mobile', true ) . ') درخواست قیمت همکار داده است.' . "\n\n" . admin_url( 'admin.php?page=kp-colleague-requests' )
		);
		return true;
	}

	public static function pending_count() {
		$c = get_users( array( 'meta_key' => self::META, 'meta_value' => 'pending', 'fields' => 'ID', 'number' => 100 ) ); // phpcs:ignore
		return count( $c );
	}

	/* ---------- customer ---------- */

	public static function handle_request() {
		if ( empty( $_POST['kp_colleague_req_nonce'] ) || ! is_user_logged_in() ) { // phpcs:ignore
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( $_POST['kp_colleague_req_nonce'] ), 'kp_colleague_req' ) ) { // phpcs:ignore
			return;
		}
		if ( self::request( get_current_user_id() ) ) {
			wc_add_notice( 'درخواست همکاری شما ثبت شد. پس از تأیید، قیمت همکار برایتان فعال می‌شود. برای تأیید سریع‌تر، مشخصات فروشگاه را کامل کنید.', 'success' );
		}
		wp_safe_redirect( wc_get_account_endpoint_url( KP_Account::EP_STORE ) );
		exit;
	}

	public static function dashboard_card() {
		$uid = get_current_user_id();
		if ( KP_Pricing::is_colleague() ) {
			return;
		}
		$st = self::status( $uid );
		if ( 'pending' === $st ) {
			echo '<div class="kp-alert kp-alert--warn kp-acc" style="margin-bottom:16px">⏳ درخواست همکاری شما در انتظار تأیید است. <a href="' . esc_url( wc_get_account_endpoint_url( KP_Account::EP_STORE ) ) . '">تکمیل مشخصات فروشگاه</a></div>';
			return;
		}
		if ( ! self::can_request( $uid ) ) {
			return;
		}
		echo '<form method="post" class="kp-card kp-acc kp-colleague-cta" style="margin-bottom:16px">';
		wp_nonce_field( 'kp_colleague_req', 'kp_colleague_req_nonce' );
		echo '<div><b>فروشگاه دارید؟</b><p class="kp-muted">با تأیید همکاری، قیمت عمده، تسویه با چک و هدیهٔ کالایی برایتان فعال می‌شود.' . ( 'rejected' === $st ? ' (درخواست پیشین تأیید نشد؛ می‌توانید دوباره بفرستید.)' : '' ) . '</p></div>';
		echo '<button type="submit" class="kp-btn-primary">درخواست همکاری</button></form>';
	}

	/* ---------- admin ---------- */

	public static function menu() {
		$n = self::pending_count();
		add_submenu_page( KP_Admin::PARENT, 'درخواست‌های همکاری', 'درخواست‌های همکاری' . ( $n ? ' <span class="awaiting-mod">' . (int) $n . '</span>' : '' ), 'manage_woocommerce', 'kp-colleague-requests', array( __CLASS__, 'render' ) );
	}

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$show  = isset( $_GET['show'] ) && in_array( $_GET['show'], array( 'approved', 'rejected' ), true ) ? sanitize_key( $_GET['show'] ) : 'pending'; // phpcs:ignore
		$users = get_users( array( 'meta_key' => self::META, 'meta_value' => $show, 'number' => 300 ) ); // phpcs:ignore
		$base  = admin_url( 'admin.php?page=kp-colleague-requests' );
		?>
		<div class="wrap" dir="rtl">
			<h1>درخواست‌های همکاری</h1>
			<?php if ( isset( $_GET['kp_done'] ) ) : // phpcs:ignore ?><div class="notice notice-success is-dismissible"><p>انجام شد.</p></div><?php endif; ?>
			<ul class="subsubsub">
				<li><a href="<?php echo esc_url( $base ); ?>" class="<?php echo 'pending' === $show ? 'current' : ''; ?>">در انتظار</a> |</li>
				<li><a href="<?php echo esc_url( add_query_arg( 'show', 'approved', $base ) ); ?>" class="<?php echo 'approved' === $show ? 'current' : ''; ?>">تأییدشده</a> |</li>
				<li><a href="<?php echo esc_url( add_query_arg( 'show', 'rejected', $base ) ); ?>" class="<?php echo 'rejected' === $show ? 'current' : ''; ?>">ردشده</a></li>
			</ul>
			<table class="widefat striped" style="clear:both">
				<thead><tr><th>کاربر</th><th>موبایل</th><th>فروشگاه</th><th>نشانی</th><th>بازاریاب</th><th>تاریخ</th><th></th></tr></thead>
				<tbody>
				<?php if ( ! $users ) : ?><tr><td colspan="7">موردی نیست.</td></tr><?php endif; ?>
				<?php foreach ( $users as $u ) :
					$s  = KP_Account::store( $u->ID );
					$at = get_user_meta( $u->ID, self::META . '_at', true );
					?>
					<tr>
						<td><a href="<?php echo esc_url( get_edit_user_link( $u->ID ) ); ?>"><?php echo esc_html( $u->display_name ); ?></a></td>
						<td dir="ltr"><?php echo esc_html( get_user_meta( $u->ID, 'kp_mobile', true ) ); ?></td>
						<td><?php echo esc_html( '' !== $s['name'] ? $s['name'] : '— (هنوز وارد نشده)' ); ?><?php echo '' !== $s['nid'] ? '<br><small dir="ltr">' . esc_html( $s['nid'] ) . '</small>' : ''; ?></td>
						<td><?php echo esc_html( trim( $s['city'] . ' ' . $s['address'] ) ); ?><?php echo $s['lat'] ? ' <a target="_blank" rel="noopener" href="' . esc_url( KP_Location::gmaps_url( $s['lat'], $s['lng'] ) ) . '">نقشه</a>' : ''; ?></td>
						<td><?php $mk = KP_Marketer::marketer_of( $u->ID ); echo $mk ? esc_html( KP_Marketer::name_of( $mk ) ) . '<br><code dir="ltr">' . esc_html( KP_Marketer::code_of( $mk ) ) . '</code>' : '—'; ?></td>
						<td><?php echo $at ? esc_html( KP_Jalali::from_ymd( substr( $at, 0, 10 ) ) ) : ''; ?></td>
						<td>
							<?php if ( 'approved' !== $show ) : ?><a class="button button-primary button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=kp_colleague_decide&d=approve&user=' . $u->ID ), 'kp_colleague_decide_' . $u->ID ) ); ?>">تأیید همکاری</a><?php endif; ?>
							<?php if ( 'pending' === $show ) : ?><a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=kp_colleague_decide&d=reject&user=' . $u->ID ), 'kp_colleague_decide_' . $u->ID ) ); ?>">رد</a><?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p class="description">با تأیید، نقش کاربر «همکار» می‌شود و قیمت همکار، تسویه با چک و هدیهٔ کالایی برایش فعال می‌شود. برای سقف اعتبار چک، کاربر را ویرایش کنید.</p>
		</div>
		<?php
	}

	public static function handle_decide() {
		$uid = isset( $_GET['user'] ) ? (int) $_GET['user'] : 0; // phpcs:ignore
		if ( ! current_user_can( 'manage_woocommerce' ) || ( ! current_user_can( 'promote_users' ) && ! current_user_can( 'edit_user', $uid ) ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'kp_colleague_decide_' . $uid );
		$d = isset( $_GET['d'] ) ? sanitize_key( $_GET['d'] ) : ''; // phpcs:ignore
		$u = get_userdata( $uid );
		if ( $u && 'approve' === $d && self::can_request( $uid ) ) {
			$u->set_role( KP_ROLE );
			update_user_meta( $uid, self::META, 'approved' );
			self::sms( $uid, KP_Settings::get( 'sms_approve_body' ), KP_Settings::get( 'sms_approve_text' ) );
		} elseif ( $u && 'reject' === $d ) {
			update_user_meta( $uid, self::META, 'rejected' );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=kp-colleague-requests&kp_done=1' ) );
		exit;
	}

	private static function sms( $uid, $body, $text ) {
		$m = get_user_meta( $uid, 'kp_mobile', true );
		if ( $m && '' !== (string) $text ) {
			KP_SMS::notify( $m, (string) $body, array( get_userdata( $uid )->display_name ), $text );
		}
	}
}
