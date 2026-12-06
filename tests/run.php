<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

// A test file that exits while loading (the plugin file exits without ABSPATH) would otherwise end the run with 0.
$finished = false;
register_shutdown_function(static function () use (&$finished): void {
    if (!$finished) {
        fwrite(STDERR, "The test run ended before its summary.\n");
        exit(1);
    }
});

$tests = [];
foreach (glob(__DIR__ . '/*Test.php') as $file) {
    $cases = require $file;
    foreach ($cases as $name => $test) {
        $tests[$name] = $test;
    }
}

$passed = 0;
$failed = 0;

foreach ($tests as $name => $test) {
    try {
        $test();
        fwrite(STDOUT, "PASS {$name}\n");
        $passed++;
    } catch (Throwable $throwable) {
        fwrite(STDERR, "FAIL {$name}: {$throwable->getMessage()}\n");
        $failed++;
    }
}

fwrite(STDOUT, sprintf("\nTests: %d passed, %d failed\n", $passed, $failed));
$finished = true;
if ($passed + $failed === 0) {
    fwrite(STDERR, "No tests ran.\n");
    exit(1);
}
exit($failed > 0 ? 1 : 0);
