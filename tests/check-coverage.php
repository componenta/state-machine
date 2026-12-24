<?php
declare(strict_types=1);

// Compare raw covered/total counts rather than rounded report percentages.
// Match only the overall summary, not the per-class table.
if ($argc !== 3 || !in_array($argv[2], ['line', 'path'], true)) {
    throw new InvalidArgumentException('Usage: php tests/check-coverage.php REPORT line|path');
}
$report = file_get_contents($argv[1]);
if ($report === false) {
    throw new RuntimeException('Cannot read the coverage report.');
}

$minimum = ['Lines' => 100];
if ($argv[2] === 'path') {
    $minimum += ['Branches' => 95, 'Paths' => 90];
}
foreach ($minimum as $metric => $threshold) {
    $pattern = '/^\h*' . $metric . ':\h+\d+(?:\.\d+)?%\h+\(\h*(\d+)\h*\/\h*(\d+)\h*\)\h*\r?$/m';
    if (preg_match_all($pattern, $report, $matches, PREG_SET_ORDER) !== 1) {
        throw new RuntimeException('Expected exactly one overall ' . $metric . ' coverage summary.');
    }
    $covered = filter_var(ltrim($matches[0][1], '0') ?: '0', FILTER_VALIDATE_INT);
    $total = filter_var(ltrim($matches[0][2], '0') ?: '0', FILTER_VALIDATE_INT);
    if ($covered === false || $total === false) {
        throw new RuntimeException($metric . ' coverage count out of range.');
    }
    // Compute ceil(total * threshold / 100) without overflowing into floats.
    $required = intdiv($total, 100) * $threshold + intdiv(($total % 100) * $threshold + 99, 100);
    if ($total === 0 || $covered > $total || $covered < $required) {
        throw new RuntimeException(sprintf('%s coverage %d/%d does not meet the %d%% threshold.', $metric, $covered, $total, $threshold));
    }
    printf("%s coverage: %d/%d (minimum %d%%)\n", $metric, $covered, $total, $threshold);
}
