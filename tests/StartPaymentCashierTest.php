<?php

declare(strict_types=1);

/**
 * start_payment hands out the reader session (which carries the merchant's access token) only
 * to a cashier: a valid cashier payment token for this order, or a logged-in user whom WCPOS
 * lets edit the order. The order key and nonce alone are not enough.
 */
$start = static function (string $caller): array {
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/start-payment-live.php') . ' ' . escapeshellarg($caller);
    $output = (string) shell_exec($command . ' 2>&1');
    $decoded = json_decode($output, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Fixture failed: ' . $output);
    }
    return $decoded;
};

$refused = static function (array $r, string $who): void {
    assert_same(false, $r['success'] ?? null, "{$who}: start_payment must be refused.");
    assert_same(false, $r['has_access_token'] ?? null, "{$who}: the merchant access token must not be returned.");
    assert_same(false, $r['saved'] ?? null, "{$who}: the order must not be written.");
};

return [
    'start payment: order key and nonce alone get no merchant token' => function () use ($start, $refused): void {
        $refused($start('key_only'), 'key only');
    },
    'start payment: a forged cashier payment token gets no merchant token' => function () use ($start, $refused): void {
        $refused($start('forged_token'), 'forged token');
    },
    'start payment: a cashier payment token for another order gets no merchant token' => function () use ($start, $refused): void {
        $refused($start('other_order'), 'other order');
    },
    'start payment: a logged-in user WCPOS does not let edit the order gets no merchant token' => function () use ($start, $refused): void {
        $refused($start('cookie_stranger'), 'stranger');
    },
    'start payment: a valid cashier payment token starts the payment' => function () use ($start): void {
        $r = $start('valid_token');
        assert_same(true, $r['success'] ?? null);
        assert_same(true, $r['has_access_token'] ?? null, 'The cashier needs the reader session to drive the reader.');
    },
    'start payment: a logged-in user WCPOS lets edit the order starts the payment' => function () use ($start): void {
        assert_same(true, $start('cookie_cashier')['success'] ?? null);
    },
    'start payment: a valid cashier token stores the started amount and returns a fresh token' => function () use ($start): void {
        $r = $start('valid_token');
        assert_same(1000, $r['started_amount'] ?? null);
        assert_same(true, $r['fresh_token_valid'] ?? null);
    },
    'start payment: a logged-in cashier receives a fresh token' => function () use ($start): void {
        assert_same(true, $start('cookie_cashier')['fresh_token_valid'] ?? null);
    },
    'start payment: the reader session log line names the WebSocket scheme and host only' => function () use ($start): void {
        $all = implode("\n", $start('valid_token')['logs']);
        assert_true(strpos($all, 'start_payment: reader session opened') !== false, $all);
        assert_true(strpos($all, '"ws_host":"wss://reader.example.test"') !== false, $all);
        foreach (['PATH-TICKET', 'QUERY-TICKET', 'MERCHANT-SECRET-TOKEN'] as $secret) {
            assert_true(strpos($all, $secret) === false, "{$secret} must not be logged: {$all}");
        }
    },
    'start payment: a paid order is refused without opening a reader session' => function () use ($start, $refused): void {
        $r = $start('paid_token');
        $refused($r, 'paid order');
        assert_same(false, $r['sessions_called'] ?? null, 'paid order: no reader session may be opened.');
    },
    'start payment: a confirmed charge awaiting placement is refused without opening a reader session' => function () use ($start, $refused): void {
        $r = $start('completed_token');
        $refused($r, 'confirmed charge');
        assert_same(false, $r['sessions_called'] ?? null, 'confirmed charge: no reader session may be opened.');
    },
];
