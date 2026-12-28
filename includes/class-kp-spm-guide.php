<?php
defined( 'ABSPATH' ) || exit;

/**
 * راهنمای مرکز عملکرد: the «راهنما» tab for managers and a short collapsible guide in the
 * marketer panel. Read-only; numbers (points, levels, claim days, leaderboard weights) come from
 * the live settings, so the guide never disagrees with what the system really does.
 */
class KP_Spm_Guide {

	/** Anchor => title of the manager guide sections (table of contents order). */
	public static function sections() {
		return array(
			'start'       => __( 'شروع سریع', 'koushaplus' ),
			'daily'       => __( 'کار روزانهٔ مدیر', 'koushaplus' ),
			'dashboard'   => __( 'داشبورد و پروفایل', 'koushaplus' ),
			'crm'         => __( 'مشتریان و قیف فروش', 'koushaplus' ),
			'missions'    => __( 'مأموریت‌ها و پاداش نقدی', 'koushaplus' ),
			'invoices'    => __( 'فاکتورهای فروش حضوری', 'koushaplus' ),
			'leaderboard' => __( 'رتبه‌بندی', 'koushaplus' ),
			'points'      => __( 'امتیاز و سطح', 'koushaplus' ),
			'events'      => __( 'رویدادها و آمار', 'koushaplus' ),
			'access'      => __( 'دسترسی‌ها و امنیت', 'koushaplus' ),
			'faq'         => __( 'پرسش‌های رایج', 'koushaplus' ),
		);
	}

	/** One rule as a sentence, e.g. «۵ امتیاز — سقف روزانه ۲۰». '' when the rule is off. */
	public static function rule_line( array $c ) {
		if ( empty( $c['on'] ) || (int) $c['points'] <= 0 ) {
			return '';
		}
		$s = sprintf( /* translators: %s: points */ __( '%s امتیاز', 'koushaplus' ), KP_Jalali::fa( (int) $c['points'] ) );
		if ( ! empty( $c['unit'] ) ) {
			$s .= ' ' . sprintf( /* translators: %s: amount */ __( 'به ازای هر %s فروش', 'koushaplus' ), KP_Jalali::fa( number_format( (float) $c['unit'], 0, '.', '٬' ) ) );
		}
		if ( ! empty( $c['daily'] ) ) {
			$s .= ' — ' . sprintf( /* translators: %s: cap */ __( 'سقف روزانه %s', 'koushaplus' ), KP_Jalali::fa( (int) $c['daily'] ) );
		}
		if ( ! empty( $c['monthly'] ) ) {
			$s .= ' — ' . sprintf( /* translators: %s: cap */ __( 'سقف ماهانه %s', 'koushaplus' ), KP_Jalali::fa( (int) $c['monthly'] ) );
		}
		return $s;
	}

	private static function tab_link( $tab, $label ) {
		return '<a href="' . esc_url( KP_Spm::url( array( 'tab' => $tab ) ) ) . '">' . esc_html( $label ) . '</a>';
	}

	private static function h( $id ) {
		echo '<h2 id="kp-guide-' . esc_attr( $id ) . '">' . esc_html( self::sections()[ $id ] ) . '</h2>';
	}

	private static function ul( array $items ) {
		echo '<ul class="kp-guide-list">';
		foreach ( $items as $i ) {
			echo '<li>' . wp_kses_post( $i ) . '</li>';
		}
		echo '</ul>';
	}

	/** Manager tab «راهنما». */
	public static function render_admin() {
		$rules = KP_Spm_Rules::all();
		$lv    = KP_Spm_Levels::all();
		$lb    = KP_Spm_Leaderboard::all();
		$claim = (int) apply_filters( 'kp_spm_lead_claim_days', KP_Spm_Crm::CLAIM_DAYS );
		$off   = array();
		foreach ( KP_Spm::features() as $f => $label ) {
			if ( ! KP_Spm::on( $f ) ) {
				$off[] = $label;
			}
		}
		?>
		<div class="kp-guide">
			<nav class="kp-hub-panel kp-guide-toc">
				<h2><?php esc_html_e( 'فهرست', 'koushaplus' ); ?></h2>
				<ol>
					<?php foreach ( self::sections() as $id => $t ) : ?>
						<li><a href="#kp-guide-<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $t ); ?></a></li>
					<?php endforeach; ?>
				</ol>
				<?php if ( $off ) : ?>
					<p class="kp-spm-neg"><?php echo esc_html( __( 'خاموش:', 'koushaplus' ) . ' ' . implode( '، ', $off ) ); ?></p>
				<?php endif; ?>
			</nav>

			<div class="kp-guide-body">
				<section class="kp-hub-panel">
					<?php self::h( 'start' ); ?>
					<p><?php esc_html_e( 'مرکز عملکرد فعالیت بازاریابان را ثبت می‌کند، به آن امتیاز و سطح می‌دهد، با مأموریت و رتبه‌بندی انگیزه می‌سازد و مشتریان در حال مذاکره را در یک قیف نگه می‌دارد. پول فقط در دفتر پورسانت جابه‌جا می‌شود؛ امتیاز پول نیست.', 'koushaplus' ); ?></p>
					<ol class="kp-guide-list">
						<li><?php echo wp_kses_post( sprintf( /* translators: %s: link */ __( 'در %s بخش‌هایی را که می‌خواهید روشن کنید و جدول‌ها و کار روزانه را در «سلامت سامانه» بررسی کنید (همه باید ✔ باشند).', 'koushaplus' ), self::tab_link( 'settings', __( 'تنظیمات و سلامت', 'koushaplus' ) ) ) ); ?></li>
						<li><?php echo wp_kses_post( sprintf( /* translators: %s: link */ __( 'در %s اگر آمار خالی است، یک بار «افزودن سوابق گذشته» را بزنید تا سفارش‌ها و پورسانت‌های قبلی در آمار بیایند (امتیاز نمی‌گیرند).', 'koushaplus' ), self::tab_link( 'events', __( 'رویدادها و آمار', 'koushaplus' ) ) ) ); ?></li>
						<li><?php echo wp_kses_post( sprintf( /* translators: %s: link */ __( 'در %s قوانین امتیاز و شرط سطح‌ها را با سیاست فروش خود هماهنگ کنید.', 'koushaplus' ), self::tab_link( 'points', __( 'امتیاز و سطح', 'koushaplus' ) ) ) ); ?></li>
						<li><?php echo wp_kses_post( sprintf( /* translators: %s: link */ __( 'در %s در بخش «ورود سوابق گذشته» یک بار «شروع ورود سوابق» را بزنید تا مشتریان فعلی هر بازاریاب در فهرست CRM او بیایند.', 'koushaplus' ), self::tab_link( 'crm', __( 'مشتریان و قیف', 'koushaplus' ) ) ) ); ?></li>
						<li><?php echo wp_kses_post( sprintf( /* translators: %s: link */ __( 'در %s نخستین مأموریت را به‌صورت پیش‌نویس بسازید و فعال کنید.', 'koushaplus' ), self::tab_link( 'missions', __( 'مأموریت‌ها', 'koushaplus' ) ) ) ); ?></li>
					</ol>
				</section>

				<section class="kp-hub-panel">
					<?php self::h( 'daily' ); ?>
					<?php
					self::ul( array(
						sprintf( /* translators: %s: link */ __( '%s: فهرست «نیازمند پیگیری» و «افت محسوس» را ببینید و با بازاریاب‌های آن تماس بگیرید.', 'koushaplus' ), self::tab_link( 'dashboard', __( 'داشبورد', 'koushaplus' ) ) ),
						sprintf( /* translators: %s: link */ __( '%s: «پیگیری‌های سررسیده» نشان می‌دهد کدام مشتری‌ها امروز باید تماس بگیرند.', 'koushaplus' ), self::tab_link( 'crm', __( 'مشتریان و قیف', 'koushaplus' ) ) ),
						sprintf( /* translators: %s: link */ __( '%s: اگر «پاداش‌های نقدی در انتظار تأیید» دارید، بررسی و تأیید یا رد کنید.', 'koushaplus' ), self::tab_link( 'missions', __( 'مأموریت‌ها', 'koushaplus' ) ) ),
						__( 'هفتگی: رتبه‌بندی ۷ روز اخیر و جدول «بیشترین رشد» را برای تشویق در جلسهٔ تیم ببینید.', 'koushaplus' ),
					) );
					?>
				</section>

				<section class="kp-hub-panel">
					<?php self::h( 'dashboard' ); ?>
					<?php
					self::ul( array(
						__( 'دوره را بالای صفحه انتخاب کنید (امروز، ۷، ۳۰، ۳۶۵ روز یا بازهٔ شمسی دلخواه). هر عدد با دورهٔ قبلِ هم‌اندازه مقایسه می‌شود.', 'koushaplus' ),
						__( '«فروش» = مبلغ خالص سفارش‌های تکمیل‌شده در روز تکمیل؛ برگشت پس از تکمیل در روز برگشت کم می‌شود. «نرخ تبدیل» = اولین خریدها ÷ مشتریان جدید همان دوره.', 'koushaplus' ),
						__( 'روی ستون‌های جدول بازاریابان کلیک کنید تا مرتب شود؛ روی نام هر بازاریاب کلیک کنید تا پروفایل تحلیلی او (روند فروش، امتیاز، سطح، رویدادها و پاداش‌ها) باز شود.', 'koushaplus' ),
						__( 'در پروفایل، مدیر کل می‌تواند با ذکر دلیل امتیاز دستی بدهد یا کم کند و سطح را تغییر دهد؛ هر دو در گزارش حسابرسی ثبت می‌شوند.', 'koushaplus' ),
					) );
					?>
				</section>

				<section class="kp-hub-panel">
					<?php self::h( 'crm' ); ?>
					<?php
					self::ul( array(
						__( 'مراحل قیف: جدید ← تماس اولیه ← علاقه‌مند ← آماده خرید ← خریدار، یا «منصرف» با دلیل. «خریدار» را سامانه با نخستین سفارش تکمیل‌شدهٔ مشتری ثبت می‌کند (یا مدیر)، نه بازاریاب.', 'koushaplus' ),
						__( 'هر شمارهٔ موبایل فقط یک بار ثبت می‌شود. اگر بازاریابی شمارهٔ ثبت‌شدهٔ دیگری را وارد کند فقط «قبلاً ثبت شده» می‌بیند و نام صاحب آن را نمی‌بیند. شمارهٔ مشتری‌ای که ثبت‌نام کرده فقط برای بازاریاب خودش پذیرفته می‌شود.', 'koushaplus' ),
						sprintf( /* translators: %s: days */ __( 'وقتی صاحب شماره ثبت‌نام کند و پیوند یا کد بازاریاب دیگری به کار نبرد، تا %s روز پس از ثبت سرنخ یا آخرین پیگیری به بازاریابِ سرنخ وصل می‌شود. پیوند و کد معرفی همیشه بر سرنخ برتری دارند.', 'koushaplus' ), KP_Jalali::fa( $claim ) ),
						__( '«پیگیری» یعنی تماس، مراجعه، پیام یا یادداشتی با دست‌کم ۱۰ نویسه؛ برای هر مشتری روزی یک بار شمرده می‌شود و امتیاز می‌گیرد.', 'koushaplus' ),
						__( 'مدیر کل در جزئیات هر مشتری می‌تواند وضعیت را تغییر دهد یا سرنخ را با دلیل به بازاریاب دیگر منتقل کند. انتقال سرنخ، بازاریابِ ثبت‌شدهٔ مشتری و پورسانت را تغییر نمی‌دهد.', 'koushaplus' ),
					) );
					?>
				</section>

				<section class="kp-hub-panel">
					<?php self::h( 'missions' ); ?>
					<ol class="kp-guide-list">
						<li><?php esc_html_e( '«مأموریت تازه»: عنوان، شاخص (مثلاً مشتری جدید یا مبلغ فروش)، هدف، بازهٔ شمسی، شرکت‌کنندگان (همه، سطح‌های خاص یا افراد) و پاداش (امتیاز و/یا مبلغ) را بنویسید و پیش‌نویس را ذخیره کنید.', 'koushaplus' ); ?></li>
						<li><?php esc_html_e( '«فعال کردن»: از این لحظه هدف و پاداش قفل می‌شوند. کارهایی که از روز شروع انجام شده هم شمرده می‌شوند.', 'koushaplus' ); ?></li>
						<li><?php esc_html_e( 'پیشرفت پس از هر فعالیت و هر شب از آمار روزانه به‌روز می‌شود. لغو یا بازپرداخت پیش از رسیدن به هدف از پیشرفت کم می‌شود؛ پس از «انجام شد» دیگر تغییر نمی‌کند.', 'koushaplus' ); ?></li>
						<li><?php esc_html_e( 'با رسیدن به هدف، امتیاز فوراً داده می‌شود و مبلغ با وضعیت «در انتظار» در دفتر پورسانت ثبت می‌شود. کسی که دسترسی مالی دارد آن را در بالای همین زبانه تأیید (← قابل پرداخت) یا با دلیل رد (← باطل) می‌کند. پرداخت از همان مسیر همیشگی تسویه است.', 'koushaplus' ); ?></li>
						<li><?php esc_html_e( 'پس از روز آخر، مأموریت خودکار پایان می‌یابد. «پایان زودهنگام» و «لغو» (با دلیل) پاداش‌های داده‌شده را پس نمی‌گیرند.', 'koushaplus' ); ?></li>
					</ol>
					<p class="description"><?php esc_html_e( 'نکته: هدف را دست‌یافتنی بگذارید و بازه را کوتاه (یک تا چهار هفته). مأموریت برای سطح‌های پایین‌تر انگیزهٔ بیشتری می‌سازد.', 'koushaplus' ); ?></p>
				</section>

				<section class="kp-hub-panel">
					<?php self::h( 'invoices' ); ?>
					<p><?php echo wp_kses_post( sprintf( /* translators: %s: link */ __( 'فروشی که بیرون از سایت (حضوری یا تلفنی) انجام شده و در نرم‌افزار حسابداری فاکتور خورده، در منوی %s ثبت می‌شود تا بازاریاب پورسانت، امتیاز و آمار آن را بگیرد.', 'koushaplus' ), '<a href="' . esc_url( KP_Spm_Invoices::url() ) . '">' . esc_html__( 'کوشا پلاس ← فاکتورهای فروش', 'koushaplus' ) . '</a>' ) ); ?></p>
					<ol class="kp-guide-list">
						<li><?php esc_html_e( '«+ فاکتور تازه»: شمارهٔ فاکتور (دقیقاً همان شمارهٔ حسابداری؛ تکراری پذیرفته نمی‌شود)، شمارهٔ سند حسابداری، تاریخ شمسی، بازاریاب، مبلغ مبنای پورسانت (خالص کالا، بدون حمل و مالیات)، موبایل و نام مشتری و فایل اسکن سند (JPG، PNG یا PDF تا ۵ مگابایت).', 'koushaplus' ); ?></li>
						<li><?php esc_html_e( '«ذخیرهٔ پیش‌نویس» هیچ اثر مالی ندارد. «ذخیره و ثبت نهایی» درصد فعلی بازاریاب را روی فاکتور ثبت و پورسانت را با وضعیت «در انتظار» در دفتر پورسانت می‌گذارد؛ فروش در آمار، امتیاز، مأموریت‌ها و رتبه‌بندی هم شمرده می‌شود.', 'koushaplus' ); ?></li>
						<li><?php esc_html_e( 'کسی که دسترسی مالی دارد، پورسانت را در بالای همان صفحه تأیید می‌کند تا قابل پرداخت شود. پرداخت از مسیر همیشگی «بازاریابان ← پورسانت‌ها و پرداخت» است.', 'koushaplus' ); ?></li>
						<li><?php esc_html_e( 'ویرایش: پیش‌نویس آزادانه؛ فاکتور ثبت‌شده تا وقتی پورسانتش پرداخت نشده (پورسانت از نو حساب و دوباره منتظر تأیید می‌شود)؛ پس از پرداخت فقط شمارهٔ سند، نام مشتری، توضیح و فایل.', 'koushaplus' ); ?></li>
						<li><?php esc_html_e( 'لغو (با دلیل): پورسانت پرداخت‌نشده باطل می‌شود و فروش از آمار و امتیاز کم می‌شود. اگر پورسانت پرداخت شده باشد، فقط یادداشت می‌خورد و بازپس‌گیری با واحد مالی است. هیچ فاکتوری پاک نمی‌شود و همهٔ تغییرات با نام انجام‌دهنده در تاریخچهٔ فاکتور می‌ماند.', 'koushaplus' ); ?></li>
					</ol>
					<p class="description"><?php esc_html_e( 'مشتری‌ای که در سایت به بازاریاب دیگری وابسته است، به نام بازاریاب دیگر فاکتور نمی‌خورد. فاکتور برای بازاریاب با کد غیرفعال ثبت نهایی نمی‌شود.', 'koushaplus' ); ?></p>
					<?php
					self::ul( array(
						__( 'تیم‌ها: در «بازاریابان ← سرپرستان» سرپرست را با شمارهٔ موبایل اضافه کنید و بازاریابان زیرگروهش را تیک بزنید (یا در «ویرایش بازاریاب» سرپرست او را انتخاب کنید). سرپرست در «حساب من ← پنل سرپرست» فروش، پوشش مشتریان و پیگیری‌های تیمش را می‌بیند. هر سرپرست فقط بازاریابان تیم خودش را در فاکتورها، داشبورد و پروفایل‌ها می‌بیند و فقط برای آن‌ها فاکتور ثبت، ویرایش یا لغو می‌کند. مدیر کل و مدیر فروشگاه همه را می‌بینند.', 'koushaplus' ),
						__( 'ارسال از سایت: بازاریاب در پنل خود بخش «فاکتورهای فروش من» را دارد. شمارهٔ فاکتور حسابداری، تاریخ، مبلغ، مشتری و عکس فاکتور را می‌فرستد. این ارسال فقط پیش‌نویس است و برای سرپرست با برچسب «ارسال بازاریاب» و در فیلتر «در انتظار بررسی» دیده می‌شود. سرپرست آن را با حسابداری تطبیق می‌دهد و ثبت نهایی می‌کند یا با دلیل رد می‌کند؛ بازاریاب وضعیت و دلیل را می‌بیند. بازاریاب روزی حداکثر ۲۰ فاکتور می‌فرستد و تا پیش از بررسی می‌تواند آن را پس بگیرد.', 'koushaplus' ),
					) );
					?>
				</section>

				<section class="kp-hub-panel">
					<?php self::h( 'leaderboard' ); ?>
					<?php
					$w = array();
					foreach ( KP_Spm_Leaderboard::parts() as $k => $label ) {
						$w[] = $label . ' ' . KP_Jalali::fa( (int) $lb['weights'][ $k ] );
					}
					self::ul( array(
						__( 'امتیاز رتبه (۰ تا ۱۰۰) میانگین وزنی جایگاه هر بازاریاب در چند شاخص، در همان لیگ و دوره است. وزن‌های فعلی:', 'koushaplus' ) . ' ' . esc_html( implode( '، ', $w ) ) . '.',
						__( 'فروش و مشتری جدید بر روزهای عضویت در دوره تقسیم می‌شوند تا تازه‌وارد به خاطر دیر پیوستن عقب نماند؛ نرخ تبدیل هموار می‌شود تا «۱ از ۱» صددرصد حساب نشود.', 'koushaplus' ),
						sprintf( /* translators: 1: days 2: days */ __( 'برای ورود به جدول دست‌کم %1$s روز فعال لازم است. بازاریابان با کمتر از %2$s روز عضویت در «لیگ تازه‌واردها» رقابت می‌کنند.', 'koushaplus' ), KP_Jalali::fa( (int) $lb['min_active'] ), KP_Jalali::fa( (int) $lb['rookie_days'] ) ),
						__( 'بازاریاب فقط رتبه و امتیاز خودش، سه نفر اول و چند نفر بالا و پایینش را با نام مختصر (مثل «علی ر.») می‌بیند؛ فروش دیگران به او نشان داده نمی‌شود.', 'koushaplus' ),
						__( 'وزن‌ها و آستانه‌ها پایین زبانهٔ رتبه‌بندی تنظیم می‌شوند (فقط مدیر کل).', 'koushaplus' ),
					) );
					?>
				</section>

				<section class="kp-hub-panel">
					<?php self::h( 'points' ); ?>
					<p><?php esc_html_e( 'قوانین فعلی امتیاز:', 'koushaplus' ); ?></p>
					<table class="widefat striped kp-spm-table kp-guide-rules">
						<tbody>
						<?php foreach ( KP_Spm_Rules::catalog() as $k => $c ) : $line = self::rule_line( isset( $rules[ $k ] ) ? (array) $rules[ $k ] : array() ); ?>
							<tr><td><?php echo esc_html( $c[0] ); ?></td><td><?php echo '' === $line ? '<span class="description">' . esc_html__( 'خاموش', 'koushaplus' ) . '</span>' : esc_html( $line ); ?></td></tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					<?php
					$names = array();
					foreach ( $lv['levels'] as $i => $l ) {
						if ( $i > 0 ) {
							$names[] = $l['name'] . ' (' . sprintf( /* translators: 1: points 2: days */ __( '%1$s امتیاز، %2$s روز فعال در ۳۰ روز', 'koushaplus' ), KP_Jalali::fa( (int) $l['points'] ), KP_Jalali::fa( (int) $l['active'] ) ) . ')';
						}
					}
					$rates = array();
					foreach ( $lv['levels'] as $i => $l ) {
						$r       = KP_Spm_Levels::level_rate( $lv, $i );
						$rates[] = $l['name'] . ' ' . KP_Jalali::fa( '' !== $r ? (float) $r : (float) KP_Settings::get( 'mkt_rate' ) ) . '٪';
					}
					self::ul( array(
						__( 'امتیاز فقط از رویدادهای تأییدشده داده می‌شود؛ لغو یا بازپرداخت سفارش امتیاز آن را با ردیف منفی پس می‌گیرد. سوابق گذشته امتیاز نمی‌گیرند.', 'koushaplus' ),
						__( 'سطح‌ها:', 'koushaplus' ) . ' ' . esc_html( implode( '، ', $names ) ) . '.',
						sprintf( /* translators: %s: count */ __( 'ارتقا هر شب و فوری است؛ تنزل فقط در آغاز ماه شمسی، پس از %s ماه پیاپی زیر شرط، و هر بار یک سطح.', 'koushaplus' ), KP_Jalali::fa( (int) $lv['demote_after'] ) ),
						! empty( $lv['rate_on'] )
							? __( 'درصد پورسانت بر اساس سطح روشن است:', 'koushaplus' ) . ' ' . esc_html( implode( '، ', $rates ) ) . '. ' . __( 'اولویت: درصد اختصاصی بازاریاب (فرم بازاریاب) ← درصد سطح ← درصد پیش‌فرض. درصد در لحظهٔ ثبت سفارش یا فاکتور روی همان ردیف می‌ماند؛ ارتقا یا تنزل فقط روی فروش‌های بعدی اثر دارد.', 'koushaplus' )
							: __( 'درصد پورسانت بر اساس سطح خاموش است؛ برای روشن کردن، در جدول سطح‌های زبانهٔ «امتیاز و سطح» ستون «پورسانت ٪» را پر کنید و گزینهٔ «درصد پورسانت هر بازاریاب بر اساس سطح او تعیین شود» را بزنید.', 'koushaplus' ),
						__( 'بازاریاب در پنل خود بخش «سطح من» را می‌بیند: سطح و درصد فعلی، آنچه برای سطح بعد کم دارد و درصدی که با آن می‌گیرد.', 'koushaplus' ),
					) );
					?>
				</section>

				<section class="kp-hub-panel">
					<?php self::h( 'events' ); ?>
					<?php
					self::ul( array(
						__( 'هر کار بازاریاب (مشتری جدید، سفارش، فروش، پیگیری، …) یک رویداد یکتا است و دو بار شمرده نمی‌شود. آمار روزانه از همین رویدادها و دفتر پورسانت ساخته می‌شود.', 'koushaplus' ),
						__( 'اگر عددی نادرست به نظر می‌رسد، «بازسازی آمار روزانه» را در همین زبانه اجرا کنید؛ آمار از نو ساخته می‌شود و داده‌ای از بین نمی‌رود. کار شبانه هم ۳۵ روز اخیر را بازسازی می‌کند.', 'koushaplus' ),
						__( 'فهرست رویدادها را می‌توانید بر اساس بازاریاب و نوع رویداد فیلتر کنید تا ببینید هر عدد از کجا آمده است.', 'koushaplus' ),
					) );
					?>
				</section>

				<section class="kp-hub-panel">
					<?php self::h( 'access' ); ?>
					<table class="widefat striped kp-spm-table">
						<tbody>
							<tr><td><code>kp_spm_view</code></td><td><?php esc_html_e( 'دیدن مرکز عملکرد (مدیر کل و مدیر فروشگاه)', 'koushaplus' ); ?></td></tr>
							<tr><td><code>kp_spm_manage</code></td><td><?php esc_html_e( 'تنظیمات، قوانین، سطح‌ها، مأموریت‌ها، رتبه‌بندی و ویرایش CRM (مدیر کل)', 'koushaplus' ); ?></td></tr>
							<tr><td><code>kp_spm_adjust_points</code></td><td><?php esc_html_e( 'امتیاز دستی (مدیر کل)', 'koushaplus' ); ?></td></tr>
							<tr><td><code>kp_spm_payouts</code></td><td><?php esc_html_e( 'تأیید پاداش نقدی، تأیید پورسانت فاکتورها و پرداخت پورسانت (مدیر کل)', 'koushaplus' ); ?></td></tr>
							<tr><td><code>kp_spm_invoices</code></td><td><?php esc_html_e( 'ثبت، ویرایش و لغو فاکتورهای فروش (مدیر کل و نقش «سرپرست فروش»). نقش سرپرست فروش مرکز عملکرد را هم می‌بیند (فقط تیم خودش)؛ برای ساختن سرپرست، در «کاربران» نقش کاربر را «سرپرست فروش» بگذارید.', 'koushaplus' ); ?></td></tr>
						</tbody>
					</table>
					<p class="description"><?php esc_html_e( 'کارهای حساس (امتیاز دستی، تغییر سطح، انتقال سرنخ، مأموریت، تأیید پاداش، تنظیمات) با نام انجام‌دهنده و دلیل در گزارش حسابرسی ثبت می‌شوند. هیچ ردیف مالی یا امتیازی پاک نمی‌شود؛ اصلاح همیشه با ردیف تازه است.', 'koushaplus' ); ?></p>
				</section>

				<section class="kp-hub-panel">
					<?php self::h( 'faq' ); ?>
					<dl class="kp-guide-faq">
						<dt><?php esc_html_e( 'چرا بازاریابی در رتبه‌بندی نیست؟', 'koushaplus' ); ?></dt>
						<dd><?php esc_html_e( 'یا غیرفعال است یا در این دوره کمتر از حداقل روز فعال داشته است. تعداد این افراد زیر جدول «بیشترین رشد» نوشته شده.', 'koushaplus' ); ?></dd>
						<dt><?php esc_html_e( 'بازاریاب به هدف مأموریت رسیده ولی پاداش ندیده.', 'koushaplus' ); ?></dt>
						<dd><?php esc_html_e( 'امتیاز پس از نخستین فعالیت بعدی یا اجرای شبانه ثبت می‌شود. مبلغ تا تأیید مالی «در انتظار» می‌ماند.', 'koushaplus' ); ?></dd>
						<dt><?php esc_html_e( 'مشتری با پیوند بازاریاب دیگری ثبت‌نام کرد؛ سرنخ چه می‌شود؟', 'koushaplus' ); ?></dt>
						<dd><?php esc_html_e( 'پیوند یا کد برنده است: سرنخ با یک یادداشت به فهرست همان بازاریاب منتقل می‌شود.', 'koushaplus' ); ?></dd>
						<dt><?php esc_html_e( 'خاموش کردن یک بخش داده‌ها را پاک می‌کند؟', 'koushaplus' ); ?></dt>
						<dd><?php esc_html_e( 'خیر. فقط ثبت و نمایش آن بخش متوقف می‌شود و با روشن کردن دوباره همه‌چیز سر جایش است.', 'koushaplus' ); ?></dd>
						<dt><?php esc_html_e( 'آیا امتیاز یا سطح روی پورسانت اثر دارد؟', 'koushaplus' ); ?></dt>
						<dd><?php esc_html_e( 'امتیاز خیر. سطح فقط اگر «درصد پورسانت بر اساس سطح» روشن باشد و بازاریاب درصد اختصاصی نداشته باشد؛ آن هم فقط برای فروش‌های بعدی.', 'koushaplus' ); ?></dd>
						<dt><?php esc_html_e( 'فاکتور را اشتباه ثبت کرده‌ایم.', 'koushaplus' ); ?></dt>
						<dd><?php esc_html_e( 'تا وقتی پورسانت آن پرداخت نشده، ویرایش کنید؛ پورسانت، آمار و امتیاز خودکار اصلاح می‌شوند و تأیید مالی دوباره لازم است. پس از پرداخت فقط شمارهٔ سند، نام مشتری، توضیح و فایل قابل تغییر است؛ برای فاکتور برگشتی آن را با دلیل لغو کنید.', 'koushaplus' ); ?></dd>
					</dl>
				</section>
			</div>
		</div>
		<?php
	}

	/** Short guide at the top of the marketer panel (collapsed). */
	public static function render_panel( $uid ) {
		if ( ! KP_Spm::enabled() || ! KP_Marketer::is_marketer( $uid ) ) {
			return;
		}
		$items = array( __( 'با پیوند یا کد خودتان مشتری معرفی کنید؛ هر خرید تکمیل‌شدهٔ مشتریانتان پورسانت دارد.', 'koushaplus' ) );
		if ( KP_Spm::on( 'crm' ) ) {
			$items[] = __( 'فروشگاه‌هایی را که با آن‌ها صحبت می‌کنید در «مشتریان من» ثبت کنید و پس از هر تماس یا مراجعه یک یادداشت (دست‌کم ۱۰ نویسه) بنویسید و تاریخ پیگیری بعدی را بگذارید. اگر آن فروشگاه با همان شماره ثبت‌نام کند، به شما وصل می‌شود. مشتریان و همکارانی که پیش‌تر با کد شما ثبت شده‌اند هم در همین فهرست هستند و برای آن‌ها هم، حتی پس از خرید، می‌توانید یادداشت و تاریخ پیگیری بگذارید.', 'koushaplus' );
		}
		if ( KP_Spm::on( 'levels' ) ) {
			$items[] = __( 'در «سطح من» سطح و درصد پورسانت فعلی، آنچه برای سطح بعد کم دارید و درصد سطح بعد را می‌بینید. درصد تازه فقط روی فروش‌های بعدی اعمال می‌شود.', 'koushaplus' );
		}
		if ( KP_Spm::on( 'invoices' ) ) {
			$items[] = KP_Spm::on( 'invoice_entry' ) ? __( 'فروش حضوری را در «فاکتورهای فروش من» با شمارهٔ فاکتور حسابداری و عکس فاکتور بفرستید. سرپرست فروش آن را بررسی و ثبت نهایی می‌کند و پس از تأیید مالی، پورسانت آن قابل پرداخت می‌شود. وضعیت هر فاکتور (و دلیل رد) همان‌جا دیده می‌شود.', 'koushaplus' ) : __( 'فروش حضوری شما با فاکتور حسابداری توسط سرپرست فروش ثبت می‌شود و پس از تأیید مالی، پورسانت آن با عنوان «پورسانت فاکتور» در فهرست پورسانت‌هایتان می‌آید.', 'koushaplus' );
		}
		if ( KP_Spm::on( 'points' ) ) {
			$items[] = __( 'هر فعالیت تأییدشده امتیاز دارد و امتیاز، سطح شما را بالا می‌برد. لغو یا بازپرداخت سفارش امتیاز آن را پس می‌گیرد.', 'koushaplus' );
		}
		if ( KP_Spm::on( 'missions' ) ) {
			$items[] = __( 'در «مأموریت‌های من» هدف، پیشرفت و پاداش هر مأموریت را می‌بینید. پاداش نقدی پس از تأیید مدیر قابل پرداخت می‌شود.', 'koushaplus' );
		}
		if ( KP_Spm::on( 'leaderboard' ) ) {
			$items[] = __( 'در «رتبهٔ من» جایگاه خود را می‌بینید. رتبه از فروش، مشتری جدید، نرخ تبدیل، استمرار و امتیاز ساخته می‌شود؛ هر روز فعال بودن کمک می‌کند.', 'koushaplus' );
		}
		?>
		<details class="kp-card kp-spm-guide">
			<summary><b><?php esc_html_e( 'راهنمای پنل بازاریاب', 'koushaplus' ); ?></b></summary>
			<ul>
				<?php foreach ( $items as $i ) : ?><li><?php echo esc_html( $i ); ?></li><?php endforeach; ?>
			</ul>
		</details>
		<?php
	}
}
