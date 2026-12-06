<?php
defined( 'ABSPATH' ) || exit;

/**
 * Cheque registry: one row per cheque a colleague hands over for an order.
 * Pure validators (Sayad ID, Sheba, national ID, bank from Sheba) are unit-tested.
 */
class KP_Cheques {

	const DB_VERSION = '1';

	/** Lifecycle of a cheque, in order. */
	public static function statuses() {
		return array(
			'pending'   => 'در انتظار دریافت',
			'received'  => 'دریافت شد',
			'confirmed' => 'تأیید در صیاد',
			'deposited' => 'واگذار به بانک',
			'cleared'   => 'وصول شد',
			'bounced'   => 'برگشت خورد',
			'returned'  => 'عودت داده شد',
			'cancelled' => 'باطل',
		);
	}

	/** Statuses whose amount still counts against the colleague's credit. */
	public static function open_statuses() {
		return array( 'pending', 'received', 'confirmed', 'deposited', 'bounced' );
	}

	public static function status_label( $s ) {
		$all = self::statuses();
		return isset( $all[ $s ] ) ? $all[ $s ] : $s;
	}

	/** Bank codes: the three digits after the check digits of an Iranian Sheba (IRkk BBB ...). */
	public static function banks() {
		return array(
			'010' => 'بانک مرکزی',
			'011' => 'صنعت و معدن',
			'012' => 'ملت',
			'013' => 'رفاه کارگران',
			'014' => 'مسکن',
			'015' => 'سپه',
			'016' => 'کشاورزی',
			'017' => 'ملی ایران',
			'018' => 'تجارت',
			'019' => 'صادرات ایران',
			'020' => 'توسعه صادرات',
			'021' => 'پست بانک',
			'022' => 'توسعه تعاون',
			'051' => 'مؤسسه اعتباری توسعه',
			'053' => 'کارآفرین',
			'054' => 'پارسیان',
			'055' => 'اقتصاد نوین',
			'056' => 'سامان',
			'057' => 'پاسارگاد',
			'058' => 'سرمایه',
			'059' => 'سینا',
			'060' => 'قرض‌الحسنه مهر ایران',
			'061' => 'شهر',
			'062' => 'آینده',
			'064' => 'گردشگری',
			'065' => 'حکمت ایرانیان',
			'066' => 'دی',
			'069' => 'ایران زمین',
			'070' => 'قرض‌الحسنه رسالت',
			'073' => 'مؤسسه اعتباری ملل',
			'075' => 'مؤسسه اعتباری کوثر',
			'078' => 'خاورمیانه',
			'080' => 'نور',
			'095' => 'ایران و ونزوئلا',
		);
	}

	/* ---------- pure validators (unit-tested) ---------- */

	public static function digits( $s ) {
		return preg_replace( '/\D/', '', KP_Auth::normalize_digits( (string) $s ) );
	}

	/** Sayad ID: exactly 16 digits. */
	public static function valid_sayad( $s ) {
		return 1 === preg_match( '/^\d{16}$/', self::digits( $s ) );
	}

	/** Normalised Sheba ("IR" + 24 digits) or '' when the checksum fails. */
	public static function normalize_sheba( $raw ) {
		$s = strtoupper( preg_replace( '/[\s\-]/', '', KP_Auth::normalize_digits( (string) $raw ) ) );
		if ( preg_match( '/^\d{24}$/', $s ) ) {
			$s = 'IR' . $s;
		}
		if ( ! preg_match( '/^IR\d{24}$/', $s ) ) {
			return '';
		}
		// ISO 13616: move "IRkk" to the end, I=18 R=27, mod 97 must be 1.
		$num = substr( $s, 4 ) . '1827' . substr( $s, 2, 2 );
		$mod = 0;
		foreach ( str_split( $num, 7 ) as $chunk ) {
			$mod = (int) ( $mod . $chunk ) % 97;
		}
		return 1 === $mod ? $s : '';
	}

	/** Bank name from a valid Sheba, or ''. */
	public static function bank_from_sheba( $sheba ) {
		$s = self::normalize_sheba( $sheba );
		if ( '' === $s ) {
			return '';
		}
		$code  = substr( $s, 4, 3 );
		$banks = self::banks();
		return isset( $banks[ $code ] ) ? $banks[ $code ] : '';
	}

	/** Iranian national ID (10 digits, checksum) or legal-entity ID (11 digits). */
	public static function valid_national_id( $raw ) {
		$id = self::digits( $raw );
		if ( 11 === strlen( $id ) ) {
			return true;
		}
		if ( 10 !== strlen( $id ) || preg_match( '/^(\d)\1{9}$/', $id ) ) {
			return false;
		}
		$sum = 0;
		for ( $i = 0; $i < 9; $i++ ) {
			$sum += (int) $id[ $i ] * ( 10 - $i );
		}
		$r = $sum % 11;
		$c = (int) $id[9];
		return ( $r < 2 && $c === $r ) || ( $r >= 2 && $c === 11 - $r );
	}

	/**
	 * Pure check of cheque rows against the order: returns array( errors[], clean_rows[] ).
	 * $allowed_due / $today are 'Y-m-d'.
	 */
	public static function check_rows( array $rows, $total, $allowed_due, $today, $max, $tolerance = 0, $decimals = 0 ) {
		$errors = array();
		$clean  = array();
		if ( ! $rows ) {
			return array( array( 'مشخصات دست‌کم یک چک را وارد کنید.' ), array() );
		}
		if ( count( $rows ) > $max ) {
			$errors[] = 'بیشترین تعداد چک برای یک سپارش ' . KP_Jalali::fa( $max ) . ' فقره است.';
		}
		$seen  = array();
		$sum   = 0.0;
		$wsum  = 0.0;
		$t0    = strtotime( $today );
		foreach ( $rows as $i => $r ) {
			$no = 'چک ' . KP_Jalali::fa( $i + 1 ) . ': ';
			if ( ! KP_Cheques::valid_sayad( $r['sayad_id'] ) ) {
				$errors[] = $no . 'شناسهٔ صیادی باید ۱۶ رقم باشد.';
			} elseif ( isset( $seen[ $r['sayad_id'] ] ) ) {
				$errors[] = $no . 'شناسهٔ صیادی تکراری است.';
			}
			$seen[ $r['sayad_id'] ] = 1;
			$sheba = KP_Cheques::normalize_sheba( $r['sheba'] );
			if ( '' === $sheba ) {
				$errors[] = $no . 'شمارهٔ شبا درست نیست (IR و ۲۴ رقم).';
			}
			if ( mb_strlen( trim( $r['holder'] ) ) < 3 ) {
				$errors[] = $no . 'نام صاحب حساب را بنویسید.';
			}
			if ( ! KP_Cheques::valid_national_id( $r['holder_nid'] ) ) {
				$errors[] = $no . 'کد ملی / شناسهٔ ملی صاحب حساب درست نیست.';
			}
			if ( $r['amount'] <= 0 ) {
				$errors[] = $no . 'مبلغ چک را بنویسید.';
			}
			$due = KP_Jalali::parse( $r['due'] );
			if ( '' === $due ) {
				$errors[] = $no . 'تاریخ سررسید را به شکل ۱۴۰۵/۰۸/۲۵ بنویسید.';
			} elseif ( strtotime( $due ) < $t0 ) {
				$errors[] = $no . 'تاریخ سررسید گذشته است.';
			}
			$bank = '' !== $sheba ? KP_Cheques::bank_from_sheba( $sheba ) : '';
			$sum += $r['amount'];
			if ( '' !== $due ) {
				$wsum += $r['amount'] * ( ( strtotime( $due ) - $t0 ) / DAY_IN_SECONDS );
			}
			$clean[] = array_merge( $r, array( 'sheba' => $sheba, 'bank' => '' !== $bank ? $bank : $r['bank'], 'due_date' => $due ) );
		}
		$eps = $decimals > 0 ? pow( 10, -$decimals ) : 1;
		if ( abs( $sum - $total ) > $eps ) {
			$errors[] = 'جمع مبلغ چک‌ها (' . KP_Jalali::fa( number_format( $sum, $decimals ) ) . ') با مبلغ سپارش (' . KP_Jalali::fa( number_format( $total, $decimals ) ) . ') برابر نیست.';
		}
		if ( $sum > 0 && ! $errors ) {
			$avg     = $wsum / $sum;
			$allowed = ( strtotime( $allowed_due ) - $t0 ) / DAY_IN_SECONDS + $tolerance;
			if ( $avg > $allowed + 0.5 ) {
				$errors[] = 'رأس چک‌ها ' . KP_Jalali::fa( (int) round( $avg ) ) . ' روز است و از سررسید مجاز (' . KP_Jalali::fa( (int) round( $allowed ) ) . ' روز) دیرتر است. تاریخ چک‌ها را زودتر بگذارید یا مبلغ چک‌های زودتر را بیشتر کنید.';
			}
		}
		return array( $errors, $clean );
	}

	/* ---------- storage ---------- */

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'kp_cheques';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t       = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE $t (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			sayad_id varchar(16) NOT NULL DEFAULT '',
			serial varchar(40) NOT NULL DEFAULT '',
			bank varchar(80) NOT NULL DEFAULT '',
			branch varchar(120) NOT NULL DEFAULT '',
			holder varchar(160) NOT NULL DEFAULT '',
			holder_nid varchar(11) NOT NULL DEFAULT '',
			sheba varchar(26) NOT NULL DEFAULT '',
			amount decimal(20,2) NOT NULL DEFAULT 0,
			due_date date NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			image varchar(255) NOT NULL DEFAULT '',
			note text NULL,
			history longtext NULL,
			reminded tinyint(1) NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY order_id (order_id),
			KEY user_id (user_id),
			KEY status_due (status, due_date),
			KEY sayad_id (sayad_id)
		) $charset;" );
		update_option( 'kp_cheques_db', self::DB_VERSION );
	}

	public static function maybe_install() {
		if ( get_option( 'kp_cheques_db' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	private static function now() {
		return current_time( 'mysql' );
	}

	public static function insert( array $c ) {
		global $wpdb;
		$now = self::now();
		$row = array(
			'order_id'   => (int) $c['order_id'],
			'user_id'    => (int) $c['user_id'],
			'sayad_id'   => self::digits( $c['sayad_id'] ),
			'serial'     => sanitize_text_field( isset( $c['serial'] ) ? $c['serial'] : '' ),
			'bank'       => sanitize_text_field( $c['bank'] ),
			'branch'     => sanitize_text_field( isset( $c['branch'] ) ? $c['branch'] : '' ),
			'holder'     => sanitize_text_field( $c['holder'] ),
			'holder_nid' => self::digits( $c['holder_nid'] ),
			'sheba'      => self::normalize_sheba( $c['sheba'] ),
			'amount'     => (float) $c['amount'],
			'due_date'   => $c['due_date'],
			'status'     => 'pending',
			'history'    => wp_json_encode( array( array( 's' => 'pending', 't' => $now, 'by' => get_current_user_id() ) ) ),
			'created_at' => $now,
			'updated_at' => $now,
		);
		$wpdb->insert( self::table(), $row ); // phpcs:ignore
		return (int) $wpdb->insert_id;
	}

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) ); // phpcs:ignore
	}

	public static function for_order( $order_id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE order_id = %d ORDER BY due_date ASC, id ASC', $order_id ) ); // phpcs:ignore
	}

	public static function for_user( $user_id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE user_id = %d ORDER BY due_date DESC, id DESC', $user_id ) ); // phpcs:ignore
	}

	/** Admin list with simple filters: status, user, q (sayad/holder/order), due window. */
	public static function query( array $args = array() ) {
		global $wpdb;
		$where = array( '1=1' );
		$vals  = array();
		if ( ! empty( $args['status'] ) && isset( self::statuses()[ $args['status'] ] ) ) {
			$where[] = 'status = %s';
			$vals[]  = $args['status'];
		}
		if ( ! empty( $args['user_id'] ) ) {
			$where[] = 'user_id = %d';
			$vals[]  = (int) $args['user_id'];
		}
		if ( ! empty( $args['q'] ) ) {
			$q       = '%' . $wpdb->esc_like( $args['q'] ) . '%';
			$where[] = '(sayad_id LIKE %s OR holder LIKE %s OR serial LIKE %s OR order_id = %d)';
			array_push( $vals, $q, $q, $q, (int) self::digits( $args['q'] ) );
		}
		$today = current_time( 'Y-m-d' );
		if ( ! empty( $args['window'] ) ) {
			$open = "'" . implode( "','", array( 'pending', 'received', 'confirmed', 'deposited' ) ) . "'";
			if ( 'overdue' === $args['window'] ) {
				$where[] = "status IN ($open) AND due_date < %s";
				$vals[]  = $today;
			} elseif ( 'week' === $args['window'] ) {
				$where[] = "status IN ($open) AND due_date BETWEEN %s AND %s";
				array_push( $vals, $today, gmdate( 'Y-m-d', strtotime( $today . ' +7 days' ) ) );
			} elseif ( 'month' === $args['window'] ) {
				$where[] = "status IN ($open) AND due_date BETWEEN %s AND %s";
				array_push( $vals, $today, gmdate( 'Y-m-d', strtotime( $today . ' +30 days' ) ) );
			}
		}
		$limit = isset( $args['limit'] ) ? max( 1, (int) $args['limit'] ) : 200;
		$sql   = 'SELECT * FROM ' . self::table() . ' WHERE ' . implode( ' AND ', $where ) . ' ORDER BY due_date ASC, id ASC LIMIT ' . $limit;
		return $vals ? $wpdb->get_results( $wpdb->prepare( $sql, $vals ) ) : $wpdb->get_results( $sql ); // phpcs:ignore
	}

	/** Totals per status, optionally for one user. */
	public static function totals( $user_id = 0 ) {
		global $wpdb;
		$sql = 'SELECT status, COUNT(*) n, SUM(amount) s FROM ' . self::table() . ( $user_id ? $wpdb->prepare( ' WHERE user_id = %d', $user_id ) : '' ) . ' GROUP BY status'; // phpcs:ignore
		$out = array();
		foreach ( (array) $wpdb->get_results( $sql ) as $r ) { // phpcs:ignore
			$out[ $r->status ] = array( 'n' => (int) $r->n, 's' => (float) $r->s );
		}
		return $out;
	}

	public static function set_status( $id, $status, $note = '' ) {
		global $wpdb;
		$c = self::get( $id );
		if ( ! $c || ! isset( self::statuses()[ $status ] ) ) {
			return false;
		}
		$hist   = json_decode( (string) $c->history, true );
		$hist   = is_array( $hist ) ? $hist : array();
		$hist[] = array( 's' => $status, 't' => self::now(), 'by' => get_current_user_id(), 'n' => sanitize_text_field( $note ) );
		$wpdb->update( // phpcs:ignore
			self::table(),
			array( 'status' => $status, 'history' => wp_json_encode( $hist ), 'updated_at' => self::now() ),
			array( 'id' => (int) $id )
		);
		if ( $status !== $c->status ) {
			do_action( 'kp_cheque_status_changed', (int) $id, $status, $c->status );
		}
		return true;
	}

	/** $file is relative to the private upload dir (see private_dir()). */
	public static function set_image( $id, $file ) {
		global $wpdb;
		$wpdb->update( self::table(), array( 'image' => (string) $file, 'updated_at' => self::now() ), array( 'id' => (int) $id ) ); // phpcs:ignore
	}

	/** Cheque images live outside the media library, with unguessable names and no listing. */
	public static function private_dir() {
		$up  = wp_upload_dir();
		$dir = trailingslashit( $up['basedir'] ) . 'kp-cheques';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore
			file_put_contents( $dir . '/index.php', '<?php // Silence.' ); // phpcs:ignore
		}
		return $dir;
	}

	/** Can the current user see this cheque? Owner or shop manager. */
	public static function can_view( $c ) {
		return $c && ( (int) $c->user_id === get_current_user_id() || current_user_can( 'manage_woocommerce' ) );
	}

	public static function mark_reminded( $id ) {
		global $wpdb;
		$wpdb->update( self::table(), array( 'reminded' => 1 ), array( 'id' => (int) $id ) ); // phpcs:ignore
	}

	/** Sayad ID already used on another live cheque? */
	public static function sayad_in_use( $sayad ) {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table() . " WHERE sayad_id = %s AND status NOT IN ('cancelled','returned') LIMIT 1", self::digits( $sayad ) ) ); // phpcs:ignore
	}

	/* ---------- credit ---------- */

	public static function credit_limit( $user_id ) {
		return max( 0, (float) get_user_meta( $user_id, 'kp_credit_limit', true ) );
	}

	/** Amount of the user's cheques that are not yet cleared (bounced counts too). */
	public static function credit_used( $user_id ) {
		$used = 0.0;
		foreach ( self::totals( $user_id ) as $status => $t ) {
			if ( in_array( $status, self::open_statuses(), true ) ) {
				$used += $t['s'];
			}
		}
		return $used;
	}

	/** Remaining credit; null when the user has no limit (0 when an approved credit is required). */
	public static function credit_left( $user_id ) {
		$limit = self::credit_limit( $user_id );
		if ( $limit <= 0 ) {
			return class_exists( 'KP_Credit' ) && KP_Credit::required() ? 0.0 : null;
		}
		return max( 0, $limit - self::credit_used( $user_id ) );
	}

	/** Days until due (negative = overdue). */
	public static function days_left( $due_date ) {
		$tz    = wp_timezone();
		$today = new DateTimeImmutable( 'today', $tz );
		$due   = new DateTimeImmutable( $due_date, $tz );
		return (int) $today->diff( $due )->format( '%r%a' );
	}

	public static function badge( $status ) {
		return '<span class="kp-badge kp-badge--' . esc_attr( $status ) . '">' . esc_html( self::status_label( $status ) ) . '</span>';
	}
}
