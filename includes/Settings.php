<?php

declare(strict_types=1);

namespace WCPOS\WooCommercePOS\PayPalReader;

class Settings {
    public static function get_gateway_settings(): array {
        if (function_exists('get_option')) {
            $settings = get_option('woocommerce_paypal_reader_for_woocommerce_settings', []);
            return is_array($settings) ? $settings : [];
        }

        return [];
    }

    /**
     * Returns the active mode: 'mock' or 'live'.
     *
     * - 'mock' is a CI/CD-only path, activated only by the PRWC_USE_MOCK_READER
     *   constant and never when the environment type is production.
     *   It is never surfaced in the merchant-facing admin UI.
     * - 'live' otherwise. There is no Zettle sandbox: every non-mock payment goes to Zettle's production endpoints. A stored test_mode option from older versions is ignored.
     */
    public static function get_mode(?array $settings = null): string {
        return self::use_mock_reader() ? 'mock' : 'live';
    }

    public static function use_mock_reader(): bool {
        // Use FILTER_VALIDATE_BOOLEAN so string values like "false", "0",
        // "no", or "off" are not treated as truthy. Config tooling that
        // injects wp-config constants as strings is a common source of
        // accidentally-enabled mock mode in staging/prod.
        if (!defined('PRWC_USE_MOCK_READER') || !filter_var(constant('PRWC_USE_MOCK_READER'), FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }

        // Mock mode marks orders paid with no card payment, so it is never honoured in production.
        // wp_get_environment_type() is 'production' whenever WP_ENVIRONMENT_TYPE is unset.
        return function_exists('wp_get_environment_type') && wp_get_environment_type() !== 'production';
    }

    public static function get_mock_reader_name(?array $settings = null): string {
        $name = 'WCPOS Mock Reader';

        if ($settings !== null) {
            $override = trim((string) ($settings['mock_reader_name'] ?? ''));
            if ($override !== '') {
                $name = $override;
            }
        }

        if (defined('PRWC_MOCK_READER_NAME')) {
            $override = trim((string) constant('PRWC_MOCK_READER_NAME'));
            if ($override !== '') {
                $name = $override;
            }
        }

        if (function_exists('apply_filters')) {
            $filtered = (string) apply_filters('paypal_reader_for_woocommerce_mock_reader_name', $name);
            if ($filtered !== '') {
                $name = $filtered;
            }
        }

        return $name;
    }

    public static function get_mock_cancel_behavior(?array $settings = null): string {
        $behavior = 'canceled';

        if ($settings !== null && isset($settings['mock_cancel_behavior'])) {
            $behavior = (string) $settings['mock_cancel_behavior'];
        }

        if (defined('PRWC_MOCK_CANCEL_BEHAVIOR')) {
            $behavior = (string) constant('PRWC_MOCK_CANCEL_BEHAVIOR');
        }

        if (function_exists('apply_filters')) {
            $behavior = (string) apply_filters('paypal_reader_for_woocommerce_mock_cancel_behavior', $behavior);
        }

        return in_array($behavior, ['canceled', 'too_late'], true) ? $behavior : 'canceled';
    }
}
