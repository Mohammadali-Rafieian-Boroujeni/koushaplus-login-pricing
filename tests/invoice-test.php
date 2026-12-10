<?php
/** Invoice math — run: php tests/invoice-test.php */
define( 'ABSPATH', '/' );
require dirname( __DIR__ ) . '/includes/class-kp-invoice.php';
$fail = 0;
function eq( $a, $b, $name ) { global $fail; $ok = abs( (float) $a - (float) $b ) < 0.001; echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . "$name ($a)\n"; if ( ! $ok ) { $fail++; } }

eq( KP_Invoice::pct_off( 100000, 85000 ), 15, 'pct_off: 15% colleague discount' );
eq( KP_Invoice::pct_off( 0, 100 ), 0, 'pct_off: no retail → 0' );
eq( KP_Invoice::pct_off( 100, 120 ), 0, 'pct_off: paid above retail → 0, never negative' );
eq( KP_Invoice::pct_off( 3, 2 ), 33.33, 'pct_off: rounded to 2 decimals' );

// 4 × retail 100,000; colleague unit 85,000 → subtotal 340,000; coupon 10% → total 306,000
$f = KP_Invoice::line_figures( 100000, 4, 340000, 306000 );
eq( $f['retail_sum'], 400000, 'line: retail sum' );
eq( $f['unit_paid'], 85000, 'line: unit paid' );
eq( $f['colleague'], 60000, 'line: colleague discount amount' );
eq( $f['colleague_pct'], 15, 'line: colleague discount %' );
eq( $f['coupon'], 34000, 'line: coupon amount' );
eq( $f['coupon_pct'], 10, 'line: coupon %' );
eq( $f['total_pct'], 23.5, 'line: total discount % against consumer price' );

$g = KP_Invoice::line_figures( 0, 2, 50000, 50000 );
eq( $g['retail_unit'], 25000, 'line: unknown retail falls back to sold price' );
eq( $g['colleague'], 0, 'line: no colleague discount when retail unknown' );

$z = KP_Invoice::line_figures( 120000, 1, 0, 0 ); // gift line
eq( $z['colleague_pct'], 100, 'gift: 100% off' );
eq( KP_Invoice::line_figures( 10, 0, 0, 0 )['unit_paid'], 0, 'line: zero quantity does not divide by zero' );

$t = KP_Invoice::discount_total( 400000, 60000, 34000, 15300 );
eq( $t['amount'], 109300, 'total discount amount' );
eq( $t['pct'], 27.33, 'total discount %' );
eq( KP_Invoice::discount_total( 0, 0, 0, 0 )['pct'], 0, 'total discount: empty order → 0' );

echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit( $fail ? 1 : 0 );
