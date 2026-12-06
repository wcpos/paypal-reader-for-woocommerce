<?php
/**
 * Plugin Name: PayPal Reader for WooCommerce
 * Description: Accept in-person card payments in WooCommerce using a PayPal Reader (Zettle).
 * Version:     0.1.1
 * Author:      kilbot
 * Author URI:  https://kilbot.com/
 * Update URI:  https://github.com/wcpos/paypal-reader-for-woocommerce
 * License:     GPL-3.0
 * Text Domain: paypal-reader-for-woocommerce
 *
 * Requires at least: 5.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 */

declare(strict_types=1);

namespace WCPOS\WooCommercePOS\PayPalReader;

defined('ABSPATH') || exit;

if (!defined('PRWC_VERSION')) {
    define('PRWC_VERSION', '0.1.1');
}

if (!defined('PRWC_PLUGIN_DIR')) {
    define('PRWC_PLUGIN_DIR', function_exists('plugin_dir_path') ? plugin_dir_path(__FILE__) : __DIR__ . '/');
}

if (!defined('PRWC_PLUGIN_URL')) {
    define('PRWC_PLUGIN_URL', function_exists('plugin_dir_url') ? plugin_dir_url(__FILE__) : 'http://localhost/wp-content/plugins/paypal-reader-for-woocommerce/');
}

spl_autoload_register(
    static function (string $class): void {
        $prefix = __NAMESPACE__ . '\\';
        $base_dir = PRWC_PLUGIN_DIR . 'includes/';

        if (strncmp($prefix, $class, strlen($prefix)) !== 0) {
            return;
        }

        $relative = substr($class, strlen($prefix));
        $file = $base_dir . str_replace('\\', '/', $relative) . '.php';

        if (file_exists($file)) {
            require_once $file;
        }
    }
);

/** WordPress redirects before admin_notices runs after an activation, so Pro persists the too-old notice from here. */
function activate(): void {
    if (function_exists('wcpos_pro_requires')) {
        wcpos_pro_requires(Server\Registration::REQUIRED_PRO_VERSION, __FILE__);
    }
}

function init(): void {
    // Pro-only, like the other terminal extensions: completion runs through Pro's wcpos_pro_complete_order().
    if (!function_exists('wcpos_pro_requires') || !wcpos_pro_requires(Server\Registration::REQUIRED_PRO_VERSION, __FILE__)) {
        add_action('admin_notices', static function (): void {
            echo '<div class="notice notice-error"><p>' . esc_html__('PayPal Reader for WooCommerce needs WCPOS Pro 2.0.9 or newer.', 'paypal-reader-for-woocommerce') . '</p></div>';
        });
        return;
    }

    // Registered here, not only once WC has instantiated the gateway, so it fires on every admin page.
    add_action('admin_notices', [Gateway::class, 'maybe_render_mock_reader_notice']);

    if (!class_exists('WC_Payment_Gateway')) {
        return;
    }

    add_filter('woocommerce_payment_gateways', [Gateway::class, 'register_gateway']);
    new AjaxHandler();
}

if (function_exists('register_activation_hook')) {
    register_activation_hook(__FILE__, __NAMESPACE__ . '\\activate');
}
if (function_exists('add_action')) {
    // Pro defines wcpos_pro_requires() from its own plugins_loaded hook at priority 20; the gate runs after it.
    add_action('plugins_loaded', __NAMESPACE__ . '\\init', 30);
}
