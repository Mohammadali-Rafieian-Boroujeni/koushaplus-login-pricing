<?php
defined( 'ABSPATH' ) || exit;

/**
 * قوانین امتیازدهی — which event earns how many points, with daily / monthly caps.
 *
 *  - Stored in the option kp_spm_rules (rule key => on, points, daily cap, monthly cap; the volume
 *    rule also has a unit). Every value is whitelisted and clamped on save.
 *  - Points come only from confirmed events written by KP_Spm_Events (deduplicated there). Events
 *    from the backfill never earn points: scoring starts when the feature is switched on.
 *  - A placed order earns nothing by default (a sale is confirmed only when it is completed).
 *  - Caps count positive points of one rule per marketer per day and per Jalali month.
 * Pure helpers (defaults, sanitize, points for an event, caps, Jalali month start) are unit-tested.
 */
class KP_Spm_Rules {

	const OPT        = 'kp_spm_rules';
	const MAX_POINTS = 10000; // per rule and per manual adjustment

	/** Rule key => array( label, event, outcome filter ('' = any) ). */
	public static function catalog() {
		return array(
			'customer_new' => array( __( 'ثبت مشتری جدید (با موبایل تأییدشده)', 'koushaplus' ), 'customer_new', '' ),
			'order_placed' => array( __( 'ثبت سفارش (پیش از تکمیل)', 'koushaplus' ), 'order_placed', '' ),
			'sale_first'   => array( __( 'اولین خرید مشتری (فروش تکمیل‌شده)', 'koushaplus' ), 'sale_success', 'first' ),
			'sale_repeat'  => array( __( 'خرید مجدد مشتری (فروش تکمیل‌شده)', 'koushaplus' ), 'sale_success', 'repeat' ),
			'sale_volume'  => array( __( 'حجم فروش (به ازای هر واحد مبلغ)', 'koushaplus' ), 'sale_success', '' ),
			'active_day'   => array( __( 'روز فعال', 'koushaplus' ), 'active_day', '' ),
			'lead_new'     => array( __( 'ثبت سرنخ (پس از CRM)', 'koushaplus' ), 'lead_new', '' ),
			'followup'     => array( __( 'پیگیری مشتری (پس از CRM)', 'koushaplus' ), 'followup', '' ),
			'training'     => array( __( 'شرکت در آموزش', 'koushaplus' ), 'training', '' ),
			'cooperation'  => array( __( 'فعالیت همکاری', 'koushaplus' ), 'cooperation', '' ),
		);
	}

	public static function label( $rule ) {
		$c = self::catalog();
		if ( isset( $c[ $rule ] ) ) {
			return $c[ $rule ][0];
		}
		$other = array(
			'manual'   => __( 'اصلاح دستی مدیر', 'koushaplus' ),
			'reversal' => __( 'برگشت امتیاز (لغو / بازپرداخت)', 'koushaplus' ),
			'mission'  => __( 'مأموریت', 'koushaplus' ),
		);
		return isset( $other[ $rule ] ) ? $other[ $rule ] : $rule;
	}

	/* ---------- pure helpers (unit-tested) ---------- */

	public static function defaults() {
		$r = array(
			'customer_new' => array( 'on' => 1, 'points' => 5, 'daily' => 20, 'monthly' => 0 ),
			'order_placed' => array( 'on' => 0, 'points' => 0, 'daily' => 0, 'monthly' => 0 ),
			'sale_first'   => array( 'on' => 1, 'points' => 30, 'daily' => 0, 'monthly' => 0 ),
			'sale_repeat'  => array( 'on' => 1, 'points' => 10, 'daily' => 0, 'monthly' => 0 ),
			'sale_volume'  => array( 'on' => 1, 'points' => 1, 'daily' => 0, 'monthly' => 0, 'unit' => 1000000 ),
			'active_day'   => array( 'on' => 1, 'points' => 1, 'daily' => 1, 'monthly' => 0 ),
			'lead_new'     => array( 'on' => 1, 'points' => 2, 'daily' => 10, 'monthly' => 0 ),
			'followup'     => array( 'on' => 1, 'points' => 2, 'daily' => 10, 'monthly' => 0 ),
			'training'     => array( 'on' => 1, 'points' => 10, 'daily' => 0, 'monthly' => 30 ),
			'cooperation'  => array( 'on' => 1, 'points' => 5, 'daily' => 0, 'monthly' => 20 ),
		);
		return $r;
	}

	/** Whitelist rule keys and fields; points 0…MAX_POINTS, caps ≥ 0 (0 = no cap), unit ≥ 1. */
	public static function sanitize( $in ) {
		$in  = is_array( $in ) ? $in : array();
		$out = array();
		foreach ( self::defaults() as $k => $d ) {
			$v           = isset( $in[ $k ] ) && is_array( $in[ $k ] ) ? $in[ $k ] : array();
			$out[ $k ] = array(
				'on'      => empty( $v['on'] ) ? 0 : 1,
				'points'  => max( 0, min( self::MAX_POINTS, (int) ( isset( $v['points'] ) ? $v['points'] : 0 ) ) ),
				'daily'   => max( 0, min( 1000000, (int) ( isset( $v['daily'] ) ? $v['daily'] : 0 ) ) ),
				'monthly' => max( 0, min( 1000000, (int) ( isset( $v['monthly'] ) ? $v['monthly'] : 0 ) ) ),
			);
			if ( isset( $d['unit'] ) ) {
				$out[ $k ]['unit'] = max( 1, (int) ( isset( $v['unit'] ) ? $v['unit'] : $d['unit'] ) );
			}
		}
		return $out;
	}

	/**
	 * Points an event earns before caps: list of array( rule, points ). $amount is the sale base
	 * (sale_volume: floor( amount / unit ) × points). Rules that are off or give 0 are skipped.
	 */
	public static function points_for( array $rules, $event, $outcome = '', $amount = 0 ) {
		$out = array();
		foreach ( self::catalog() as $k => $c ) {
			if ( $c[1] !== $event || ( '' !== $c[2] && $c[2] !== $outcome ) || empty( $rules[ $k ]['on'] ) ) {
				continue;
			}
			$p = (int) $rules[ $k ]['points'];
			if ( 'sale_volume' === $k ) {
				$unit = max( 1, (int) ( isset( $rules[ $k ]['unit'] ) ? $rules[ $k ]['unit'] : 1 ) );
				$p    = (int) floor( max( 0, (float) $amount ) / $unit ) * $p;
			}
			if ( $p > 0 ) {
				$out[] = array( $k, min( self::MAX_POINTS, $p ) );
			}
		}
		return $out;
	}

	/** Points still allowed under the caps (0 cap = none). Never negative; may be partial. */
	public static function capped( $points, $used_day, $used_month, $daily_cap, $monthly_cap ) {
		$allow = (int) $points;
		if ( $daily_cap > 0 ) {
			$allow = min( $allow, (int) $daily_cap - (int) $used_day );
		}
		if ( $monthly_cap > 0 ) {
			$allow = min( $allow, (int) $monthly_cap - (int) $used_month );
		}
		return max( 0, $allow );
	}

	/** First day (Gregorian Y-m-d) of the Jalali month that contains $ymd. */
	public static function jalali_month_start( $ymd ) {
		$t = strtotime( $ymd );
		list( $jy, $jm ) = KP_Jalali::gregorian_to_jalali( (int) gmdate( 'Y', $t ), (int) gmdate( 'n', $t ), (int) gmdate( 'j', $t ) );
		list( $gy, $gm, $gd ) = KP_Jalali::jalali_to_gregorian( $jy, $jm, 1 );
		return sprintf( '%04d-%02d-%02d', $gy, $gm, $gd );
	}

	/** Sources that may earn points (the backfill never does). */
	public static function scoring_source( $source ) {
		return in_array( (string) $source, array( 'auto', 'manual', 'admin', 'system' ), true );
	}

	/* ---------- storage ---------- */

	public static function all() {
		$s = get_option( self::OPT, array() );
		return is_array( $s ) && $s ? self::sanitize( array_replace_recursive( self::defaults(), $s ) ) : self::defaults();
	}
}
