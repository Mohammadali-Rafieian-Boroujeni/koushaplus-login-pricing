<?php
defined( 'ABSPATH' ) || exit;

/**
 * Sayad cheque inquiry. Always validates the ID locally and shows the shop's own
 * record of the cheque. When an inquiry service is configured (or a developer hooks
 * `kp_cheque_inquiry`), it also returns the issuer's credit colour from the bank network.
 *
 * Filter contract: apply_filters( 'kp_cheque_inquiry', null, $sayad, $nid ) may return
 * array( 'color' => 'white|yellow|orange|brown|red', 'status' => '...', 'message' => '...' )
 * or WP_Error. Returning null falls back to the configured URL.
 */
class KP_Inquiry {

	public static function colors() {
		return array(
			'white'  => array( 'سفید', 'بدون سابقهٔ چک برگشتی — خوش‌حساب' ),
			'yellow' => array( 'زرد', 'یک فقره برگشتی یا تا ۵ میلیون تومان تعهد برگشتی' ),
			'orange' => array( 'نارنجی', '۲ تا ۴ فقره برگشتی یا تا ۲۰ میلیون تومان' ),
			'brown'  => array( 'قهوه‌ای', '۵ تا ۱۰ فقره برگشتی یا تا ۵۰ میلیون تومان' ),
			'red'    => array( 'قرمز', 'بیش از ۱۰ فقره یا بیش از ۵۰ میلیون تومان برگشتی' ),
		);
	}

	public static function init() {
		add_action( 'wp_ajax_kp_cheque_inquiry', array( __CLASS__, 'ajax' ) );
	}

	public static function has_provider() {
		return '' !== KP_Settings::get( 'inquiry_url' ) || has_filter( 'kp_cheque_inquiry' );
	}

	/** Normalise many provider spellings of the colour to our keys. */
	public static function normalize_color( $v ) {
		$v   = strtolower( trim( (string) $v ) );
		$map = array(
			'1' => 'white', 'white' => 'white', 'سفید' => 'white',
			'2' => 'yellow', 'yellow' => 'yellow', 'زرد' => 'yellow',
			'3' => 'orange', 'orange' => 'orange', 'نارنجی' => 'orange',
			'4' => 'brown', 'brown' => 'brown', 'قهوه‌ای' => 'brown', 'قهوه ای' => 'brown',
			'5' => 'red', 'red' => 'red', 'قرمز' => 'red',
		);
		return isset( $map[ $v ] ) ? $map[ $v ] : '';
	}

	/** Find a colour value anywhere in a decoded JSON response. */
	private static function find_color( $data ) {
		if ( ! is_array( $data ) ) {
			return '';
		}
		foreach ( array( 'color', 'Color', 'chequeColor', 'colour', 'creditColor' ) as $k ) {
			if ( isset( $data[ $k ] ) && ! is_array( $data[ $k ] ) ) {
				$c = self::normalize_color( $data[ $k ] );
				if ( $c ) {
					return $c;
				}
			}
		}
		foreach ( $data as $v ) {
			if ( is_array( $v ) ) {
				$c = self::find_color( $v );
				if ( $c ) {
					return $c;
				}
			}
		}
		return '';
	}

	public static function remote( $sayad, $nid ) {
		$custom = apply_filters( 'kp_cheque_inquiry', null, $sayad, $nid );
		if ( null !== $custom ) {
			return $custom;
		}
		$url = KP_Settings::get( 'inquiry_url' );
		if ( '' === $url ) {
			return null;
		}
		$url  = str_replace( array( '{sayad}', '{nid}' ), array( rawurlencode( $sayad ), rawurlencode( $nid ) ), $url );
		$args = array( 'timeout' => 15, 'headers' => array( 'Accept' => 'application/json' ) );
		$tok  = KP_Settings::get( 'inquiry_token' );
		if ( '' !== $tok ) {
			$args['headers']['Authorization'] = 'Bearer ' . $tok;
		}
		$res = wp_remote_get( $url, $args );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'kp_inq_transport', 'سرویس استعلام در دسترس نیست. کمی بعد دوباره بیازمایید.' );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$json = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code || ! is_array( $json ) ) {
			error_log( '[koushaplus] inquiry HTTP ' . $code );
			return new WP_Error( 'kp_inq_bad', 'پاسخ سرویس استعلام نامعتبر بود (HTTP ' . $code . ').' );
		}
		$color = self::find_color( $json );
		return array(
			'color'   => $color,
			'status'  => isset( $json['status'] ) && ! is_array( $json['status'] ) ? sanitize_text_field( (string) $json['status'] ) : '',
			'message' => isset( $json['message'] ) && ! is_array( $json['message'] ) ? sanitize_text_field( (string) $json['message'] ) : '',
		);
	}

	public static function ajax() {
		check_ajax_referer( 'kp_account', 'nonce' );
		$uid = get_current_user_id();
		if ( ! $uid ) {
			wp_send_json_error( array( 'message' => 'نخست وارد شوید.' ) );
		}
		$sayad = KP_Cheques::digits( isset( $_POST['sayad'] ) ? wp_unslash( $_POST['sayad'] ) : '' ); // phpcs:ignore
		$nid   = KP_Cheques::digits( isset( $_POST['nid'] ) ? wp_unslash( $_POST['nid'] ) : '' ); // phpcs:ignore
		if ( ! KP_Cheques::valid_sayad( $sayad ) ) {
			wp_send_json_error( array( 'message' => 'شناسهٔ صیادی باید ۱۶ رقم باشد (روی چک، بالای سمت چپ).' ) );
		}
		if ( '' !== $nid && ! KP_Cheques::valid_national_id( $nid ) ) {
			wp_send_json_error( array( 'message' => 'کد ملی / شناسهٔ ملی صادرکننده درست نیست.' ) );
		}

		$out = array( 'sayad' => $sayad, 'local' => null, 'remote' => null, 'provider' => self::has_provider() );

		// The shop's own record — only for the colleague's own cheques.
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . KP_Cheques::table() . ' WHERE sayad_id = %s AND user_id = %d ORDER BY id DESC LIMIT 1', $sayad, $uid ) ); // phpcs:ignore
		if ( $row ) {
			$out['local'] = array(
				'status' => KP_Cheques::status_label( $row->status ),
				'key'    => $row->status,
				'amount' => wp_strip_all_tags( wc_price( $row->amount ) ),
				'due'    => KP_Jalali::from_ymd( $row->due_date ),
				'order'  => (int) $row->order_id,
				'bank'   => $row->bank,
			);
		}

		if ( self::has_provider() ) {
			$rl = 'kp_inq_' . $uid;
			$n  = (int) get_transient( $rl );
			if ( $n >= 15 ) {
				wp_send_json_error( array( 'message' => 'شمار استعلام‌های این ساعت به پایان رسید. کمی بعد دوباره بیازمایید.' ) );
			}
			$ck  = 'kp_inqc_' . md5( $sayad . '|' . $nid );
			$res = get_transient( $ck );
			if ( false === $res ) {
				$res = self::remote( $sayad, $nid );
				set_transient( $rl, $n + 1, HOUR_IN_SECONDS );
				if ( is_array( $res ) ) {
					set_transient( $ck, $res, HOUR_IN_SECONDS );
				}
			}
			if ( is_wp_error( $res ) ) {
				$out['remote_error'] = $res->get_error_message();
			} elseif ( is_array( $res ) ) {
				$c             = self::normalize_color( isset( $res['color'] ) ? $res['color'] : '' );
				$colors        = self::colors();
				$out['remote'] = array(
					'color'   => $c,
					'label'   => $c ? $colors[ $c ][0] : '',
					'hint'    => $c ? $colors[ $c ][1] : '',
					'status'  => isset( $res['status'] ) ? sanitize_text_field( (string) $res['status'] ) : '',
					'message' => isset( $res['message'] ) ? sanitize_text_field( (string) $res['message'] ) : '',
				);
			}
		}
		wp_send_json_success( $out );
	}
}
