<?php
defined( 'ABSPATH' ) || exit;

/**
 * خرید اعتباری همکار: the colleague applies for a revolving cheque-purchase credit
 * (name, national ID, mobile, business licence, amount — default 100M and up), reads a
 * binding contract filled with their details, signs it with an SMS one-time code and
 * hands over a Sayad guarantee cheque worth ratio × credit (default 1.5×).
 * The shop manager receives the cheque and approves; approval sets kp_credit_limit.
 *
 * Every application keeps a frozen copy of the signed contract and its SHA-256 hash,
 * with signing time, IP and method, as evidence (قانون تجارت الکترونیکی).
 * Pure helpers (words, guarantee, validation, contract text) are unit-tested.
 */
class KP_Credit {

	const DB_VERSION       = '1';
	const CONTRACT_VERSION = '1.0';
	const DRAFT            = 'kp_credit_draft';
	const CURRENT          = 'kp_credit_app';
	const PAGE             = 'kp-credit';

	/* ---------- statuses ---------- */

	public static function statuses() {
		return array(
			'pending'   => 'در انتظار تحویل چک ضمانت',
			'received'  => 'چک ضمانت دریافت شد — در حال بررسی',
			'approved'  => 'تأیید شد — اعتبار فعال',
			'rejected'  => 'رد شد',
			'cancelled' => 'انصراف',
			'replaced'  => 'جایگزین با قرارداد تازه',
			'closed'    => 'پایان قرارداد — چک ضمانت مسترد شد',
		);
	}

	public static function status_label( $s ) {
		$all = self::statuses();
		return isset( $all[ $s ] ) ? $all[ $s ] : $s;
	}

	/** Statuses that block a new application (one open file per colleague). */
	public static function open_statuses() {
		return array( 'pending', 'received' );
	}

	/* ---------- pure helpers (unit-tested) ---------- */

	/** Guarantee cheque amount: ratio × credit, rounded up to a whole unit. */
	public static function guarantee_for( $amount, $ratio ) {
		return (float) ceil( max( 0, (float) $amount ) * max( 1, (float) $ratio ) );
	}

	/** Persian words for a non-negative integer: 150000000 → «یکصد و پنجاه میلیون». */
	public static function words( $n ) {
		$n = (int) floor( (float) $n );
		if ( 0 === $n ) {
			return 'صفر';
		}
		$ones     = array( '', 'یک', 'دو', 'سه', 'چهار', 'پنج', 'شش', 'هفت', 'هشت', 'نه' );
		$teens    = array( 'ده', 'یازده', 'دوازده', 'سیزده', 'چهارده', 'پانزده', 'شانزده', 'هفده', 'هجده', 'نوزده' );
		$tens     = array( '', '', 'بیست', 'سی', 'چهل', 'پنجاه', 'شصت', 'هفتاد', 'هشتاد', 'نود' );
		$hundreds = array( '', 'یکصد', 'دویست', 'سیصد', 'چهارصد', 'پانصد', 'ششصد', 'هفتصد', 'هشتصد', 'نهصد' );
		$scales   = array( '', 'هزار', 'میلیون', 'میلیارد', 'هزار میلیارد' );
		$three    = function ( $x ) use ( $ones, $teens, $tens, $hundreds ) {
			$p = array();
			if ( $x >= 100 ) {
				$p[] = $hundreds[ (int) ( $x / 100 ) ];
				$x  %= 100;
			}
			if ( $x >= 20 ) {
				$p[] = $tens[ (int) ( $x / 10 ) ];
				$x  %= 10;
				if ( $x ) {
					$p[] = $ones[ $x ];
				}
			} elseif ( $x >= 10 ) {
				$p[] = $teens[ $x - 10 ];
			} elseif ( $x > 0 ) {
				$p[] = $ones[ $x ];
			}
			return implode( ' و ', $p );
		};
		$parts = array();
		$i     = 0;
		while ( $n > 0 && $i < count( $scales ) ) {
			$chunk = $n % 1000;
			if ( $chunk ) {
				array_unshift( $parts, trim( $three( $chunk ) . ' ' . $scales[ $i ] ) );
			}
			$n = (int) ( $n / 1000 );
			$i++;
		}
		return implode( ' و ', $parts );
	}

	/** Persian letters for Arabic variants, single spaces; the half-space (ZWNJ) is kept as written. */
	public static function normalize_name( $s ) {
		$s = str_replace( array( 'ي', 'ك', 'ة' ), array( 'ی', 'ک', 'ه' ), (string) $s );
		$s = preg_replace( '/\x{200C}+/u', "\u{200C}", $s );
		return trim( preg_replace( '/[^\S\x{200C}]+/u', ' ', $s ) );
	}

	/** Loose key to compare a typed signature: half-space and space count the same. */
	public static function sign_key( $s ) {
		return trim( preg_replace( '/[\s\x{200C}]+/u', ' ', self::normalize_name( $s ) ) );
	}

	/** Business licence / guild ID: 5–24 characters of digits, letters, - and /. */
	public static function valid_license( $s ) {
		return 1 === preg_match( '/^[0-9A-Za-z\/\-]{5,24}$/', KP_Auth::normalize_digits( trim( (string) $s ) ) );
	}

	/**
	 * Pure check of an application. $cfg: min, max, ratio, today ('Y-m-d').
	 * Returns array( errors[], clean ).
	 */
	public static function validate( array $in, array $cfg ) {
		$e   = array();
		$get = function ( $k ) use ( $in ) {
			return isset( $in[ $k ] ) ? trim( (string) $in[ $k ] ) : '';
		};
		$c = array(
			'first_name'   => self::normalize_name( $get( 'first_name' ) ),
			'last_name'    => self::normalize_name( $get( 'last_name' ) ),
			'mobile'       => KP_Auth::normalize_mobile( $get( 'mobile' ) ),
			'national_id'  => KP_Cheques::digits( $get( 'national_id' ) ),
			'license_no'   => strtoupper( KP_Auth::normalize_digits( $get( 'license_no' ) ) ),
			'store_name'   => self::normalize_name( $get( 'store_name' ) ),
			'address'      => trim( preg_replace( '/\s+/u', ' ', $get( 'address' ) ) ),
			'amount'       => (float) preg_replace( '/[^0-9.]/', '', KP_Auth::normalize_digits( $get( 'amount' ) ) ),
			'g_sayad'      => KP_Cheques::digits( $get( 'g_sayad' ) ),
			'g_sheba'      => KP_Cheques::normalize_sheba( $get( 'g_sheba' ) ),
			'g_holder'     => self::normalize_name( $get( 'g_holder' ) ),
			'g_holder_nid' => KP_Cheques::digits( $get( 'g_holder_nid' ) ),
			'g_due'        => KP_Jalali::parse( $get( 'g_due' ) ),
		);
		if ( mb_strlen( $c['first_name'] ) < 2 ) {
			$e['first_name'] = 'نام را بنویسید.';
		}
		if ( mb_strlen( $c['last_name'] ) < 2 ) {
			$e['last_name'] = 'نام خانوادگی را بنویسید.';
		}
		if ( '' === $c['mobile'] ) {
			$e['mobile'] = 'شمارهٔ همراه باید ۱۱ رقم و با ۰۹ آغاز شود.';
		}
		if ( 10 !== strlen( $c['national_id'] ) || ! KP_Cheques::valid_national_id( $c['national_id'] ) ) {
			$e['national_id'] = 'کد ملی ۱۰ رقمی درست نیست.';
		}
		if ( ! self::valid_license( $c['license_no'] ) ) {
			$e['license_no'] = 'شمارهٔ جواز کسب (یا شناسهٔ صنفی) را درست بنویسید.';
		}
		if ( mb_strlen( $c['address'] ) < 10 ) {
			$e['address'] = 'نشانی کامل فروشگاه را بنویسید (اقامتگاه قانونی قرارداد).';
		}
		$min = (float) $cfg['min'];
		$max = (float) $cfg['max'];
		if ( $c['amount'] < $min ) {
			$e['amount'] = 'کمترین مبلغ اعتبار ' . KP_Jalali::fa( number_format( $min, 0, '.', '٬' ) ) . ' است.';
		} elseif ( $max > 0 && $c['amount'] > $max ) {
			$e['amount'] = 'بیشترین مبلغ اعتبار ' . KP_Jalali::fa( number_format( $max, 0, '.', '٬' ) ) . ' است.';
		}
		if ( ! KP_Cheques::valid_sayad( $c['g_sayad'] ) ) {
			$e['g_sayad'] = 'شناسهٔ صیادی چک ضمانت باید ۱۶ رقم باشد.';
		}
		if ( '' === $c['g_sheba'] ) {
			$e['g_sheba'] = 'شمارهٔ شبای حساب چک درست نیست (IR و ۲۴ رقم).';
		}
		if ( mb_strlen( $c['g_holder'] ) < 3 ) {
			$e['g_holder'] = 'نام صاحب حساب چک را بنویسید.';
		}
		if ( ! KP_Cheques::valid_national_id( $c['g_holder_nid'] ) ) {
			$e['g_holder_nid'] = 'کد ملی / شناسهٔ ملی صاحب حساب درست نیست.';
		}
		if ( '' === $c['g_due'] ) {
			$e['g_due'] = 'تاریخ چک ضمانت را به شکل ۱۴۰۵/۱۲/۲۹ بنویسید.';
		} elseif ( strtotime( $c['g_due'] ) < strtotime( $cfg['today'] ) ) {
			$e['g_due'] = 'تاریخ چک ضمانت نباید گذشته باشد.';
		}
		$c['g_bank']    = '' !== $c['g_sheba'] ? KP_Cheques::bank_from_sheba( $c['g_sheba'] ) : '';
		$c['ratio']     = (float) $cfg['ratio'];
		$c['guarantee'] = self::guarantee_for( $c['amount'], $cfg['ratio'] );
		return array( $e, $c );
	}

	/**
	 * The contract, article by article, with every blank filled from $d.
	 * Returns array( array( title, array( clause, ... ) ), ... ). Pure.
	 */
	public static function contract_sections( array $d ) {
		$v = function ( $k, $fallback = '—' ) use ( $d ) {
			return isset( $d[ $k ] ) && '' !== (string) $d[ $k ] ? (string) $d[ $k ] : $fallback;
		};
		$store = '' !== $v( 'store', '' ) ? '، با نام تجاری «' . $v( 'store' ) . '»' : '';
		$sec   = array();

		$sec[] = array( 'طرفین قرارداد', array(
			'فروشنده (اعتباردهنده): ' . $v( 'company' ) . ' به شناسهٔ ملی / کد ملی ' . $v( 'company_nid' ) . ( '' !== $v( 'company_reg', '' ) ? ' و شمارهٔ ثبت ' . $v( 'company_reg' ) : '' ) . '، به نشانی ' . $v( 'company_address' ) . ( '' !== $v( 'company_phone', '' ) ? ' و تلفن ' . $v( 'company_phone' ) : '' ) . '، که در این قرارداد «فروشنده» نامیده می‌شود.',
			'خریدار (اعتبارگیرنده): ' . $v( 'first' ) . ' ' . $v( 'last' ) . ' به کد ملی ' . $v( 'nid' ) . '، دارندهٔ پروانهٔ کسب (جواز کسب) به شمارهٔ ' . $v( 'license' ) . $store . '، به شمارهٔ همراه ' . $v( 'mobile' ) . ' و نشانی ' . $v( 'address' ) . '، که در این قرارداد «خریدار» نامیده می‌شود.',
			'این قرارداد به استناد مواد ۱۰، ۱۹۰، ۲۱۹، ۲۲۰، ۲۲۱ و ۲۳۰ قانون مدنی، قانون تجارت الکترونیکی (مصوب ۱۳۸۲) و قانون صدور چک (با اصلاحات ۱۳۹۷) میان طرفین منعقد شد و برای طرفین، وراث و قائم‌مقام قانونی ایشان لازم‌الاتباع است.',
		) );

		$sec[] = array( 'موضوع قرارداد', array(
			'اعطای اعتبار گردان خرید کالا به سقف ' . $v( 'amount_txt' ) . ' (' . $v( 'amount_words' ) . ') از سوی فروشنده به خریدار، برای خرید کالا از فروشگاه اینترنتی فروشنده (' . $v( 'site' ) . ') با تسویهٔ مدت‌دار از راه چک صیادی، با شرایط این قرارداد.',
		) );

		$sec[] = array( 'سقف، ماهیت و مدت اعتبار', array(
			'سقف اعتبار، بیشترین مجموع مبلغ چک‌های وصول‌نشدهٔ خریدار (در جریان، برگشتی یا سررسیدگذشته) در هر لحظه است و با وصول هر چک، به همان میزان آزاد می‌شود.',
			'خرید بیش از اعتبار باقی‌مانده پذیرفته نمی‌شود؛ ثبت سفارش در سامانه، اقرار خریدار به خرید و پذیرش مبلغ و سررسید آن است.',
			'فروشنده می‌تواند در صورت وقوع هر یک از موارد مادهٔ «موارد تخلف»، بی‌نیاز از اخطار پیشین، سقف اعتبار را کاهش دهد یا معلق کند. این کار، تعهدات خریدار نسبت به خریدهای پیشین را از میان نمی‌برد.',
			'افزایش سقف تنها با درخواست خریدار، تأیید فروشنده و سپردن چک ضمانت تازهٔ متناسب ممکن است و با تأیید آن، قرارداد تازه جایگزین این قرارداد می‌شود؛ چک ضمانت پیشین پس از دریافت چک ضمانت تازه مسترد می‌شود.',
			'مدت قرارداد ' . $v( 'term' ) . ' ماه از تاریخ فعال‌سازی اعتبار است و اگر هیچ‌یک از طرفین دست‌کم پانزده روز پیش از پایان آن انصراف خود را اعلام نکند، با همین شرایط به همین مدت تمدید می‌شود.',
		) );

		$sec[] = array( 'شیوهٔ خرید، تحویل و تسویه', array(
			'هر سفارش در حدود اعتبار باقی‌مانده، با چک (یا چک‌های) صیادی که خریدار در سامانهٔ صیاد به نام فروشنده ثبت کرده و با سررسید مجاز اعلام‌شده در برگهٔ تسویه، پرداخت می‌شود.',
			'اطلاعات هر سفارش، صورت‌حساب، مبالغ، سررسیدها و وضعیت چک‌ها که در سامانهٔ فروشنده ثبت می‌شود، «داده‌پیام» به مفهوم قانون تجارت الکترونیکی و در حکم سند است و خریدار صحت و اصالت آن را می‌پذیرد.',
			'تحویل کالا به نشانی فروشگاه خریدار یا به هر شخص حاضر در فروشگاه او، تحویل به خریدار به‌شمار می‌آید.',
			'هرگونه ادعای کسری، عیب یا مغایرت کالا باید ظرف ۷۲ ساعت از تحویل از راه سامانه یا پشتیبانی اعلام شود. طرح چنین ادعایی، تعهد به پرداخت سایر مبالغ و وصول چک‌ها را متوقف نمی‌کند و تنها مبلغ کالای موضوع ادعا، پس از رسیدگی، تهاتر یا مسترد می‌شود.',
		) );

		$sec[] = array( 'تضمین — چک ضمانت', array(
			'خریدار برای تضمین انجام همهٔ تعهدات ناشی از این قرارداد، یک فقره چک صیادی به مبلغ ' . $v( 'guarantee_txt' ) . ' (' . $v( 'guarantee_words' ) . ')، معادل ' . $v( 'ratio_txt' ) . ' برابر سقف اعتبار، به شناسهٔ صیادی ' . $v( 'g_sayad' ) . '، عهدهٔ بانک ' . $v( 'g_bank' ) . '، از حساب به شمارهٔ شبای ' . $v( 'g_sheba' ) . ' متعلق به ' . $v( 'g_holder' ) . ' (کد / شناسهٔ ملی ' . $v( 'g_holder_nid' ) . ') و به تاریخ ' . $v( 'g_due_txt' ) . '، در وجه فروشنده صادر، در سامانهٔ صیاد به نام فروشنده ثبت و اصل آن را به فروشنده تحویل می‌کند.',
			'فعال شدن اعتبار منوط به تحویل اصل چک ضمانت، ثبت و تأیید آن در سامانهٔ صیاد به نام فروشنده و استعلام مثبت آن است. تا پیش از آن، فروشنده تعهدی به فروش اعتباری ندارد.',
			'اگر صادرکنندهٔ چک ضمانت شخصی جز خریدار باشد، خریدار اقرار می‌کند که صادرکننده از مفاد این قرارداد آگاه است و چک را برای تضمین تعهدات خریدار، با رضایت کامل صادر کرده است. مسئولیت خریدار در برابر فروشنده در هر حال باقی است و فروشنده می‌تواند برای استیفای حق خود به هر یک یا هر دو رجوع کند.',
			'در صورت وقوع هر یک از موارد مادهٔ «موارد تخلف»، فروشنده حق دارد بی‌نیاز از اخطار، اظهارنامه یا حکم مرجع قضایی، چک ضمانت را به وصول بگذارد و در صورت عدم پرداخت، از همهٔ راه‌های قانونی، از جمله صدور اجراییه به استناد مادهٔ ۲۳ قانون صدور چک، حق خود را استیفا کند. فروشنده متعهد است مازاد وجه وصول‌شده بر مطالبات قطعی خود (اصل، خسارت، وجه التزام و هزینه‌ها) را ظرف ده روز کاری به خریدار بازگرداند.',
			'خریدار حق هرگونه ادعا یا ایراد به «تضمینی بودن» چک برای جلوگیری از وصول یا اجرای آن، و نیز درخواست دستور عدم پرداخت را — جز در موارد مصرّح در مادهٔ ۱۴ قانون صدور چک (مفقودی، سرقت، جعل یا تحصیل از راه کلاهبرداری، خیانت در امانت و جرایم مشابه) — از خود سلب و ساقط کرد.',
			'فروشنده متعهد است جز در موارد مادهٔ «موارد تخلف»، چک ضمانت را به وصول نگذارد، آن را به دیگری واگذار نکند و پس از پایان یا فسخ قرارداد و تسویهٔ کامل همهٔ بدهی‌ها و وصول همهٔ چک‌های خرید، ظرف ' . $v( 'return_days' ) . ' روز کاری آن را مسترد کند یا با هماهنگی خریدار در سامانهٔ صیاد عودت دهد.',
			'سپردن چک ضمانت، حق فروشنده در رجوع به سایر اموال خریدار یا مطالبهٔ مبالغی بیش از مبلغ آن را از میان نمی‌برد و چک‌های خرید، مستقل از چک ضمانت قابل وصول‌اند.',
		) );

		$sec[] = array( 'تعهدات خریدار', array(
			'تأمین موجودی کافی در حساب، برای هر چک تا پایان روز کاری پیش از سررسید آن.',
			'خودداری از صدور چک بلامحل، صدور دستور عدم پرداخت خلاف قانون، یا بستن حساب‌هایی که چک‌های خرید یا ضمانت از آن صادر شده است.',
			'اعلام کتبی یا پیامکی هرگونه تغییر نشانی، شمارهٔ همراه، وضعیت پروانهٔ کسب، واگذاری یا تعطیلی فروشگاه، و هرگونه توقف یا ناتوانی در پرداخت، ظرف ۴۸ ساعت.',
			'خریدار اقرار می‌کند همهٔ اطلاعات و مدارکی که وارد کرده درست و متعلق به خود اوست و مسئولیت حقوقی و کیفری هرگونه اطلاعات خلاف واقع با اوست.',
			'خریدار نمی‌تواند حقوق ناشی از این قرارداد یا اعتبار خود را بی‌رضایت کتبی فروشنده، کلاً یا جزئاً به دیگری واگذار کند.',
			'خریدار به فروشنده اجازه می‌دهد در طول قرارداد، وضعیت اعتباری او و چک‌هایش (از جمله رنگ‌بندی سامانهٔ صیاد) را از مراجع و سامانه‌های مجاز استعلام کند.',
		) );

		$late = array(
			'در صورت عدم پرداخت هر مبلغ در سررسید، خریدار افزون بر اصل مبلغ، به پرداخت خسارت تأخیر تأدیه وفق مادهٔ ۵۲۲ قانون آیین دادرسی مدنی، از تاریخ سررسید تا روز پرداخت، ملزم است.',
		);
		if ( (float) $v( 'penalty', '0' ) > 0 ) {
			$late[] = 'فروشنده مخیّر است به‌جای خسارت بند پیشین، به استناد مادهٔ ۲۳۰ قانون مدنی وجه التزام قراردادی معادل ' . $v( 'penalty_txt' ) . ' درصد مبلغ معوق به ازای هر روز تأخیر را مطالبه کند.';
		}
		$late[] = 'همهٔ هزینه‌های دادرسی، اجرایی، واخواست، حق‌الوکالهٔ وکیل (به میزان تعرفهٔ قانونی) و هزینه‌های وصول مطالبات بر عهدهٔ خریدار است.';
		$sec[]  = array( 'خسارت تأخیر و وجه التزام', $late );

		$sec[] = array( 'موارد تخلف و حال شدن دیون', array(
			'در هر یک از موارد زیر، همهٔ دیون مؤجل خریدار به فروشنده حال می‌شود، اعتبار معلق می‌گردد و فروشنده حق دارد مطالبات خود را فوراً مطالبه کند، چک ضمانت را به وصول بگذارد و قرارداد را فسخ کند:',
			'الف) برگشت خوردن یا پرداخت نشدن هر یک از چک‌های خریدار در سررسید؛ ب) تأخیر بیش از هفت روز در پرداخت هر بدهی؛ ج) نارنجی، قهوه‌ای یا قرمز شدن وضعیت اعتباری خریدار در سامانهٔ صیاد؛ د) ابطال یا تعلیق پروانهٔ کسب، تعطیلی بیش از پانزده روز، یا واگذاری فروشگاه؛ هـ) آشکار شدن نادرستی اطلاعات یا مدارک خریدار؛ و) توقف، ورشکستگی، اعسار، حجر یا فوت خریدار؛ ز) نقض هر یک از تعهدات این قرارداد.',
		) );

		$sec[] = array( 'فسخ و خاتمه', array(
			'فروشنده در موارد مادهٔ «موارد تخلف» حق فسخ فوری دارد، و در غیر آن موارد می‌تواند با اعلام پانزده‌روزه، اعطای اعتبار آینده را متوقف کند.',
			'خریدار می‌تواند با تسویهٔ کامل همهٔ بدهی‌ها و اعلام پانزده‌روزه، به قرارداد پایان دهد.',
			'فسخ یا خاتمهٔ قرارداد، تعهدات پرداخت پیشین خریدار و حق فروشنده بر چک ضمانت تا تسویهٔ کامل را از میان نمی‌برد.',
			'جز خیاراتی که در این قرارداد به صراحت آمده، همهٔ خیارات، به‌ویژه خیار غبن به هر درجه، از خریدار اسقاط شد.',
		) );

		$sec[] = array( 'اقامتگاه قانونی و ابلاغ', array(
			'نشانی و شمارهٔ همراه خریدار که در این قرارداد آمده، و حساب کاربری او در سامانهٔ فروشنده، اقامتگاه قانونی او (مادهٔ ۱۰۱۰ قانون مدنی) است. ارسال پیامک به این شماره یا درج پیام در حساب کاربری، ابلاغ قانونی به‌شمار می‌آید.',
			'تغییر نشانی یا شمارهٔ همراه، تا هنگامی که خریدار کتباً یا از راه سامانه به فروشنده اعلام نکرده، در برابر فروشنده نافذ نیست.',
		) );

		$sec[] = array( 'محرمانگی', array(
			'فروشنده اطلاعات خریدار را محرمانه نگه می‌دارد و تنها برای اجرای این قرارداد، وصول مطالبات و پاسخ به مراجع قانونی به کار می‌برد.',
		) );

		$how   = ! empty( $d['otp'] )
			? 'با وارد کردن رمز یک‌بارمصرف ارسال‌شده به شمارهٔ همراه خریدار (' . $v( 'mobile' ) . ') و نوشتن نام و نام خانوادگی او'
			: 'در حساب کاربری اختصاصی خریدار (وابسته به شمارهٔ همراه ' . $v( 'mobile' ) . ')، با تأیید بندهای پذیرش و نوشتن نام و نام خانوادگی او';
		$sec[] = array( 'امضای الکترونیکی و ارزش اثباتی', array(
			'این قرارداد به‌صورت الکترونیکی، ' . $how . '، امضا می‌شود. طرفین به استناد مواد ۶، ۷، ۱۲ و ۱۴ قانون تجارت الکترونیکی توافق کردند که این امضا در حکم امضای دست‌نویس، و نسخهٔ ذخیره‌شده با شناسهٔ قرارداد و اثر انگشت دیجیتال (SHA-256) در سامانهٔ فروشنده، در حکم اصل سند است.',
			'خریدار اقرار می‌کند متن کامل این قرارداد را پیش از امضا خوانده، از همهٔ مفاد آن آگاه است و آن را با اختیار و رضایت کامل پذیرفته است. نسخهٔ قابل چاپ در حساب کاربری خریدار در دسترس است.',
			'خریدار متعهد است هنگام تحویل چک ضمانت، اگر فروشنده بخواهد، نسخهٔ چاپی همین قرارداد را نیز امضا کند؛ امضا نشدن نسخهٔ چاپی از اعتبار امضای الکترونیکی نمی‌کاهد.',
		) );

		if ( '' !== trim( $v( 'extra', '' ) ) ) {
			$sec[] = array( 'شرایط تکمیلی', array_values( array_filter( array_map( 'trim', preg_split( '/\R+/u', $v( 'extra' ) ) ) ) ) );
		}

		$sec[] = array( 'حل اختلاف', array(
			'اختلافات ناشی از این قرارداد نخست با گفت‌وگو و ظرف ده روز حل‌وفصل می‌شود؛ در غیر این صورت، مراجع قضایی صالح شهر ' . $v( 'court_city' ) . ' صالح به رسیدگی‌اند.',
		) );

		$n     = count( $sec ) + 1;
		$sec[] = array( 'نسخ و تاریخ', array(
			'این قرارداد در ' . KP_Jalali::fa( $n ) . ' ماده، با شناسهٔ ' . $v( 'ref' ) . ' و نسخهٔ متن ' . $v( 'version' ) . '، در تاریخ ' . $v( 'date_txt' ) . ' به‌صورت الکترونیکی تنظیم و امضا شد و همهٔ مواد آن برای طرفین لازم‌الاجراست.',
		) );
		return $sec;
	}

	/** Plain text of the contract — what is hashed and frozen. Pure. */
	public static function contract_text( array $d ) {
		$out = array( 'قرارداد اعطای اعتبار خرید و تضمین با چک صیادی' );
		foreach ( self::contract_sections( $d ) as $i => $s ) {
			$out[] = '';
			$out[] = 'مادهٔ ' . KP_Jalali::fa( $i + 1 ) . ' — ' . $s[0];
			$many  = count( $s[1] ) > 1;
			foreach ( $s[1] as $j => $c ) {
				$out[] = ( $many ? KP_Jalali::fa( ( $i + 1 ) . '-' . ( $j + 1 ) ) . '. ' : '' ) . $c;
			}
		}
		return implode( "\n", $out );
	}

	/** HTML rendering of a frozen contract text (escaped; headings by line shape). */
	public static function text_to_html( $text ) {
		$h = '';
		foreach ( explode( "\n", (string) $text ) as $k => $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			if ( 0 === $k ) {
				$h .= '<h4 class="kp-contract__title">' . esc_html( $line ) . '</h4>';
			} elseif ( 0 === strpos( $line, 'مادهٔ ' ) ) {
				$h .= '<h5>' . esc_html( $line ) . '</h5>';
			} else {
				$h .= '<p>' . esc_html( $line ) . '</p>';
			}
		}
		return $h;
	}

	/* ---------- settings & environment ---------- */

	public static function cfg() {
		$s = KP_Settings::all();
		return array(
			'min'   => max( 1, (float) $s['credit_min'] ),
			'step'  => max( 1, (float) $s['credit_step'] ),
			'max'   => max( 0, (float) $s['credit_max'] ),
			'ratio' => max( 1, (float) $s['credit_ratio'] ),
			'today' => current_time( 'Y-m-d' ),
		);
	}

	/** Cheque checkout needs an approved credit? */
	public static function required() {
		return 'required' === KP_Settings::get( 'credit_mode' );
	}

	public static function currency_word() {
		$map  = array( 'IRT' => 'تومان', 'IRR' => 'ریال', 'IRHT' => 'هزار تومان', 'IRHR' => 'هزار ریال' );
		$code = get_woocommerce_currency();
		return isset( $map[ $code ] ) ? $map[ $code ] : html_entity_decode( get_woocommerce_currency_symbol() );
	}

	public static function money( $n ) {
		return KP_Jalali::fa( number_format( (float) $n, 0, '.', '٬' ) ) . ' ' . self::currency_word();
	}

	public static function money_words( $n ) {
		return self::words( $n ) . ' ' . self::currency_word();
	}

	/** Contract blanks for an application (array or row object). */
	public static function contract_data( $a, $signed_at = '' ) {
		$a   = (array) $a;
		$s   = KP_Settings::all();
		$dt  = $signed_at ? new DateTimeImmutable( $signed_at, wp_timezone() ) : new DateTimeImmutable( 'now', wp_timezone() );
		$ratio = rtrim( rtrim( number_format( (float) $a['ratio'], 2, '.', '' ), '0' ), '.' );
		return array(
			'company'         => '' !== $s['company_name'] ? $s['company_name'] : ( '' !== $s['payee_name'] ? $s['payee_name'] : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			'company_nid'     => KP_Jalali::fa( $s['payee_nid'] ),
			'company_reg'     => KP_Jalali::fa( $s['company_reg'] ),
			'company_address' => $s['company_address'],
			'company_phone'   => KP_Jalali::fa( $s['company_phone'] ? $s['company_phone'] : $s['support_phone'] ),
			'site'            => wp_parse_url( home_url(), PHP_URL_HOST ),
			'first'           => $a['first_name'],
			'last'            => $a['last_name'],
			'nid'             => KP_Jalali::fa( $a['national_id'] ),
			'license'         => KP_Jalali::fa( $a['license_no'] ),
			'store'           => isset( $a['store_name'] ) ? $a['store_name'] : '',
			'mobile'          => KP_Jalali::fa( $a['mobile'] ),
			'address'         => KP_Jalali::fa( $a['address'] ),
			'amount_txt'      => self::money( $a['amount'] ),
			'amount_words'    => self::money_words( $a['amount'] ),
			'guarantee_txt'   => self::money( $a['guarantee'] ),
			'guarantee_words' => self::money_words( $a['guarantee'] ),
			'ratio_txt'       => KP_Jalali::fa( $ratio ),
			'g_sayad'         => KP_Jalali::fa( $a['g_sayad'] ),
			'g_bank'          => '' !== (string) $a['g_bank'] ? $a['g_bank'] : '—',
			'g_sheba'         => $a['g_sheba'],
			'g_holder'        => $a['g_holder'],
			'g_holder_nid'    => KP_Jalali::fa( $a['g_holder_nid'] ),
			'g_due_txt'       => KP_Jalali::from_ymd( $a['g_due'] ),
			'term'            => KP_Jalali::fa( (int) $s['credit_term'] ),
			'return_days'     => KP_Jalali::fa( (int) $s['credit_return_days'] ),
			'penalty'         => (float) $s['credit_penalty'],
			'penalty_txt'     => KP_Jalali::fa( (string) (float) $s['credit_penalty'] ),
			'court_city'      => '' !== $s['credit_court_city'] ? $s['credit_court_city'] : 'محل استقرار فروشنده',
			'extra'           => $s['credit_extra_terms'],
			'ref'             => $a['ref'],
			'otp'             => self::otp_enabled(),
			'version'         => KP_Jalali::fa( self::CONTRACT_VERSION ),
			'date_txt'        => KP_Jalali::format( $dt ) . ' ساعت ' . KP_Jalali::fa( $dt->format( 'H:i' ) ),
		);
	}

	/** SMS signing needs a working panel; otherwise the typed name alone signs. */
	public static function otp_enabled() {
		$s = KP_Settings::all();
		return ! empty( $s['credit_otp'] ) && '' !== $s['username'] && '' !== $s['password'] && ( '' !== $s['body_id'] || '' !== $s['from'] || '' !== $s['sms_sign_body'] );
	}

	/* ---------- storage ---------- */

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'kp_credit';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE $t (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			ref varchar(20) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			first_name varchar(80) NOT NULL DEFAULT '',
			last_name varchar(80) NOT NULL DEFAULT '',
			mobile varchar(11) NOT NULL DEFAULT '',
			national_id varchar(10) NOT NULL DEFAULT '',
			license_no varchar(24) NOT NULL DEFAULT '',
			store_name varchar(160) NOT NULL DEFAULT '',
			address text NULL,
			amount decimal(20,2) NOT NULL DEFAULT 0,
			ratio decimal(5,2) NOT NULL DEFAULT 1.50,
			guarantee decimal(20,2) NOT NULL DEFAULT 0,
			g_sayad varchar(16) NOT NULL DEFAULT '',
			g_sheba varchar(26) NOT NULL DEFAULT '',
			g_bank varchar(80) NOT NULL DEFAULT '',
			g_holder varchar(160) NOT NULL DEFAULT '',
			g_holder_nid varchar(11) NOT NULL DEFAULT '',
			g_due date NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			contract longtext NULL,
			contract_hash char(64) NOT NULL DEFAULT '',
			contract_ver varchar(10) NOT NULL DEFAULT '',
			signed_at datetime NULL,
			sign_method varchar(10) NOT NULL DEFAULT '',
			sign_name varchar(160) NOT NULL DEFAULT '',
			sign_ip varchar(45) NOT NULL DEFAULT '',
			sign_ua varchar(255) NOT NULL DEFAULT '',
			history longtext NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY user_id (user_id),
			KEY status (status),
			KEY ref (ref)
		) {$wpdb->get_charset_collate()};" );
		update_option( 'kp_credit_db', self::DB_VERSION );
	}

	public static function maybe_install() {
		if ( get_option( 'kp_credit_db' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) ); // phpcs:ignore
	}

	public static function for_user( $uid ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE user_id = %d ORDER BY id DESC', $uid ) ); // phpcs:ignore
	}

	/** Pending/received file of this colleague, if any. */
	public static function open_for( $uid ) {
		foreach ( self::for_user( $uid ) as $a ) {
			if ( in_array( $a->status, self::open_statuses(), true ) ) {
				return $a;
			}
		}
		return null;
	}

	/** The approved (active) credit of this colleague, if any. */
	public static function active_for( $uid ) {
		$id = (int) get_user_meta( $uid, self::CURRENT, true );
		$a  = $id ? self::get( $id ) : null;
		return $a && 'approved' === $a->status && (int) $a->user_id === (int) $uid ? $a : null;
	}

	public static function query( $status = '', $q = '' ) {
		global $wpdb;
		$where = array( '1=1' );
		$vals  = array();
		if ( $status && isset( self::statuses()[ $status ] ) ) {
			$where[] = 'status = %s';
			$vals[]  = $status;
		}
		if ( '' !== $q ) {
			$like    = '%' . $wpdb->esc_like( $q ) . '%';
			$where[] = '(ref LIKE %s OR last_name LIKE %s OR first_name LIKE %s OR mobile LIKE %s OR national_id LIKE %s OR store_name LIKE %s OR g_sayad LIKE %s)';
			array_push( $vals, $like, $like, $like, $like, $like, $like, $like );
		}
		$sql = 'SELECT * FROM ' . self::table() . ' WHERE ' . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT 500';
		return (array) ( $vals ? $wpdb->get_results( $wpdb->prepare( $sql, $vals ) ) : $wpdb->get_results( $sql ) ); // phpcs:ignore
	}

	public static function counts() {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( 'SELECT status, COUNT(*) n FROM ' . self::table() . ' GROUP BY status' ) as $r ) { // phpcs:ignore
			$out[ $r->status ] = (int) $r->n;
		}
		return $out;
	}

	private static function insert( array $c, $uid ) {
		global $wpdb;
		$now = current_time( 'mysql' );
		$row = array(
			'ref'           => $c['ref'],
			'user_id'       => (int) $uid,
			'first_name'    => sanitize_text_field( $c['first_name'] ),
			'last_name'     => sanitize_text_field( $c['last_name'] ),
			'mobile'        => $c['mobile'],
			'national_id'   => $c['national_id'],
			'license_no'    => sanitize_text_field( $c['license_no'] ),
			'store_name'    => sanitize_text_field( $c['store_name'] ),
			'address'       => sanitize_textarea_field( $c['address'] ),
			'amount'        => (float) $c['amount'],
			'ratio'         => (float) $c['ratio'],
			'guarantee'     => (float) $c['guarantee'],
			'g_sayad'       => $c['g_sayad'],
			'g_sheba'       => $c['g_sheba'],
			'g_bank'        => sanitize_text_field( $c['g_bank'] ),
			'g_holder'      => sanitize_text_field( $c['g_holder'] ),
			'g_holder_nid'  => $c['g_holder_nid'],
			'g_due'         => $c['g_due'],
			'status'        => 'pending',
			'contract'      => $c['contract'],
			'contract_hash' => hash( 'sha256', $c['contract'] ),
			'contract_ver'  => self::CONTRACT_VERSION,
			'signed_at'     => $c['signed_at'],
			'sign_method'   => $c['sign_method'],
			'sign_name'     => sanitize_text_field( $c['sign_name'] ),
			'sign_ip'       => $c['sign_ip'],
			'sign_ua'       => substr( $c['sign_ua'], 0, 255 ),
			'history'       => wp_json_encode( array( array( 's' => 'pending', 't' => $now, 'by' => (int) $uid ) ) ),
			'created_at'    => $now,
			'updated_at'    => $now,
		);
		$wpdb->insert( self::table(), $row ); // phpcs:ignore
		return (int) $wpdb->insert_id;
	}

	public static function set_status( $id, $status, $note = '' ) {
		global $wpdb;
		$a = self::get( $id );
		if ( ! $a || ! isset( self::statuses()[ $status ] ) || $status === $a->status ) {
			return false;
		}
		$now    = current_time( 'mysql' );
		$hist   = json_decode( (string) $a->history, true );
		$hist   = is_array( $hist ) ? $hist : array();
		$hist[] = array( 's' => $status, 't' => $now, 'by' => get_current_user_id(), 'n' => sanitize_text_field( $note ) );
		$wpdb->update( self::table(), array( 'status' => $status, 'history' => wp_json_encode( $hist ), 'updated_at' => $now ), array( 'id' => (int) $id ) ); // phpcs:ignore

		$uid = (int) $a->user_id;
		if ( 'approved' === $status ) {
			// The new contract replaces the previous one; the limit follows the approved amount.
			$prev = self::active_for( $uid );
			if ( $prev && (int) $prev->id !== (int) $id ) {
				self::set_status( $prev->id, 'replaced', 'جایگزین با قرارداد ' . $a->ref );
			}
			update_user_meta( $uid, 'kp_credit_limit', wc_format_decimal( $a->amount ) );
			update_user_meta( $uid, self::CURRENT, (int) $id );
		} elseif ( 'approved' === $a->status && (int) get_user_meta( $uid, self::CURRENT, true ) === (int) $id ) {
			if ( 'replaced' !== $status ) {
				delete_user_meta( $uid, 'kp_credit_limit' );
			}
			delete_user_meta( $uid, self::CURRENT );
		}
		do_action( 'kp_credit_status_changed', (int) $id, $status, $a->status );
		return true;
	}

	/* ---------- hooks ---------- */

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'handle_post' ) );
		add_action( 'wp_ajax_kp_credit_otp', array( __CLASS__, 'ajax_otp' ) );
		add_action( 'wp_ajax_kp_credit_contract', array( __CLASS__, 'view_contract' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 61 );
		add_action( 'admin_post_kp_credit_status', array( __CLASS__, 'handle_status' ) );
		add_action( 'kp_credit_status_changed', array( __CLASS__, 'notify' ), 10, 3 );
	}

	public static function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'tab' => 'credit' ), $args ), wc_get_account_endpoint_url( KP_Account::EP_CHEQUES ) );
	}

	private static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/** Can this user file a new application, and at what minimum amount? */
	public static function eligibility( $uid ) {
		$cfg = self::cfg();
		if ( ! KP_Pricing::is_colleague() ) {
			return array( false, 'خرید اعتباری ویژهٔ همکاران است. نخست درخواست همکاری بدهید.', $cfg['min'] );
		}
		if ( self::open_for( $uid ) ) {
			return array( false, 'یک درخواست باز دارید؛ تا روشن شدن آن، درخواست تازه ممکن نیست.', $cfg['min'] );
		}
		$active = self::active_for( $uid );
		$min    = $active ? (float) $active->amount + $cfg['step'] : $cfg['min'];
		return array( true, '', $min );
	}

	/* ---------- customer: POST handling ---------- */

	public static function handle_post() {
		if ( empty( $_POST['kp_credit_nonce'] ) || ! is_user_logged_in() ) { // phpcs:ignore
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( $_POST['kp_credit_nonce'] ), 'kp_credit' ) ) { // phpcs:ignore
			wc_add_notice( 'نشست منقضی شده است. دوباره بیازمایید.', 'error' );
			return;
		}
		$uid = get_current_user_id();
		$act = isset( $_POST['kp_credit_action'] ) ? sanitize_key( $_POST['kp_credit_action'] ) : ''; // phpcs:ignore

		if ( 'cancel' === $act ) {
			$a = self::get( isset( $_POST['id'] ) ? (int) $_POST['id'] : 0 ); // phpcs:ignore
			if ( $a && (int) $a->user_id === $uid && 'pending' === $a->status ) {
				self::set_status( $a->id, 'cancelled', 'انصراف به دست همکار' );
				wc_add_notice( 'درخواست اعتبار لغو شد.', 'notice' );
			}
			wp_safe_redirect( self::url() );
			exit;
		}
		if ( 'discard' === $act ) {
			delete_user_meta( $uid, self::DRAFT );
			wp_safe_redirect( self::url() );
			exit;
		}

		list( $ok, $why, $min ) = self::eligibility( $uid );
		if ( ! $ok ) {
			wc_add_notice( $why, 'error' );
			wp_safe_redirect( self::url() );
			exit;
		}

		if ( 'review' === $act ) {
			$in  = array();
			$raw = isset( $_POST['kp_credit'] ) && is_array( $_POST['kp_credit'] ) ? wp_unslash( $_POST['kp_credit'] ) : array(); // phpcs:ignore
			foreach ( array( 'first_name', 'last_name', 'mobile', 'national_id', 'license_no', 'store_name', 'amount', 'g_sayad', 'g_sheba', 'g_holder', 'g_holder_nid', 'g_due' ) as $k ) {
				$in[ $k ] = isset( $raw[ $k ] ) ? sanitize_text_field( $raw[ $k ] ) : '';
			}
			$in['address'] = isset( $raw['address'] ) ? sanitize_textarea_field( $raw['address'] ) : '';
			$cfg           = array_merge( self::cfg(), array( 'min' => $min ) );
			list( $errors, $clean ) = self::validate( $in, $cfg );
			if ( $clean['g_sayad'] && KP_Cheques::sayad_in_use( $clean['g_sayad'] ) ) {
				$errors['g_sayad'] = 'این شناسهٔ صیادی پیش‌تر برای چک خرید ثبت شده است؛ چک ضمانت باید برگ جداگانه باشد.';
			}
			$old           = get_user_meta( $uid, self::DRAFT, true );
			$clean['ref']  = is_array( $old ) && ! empty( $old['ref'] ) ? $old['ref'] : 'KPC-' . strtoupper( wp_generate_password( 8, false ) );
			$clean['raw']  = $in;
			$clean['errs'] = $errors;
			update_user_meta( $uid, self::DRAFT, $clean );
			if ( $errors ) {
				wc_add_notice( 'برخی خانه‌ها نیاز به اصلاح دارند.', 'error' );
				wp_safe_redirect( self::url() . '#kp-credit-form' );
				exit;
			}
			wp_safe_redirect( self::url( array( 'step' => 'sign' ) ) );
			exit;
		}

		if ( 'sign' === $act ) {
			$d = get_user_meta( $uid, self::DRAFT, true );
			if ( ! is_array( $d ) || ! empty( $d['errs'] ) || empty( $d['ref'] ) ) {
				wp_safe_redirect( self::url() );
				exit;
			}
			// Re-check the draft against today's rules (settings or eligibility may have changed).
			list( $errors, $clean ) = self::validate( $d['raw'], array_merge( self::cfg(), array( 'min' => $min ) ) );
			$back = self::url( array( 'step' => 'sign' ) );
			if ( $errors ) {
				wc_add_notice( 'مشخصات نیاز به بازبینی دارد.', 'error' );
				wp_safe_redirect( self::url() );
				exit;
			}
			foreach ( array( 'agree_read', 'agree_guarantee', 'agree_esign' ) as $k ) {
				if ( empty( $_POST[ $k ] ) ) { // phpcs:ignore
					wc_add_notice( 'برای امضا، هر سه بند تأیید را بزنید.', 'error' );
					wp_safe_redirect( $back );
					exit;
				}
			}
			$typed = self::normalize_name( isset( $_POST['sign_name'] ) ? sanitize_text_field( wp_unslash( $_POST['sign_name'] ) ) : '' ); // phpcs:ignore
			if ( self::sign_key( $typed ) !== self::sign_key( $clean['first_name'] . ' ' . $clean['last_name'] ) ) {
				wc_add_notice( 'نام و نام خانوادگی را دقیقاً همان‌گونه که در قرارداد آمده بنویسید.', 'error' );
				wp_safe_redirect( $back );
				exit;
			}
			$method = 'name';
			if ( self::otp_enabled() ) {
				$code = preg_replace( '/\D/', '', KP_Auth::normalize_digits( isset( $_POST['sign_code'] ) ? wp_unslash( $_POST['sign_code'] ) : '' ) ); // phpcs:ignore
				$ok   = '' !== $code ? KP_OTP::verify( $clean['mobile'], $code ) : new WP_Error( 'kp', 'کد امضا را وارد کنید.' );
				if ( is_wp_error( $ok ) ) {
					wc_add_notice( $ok->get_error_message(), 'error' );
					wp_safe_redirect( $back );
					exit;
				}
				$method = 'otp';
			}
			$now                  = current_time( 'mysql' );
			$clean['ref']         = $d['ref'];
			$clean['contract']    = self::contract_text( self::contract_data( $clean, $now ) );
			$clean['signed_at']   = $now;
			$clean['sign_method'] = $method;
			$clean['sign_name']   = $typed;
			$clean['sign_ip']     = self::client_ip();
			$clean['sign_ua']     = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
			$id                   = self::insert( $clean, $uid );
			delete_user_meta( $uid, self::DRAFT );
			if ( $id ) {
				self::after_submit( $id );
			}
			wp_safe_redirect( self::url( array( 'kp_signed' => 1 ) ) );
			exit;
		}
	}

	private static function after_submit( $id ) {
		$a = self::get( $id );
		wp_mail(
			get_option( 'admin_email' ),
			'درخواست خرید اعتباری تازه — ' . $a->first_name . ' ' . $a->last_name,
			'همکار ' . $a->first_name . ' ' . $a->last_name . ' (' . $a->mobile . ') درخواست اعتبار ' . wp_strip_all_tags( self::money( $a->amount ) ) . ' داده و قرارداد ' . $a->ref . ' را امضا کرده است.' . "\n" .
			'چک ضمانت: ' . wp_strip_all_tags( self::money( $a->guarantee ) ) . ' — صیادی ' . $a->g_sayad . ' — ' . $a->g_bank . "\n\n" .
			admin_url( 'admin.php?page=' . self::PAGE . '&id=' . (int) $id )
		);
		$s = KP_Settings::all();
		if ( '' !== (string) $s['sms_credit_text'] ) {
			KP_SMS::notify( $a->mobile, $s['sms_credit_body'], array( self::status_label( 'pending' ), wp_strip_all_tags( self::money( $a->amount ) ) ), self::fill( $s['sms_credit_text'], $a, 'pending' ) );
		}
	}

	/** OTP for signing goes to the mobile written in the contract. */
	public static function ajax_otp() {
		check_ajax_referer( 'kp_credit', 'nonce' );
		$uid = get_current_user_id();
		$d   = get_user_meta( $uid, self::DRAFT, true );
		if ( ! $uid || ! is_array( $d ) || empty( $d['mobile'] ) || ! empty( $d['errs'] ) ) {
			wp_send_json_error( array( 'message' => 'نخست مشخصات را ثبت کنید.' ) );
		}
		if ( ! self::otp_enabled() ) {
			wp_send_json_error( array( 'message' => 'امضای پیامکی فعال نیست.' ) );
		}
		$wait = (int) KP_Settings::get( 'resend' );
		$rl   = 'kp_crl_' . $uid;
		if ( get_transient( $rl ) ) {
			wp_send_json_error( array( 'message' => 'کد تازه فرستاده شده است. کمی صبر کنید.', 'wait' => $wait ) );
		}
		$cnt = (int) get_transient( 'kp_crc_' . $uid );
		if ( $cnt >= 6 ) {
			wp_send_json_error( array( 'message' => 'درخواست‌های بیش از حد. یک ساعت دیگر بیازمایید.' ) );
		}
		$code = KP_OTP::create( $d['mobile'] );
		$s    = KP_Settings::all();
		$text = strtr( (string) $s['sms_sign_text'], array( '{code}' => $code, '{ref}' => $d['ref'] ) );
		if ( '' !== $s['sms_sign_body'] ) {
			$sent = KP_SMS::notify( $d['mobile'], $s['sms_sign_body'], array( $code ), $text );
		} elseif ( '' !== $s['from'] ) {
			$sent = KP_SMS::notify( $d['mobile'], '', array(), $text );
		} else {
			$sent = KP_SMS::send_otp( $d['mobile'], $code );
		}
		if ( is_wp_error( $sent ) ) {
			KP_OTP::discard( $d['mobile'] );
			wp_send_json_error( array( 'message' => 'ارسال پیامک ناموفق بود. چند دقیقهٔ دیگر بیازمایید.' ) );
		}
		set_transient( $rl, 1, $wait );
		set_transient( 'kp_crc_' . $uid, $cnt + 1, HOUR_IN_SECONDS );
		wp_send_json_success( array( 'wait' => $wait, 'mobile' => substr( $d['mobile'], 0, 4 ) . '•••' . substr( $d['mobile'], -4 ) ) );
	}

	/* ---------- customer: views ---------- */

	public static function tabs( $current ) {
		$base = wc_get_account_endpoint_url( KP_Account::EP_CHEQUES );
		$tabs = array( 'cheques' => array( '🧾', 'چک‌های من', $base ), 'credit' => array( '💳', 'خرید اعتباری', self::url() ) );
		echo '<nav class="kp-tabs" role="tablist" aria-label="چک و اعتبار">';
		foreach ( $tabs as $k => $t ) {
			$on = $k === $current;
			echo '<a role="tab" aria-selected="' . ( $on ? 'true' : 'false' ) . '" class="kp-tabs__item' . ( $on ? ' is-active' : '' ) . '" href="' . esc_url( $t[2] ) . '"><span aria-hidden="true">' . esc_html( $t[0] ) . '</span> ' . esc_html( $t[1] ) . '</a>';
		}
		echo '</nav>';
	}

	public static function is_tab() {
		return isset( $_GET['tab'] ) && 'credit' === $_GET['tab']; // phpcs:ignore
	}

	public static function page() {
		$uid = get_current_user_id();
		echo '<div class="kp-acc kp-credit">';
		self::tabs( 'credit' );
		if ( isset( $_GET['kp_signed'] ) ) { // phpcs:ignore
			echo '<div class="kp-alert kp-alert--ok">✓ قرارداد امضا و درخواست شما ثبت شد. اکنون چک ضمانت را در سامانهٔ صیاد به نام فروشنده ثبت کنید و اصل آن را تحویل دهید.</div>';
		}
		if ( ! KP_Pricing::is_colleague() ) {
			echo '<section class="kp-card kp-credit-intro"><h3>خرید اعتباری ویژهٔ همکاران</h3><p class="kp-muted">پس از تأیید همکاری، می‌توانید با سپردن چک ضمانت، اعتبار خرید چکی بگیرید.</p>';
			echo '<a class="kp-btn-primary" href="' . esc_url( wc_get_account_endpoint_url( 'dashboard' ) ) . '">درخواست همکاری</a></section></div>';
			return;
		}
		$open   = self::open_for( $uid );
		$active = self::active_for( $uid );
		$step   = isset( $_GET['step'] ) ? sanitize_key( $_GET['step'] ) : ''; // phpcs:ignore
		$draft  = get_user_meta( $uid, self::DRAFT, true );

		if ( $open ) {
			self::status_view( $open );
		} else {
			if ( $active ) {
				self::active_view( $active );
			}
			if ( 'sign' === $step && is_array( $draft ) && empty( $draft['errs'] ) ) {
				self::sign_view( $draft );
			} else {
				self::form_view( $draft, $active );
			}
		}
		self::history_view( $uid, $open ? $open->id : ( $active ? $active->id : 0 ) );
		echo '</div>';
	}

	private static function stepper( $at ) {
		$steps = array( 'مشخصات و مبلغ', 'قرارداد و امضا', 'تحویل چک ضمانت', 'فعال شدن اعتبار' );
		echo '<ol class="kp-steps kp-steps--credit">';
		foreach ( $steps as $i => $label ) {
			echo '<li class="' . ( $i < $at ? 'is-done' : ( $i === $at ? 'is-current' : '' ) ) . '"><span>' . esc_html( $label ) . '</span></li>';
		}
		echo '</ol>';
	}

	private static function payee_box() {
		$s = KP_Settings::all();
		if ( '' === $s['payee_name'] && '' === $s['payee_nid'] ) {
			return;
		}
		echo '<div class="kp-payee"><p class="kp-payee__title">چک ضمانت را در اپ بانک (سامانهٔ صیاد) به این گیرنده <b>ثبت</b> کنید:</p>';
		if ( '' !== $s['payee_name'] ) {
			echo '<div class="kp-copy"><span>نام گیرنده:</span> <b>' . esc_html( $s['payee_name'] ) . '</b> <button type="button" class="kp-copy__btn" data-copy="' . esc_attr( $s['payee_name'] ) . '">کپی</button></div>';
		}
		if ( '' !== $s['payee_nid'] ) {
			echo '<div class="kp-copy"><span>شناسهٔ ملی:</span> <b dir="ltr">' . esc_html( $s['payee_nid'] ) . '</b> <button type="button" class="kp-copy__btn" data-copy="' . esc_attr( $s['payee_nid'] ) . '">کپی</button></div>';
		}
		echo '</div>';
	}

	private static function doc_url( $a ) {
		return add_query_arg( array( 'action' => 'kp_credit_contract', 'id' => (int) $a->id, 'nonce' => wp_create_nonce( 'kp_credit_doc_' . $a->id ) ), admin_url( 'admin-ajax.php' ) );
	}

	private static function status_view( $a ) {
		$at = 'received' === $a->status ? 3 : 2;
		?>
		<section class="kp-card kp-credit-status">
			<div class="kp-card__head"><h3>درخواست اعتبار <?php echo esc_html( self::money( $a->amount ) ); ?></h3><span class="kp-badge kp-badge--<?php echo esc_attr( $a->status ); ?>"><?php echo esc_html( self::status_label( $a->status ) ); ?></span></div>
			<?php self::stepper( $at ); ?>
			<div class="kp-credit-guarantee">
				<div class="kp-credit-guarantee__amount"><small>چک ضمانت (<?php echo esc_html( KP_Jalali::fa( rtrim( rtrim( number_format( (float) $a->ratio, 2 ), '0' ), '.' ) ) ); ?> برابر اعتبار)</small><b><?php echo esc_html( self::money( $a->guarantee ) ); ?></b><small><?php echo esc_html( self::money_words( $a->guarantee ) ); ?></small></div>
				<dl class="kp-dl">
					<div><dt>شناسهٔ صیادی</dt><dd dir="ltr"><?php echo esc_html( $a->g_sayad ); ?></dd></div>
					<div><dt>بانک</dt><dd><?php echo esc_html( $a->g_bank ? $a->g_bank : '—' ); ?></dd></div>
					<div><dt>تاریخ چک</dt><dd><?php echo esc_html( KP_Jalali::from_ymd( $a->g_due ) ); ?></dd></div>
					<div><dt>صاحب حساب</dt><dd><?php echo esc_html( $a->g_holder ); ?></dd></div>
				</dl>
			</div>
			<?php if ( 'pending' === $a->status ) : ?>
				<?php self::payee_box(); ?>
				<ol class="kp-todo">
					<li>چک را با همان مبلغ، تاریخ و شناسهٔ صیادی بالا در اپ بانک <b>ثبت</b> و به نام گیرنده صادر کنید.</li>
					<li>اصل برگ چک را به همراه کارت ملی و تصویر جواز کسب به نمایندهٔ فروش یا دفتر ما تحویل دهید.</li>
					<li>پس از تأیید چک در سامانهٔ صیاد، اعتبار شما فعال و با پیامک اطلاع داده می‌شود.</li>
				</ol>
			<?php else : ?>
				<p class="kp-alert kp-alert--ok">چک ضمانت دریافت شد. پس از بررسی و تأیید در سامانهٔ صیاد، اعتبار فعال می‌شود.</p>
			<?php endif; ?>
			<div class="kp-credit-actions">
				<a class="kp-btn-ghost" href="<?php echo esc_url( self::doc_url( $a ) ); ?>" target="_blank" rel="noopener">📄 مشاهده و چاپ قرارداد</a>
				<?php if ( 'pending' === $a->status ) : ?>
					<form method="post" onsubmit="return confirm('درخواست اعتبار لغو شود؟');">
						<?php wp_nonce_field( 'kp_credit', 'kp_credit_nonce' ); ?>
						<input type="hidden" name="kp_credit_action" value="cancel"><input type="hidden" name="id" value="<?php echo (int) $a->id; ?>">
						<button type="submit" class="kp-link kp-link--danger">انصراف از درخواست</button>
					</form>
				<?php endif; ?>
			</div>
		</section>
		<?php
	}

	private static function active_view( $a ) {
		$used = KP_Cheques::credit_used( $a->user_id );
		$lim  = (float) $a->amount;
		$pct  = $lim > 0 ? min( 100, (int) round( 100 * $used / $lim ) ) : 0;
		?>
		<section class="kp-credit-card">
			<div class="kp-credit-card__top">
				<span class="kp-credit-card__label">اعتبار خرید فعال</span>
				<span class="kp-credit-card__ref" dir="ltr"><?php echo esc_html( $a->ref ); ?></span>
			</div>
			<b class="kp-credit-card__left"><?php echo esc_html( self::money( max( 0, $lim - $used ) ) ); ?></b>
			<span class="kp-credit-card__sub">باقی‌مانده از سقف <?php echo esc_html( self::money( $lim ) ); ?></span>
			<div class="kp-bar kp-bar--light"><span style="width:<?php echo (int) $pct; ?>%"></span></div>
			<div class="kp-credit-card__foot">
				<span>در گردش: <?php echo esc_html( self::money( $used ) ); ?></span>
				<a href="<?php echo esc_url( self::doc_url( $a ) ); ?>" target="_blank" rel="noopener">📄 قرارداد</a>
			</div>
		</section>
		<?php
	}

	private static function form_view( $draft, $active ) {
		$uid   = get_current_user_id();
		$user  = wp_get_current_user();
		$store = KP_Account::store( $uid );
		$cfg   = self::cfg();
		list( , , $min ) = self::eligibility( $uid );
		$raw   = is_array( $draft ) && ! empty( $draft['raw'] ) ? $draft['raw'] : array();
		$errs  = is_array( $draft ) && ! empty( $draft['errs'] ) ? $draft['errs'] : array();
		$last  = $active ? $active : null;
		$val   = function ( $k, $fallback = '' ) use ( $raw, $last ) {
			if ( isset( $raw[ $k ] ) && '' !== $raw[ $k ] ) {
				return $raw[ $k ];
			}
			return $last && isset( $last->$k ) && 'amount' !== $k && 0 !== strpos( $k, 'g_' ) ? $last->$k : $fallback;
		};
		$amount = max( $min, (float) preg_replace( '/[^0-9.]/', '', KP_Auth::normalize_digits( (string) $val( 'amount', $min ) ) ) );
		$f      = function ( $k, $label, $attrs = '', $help = '', $fallback = '' ) use ( $val, $errs ) {
			$bad = isset( $errs[ $k ] );
			echo '<p class="kp-f' . ( $bad ? ' is-bad' : '' ) . '"><label for="kp-cr-' . esc_attr( $k ) . '">' . wp_kses_post( $label ) . '</label>';
			echo '<input id="kp-cr-' . esc_attr( $k ) . '" name="kp_credit[' . esc_attr( $k ) . ']" value="' . esc_attr( $val( $k, $fallback ) ) . '" ' . $attrs . ( $bad ? ' aria-invalid="true"' : '' ) . '>'; // phpcs:ignore
			echo '<span class="kp-f__msg" aria-live="polite">' . esc_html( $bad ? $errs[ $k ] : $help ) . '</span></p>';
		};
		?>
		<section class="kp-card kp-credit-intro">
			<div class="kp-credit-intro__text">
				<h3><?php echo $active ? 'درخواست افزایش اعتبار' : 'خرید اعتباری با چک — بدون پیش‌پرداخت'; ?></h3>
				<p class="kp-muted">با سپردن یک چک ضمانت به ارزش <b><?php echo esc_html( KP_Jalali::fa( rtrim( rtrim( number_format( $cfg['ratio'], 2 ), '0' ), '.' ) ) ); ?> برابر</b> اعتبار، تا سقف تعیین‌شده کالا بخرید و با چک مدت‌دار تسویه کنید. با وصول هر چک، اعتبار شما دوباره آزاد می‌شود.</p>
			</div>
			<?php self::stepper( 0 ); ?>
		</section>

		<form method="post" class="kp-form kp-credit-form" id="kp-credit-form" novalidate>
			<?php wp_nonce_field( 'kp_credit', 'kp_credit_nonce' ); ?>
			<input type="hidden" name="kp_credit_action" value="review">

			<fieldset class="kp-amount" data-min="<?php echo esc_attr( $min ); ?>" data-step="<?php echo esc_attr( $cfg['step'] ); ?>" data-max="<?php echo esc_attr( $cfg['max'] ); ?>" data-ratio="<?php echo esc_attr( $cfg['ratio'] ); ?>">
				<legend>۱. مبلغ اعتبار</legend>
				<div class="kp-amount__row">
					<button type="button" class="kp-amount__btn" data-delta="1" aria-label="افزایش مبلغ">+</button>
					<div class="kp-amount__field<?php echo isset( $errs['amount'] ) ? ' is-bad' : ''; ?>">
						<input id="kp-cr-amount" name="kp_credit[amount]" inputmode="numeric" dir="ltr" value="<?php echo esc_attr( number_format( $amount, 0, '.', ',' ) ); ?>" aria-describedby="kp-amount-words">
						<span class="kp-amount__cur"><?php echo esc_html( self::currency_word() ); ?></span>
					</div>
					<button type="button" class="kp-amount__btn" data-delta="-1" aria-label="کاهش مبلغ">−</button>
				</div>
				<p class="kp-amount__words" id="kp-amount-words"><?php echo esc_html( self::money_words( $amount ) ); ?></p>
				<?php if ( isset( $errs['amount'] ) ) : ?><p class="kp-f__msg"><?php echo esc_html( $errs['amount'] ); ?></p><?php endif; ?>
				<div class="kp-amount__chips" role="group" aria-label="مبلغ‌های پیشنهادی">
					<?php foreach ( array( 1, 2, 3, 5, 10 ) as $m ) : $v = $min * $m; if ( $cfg['max'] > 0 && $v > $cfg['max'] ) { continue; } ?>
						<button type="button" class="kp-chip-btn" data-value="<?php echo esc_attr( $v ); ?>"><?php echo esc_html( self::short_money( $v ) ); ?></button>
					<?php endforeach; ?>
				</div>
				<div class="kp-amount__summary">
					<div><small>سقف اعتبار</small><b data-out="amount"><?php echo esc_html( self::money( $amount ) ); ?></b></div>
					<div class="kp-amount__eq" aria-hidden="true">×<?php echo esc_html( KP_Jalali::fa( rtrim( rtrim( number_format( $cfg['ratio'], 2 ), '0' ), '.' ) ) ); ?></div>
					<div class="is-guarantee"><small>مبلغ چک ضمانت</small><b data-out="guarantee"><?php echo esc_html( self::money( self::guarantee_for( $amount, $cfg['ratio'] ) ) ); ?></b></div>
				</div>
				<p class="kp-muted">کمترین مبلغ <?php echo esc_html( self::money( $min ) ); ?><?php echo $cfg['max'] > 0 ? ' و بیشترین ' . esc_html( self::money( $cfg['max'] ) ) : ''; ?> است. مبلغ را با دکمه‌ها یا نوشتن تغییر دهید.</p>
			</fieldset>

			<fieldset>
				<legend>۲. مشخصات متقاضی</legend>
				<div class="kp-grid">
					<?php
					$f( 'first_name', 'نام <span class="required">*</span>', 'required autocomplete="given-name"', '', $user->first_name );
					$f( 'last_name', 'نام خانوادگی <span class="required">*</span>', 'required autocomplete="family-name"', '', $user->last_name );
					$f( 'mobile', 'شمارهٔ همراه <span class="required">*</span>', 'required inputmode="tel" dir="ltr" maxlength="14" autocomplete="tel" data-v="mobile"', 'کد امضای قرارداد به این شماره فرستاده می‌شود.', get_user_meta( $uid, 'kp_mobile', true ) );
					$f( 'national_id', 'کد ملی <span class="required">*</span>', 'required inputmode="numeric" dir="ltr" maxlength="10" data-v="nid10"', '', $store['nid'] && 10 === strlen( $store['nid'] ) ? $store['nid'] : '' );
					$f( 'license_no', 'شمارهٔ جواز کسب <span class="required">*</span>', 'required dir="ltr" maxlength="24" data-v="license"', 'شمارهٔ پروانهٔ کسب یا شناسهٔ صنفی', '' );
					$f( 'store_name', 'نام فروشگاه', 'autocomplete="organization"', '', $store['name'] );
					?>
					<p class="kp-f kp-grid__full<?php echo isset( $errs['address'] ) ? ' is-bad' : ''; ?>"><label for="kp-cr-address">نشانی کامل فروشگاه <span class="required">*</span></label>
						<textarea id="kp-cr-address" name="kp_credit[address]" rows="2" required><?php echo esc_textarea( $val( 'address', trim( $store['city'] . ' ' . $store['address'] ) ) ); ?></textarea>
						<span class="kp-f__msg"><?php echo esc_html( isset( $errs['address'] ) ? $errs['address'] : 'اقامتگاه قانونی شما در قرارداد؛ ابلاغ‌ها به این نشانی و شمارهٔ همراه انجام می‌شود.' ); ?></span></p>
				</div>
			</fieldset>

			<fieldset class="kp-credit-gcheque">
				<legend>۳. مشخصات چک ضمانت</legend>
				<p class="kp-muted">چک صیادی به مبلغ <b data-out="guarantee"><?php echo esc_html( self::money( self::guarantee_for( $amount, $cfg['ratio'] ) ) ); ?></b> در وجه فروشنده. می‌تواند از حساب خودتان یا یک ضامن باشد.</p>
				<div class="kp-grid">
					<?php
					$f( 'g_sayad', 'شناسهٔ صیادی (۱۶ رقم) <span class="required">*</span>', 'required inputmode="numeric" dir="ltr" maxlength="20" placeholder="1234 5678 9012 3456" data-v="sayad"', 'گوشهٔ بالای برگ چک چاپ شده است.' );
					$f( 'g_sheba', 'شمارهٔ شبای حساب <span class="required">*</span>', 'required dir="ltr" maxlength="34" placeholder="IR..." data-v="sheba"', 'بانک خودکار شناخته می‌شود.' );
					$f( 'g_holder', 'نام صاحب حساب <span class="required">*</span>', 'required' );
					$f( 'g_holder_nid', 'کد ملی / شناسهٔ ملی صاحب حساب <span class="required">*</span>', 'required inputmode="numeric" dir="ltr" maxlength="11" data-v="nid"' );
					$f( 'g_due', 'تاریخ چک (شمسی) <span class="required">*</span>', 'required dir="ltr" maxlength="10" placeholder="1405/12/29" data-v="jdate"', 'پیشنهاد: تاریخ پایان مدت قرارداد', '' );
					?>
				</div>
			</fieldset>

			<div class="kp-credit-submit">
				<button type="submit" class="kp-btn-primary kp-btn-lg">ادامه: مطالعهٔ قرارداد و امضا ←</button>
				<span class="kp-muted">پیش از امضا، متن کامل قرارداد با مشخصات شما نمایش داده می‌شود.</span>
			</div>
		</form>
		<?php
	}

	/** Compact label for chips: 100000000 → «۱۰۰ میلیون». */
	private static function short_money( $v ) {
		$v = (float) $v;
		if ( $v >= 1e9 ) {
			return KP_Jalali::fa( rtrim( rtrim( number_format( $v / 1e9, 2 ), '0' ), '.' ) ) . ' میلیارد';
		}
		if ( $v >= 1e6 ) {
			return KP_Jalali::fa( rtrim( rtrim( number_format( $v / 1e6, 1 ), '0' ), '.' ) ) . ' میلیون';
		}
		return KP_Jalali::fa( number_format( $v, 0, '.', '٬' ) );
	}

	private static function sign_view( array $d ) {
		$text = self::contract_text( self::contract_data( $d ) );
		$otp  = self::otp_enabled();
		$name = $d['first_name'] . ' ' . $d['last_name'];
		?>
		<section class="kp-card kp-credit-sign">
			<?php self::stepper( 1 ); ?>
			<div class="kp-credit-sign__summary">
				<div><small>سقف اعتبار</small><b><?php echo esc_html( self::money( $d['amount'] ) ); ?></b></div>
				<div><small>چک ضمانت</small><b><?php echo esc_html( self::money( $d['guarantee'] ) ); ?></b></div>
				<div><small>شناسهٔ قرارداد</small><b dir="ltr"><?php echo esc_html( $d['ref'] ); ?></b></div>
			</div>
			<div class="kp-contract" tabindex="0" role="document" aria-label="متن قرارداد">
				<?php echo self::text_to_html( $text ); // phpcs:ignore -- escaped inside ?>
			</div>
			<p class="kp-contract__hint" aria-live="polite">⬇ برای فعال شدن امضا، متن قرارداد را تا انتها بخوانید.</p>

			<form method="post" class="kp-sign" data-otp="<?php echo $otp ? '1' : '0'; ?>">
				<?php wp_nonce_field( 'kp_credit', 'kp_credit_nonce' ); ?>
				<input type="hidden" name="kp_credit_action" value="sign">
				<fieldset class="kp-sign__checks" disabled>
					<label class="kp-check"><input type="checkbox" name="agree_read" value="1" required> <span>متن کامل قرارداد را خواندم، مفاد آن را فهمیدم و با اختیار کامل می‌پذیرم.</span></label>
					<label class="kp-check"><input type="checkbox" name="agree_guarantee" value="1" required> <span>متعهدم چک ضمانت به مبلغ <b><?php echo esc_html( self::money( $d['guarantee'] ) ); ?></b> را در سامانهٔ صیاد به نام فروشنده ثبت و اصل آن را تحویل دهم و می‌دانم در صورت تخلف، این چک به وصول گذاشته می‌شود.</span></label>
					<label class="kp-check"><input type="checkbox" name="agree_esign" value="1" required> <span>می‌پذیرم که امضای الکترونیکی من در حکم امضای دست‌نویس و نسخهٔ ذخیره‌شده در حکم اصل قرارداد است.</span></label>
					<div class="kp-grid">
						<p class="kp-f"><label for="kp-sign-name">امضا: نام و نام خانوادگی را بنویسید</label>
							<input id="kp-sign-name" name="sign_name" required autocomplete="off" placeholder="<?php echo esc_attr( $name ); ?>" data-expect="<?php echo esc_attr( self::sign_key( $name ) ); ?>">
							<span class="kp-f__msg"></span></p>
						<?php if ( $otp ) : ?>
							<p class="kp-f kp-otp"><label for="kp-sign-code">کد امضا (پیامک به <?php echo esc_html( KP_Jalali::fa( substr( $d['mobile'], 0, 4 ) . '•••' . substr( $d['mobile'], -4 ) ) ); ?>)</label>
								<span class="kp-otp__row"><input id="kp-sign-code" name="sign_code" inputmode="numeric" dir="ltr" maxlength="8" autocomplete="one-time-code" required>
								<button type="button" class="kp-btn-ghost kp-otp__send">ارسال کد</button></span>
								<span class="kp-f__msg" aria-live="polite"></span></p>
						<?php endif; ?>
					</div>
				</fieldset>
				<div class="kp-credit-submit">
					<button type="submit" class="kp-btn-primary kp-btn-lg" disabled>✍️ امضا و ثبت درخواست</button>
					<button type="button" class="kp-btn-ghost kp-print">🖨 چاپ پیش‌نویس</button>
				</div>
			</form>
			<p class="kp-credit-back"><a class="kp-link" href="<?php echo esc_url( self::url() ); ?>">→ بازگشت و ویرایش مشخصات</a></p>
		</section>
		<?php
	}

	private static function history_view( $uid, $skip ) {
		$rows = array_filter( self::for_user( $uid ), function ( $a ) use ( $skip ) { return (int) $a->id !== (int) $skip; } );
		if ( ! $rows ) {
			return;
		}
		echo '<details class="kp-history"><summary>سابقهٔ قراردادهای اعتبار (' . esc_html( KP_Jalali::fa( count( $rows ) ) ) . ')</summary><ul class="kp-credit-history">';
		foreach ( $rows as $a ) {
			echo '<li><span>' . esc_html( KP_Jalali::from_ymd( substr( $a->created_at, 0, 10 ) ) ) . '</span><b>' . esc_html( self::money( $a->amount ) ) . '</b><span class="kp-badge kp-badge--' . esc_attr( $a->status ) . '">' . esc_html( self::status_label( $a->status ) ) . '</span><a href="' . esc_url( self::doc_url( $a ) ) . '" target="_blank" rel="noopener">قرارداد</a></li>';
		}
		echo '</ul></details>';
	}

	/** Dashboard card: active credit bar, open file, or an invitation. */
	public static function dashboard_card( $uid ) {
		if ( ! KP_Pricing::is_colleague() ) {
			return;
		}
		$open   = self::open_for( $uid );
		$active = self::active_for( $uid );
		$limit  = KP_Cheques::credit_limit( $uid );
		if ( $open ) {
			echo '<div class="kp-alert kp-alert--warn">💳 درخواست اعتبار ' . esc_html( self::money( $open->amount ) ) . ': <b>' . esc_html( self::status_label( $open->status ) ) . '</b>. <a href="' . esc_url( self::url() ) . '">مشاهده و راهنمای تحویل چک ضمانت</a></div>';
		}
		if ( $limit > 0 ) {
			$used = KP_Cheques::credit_used( $uid );
			$cp   = min( 100, (int) round( 100 * $used / $limit ) );
			echo '<section class="kp-card"><div class="kp-card__head"><h3>💳 اعتبار خرید با چک</h3><span>' . wp_kses_post( wc_price( max( 0, $limit - $used ) ) ) . ' باقی‌مانده</span></div>';
			echo '<div class="kp-bar kp-bar--' . ( $cp >= 90 ? 'danger' : ( $cp >= 70 ? 'warn' : 'ok' ) ) . '"><span style="width:' . (int) $cp . '%"></span></div>';
			echo '<p class="kp-muted">در گردش ' . wp_kses_post( wc_price( $used ) ) . ' از سقف ' . wp_kses_post( wc_price( $limit ) ) . ' — با وصول هر چک، اعتبار شما آزاد می‌شود.' . ( ! $open ? ' <a href="' . esc_url( self::url() ) . '">' . ( $active ? 'افزایش اعتبار' : 'خرید اعتباری' ) . '</a>' : '' ) . '</p></section>';
		} elseif ( ! $open ) {
			$cfg = self::cfg();
			echo '<section class="kp-card kp-credit-cta"><div><h3>💳 خرید اعتباری — تا ' . esc_html( self::short_money( $cfg['min'] ) ) . ' ' . esc_html( self::currency_word() ) . ' و بیشتر</h3><p class="kp-muted">با یک چک ضمانت، بدون پیش‌پرداخت بخرید و با چک مدت‌دار تسویه کنید.</p></div><a class="kp-btn-primary" href="' . esc_url( self::url() ) . '">درخواست اعتبار</a></section>';
		}
	}

	/** Checkout cheque box: credit status and a way to get / raise credit. */
	public static function checkout_notice( $total ) {
		$uid    = get_current_user_id();
		$active = self::active_for( $uid );
		$open   = self::open_for( $uid );
		$left   = KP_Cheques::credit_left( $uid );
		if ( self::required() && ! $active ) {
			echo '<div class="kp-alert kp-alert--warn">💳 تسویه با چک نیاز به <b>اعتبار خرید تأییدشده</b> دارد. ' . ( $open ? 'درخواست شما در حال بررسی است.' : '<a href="' . esc_url( self::url() ) . '" target="_blank" rel="noopener">درخواست خرید اعتباری</a>' ) . '</div>';
			return;
		}
		if ( null !== $left && $left < $total && ! $open ) {
			echo '<div class="kp-alert kp-alert--warn">اعتبار باقی‌ماندهٔ شما برای این سپارش کافی نیست. <a href="' . esc_url( self::url() ) . '" target="_blank" rel="noopener">درخواست افزایش اعتبار</a></div>';
		}
	}

	/* ---------- contract document ---------- */

	public static function view_contract() {
		$id = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0; // phpcs:ignore
		if ( ! wp_verify_nonce( isset( $_GET['nonce'] ) ? sanitize_key( $_GET['nonce'] ) : '', 'kp_credit_doc_' . $id ) ) { // phpcs:ignore
			wp_die( 'پیوند نامعتبر است.', '', array( 'response' => 403 ) );
		}
		$a = self::get( $id );
		if ( ! $a || ( (int) $a->user_id !== get_current_user_id() && ! current_user_can( 'manage_woocommerce' ) ) ) {
			wp_die( 'دسترسی ندارید.', '', array( 'response' => 403 ) );
		}
		$intact = hash_equals( (string) $a->contract_hash, hash( 'sha256', (string) $a->contract ) );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		?>
<!doctype html>
<html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>قرارداد <?php echo esc_html( $a->ref ); ?></title>
<style>
body{font-family:Vazirmatn,IRANSans,Tahoma,sans-serif;background:#f3f4f6;color:#111827;margin:0;line-height:2}
.doc{max-width:820px;margin:24px auto;background:#fff;padding:40px 48px;border-radius:12px;box-shadow:0 4px 24px rgba(0,0,0,.06)}
.kp-contract__title{text-align:center;font-size:20px;margin:0 0 20px}
h5{font-size:15px;margin:22px 0 6px;border-bottom:1px solid #e5e7eb;padding-bottom:4px}
p{margin:0 0 6px;text-align:justify;font-size:14px}
.meta{margin-top:28px;padding:14px 16px;border:1px dashed #9ca3af;border-radius:10px;font-size:12.5px;background:#fafafa}
.meta dl{display:grid;grid-template-columns:max-content 1fr;gap:4px 14px;margin:0}.meta dt{color:#6b7280}.meta dd{margin:0;word-break:break-all}
.sign{display:grid;grid-template-columns:1fr 1fr;gap:24px;margin-top:32px}.sign div{border-top:1px solid #111;padding-top:6px;text-align:center;font-size:13px;min-height:70px}
.ok{color:#15803d}.bad{color:#b91c1c}.bar{max-width:820px;margin:16px auto 0;text-align:left}
.bar button{font:inherit;padding:8px 18px;border-radius:8px;border:0;background:#1b5e20;color:#fff;cursor:pointer}
@media print{body{background:#fff}.doc{box-shadow:none;margin:0;padding:0;max-width:none}.bar{display:none}}
</style></head><body>
<div class="bar"><button onclick="window.print()">🖨 چاپ / ذخیره PDF</button></div>
<main class="doc">
<?php echo self::text_to_html( $a->contract ); // phpcs:ignore -- escaped inside ?>
<section class="meta"><dl>
<dt>شناسهٔ قرارداد</dt><dd dir="ltr"><?php echo esc_html( $a->ref ); ?></dd>
<dt>وضعیت</dt><dd><?php echo esc_html( self::status_label( $a->status ) ); ?></dd>
<dt>امضای الکترونیکی</dt><dd><?php echo esc_html( $a->sign_name ); ?> — <?php echo 'otp' === $a->sign_method ? 'رمز یک‌بارمصرف پیامکی به ' . esc_html( $a->mobile ) : 'درج نام'; ?></dd>
<dt>زمان امضا</dt><dd><?php echo esc_html( $a->signed_at ? KP_Jalali::from_ymd( substr( $a->signed_at, 0, 10 ) ) . ' ' . KP_Jalali::fa( substr( $a->signed_at, 11, 5 ) ) : '—' ); ?></dd>
<?php if ( current_user_can( 'manage_woocommerce' ) ) : ?><dt>IP</dt><dd dir="ltr"><?php echo esc_html( $a->sign_ip ); ?></dd><?php endif; ?>
<dt>اثر انگشت SHA-256</dt><dd dir="ltr"><?php echo esc_html( $a->contract_hash ); ?></dd>
<dt>یکپارچگی متن</dt><dd class="<?php echo $intact ? 'ok' : 'bad'; ?>"><?php echo $intact ? '✓ متن پس از امضا تغییر نکرده است' : '✗ متن با اثر انگشت هم‌خوان نیست'; ?></dd>
</dl></section>
<div class="sign"><div>مهر و امضای فروشنده</div><div>امضا و اثر انگشت خریدار<br><small><?php echo esc_html( $a->first_name . ' ' . $a->last_name ); ?></small></div></div>
</main></body></html>
		<?php
		exit;
	}

	/* ---------- admin ---------- */

	public static function menu() {
		$c = self::counts();
		$n = ( isset( $c['pending'] ) ? $c['pending'] : 0 ) + ( isset( $c['received'] ) ? $c['received'] : 0 );
		add_submenu_page( KP_Admin::PARENT, 'خرید اعتباری همکاران', 'خرید اعتباری' . ( $n ? ' <span class="awaiting-mod">' . (int) $n . '</span>' : '' ), 'manage_woocommerce', self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$id = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0; // phpcs:ignore
		if ( $id && ( $a = self::get( $id ) ) ) {
			self::render_one( $a );
			return;
		}
		$status = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : ''; // phpcs:ignore
		$q      = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : ''; // phpcs:ignore
		$rows   = self::query( $status, $q );
		$counts = self::counts();
		$base   = admin_url( 'admin.php?page=' . self::PAGE );
		?>
		<div class="wrap kp-admin" dir="rtl">
			<h1 class="wp-heading-inline">خرید اعتباری همکاران</h1>
			<?php self::admin_css(); ?>
			<ul class="subsubsub">
				<li><a href="<?php echo esc_url( $base ); ?>" class="<?php echo '' === $status ? 'current' : ''; ?>">همه <span class="count">(<?php echo esc_html( KP_Jalali::fa( array_sum( $counts ) ) ); ?>)</span></a></li>
				<?php foreach ( self::statuses() as $k => $label ) : if ( empty( $counts[ $k ] ) ) { continue; } ?>
					<li> | <a href="<?php echo esc_url( add_query_arg( 'status', $k, $base ) ); ?>" class="<?php echo $k === $status ? 'current' : ''; ?>"><?php echo esc_html( $label ); ?> <span class="count">(<?php echo esc_html( KP_Jalali::fa( $counts[ $k ] ) ); ?>)</span></a></li>
				<?php endforeach; ?>
			</ul>
			<form method="get" style="float:left;margin:8px 0">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
				<input type="search" name="q" value="<?php echo esc_attr( $q ); ?>" placeholder="نام، موبایل، کد ملی، شناسهٔ قرارداد یا صیادی">
				<button class="button">جست‌وجو</button>
			</form>
			<table class="widefat striped" style="clear:both">
				<thead><tr><th>تاریخ</th><th>همکار</th><th>کد ملی / جواز</th><th>اعتبار</th><th>چک ضمانت</th><th>وضعیت</th><th></th></tr></thead>
				<tbody>
				<?php if ( ! $rows ) : ?><tr><td colspan="7">درخواستی نیست.</td></tr><?php endif; ?>
				<?php foreach ( $rows as $a ) : ?>
					<tr>
						<td><?php echo esc_html( KP_Jalali::from_ymd( substr( $a->created_at, 0, 10 ) ) ); ?><br><code dir="ltr"><?php echo esc_html( $a->ref ); ?></code></td>
						<td><b><?php echo esc_html( $a->first_name . ' ' . $a->last_name ); ?></b><br><small><?php echo esc_html( $a->store_name ); ?></small> <small dir="ltr"><?php echo esc_html( $a->mobile ); ?></small></td>
						<td dir="ltr"><?php echo esc_html( $a->national_id ); ?><br><small><?php echo esc_html( $a->license_no ); ?></small></td>
						<td><b><?php echo esc_html( self::money( $a->amount ) ); ?></b></td>
						<td><?php echo esc_html( self::money( $a->guarantee ) ); ?><br><small><?php echo esc_html( $a->g_bank ); ?></small> <code dir="ltr"><?php echo esc_html( $a->g_sayad ); ?></code></td>
						<td><span class="kp-badge kp-badge--<?php echo esc_attr( $a->status ); ?>"><?php echo esc_html( self::status_label( $a->status ) ); ?></span></td>
						<td><a class="button button-small" href="<?php echo esc_url( add_query_arg( 'id', $a->id, $base ) ); ?>">بررسی</a></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p class="description">گردش کار: امضای قرارداد ← «در انتظار تحویل چک ضمانت» ← «چک ضمانت دریافت شد» ← «تأیید» (سقف اعتبار همکار خودکار برابر مبلغ می‌شود). پایان قرارداد و استرداد چک: «پایان قرارداد».</p>
		</div>
		<?php
	}

	private static function admin_css() {
		?>
		<style>
			.kp-admin .kp-badge{display:inline-block;padding:2px 10px;border-radius:10px;font-size:12px;background:#f0f0f1;white-space:nowrap}
			.kp-admin .kp-badge--pending{background:#fcf9e8;color:#8a6d00}.kp-admin .kp-badge--received{background:#f0f6fc;color:#0a4b78}
			.kp-admin .kp-badge--approved{background:#edfaef;color:#00631d}.kp-admin .kp-badge--rejected{background:#fcf0f1;color:#8a2424}
			.kp-admin .kp-cr-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:16px;margin-top:16px}
			.kp-admin .kp-cr-box{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px}
			.kp-admin .kp-cr-box h2{margin:0 0 10px;font-size:15px}
			.kp-admin .kp-cr-box dl{display:grid;grid-template-columns:max-content 1fr;gap:6px 14px;margin:0}
			.kp-admin .kp-cr-box dt{color:#646970}.kp-admin .kp-cr-box dd{margin:0}
			.kp-admin .kp-cr-contract{max-height:420px;overflow:auto;background:#fafafa;border:1px solid #e0e0e0;border-radius:6px;padding:12px 16px;line-height:2}
			.kp-admin .kp-cr-contract h5{margin:14px 0 4px}.kp-admin .kp-cr-contract p{margin:0 0 4px}
			.kp-admin .kp-cr-big{font-size:20px;font-weight:700}
		</style>
		<?php
		$missing = self::seller_missing();
		if ( $missing ) {
			echo '<div class="notice notice-warning"><p>⚠️ مشخصات فروشنده در قرارداد کامل نیست: <b>' . esc_html( implode( '، ', $missing ) ) . '</b>. قراردادهای تازه با «—» به‌جای این موارد امضا می‌شوند. <a href="' . esc_url( KP_Settings::url( 'credit' ) ) . '">تکمیل در تنظیمات</a></p></div>';
		}
	}

	/** Seller fields the contract needs but settings lack. */
	public static function seller_missing() {
		$s   = KP_Settings::all();
		$out = array();
		if ( '' === $s['payee_nid'] ) {
			$out[] = 'شناسهٔ ملی فروشنده';
		}
		if ( '' === $s['company_address'] ) {
			$out[] = 'نشانی فروشنده';
		}
		if ( '' === $s['credit_court_city'] ) {
			$out[] = 'شهر مرجع قضایی';
		}
		return $out;
	}

	private static function render_one( $a ) {
		$base   = admin_url( 'admin.php?page=' . self::PAGE );
		$hist   = json_decode( (string) $a->history, true );
		$intact = hash_equals( (string) $a->contract_hash, hash( 'sha256', (string) $a->contract ) );
		$u      = get_userdata( $a->user_id );
		$used   = KP_Cheques::credit_used( $a->user_id );
		?>
		<div class="wrap kp-admin" dir="rtl">
			<?php self::admin_css(); ?>
			<p><a href="<?php echo esc_url( $base ); ?>">→ همهٔ درخواست‌ها</a></p>
			<h1>قرارداد <code dir="ltr"><?php echo esc_html( $a->ref ); ?></code> <span class="kp-badge kp-badge--<?php echo esc_attr( $a->status ); ?>"><?php echo esc_html( self::status_label( $a->status ) ); ?></span></h1>
			<?php if ( isset( $_GET['kp_done'] ) ) : // phpcs:ignore ?><div class="notice notice-success is-dismissible"><p>وضعیت به‌روز شد.</p></div><?php endif; ?>
			<div class="kp-cr-grid">
				<div class="kp-cr-box">
					<h2>اعتبار و ضمانت</h2>
					<p class="kp-cr-big"><?php echo esc_html( self::money( $a->amount ) ); ?></p>
					<p><?php echo esc_html( self::money_words( $a->amount ) ); ?></p>
					<dl>
						<dt>چک ضمانت</dt><dd><b><?php echo esc_html( self::money( $a->guarantee ) ); ?></b> (<?php echo esc_html( KP_Jalali::fa( (float) $a->ratio ) ); ?>×)</dd>
						<dt>شناسهٔ صیادی</dt><dd><code dir="ltr"><?php echo esc_html( $a->g_sayad ); ?></code></dd>
						<dt>بانک / شبا</dt><dd><?php echo esc_html( $a->g_bank ); ?><br><small dir="ltr"><?php echo esc_html( $a->g_sheba ); ?></small></dd>
						<dt>صاحب حساب</dt><dd><?php echo esc_html( $a->g_holder ); ?> — <span dir="ltr"><?php echo esc_html( $a->g_holder_nid ); ?></span><?php echo $a->g_holder_nid !== $a->national_id ? ' <b style="color:#b32d2e">(ضامن)</b>' : ''; ?></dd>
						<dt>تاریخ چک</dt><dd><?php echo esc_html( KP_Jalali::from_ymd( $a->g_due ) ); ?></dd>
						<dt>چک‌های در گردش</dt><dd><?php echo wp_kses_post( wc_price( $used ) ); ?></dd>
					</dl>
				</div>
				<div class="kp-cr-box">
					<h2>متقاضی</h2>
					<dl>
						<dt>نام</dt><dd><?php echo esc_html( $a->first_name . ' ' . $a->last_name ); ?><?php if ( $u ) : ?> — <a href="<?php echo esc_url( get_edit_user_link( $u->ID ) ); ?>">حساب کاربر</a><?php endif; ?></dd>
						<dt>همراه</dt><dd dir="ltr"><?php echo esc_html( $a->mobile ); ?></dd>
						<dt>کد ملی</dt><dd dir="ltr"><?php echo esc_html( $a->national_id ); ?></dd>
						<dt>جواز کسب</dt><dd dir="ltr"><?php echo esc_html( $a->license_no ); ?></dd>
						<dt>فروشگاه</dt><dd><?php echo esc_html( $a->store_name ); ?></dd>
						<dt>نشانی</dt><dd><?php echo esc_html( $a->address ); ?></dd>
					</dl>
				</div>
				<div class="kp-cr-box">
					<h2>تغییر وضعیت</h2>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('وضعیت تغییر کند؟');">
						<input type="hidden" name="action" value="kp_credit_status">
						<input type="hidden" name="id" value="<?php echo (int) $a->id; ?>">
						<?php wp_nonce_field( 'kp_credit_status_' . $a->id ); ?>
						<p><select name="status">
							<?php foreach ( self::statuses() as $k => $label ) : ?>
								<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $a->status, $k ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select></p>
						<p><input type="text" name="note" class="regular-text" placeholder="یادداشت (برای همکار پیامک نمی‌شود)"></p>
						<p><button class="button button-primary">ثبت</button></p>
						<p class="description">با «تأیید»، سقف اعتبار چک این همکار <?php echo esc_html( self::money( $a->amount ) ); ?> می‌شود و قرارداد فعال پیشین «جایگزین» می‌گردد. پیش از تأیید، اصل چک ضمانت و ثبت آن در صیاد را بررسی کنید.</p>
					</form>
					<?php if ( is_array( $hist ) ) : ?>
						<h2 style="margin-top:16px">تاریخچه</h2>
						<ol>
							<?php foreach ( $hist as $h ) : $by = get_userdata( (int) $h['by'] ); ?>
								<li><b><?php echo esc_html( self::status_label( $h['s'] ) ); ?></b> — <?php echo esc_html( KP_Jalali::from_ymd( substr( $h['t'], 0, 10 ) ) . ' ' . KP_Jalali::fa( substr( $h['t'], 11, 5 ) ) ); ?><?php echo $by ? ' — ' . esc_html( $by->display_name ) : ''; ?><?php echo ! empty( $h['n'] ) ? '<br><small>' . esc_html( $h['n'] ) . '</small>' : ''; ?></li>
							<?php endforeach; ?>
						</ol>
					<?php endif; ?>
				</div>
			</div>
			<div class="kp-cr-box" style="margin-top:16px">
				<h2>قرارداد امضاشده <a class="button button-small" target="_blank" rel="noopener" href="<?php echo esc_url( self::doc_url( $a ) ); ?>">نسخهٔ چاپی</a></h2>
				<p>امضا: <b><?php echo esc_html( $a->sign_name ); ?></b> — <?php echo 'otp' === $a->sign_method ? 'رمز یک‌بارمصرف پیامکی' : 'درج نام'; ?> — <?php echo esc_html( $a->signed_at ? KP_Jalali::from_ymd( substr( $a->signed_at, 0, 10 ) ) . ' ' . KP_Jalali::fa( substr( $a->signed_at, 11, 5 ) ) : '' ); ?> — IP <span dir="ltr"><?php echo esc_html( $a->sign_ip ); ?></span>
					— <span style="color:<?php echo $intact ? '#00631d' : '#b32d2e'; ?>"><?php echo $intact ? '✓ متن دست‌نخورده' : '✗ عدم تطابق اثر انگشت'; ?></span></p>
				<div class="kp-cr-contract"><?php echo self::text_to_html( $a->contract ); // phpcs:ignore -- escaped inside ?></div>
				<p class="description" dir="ltr">SHA-256: <?php echo esc_html( $a->contract_hash ); ?></p>
			</div>
		</div>
		<?php
	}

	public static function handle_status() {
		$id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0; // phpcs:ignore
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'kp_credit_status_' . $id );
		$status = isset( $_POST['status'] ) ? sanitize_key( $_POST['status'] ) : ''; // phpcs:ignore
		$note   = isset( $_POST['note'] ) ? sanitize_text_field( wp_unslash( $_POST['note'] ) ) : ''; // phpcs:ignore
		self::set_status( $id, $status, $note );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE . '&id=' . $id . '&kp_done=1' ) );
		exit;
	}

	/* ---------- notifications ---------- */

	private static function fill( $tpl, $a, $status ) {
		return strtr( (string) $tpl, array(
			'{status}' => self::status_label( $status ),
			'{amount}' => wp_strip_all_tags( self::money( $a->amount ) ),
			'{ref}'    => $a->ref,
			'{name}'   => $a->first_name . ' ' . $a->last_name,
		) );
	}

	public static function notify( $id, $status, $old ) {
		$s = KP_Settings::all();
		if ( '' === (string) $s['sms_credit_text'] || ! in_array( $status, array( 'received', 'approved', 'rejected', 'closed' ), true ) ) {
			return;
		}
		$a = self::get( $id );
		if ( $a && $a->mobile ) {
			KP_SMS::notify( $a->mobile, $s['sms_credit_body'], array( self::status_label( $status ), wp_strip_all_tags( self::money( $a->amount ) ) ), self::fill( $s['sms_credit_text'], $a, $status ) );
		}
	}
}
