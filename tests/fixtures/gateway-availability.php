<?php

declare(strict_types=1);

class WC_Payment_Gateway {
    public $id = '';
    public $form_fields = [];
    public $method_title = '';
    public $method_description = '';
    public $has_fields = false;
    public $title = '';
    public $description = '';
    public function init_settings(): void {}
    public function get_option($key, $default = null) { return $default; }
    public function is_available() { return true; }
}

function __($text, $domain = null) { return $text; }
function add_action(...$args): void {}
function add_filter(...$args): void {}
function get_option($name, $default = false) { return $default; }

$mode = $argv[1];
if ($mode === 'web' || $mode === 'pos') {
    function wcpos_request(): bool { return $GLOBALS['mode'] === 'pos'; }
} elseif ($mode === 'legacy_pos') {
    function woocommerce_pos_request(): bool { return true; }
}

define('ABSPATH', __DIR__ . '/');

require __DIR__ . '/../../paypal-reader-for-woocommerce.php';

$gateway = new \WCPOS\WooCommercePOS\PayPalReader\Gateway();
echo json_encode(['available' => $gateway->is_available()]);
