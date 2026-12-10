<?php
/**
 * Clean My Account dashboard (replaces WooCommerce's default greeting text).
 * Everything shown here comes from the woocommerce_account_dashboard hook,
 * where Koushaplus renders its own dashboard (KP_Account::dashboard).
 *
 * @package Koushaplus
 */

defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_account_dashboard' );

/* Legacy hooks some plugins still use; kept so they keep working. */
do_action( 'woocommerce_before_my_account' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
do_action( 'woocommerce_after_my_account' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
