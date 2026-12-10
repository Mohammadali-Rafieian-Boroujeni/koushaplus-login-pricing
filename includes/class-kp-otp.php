<?php
defined( 'ABSPATH' ) || exit;

class KP_OTP {

	private static function key( $mobile ) {
		return 'kp_otp_' . md5( $mobile );
	}

	private static function digest( $code ) {
		return hash_hmac( 'sha256', (string) $code, wp_salt( 'auth' ) );
	}

	public static function create( $mobile ) {
		$len  = (int) KP_Settings::get( 'code_length' );
		$ttl  = (int) KP_Settings::get( 'ttl' );
		$code = (string) random_int( 10 ** ( $len - 1 ), 10 ** $len - 1 );
		set_transient( self::key( $mobile ), array( 'h' => self::digest( $code ), 'a' => 0, 'e' => time() + $ttl ), $ttl );
		return $code;
	}

	public static function discard( $mobile ) {
		delete_transient( self::key( $mobile ) );
	}

	public static function verify( $mobile, $code ) {
		$d = get_transient( self::key( $mobile ) );
		if ( ! is_array( $d ) ) {
			return new WP_Error( 'kp_otp_expired', 'کد منقضی شده است. دوباره کد بگیرید.' );
		}
		if ( (int) $d['a'] >= (int) KP_Settings::get( 'max_attempts' ) ) {
			self::discard( $mobile );
			return new WP_Error( 'kp_otp_locked', 'شمار تلاش‌های نادرست بیش از حد بود. دوباره کد بگیرید.' );
		}
		$d['a']++;
		$remain = max( 1, (int) $d['e'] - time() );
		set_transient( self::key( $mobile ), $d, $remain );

		if ( ! hash_equals( $d['h'], self::digest( $code ) ) ) {
			return new WP_Error( 'kp_otp_bad', 'کد واردشده درست نیست.' );
		}
		self::discard( $mobile );
		return true;
	}
}
