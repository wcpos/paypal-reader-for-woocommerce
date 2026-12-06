<?php

declare(strict_types=1);

use WCPOS\WooCommercePOS\PayPalReader\Gateway;
use WCPOS\WooCommercePOS\PayPalReader\Settings;

class WC_Payment_Gateway {}

[, $constant, $environment, $filter] = $argv;
if ($constant === 'true') {
    define('PRWC_USE_MOCK_READER', true);
} elseif ($constant === 'false-string') {
    define('PRWC_USE_MOCK_READER', 'false');
}

if ($environment !== 'undefined') {
    function wp_get_environment_type(): string { return $GLOBALS['environment']; }
}

function apply_filters($hook, $value, ...$args) {
    return $GLOBALS['filter'] === 'on' && $hook === 'paypal_reader_for_woocommerce_use_mock_reader' ? true : $value;
}

function __($text, $domain = null) { return $text; }
function esc_html__($text, $domain = null) { return $text; }
function add_action(...$args): void {}
function add_filter(...$args): void {}
function get_option($name, $default = false) { return $default; }
function current_user_can(...$args): bool { return true; }

define('ABSPATH', __DIR__ . '/');

require __DIR__ . '/../../paypal-reader-for-woocommerce.php';

ob_start();
Gateway::maybe_render_mock_reader_notice();
$notice = ob_get_clean();

echo json_encode([
    'mock' => Settings::use_mock_reader(),
    'mode' => Settings::get_mode(['client_id' => 'c', 'assertion' => 'a']),
    'notice' => $notice !== '',
]);
