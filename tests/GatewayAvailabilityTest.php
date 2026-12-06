<?php

declare(strict_types=1);

$availability_cases = [];
foreach (['pos' => true, 'legacy_pos' => false, 'web' => false, 'no_wcpos' => false] as $mode => $expected) {
    $availability_cases["GatewayAvailabilityTest: {$mode}"] = static function () use ($mode, $expected): void {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/gateway-availability.php') . ' ' . escapeshellarg($mode);
        $output = (string) shell_exec($command . ' 2>&1');
        assert_same(['available' => $expected], json_decode($output, true), 'Fixture output: ' . $output);
    };
}
return $availability_cases;
