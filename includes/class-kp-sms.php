<?php
defined( 'ABSPATH' ) || exit;

/**
 * Melipayamak (ملی پیامک) REST client.
 * Pattern send: BaseServiceNumber. Plain send: SendSMS.
 */
class KP_SMS {

	const URL_PATTERN = 'https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber';
	const URL_SIMPLE  = 'https://rest.payamak-panel.com/api/SendSMS/SendSMS';

	/**
	 * Notification SMS: pattern ($body_id + $vars, joined with ';') when a pattern
	 * code is given, otherwise a plain message from the sender number.
	 */
	public static function notify( $mobile, $body_id, array $vars, $text ) {
		$s = KP_Settings::all();
		if ( '' === $s['username'] || '' === $s['password'] || '' === (string) $mobile ) {
			return new WP_Error( 'kp_sms_config', 'پیامک پیکربندی نشده است.' );
		}
		if ( '' !== (string) $body_id ) {
			$url  = self::URL_PATTERN;
			$body = array(
				'username' => $s['username'],
				'password' => $s['password'],
				'text'     => implode( ';', array_map( 'strval', $vars ) ),
				'to'       => $mobile,
				'bodyId'   => (int) $body_id,
			);
		} elseif ( '' !== $s['from'] ) {
			$url  = self::URL_SIMPLE;
			$body = array(
				'username' => $s['username'],
				'password' => $s['password'],
				'to'       => $mobile,
				'from'     => $s['from'],
				'text'     => $text,
				'isFlash'  => 'false',
			);
		} else {
			return new WP_Error( 'kp_sms_config', 'نه کد پترن و نه شمارهٔ ارسال‌کننده.' );
		}
		$res = wp_remote_post( $url, array( 'timeout' => 15, 'body' => $body ) );
		if ( is_wp_error( $res ) ) {
			error_log( '[koushaplus] notify SMS transport error: ' . $res->get_error_message() );
			return $res;
		}
		$json = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( is_array( $json ) && isset( $json['RetStatus'] ) && 1 === (int) $json['RetStatus'] ) {
			return true;
		}
		error_log( '[koushaplus] notify SMS rejected: ' . substr( (string) wp_remote_retrieve_body( $res ), 0, 300 ) );
		return new WP_Error( 'kp_sms_rejected', 'پیامک پذیرفته نشد.' );
	}

	public static function send_otp( $mobile, $code ) {
		$s = KP_Settings::all();

		if ( '' === $s['username'] || '' === $s['password'] ) {
			return new WP_Error( 'kp_sms_config', 'نام کاربری یا گذرواژهٔ ملی پیامک وارد نشده است.' );
		}

		if ( '' !== $s['body_id'] ) {
			$url  = self::URL_PATTERN;
			$body = array(
				'username' => $s['username'],
				'password' => $s['password'],
				'text'     => (string) $code,
				'to'       => $mobile,
				'bodyId'   => (int) $s['body_id'],
			);
		} else {
			if ( '' === $s['from'] ) {
				return new WP_Error( 'kp_sms_config', 'نه کد پترن وارد شده و نه شمارهٔ ارسال‌کننده.' );
			}
			$url  = self::URL_SIMPLE;
			$body = array(
				'username' => $s['username'],
				'password' => $s['password'],
				'to'       => $mobile,
				'from'     => $s['from'],
				'text'     => str_replace( '{code}', $code, $s['sms_text'] ),
				'isFlash'  => 'false',
			);
		}

		$res = wp_remote_post( $url, array( 'timeout' => 15, 'body' => $body ) );
		if ( is_wp_error( $res ) ) {
			error_log( '[koushaplus] SMS transport error: ' . $res->get_error_message() );
			return new WP_Error( 'kp_sms_transport', 'اتصال به ملی پیامک برقرار نشد: ' . $res->get_error_message() );
		}

		$http = (int) wp_remote_retrieve_response_code( $res );
		$raw  = wp_remote_retrieve_body( $res );
		$json = json_decode( $raw, true );

		if ( 200 === $http && is_array( $json ) && isset( $json['RetStatus'] ) && 1 === (int) $json['RetStatus'] ) {
			return true;
		}

		$detail = is_array( $json ) && isset( $json['StrRetStatus'] ) ? $json['StrRetStatus'] : $raw;
		error_log( '[koushaplus] SMS rejected, HTTP ' . $http . ': ' . substr( (string) $raw, 0, 300 ) );
		return new WP_Error( 'kp_sms_rejected', 'ملی پیامک پیامک را نپذیرفت (HTTP ' . $http . '): ' . wp_strip_all_tags( (string) $detail ) );
	}
}
