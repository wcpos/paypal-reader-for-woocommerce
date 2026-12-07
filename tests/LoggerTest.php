<?php

declare(strict_types=1);

require_once __DIR__ . '/../paypal-reader-for-woocommerce.php';

use WCPOS\WooCommercePOS\PayPalReader\Logger;

$GLOBALS['prwc_logger_lines'] = [];
$GLOBALS['prwc_logger_throws'] = false;

if (!function_exists('wc_get_logger')) {
    /** Captures what the plugin writes to the WooCommerce log in this process. */
    function wc_get_logger() {
        return new class {
            public function __call($level, $args) {
                if ($GLOBALS['prwc_logger_throws']) {
                    throw new RuntimeException('log store unavailable');
                }
                $GLOBALS['prwc_logger_lines'][] = ['level' => $level, 'message' => $args[0], 'source' => $args[1]['source'] ?? null];
            }
        };
    }
}

$capture = static function (callable $write): array {
    $GLOBALS['prwc_logger_lines'] = [];
    $write();
    return $GLOBALS['prwc_logger_lines'];
};

$secrets = ['SECRET-1', 'SECRET-2', 'SECRET-3', 'SECRET-4', 'SECRET-5', 'SECRET-6', 'SECRET-7', 'SECRET-8'];

return [
    'logger: secret keys are redacted at any depth and payment facts are kept' => function () use ($secrets): void {
        $clean = json_encode(Logger::redact([
            'messageType' => 'PAYMENT_REQUEST',
            'messagePayload' => ['nested' => [['accessToken' => 'SECRET-1', 'amount' => '1000']]],
            'session' => ['cashierToken' => 'SECRET-2', 'order_key' => 'SECRET-3', 'nonce' => 'SECRET-4'],
            'headers' => ['Authorization' => 'Bearer SECRET-5', 'x' => ['access_token' => 'SECRET-6', 'assertion' => 'SECRET-7']],
            'resultPayload' => ['CARD_PAYMENT_UUID' => 'u-1', 'maskedPan' => '**** 4242', 'authorizationCode' => 'A12345', 'referenceNumber' => 'R-9'],
            'oauth' => ['client_secret' => 'SECRET-8'],
        ]));
        foreach ($secrets as $secret) {
            assert_true(strpos($clean, $secret) === false, "{$secret} must be redacted: {$clean}");
        }
        foreach (['PAYMENT_REQUEST', '1000', 'u-1', '**** 4242', 'A12345', 'R-9'] as $kept) {
            assert_true(strpos($clean, $kept) !== false, "{$kept} must be kept: {$clean}");
        }
    },
    'logger: a raw reader message string is redacted by key, even nested as JSON text' => function (): void {
        $raw = json_encode(['messageType' => 'PAYMENT_REQUEST', 'messagePayload' => ['accessToken' => 'SECRET-1', 'inner' => json_encode(['refresh_token' => 'SECRET-2'])]]);
        $clean = Logger::redact_text($raw);
        assert_true(strpos($clean, 'SECRET') === false, $clean);
        assert_true(strpos($clean, 'PAYMENT_REQUEST') !== false, $clean);
    },
    'logger: free text loses bearer values, JWTs, token pairs and URL query strings' => function (): void {
        $clean = Logger::redact_text('HTTP 401: {"error":"invalid","access_token":"SECRET-1"  Authorization: Bearer SECRET-2 eyJhbGciOi.eyJzdWIi.SECRET-3 wss://reader.zettle.test/ws/abc?ticket=SECRET-4');
        assert_true(strpos($clean, 'SECRET') === false, $clean);
        assert_true(strpos($clean, 'wss://reader.zettle.test/ws/abc') !== false, $clean);
        assert_true(strpos($clean, 'HTTP 401') !== false, $clean);
    },
    'logger: no credential survives in free-text secret pairs' => function (): void {
        $cases = [
            'access_token: abc client_secret: private-credential' => ['abc', 'private-credential'],
            'Authorization: Basic dXNlcjpwYXNz' => ['dXNlcjpwYXNz'],
            'authorization=Basic dXNlcjpwYXNz' => ['dXNlcjpwYXNz'],
            'authorization=Bearer abc.def' => ['abc.def'],
            'token=abc&secret=def' => ['abc', 'def'],
            '{"note":"password: hunter2 next"}' => ['hunter2'],
        ];
        foreach ($cases as $text => $credentials) {
            $clean = Logger::redact_text($text);
            foreach ($credentials as $credential) {
                assert_true(strpos($clean, $credential) === false, "{$text} -> {$clean}");
            }
        }
    },
    'logger: one line per event, prefixed with order and trace, at the given level' => function () use ($capture): void {
        $lines = $capture(static function (): void {
            Logger::warning('confirm_payment refused: no payment is waiting', ['order_id' => 21, 'trace' => 'prwc-21-T', 'state' => 'pending', 'accessToken' => 'SECRET-1']);
        });
        assert_count_is(1, $lines);
        assert_same('warning', $lines[0]['level']);
        assert_same(Logger::WC_LOG_FILENAME, $lines[0]['source']);
        assert_true(strpos($lines[0]['message'], 'order=21 trace=prwc-21-T confirm_payment refused: no payment is waiting {') === 0, $lines[0]['message']);
        assert_true(strpos($lines[0]['message'], '"state":"pending"') !== false, $lines[0]['message']);
        assert_true(strpos($lines[0]['message'], 'SECRET') === false, $lines[0]['message']);
    },
    'logger: a line is capped and stays on one line' => function () use ($capture): void {
        $lines = $capture(static function (): void {
            Logger::error("first\nsecond " . str_repeat('x', 20000));
        });
        assert_true(strlen($lines[0]['message']) <= Logger::MAX_LINE_BYTES, 'The line must be capped.');
        assert_true(strpos($lines[0]['message'], "\n") === false, 'The line must not contain a newline.');
    },
    'logger: log() still writes an info line' => function () use ($capture): void {
        $lines = $capture(static function (): void {
            Logger::log('WCPOS cashier check failed.');
        });
        assert_same([['level' => 'info', 'message' => 'WCPOS cashier check failed.', 'source' => Logger::WC_LOG_FILENAME]], $lines);
    },
    'logger: a failing log store never throws into the caller' => function (): void {
        $GLOBALS['prwc_logger_throws'] = true;
        try {
            Logger::error('anything', ['order_id' => 1]);
        } finally {
            $GLOBALS['prwc_logger_throws'] = false;
        }
        assert_true(true);
    },
];
