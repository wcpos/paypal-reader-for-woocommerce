<?php

declare(strict_types=1);

/**
 * The reader list and the mock status poll answer only a cashier: a valid cashier payment token
 * for this order, or a logged-in user whom WCPOS lets edit the order. The order key and nonce
 * alone are not enough.
 */
$call = static function (string $caller): array {
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/get-readers.php') . ' ' . escapeshellarg($caller);
    $output = (string) shell_exec($command . ' 2>&1');
    $decoded = json_decode($output, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Fixture failed: ' . $output);
    }
    return $decoded;
};

return [
    'get readers: order key and nonce alone get no reader list and no Zettle call' => function () use ($call): void {
        $r = $call('key_only');
        assert_same(false, $r['success'] ?? null, 'get_readers must be refused.');
        assert_same([], $r['readers'] ?? null);
        assert_same(false, $r['zettle_called'] ?? null, 'Zettle must not be asked for the merchant reader links.');
    },
    'get readers: a valid cashier payment token gets the paired readers' => function () use ($call): void {
        $r = $call('valid_token');
        assert_same(true, $r['success'] ?? null);
        assert_same([['id' => 'link-1', 'linkId' => 'link-1', 'label' => 'Front till', 'status' => 'ready']], $r['readers'] ?? null);
    },
    'mock poll: order key and nonce alone cannot complete a mock attempt' => function () use ($call): void {
        $r = $call('poll_key_only');
        assert_same(false, $r['success'] ?? null, 'check_payment_status must be refused.');
        assert_same(false, $r['completed'] ?? null, 'The order must not be set to completed.');
        assert_same(false, $r['saved'] ?? null, 'The order must not be written.');
    },
    'mock poll: a valid cashier payment token records the completed mock attempt' => function () use ($call): void {
        $r = $call('poll_valid_token');
        assert_same(true, $r['success'] ?? null);
        assert_same(true, $r['completed'] ?? null);
    },
];
