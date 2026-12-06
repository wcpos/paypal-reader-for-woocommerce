<?php

declare(strict_types=1);

/**
 * process_payment completes the order through wcpos_pro_complete_order(): under the order lock, on the
 * stored order, never on this request's possibly stale copy.
 */
$pay = static function (string $caller): array {
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/process-payment.php') . ' ' . escapeshellarg($caller);
    $output = (string) shell_exec($command . ' 2>&1');
    $decoded = json_decode($output, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Fixture failed: ' . $output);
    }
    return $decoded;
};

return [
    'process payment: a confirmed charge completes the stored order once with its card payment id' => function () use ($pay): void {
        $r = $pay('completed');
        assert_same('success', $r['result']);
        assert_same(1, $r['completions']);
        assert_same('u-1', $r['transaction_id']);
        assert_same([21, 'paypal_reader_for_woocommerce', 'PayPal Reader', ''], $r['args']);
    },
    'process payment: an order another request paid is not completed again from a stale copy' => function () use ($pay): void {
        $r = $pay('stale_paid');
        assert_same('success', $r['result']);
        assert_same(0, $r['completions'], 'payment_complete() must not run on an order already paid in storage.');
    },
    'process payment: a held order lock fails with a try-again notice and completes nothing' => function () use ($pay): void {
        $r = $pay('busy');
        assert_same('failure', $r['result']);
        assert_same(0, $r['completions']);
        assert_same([['error', 'Another request is updating this order. Try placing it again in a moment.']], $r['notices']);
    },
    'process payment: an unconfirmed attempt fails with the notice and completes nothing' => function () use ($pay): void {
        $r = $pay('not_confirmed');
        assert_same('failure', $r['result']);
        assert_same(0, $r['completions']);
        assert_same([['error', 'Complete the PayPal Reader payment before placing the order.']], $r['notices']);
    },
    'process payment: the stored attempt state decides, not this request\'s copy' => function () use ($pay): void {
        $r = $pay('storage_not_confirmed');
        assert_same('failure', $r['result']);
        assert_same(0, $r['completions']);
    },
];
