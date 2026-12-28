<?php
defined( 'ABSPATH' ) || exit;

/**
 * اپ کوشا پلاس — the site as an installable app (PWA) with an alert center.
 *
 *  - Manifest (/?kp_app=manifest) and service worker (/?kp_app=sw, scope "/"): installable on
 *    Android / desktop Chrome and «Add to Home Screen» on iPhone; an offline page; pages are never
 *    cached (prices, cart and checkout always come fresh).
 *  - Install prompt: a bottom sheet (phone) / corner card (desktop) after a few page views, with
 *    the one-tap install button, or step-by-step «Add to Home Screen» on iPhone. «بعداً» snoozes it.
 *  - Alert center («هشدارها»): a bell with an unread count. Alerts are built per user on request
 *    (nothing stored but the ids already seen): cheques due / not delivered / bounced, credit
 *    application steps, colleague request, marketer follow-ups due, and the admin's announcements.
 *    New alerts also become phone notifications (while the app is open, and on Android in the
 *    background through periodic sync) and the app icon badge. Filter «kp_app_alerts» adds more.
 */
class KP_App {

	const OPT  = 'kp_app';
	const SEEN = 'kp_app_seen';
	const PAGE = 'kp-app';

	/* ---------- settings ---------- */

	public static function defaults() {
		return array(
			'enabled'      => 1,
			'name'         => 'کوشا پلاس',
			'short'        => 'کوشا پلاس',
			'color'        => '',
			'icon'         => 0,         // attachment id; 0 = the site icon
			'icon_bg'      => '#ffffff', // behind a transparent icon
			'prompt'       => 1,
			'prompt_aud'   => 'all', // all | users | colleagues
			'prompt_after' => 2,     // page views before the prompt
			'snooze'       => 14,    // days after «بعداً»
			'bell'         => 1,
			'cheque_days'  => 7,
			'notices'      => array(),
		);
	}

	public static function cfg() {
		$c = get_option( self::OPT, array() );
		return wp_parse_args( is_array( $c ) ? $c : array(), self::defaults() );
	}

	public static function color() {
		$c = self::cfg()['color'];
		if ( ! preg_match( '/^#[0-9a-f]{6}$/i', (string) $c ) ) {
			$c = class_exists( 'KP_Settings' ) ? (string) KP_Settings::get( 'portal_color' ) : '';
		}
		return preg_match( '/^#[0-9a-f]{6}$/i', $c ) ? strtolower( $c ) : '#2e7d32';
	}

	/* ---------- pure helpers (unit-tested) ---------- */

	/** Admin settings from a POST array, every value checked. */
	public static function sanitize( array $in, array $old ) {
		$d   = self::defaults();
		$txt = function ( $k, $max ) use ( $in, $d ) {
			$v = isset( $in[ $k ] ) ? trim( wp_strip_all_tags( (string) $in[ $k ] ) ) : '';
			return '' === $v ? $d[ $k ] : mb_substr( $v, 0, $max );
		};
		$int = function ( $k, $min, $max ) use ( $in, $d ) {
			return isset( $in[ $k ] ) && is_numeric( $in[ $k ] ) ? max( $min, min( $max, (int) $in[ $k ] ) ) : $d[ $k ];
		};
		return array(
			'enabled'      => empty( $in['enabled'] ) ? 0 : 1,
			'name'         => $txt( 'name', 45 ),
			'short'        => $txt( 'short', 12 ),
			'color'        => isset( $in['color'] ) && preg_match( '/^#[0-9a-f]{6}$/i', (string) $in['color'] ) ? strtolower( $in['color'] ) : '',
			'icon'         => isset( $in['icon'] ) && is_numeric( $in['icon'] ) ? max( 0, (int) $in['icon'] ) : 0,
			'icon_bg'      => isset( $in['icon_bg'] ) && preg_match( '/^#[0-9a-f]{6}$/i', (string) $in['icon_bg'] ) ? strtolower( $in['icon_bg'] ) : $d['icon_bg'],
			'prompt'       => empty( $in['prompt'] ) ? 0 : 1,
			'prompt_aud'   => isset( $in['prompt_aud'] ) && in_array( $in['prompt_aud'], array( 'all', 'users', 'colleagues' ), true ) ? $in['prompt_aud'] : 'all',
			'prompt_after' => $int( 'prompt_after', 1, 20 ),
			'snooze'       => $int( 'snooze', 1, 365 ),
			'bell'         => empty( $in['bell'] ) ? 0 : 1,
			'cheque_days'  => $int( 'cheque_days', 1, 60 ),
			'notices'      => isset( $old['notices'] ) && is_array( $old['notices'] ) ? $old['notices'] : array(),
		);
	}

	/**
	 * Cheque alerts from rows (id, order_id, amount, due_date, status) and «today»:
	 * bounced → danger; not yet delivered → warn; due within $days or past due and not cleared → warn.
	 * Returns array( id => array( level, title, text ) ) without links (added by the caller).
	 */
	public static function cheque_alerts( array $rows, $today, $days ) {
		$out = array();
		foreach ( $rows as $c ) {
			$c   = (object) $c;
			$id  = 'chq' . (int) $c->id;
			$ord = (int) $c->order_id ? ' سفارش ' . KP_Jalali::fa( (int) $c->order_id ) : '';
			$amt = KP_Jalali::fa( number_format( (float) $c->amount ) );
			if ( 'bounced' === $c->status ) {
				$out[ $id . 'b' ] = array( 'danger', 'چک برگشتی', 'چک ' . $amt . ' تومانی' . $ord . ' برگشت خورده است. برای تسویه با ما تماس بگیرید.' );
				continue;
			}
			if ( ! in_array( $c->status, array( 'pending', 'received', 'confirmed', 'deposited' ), true ) || ! $c->due_date ) {
				continue;
			}
			if ( 'pending' === $c->status ) {
				$out[ $id . 'p' ] = array( 'warn', 'چک تحویل نشده', 'چک ' . $amt . ' تومانی' . $ord . ' هنوز به دست ما نرسیده است.' );
			}
			$left = (int) floor( ( strtotime( $c->due_date . ' 00:00:00 UTC' ) - strtotime( $today . ' 00:00:00 UTC' ) ) / 86400 );
			if ( $left < 0 ) {
				$out[ $id . 'o' ] = array( 'danger', 'سررسید چک گذشته', 'سررسید چک ' . $amt . ' تومانی' . $ord . ' ' . KP_Jalali::fa( -$left ) . ' روز پیش بوده است.' );
			} elseif ( $left <= (int) $days && 'pending' !== $c->status ) {
				$out[ $id . 'd' . $c->due_date ] = array( 'warn', 0 === $left ? 'سررسید چک امروز است' : 'سررسید نزدیک چک', 'چک ' . $amt . ' تومانی' . $ord . ( 0 === $left ? ' امروز' : ' ' . KP_Jalali::fa( $left ) . ' روز دیگر' ) . ' سررسید می‌شود. موجودی حساب را تأمین کنید.' );
			}
		}
		return $out;
	}

	/** Is an announcement live today for this kind of user? $who: array of 'user' | 'colleague' | 'marketer' | 'supervisor'. */
	public static function notice_live( array $n, $today, array $who ) {
		if ( empty( $n['title'] ) || ( ! empty( $n['start'] ) && $today < $n['start'] ) || ( ! empty( $n['end'] ) && $today > $n['end'] ) ) {
			return false;
		}
		$aud = isset( $n['aud'] ) ? $n['aud'] : 'all';
		return 'all' === $aud || in_array( $aud, $who, true );
	}

	/** Unread = alert ids not in $seen. */
	public static function unread( array $alerts, array $seen ) {
		return count( array_diff( array_keys( $alerts ), $seen ) );
	}

	/* ---------- alerts ---------- */

	/** All alerts of a user: id => array( level, icon, title, text, url ), most urgent first. */
	public static function alerts( $uid ) {
		$uid = (int) $uid;
		if ( ! $uid ) {
			return array();
		}
		$cfg   = self::cfg();
		$today = current_time( 'Y-m-d' );
		$out   = array();
		$acc   = function ( $ep ) {
			return function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( $ep ) : home_url( '/' );
		};

		// Cheques.
		if ( class_exists( 'KP_Cheques' ) ) {
			$rows = array();
			foreach ( (array) KP_Cheques::for_user( $uid ) as $c ) {
				$rows[] = $c;
			}
			foreach ( self::cheque_alerts( $rows, $today, $cfg['cheque_days'] ) as $id => $a ) {
				$out[ $id ] = array( $a[0], '🧾', $a[1], $a[2], $acc( KP_Account::EP_CHEQUES ) );
			}
		}

		// Credit application.
		if ( class_exists( 'KP_Credit' ) ) {
			$a = KP_Credit::open_for( $uid );
			if ( $a && 'pending' === $a->status ) {
				$out[ 'crd' . (int) $a->id . 'p' ] = array( 'warn', '💳', 'چک ضمانت را تحویل دهید', 'درخواست خرید اعتباری شما ثبت شده است؛ با تحویل چک ضمانت، بررسی آغاز می‌شود.', KP_Credit::url() );
			} elseif ( $a && 'received' === $a->status ) {
				$out[ 'crd' . (int) $a->id . 'r' ] = array( 'info', '💳', 'درخواست اعتبار در حال بررسی', 'چک ضمانت شما دریافت شد و درخواست در حال بررسی است.', KP_Credit::url() );
			}
		}

		// Colleague request.
		if ( class_exists( 'KP_Colleague_Request' ) && 'pending' === KP_Colleague_Request::status( $uid ) ) {
			$out['colreq'] = array( 'info', '🤝', 'درخواست همکاری در حال بررسی', 'به‌محض تأیید، قیمت‌های همکار برای شما نمایش داده می‌شود.', $acc( 'dashboard' ) );
		}

		// Marketer follow-ups due.
		if ( class_exists( 'KP_Marketer' ) && KP_Marketer::is_marketer( $uid ) && class_exists( 'KP_Spm' ) && KP_Spm::on( 'crm' ) ) {
			$due = (array) KP_Spm_Crm::due( $uid, 50 );
			if ( $due ) {
				$out[ 'crm' . $today ] = array( 'warn', '📞', KP_Jalali::fa( count( $due ) ) . ' پیگیری امروز', 'پیگیری ' . KP_Jalali::fa( count( $due ) ) . ' مشتری امروز یا پیش‌تر بوده است.', $acc( KP_Marketer::EP ) . '#kp-crm' );
			}
		}

		// Team invoices waiting for the supervisor.
		if ( class_exists( 'KP_Supervisor' ) && KP_Supervisor::is_supervisor( $uid ) ) {
			$w = KP_Supervisor::waiting_count( $uid );
			if ( $w ) {
				$out[ 'sup' . $today ] = array( 'warn', '🧾', KP_Jalali::fa( $w ) . ' فاکتور در انتظار بررسی', 'بازاریابان تیم شما ' . KP_Jalali::fa( $w ) . ' فاکتور فرستاده‌اند که باید بررسی و ثبت شود.', $acc( KP_Supervisor::EP ) . '#kp-sup-inv' );
			}
		}

		// Announcements.
		$who = array( 'user' );
		$u   = get_userdata( $uid );
		if ( $u && in_array( KP_ROLE, (array) $u->roles, true ) ) {
			$who[] = 'colleague';
		}
		if ( class_exists( 'KP_Marketer' ) && KP_Marketer::is_marketer( $uid ) ) {
			$who[] = 'marketer';
		}
		if ( class_exists( 'KP_Supervisor' ) && KP_Supervisor::is_supervisor( $uid ) ) {
			$who[] = 'supervisor';
		}
		foreach ( (array) $cfg['notices'] as $nid => $n ) {
			if ( self::notice_live( (array) $n, $today, $who ) ) {
				$out[ 'n' . $nid ] = array( isset( $n['level'] ) ? $n['level'] : 'info', '📣', $n['title'], isset( $n['text'] ) ? $n['text'] : '', isset( $n['url'] ) ? $n['url'] : '' );
			}
		}

		$out  = (array) apply_filters( 'kp_app_alerts', $out, $uid );
		$rank = array( 'danger' => 0, 'warn' => 1, 'info' => 2 );
		uasort( $out, function ( $a, $b ) use ( $rank ) {
			return ( isset( $rank[ $a[0] ] ) ? $rank[ $a[0] ] : 3 ) <=> ( isset( $rank[ $b[0] ] ) ? $rank[ $b[0] ] : 3 );
		} );
		return $out;
	}

	private static function seen( $uid ) {
		$s = get_user_meta( $uid, self::SEEN, true );
		return is_array( $s ) ? array_map( 'strval', $s ) : array();
	}

	/** JSON-ready alerts of the current user. */
	private static function payload() {
		$uid    = get_current_user_id();
		$alerts = self::alerts( $uid );
		$seen   = self::seen( $uid );
		$list   = array();
		foreach ( $alerts as $id => $a ) {
			$list[] = array( 'id' => (string) $id, 'level' => $a[0], 'icon' => $a[1], 'title' => $a[2], 'text' => $a[3], 'url' => $a[4], 'new' => ! in_array( (string) $id, $seen, true ) );
		}
		return array( 'alerts' => $list, 'unread' => self::unread( $alerts, $seen ) );
	}

	/* ---------- hooks ---------- */

	public static function init() {
		add_action( 'init', array( __CLASS__, 'serve' ), 1 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 40 );
		add_action( 'admin_post_kp_app_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_kp_app_notice', array( __CLASS__, 'handle_notice' ) );
		add_action( 'admin_post_kp_app_notice_del', array( __CLASS__, 'handle_notice_delete' ) );
		if ( ! self::cfg()['enabled'] ) {
			return;
		}
		add_action( 'wp_head', array( __CLASS__, 'head' ), 2 );
		add_filter( 'site_icon_meta_tags', array( 'KP_App_Icons', 'drop_core_apple' ), 99 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_footer', array( __CLASS__, 'footer' ), 30 );
		add_action( 'wp_ajax_kp_app_alerts', array( __CLASS__, 'ajax_alerts' ) );
		add_action( 'wp_ajax_kp_app_seen', array( __CLASS__, 'ajax_seen' ) );
		add_action( 'woocommerce_account_dashboard', array( __CLASS__, 'dashboard_card' ), 4 );
	}

	/** /?kp_app=manifest | sw | offline */
	public static function serve() {
		$what = isset( $_GET['kp_app'] ) ? sanitize_key( wp_unslash( $_GET['kp_app'] ) ) : ''; // phpcs:ignore
		if ( '' === $what || ! self::cfg()['enabled'] ) {
			return;
		}
		nocache_headers();
		if ( 'manifest' === $what ) {
			header( 'Content-Type: application/manifest+json; charset=utf-8' );
			echo wp_json_encode( self::manifest(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			exit;
		}
		if ( 'sw' === $what ) {
			header( 'Content-Type: application/javascript; charset=utf-8' );
			header( 'Service-Worker-Allowed: /' );
			echo self::sw(); // phpcs:ignore
			exit;
		}
		if ( 'offline' === $what ) {
			header( 'Content-Type: text/html; charset=utf-8' );
			echo self::offline_html(); // phpcs:ignore
			exit;
		}
	}

	public static function manifest() {
		$cfg   = self::cfg();
		$start = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : home_url( '/' );
		return array(
			'id'               => '/?kp_app_id=1',
			'name'             => $cfg['name'],
			'short_name'       => $cfg['short'],
			'description'      => wp_specialchars_decode( get_bloginfo( 'description' ), ENT_QUOTES ),
			'lang'             => 'fa',
			'dir'              => 'rtl',
			'start_url'        => add_query_arg( 'source', 'app', $start ),
			'scope'            => home_url( '/' ),
			'display'          => 'standalone',
			'orientation'      => 'portrait',
			'theme_color'      => self::color(),
			'background_color' => '#ffffff',
			'icons'            => KP_App_Icons::manifest_icons(),
			'shortcuts'        => array(
				array( 'name' => 'فروشگاه', 'url' => function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' ) ),
				array( 'name' => 'سبد خرید', 'url' => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/' ) ),
				array( 'name' => 'حساب من', 'url' => $start ),
			),
		);
	}

	/** Service worker: offline page only; pages and the cart are never cached. */
	public static function sw() {
		$ver     = KP_VERSION;
		$offline = home_url( '/?kp_app=offline' );
		$alerts  = admin_url( 'admin-ajax.php?action=kp_app_alerts' );
		$icon    = KP_App_Icons::urls()['apple-180'];
		$badge   = KP_App_Icons::badge();
		return "/* Koushaplus app service worker {$ver} */
const CACHE = 'kp-app-{$ver}', OFFLINE = " . wp_json_encode( $offline ) . ', ALERTS = ' . wp_json_encode( $alerts ) . ', ICON = ' . wp_json_encode( $icon ) . ', BADGE = ' . wp_json_encode( $badge ) . ";
self.addEventListener('install', e => { e.waitUntil(caches.open(CACHE).then(c => c.add(OFFLINE)).then(() => self.skipWaiting())); });
self.addEventListener('activate', e => { e.waitUntil(caches.keys().then(k => Promise.all(k.filter(x => x.indexOf('kp-app-') === 0 && x !== CACHE).map(x => caches.delete(x)))).then(() => self.clients.claim())); });
self.addEventListener('fetch', e => {
	if (e.request.mode !== 'navigate' || e.request.method !== 'GET') return;
	e.respondWith(fetch(e.request).catch(() => caches.match(OFFLINE)));
});
async function notifyNew() {
	const r = await fetch(ALERTS, { credentials: 'include', cache: 'no-store' });
	if (!r.ok) return;
	const j = await r.json();
	if (!j || !j.success) return;
	const d = j.data, c = await caches.open(CACHE), k = 'notified';
	const old = await c.match(k).then(x => x ? x.json() : []).catch(() => []);
	const fresh = d.alerts.filter(a => a.new && old.indexOf(a.id) < 0);
	for (const a of fresh.slice(0, 3)) {
		await self.registration.showNotification(a.title, { body: a.text, icon: ICON, badge: BADGE, tag: a.id, dir: 'rtl', lang: 'fa', data: { url: a.url } });
	}
	await c.put(k, new Response(JSON.stringify(old.concat(fresh.map(a => a.id)).slice(-200))));
	if (self.navigator.setAppBadge) { d.unread ? self.navigator.setAppBadge(d.unread) : self.navigator.clearAppBadge(); }
}
self.addEventListener('periodicsync', e => { if (e.tag === 'kp-alerts') e.waitUntil(notifyNew()); });
self.addEventListener('message', e => { if (e.data === 'kp-alerts') e.waitUntil(notifyNew()); });
self.addEventListener('push', e => {
	let d = {}; try { d = e.data ? e.data.json() : {}; } catch (x) {}
	e.waitUntil(d.title ? self.registration.showNotification(d.title, { body: d.text || '', icon: ICON, badge: BADGE, dir: 'rtl', lang: 'fa', data: { url: d.url || '/' } }) : notifyNew());
});
self.addEventListener('notificationclick', e => {
	e.notification.close();
	const url = (e.notification.data && e.notification.data.url) || '/';
	e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(l => {
		for (const w of l) { if ('focus' in w) { w.navigate(url); return w.focus(); } }
		return self.clients.openWindow(url);
	}));
});
";
	}

	private static function offline_html() {
		$c = esc_attr( self::color() );
		return '<!DOCTYPE html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html( self::cfg()['name'] ) . '</title><style>body{margin:0;min-height:100vh;display:grid;place-items:center;font-family:Vazirmatn,Tahoma,sans-serif;background:#f7f8f7;color:#1f2937;text-align:center}main{padding:24px;max-width:320px}.i{font-size:48px}h1{font-size:19px;margin:12px 0 6px}p{color:#6b7280;font-size:14px;line-height:1.8;margin:0 0 18px}button{border:0;border-radius:12px;padding:12px 26px;font:inherit;font-weight:700;color:#fff;background:' . $c . '}</style></head><body><main><div class="i">📶</div><h1>اتصال اینترنت برقرار نیست</h1><p>پس از وصل شدن اینترنت دوباره امتحان کنید. سبد خرید شما سر جایش می‌ماند.</p><button onclick="location.reload()">تلاش دوباره</button></main></body></html>';
	}

	public static function head() {
		$cfg = self::cfg();
		echo '<link rel="manifest" href="' . esc_url( home_url( '/?kp_app=manifest' ) ) . '">' . "\n";
		echo '<meta name="theme-color" content="' . esc_attr( self::color() ) . '">' . "\n";
		echo '<meta name="mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-status-bar-style" content="default">' . "\n";
		echo '<meta name="apple-mobile-web-app-title" content="' . esc_attr( $cfg['short'] ) . '">' . "\n";
		echo '<link rel="apple-touch-icon" sizes="180x180" href="' . esc_url( KP_App_Icons::urls()['apple-180'] ) . '">' . "\n";
	}

	/** Who sees the install prompt. */
	private static function prompt_for_me() {
		$cfg = self::cfg();
		if ( ! $cfg['prompt'] || ( function_exists( 'is_checkout' ) && ( is_checkout() || is_cart() ) ) ) {
			return false;
		}
		if ( 'users' === $cfg['prompt_aud'] ) {
			return is_user_logged_in();
		}
		if ( 'colleagues' === $cfg['prompt_aud'] ) {
			return ( class_exists( 'KP_Pricing' ) && KP_Pricing::is_colleague() ) || ( class_exists( 'KP_Marketer' ) && KP_Marketer::is_marketer() ) || ( class_exists( 'KP_Supervisor' ) && KP_Supervisor::is_supervisor() );
		}
		return true;
	}

	public static function assets() {
		wp_enqueue_style( 'kp-app', KP_URL . 'assets/kp-app.css', array(), KP_VERSION );
		wp_enqueue_script( 'kp-app', KP_URL . 'assets/kp-app.js', array(), KP_VERSION, true );
		$cfg = self::cfg();
		wp_localize_script( 'kp-app', 'kpApp', array(
			'sw'      => home_url( '/?kp_app=sw' ),
			'scope'   => home_url( '/' ),
			'ajax'    => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'kp_app' ),
			'name'    => $cfg['name'],
			'color'   => self::color(),
			'prompt'  => self::prompt_for_me() ? 1 : 0,
			'after'   => (int) $cfg['prompt_after'],
			'snooze'  => (int) $cfg['snooze'],
			'bell'    => ( $cfg['bell'] && is_user_logged_in() ) ? 1 : 0,
			'colleague' => class_exists( 'KP_Pricing' ) && KP_Pricing::is_colleague() ? 1 : 0,
			'marketer'  => class_exists( 'KP_Marketer' ) && KP_Marketer::is_marketer() ? 1 : 0,
		) );
	}

	/** Install sheet and alert panel markup (filled by kp-app.js). */
	public static function footer() {
		$cfg = self::cfg();
		?>
		<div class="kp-app" dir="rtl" hidden>
			<section class="kp-app-install" role="dialog" aria-modal="false" aria-labelledby="kp-app-install-t" hidden>
				<button type="button" class="kp-app-x" data-kp-app="later" aria-label="بستن">×</button>
				<div class="kp-app-install__head">
					<img class="kp-app-install__icon" src="<?php echo esc_url( KP_App_Icons::urls()['apple-180'] ); ?>" alt="" width="56" height="56">
					<div><h2 id="kp-app-install-t">اپ <?php echo esc_html( $cfg['name'] ); ?> را نصب کنید</h2><p>بدون فروشگاه اپ، رایگان و کم‌حجم</p></div>
				</div>
				<ul class="kp-app-install__perks">
					<li><span>⚡</span>باز شدن با یک لمس از صفحهٔ گوشی، بدون جست‌وجو</li>
					<li data-kp-for="colleague"><span>🏷️</span>قیمت همکار و هدیه‌های کالایی، همیشه دم دست</li>
					<li><span>🔔</span>هشدار سررسید چک، وضعیت اعتبار و پیام‌های فروشگاه</li>
					<li data-kp-for="marketer"><span>📞</span>یادآوری پیگیری مشتریان در پنل بازاریاب</li>
				</ul>
				<ol class="kp-app-install__ios" hidden>
					<li>در پایین Safari دکمهٔ <b>اشتراک‌گذاری</b> <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="currentColor" d="M12 2 7.5 6.5l1.4 1.4L11 5.8V15h2V5.8l2.1 2.1 1.4-1.4L12 2zM5 10v10a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V10h-2v10H7V10H5z"/></svg> را بزنید.</li>
					<li>گزینهٔ <b>Add to Home Screen</b> (افزودن به صفحهٔ اصلی) را انتخاب کنید.</li>
					<li>بالای صفحه <b>Add</b> را بزنید.</li>
				</ol>
				<div class="kp-app-install__btns">
					<button type="button" class="kp-app-btn" data-kp-app="install">نصب اپ</button>
					<button type="button" class="kp-app-btn kp-app-btn--ghost" data-kp-app="later">بعداً</button>
				</div>
			</section>

			<button type="button" class="kp-app-bell" data-kp-app="bell" aria-label="هشدارها" aria-expanded="false" hidden>
				<svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path fill="currentColor" d="M12 22a2.5 2.5 0 0 0 2.45-2h-4.9A2.5 2.5 0 0 0 12 22zm7-6V11a7 7 0 0 0-5.5-6.84V3a1.5 1.5 0 0 0-3 0v1.16A7 7 0 0 0 5 11v5l-2 2v1h18v-1l-2-2z"/></svg>
				<span class="kp-app-bell__n" hidden></span>
			</button>
			<section class="kp-app-panel" role="dialog" aria-labelledby="kp-app-panel-t" hidden>
				<header><h2 id="kp-app-panel-t">هشدارها</h2><button type="button" class="kp-app-x" data-kp-app="close" aria-label="بستن">×</button></header>
				<div class="kp-app-notify" hidden>
					<span>🔔 هشدارها را روی صفحهٔ گوشی هم ببینید.</span>
					<button type="button" class="kp-app-btn kp-app-btn--sm" data-kp-app="notify">روشن کردن اعلان</button>
				</div>
				<ul class="kp-app-list" aria-live="polite"></ul>
				<p class="kp-app-empty" hidden>✅ هشداری ندارید.</p>
			</section>
			<div class="kp-app-toast" role="status" hidden></div>
		</div>
		<?php
	}

	/** «App» card on the account dashboard: install / installed, and notifications. */
	public static function dashboard_card() {
		echo '<section class="kp-card kp-acc kp-app-card" hidden><div><h3>📱 اپ ' . esc_html( self::cfg()['name'] ) . '</h3><p class="kp-muted" data-kp-app-state>با نصب اپ، فروشگاه با یک لمس باز می‌شود و هشدارها روی گوشی می‌آیند.</p></div><button type="button" class="kp-btn-primary" data-kp-app="open-install">نصب اپ</button></section>';
	}

	public static function ajax_alerts() {
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( null, 401 );
		}
		nocache_headers();
		wp_send_json_success( self::payload() );
	}

	public static function ajax_seen() {
		check_ajax_referer( 'kp_app', 'nonce' );
		$uid = get_current_user_id();
		if ( ! $uid ) {
			wp_send_json_error( null, 401 );
		}
		// Keep only ids that still exist: the list never grows without bound.
		update_user_meta( $uid, self::SEEN, array_map( 'strval', array_keys( self::alerts( $uid ) ) ) );
		wp_send_json_success( self::payload() );
	}

	/* ---------- admin ---------- */

	public static function menu() {
		add_submenu_page( KP_Admin::PARENT, 'اپ و هشدارها', 'اپ و هشدارها', 'manage_woocommerce', self::PAGE, array( __CLASS__, 'render' ) );
	}

	private static function back( $arg = 'kp_done' ) {
		wp_safe_redirect( add_query_arg( $arg, 1, admin_url( 'admin.php?page=' . self::PAGE ) ) );
		exit;
	}

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$cfg  = self::cfg();
		$edit = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : ''; // phpcs:ignore
		$n    = wp_parse_args( '' !== $edit && isset( $cfg['notices'][ $edit ] ) ? $cfg['notices'][ $edit ] : array(), array( 'title' => '', 'text' => '', 'url' => '', 'level' => 'info', 'aud' => 'all', 'start' => '', 'end' => '' ) );
		$aud  = array( 'all' => 'همه', 'user' => 'همهٔ کاربران واردشده', 'colleague' => 'همکاران', 'marketer' => 'بازاریابان', 'supervisor' => 'سرپرستان فروش' );
		$lvl  = array( 'info' => 'اطلاع', 'warn' => 'یادآوری (نارنجی)', 'danger' => 'فوری (قرمز)' );
		?>
		<div class="wrap" dir="rtl">
			<h1>اپ و هشدارها</h1>
			<?php if ( isset( $_GET['kp_done'] ) ) : // phpcs:ignore ?><div class="notice notice-success is-dismissible"><p>ذخیره شد.</p></div><?php endif; ?>
			<p style="max-width:860px">سایت به‌صورت اپ نصب می‌شود (اندروید و رایانه با دکمهٔ «نصب اپ»، آیفون با «Add to Home Screen» در Safari). هشدارهای هر کاربر — چک‌ها، خرید اعتباری، درخواست همکاری، پیگیری‌های بازاریاب و پیام‌های شما — در زنگولهٔ «هشدارها» می‌آیند و اگر کاربر اعلان را روشن کند، روی صفحهٔ گوشی هم نشان داده می‌شوند.</p>

			<h2>پیام‌های شما</h2>
			<table class="widefat striped" style="max-width:960px">
				<thead><tr><th>پیام</th><th>برای</th><th>نوع</th><th>بازه</th><th></th></tr></thead>
				<tbody>
				<?php if ( ! $cfg['notices'] ) : ?><tr><td colspan="5">هنوز پیامی نفرستاده‌اید.</td></tr><?php endif; ?>
				<?php foreach ( $cfg['notices'] as $id => $x ) : $x = wp_parse_args( $x, $n ); ?>
					<tr>
						<td><strong><?php echo esc_html( $x['title'] ); ?></strong><br><small><?php echo esc_html( wp_trim_words( $x['text'], 14 ) ); ?></small></td>
						<td><?php echo esc_html( isset( $aud[ $x['aud'] ] ) ? $aud[ $x['aud'] ] : $x['aud'] ); ?></td>
						<td><?php echo esc_html( isset( $lvl[ $x['level'] ] ) ? $lvl[ $x['level'] ] : $x['level'] ); ?></td>
						<td><?php echo esc_html( ( $x['start'] ? KP_Jalali::short( $x['start'] ) : '…' ) . ' تا ' . ( $x['end'] ? KP_Jalali::short( $x['end'] ) : '…' ) ); ?></td>
						<td><a href="<?php echo esc_url( add_query_arg( 'notice', $id, admin_url( 'admin.php?page=' . self::PAGE ) ) ); ?>#kp-app-notice">ویرایش</a> |
							<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=kp_app_notice_del&id=' . $id ), 'kp_app_notice_del_' . $id ) ); ?>" onclick="return confirm('این پیام حذف شود؟');" style="color:#b32d2e">حذف</a></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<h3 id="kp-app-notice"><?php echo '' !== $edit ? 'ویرایش پیام' : 'پیام تازه'; ?></h3>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="kp_app_notice">
				<input type="hidden" name="id" value="<?php echo esc_attr( $edit ); ?>">
				<?php wp_nonce_field( 'kp_app_notice' ); ?>
				<table class="form-table">
					<tr><th>عنوان</th><td><input type="text" name="title" value="<?php echo esc_attr( $n['title'] ); ?>" class="regular-text" maxlength="60" required placeholder="مثلاً: جشنوارهٔ پاییزهٔ هوتسا"></td></tr>
					<tr><th>متن</th><td><textarea name="text" rows="2" class="large-text" maxlength="200" placeholder="یک یا دو جملهٔ کوتاه"><?php echo esc_textarea( $n['text'] ); ?></textarea></td></tr>
					<tr><th>پیوند</th><td><input type="url" name="url" value="<?php echo esc_attr( $n['url'] ); ?>" class="regular-text" dir="ltr" placeholder="<?php echo esc_attr( home_url( '/shop/' ) ); ?>"><p class="description">با لمس پیام باز می‌شود. خالی = بدون پیوند.</p></td></tr>
					<tr><th>برای</th><td><select name="aud"><?php foreach ( $aud as $k => $v ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $n['aud'], $k ); ?>><?php echo esc_html( $v ); ?></option><?php endforeach; ?></select>
						<select name="level"><?php foreach ( $lvl as $k => $v ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $n['level'], $k ); ?>><?php echo esc_html( $v ); ?></option><?php endforeach; ?></select>
						<p class="description">«همه» شامل مهمان‌ها نیست؛ هشدارها فقط برای کاربرانی است که وارد شده‌اند.</p></td></tr>
					<tr><th>بازهٔ زمانی (شمسی)</th><td>از <input type="text" name="start" value="<?php echo esc_attr( $n['start'] ? KP_Jalali::short( $n['start'] ) : '' ); ?>" dir="ltr" size="11" placeholder="1405/09/01"> تا <input type="text" name="end" value="<?php echo esc_attr( $n['end'] ? KP_Jalali::short( $n['end'] ) : '' ); ?>" dir="ltr" size="11" placeholder="1405/09/30"> <span class="description">خالی = از امروز، بی‌پایان</span></td></tr>
				</table>
				<?php submit_button( '' !== $edit ? 'ذخیرهٔ پیام' : 'فرستادن پیام', 'primary', 'submit', false ); ?>
				<?php if ( '' !== $edit ) : ?> <a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ); ?>">انصراف</a><?php endif; ?>
			</form>

			<h2 style="margin-top:32px">تنظیمات</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="kp_app_save">
				<?php wp_nonce_field( 'kp_app_save' ); ?>
				<table class="form-table">
					<tr><th>اپ</th><td><label><input type="checkbox" name="enabled" value="1" <?php checked( $cfg['enabled'] ); ?>> سایت به‌صورت اپ نصب‌شدنی باشد و هشدارها فعال باشند</label></td></tr>
					<tr><th>نام اپ</th><td><input type="text" name="name" value="<?php echo esc_attr( $cfg['name'] ); ?>" maxlength="45"> نام کوتاه زیر آیکون: <input type="text" name="short" value="<?php echo esc_attr( $cfg['short'] ); ?>" maxlength="12" size="12"></td></tr>
					<tr><th>رنگ</th><td><input type="text" name="color" value="<?php echo esc_attr( $cfg['color'] ); ?>" dir="ltr" size="9" placeholder="<?php echo esc_attr( self::color() ); ?>"> <span class="description">خالی = رنگ برگهٔ ورود.</span></td></tr>
					<?php KP_App_Icons::field( $cfg ); ?>
					<tr><th>پیشنهاد نصب</th><td>
						<label><input type="checkbox" name="prompt" value="1" <?php checked( $cfg['prompt'] ); ?>> پیشنهاد نصب نشان داده شود</label>
						<p>برای <select name="prompt_aud">
							<option value="all" <?php selected( $cfg['prompt_aud'], 'all' ); ?>>همهٔ بازدیدکنندگان</option>
							<option value="users" <?php selected( $cfg['prompt_aud'], 'users' ); ?>>کاربران واردشده</option>
							<option value="colleagues" <?php selected( $cfg['prompt_aud'], 'colleagues' ); ?>>فقط همکاران، بازاریابان و سرپرستان</option>
						</select> پس از <input type="number" name="prompt_after" value="<?php echo (int) $cfg['prompt_after']; ?>" min="1" max="20" style="width:60px"> بازدید از صفحه‌ها؛ با «بعداً» تا <input type="number" name="snooze" value="<?php echo (int) $cfg['snooze']; ?>" min="1" max="365" style="width:60px"> روز دوباره نشان داده نمی‌شود.</p>
						<p class="description">در سبد خرید و پرداخت هرگز نشان داده نمی‌شود. کسی که اپ را نصب کرده، پیشنهاد را نمی‌بیند.</p></td></tr>
					<tr><th>زنگولهٔ هشدارها</th><td><label><input type="checkbox" name="bell" value="1" <?php checked( $cfg['bell'] ); ?>> برای کاربران واردشده نشان داده شود</label></td></tr>
					<tr><th>یادآوری چک</th><td><input type="number" name="cheque_days" value="<?php echo (int) $cfg['cheque_days']; ?>" min="1" max="60" style="width:60px"> روز پیش از سررسید</td></tr>
				</table>
				<?php submit_button( 'ذخیرهٔ تنظیمات' ); ?>
			</form>
			<p class="description" style="max-width:860px">اعلان روی صفحهٔ گوشی: وقتی اپ باز است در همهٔ گوشی‌ها؛ وقتی بسته است فقط در اپ نصب‌شده روی اندروید (کروم، هر چند ساعت یک بار). در آیفون اعلان فقط پس از نصب اپ و هنگام باز بودن آن می‌آید.</p>
		</div>
		<?php
	}

	public static function handle_save() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'kp_app_save' );
		update_option( self::OPT, self::sanitize( wp_unslash( $_POST ), self::cfg() ), false ); // phpcs:ignore
		KP_App_Icons::reset();
		self::back();
	}

	public static function handle_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'kp_app_notice' );
		$in  = wp_unslash( $_POST ); // phpcs:ignore
		$cfg = self::cfg();
		$id  = isset( $in['id'] ) ? sanitize_key( $in['id'] ) : '';
		if ( '' === $id || ! isset( $cfg['notices'][ $id ] ) ) {
			$id = substr( md5( uniqid( '', true ) ), 0, 8 ); // a new id: everyone sees it as unread
		}
		$title = isset( $in['title'] ) ? mb_substr( sanitize_text_field( $in['title'] ), 0, 60 ) : '';
		if ( '' === $title ) {
			self::back( 'kp_err' );
		}
		$cfg['notices'][ $id ] = array(
			'title' => $title,
			'text'  => isset( $in['text'] ) ? mb_substr( sanitize_textarea_field( $in['text'] ), 0, 200 ) : '',
			'url'   => isset( $in['url'] ) ? esc_url_raw( $in['url'] ) : '',
			'aud'   => isset( $in['aud'] ) && in_array( $in['aud'], array( 'all', 'user', 'colleague', 'marketer', 'supervisor' ), true ) ? $in['aud'] : 'all',
			'level' => isset( $in['level'] ) && in_array( $in['level'], array( 'info', 'warn', 'danger' ), true ) ? $in['level'] : 'info',
			'start' => KP_Jalali::parse( isset( $in['start'] ) ? $in['start'] : '' ),
			'end'   => KP_Jalali::parse( isset( $in['end'] ) ? $in['end'] : '' ),
		);
		update_option( self::OPT, $cfg, false );
		self::back();
	}

	public static function handle_notice_delete() {
		$id = isset( $_GET['id'] ) ? sanitize_key( wp_unslash( $_GET['id'] ) ) : ''; // phpcs:ignore
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'kp_app_notice_del_' . $id );
		$cfg = self::cfg();
		unset( $cfg['notices'][ $id ] );
		update_option( self::OPT, $cfg, false );
		self::back();
	}
}
