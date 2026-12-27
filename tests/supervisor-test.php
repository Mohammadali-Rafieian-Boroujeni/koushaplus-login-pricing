<?php
/** Sales supervisor (v1.30.0) — run: php tests/supervisor-test.php */
define( 'ABSPATH', '/' );
$root = dirname( __DIR__ );
foreach ( array( 'auth', 'jalali', 'supervisor' ) as $c ) {
	require "$root/includes/class-kp-$c.php";
}
$fail = 0;
function check( $ok, $name ) { global $fail; echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $name . "\n"; if ( ! $ok ) { $fail++; } }
function src( $f ) { global $root; return file_get_contents( "$root/$f" ); }

// --- pure helpers
check( null === KP_Supervisor::target_pct( 100, 0 ) && 50 === KP_Supervisor::target_pct( 500, 1000 ) && 120 === KP_Supervisor::target_pct( 1200, 1000 ) && 0 === KP_Supervisor::target_pct( -5, 1000 ), 'target percent: none, half, above 100, never negative' );
check( null === KP_Supervisor::coverage( 0, 0 ) && 25 === KP_Supervisor::coverage( 1, 4 ) && 100 === KP_Supervisor::coverage( 9, 4 ), 'coverage: no customers, share, capped' );
check( '500000000' === KP_Supervisor::clean_amount( '۵۰۰٬۰۰۰٬۰۰۰ تومان' ) && '' === KP_Supervisor::clean_amount( '0' ) && '' === KP_Supervisor::clean_amount( 'abc' ), 'target amount: Persian digits and separators' );
check( array( array( 3 ), array( 1 ) ) === KP_Supervisor::team_diff( array( 1, 2 ), array( '2', '3', '3', '0' ) ), 'team diff: add and release, duplicates and zero ignored' );
check( array( array(), array( 1, 2 ) ) === KP_Supervisor::team_diff( array( 1, 2 ), array() ), 'team diff: empty form releases all' );

// --- role is known everywhere (bug: supervisors were shown as «مشتری»)
check( strpos( src( 'includes/class-kp-activity.php' ), 'سرپرست فروش</span>' ) !== false, 'users and carts: supervisor badge' );
$inv = src( 'includes/class-kp-invoice.php' );
check( strpos( $inv, "return 'supervisor';" ) !== false && strpos( $inv, "'supervisor' => 'سرپرست فروش'" ) !== false, 'orders: buyer type supervisor' );
check( strpos( src( 'includes/class-kp-spm.php' ), 'self::CAPS_VERSION && get_role( KP_Spm_Invoices::ROLE )' ) !== false, 'lost role is rebuilt although the caps version matches' );

// --- colleague price (bug: supervisors saw only the retail price)
$pr = src( 'includes/class-kp-pricing.php' );
check( strpos( $pr, 'KP_Marketer::is_marketer() || KP_Spm_Teams::is_supervisor( get_current_user_id() )' ) !== false && strpos( $pr, 'return self::is_quoter() ? self::marketer_price_html' ) !== false, 'price: marketers and supervisors see the colleague price' );
check( substr_count( $pr, 'self::pays_wholesale()' ) === 4 && preg_match( '/function pays_wholesale\(\) \{\s*return self::is_colleague\(\) \|\| \( is_user_logged_in\(\) && KP_Spm_Teams::is_supervisor/', $pr ) === 1, 'price: colleagues and supervisors pay the colleague price; display, cart and variation cache agree' );
check( strpos( src( 'includes/class-kp-settlement.php' ), 'pays_wholesale' ) === false && strpos( src( 'includes/class-kp-offers.php' ), 'pays_wholesale' ) === false, 'cheque settlement and gifts stay with colleagues' );

// --- team rules and access
check( strpos( src( 'includes/class-kp-spm-teams.php' ), '! self::is_supervisor( $sup ) || self::is_supervisor( $mid )' ) !== false, 'teams: a supervisor is never a team member' );
$mk = src( 'includes/class-kp-marketer.php' );
check( strpos( $mk, "! KP_Spm_Teams::is_supervisor( \$uid ) && ! KP_Auth::is_staff( \$u )" ) !== false, 'a supervisor cannot be tied to a marketer as a customer' );
$sup = src( 'includes/class-kp-supervisor.php' );
check( strpos( $sup, "check_admin_referer( 'kp_sup_save' )" ) !== false && strpos( $sup, "check_admin_referer( 'kp_sup_remove_' . \$uid )" ) !== false, 'forms: nonce checked' );
check( preg_match( "/if \( \\\$new \) \{\s*if \( ! self::can_manage\(\) \)/", $sup ) === 1, 'creating a supervisor needs kp_spm_manage' );
check( strpos( $sup, 'KP_Spm_Admin::thresholds(), $team )' ) !== false, 'panel: rows of the own team only, whatever else the user may see' );
check( strpos( $sup, "add_action( 'deleted_user', array( __CLASS__, 'release_team' ) )" ) !== false, 'deleted supervisor releases the team' );
check( strpos( src( 'includes/class-kp-account.php' ), 'KP_Supervisor::EP' ) !== false && strpos( src( 'koushaplus-login-pricing.php' ), "'KP_Supervisor'," ) !== false, 'endpoint and module registered' );

echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit( $fail ? 1 : 0 );
