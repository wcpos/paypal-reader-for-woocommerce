<?php
/**
 * WordPress, WooCommerce, Free and Pro from the sibling Pro checkout, then this plugin. Runs under wp-env.
 */

$tests_dir = getenv('WP_TESTS_DIR') ?: getenv('WP_PHPUNIT__DIR') ?: '/tmp/wordpress-tests-lib';
require_once $tests_dir . '/includes/functions.php';
tests_add_filter('muplugins_loaded', static function () {
    require dirname(__DIR__, 2) . '/paypal-reader-for-woocommerce.php';
}, 11);
require dirname(__DIR__, 2) . '/../woocommerce-pos-pro/tests/bootstrap.php';
