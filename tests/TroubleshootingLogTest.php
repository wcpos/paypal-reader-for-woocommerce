<?php

declare(strict_types=1);

/** What the till handlers write to the WooCommerce log, through the confirm-payment-live fixture. */
$run = static function (string $caller): array {
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/confirm-payment-live.php') . ' ' . escapeshellarg($caller);
    $output = (string) shell_exec($command . ' 2>&1');
    $decoded = json_decode($output, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Fixture failed: ' . $output);
    }
    return $decoded;
};

$browser_lines = static function (array $r): array {
    return array_values(array_filter($r['logs'], static function (string $line): bool {
        return strpos($line, ' browser ') !== false;
    }));
};

return [
    'browser log: a cashier\'s reader trace is written tagged with order and trace, secrets redacted' => function () use ($run, $browser_lines): void {
        $r = $run('log_valid');
        assert_same(true, $r['success'], 'The log post is answered with success.');
        assert_same(false, $r['saved'], 'The log endpoint never writes the order.');
        assert_same([], $r['notes']);
        $lines = $browser_lines($r);
        assert_count_is(3, $lines, implode("\n", $r['logs']));
        $all = implode("\n", $r['logs']);
        assert_true(strpos($all, 'SECRET') === false, 'Secrets must be redacted: ' . $all);
        foreach ($lines as $line) {
            assert_true(strpos($line, 'info order=21 trace=prwc-21-TRACE browser ') === 0, $line);
            assert_true(strpos($line, "\n") === false, 'An entry stays on one line: ' . $line);
        }
        assert_true(strpos($lines[0], 'ws_sent') !== false && strpos($lines[0], 'PAYMENT_REQUEST') !== false, $lines[0]);
        assert_true(strpos($lines[1], 'ws_received') !== false && strpos($lines[1], 'u-1') !== false, $lines[1]);
        assert_true(strpos($lines[2], 'order=99') === false, 'A forged event name cannot inject a tag: ' . $lines[2]);
    },
    'browser log: refused without a cashier, and nothing from the browser is written' => function () use ($run, $browser_lines): void {
        $r = $run('log_key_only');
        assert_same(false, $r['success']);
        assert_same([], $browser_lines($r));
        assert_true(strpos(implode("\n", $r['logs']), 'log_trace refused') !== false, implode("\n", $r['logs']));
    },
    'browser log: entries per post and bytes per entry are capped' => function () use ($run, $browser_lines): void {
        $r = $run('log_flood');
        assert_same(true, $r['success']);
        $lines = $browser_lines($r);
        assert_count_is(20, $lines);
        foreach ($lines as $line) {
            assert_true(strlen($line) <= 4096 + strlen('info '), 'Entry too long: ' . strlen($line));
        }
        assert_true(strpos(implode("\n", $r['logs']), 'dropped 40') !== false, 'The dropped entries are reported.');
    },
    'decision log: a confirm refused for a different trace logs the reason and both traces' => function () use ($run): void {
        $all = implode("\n", $run('wrong_trace')['logs']);
        assert_true(strpos($all, 'warning order=21 trace=prwc-21-OTHER confirm_payment refused: no payment is waiting') !== false, $all);
        assert_true(strpos($all, 'prwc-21-TRACE') !== false, 'The stored trace is logged: ' . $all);
    },
    'decision log: an expired COMPLETED result is logged as an error with its card payment id' => function () use ($run): void {
        $all = implode("\n", $run('stale')['logs']);
        assert_true(preg_match('/^error order=21 .*older than .*"card_payment_uuid":"u-1"/m', $all) === 1, $all);
    },
    'decision log: a confirmed payment is logged with its card payment id' => function () use ($run): void {
        $all = implode("\n", $run('valid_token')['logs']);
        assert_true(preg_match('/^info order=21 trace=prwc-21-TRACE confirm_payment: confirmed .*"card_payment_uuid":"u-1"/m', $all) === 1, $all);
    },
    'decision log: a cashier refusal names the reason' => function () use ($run): void {
        $all = implode("\n", $run('expired_token')['logs']);
        assert_true(strpos($all, 'warning order=21 confirm_payment refused: no valid cashier token') !== false, $all);
    },
];
