<?php

declare(strict_types=1);

$run_fixture = static function (string $constant, string $environment, string $filter): array {
    $args = [PHP_BINARY, __DIR__ . '/fixtures/mock-mode-gate.php', $constant, $environment, $filter];
    $output = shell_exec(implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1');
    $result = json_decode((string) $output, true);
    if (!is_array($result)) {
        throw new RuntimeException('Fixture failed: ' . $output);
    }
    return $result;
};

return [
    'mock gate: the filter alone cannot switch mock mode on' => function () use ($run_fixture): void {
        $result = $run_fixture('none', 'local', 'on');
        assert_same(false, $result['mock']);
        assert_true($result['mode'] !== 'mock');
        assert_same(false, $result['notice']);
    },
    'mock gate: the constant is refused in production' => function () use ($run_fixture): void {
        $result = $run_fixture('true', 'production', 'off');
        assert_same(false, $result['mock']);
        assert_true($result['mode'] !== 'mock');
        assert_same(false, $result['notice']);
    },
    'mock gate: the constant is refused when the environment type is unknown' => function () use ($run_fixture): void {
        $result = $run_fixture('true', 'undefined', 'off');
        assert_same(false, $result['mock']);
        assert_true($result['mode'] !== 'mock');
    },
    'mock gate: the constant switches mock on outside production and shows the notice' => function () use ($run_fixture): void {
        $result = $run_fixture('true', 'local', 'off');
        assert_same(true, $result['mock']);
        assert_same('mock', $result['mode']);
        assert_same(true, $result['notice']);
    },
    'mock gate: the constant switches mock on in staging' => function () use ($run_fixture): void {
        $result = $run_fixture('true', 'staging', 'off');
        assert_same(true, $result['mock']);
        assert_same('mock', $result['mode']);
    },
    'mock gate: a string false constant stays off' => function () use ($run_fixture): void {
        $result = $run_fixture('false-string', 'local', 'off');
        assert_same(false, $result['mock']);
        assert_true($result['mode'] !== 'mock');
    },
];
