<?php
declare(strict_types=1);

// Exercise the real CLI gate, including its nonzero exit status on regression.
$line = "  Lines: 100.00% (122/122)\n";
$path = "  Branches: 95.00% (95/100)\n  Paths: 90.00% (9/10)\n";
$classRow = "  Methods: 100.00% (2/2)   Lines: 100.00% (2/2)\n";
$max = PHP_INT_MAX;
$almost = $max - 1;
$tooLarge = $max . '0';
$cases = [
    'line summary at threshold' => [$line . $classRow, 'line', null],
    'all metrics at threshold' => [$line . $path . $classRow, 'path', null],
    'Windows line endings' => [str_replace("\n", "\r\n", $line . $path), 'path', null],
    'rounded regression' => ["  Lines: 100.00% (99999/100000)\n", 'line', 'Lines coverage 99999/100000'],
    'maximum count' => ["  Lines: 100.00% ($max/$max)\n", 'line', null],
    'one missing at maximum count' => ["  Lines: 100.00% ($almost/$max)\n", 'line', "Lines coverage $almost/$max"],
    'out of range count' => ["  Lines: 100.00% ($max/$tooLarge)\n", 'line', 'Lines coverage count out of range'],
    'fractional branch threshold' => [$line . str_replace('95/100', '18/19', $path), 'path', 'Branches coverage 18/19'],
    'first passing branch count' => [$line . str_replace('95/100', '20/21', $path), 'path', null],
    'empty denominator' => ["  Lines: 0.00% (0/0)\n", 'line', 'Lines coverage 0/0'],
    'impossible count' => ["  Lines: 101.00% (101/100)\n", 'line', 'Lines coverage 101/100'],
    'no overall summary' => [$classRow, 'line', 'Expected exactly one overall Lines'],
    'duplicate summary' => [$line . $line, 'line', 'Expected exactly one overall Lines'],
    'branch regression' => [$line . str_replace('95/100', '94/100', $path), 'path', 'Branches coverage 94/100'],
    'path regression' => [$line . str_replace('9/10', '8/10', $path), 'path', 'Paths coverage 8/10'],
    'missing path summary' => [$line . "  Branches: 95.00% (95/100)\n", 'path', 'Expected exactly one overall Paths'],
    'missing branch summary' => [$line . "  Paths: 90.00% (9/10)\n", 'path', 'Expected exactly one overall Branches'],
];
$file = tempnam(sys_get_temp_dir(), 'state-machine-coverage-');
if ($file === false) {
    throw new RuntimeException('Cannot create coverage test fixture.');
}
try {
    foreach ($cases as $name => [$report, $mode, $expectedError]) {
        if (file_put_contents($file, $report) !== strlen($report)) {
            throw new RuntimeException('Cannot write coverage fixture.');
        }
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', __DIR__ . '/check-coverage.php', $file, $mode],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start coverage checker.');
        }
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        if ($expectedError === null ? $exit !== 0 || !str_contains($output, 'Lines coverage:') : $exit === 0 || !str_contains($error, $expectedError)) {
            throw new RuntimeException('Unexpected coverage-control result: ' . $name . "\n" . $output . $error);
        }
    }
} finally {
    unlink($file);
}
printf("Coverage controls: %d passed\n", count($cases));
