<?php
/**
 * Standalone login page (KP_Portal::serve). Full HTML document, independent of the theme.
 * Variables: $data (see KP_Portal::serve).
 *
 * @package Koushaplus
 */

defined( 'ABSPATH' ) || exit;
?><!doctype html>
<html <?php language_attributes(); ?> dir="rtl">
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex,follow">
<meta name="theme-color" content="<?php echo esc_attr( $data['color'] ); ?>">
<title><?php echo esc_html( $data['title'] . ' — ' . $data['site'] ); ?></title>
<?php if ( $data['icon'] ) : ?><link rel="icon" href="<?php echo esc_url( $data['icon'] ); ?>"><?php endif; ?>
<link rel="stylesheet" href="<?php echo esc_url( $data['css'] ); ?>">
<style>:root{--kp-brand:<?php echo esc_html( $data['color'] ); ?>}</style>
<?php do_action( 'kp_portal_head' ); ?>
</head>
<body class="kp-portal<?php echo $data['perks'] ? ' has-perks' : ''; ?>">
<main class="kp-portal__shell">
	<?php if ( $data['perks'] ) : ?>
		<aside class="kp-portal__brand" aria-hidden="true">
			<div class="kp-portal__brand-inner">
				<p class="kp-portal__brand-site"><?php echo esc_html( $data['site'] ); ?></p>
				<h2>یک حساب، همهٔ امکانات</h2>
				<ul>
					<?php foreach ( $data['perks'] as $p ) : ?><li><?php echo esc_html( $p ); ?></li><?php endforeach; ?>
				</ul>
			</div>
		</aside>
	<?php endif; ?>
	<section class="kp-portal__panel">
		<a class="kp-portal__logo" href="<?php echo esc_url( $data['home'] ); ?>">
			<?php if ( $data['logo'] ) : ?>
				<img src="<?php echo esc_url( $data['logo'] ); ?>" alt="<?php echo esc_attr( $data['site'] ); ?>">
			<?php else : ?>
				<span><?php echo esc_html( $data['site'] ); ?></span>
			<?php endif; ?>
		</a>
		<div class="kp-portal__card">
			<h1><?php echo esc_html( $data['title'] ); ?></h1>
			<?php if ( '' !== $data['subtitle'] ) : ?><p class="kp-portal__sub"><?php echo esc_html( $data['subtitle'] ); ?></p><?php endif; ?>
			<?php echo $data['form']; // phpcs:ignore -- escaped in KP_Auth::form_html ?>
			<p class="kp-portal__terms">ورود شما به معنای پذیرش قوانین و حریم خصوصی فروشگاه است.</p>
		</div>
		<footer class="kp-portal__foot">
			<a href="<?php echo esc_url( $data['home'] ); ?>">→ بازگشت به فروشگاه</a>
			<?php if ( $data['support'] ) : ?><a href="tel:<?php echo esc_attr( $data['support'] ); ?>">پشتیبانی <span dir="ltr"><?php echo esc_html( KP_Jalali::fa( $data['support'] ) ); ?></span></a><?php endif; ?>
			<a class="kp-portal__staff" href="<?php echo esc_url( $data['staff'] ); ?>" rel="nofollow">ورود کارکنان</a>
		</footer>
	</section>
</main>
<script>var KP = <?php echo wp_json_encode( array( 'ajax_url' => $data['ajax'] ) ); ?>;</script>
<script src="<?php echo esc_url( $data['js'] ); ?>" defer></script>
</body>
</html>
