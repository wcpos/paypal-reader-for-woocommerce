<?php

declare(strict_types=1);

/** The plugin runs only on WCPOS Pro 2.0.9 or newer; otherwise it registers nothing but its own notice. */
$boot = static function (string $pro): array {
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/bootstrap-gate.php') . ' ' . escapeshellarg($pro);
    $output = (string) shell_exec($command . ' 2>&1');
    $decoded = json_decode($output, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Fixture failed: ' . $output);
    }
    return $decoded;
};

return [
    'bootstrap gate: without WCPOS Pro only the notice is registered, after Pro defines its helpers' => function () use ($boot): void {
        $r = $boot('none');
        assert_same(['plugins_loaded', 'admin_notices'], $r['hooks']);
        assert_same(30, $r['plugins_loaded_priority'], 'Pro defines wcpos_pro_requires() at plugins_loaded 20; the gate must run after it.');
        assert_same(false, $r['gateway_registered']);
        assert_true(strpos($r['notice'], 'needs WCPOS Pro 2.0.9 or newer') !== false, 'Notice: ' . $r['notice']);
    },
    'bootstrap gate: an older WCPOS Pro registers only the notice' => function () use ($boot): void {
        $r = $boot('old');
        assert_same('2.0.9', $r['required']);
        assert_same(['plugins_loaded', 'admin_notices'], $r['hooks']);
        assert_same(false, $r['gateway_registered']);
        assert_true(strpos($r['notice'], 'needs WCPOS Pro 2.0.9 or newer') !== false);
    },
    'bootstrap gate: WCPOS Pro 2.0.9 or newer registers the gateway' => function () use ($boot): void {
        $r = $boot('ok');
        assert_same(true, $r['gateway_registered']);
        assert_same('', $r['notice']);
    },
];
