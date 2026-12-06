<?php
defined( 'ABSPATH' ) || exit;

/** Gregorian -> Jalali (Persian) date, for showing the cheque due date. */
class KP_Jalali {

	public static function gregorian_to_jalali( $gy, $gm, $gd ) {
		$g_d_m = array( 0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334 );
		if ( $gy > 1600 ) {
			$jy  = 979;
			$gy -= 1600;
		} else {
			$jy  = 0;
			$gy -= 621;
		}
		$gy2  = ( $gm > 2 ) ? ( $gy + 1 ) : $gy;
		$days = ( 365 * $gy ) + (int) ( ( $gy2 + 3 ) / 4 ) - (int) ( ( $gy2 + 99 ) / 100 ) + (int) ( ( $gy2 + 399 ) / 400 ) - 80 + $gd + $g_d_m[ $gm - 1 ];
		$jy  += 33 * (int) ( $days / 12053 );
		$days %= 12053;
		$jy  += 4 * (int) ( $days / 1461 );
		$days %= 1461;
		if ( $days > 365 ) {
			$jy  += (int) ( ( $days - 1 ) / 365 );
			$days = ( $days - 1 ) % 365;
		}
		$jm = ( $days < 186 ) ? 1 + (int) ( $days / 31 ) : 7 + (int) ( ( $days - 186 ) / 30 );
		$jd = 1 + ( ( $days < 186 ) ? ( $days % 31 ) : ( ( $days - 186 ) % 30 ) );
		return array( $jy, $jm, $jd );
	}

	public static function months() {
		return array( 'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند' );
	}

	/** Persian digits; a decimal point becomes the Persian decimal separator. */
	public static function fa( $s ) {
		return strtr( str_replace( '.', '٫', (string) $s ), array( '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹' ) );
	}

	/** e.g. «۲۵ آبان ۱۴۰۵» */
	public static function format( DateTimeInterface $d ) {
		list( $jy, $jm, $jd ) = self::gregorian_to_jalali( (int) $d->format( 'Y' ), (int) $d->format( 'n' ), (int) $d->format( 'j' ) );
		$m = self::months();
		return self::fa( $jd ) . ' ' . $m[ $jm - 1 ] . ' ' . self::fa( $jy );
	}

	public static function jalali_to_gregorian( $jy, $jm, $jd ) {
		if ( $jy > 979 ) {
			$gy  = 1600;
			$jy -= 979;
		} else {
			$gy = 621;
		}
		$days = ( 365 * $jy ) + ( (int) ( $jy / 33 ) * 8 ) + (int) ( ( ( $jy % 33 ) + 3 ) / 4 ) + 78 + $jd + ( ( $jm < 7 ) ? ( $jm - 1 ) * 31 : ( ( $jm - 7 ) * 30 ) + 186 );
		$gy  += 400 * (int) ( $days / 146097 );
		$days %= 146097;
		if ( $days > 36524 ) {
			$gy  += 100 * (int) ( --$days / 36524 );
			$days %= 36524;
			if ( $days >= 365 ) {
				$days++;
			}
		}
		$gy  += 4 * (int) ( $days / 1461 );
		$days %= 1461;
		if ( $days > 365 ) {
			$gy  += (int) ( ( $days - 1 ) / 365 );
			$days = ( $days - 1 ) % 365;
		}
		$gd   = $days + 1;
		$leap = ( ( 0 === $gy % 4 ) && ( 0 !== $gy % 100 ) ) || ( 0 === $gy % 400 );
		$sal  = array( 0, 31, $leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31 );
		for ( $gm = 1; $gm <= 12 && $gd > $sal[ $gm ]; $gm++ ) {
			$gd -= $sal[ $gm ];
		}
		return array( $gy, $gm, $gd );
	}

	/** «1405/11/20» (any digits, / - . separators) -> 'Y-m-d' Gregorian, or '' if invalid. */
	public static function parse( $raw ) {
		$s = KP_Auth::normalize_digits( trim( (string) $raw ) );
		if ( ! preg_match( '/^(1[34]\d{2})[\/\-\.](\d{1,2})[\/\-\.](\d{1,2})$/', $s, $m ) ) {
			return '';
		}
		$jy = (int) $m[1];
		$jm = (int) $m[2];
		$jd = (int) $m[3];
		if ( $jm < 1 || $jm > 12 || $jd < 1 || $jd > ( $jm <= 6 ? 31 : 30 ) ) {
			return '';
		}
		list( $gy, $gm, $gd ) = self::jalali_to_gregorian( $jy, $jm, $jd );
		// Round trip rejects 30 Esfand in a non-leap year.
		if ( self::gregorian_to_jalali( $gy, $gm, $gd ) !== array( $jy, $jm, $jd ) ) {
			return '';
		}
		return sprintf( '%04d-%02d-%02d', $gy, $gm, $gd );
	}

	/** 'Y-m-d' or DateTime -> «1405/08/25» (Latin digits, for inputs). */
	public static function short( $d ) {
		if ( ! $d instanceof DateTimeInterface ) {
			$d = new DateTimeImmutable( (string) $d, wp_timezone() );
		}
		list( $jy, $jm, $jd ) = self::gregorian_to_jalali( (int) $d->format( 'Y' ), (int) $d->format( 'n' ), (int) $d->format( 'j' ) );
		return sprintf( '%04d/%02d/%02d', $jy, $jm, $jd );
	}

	/** 'Y-m-d' -> «۲۵ آبان ۱۴۰۵». */
	public static function from_ymd( $ymd ) {
		return $ymd ? self::format( new DateTimeImmutable( $ymd, wp_timezone() ) ) : '';
	}
}
