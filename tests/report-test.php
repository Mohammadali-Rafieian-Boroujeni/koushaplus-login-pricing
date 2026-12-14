<?php
/** Marketer report: verdict, summary text, share, horizontal chart — run: php tests/report-test.php */
define( 'ABSPATH', '/' );
$root = dirname( __DIR__ );
require "$root/includes/class-kp-jalali.php";
require "$root/includes/class-kp-spm-report.php";
$fail = 0;
function check( $ok, $name ) { global $fail; echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $name . "\n"; if ( ! $ok ) { $fail++; } }

$t    = array( 'drop_pct' => 30, 'drop_min_prev' => 0, 'idle_days' => 14, 'no_sale_days' => 7, 'rookie_days' => 90, 'top_n' => 5 );
$base = array( 'uid' => 1, 'name' => 'الف', 'on' => true, 'since' => '2026-01-01', 'last' => '2026-12-10', 'active_days' => 10, 'new_customers' => 4, 'orders' => 6, 'first_orders' => 2, 'repeat_orders' => 3, 'sales_count' => 5, 'sales' => 5000000, 'commission' => 150000, 'points' => 80, 'level' => 1, 'prev_sales' => 4000000, 'prev_active' => 8, 'conversion' => 50.0, 'growth' => 25.0, 'follow' => '' );
$v = function ( $over ) use ( $base, $t ) { return KP_Spm_Report::verdict( array_merge( $base, $over ), $t ); };

check( 'growth' === $v( array() ), 'verdict: +25% → رو به رشد' );
check( 'steady' === $v( array( 'growth' => 5.0 ) ), 'verdict: +5% → پایدار' );
check( 'steady' === $v( array( 'growth' => 19.9 ) ), 'verdict: +19.9% → پایدار (just under the 20% line)' );
check( 'growth' === $v( array( 'growth' => 20.0 ) ), 'verdict: +20% → رو به رشد (the line itself counts)' );
check( 20 === KP_Spm_Report::GROWTH, 'growth line is 20%' );
check( 'steady' === $v( array( 'growth' => -20.0 ) ), 'verdict: −20% is under the drop threshold → پایدار' );
check( 'drop' === $v( array( 'growth' => -30.0, 'sales' => 2800000 ) ), 'verdict: −30% → افت فروش' );
check( 'growth' === $v( array( 'growth' => null, 'prev_sales' => 0 ) ), 'verdict: first sales ever → رو به رشد' );
check( 'no_sale' === $v( array( 'sales' => 0, 'growth' => null, 'prev_sales' => 0 ) ), 'verdict: no sales, no follow-up → بدون فروش' );
check( 'follow' === $v( array( 'follow' => 'idle', 'growth' => -100.0, 'sales' => 0 ) ), 'verdict: follow-up outranks drop' );
check( 'off' === $v( array( 'on' => false, 'follow' => 'idle' ) ), 'verdict: inactive code outranks everything' );
check( 'drop' === KP_Spm_Report::verdict( array_merge( $base, array( 'growth' => -50.0, 'prev_sales' => 100 ) ), array_merge( $t, array( 'drop_min_prev' => 50 ) ) ), 'verdict: drop respects drop_min_prev (met)' );
check( 'steady' === KP_Spm_Report::verdict( array_merge( $base, array( 'growth' => -50.0, 'prev_sales' => 10 ) ), array_merge( $t, array( 'drop_min_prev' => 50 ) ) ), 'verdict: drop respects drop_min_prev (not met)' );
check( array_keys( KP_Spm_Report::verdicts() ) === array( 'off', 'follow', 'drop', 'no_sale', 'growth', 'steady' ), 'verdicts ordered by urgency' );

check( 25.0 === KP_Spm_Report::share( 1, 4 ) && null === KP_Spm_Report::share( 5, 0 ), 'share: percent; null for zero total' );

$c = array( 'days' => 30, 'total_sales' => 20000000, 't' => $t, 'level' => 'برنزی', 'last_label' => '۱۹ آذر ۱۴۰۵', 'money' => function ( $x ) { return number_format( $x ) . ' ت'; } );
$s = KP_Spm_Report::summarize( $base, $c );
$txt = implode( ' | ', $s['lines'] );
check( 'growth' === $s['verdict'], 'summary: verdict included' );
check( false !== strpos( $txt, 'در ۳۰ روز این دوره، ۱۰ روز فعال' ) && false !== strpos( $txt, 'سطح برنزی' ), 'summary: active days and level' );
check( false !== strpos( $txt, '۴ مشتری جدید، ۶ سفارش و ۵ فروش موفق (۲ خرید اول، ۳ خرید مجدد)' ), 'summary: customers, orders, sales split' );
check( false !== strpos( $txt, '5,000,000 ت — ۲۵٪ از فروش کل' ), 'summary: amount with the money formatter and share' );
check( false !== strpos( $txt, '+۲۵٪' ) && false !== strpos( $txt, 'دورهٔ قبل: 4,000,000 ت' ), 'summary: growth vs previous period' );
check( false !== strpos( $txt, 'نرخ تبدیل: ۵۰٪' ) && false !== strpos( $txt, 'آخرین فعالیت: ۱۹ آذر ۱۴۰۵' ), 'summary: conversion and last activity' );
check( false !== strpos( implode( ' ', $s['advice'] ), 'تشویق' ), 'summary: growth → reward suggestion' );

$s = KP_Spm_Report::summarize( array_merge( $base, array( 'follow' => 'idle', 'sales' => 0, 'growth' => -100.0 ) ), $c );
check( 'follow' === $s['verdict'] && false !== strpos( implode( ' ', $s['advice'] ), '۱۴ روز بدون فعالیت' ), 'summary: idle → call suggestion with the threshold' );
$s = KP_Spm_Report::summarize( array_merge( $base, array( 'conversion' => 10.0, 'new_customers' => 10 ) ), $c );
check( false !== strpos( implode( ' ', $s['advice'] ), 'نرخ تبدیل پایین' ), 'summary: low conversion is flagged' );
$s = KP_Spm_Report::summarize( array_merge( $base, array( 'repeat_orders' => 0, 'first_orders' => 5 ) ), $c );
check( false !== strpos( implode( ' ', $s['advice'] ), 'خرید مجددی ندارد' ), 'summary: no repeat purchases is flagged' );
$s = KP_Spm_Report::summarize( array_merge( $base, array( 'sales' => 0, 'growth' => null, 'prev_sales' => 0, 'conversion' => null ) ), $c );
check( false === strpos( implode( ' ', $s['lines'] ), 'از فروش کل' ) && false === strpos( implode( ' ', $s['lines'] ), 'نرخ تبدیل' ), 'summary: no share / conversion text when there is nothing to show' );

$svg = KP_Spm_Report::svg_hbars( array( array( 'label' => '<b>x</b>', 'value' => 100, 'prev' => 50, 'text' => '۱۰۰' ), array( 'label' => 'ب', 'value' => 0, 'text' => '۰' ) ), 'عنوان', 760, 'قبلی' );
check( 0 === strpos( $svg, '<svg' ) && false === strpos( $svg, '<b>' ) && false !== strpos( $svg, '&lt;b&gt;' ), 'hbars: labels escaped' );
check( 2 === substr_count( $svg, 'class="kpr-hb-l"' ) && false !== strpos( $svg, 'kpr-hb-prev' ) && false !== strpos( $svg, 'قبلی' ), 'hbars: one label per row, previous bar and legend' );
check( preg_match( '/<rect x="([\d.]+)" y="\d+" width="([\d.]+)" height="13" class="kpr-hb-now">/', $svg, $m ) && abs( (float) $m[2] - 462 ) < 0.5, 'hbars: the largest bar spans the full width' );
check( '' === KP_Spm_Report::svg_hbars( array(), 'x' ), 'hbars: nothing to draw → empty' );

echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit( $fail ? 1 : 0 );
