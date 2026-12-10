<?php
defined( 'ABSPATH' ) || exit;

/**
 * فاکتورهای فروش حضوری — invoices that a sales supervisor (سرپرست فروش) enters for a marketer's
 * sale made outside the website. The invoice number is the accounting system's number (unique),
 * the voucher number (شمارهٔ سند) and a scan of the document can be attached.
 *
 *  - Lifecycle: draft (پیش‌نویس) → registered (ثبت‌شده) → cancelled (لغوشده); a draft can be
 *    cancelled too. Nothing is ever deleted.
 *  - Registering opens one commission row (kind invoice, source_ref invoice:{id}, status pending)
 *    with the marketer's rate at that moment (personal → level → default). Someone with the
 *    finance capability (kp_spm_payouts) approves it; payment is the usual payout flow.
 *  - Editing a registered invoice whose commission is not paid yet rewrites the commission row
 *    (conditional UPDATE, back to pending, ledger log); once paid only non-financial fields change.
 *  - Cancelling voids an unpaid commission; a paid one is only annotated (same rule as orders).
 *  - Each registration / financial edit is a versioned sale_success event (sale_success:invoice:{id}:{ver});
 *    the previous version is reversed first, so stats, points, missions and rankings stay exact.
 */
class KP_Spm_Invoices {

	const CAP      = 'kp_spm_invoices';
	const ROLE     = 'kp_sales_supervisor';
	const PAGE     = 'kp-invoices';
	const DIR      = 'kp-invoices';
	const PER_PAGE = 50;
	const MAX_FILE = 5242880; // 5 MB
	const MAX_DAYS = 365;     // how far back an invoice date may go
	const DAILY_MAX = 20;     // drafts a marketer may send per day from the site

	/* ---------- vocabulary ---------- */

	public static function statuses() {
		return array(
			'draft'      => __( 'پیش‌نویس', 'koushaplus' ),
			'registered' => __( 'ثبت‌شده', 'koushaplus' ),
			'cancelled'  => __( 'لغوشده', 'koushaplus' ),
		);
	}

	public static function status_label( $s ) {
		$m = self::statuses();
		return isset( $m[ $s ] ) ? $m[ $s ] : $s;
	}

	/** Fields that change money, stats or attribution. */
	public static function financial_fields() {
		return array( 'invoice_no', 'invoice_date', 'marketer_id', 'customer_id', 'amount' );
	}

	/* ---------- pure helpers (unit-tested) ---------- */

	/** Accounting number: Latin digits, upper case, no spaces; A-Z 0-9 / - _ . ; ≤ 40. '' = invalid. */
	public static function clean_no( $s ) {
		$s = strtoupper( preg_replace( '/\s+/u', '', KP_Auth::normalize_digits( trim( (string) $s ) ) ) );
		return preg_match( '#^[A-Z0-9][A-Z0-9/\-_.]{0,39}$#', $s ) ? $s : '';
	}

	public static function can_move( $from, $to ) {
		$ok = array(
			'draft'      => array( 'registered', 'cancelled' ),
			'registered' => array( 'cancelled' ),
		);
		return isset( $ok[ $from ] ) && in_array( $to, $ok[ $from ], true );
	}

	/** Event dedupe key of one version of an invoice sale. */
	public static function sale_key( $id, $ver ) {
		return KP_Spm_Events::key( 'sale_success', 'invoice', (int) $id, (int) $ver );
	}

	/** Changed field names between the stored invoice and new data (only keys present in $new). */
	public static function changes( array $old, array $new ) {
		$out = array();
		foreach ( $new as $k => $v ) {
			if ( ! array_key_exists( $k, $old ) ) {
				continue;
			}
			$a = $old[ $k ];
			$same = in_array( $k, array( 'amount' ), true ) ? abs( (float) $a - (float) $v ) < 0.001 : ( in_array( $k, array( 'marketer_id', 'customer_id' ), true ) ? (int) $a === (int) $v : (string) $a === (string) $v );
			if ( ! $same ) {
				$out[] = $k;
			}
		}
		return $out;
	}

	/** What may change: registered + commission paid → only non-financial fields; cancelled → nothing. */
	public static function allowed( $status, $paid, array $changed ) {
		if ( 'cancelled' === $status ) {
			return ! $changed;
		}
		if ( 'registered' === $status && $paid ) {
			return ! array_intersect( $changed, self::financial_fields() );
		}
		return true;
	}

	/**
	 * Form input → array( data, errors ). $in: invoice_no, voucher_no, jdate (Jalali), marketer_id,
	 * amount, customer_mobile, customer_name, note. $marketers: allowed marketer IDs. $today: Y-m-d.
	 */
	public static function sanitize( array $in, array $marketers, $today ) {
		$g   = function ( $k ) use ( $in ) {
			return isset( $in[ $k ] ) && is_scalar( $in[ $k ] ) ? trim( (string) $in[ $k ] ) : '';
		};
		$err = array();
		$d   = array();
		$d['invoice_no'] = self::clean_no( $g( 'invoice_no' ) );
		if ( '' === $d['invoice_no'] ) {
			$err[] = __( 'شمارهٔ فاکتور (همان شمارهٔ حسابداری) را درست وارد کنید: فقط رقم، حروف لاتین و / - _ . تا ۴۰ نویسه.', 'koushaplus' );
		}
		$v               = $g( 'voucher_no' );
		$d['voucher_no'] = '' === $v ? '' : self::clean_no( $v );
		if ( '' !== $v && '' === $d['voucher_no'] ) {
			$err[] = __( 'شمارهٔ سند نامعتبر است.', 'koushaplus' );
		}
		$d['invoice_date'] = KP_Jalali::parse( $g( 'jdate' ) );
		if ( '' === $d['invoice_date'] ) {
			$err[] = __( 'تاریخ فاکتور را به شکل ۱۴۰۵/۰۹/۱۸ وارد کنید.', 'koushaplus' );
		} elseif ( $d['invoice_date'] > $today ) {
			$err[] = __( 'تاریخ فاکتور نمی‌تواند در آینده باشد.', 'koushaplus' );
		} elseif ( strtotime( $today ) - strtotime( $d['invoice_date'] ) > self::MAX_DAYS * 86400 ) {
			$err[] = __( 'تاریخ فاکتور بیش از یک سال پیش است.', 'koushaplus' );
		}
		$d['marketer_id'] = (int) $g( 'marketer_id' );
		if ( ! in_array( $d['marketer_id'], array_map( 'intval', $marketers ), true ) ) {
			$err[] = __( 'بازاریاب فعال را انتخاب کنید.', 'koushaplus' );
		}
		$a           = str_replace( array( ',', '٬', '،', ' ' ), '', KP_Auth::normalize_digits( $g( 'amount' ) ) );
		$d['amount'] = is_numeric( $a ) ? round( (float) $a, 2 ) : 0.0;
		if ( $d['amount'] <= 0 || $d['amount'] > 1e12 ) {
			$err[] = __( 'مبلغ مبنای پورسانت را وارد کنید (بیشتر از صفر).', 'koushaplus' );
		}
		$m                    = $g( 'customer_mobile' );
		$d['customer_mobile'] = '' === $m ? '' : KP_Auth::normalize_mobile( $m );
		if ( '' !== $m && '' === $d['customer_mobile'] ) {
			$err[] = __( 'موبایل مشتری نامعتبر است.', 'koushaplus' );
		}
		$d['customer_name'] = mb_substr( preg_replace( '/[\x00-\x1F<>]/u', '', $g( 'customer_name' ) ), 0, 120 );
		$d['note']          = mb_substr( preg_replace( '/[\x00-\x1F<>]/u', '', $g( 'note' ) ), 0, 255 );
		return array( $d, $err );
	}

	/* ---------- storage ---------- */

	public static function table() {
		return KP_Spm_Schema::table( 'kp_invoices' );
	}

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) ); // phpcs:ignore
	}

	public static function by_no( $no ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE invoice_no = %s', $no ) ); // phpcs:ignore
	}

	public static function commission_row( $inv ) {
		global $wpdb;
		if ( ! $inv || ! (int) $inv->commission_id ) {
			return null;
		}
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . KP_Marketer::table() . ' WHERE id = %d', $inv->commission_id ) ); // phpcs:ignore
	}

	/** Filtered list: array( rows, total, sums ). $a: status, marketer, s, from, to, page. */
	public static function query( array $a ) {
		global $wpdb;
		$w    = array( '1=1' );
		$args = array();
		if ( ! empty( $a['status'] ) && isset( self::statuses()[ $a['status'] ] ) ) {
			$w[]    = 'status = %s';
			$args[] = $a['status'];
		}
		$scope = array_key_exists( 'scope', $a ) ? $a['scope'] : KP_Spm_Teams::scope();
		if ( null !== $scope ) {
			$ids = array_filter( array_map( 'intval', (array) $scope ) );
			$w[] = $ids ? 'marketer_id IN (' . implode( ',', $ids ) . ')' : '1 = 0';
		}
		if ( ! empty( $a['review'] ) ) {
			$w[] = "status = 'draft' AND source = 'marketer'";
		}
		if ( ! empty( $a['marketer'] ) ) {
			$w[]    = 'marketer_id = %d';
			$args[] = (int) $a['marketer'];
		}
		if ( ! empty( $a['s'] ) ) {
			$like   = '%' . $wpdb->esc_like( (string) $a['s'] ) . '%';
			$w[]    = '(invoice_no LIKE %s OR voucher_no LIKE %s OR customer_name LIKE %s OR customer_mobile LIKE %s)';
			$args   = array_merge( $args, array( $like, $like, $like, $like ) );
		}
		if ( ! empty( $a['from'] ) ) {
			$w[]    = 'invoice_date >= %s';
			$args[] = $a['from'];
		}
		if ( ! empty( $a['to'] ) ) {
			$w[]    = 'invoice_date <= %s';
			$args[] = $a['to'];
		}
		$where = implode( ' AND ', $w );
		$t     = self::table();
		$page  = max( 1, (int) ( isset( $a['page'] ) ? $a['page'] : 1 ) );
		$sql   = "SELECT * FROM $t WHERE $where ORDER BY invoice_date DESC, id DESC LIMIT %d OFFSET %d";
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $args, array( self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE ) ) ) ); // phpcs:ignore
		$agg   = "SELECT COUNT(*) n, COALESCE(SUM(CASE WHEN status = 'registered' THEN amount END),0) amount, COALESCE(SUM(CASE WHEN status = 'registered' THEN commission END),0) commission FROM $t WHERE $where";
		$sum   = $args ? $wpdb->get_row( $wpdb->prepare( $agg, $args ) ) : $wpdb->get_row( $agg ); // phpcs:ignore
		return array( (array) $rows, $sum ? (int) $sum->n : 0, $sum );
	}

	/** Registered invoices whose commission waits for finance approval. */
	public static function pending_approval( $limit = 100 ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT i.*, c.amount c_amount FROM ' . self::table() . ' i JOIN ' . KP_Marketer::table() . " c ON c.id = i.commission_id WHERE i.status = 'registered' AND c.kind = 'invoice' AND c.status = 'pending' ORDER BY i.id ASC LIMIT %d", $limit ) ); // phpcs:ignore
	}

	/** Registered customer for a mobile (0 = none). */
	public static function customer_for( $mobile ) {
		if ( '' === (string) $mobile ) {
			return 0;
		}
		$u = KP_Auth::find_user_by_mobile( $mobile );
		return $u ? (int) $u->ID : 0;
	}

	/** First purchase of a registered customer, or repeat (also for walk-in customers without an account). */
	private static function outcome( $inv ) {
		global $wpdb;
		$cid = (int) $inv->customer_id;
		if ( ! $cid ) {
			return 'repeat';
		}
		$earlier = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE customer_id = %d AND status = 'registered' AND id <> %d", $cid, $inv->id ) ); // phpcs:ignore
		if ( $earlier ) {
			return 'repeat';
		}
		$orders = function_exists( 'wc_get_orders' ) ? wc_get_orders( array( 'customer_id' => $cid, 'status' => array( 'wc-completed' ), 'limit' => 1, 'return' => 'ids' ) ) : array();
		return $orders ? 'repeat' : 'first';
	}

	private static function ledger_note( $inv ) {
		$s = sprintf( 'فاکتور %s', $inv->invoice_no );
		if ( '' !== (string) $inv->customer_name ) {
			$s .= ' — ' . $inv->customer_name;
		}
		if ( '' !== (string) $inv->voucher_no ) {
			$s .= ' — سند ' . $inv->voucher_no;
		}
		return mb_substr( $s, 0, 255 );
	}

	private static function event_at( $ymd ) {
		return $ymd === current_time( 'Y-m-d' ) ? current_time( 'mysql' ) : $ymd . ' 12:00:00';
	}

	/* ---------- events (stats, points, missions, rankings) ---------- */

	private static function sale_event( $inv ) {
		if ( ! class_exists( 'KP_Spm_Events' ) ) {
			return;
		}
		KP_Spm_Events::record( (int) $inv->marketer_id, 'sale_success', array(
			'subject_type' => 'invoice',
			'subject_id'   => (int) $inv->id,
			'outcome'      => self::outcome( $inv ),
			'source'       => 'admin',
			'amount'       => (float) $inv->amount,
			'meta'         => array( 'invoice_no' => $inv->invoice_no, 'ver' => (int) $inv->ver ),
			'dedupe'       => self::sale_key( $inv->id, $inv->ver ),
			'at'           => self::event_at( $inv->invoice_date ),
		) );
	}

	/** Take back exactly what version $ver counted. An edit is dated like the sale so the day nets to zero. */
	private static function reverse_event( $inv, $ver, $why ) {
		if ( ! class_exists( 'KP_Spm_Events' ) ) {
			return;
		}
		$sale = KP_Spm_Events::by_key( self::sale_key( $inv->id, $ver ) );
		if ( ! $sale ) {
			return;
		}
		KP_Spm_Events::record( (int) $sale->user_id, 'sale_reversed', array(
			'subject_type' => 'invoice',
			'subject_id'   => (int) $inv->id,
			'outcome'      => $why,
			'source'       => 'admin',
			'amount'       => (float) $sale->amount,
			'meta'         => array( 'invoice_no' => $inv->invoice_no, 'ver' => (int) $ver, 'reverses' => $sale->dedupe_key ),
			'dedupe'       => KP_Spm_Events::key( 'sale_reversed', 'invoice', (int) $inv->id, (int) $ver ),
			'at'           => 'edited' === $why ? $sale->created_at : current_time( 'mysql' ),
		) );
	}

	/* ---------- actions (return the invoice ID or WP_Error) ---------- */

	private static function err( $msg ) {
		return new WP_Error( 'kp_invoice', $msg );
	}

	/** Resolve the customer and check it does not belong to another marketer. */
	private static function with_customer( array $d, $generic = false ) {
		$d['customer_id'] = self::customer_for( $d['customer_mobile'] );
		if ( $d['customer_id'] ) {
			$owner = (int) KP_Marketer::marketer_of( $d['customer_id'] );
			if ( $owner && $owner !== (int) $d['marketer_id'] ) {
				if ( $generic ) { // a marketer must not learn who owns the customer
					return self::err( 'این مشتری در سایت به بازاریاب دیگری وابسته است؛ فاکتور او به نام شما ثبت نمی‌شود.' );
				}
				return self::err( sprintf( 'این مشتری در سایت به بازاریاب «%s» وابسته است؛ فاکتور او را به نام همان بازاریاب ثبت کنید.', KP_Marketer::name_of( $owner ) ) );
			}
			if ( '' === $d['customer_name'] ) {
				$d['customer_name'] = mb_substr( KP_Marketer::customer_label( $d['customer_id'] ), 0, 120 );
			}
		}
		return $d;
	}

	private static function dup_no( $no, $id ) {
		$x = self::by_no( $no );
		return $x && (int) $x->id !== (int) $id;
	}

	public static function create_draft( array $d, array $file = array(), $source = 'admin' ) {
		global $wpdb;
		$d = self::with_customer( $d, 'marketer' === $source );
		if ( is_wp_error( $d ) ) {
			return $d;
		}
		if ( self::dup_no( $d['invoice_no'], 0 ) ) {
			return self::err( 'فاکتوری با این شماره قبلاً ثبت شده است.' );
		}
		$now = current_time( 'mysql' );
		$row = $d + array(
			'status'     => 'draft',
			'source'     => 'marketer' === $source ? 'marketer' : 'admin',
			'created_by' => get_current_user_id(),
			'updated_by' => get_current_user_id(),
			'created_at' => $now,
			'updated_at' => $now,
		);
		if ( $file ) {
			$row['file']      = $file[0];
			$row['file_name'] = $file[1];
		}
		if ( ! $wpdb->insert( self::table(), $row ) ) { // phpcs:ignore
			return self::err( 'ذخیرهٔ فاکتور ناموفق بود (شاید شماره تکراری است).' );
		}
		$id = (int) $wpdb->insert_id;
		KP_Spm_Audit::log( 'spm_invoice_save', 'invoice', $id, null, $row );
		return $id;
	}

	/** Edit a draft or a registered invoice. */
	public static function update( $id, array $d, array $file = array() ) {
		global $wpdb;
		$inv = self::get( $id );
		if ( ! $inv ) {
			return self::err( 'فاکتور یافت نشد.' );
		}
		$d = self::with_customer( $d );
		if ( is_wp_error( $d ) ) {
			return $d;
		}
		$row     = self::commission_row( $inv );
		$paid    = $row && 'paid' === $row->status;
		$changed = self::changes( (array) $inv, $d );
		if ( ! self::allowed( $inv->status, $paid, $changed ) ) {
			return self::err( 'cancelled' === $inv->status ? 'فاکتور لغوشده قابل ویرایش نیست.' : 'پورسانت این فاکتور پرداخت شده است؛ فقط شمارهٔ سند، نام مشتری، توضیح و فایل سند قابل تغییر است.' );
		}
		if ( in_array( 'invoice_no', $changed, true ) && self::dup_no( $d['invoice_no'], $id ) ) {
			return self::err( 'فاکتوری با این شماره قبلاً ثبت شده است.' );
		}
		if ( $file ) {
			$d['file']      = $file[0];
			$d['file_name'] = $file[1];
			$changed[]      = 'file';
		}
		if ( ! $changed ) {
			return (int) $id;
		}
		$now             = current_time( 'mysql' );
		$d['updated_by'] = get_current_user_id();
		$d['updated_at'] = $now;
		$fin             = 'registered' === $inv->status && array_intersect( $changed, array( 'invoice_date', 'marketer_id', 'customer_id', 'amount' ) );

		if ( ! $fin ) {
			$n = $wpdb->update( self::table(), $d, array( 'id' => $id, 'status' => $inv->status, 'ver' => $inv->ver ) ); // phpcs:ignore
			if ( 1 !== (int) $n ) {
				return self::err( 'فاکتور در این فاصله تغییر کرد؛ دوباره باز کنید.' );
			}
			if ( $row && 'paid' !== $row->status ) {
				$new = self::get( $id );
				$wpdb->update( KP_Marketer::table(), array( 'note' => self::ledger_note( $new ), 'updated_at' => $now ), array( 'id' => $row->id ) ); // phpcs:ignore
			}
			KP_Spm_Audit::log( 'spm_invoice_save', 'invoice', $id, self::audit_view( $inv ), self::audit_view( self::get( $id ) ), implode( ',', $changed ) );
			return (int) $id;
		}

		// Registered, money changes: commission row first (only while unpaid), then the invoice, atomically.
		if ( (int) $d['marketer_id'] !== (int) $inv->marketer_id && ! KP_Marketer::is_marketer( $d['marketer_id'] ) ) {
			return self::err( 'بازاریاب نامعتبر است.' );
		}
		$rate            = (int) $d['marketer_id'] !== (int) $inv->marketer_id ? KP_Marketer::rate_of( $d['marketer_id'] ) : (float) $inv->rate;
		$amt             = KP_Marketer::amount_of( $d['amount'], $rate, wc_get_price_decimals() );
		$d['rate']       = $rate;
		$d['commission'] = $amt;
		$d['ver']        = (int) $inv->ver + 1;
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore
		if ( $row ) {
			// Row lock: a payout running now either finished before (→ paid, refused here) or waits for COMMIT.
			$st = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . KP_Marketer::table() . ' WHERE id = %d FOR UPDATE', $row->id ) ); // phpcs:ignore
			if ( ! in_array( $st, array( 'pending', 'approved' ), true ) ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore
				return self::err( 'پورسانت این فاکتور در این فاصله پرداخت یا باطل شد؛ ویرایش مالی ممکن نیست.' );
			}
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . KP_Marketer::table() . " SET marketer_id = %d, customer_id = %d, base = %f, rate = %f, amount = %f, status = 'pending', updated_at = %s WHERE id = %d AND kind = 'invoice' AND status IN ('pending','approved')", $d['marketer_id'], $d['customer_id'], $d['amount'], $rate, $amt, $now, $row->id ) ); // phpcs:ignore
			$row->status = $st;
		}
		$n2 = $wpdb->update( self::table(), $d, array( 'id' => $id, 'status' => 'registered', 'ver' => $inv->ver ) ); // phpcs:ignore
		if ( 1 !== (int) $n2 ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore
			return self::err( 'فاکتور در این فاصله تغییر کرد؛ دوباره باز کنید.' );
		}
		$wpdb->query( 'COMMIT' ); // phpcs:ignore
		$new = self::get( $id );
		if ( $row ) {
			$wpdb->update( KP_Marketer::table(), array( 'note' => self::ledger_note( $new ) ), array( 'id' => $row->id ) ); // phpcs:ignore
			KP_Marketer::log_change( $row->id, 0, $row->status, 'pending', $row->amount, $amt, 'ویرایش فاکتور ' . $new->invoice_no . ' (' . implode( '، ', array_map( array( __CLASS__, 'field_label' ), $changed ) ) . ')' );
		}
		self::reverse_event( $inv, (int) $inv->ver, 'edited' );
		self::sale_event( $new );
		KP_Spm_Audit::log( 'spm_invoice_edit', 'invoice', $id, self::audit_view( $inv ), self::audit_view( $new ), implode( ',', $changed ) );
		return (int) $id;
	}

	/** Draft → registered: snapshot the rate, open the commission row (pending, or approved by finance). */
	public static function register( $id, $approve = false ) {
		global $wpdb;
		$inv = self::get( $id );
		if ( ! $inv || 'draft' !== $inv->status ) {
			return self::err( 'فقط پیش‌نویس قابل ثبت نهایی است.' );
		}
		if ( ! KP_Marketer::enabled() ) {
			return self::err( 'کد بازاریاب در تنظیمات خاموش است؛ پورسانتی ثبت نمی‌شود.' );
		}
		if ( ! KP_Marketer::is_marketer( $inv->marketer_id ) || ! KP_Marketer::is_active( $inv->marketer_id ) ) {
			return self::err( 'کد این بازاریاب غیرفعال است؛ فاکتور ثبت نمی‌شود.' );
		}
		$rate = KP_Marketer::rate_of( $inv->marketer_id );
		$amt  = KP_Marketer::amount_of( $inv->amount, $rate, wc_get_price_decimals() );
		$now  = current_time( 'mysql' );
		$n    = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET status = 'registered', ver = 1, rate = %f, commission = %f, registered_at = %s, updated_at = %s, updated_by = %d WHERE id = %d AND status = 'draft'", $rate, $amt, $now, $now, get_current_user_id(), $id ) ); // phpcs:ignore
		if ( 1 !== (int) $n ) {
			return self::err( 'وضعیت فاکتور در این فاصله تغییر کرد.' );
		}
		$inv    = self::get( $id );
		$status = $approve && KP_Spm_Audit::can_pay() ? 'approved' : 'pending';
		$ok     = $wpdb->insert( KP_Marketer::table(), array( // phpcs:ignore
			'kind'        => 'invoice',
			'source_ref'  => 'invoice:' . (int) $id,
			'marketer_id' => (int) $inv->marketer_id,
			'customer_id' => (int) $inv->customer_id,
			'order_id'    => 0,
			'base'        => (float) $inv->amount,
			'rate'        => $rate,
			'amount'      => $amt,
			'status'      => $status,
			'note'        => self::ledger_note( $inv ),
			'created_at'  => $now,
			'updated_at'  => $now,
		) );
		$cid = $ok ? (int) $wpdb->insert_id : (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . KP_Marketer::table() . ' WHERE source_ref = %s', 'invoice:' . (int) $id ) ); // phpcs:ignore
		if ( ! $cid ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET status = 'draft', ver = 0, rate = 0, commission = 0, registered_at = NULL WHERE id = %d AND status = 'registered'", $id ) ); // phpcs:ignore
			return self::err( 'ثبت پورسانت ناموفق بود؛ فاکتور پیش‌نویس ماند.' );
		}
		$wpdb->update( self::table(), array( 'commission_id' => $cid ), array( 'id' => $id ) ); // phpcs:ignore
		if ( $ok ) {
			KP_Marketer::log_change( $cid, 0, '', $status, 0, $amt, 'ثبت فاکتور ' . $inv->invoice_no . ( 'approved' === $status ? ' و تأیید مالی' : '' ) );
			if ( class_exists( 'KP_Spm_Stats' ) && KP_Spm::enabled() ) {
				KP_Spm_Stats::apply( (int) $inv->marketer_id, current_time( 'Y-m-d' ), array( 'commission' => $amt ) );
			}
		}
		$inv = self::get( $id );
		self::sale_event( $inv );
		KP_Spm_Audit::log( 'spm_invoice_register', 'invoice', $id, null, self::audit_view( $inv ), 'approved' === $status ? 'approved' : '' );
		return (int) $id;
	}

	/** Cancel with a reason. Unpaid commission → void; paid commission → annotated only. */
	public static function cancel( $id, $reason ) {
		global $wpdb;
		$inv    = self::get( $id );
		$reason = mb_substr( sanitize_text_field( (string) $reason ), 0, 255 );
		if ( ! $inv || ! self::can_move( $inv->status, 'cancelled' ) ) {
			return self::err( 'این فاکتور قابل لغو نیست.' );
		}
		if ( mb_strlen( $reason ) < 5 ) {
			return self::err( 'دلیل لغو را بنویسید (دست‌کم ۵ نویسه).' );
		}
		$now = current_time( 'mysql' );
		$n   = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET status = 'cancelled', cancel_reason = %s, cancelled_at = %s, updated_at = %s, updated_by = %d WHERE id = %d AND status = %s", $reason, $now, $now, get_current_user_id(), $id, $inv->status ) ); // phpcs:ignore
		if ( 1 !== (int) $n ) {
			return self::err( 'وضعیت فاکتور در این فاصله تغییر کرد.' );
		}
		$note = '';
		if ( 'registered' === $inv->status ) {
			$row = self::commission_row( $inv );
			if ( $row && 'paid' === $row->status ) {
				$wpdb->update( KP_Marketer::table(), array( 'note' => mb_substr( $row->note . ' — فاکتور پس از پرداخت لغو شد', 0, 255 ), 'updated_at' => $now ), array( 'id' => $row->id, 'status' => 'paid' ) ); // phpcs:ignore
				KP_Marketer::log_change( $row->id, 0, 'paid', 'paid', $row->amount, $row->amount, 'فاکتور ' . $inv->invoice_no . ' پس از پرداخت پورسانت لغو شد: ' . $reason );
				$note = 'paid';
			} elseif ( $row ) {
				$v = $wpdb->query( $wpdb->prepare( 'UPDATE ' . KP_Marketer::table() . " SET status = 'void', updated_at = %s WHERE id = %d AND status IN ('pending','approved')", $now, $row->id ) ); // phpcs:ignore
				if ( 1 === (int) $v ) {
					KP_Marketer::log_change( $row->id, 0, $row->status, 'void', $row->amount, $row->amount, 'لغو فاکتور ' . $inv->invoice_no . ': ' . $reason );
				}
			}
			self::reverse_event( $inv, (int) $inv->ver, 'cancelled' );
		}
		KP_Spm_Audit::log( 'spm_invoice_cancel', 'invoice', $id, self::audit_view( $inv ), self::audit_view( self::get( $id ) ), $reason );
		return 'paid' === $note ? self::err( 'فاکتور لغو شد، اما پورسانت آن پیش‌تر پرداخت شده بود؛ بازپس‌گیری مبلغ با واحد مالی است.' ) : (int) $id;
	}

	/** Finance approval: pending → approved (payable). */
	public static function approve( $id ) {
		global $wpdb;
		$inv = self::get( $id );
		$row = self::commission_row( $inv );
		if ( ! $inv || 'registered' !== $inv->status || ! $row ) {
			return self::err( 'فاکتور ثبت‌شده یافت نشد.' );
		}
		$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . KP_Marketer::table() . " SET status = 'approved', updated_at = %s WHERE id = %d AND kind = 'invoice' AND status = 'pending'", current_time( 'mysql' ), $row->id ) ); // phpcs:ignore
		if ( 1 !== (int) $n ) {
			return self::err( 'پورسانت این فاکتور در انتظار تأیید نیست.' );
		}
		KP_Marketer::log_change( $row->id, 0, 'pending', 'approved', $row->amount, $row->amount, 'تأیید مالی فاکتور ' . $inv->invoice_no );
		KP_Spm_Audit::log( 'spm_invoice_approve', 'invoice', $id, array( 'commission' => 'pending' ), array( 'commission' => 'approved', 'amount' => (float) $row->amount ) );
		return (int) $id;
	}

	public static function field_label( $f ) {
		$m = array(
			'invoice_no'      => 'شمارهٔ فاکتور',
			'voucher_no'      => 'شمارهٔ سند',
			'invoice_date'    => 'تاریخ',
			'marketer_id'     => 'بازاریاب',
			'customer_id'     => 'مشتری',
			'customer_mobile' => 'موبایل مشتری',
			'customer_name'   => 'نام مشتری',
			'amount'          => 'مبلغ',
			'note'            => 'توضیح',
			'file'            => 'فایل سند',
		);
		return isset( $m[ $f ] ) ? $m[ $f ] : $f;
	}

	private static function audit_view( $inv ) {
		if ( ! $inv ) {
			return null;
		}
		$v = (array) $inv;
		unset( $v['updated_at'], $v['updated_by'] );
		return $v;
	}

	/* ---------- document file (kept outside the media library, not publicly listed) ---------- */

	public static function dir() {
		$u = wp_upload_dir( null, false );
		return trailingslashit( $u['basedir'] ) . self::DIR;
	}

	private static function protect_dir( $dir ) {
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" ); // phpcs:ignore
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore
		}
	}

	/** Stored file names look like 32 random letters/digits + extension. */
	public static function valid_file( $name ) {
		return (bool) preg_match( '/^[A-Za-z0-9]{32}\.(jpg|jpeg|png|pdf)$/', (string) $name );
	}

	/** Uploaded scan → array( stored, original ) | array() (none) | WP_Error. */
	private static function take_file( $field ) {
		if ( empty( $_FILES[ $field ] ) || empty( $_FILES[ $field ]['name'] ) ) { // phpcs:ignore
			return array();
		}
		$f = $_FILES[ $field ]; // phpcs:ignore
		if ( UPLOAD_ERR_OK !== (int) $f['error'] || ! is_uploaded_file( $f['tmp_name'] ) ) {
			return self::err( 'بارگذاری فایل سند ناموفق بود.' );
		}
		if ( (int) $f['size'] > self::MAX_FILE ) {
			return self::err( 'فایل سند حداکثر ۵ مگابایت باشد.' );
		}
		$ft = wp_check_filetype_and_ext( $f['tmp_name'], $f['name'], array( 'jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf' ) );
		if ( empty( $ft['ext'] ) ) {
			return self::err( 'فایل سند باید JPG، PNG یا PDF باشد.' );
		}
		$dir = self::dir();
		if ( ! wp_mkdir_p( $dir ) ) {
			return self::err( 'پوشهٔ اسناد ساخته نشد.' );
		}
		self::protect_dir( $dir );
		$name = wp_generate_password( 32, false, false ) . '.' . $ft['ext'];
		if ( ! move_uploaded_file( $f['tmp_name'], $dir . '/' . $name ) ) {
			return self::err( 'ذخیرهٔ فایل سند ناموفق بود.' );
		}
		return array( $name, mb_substr( sanitize_file_name( wp_unslash( $f['name'] ) ), 0, 120 ) );
	}

	public static function file_url( $inv ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=kp_spm_invoice_file&id=' . (int) $inv->id ), 'kp_spm_invoice_file_' . (int) $inv->id );
	}

	/* ---------- hooks ---------- */

	public static function can() {
		return current_user_can( self::CAP );
	}

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 64 );
		add_action( 'admin_post_kp_spm_invoice_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_kp_spm_invoice_cancel', array( __CLASS__, 'handle_cancel' ) );
		add_action( 'admin_post_kp_spm_invoice_approve', array( __CLASS__, 'handle_approve' ) );
		add_action( 'admin_post_kp_spm_invoice_file', array( __CLASS__, 'handle_file' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle_front' ) );
	}

	/** Marketer-submitted drafts waiting for the current user (their team, or everyone). */
	public static function to_review() {
		list( , $n ) = self::query( array( 'review' => 1, 'page' => 1 ) );
		return $n;
	}

	/** May this marketer enter invoices from the site? */
	public static function front_on( $uid ) {
		return KP_Spm::on( 'invoices' ) && KP_Spm::on( 'invoice_entry' ) && KP_Marketer::is_active( $uid );
	}

	/** Pure: drafts a marketer may still send today (anti-flood). */
	public static function quota_left( $sent_today, $max = self::DAILY_MAX ) {
		return max( 0, (int) $max - (int) $sent_today );
	}

	/** Marketer panel forms: add (always a draft for themself) and withdraw (own pending draft). */
	public static function handle_front() {
		if ( empty( $_POST['kp_inv_do'] ) || ! is_user_logged_in() ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		global $wpdb;
		$uid = get_current_user_id();
		$url = wc_get_account_endpoint_url( KP_Marketer::EP );
		$go  = function ( $msg, $type ) use ( $url ) {
			wc_add_notice( $msg, $type );
			wp_safe_redirect( $url . '#kp-invoices' );
			exit;
		};
		if ( ! isset( $_POST['kp_inv_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['kp_inv_nonce'] ) ), 'kp_inv_' . $uid ) || ! self::front_on( $uid ) ) {
			$go( __( 'نشست منقضی شده یا این امکان برای شما فعال نیست.', 'koushaplus' ), 'error' );
		}
		$do = sanitize_key( wp_unslash( $_POST['kp_inv_do'] ) );
		if ( 'withdraw' === $do ) {
			$inv = self::get( isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0 );
			if ( ! $inv || (int) $inv->marketer_id !== $uid || 'marketer' !== $inv->source || 'draft' !== $inv->status ) {
				$go( __( 'این فاکتور قابل پس گرفتن نیست.', 'koushaplus' ), 'error' );
			}
			$r = self::cancel( $inv->id, __( 'انصراف بازاریاب', 'koushaplus' ) );
			$go( is_wp_error( $r ) ? $r->get_error_message() : __( 'فاکتور پس گرفته شد.', 'koushaplus' ), is_wp_error( $r ) ? 'error' : 'success' );
		}
		if ( 'add' !== $do ) {
			$go( __( 'درخواست نامعتبر است.', 'koushaplus' ), 'error' );
		}
		$today = current_time( 'Y-m-d' );
		$sent  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE created_by = %d AND source = 'marketer' AND created_at >= %s", $uid, $today . ' 00:00:00' ) ); // phpcs:ignore
		if ( ! self::quota_left( $sent ) ) {
			$go( __( 'سقف ثبت فاکتور امروز پر شده است؛ فردا دوباره تلاش کنید.', 'koushaplus' ), 'error' );
		}
		$in = array( 'marketer_id' => $uid );
		foreach ( array( 'invoice_no', 'voucher_no', 'jdate', 'amount', 'customer_mobile', 'customer_name', 'note' ) as $k ) {
			$in[ $k ] = isset( $_POST[ 'kp_inv_' . $k ] ) && is_scalar( $_POST[ 'kp_inv_' . $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ 'kp_inv_' . $k ] ) ) : '';
		}
		list( $d, $err ) = self::sanitize( $in, array( $uid ), $today );
		if ( $err ) {
			$go( implode( ' ', $err ), 'error' );
		}
		$file = self::take_file( 'kp_inv_doc' );
		if ( is_wp_error( $file ) ) {
			$go( $file->get_error_message(), 'error' );
		}
		$r = self::create_draft( $d, $file, 'marketer' );
		if ( is_wp_error( $r ) ) {
			$go( $r->get_error_message(), 'error' );
		}
		$go( __( 'فاکتور برای بررسی سرپرست فروش فرستاده شد. پس از ثبت نهایی و تأیید مالی، پورسانت آن قابل پرداخت می‌شود.', 'koushaplus' ), 'success' );
	}

	/** Latest invoices of one marketer (any source). */
	public static function of_marketer( $uid, $limit = 20 ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE marketer_id = %d ORDER BY id DESC LIMIT %d', $uid, $limit ) ); // phpcs:ignore
	}

	public static function admin_menu() {
		if ( ! KP_Spm::on( 'invoices' ) ) {
			return;
		}
		$n = ( KP_Spm_Audit::can_pay() ? count( self::pending_approval() ) : 0 ) + ( current_user_can( self::CAP ) ? self::to_review() : 0 );
		add_submenu_page( KP_Admin::PARENT, __( 'فاکتورهای فروش بازاریابان', 'koushaplus' ), __( 'فاکتورهای فروش', 'koushaplus' ) . ( $n ? ' <span class="awaiting-mod">' . (int) $n . '</span>' : '' ), self::CAP, self::PAGE, array( 'KP_Spm_Invoices_View', 'render' ) );
	}

	public static function url( array $args = array() ) {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::PAGE ) );
	}

	private static function back( $msg, array $args = array(), $err = false ) {
		set_transient( 'kp_spm_inv_msg_' . get_current_user_id(), array( $err ? 'error' : 'success', $msg ), 120 );
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	public static function handle_save() {
		if ( ! self::can() || ! KP_Spm::on( 'invoices' ) ) {
			wp_die( esc_html__( 'دسترسی ندارید.', 'koushaplus' ) );
		}
		check_admin_referer( 'kp_spm_invoice_save' );
		$id  = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		$do  = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : 'draft';
		$in  = array();
		foreach ( array( 'invoice_no', 'voucher_no', 'jdate', 'marketer_id', 'amount', 'customer_mobile', 'customer_name', 'note' ) as $k ) {
			$in[ $k ] = isset( $_POST[ $k ] ) && is_scalar( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : '';
		}
		$inv = $id ? self::get( $id ) : null;
		if ( $inv && ! KP_Spm_Teams::in_scope( $inv->marketer_id ) ) {
			wp_die( esc_html__( 'این فاکتور مربوط به تیم شما نیست.', 'koushaplus' ) );
		}
		$ids = wp_list_pluck( KP_Spm_Teams::marketers( true ), 'ID' );
		if ( $inv ) {
			$ids[] = (int) $inv->marketer_id; // an existing invoice keeps its marketer even if the code was switched off later
		}
		list( $d, $err ) = self::sanitize( $in, $ids, current_time( 'Y-m-d' ) );
		$back = array( 'edit' => $id ? $id : 'new' );
		if ( $err ) {
			set_transient( 'kp_spm_inv_form_' . get_current_user_id(), $in, 300 );
			self::back( implode( ' ', $err ), $back, true );
		}
		$file = self::take_file( 'doc' );
		if ( is_wp_error( $file ) ) {
			set_transient( 'kp_spm_inv_form_' . get_current_user_id(), $in, 300 );
			self::back( $file->get_error_message(), $back, true );
		}
		$r = $inv ? self::update( $id, $d, $file ) : self::create_draft( $d, $file );
		if ( is_wp_error( $r ) ) {
			set_transient( 'kp_spm_inv_form_' . get_current_user_id(), $in, 300 );
			self::back( $r->get_error_message(), $back, true );
		}
		$id = (int) $r;
		if ( 'register' === $do && 'draft' === self::get( $id )->status ) {
			$x = self::register( $id, ! empty( $_POST['approve'] ) );
			if ( is_wp_error( $x ) ) {
				self::back( __( 'پیش‌نویس ذخیره شد، اما ثبت نهایی نشد:', 'koushaplus' ) . ' ' . $x->get_error_message(), array( 'view' => $id ), true );
			}
			self::back( __( 'فاکتور ثبت شد و پورسانت آن در دفتر پورسانت آمد.', 'koushaplus' ), array( 'view' => $id ) );
		}
		self::back( $inv && 'registered' === $inv->status ? __( 'تغییرات فاکتور ذخیره شد.', 'koushaplus' ) : __( 'پیش‌نویس ذخیره شد.', 'koushaplus' ), array( 'view' => $id ) );
	}

	public static function handle_cancel() {
		$id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		if ( ! self::can() ) {
			wp_die( esc_html__( 'دسترسی ندارید.', 'koushaplus' ) );
		}
		check_admin_referer( 'kp_spm_invoice_cancel_' . $id );
		$inv = self::get( $id );
		if ( ! $inv || ! KP_Spm_Teams::in_scope( $inv->marketer_id ) ) {
			wp_die( esc_html__( 'این فاکتور مربوط به تیم شما نیست.', 'koushaplus' ) );
		}
		$r = self::cancel( $id, isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : '' );
		if ( is_wp_error( $r ) ) {
			self::back( $r->get_error_message(), array( 'view' => $id ), true );
		}
		self::back( __( 'فاکتور لغو شد.', 'koushaplus' ), array( 'view' => $id ) );
	}

	public static function handle_approve() {
		if ( ! KP_Spm_Audit::can_pay() ) {
			wp_die( esc_html__( 'دسترسی ندارید.', 'koushaplus' ) );
		}
		check_admin_referer( 'kp_spm_invoice_approve' );
		$ids = isset( $_POST['ids'] ) ? array_filter( array_map( 'intval', (array) wp_unslash( $_POST['ids'] ) ) ) : array();
		$ok  = 0;
		$bad = array();
		foreach ( $ids as $id ) {
			$r = self::approve( $id );
			if ( is_wp_error( $r ) ) {
				$bad[] = $r->get_error_message();
			} else {
				++$ok;
			}
		}
		$back = 1 === count( $ids ) && ! empty( $_POST['single'] ) ? array( 'view' => reset( $ids ) ) : array();
		self::back( sprintf( /* translators: %s: count */ __( 'پورسانت %s فاکتور تأیید شد و قابل پرداخت است.', 'koushaplus' ), KP_Jalali::fa( $ok ) ) . ( $bad ? ' ' . implode( ' ', array_unique( $bad ) ) : '' ), $back, ! $ok );
	}

	public static function handle_file() {
		$id = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0;
		if ( ! ( self::can() || current_user_can( 'manage_woocommerce' ) || KP_Marketer::is_marketer( get_current_user_id() ) ) ) {
			wp_die( esc_html__( 'دسترسی ندارید.', 'koushaplus' ) );
		}
		check_admin_referer( 'kp_spm_invoice_file_' . $id );
		$inv = self::get( $id );
		if ( ! $inv || ! self::valid_file( $inv->file ) || ! ( KP_Spm_Teams::in_scope( $inv->marketer_id ) || (int) $inv->marketer_id === get_current_user_id() ) ) {
			wp_die( esc_html__( 'فایلی یافت نشد.', 'koushaplus' ) );
		}
		$path = self::dir() . '/' . $inv->file;
		if ( ! is_file( $path ) ) {
			wp_die( esc_html__( 'فایلی یافت نشد.', 'koushaplus' ) );
		}
		$ext  = strtolower( pathinfo( $inv->file, PATHINFO_EXTENSION ) );
		$type = 'pdf' === $ext ? 'application/pdf' : ( 'png' === $ext ? 'image/png' : 'image/jpeg' );
		nocache_headers();
		header( 'Content-Type: ' . $type );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: inline; filename="invoice-' . rawurlencode( $inv->invoice_no ) . '.' . $ext . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		readfile( $path ); // phpcs:ignore
		exit;
	}
}
