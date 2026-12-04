<?php

declare(strict_types=1);

require_once __DIR__ . '/../paypal-reader-for-woocommerce.php';

use WCPOS\WooCommercePOS\PayPalReader\Settings;

return [
    'settings: a stored test_mode=yes no longer changes the mode' => function (): void {
        assert_same('live', Settings::get_mode(['test_mode' => 'yes', 'client_id' => 'client-123', 'assertion' => 'assertion-456']));
        assert_true(!method_exists(Settings::class, 'is_test_mode'));
    },
    'settings: mode is live without credentials when mock is off' => function (): void {
        assert_same('live', Settings::get_mode(['client_id' => '', 'assertion' => '']));
    },
    'falls back to a default mock reader name' => function (): void {
        assert_same('WCPOS Mock Reader', Settings::get_mock_reader_name());
    },
];
