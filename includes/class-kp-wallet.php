<?php
defined( 'ABSPATH' ) || exit;

/**
 * کیف پول مشتری — an append-only ledger (kp_wallet). Balance = SUM(amount) of the user's rows.
 *
 *  - Every movement carries a unique ref (topup:123, order:456, reversal:456 …), so a hook that
 *    fires twice can never post twice (idempotent), and each user's posts run under a MySQL
 *    named lock, so two checkouts at once cannot spend the same balance (no double spend).
 *  - Top-up: an order with one fee line «شارژ کیف پول», paid on WooCommerce's order-pay page with
 *    the shop's online gateways; credited when the order is paid (processing / completed).
 *  - Checkout: «پرداخت از کیف پول» applies the balance (all or part) as a negative fee; the amount
 *    is debited when the order is created and returned automatically if it is cancelled / refunded.
 *  - Manager: manual credit / debit with a reason, refund an order to the wallet, pay marketer
 *    commission into the marketer's wallet. Customers see balance, top-up and full history.
 * Pure helpers (amount parsing, top-up validation, checkout share) are unit-tested.
 */
class KP_Wallet {

	const DB_VERSION = '1';
	const EP         = 'kp-wallet';
	const PAGE       = 'kp-wallet';
	const FEE_ID     = 'kp_wallet';
	const TOPUP      = '_kp_wallet_topup';  // order meta: top-up amount
	const USED       = '_kp_wallet_used';   // order meta: amount paid from the wallet

	/* ---------- pure helpers (unit-tested) ---------- */

	public static function types() {
		return array(
			'topup'      => array( 'شارژ کیف پول', '+' ),
			'purchase'   => array( 'پرداخت سپارش', '−' ),
			'reversal'   => array( 'بازگشت مبلغ سپارش لغوشده', '+' ),
			'refund'     => array( 'بازگشت وجه', '+' ),
			'adjust_in'  => array( 'واریز فروشگاه', '+' ),
			'adjust_out' => array( 'کسر فروشگاه', '−' ),
			'commission' => array( 'واریز پورسانت بازاریابی', '+' ),
			'topup_rev'  => array( 'برگشت شارژ', '−' ),
		);
	}

	public static function type_label( $t ) {
		$all = self::types();
		return isset( $all[ $t ] ) ? $all[ $t ][0] : $t;
	}

	/** «۱٬۲۵۰٬۰۰۰ تومان» / "1,250,000" → 1250000.0 */
	public static function parse_amount( $raw ) {
		return (float) preg_replace( '/[^0-9.]/', '', KP_Auth::normalize_digits( (string) $raw ) );
	}

	/** '' when fine, else the reason (for the customer). */
	public static function topup_error( $amount, $min, $max ) {
		if ( $amount <= 0 ) {
			return 'مبلغ شارژ را بنویسید.';
		}
		if ( $amount < $min ) {
			return 'کمترین مبلغ شارژ ' . KP_Jalali::fa( number_format( $min, 0, '.', '٬' ) ) . ' است.';
		}
		if ( $max > 0 && $amount > $max ) {
			return 'بیشترین مبلغ شارژ ' . KP_Jalali::fa( number_format( $max, 0, '.', '٬' ) ) . ' است.';
		}
		return '';
	}

	/** How much of the wallet to use for a payable amount. */
	public static function checkout_share( $balance, $payable ) {
		return max( 0.0, min( (float) $balance, (float) $payable ) );
	}

	/** Would a debit leave the wallet negative? (half a unit of tolerance for rounding) */
	public static function can_debit( $balance, $amount ) {
		return (float) $balance - abs( (float) $amount ) > -0.005;
	}

	/* ---------- settings / audience ---------- */

	public static function enabled() {
		return (bool) KP_Settings::get( 'wallet_enabled' );
	}

	/** Wallet features for this user (or the current one)? */
	public static function for_user( $uid = 0 ) {
		$uid = $uid ? $uid : get_current_user_id();
		if ( ! self::enabled() || ! $uid ) {
			return false;
		}
		if ( 'colleagues' === KP_Settings::get( 'wallet_audience' ) ) {
			$u = get_userdata( $uid );
			return $u && array_intersect( array( KP_ROLE, KP_Marketer::ROLE, KP_Spm_Invoices::ROLE ), (array) $u->roles );
		}
		return true;
	}

	/** Enabled online gateways that can take a top-up (no cheque, no cash on delivery). */
	public static function topup_gateways() {
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return array();
		}
		$out = array();
		foreach ( WC()->payment_gateways()->payment_gateways() as $id => $g ) {
			if ( 'yes' === $g->enabled && ! in_array( $id, self::blocked_gateways(), true ) ) {
				$out[ $id ] = $g->get_title();
			}
		}
		return $out;
	}

	private static function blocked_gateways() {
		return array( 'kp_cheque', 'cod' );
	}

	public static function money( $n ) {
		return KP_Credit::money( $n );
	}

	/* ---------- storage ---------- */

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'kp_wallet';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE $t (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			amount decimal(20,2) NOT NULL DEFAULT 0,
			balance decimal(20,2) NOT NULL DEFAULT 0,
			type varchar(16) NOT NULL DEFAULT '',
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			ref varchar(80) NOT NULL DEFAULT '',
			note varchar(255) NOT NULL DEFAULT '',
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY ref (ref),
			KEY user_created (user_id, created_at),
			KEY order_id (order_id)
		) {$wpdb->get_charset_collate()};" );
		update_option( 'kp_wallet_db', self::DB_VERSION );
	}

	public static function maybe_install() {
		if ( get_option( 'kp_wallet_db' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	public static function balance( $uid ) {
		global $wpdb;
		return round( (float) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(amount),0) FROM ' . self::table() . ' WHERE user_id = %d', $uid ) ), 2 ); // phpcs:ignore
	}

	public static function by_ref( $ref ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE ref = %s', $ref ) ); // phpcs:ignore
	}

	/**
	 * Post one movement. $amount > 0 credits, < 0 debits. Idempotent on $ref.
	 * Returns the row ID, or WP_Error (kp_wallet_low when the balance is not enough).
	 */
	public static function post( $uid, $amount, $type, $ref, $note = '', $order_id = 0 ) {
		global $wpdb;
		$uid    = (int) $uid;
		$amount = round( (float) $amount, 2 );
		if ( ! $uid || 0.0 === $amount || '' === (string) $ref || ! isset( self::types()[ $type ] ) ) {
			return new WP_Error( 'kp_wallet_bad', 'تراکنش نامعتبر است.' );
		}
		$lock = 'kp_wallet_' . $uid;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
			return new WP_Error( 'kp_wallet_busy', 'کیف پول در حال به‌روزرسانی است؛ چند لحظهٔ دیگر بیازمایید.' );
		}
		$done = self::by_ref( $ref );
		if ( $done ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			return (int) $done->id; // already posted — idempotent
		}
		$bal = self::balance( $uid );
		if ( $amount < 0 && ! self::can_debit( $bal, $amount ) ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			return new WP_Error( 'kp_wallet_low', 'موجودی کیف پول کافی نیست (موجودی: ' . wp_strip_all_tags( self::money( $bal ) ) . ').' );
		}
		$ok = $wpdb->insert( self::table(), array( // phpcs:ignore
			'user_id'    => $uid,
			'amount'     => $amount,
			'balance'    => round( $bal + $amount, 2 ),
			'type'       => $type,
			'order_id'   => (int) $order_id,
			'ref'        => substr( (string) $ref, 0, 80 ),
			'note'       => sanitize_text_field( substr( (string) $note, 0, 255 ) ),
			'created_by' => get_current_user_id(),
			'created_at' => current_time( 'mysql' ),
		) );
		$id = $ok ? (int) $wpdb->insert_id : 0;
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		if ( ! $id ) {
			$again = self::by_ref( $ref ); // lost a race on the unique ref
			return $again ? (int) $again->id : new WP_Error( 'kp_wallet_db', 'ثبت تراکنش ناموفق بود.' );
		}
		self::sms( $uid, $amount, round( $bal + $amount, 2 ), $note );
		do_action( 'kp_wallet_posted', $id, $uid, $amount, $type );
		return $id;
	}

	private static function sms( $uid, $amount, $balance, $note ) {
		$tpl = (string) KP_Settings::get( 'sms_wallet_text' );
		$m   = get_user_meta( $uid, 'kp_mobile', true );
		if ( '' === trim( $tpl ) || ! $m ) {
			return;
		}
		KP_SMS::notify( $m, '', array(), strtr( $tpl, array(
			'{sign}'    => $amount > 0 ? '+' : '−',
			'{amount}'  => wp_strip_all_tags( self::money( abs( $amount ) ) ),
			'{balance}' => wp_strip_all_tags( self::money( $balance ) ),
			'{note}'    => $note,
		) ) );
	}

	/** History: $dir '' | in | out. */
	public static function history( $uid, $dir = '', $page = 1, $per = 20 ) {
		global $wpdb;
		$w = $wpdb->prepare( 'user_id = %d', $uid );
		if ( 'in' === $dir ) {
			$w .= ' AND amount > 0';
		} elseif ( 'out' === $dir ) {
			$w .= ' AND amount < 0';
		}
		$total = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE $w" ); // phpcs:ignore
		$rows  = $wpdb->get_results( 'SELECT * FROM ' . self::table() . " WHERE $w ORDER BY id DESC LIMIT " . (int) $per . ' OFFSET ' . (int) ( ( max( 1, $page ) - 1 ) * $per ) ); // phpcs:ignore
		return array( (array) $rows, $total );
	}

	public static function summary() {
		global $wpdb;
		$t = self::table();
		return array(
			'balance' => (float) $wpdb->get_var( "SELECT COALESCE(SUM(amount),0) FROM $t" ), // phpcs:ignore
			'wallets' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM (SELECT user_id FROM $t GROUP BY user_id HAVING ABS(SUM(amount)) > 0.004) x" ), // phpcs:ignore
			'topup30' => (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount),0) FROM $t WHERE type = 'topup' AND created_at >= %s", gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) . ' -30 days' ) ) ) ), // phpcs:ignore
		);
	}

	/* ---------- hooks ---------- */

	public static function init() {
		if ( ! self::enabled() ) {
			add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 61 ); // manager still sees the ledger
			add_action( 'admin_post_kp_wallet_adjust', array( __CLASS__, 'handle_adjust' ) );
			return;
		}
		// Customer.
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'menu' ), 22 );
		add_filter( 'woocommerce_endpoint_' . self::EP . '_title', function () { return 'کیف پول'; } );
		add_action( 'woocommerce_account_' . self::EP . '_endpoint', array( __CLASS__, 'page' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle_topup' ) );

		// Top-up orders.
		add_filter( 'woocommerce_available_payment_gateways', array( __CLASS__, 'topup_gateways_filter' ), 50 );
		add_filter( 'woocommerce_payment_complete_order_status', array( __CLASS__, 'topup_paid_status' ), 20, 3 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'on_paid' ), 20 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'on_paid' ), 20 );
		add_filter( 'woocommerce_my_account_my_orders_actions', array( __CLASS__, 'order_actions' ), 30, 2 );

		// Checkout.
		add_action( 'woocommerce_review_order_before_payment', array( __CLASS__, 'checkout_box' ), 20 );
		add_filter( 'woocommerce_update_order_review_fragments', array( __CLASS__, 'checkout_fragment' ) );
		add_action( 'woocommerce_checkout_update_order_review', array( __CLASS__, 'remember_choice' ) );
		add_action( 'woocommerce_cart_calculate_fees', array( __CLASS__, 'apply_fee' ), 99 );
		add_action( 'woocommerce_checkout_create_order_fee_item', array( __CLASS__, 'tag_fee_item' ), 10, 3 );
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'debit_order' ), 5 );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'reverse_order' ), 20 );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'reverse_order' ), 20 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'checkout_assets' ), 20 );

		// Manager.
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 61 );
		add_action( 'admin_post_kp_wallet_adjust', array( __CLASS__, 'handle_adjust' ) );
		add_action( 'admin_post_kp_wallet_refund', array( __CLASS__, 'handle_refund' ) );
		add_action( 'admin_post_kp_wallet_export', array( __CLASS__, 'handle_export' ) );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'order_box' ), 40 );
		add_action( 'show_user_profile', array( __CLASS__, 'user_row' ), 25 );
		add_action( 'edit_user_profile', array( __CLASS__, 'user_row' ), 25 );
	}

	/* ---------- customer: menu & page ---------- */

	public static function menu( $items ) {
		if ( ! self::for_user() ) {
			return $items;
		}
		$out = array();
		foreach ( $items as $k => $v ) {
			$out[ $k ] = $v;
			if ( 'orders' === $k ) {
				$out[ self::EP ] = 'کیف پول';
			}
		}
		if ( ! isset( $out[ self::EP ] ) ) {
			$out = array_slice( $out, 0, 1, true ) + array( self::EP => 'کیف پول' ) + array_slice( $out, 1, null, true );
		}
		return $out;
	}

	public static function url( $args = array() ) {
		return add_query_arg( $args, wc_get_account_endpoint_url( self::EP ) );
	}

	/** Pending (unpaid) top-up orders of a user. */
	private static function pending_topups( $uid ) {
		return wc_get_orders( array( 'customer_id' => $uid, 'status' => array( 'pending', 'failed' ), 'limit' => 5, 'meta_key' => self::TOPUP, 'meta_compare' => 'EXISTS' ) ); // phpcs:ignore
	}

	public static function page() {
		$uid = get_current_user_id();
		if ( ! self::for_user( $uid ) ) {
			echo '<div class="kp-empty">کیف پول برای حساب شما فعال نیست.</div>';
			return;
		}
		$bal     = self::balance( $uid );
		$dir     = isset( $_GET['dir'] ) && in_array( $_GET['dir'], array( 'in', 'out' ), true ) ? sanitize_key( $_GET['dir'] ) : ''; // phpcs:ignore
		$pg      = isset( $_GET['wp'] ) ? max( 1, (int) $_GET['wp'] ) : 1; // phpcs:ignore
		list( $rows, $total ) = self::history( $uid, $dir, $pg, 15 );
		$s       = KP_Settings::all();
		$presets = array_filter( array_map( 'floatval', explode( ',', (string) $s['wallet_presets'] ) ) );
		$can_top = $s['wallet_topup'] && self::topup_gateways();
		$pending = self::pending_topups( $uid );
		?>
		<div class="kp-acc kp-wallet">
			<section class="kp-wallet-hero">
				<div class="kp-wallet-hero__main">
					<span class="kp-wallet-hero__label">موجودی کیف پول</span>
					<b class="kp-wallet-hero__balance" data-kp-balance><?php echo esc_html( self::money( $bal ) ); ?></b>
					<span class="kp-wallet-hero__sub"><?php echo $bal > 0 ? 'در برگهٔ تسویه، «پرداخت از کیف پول» را بزنید.' : 'کیف پول را شارژ کنید و سریع‌تر خرید کنید.'; ?></span>
				</div>
				<div class="kp-wallet-hero__actions">
					<?php if ( $can_top ) : ?><a class="kp-btn-primary" href="#kp-topup">+ شارژ کیف پول</a><?php endif; ?>
					<a class="kp-btn-ghost" href="<?php echo esc_url( wc_get_page_permalink( 'shop' ) ); ?>">خرید از فروشگاه</a>
				</div>
			</section>

			<?php foreach ( $pending as $o ) : ?>
				<div class="kp-alert kp-alert--warn">شارژ <?php echo esc_html( self::money( $o->get_meta( self::TOPUP ) ) ); ?> در انتظار پرداخت است. <a href="<?php echo esc_url( $o->get_checkout_payment_url() ); ?>">پرداخت</a></div>
			<?php endforeach; ?>
			<?php if ( isset( $_GET['kp_topup'] ) && 'ok' === $_GET['kp_topup'] ) : // phpcs:ignore ?>
				<div class="kp-alert kp-alert--ok">✓ کیف پول شارژ شد.</div>
			<?php endif; ?>

			<?php if ( $can_top ) : ?>
				<form method="post" class="kp-card kp-topup" id="kp-topup" data-min="<?php echo esc_attr( (float) $s['wallet_min'] ); ?>" data-max="<?php echo esc_attr( (float) $s['wallet_max'] ); ?>" data-currency="<?php echo esc_attr( KP_Credit::currency_word() ); ?>">
					<?php wp_nonce_field( 'kp_wallet_topup', 'kp_wallet_nonce' ); ?>
					<div class="kp-card__head"><h3>شارژ کیف پول</h3><span>پرداخت امن با <?php echo esc_html( implode( '، ', self::topup_gateways() ) ); ?></span></div>
					<div class="kp-amount__chips kp-topup__chips" role="group" aria-label="مبلغ‌های پیشنهادی">
						<?php foreach ( $presets as $p ) : ?><button type="button" class="kp-chip-btn" data-value="<?php echo esc_attr( $p ); ?>"><?php echo esc_html( self::money( $p ) ); ?></button><?php endforeach; ?>
					</div>
					<div class="kp-topup__row">
						<div class="kp-amount__field kp-topup__field"><input name="kp_amount" inputmode="numeric" dir="ltr" placeholder="<?php echo esc_attr( number_format( (float) $s['wallet_min'] ) ); ?>" aria-label="مبلغ شارژ" required><span class="kp-amount__cur"><?php echo esc_html( KP_Credit::currency_word() ); ?></span></div>
						<button type="submit" class="kp-btn-primary kp-btn-lg">پرداخت و شارژ</button>
					</div>
					<p class="kp-amount__words kp-topup__words" aria-live="polite"></p>
					<p class="kp-muted">کمترین <?php echo esc_html( self::money( $s['wallet_min'] ) ); ?> و بیشترین <?php echo esc_html( self::money( $s['wallet_max'] ) ); ?> در هر شارژ. پس از پرداخت، موجودی بی‌درنگ افزایش می‌یابد.</p>
				</form>
			<?php endif; ?>

			<section class="kp-card">
				<div class="kp-card__head">
					<h3>گردش حساب</h3>
					<nav class="kp-seg" aria-label="فیلتر تراکنش‌ها">
						<?php foreach ( array( '' => 'همه', 'in' => 'واریز', 'out' => 'برداشت' ) as $k => $l ) : ?>
							<a class="<?php echo $dir === $k ? 'is-active' : ''; ?>" href="<?php echo esc_url( self::url( $k ? array( 'dir' => $k ) : array() ) ); ?>"><?php echo esc_html( $l ); ?></a>
						<?php endforeach; ?>
					</nav>
				</div>
				<?php if ( ! $rows ) : ?>
					<div class="kp-empty kp-empty--flat"><div class="kp-empty__icon" aria-hidden="true">👛</div><p>هنوز تراکنشی ثبت نشده است.</p></div>
				<?php else : ?>
					<ul class="kp-tx">
						<?php foreach ( $rows as $r ) : $in = (float) $r->amount > 0; $o = $r->order_id ? wc_get_order( $r->order_id ) : null; ?>
							<li class="kp-tx__item <?php echo $in ? 'is-in' : 'is-out'; ?>">
								<span class="kp-tx__icon" aria-hidden="true"><?php echo $in ? '↓' : '↑'; ?></span>
								<span class="kp-tx__body">
									<b><?php echo esc_html( self::type_label( $r->type ) ); ?></b>
									<small><?php echo esc_html( KP_Jalali::from_ymd( substr( $r->created_at, 0, 10 ) ) . ' — ' . KP_Jalali::fa( substr( $r->created_at, 11, 5 ) ) ); ?><?php echo $o ? ' · <a href="' . esc_url( $o->get_view_order_url() ) . '">سپارش ' . esc_html( KP_Jalali::fa( $o->get_order_number() ) ) . '</a>' : ''; ?><?php echo $r->note ? ' · ' . esc_html( $r->note ) : ''; ?></small>
								</span>
								<span class="kp-tx__amount"><b><?php echo esc_html( ( $in ? '+' : '−' ) . self::money( abs( $r->amount ) ) ); ?></b><small>موجودی: <?php echo esc_html( self::money( $r->balance ) ); ?></small></span>
							</li>
						<?php endforeach; ?>
					</ul>
					<?php $pages = (int) ceil( $total / 15 ); if ( $pages > 1 ) : ?>
						<nav class="kp-pager">
							<?php if ( $pg > 1 ) : ?><a class="kp-btn-ghost" href="<?php echo esc_url( self::url( array_filter( array( 'dir' => $dir, 'wp' => $pg - 1 ) ) ) ); ?>">→ جدیدتر</a><?php endif; ?>
							<span><?php echo esc_html( KP_Jalali::fa( $pg ) . ' از ' . KP_Jalali::fa( $pages ) ); ?></span>
							<?php if ( $pg < $pages ) : ?><a class="kp-btn-ghost" href="<?php echo esc_url( self::url( array_filter( array( 'dir' => $dir, 'wp' => $pg + 1 ) ) ) ); ?>">قدیمی‌تر ←</a><?php endif; ?>
						</nav>
					<?php endif; ?>
				<?php endif; ?>
			</section>
		</div>
		<?php
	}

	/* ---------- top-up ---------- */

	public static function handle_topup() {
		if ( empty( $_POST['kp_wallet_nonce'] ) || ! is_user_logged_in() ) { // phpcs:ignore
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( $_POST['kp_wallet_nonce'] ), 'kp_wallet_topup' ) ) { // phpcs:ignore
			wc_add_notice( 'نشست منقضی شده است. دوباره بیازمایید.', 'error' );
			return;
		}
		$uid = get_current_user_id();
		$s   = KP_Settings::all();
		if ( ! self::for_user( $uid ) || ! $s['wallet_topup'] || ! self::topup_gateways() ) {
			wc_add_notice( 'شارژ آنلاین کیف پول در دسترس نیست.', 'error' );
			wp_safe_redirect( self::url() );
			exit;
		}
		$amount = self::parse_amount( isset( $_POST['kp_amount'] ) ? wp_unslash( $_POST['kp_amount'] ) : '' ); // phpcs:ignore
		$err    = self::topup_error( $amount, (float) $s['wallet_min'], (float) $s['wallet_max'] );
		if ( '' !== $err ) {
			wc_add_notice( $err, 'error' );
			wp_safe_redirect( self::url() . '#kp-topup' );
			exit;
		}
		$order = self::create_topup_order( $uid, $amount );
		if ( is_wp_error( $order ) ) {
			wc_add_notice( $order->get_error_message(), 'error' );
			wp_safe_redirect( self::url() );
			exit;
		}
		wp_safe_redirect( $order->get_checkout_payment_url() );
		exit;
	}

	public static function create_topup_order( $uid, $amount ) {
		$order = wc_create_order( array( 'customer_id' => $uid, 'created_via' => 'kp_wallet' ) );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$fee = new WC_Order_Item_Fee();
		$fee->set_name( 'شارژ کیف پول' );
		$fee->set_amount( $amount );
		$fee->set_total( $amount );
		$fee->set_tax_status( 'none' );
		$order->add_item( $fee );
		$customer = new WC_Customer( $uid );
		foreach ( array( 'first_name', 'last_name', 'phone', 'email', 'city', 'address_1', 'postcode', 'country', 'state' ) as $f ) {
			$getter = 'get_billing_' . $f;
			$setter = 'set_billing_' . $f;
			if ( is_callable( array( $customer, $getter ) ) && '' !== (string) $customer->$getter() ) {
				$order->$setter( $customer->$getter() );
			}
		}
		if ( ! $order->get_billing_phone() ) {
			$order->set_billing_phone( (string) get_user_meta( $uid, 'kp_mobile', true ) );
		}
		$order->update_meta_data( self::TOPUP, $amount );
		$order->calculate_totals( false );
		$order->set_status( 'pending' );
		$order->save();
		$order->add_order_note( 'سپارش شارژ کیف پول به مبلغ ' . wp_strip_all_tags( self::money( $amount ) ) . '.' );
		return $order;
	}

	public static function is_topup( $order ) {
		return $order instanceof WC_Order && '' !== (string) $order->get_meta( self::TOPUP );
	}

	/** On the order-pay page of a top-up: online gateways only. */
	public static function topup_gateways_filter( $gateways ) {
		if ( ! is_checkout_pay_page() ) {
			return $gateways;
		}
		$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );
		if ( self::is_topup( $order ) ) {
			foreach ( self::blocked_gateways() as $id ) {
				unset( $gateways[ $id ] );
			}
		}
		return $gateways;
	}

	public static function is_topup_payment_page() {
		if ( ! function_exists( 'is_checkout_pay_page' ) || ! is_checkout_pay_page() ) {
			return false;
		}
		return self::is_topup( wc_get_order( absint( get_query_var( 'order-pay' ) ) ) );
	}

	/** A paid top-up has nothing to ship: go straight to completed. */
	public static function topup_paid_status( $status, $order_id, $order = null ) {
		$order = $order ? $order : wc_get_order( $order_id );
		return self::is_topup( $order ) ? 'completed' : $status;
	}

	public static function on_paid( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! self::is_topup( $order ) || ! $order->get_customer_id() ) {
			return;
		}
		$amount = (float) $order->get_meta( self::TOPUP );
		$r      = self::post( $order->get_customer_id(), $amount, 'topup', 'topup:' . $order_id, '', $order_id );
		if ( ! is_wp_error( $r ) && ! $order->get_meta( '_kp_wallet_credited' ) ) {
			$order->update_meta_data( '_kp_wallet_credited', current_time( 'mysql' ) );
			$order->save_meta_data();
			$order->add_order_note( 'کیف پول مشتری ' . wp_strip_all_tags( self::money( $amount ) ) . ' شارژ شد.' );
		}
	}

	/** «پرداخت» for an unpaid top-up, never «خرید دوباره» (there is nothing to buy again). */
	public static function order_actions( $actions, $order ) {
		if ( self::is_topup( $order ) ) {
			unset( $actions['kp-again'], $actions['order-again'] );
		}
		return $actions;
	}

	/* ---------- checkout ---------- */

	private static function session_on() {
		return function_exists( 'WC' ) && WC()->session && 'yes' === WC()->session->get( 'kp_use_wallet' );
	}

	public static function checkout_assets() {
		if ( function_exists( 'is_checkout' ) && is_checkout() && ! is_wc_endpoint_url( 'order-pay' ) && self::for_user() && KP_Settings::get( 'wallet_checkout' ) ) {
			wp_enqueue_style( 'kp-login', KP_URL . 'assets/kp.css', array(), KP_VERSION );
			wp_add_inline_script( 'wc-checkout', "jQuery(function($){ $(document.body).on('change','input[name=\"kp_use_wallet\"]',function(){ $(document.body).trigger('update_checkout'); }); });" );
		}
	}

	public static function checkout_box() {
		if ( ! KP_Settings::get( 'wallet_checkout' ) || ! self::for_user() ) {
			return;
		}
		$bal = self::balance( get_current_user_id() );
		if ( $bal <= 0 ) {
			return;
		}
		$fee = self::current_fee();
		?>
		<div class="kp-wallet-pay<?php echo $fee > 0 ? ' is-on' : ''; ?>">
			<label class="kp-wallet-pay__row">
				<input type="checkbox" name="kp_use_wallet" value="1" <?php checked( self::session_on() ); ?>>
				<span class="kp-wallet-pay__text"><b>پرداخت از کیف پول</b><small>موجودی: <?php echo esc_html( self::money( $bal ) ); ?></small></span>
				<?php if ( $fee > 0 ) : ?><span class="kp-wallet-pay__amount">−<?php echo esc_html( self::money( $fee ) ); ?></span><?php endif; ?>
			</label>
			<?php if ( $fee > 0 ) : ?>
				<p class="kp-wallet-pay__hint"><?php echo WC()->cart && (float) WC()->cart->get_total( 'edit' ) <= 0.004 ? '✓ کل مبلغ از کیف پول پرداخت می‌شود.' : 'باقی‌مانده را با روش پرداخت زیر بپردازید.'; ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/** WooCommerce does not re-run the before-payment hook on checkout updates: refresh the box as a fragment. */
	public static function checkout_fragment( $fragments ) {
		ob_start();
		self::checkout_box();
		$html = trim( ob_get_clean() );
		if ( '' !== $html ) {
			$fragments['.kp-wallet-pay'] = $html;
		}
		return $fragments;
	}

	/** Fee currently on the cart (positive number). */
	private static function current_fee() {
		if ( ! WC()->cart ) {
			return 0.0;
		}
		foreach ( WC()->cart->get_fees() as $f ) {
			if ( self::FEE_ID === $f->id ) {
				return abs( (float) $f->total );
			}
		}
		return 0.0;
	}

	public static function remember_choice( $post_data ) {
		parse_str( (string) $post_data, $d );
		if ( WC()->session ) {
			WC()->session->set( 'kp_use_wallet', ! empty( $d['kp_use_wallet'] ) ? 'yes' : 'no' );
		}
	}

	public static function apply_fee( $cart ) {
		if ( ( is_admin() && ! wp_doing_ajax() ) || ! self::session_on() || ! KP_Settings::get( 'wallet_checkout' ) || ! self::for_user() ) {
			return;
		}
		$payable = (float) $cart->get_cart_contents_total() + (float) $cart->get_cart_contents_tax() + (float) $cart->get_shipping_total() + (float) $cart->get_shipping_tax();
		foreach ( $cart->fees_api()->get_fees() as $f ) {
			if ( self::FEE_ID !== $f->id ) {
				$payable += (float) $f->amount;
			}
		}
		$use = round( self::checkout_share( self::balance( get_current_user_id() ), $payable ), wc_get_price_decimals() );
		if ( $use > 0 ) {
			$cart->fees_api()->add_fee( array( 'id' => self::FEE_ID, 'name' => 'پرداخت از کیف پول', 'amount' => -$use, 'taxable' => false ) );
		}
	}

	public static function tag_fee_item( $item, $fee_key, $fee ) {
		if ( isset( $fee->id ) && self::FEE_ID === $fee->id ) {
			$item->add_meta_data( '_kp_wallet', 1, true );
		}
	}

	/** Amount paid from the wallet on an order (from its tagged fee line). */
	public static function order_wallet_fee( $order ) {
		foreach ( $order->get_fees() as $item ) {
			if ( $item->get_meta( '_kp_wallet' ) ) {
				return abs( (float) $item->get_total() );
			}
		}
		return 0.0;
	}

	public static function debit_order( $order ) {
		$amt = self::order_wallet_fee( $order );
		if ( $amt <= 0 || ! $order->get_customer_id() ) {
			return;
		}
		$r = self::post( $order->get_customer_id(), -$amt, 'purchase', 'order:' . $order->get_id(), '', $order->get_id() );
		if ( is_wp_error( $r ) ) {
			$order->update_status( 'failed', 'پرداخت از کیف پول ناموفق: ' . $r->get_error_message() );
			throw new Exception( esc_html( $r->get_error_message() . ' گزینهٔ «پرداخت از کیف پول» را بردارید یا دوباره بیازمایید.' ) );
		}
		$order->update_meta_data( self::USED, $amt );
		$order->save_meta_data();
		$order->add_order_note( wp_strip_all_tags( self::money( $amt ) ) . ' از کیف پول مشتری پرداخت شد.' );
		if ( WC()->session ) {
			WC()->session->set( 'kp_use_wallet', 'no' );
		}
	}

	/** Cancelled / refunded order: the wallet share goes back once. Paid top-ups are taken back if possible. */
	public static function reverse_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->get_customer_id() ) {
			return;
		}
		$used = (float) $order->get_meta( self::USED );
		if ( $used > 0 && self::by_ref( 'order:' . $order_id ) && ! self::by_ref( 'reversal:' . $order_id ) ) {
			$r = self::post( $order->get_customer_id(), $used, 'reversal', 'reversal:' . $order_id, '', $order_id );
			if ( ! is_wp_error( $r ) ) {
				$order->add_order_note( wp_strip_all_tags( self::money( $used ) ) . ' به کیف پول مشتری بازگشت.' );
			}
		}
		if ( self::is_topup( $order ) && self::by_ref( 'topup:' . $order_id ) && ! self::by_ref( 'topup_rev:' . $order_id ) ) {
			$amt = (float) $order->get_meta( self::TOPUP );
			$r   = self::post( $order->get_customer_id(), -$amt, 'topup_rev', 'topup_rev:' . $order_id, 'لغو شارژ ' . $order->get_order_number(), $order_id );
			$order->add_order_note( is_wp_error( $r ) ? 'برگشت شارژ از کیف پول ممکن نشد: ' . $r->get_error_message() : 'شارژ از کیف پول برداشته شد.' );
		}
	}

	/* ---------- manager ---------- */

	public static function admin_menu() {
		add_submenu_page( KP_Admin::PARENT, 'کیف پول مشتریان', 'کیف پول', 'manage_woocommerce', self::PAGE, array( __CLASS__, 'render' ) );
	}

	private static function admin_url( $args = array() ) {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::PAGE ) );
	}

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'wallets'; // phpcs:ignore
		$sum = self::summary();
		?>
		<div class="wrap kp-hub" dir="rtl">
			<h1 class="wp-heading-inline">کیف پول مشتریان</h1>
			<?php if ( isset( $_GET['kp_msg'] ) ) : // phpcs:ignore ?><div class="notice notice-<?php echo isset( $_GET['kp_err'] ) ? 'error' : 'success'; // phpcs:ignore ?> is-dismissible"><p><?php echo esc_html( wp_unslash( $_GET['kp_msg'] ) ); // phpcs:ignore ?></p></div><?php endif; ?>
			<?php if ( ! self::enabled() ) : ?><div class="notice notice-warning"><p>کیف پول در تنظیمات خاموش است؛ مشتریان آن را نمی‌بینند. <a href="<?php echo esc_url( KP_Settings::url( 'wallet' ) ); ?>">تنظیمات</a></p></div><?php endif; ?>
			<section class="kp-hub-grid" style="margin:12px 0 16px">
				<div class="kp-hub-card kp-hub-card--info"><span class="kp-hub-card__label">جمع موجودی کیف پول‌ها (بدهی فروشگاه)</span><b class="kp-hub-card__value"><?php echo wp_kses_post( wc_price( $sum['balance'] ) ); ?></b></div>
				<div class="kp-hub-card"><span class="kp-hub-card__label">کیف پول دارای موجودی</span><b class="kp-hub-card__value"><?php echo esc_html( KP_Jalali::fa( $sum['wallets'] ) ); ?></b></div>
				<div class="kp-hub-card kp-hub-card--ok"><span class="kp-hub-card__label">شارژ ۳۰ روز اخیر</span><b class="kp-hub-card__value"><?php echo wp_kses_post( wc_price( $sum['topup30'] ) ); ?></b></div>
			</section>
			<nav class="nav-tab-wrapper">
				<a class="nav-tab <?php echo 'wallets' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( self::admin_url() ); ?>">کیف پول‌ها</a>
				<a class="nav-tab <?php echo 'tx' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( self::admin_url( array( 'tab' => 'tx' ) ) ); ?>">تراکنش‌ها</a>
				<a class="nav-tab <?php echo 'adjust' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( self::admin_url( array( 'tab' => 'adjust' ) ) ); ?>">شارژ / کسر دستی</a>
			</nav>
			<?php
			if ( 'adjust' === $tab && ! KP_Spm_Audit::can_pay() ) {
				echo '<div class="notice notice-warning inline"><p>شارژ و کسر دستی کیف پول فقط برای مدیر کل (دسترسی مالی) فعال است.</p></div>';
			} elseif ( 'adjust' === $tab ) {
				self::render_adjust();
			} elseif ( 'tx' === $tab ) {
				self::render_tx();
			} else {
				self::render_wallets();
			}
			?>
		</div>
		<?php
	}

	private static function user_label( $uid ) {
		$u = get_userdata( $uid );
		if ( ! $u ) {
			return '#' . (int) $uid;
		}
		$store = KP_Account::store( $uid );
		$name  = trim( $u->first_name . ' ' . $u->last_name );
		return ( '' !== $store['name'] ? $store['name'] . ' — ' : '' ) . ( '' !== $name ? $name : $u->display_name );
	}

	private static function render_wallets() {
		global $wpdb;
		$q    = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : ''; // phpcs:ignore
		$rows = $wpdb->get_results( 'SELECT user_id, SUM(amount) bal, COUNT(*) n, MAX(created_at) last FROM ' . self::table() . ' GROUP BY user_id HAVING ABS(bal) > 0.004 OR n > 0 ORDER BY bal DESC LIMIT 500' ); // phpcs:ignore
		if ( '' !== $q ) {
			$rows = array_filter( $rows, function ( $r ) use ( $q ) {
				return false !== mb_stripos( self::user_label( $r->user_id ) . ' ' . get_user_meta( $r->user_id, 'kp_mobile', true ), KP_Auth::normalize_digits( $q ) );
			} );
		}
		?>
		<form method="get" style="margin:12px 0"><input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>"><input type="search" name="q" value="<?php echo esc_attr( $q ); ?>" placeholder="نام، فروشگاه یا موبایل"> <button class="button">جست‌وجو</button></form>
		<table class="widefat striped">
			<thead><tr><th>مشتری</th><th>موبایل</th><th>موجودی</th><th>تراکنش</th><th>آخرین تراکنش</th><th></th></tr></thead>
			<tbody>
			<?php if ( ! $rows ) : ?><tr><td colspan="6">هنوز کیف پولی تراکنش ندارد.</td></tr><?php endif; ?>
			<?php foreach ( $rows as $r ) : ?>
				<tr>
					<td><a href="<?php echo esc_url( get_edit_user_link( $r->user_id ) ); ?>"><?php echo esc_html( self::user_label( $r->user_id ) ); ?></a></td>
					<td dir="ltr"><?php echo esc_html( get_user_meta( $r->user_id, 'kp_mobile', true ) ); ?></td>
					<td><b><?php echo wp_kses_post( wc_price( $r->bal ) ); ?></b></td>
					<td><?php echo esc_html( KP_Jalali::fa( $r->n ) ); ?></td>
					<td><?php echo esc_html( KP_Jalali::from_ymd( substr( $r->last, 0, 10 ) ) ); ?></td>
					<td><a class="button button-small" href="<?php echo esc_url( self::admin_url( array( 'tab' => 'tx', 'user' => $r->user_id ) ) ); ?>">گردش</a> <a class="button button-small" href="<?php echo esc_url( self::admin_url( array( 'tab' => 'adjust', 'user' => $r->user_id ) ) ); ?>">شارژ / کسر</a></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	private static function render_tx() {
		global $wpdb;
		$uid  = isset( $_GET['user'] ) ? (int) $_GET['user'] : 0; // phpcs:ignore
		$type = isset( $_GET['type'] ) && isset( self::types()[ $_GET['type'] ] ) ? sanitize_key( $_GET['type'] ) : ''; // phpcs:ignore
		$w    = array( '1=1' );
		if ( $uid ) {
			$w[] = $wpdb->prepare( 'user_id = %d', $uid );
		}
		if ( $type ) {
			$w[] = $wpdb->prepare( 'type = %s', $type );
		}
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' WHERE ' . implode( ' AND ', $w ) . ' ORDER BY id DESC LIMIT 500' ); // phpcs:ignore
		?>
		<form method="get" style="margin:12px 0">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>"><input type="hidden" name="tab" value="tx">
			<?php if ( $uid ) : ?><input type="hidden" name="user" value="<?php echo (int) $uid; ?>"><b><?php echo esc_html( self::user_label( $uid ) ); ?></b> — موجودی <?php echo wp_kses_post( wc_price( self::balance( $uid ) ) ); ?> <a href="<?php echo esc_url( self::admin_url( array( 'tab' => 'tx' ) ) ); ?>">(همه)</a> <?php endif; ?>
			<select name="type"><option value="">همهٔ انواع</option><?php foreach ( self::types() as $k => $t ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $type, $k ); ?>><?php echo esc_html( $t[0] ); ?></option><?php endforeach; ?></select>
			<button class="button">نمایش</button>
			<a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'kp_wallet_export', 'user' => $uid, 'type' => $type ), admin_url( 'admin-post.php' ) ), 'kp_wallet_export' ) ); ?>">خروجی CSV</a>
		</form>
		<table class="widefat striped">
			<thead><tr><th>تاریخ</th><th>مشتری</th><th>نوع</th><th>مبلغ</th><th>موجودی پس از آن</th><th>سپارش</th><th>توضیح</th><th>ثبت به دست</th></tr></thead>
			<tbody>
			<?php if ( ! $rows ) : ?><tr><td colspan="8">تراکنشی نیست.</td></tr><?php endif; ?>
			<?php foreach ( $rows as $r ) : $o = $r->order_id ? wc_get_order( $r->order_id ) : null; $by = $r->created_by ? get_userdata( $r->created_by ) : null; ?>
				<tr>
					<td><?php echo esc_html( KP_Jalali::from_ymd( substr( $r->created_at, 0, 10 ) ) . ' ' . KP_Jalali::fa( substr( $r->created_at, 11, 5 ) ) ); ?></td>
					<td><a href="<?php echo esc_url( self::admin_url( array( 'tab' => 'tx', 'user' => $r->user_id ) ) ); ?>"><?php echo esc_html( self::user_label( $r->user_id ) ); ?></a></td>
					<td><?php echo esc_html( self::type_label( $r->type ) ); ?></td>
					<td style="color:<?php echo (float) $r->amount > 0 ? '#00631d' : '#b32d2e'; ?>"><b><?php echo wp_kses_post( ( (float) $r->amount > 0 ? '+' : '−' ) . wc_price( abs( $r->amount ) ) ); ?></b></td>
					<td><?php echo wp_kses_post( wc_price( $r->balance ) ); ?></td>
					<td><?php echo $o ? '<a href="' . esc_url( $o->get_edit_order_url() ) . '">#' . esc_html( $o->get_order_number() ) . '</a>' : '—'; ?></td>
					<td><?php echo esc_html( $r->note ); ?></td>
					<td><?php echo $by ? esc_html( $by->display_name ) : 'خودکار'; ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	private static function render_adjust() {
		$uid = isset( $_GET['user'] ) ? (int) $_GET['user'] : 0; // phpcs:ignore
		?>
		<div class="kp-hub-panel" style="max-width:640px;margin-top:14px">
			<h2>شارژ یا کسر دستی</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="kp_wallet_adjust">
				<?php wp_nonce_field( 'kp_wallet_adjust' ); ?>
				<table class="form-table">
					<tr><th>مشتری</th><td><?php if ( $uid ) : ?><input type="hidden" name="user" value="<?php echo (int) $uid; ?>"><b><?php echo esc_html( self::user_label( $uid ) ); ?></b> — موجودی <?php echo wp_kses_post( wc_price( self::balance( $uid ) ) ); ?><?php else : ?><input type="text" name="who" class="regular-text" dir="ltr" placeholder="09123456789" required><p class="description">شمارهٔ موبایل یا نام کاربری.</p><?php endif; ?></td></tr>
					<tr><th>نوع</th><td><label><input type="radio" name="dir" value="in" checked> واریز به کیف پول</label> &nbsp; <label><input type="radio" name="dir" value="out"> کسر از کیف پول</label></td></tr>
					<tr><th>مبلغ</th><td><input type="text" name="amount" dir="ltr" class="regular-text" required> <?php echo esc_html( get_woocommerce_currency_symbol() ); ?></td></tr>
					<tr><th>علت</th><td><input type="text" name="note" class="large-text" required placeholder="مثلاً جبران تأخیر ارسال، بازگشت وجه کالای ناموجود"><p class="description">برای مشتری در گردش حساب نمایش داده می‌شود.</p></td></tr>
				</table>
				<?php submit_button( 'ثبت تراکنش' ); ?>
			</form>
		</div>
		<?php
	}

	private static function back( $msg, $args = array(), $err = false ) {
		$args['kp_msg'] = rawurlencode( $msg );
		if ( $err ) {
			$args['kp_err'] = 1;
		}
		wp_safe_redirect( self::admin_url( $args ) );
		exit;
	}

	public static function handle_adjust() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! KP_Spm_Audit::can_pay() ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'kp_wallet_adjust' );
		$in  = wp_unslash( $_POST ); // phpcs:ignore
		$uid = isset( $in['user'] ) ? (int) $in['user'] : 0;
		if ( ! $uid && ! empty( $in['who'] ) ) {
			$m = KP_Auth::normalize_mobile( $in['who'] );
			$u = $m ? KP_Auth::find_user_by_mobile( $m ) : get_user_by( 'login', sanitize_user( $in['who'] ) );
			$uid = $u ? (int) $u->ID : 0;
		}
		$amount = self::parse_amount( isset( $in['amount'] ) ? $in['amount'] : '' );
		$note   = sanitize_text_field( isset( $in['note'] ) ? $in['note'] : '' );
		if ( ! $uid || ! get_userdata( $uid ) ) {
			self::back( 'کاربر یافت نشد.', array( 'tab' => 'adjust' ), true );
		}
		if ( $amount <= 0 || '' === $note ) {
			self::back( 'مبلغ و علت را بنویسید.', array( 'tab' => 'adjust', 'user' => $uid ), true );
		}
		$out = isset( $in['dir'] ) && 'out' === $in['dir'];
		$r   = self::post( $uid, $out ? -$amount : $amount, $out ? 'adjust_out' : 'adjust_in', 'adjust:' . $uid . ':' . wp_generate_uuid4(), $note );
		if ( is_wp_error( $r ) ) {
			self::back( $r->get_error_message(), array( 'tab' => 'adjust', 'user' => $uid ), true );
		}
		KP_Spm_Audit::log( 'wallet_adjust', 'user', $uid, null, array( 'amount' => $out ? -$amount : $amount, 'tx' => $r ), $note );
		self::back( 'ثبت شد. موجودی تازه: ' . wp_strip_all_tags( html_entity_decode( wc_price( self::balance( $uid ) ) ) ), array( 'tab' => 'tx', 'user' => $uid ) );
	}

	public static function handle_refund() {
		$oid = isset( $_POST['order'] ) ? (int) $_POST['order'] : 0; // phpcs:ignore
		if ( ! current_user_can( 'manage_woocommerce' ) || ! KP_Spm_Audit::can_pay() ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'kp_wallet_refund_' . $oid );
		$order  = wc_get_order( $oid );
		$amount = self::parse_amount( isset( $_POST['amount'] ) ? wp_unslash( $_POST['amount'] ) : '' ); // phpcs:ignore
		$back   = $order ? $order->get_edit_order_url() : admin_url();
		if ( $order && $order->get_customer_id() && $amount > 0 ) {
			$r = self::post( $order->get_customer_id(), $amount, 'refund', 'refund:' . $oid . ':' . wp_generate_uuid4(), 'بازگشت وجه سپارش ' . $order->get_order_number(), $oid );
			if ( ! is_wp_error( $r ) ) {
				$order->add_order_note( wp_strip_all_tags( self::money( $amount ) ) . ' به کیف پول مشتری بازگردانده شد (دستی).' );
				KP_Spm_Audit::log( 'wallet_refund', 'order', $oid, null, array( 'customer' => $order->get_customer_id(), 'amount' => $amount, 'tx' => $r ) );
			}
		}
		wp_safe_redirect( $back );
		exit;
	}

	public static function handle_export() {
		global $wpdb;
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'kp_wallet_export' );
		$w = array( '1=1' );
		if ( ! empty( $_GET['user'] ) ) { // phpcs:ignore
			$w[] = $wpdb->prepare( 'user_id = %d', (int) $_GET['user'] ); // phpcs:ignore
		}
		if ( ! empty( $_GET['type'] ) && isset( self::types()[ $_GET['type'] ] ) ) { // phpcs:ignore
			$w[] = $wpdb->prepare( 'type = %s', sanitize_key( $_GET['type'] ) ); // phpcs:ignore
		}
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' WHERE ' . implode( ' AND ', $w ) . ' ORDER BY id DESC LIMIT 50000' ); // phpcs:ignore
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="kp-wallet-' . current_time( 'Ymd' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, array( 'شناسه', 'تاریخ (شمسی)', 'ساعت', 'مشتری', 'موبایل', 'نوع', 'مبلغ', 'موجودی پس از آن', 'سپارش', 'توضیح', 'مرجع' ) );
		foreach ( $rows as $r ) {
			fputcsv( $out, array( $r->id, KP_Jalali::short( substr( $r->created_at, 0, 10 ) ), substr( $r->created_at, 11, 5 ), self::user_label( $r->user_id ), "\t" . get_user_meta( $r->user_id, 'kp_mobile', true ), self::type_label( $r->type ), $r->amount, $r->balance, $r->order_id ? $r->order_id : '', $r->note, $r->ref ) );
		}
		fclose( $out ); // phpcs:ignore
		exit;
	}

	public static function order_box( $order ) {
		if ( ! $order->get_customer_id() ) {
			return;
		}
		$used = (float) $order->get_meta( self::USED );
		echo '<div class="form-field form-field-wide kp-order-wallet"><h3>کیف پول</h3>';
		if ( self::is_topup( $order ) ) {
			echo '<p>سپارش شارژ کیف پول: <b>' . esc_html( self::money( $order->get_meta( self::TOPUP ) ) ) . '</b> — ' . ( self::by_ref( 'topup:' . $order->get_id() ) ? 'به کیف پول واریز شد' : 'هنوز واریز نشده (پس از پرداخت)' ) . '</p>';
		} elseif ( $used > 0 ) {
			echo '<p>پرداخت از کیف پول: <b>' . esc_html( self::money( $used ) ) . '</b>' . ( self::by_ref( 'reversal:' . $order->get_id() ) ? ' — به کیف پول بازگشت' : '' ) . '</p>';
		}
		echo '<p class="description">موجودی مشتری: ' . wp_kses_post( wc_price( self::balance( $order->get_customer_id() ) ) ) . '</p>';
		if ( ! KP_Spm_Audit::can_pay() ) {
			echo '</div>';
			return;
		}
		echo '<details><summary>بازگشت وجه به کیف پول</summary><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:6px">';
		echo '<input type="hidden" name="action" value="kp_wallet_refund"><input type="hidden" name="order" value="' . (int) $order->get_id() . '">';
		wp_nonce_field( 'kp_wallet_refund_' . $order->get_id() );
		echo '<input type="text" name="amount" dir="ltr" style="width:140px" placeholder="مبلغ"> <button class="button" onclick="return confirm(\'مبلغ به کیف پول مشتری واریز شود؟\');">واریز</button><p class="description">برای کالای ناموجود یا جبران؛ بازپرداخت ووکامرس جداگانه است.</p></form></details></div>';
	}

	public static function user_row( $user ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		echo '<h2>کیف پول (کوشا پلاس)</h2><table class="form-table"><tr><th>موجودی</th><td><b>' . wp_kses_post( wc_price( self::balance( $user->ID ) ) ) . '</b> — <a href="' . esc_url( self::admin_url( array( 'tab' => 'tx', 'user' => $user->ID ) ) ) . '">گردش حساب</a> · <a href="' . esc_url( self::admin_url( array( 'tab' => 'adjust', 'user' => $user->ID ) ) ) . '">شارژ / کسر</a></td></tr></table>';
	}
}
