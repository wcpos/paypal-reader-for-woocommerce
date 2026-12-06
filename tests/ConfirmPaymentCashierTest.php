<?php

declare(strict_types=1);

/** Confirm requires a cashier and the matching, unpaid, pending payment attempt. */
$confirm = static function (string $caller): array {
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/confirm-payment-live.php') . ' ' . escapeshellarg($caller);
    $output = (string) shell_exec($command . ' 2>&1');
    $decoded = json_decode($output, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Fixture failed: ' . $output);
    }
    return $decoded;
};

$refused = static function (array $r, string $who, bool $unwritten = true): void {
    assert_same(false, $r['success'] ?? null, "{$who}: confirm_payment must be refused.");
    assert_same(false, $r['completed'] ?? null, "{$who}: the order must not be set to completed.");
    if ($unwritten) {
        assert_same(false, $r['saved'] ?? null, "{$who}: the order must not be written.");
    }
};

return [
    'confirm payment: order key and nonce alone are refused without writes' => function () use ($confirm, $refused): void {
        $refused($confirm('key_only'), 'key only');
    },
    'confirm payment: an expired cashier token is refused without writes' => function () use ($confirm, $refused): void {
        $refused($confirm('expired_token'), 'expired token');
    },
    'confirm payment: a token for another order is refused without writes' => function () use ($confirm, $refused): void {
        $refused($confirm('other_order_token'), 'other order token');
    },
    'confirm payment: an order with no started attempt is refused without writes' => function () use ($confirm, $refused): void {
        $refused($confirm('no_start'), 'no start');
    },
    'confirm payment: a different trace is refused without writes' => function () use ($confirm, $refused): void {
        $refused($confirm('wrong_trace'), 'wrong trace');
    },
    'confirm payment: a missing posted trace is refused without writes' => function () use ($confirm, $refused): void {
        $refused($confirm('no_trace_posted'), 'no trace posted');
    },
    'confirm payment: an already completed attempt is refused without writes' => function () use ($confirm, $refused): void {
        $refused($confirm('replayed'), 'replayed');
    },
    'confirm payment: a paid order is refused without writes' => function () use ($confirm, $refused): void {
        $refused($confirm('paid'), 'paid');
    },
    'confirm payment: a changed order total is refused even when the reported amount matches' => function () use ($confirm, $refused): void {
        $result = $confirm('total_changed');
        $refused($result, 'total changed', false);
        assert_same('amount_mismatch', $result['state']);
        assert_true(strpos($result['error'], 'Do not charge the card again') !== false);
        assert_true(strpos(implode("\n", $result['notes']), 'u-1') !== false);
    },
    'confirm payment: a valid cashier token completes the matching attempt' => function () use ($confirm): void {
        $r = $confirm('valid_token');
        assert_same(true, $r['success'] ?? null);
        assert_same(true, $r['completed'] ?? null);
        assert_same('till_confirmed', $r['verification']);
        assert_same(['PayPal Reader payment confirmed at the till. Not verified with PayPal.'], $r['notes']);
        assert_same('21', $r['claim']);
        assert_same(false, $r['add_option_called']);
    },
    'confirm payment: stale attempt expires' => function () use ($confirm, $refused): void {
        $result = $confirm('stale');
        $refused($result, 'stale', false);
        assert_same('expired', $result['state']);
        assert_true(strpos($result['error'], 'Do not charge the card again') !== false);
        assert_true(strpos(implode("\n", $result['notes']), 'u-1') !== false);
    },
    'confirm payment: no_started_at expires' => function () use ($confirm, $refused): void {
        $result = $confirm('no_started_at');
        $refused($result, 'no_started_at', false);
        assert_same('expired', $result['state']);
    },
    'confirm payment: empty_uuid is refused without a claim' => function () use ($confirm, $refused): void {
        $result = $confirm('empty_uuid');
        $refused($result, 'empty_uuid', false);
        assert_true(strpos($result['error'], 'Do not charge the card again') !== false);
        assert_same('missing_payment_id', $result['state']);
        assert_same(null, $result['claim']);
    },
    'confirm payment: array_uuid is refused without a claim' => function () use ($confirm, $refused): void {
        $result = $confirm('array_uuid');
        $refused($result, 'array_uuid', false);
        assert_same('missing_payment_id', $result['state']);
        assert_same(null, $result['claim']);
    },
    'confirm payment: claimed_elsewhere preserves the first order' => function () use ($confirm, $refused): void {
        $result = $confirm('claimed_elsewhere');
        $refused($result, 'claimed_elsewhere', false);
        assert_same('duplicate_payment', $result['state']);
        assert_same('22', $result['claim']);
        assert_true(strpos(implode("\n", $result['notes']), 'order #22') !== false);
        assert_true(strpos($result['error'], 'Do not charge the card again') !== false);
    },
    'confirm payment: claim_db_error leaves the attempt unchanged' => function () use ($confirm, $refused): void {
        $result = $confirm('claim_db_error');
        $refused($result, 'claim_db_error', false);
        assert_same(null, $result['state']);
        assert_same(false, $result['saved']);
        assert_same(null, $result['claim']);
        assert_true(strpos(implode("\n", $result['notes']), 'could not be recorded') !== false);
        assert_true(strpos($result['error'], 'Do not charge the card again') !== false);
    },
    'confirm payment: claimed_same allows a retry' => function () use ($confirm): void {
        $result = $confirm('claimed_same');
        assert_same(true, $result['success']);
        assert_same('21', $result['claim']);
    },
    'confirm payment: a logged-in user WCPOS lets edit the order confirms the matching attempt' => function () use ($confirm): void {
        assert_same(true, $confirm('cookie_cashier')['success'] ?? null);
    },
    'confirm payment: a mismatched reported amount is refused' => function () use ($confirm, $refused): void {
        $result = $confirm('reported_mismatch');
        $refused($result, 'reported mismatch', false);
        assert_same('amount_mismatch', $result['state']);
        assert_true(strpos($result['error'], 'Do not charge the card again') !== false);
        assert_true(strpos(implode("\n", $result['notes']), 'u-1') !== false);
    },
    'confirm payment: missing stored and posted traces are refused without writes' => function () use ($confirm, $refused): void {
        $refused($confirm('no_trace_both'), 'no trace both');
    },
    'confirm payment: a lowercase completed status is refused without completing the order' => function () use ($confirm, $refused): void {
        $refused($confirm('lowercase_completed'), 'lowercase completed', false);
    },
    'cancel payment: order key and nonce alone are refused without writes' => function () use ($confirm): void {
        $r = $confirm('cancel_key_only');
        assert_same(false, $r['success'] ?? null);
        assert_same(false, $r['canceled'] ?? null);
        assert_same(false, $r['saved'] ?? null);
    },
    'confirm payment: a completed result after a cancel request is recorded' => function () use ($confirm): void {
        $r = $confirm('canceled_then_completed');
        assert_same(true, $r['success'] ?? null);
        assert_same(true, $r['completed'] ?? null);
        assert_same(['PayPal Reader payment confirmed at the till. Not verified with PayPal.'], $r['notes']);
        assert_same('21', $r['claim']);
    },
    'cancel payment: a confirmed charge is not overwritten' => function () use ($confirm): void {
        $r = $confirm('cancel_after_completed');
        assert_same(false, $r['success'] ?? null);
        assert_same(false, $r['canceled'] ?? null);
        assert_same(false, $r['saved'] ?? null);
    },
    'cancel payment: a valid cashier token cancels the payment' => function () use ($confirm): void {
        $r = $confirm('cancel_valid_token');
        assert_same(true, $r['success'] ?? null);
        assert_same(true, $r['canceled'] ?? null);
    },
];
