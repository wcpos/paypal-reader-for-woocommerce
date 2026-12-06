<?php

declare(strict_types=1);

/** tests/run.php exits non-zero unless it ran at least one test and reached its summary. */
$run_in = static function (array $test_files): int {
    $dir = sys_get_temp_dir() . '/prwc-runner-' . bin2hex(random_bytes(4));
    mkdir($dir);
    copy(__DIR__ . '/run.php', $dir . '/run.php');
    copy(__DIR__ . '/bootstrap.php', $dir . '/bootstrap.php');
    foreach ($test_files as $name => $code) {
        file_put_contents($dir . '/' . $name, $code);
    }
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . '/run.php') . ' 2>&1', $output, $exit);
    array_map('unlink', glob($dir . '/*'));
    rmdir($dir);
    return $exit;
};

return [
    'runner: a run with no tests fails' => function () use ($run_in): void {
        assert_true($run_in([]) !== 0, 'Zero tests must not pass.');
    },
    'runner: a test file that exits while loading fails the run' => function () use ($run_in): void {
        assert_true($run_in(['ExitsTest.php' => "<?php\nexit;\n"]) !== 0, 'A run cut short must not pass.');
    },
    'runner: a passing test passes the run' => function () use ($run_in): void {
        assert_same(0, $run_in(['PassesTest.php' => "<?php\nreturn ['passes' => function (): void {}];\n"]));
    },
];
