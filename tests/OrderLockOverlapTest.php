<?php

declare(strict_types=1);

/**
 * Start, confirm and cancel decide and write under Free's order lock, on the stored order, so a write another
 * request lands between this request's first read and its own write is never overwritten.
 */
$overlap = static function (string $caller): array {
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/order-lock-overlap.php') . ' ' . escapeshellarg($caller);
    $output = (string) shell_exec($command . ' 2>&1');
    $decoded = json_decode($output, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Fixture failed: ' . $output);
    }
    return $decoded;
};

return [
    'order lock: a confirm that lands while start waits for its reader session is not overwritten' => function () use ($overlap): void {
        $r = $overlap('start_confirm_lands_during_session');
        assert_same(false, $r['success'], 'Start B must be refused.');
        assert_same(false, $r['has_access_token'], 'Start B must not hand out a reader session.');
        assert_same('completed', $r['storage']['_prwc_payment_state'], 'The confirmed charge for trace A must stay recorded.');
        assert_same('prwc-21-TRACE', $r['storage']['_prwc_internal_trace_id'], 'Trace A must not be replaced.');
        assert_same('u-A', $r['storage']['_prwc_card_payment_uuid']);
    },
    'order lock: a cancel does not overwrite a confirm that landed after its first read' => function () use ($overlap): void {
        $r = $overlap('cancel_after_confirm_landed');
        assert_same(false, $r['success']);
        assert_same('completed', $r['storage']['_prwc_payment_state']);
    },
    'order lock: a confirm after a cancel landed still records the charge' => function () use ($overlap): void {
        $r = $overlap('confirm_after_cancel_landed');
        assert_same(true, $r['success']);
        assert_same('completed', $r['storage']['_prwc_payment_state']);
        assert_same('u-1', $r['storage']['_prwc_card_payment_uuid']);
    },
    'order lock: start, confirm and cancel take the lock and release it' => function () use ($overlap): void {
        foreach (['start_confirm_lands_during_session', 'cancel_after_confirm_landed', 'confirm_after_cancel_landed'] as $caller) {
            $r = $overlap($caller);
            assert_true($r['acquired'] >= 1, "{$caller}: the order lock must be taken.");
            assert_same(0, $r['held_at_send'], "{$caller}: the order lock must be released before the response is sent.");
        }
    },
    'order lock: a confirm refused by a held lock tells the cashier the card was charged' => function () use ($overlap): void {
        $r = $overlap('confirm_locked');
        assert_same(false, $r['success']);
        assert_true(strpos((string) $r['error'], 'Do not charge the card again') !== false, 'Error: ' . var_export($r['error'], true));
    },
    'order lock: a held lock refuses start, confirm and cancel without writes' => function () use ($overlap): void {
        foreach (['start_locked' => 'canceled', 'confirm_locked' => 'pending', 'cancel_locked' => 'pending'] as $caller => $state) {
            $r = $overlap($caller);
            assert_same(false, $r['success'], "{$caller}: must be refused.");
            assert_same(false, $r['has_access_token'], "{$caller}: no reader session.");
            assert_same($state, $r['storage']['_prwc_payment_state'], "{$caller}: storage must be unchanged.");
        }
    },
];
