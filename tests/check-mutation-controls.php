<?php
declare(strict_types=1);

// Infection 0.35.14's full JSON reporter includes each mutation's diff,
// original path, classification and test framework output. Do not select
// controls by a hash of the source file or a fixed source line number.
$report = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$stats = $report['stats'];
if ($stats['totalMutantsCount'] < 2
    || $stats['errorCount'] !== 0
    || $stats['syntaxErrorCount'] !== 0
    || $stats['timeOutCount'] !== 0
    || $stats['killedCount'] !== count($report['killed'])
    || $stats['escapedCount'] !== count($report['escaped'])) {
    throw new RuntimeException('Unexpected mutation report totals or execution failures.');
}

/** @return array<string, mixed> */
function control(array $mutants, string $mutator, string $before, string $after): array
{
    $matches = [];
    foreach ($mutants as $mutant) {
        $meta = $mutant['mutator'];
        $path = '/' . str_replace('\\', '/', $meta['originalFilePath']);
        if ($meta['mutatorName'] !== $mutator || !str_ends_with($path, '/src/Definition.php')) {
            continue;
        }
        $removed = $added = false;
        foreach (explode("\n", $mutant['diff']) as $line) {
            $removed = $removed || (str_starts_with($line, '-') && trim(substr($line, 1)) === $before);
            $added = $added || (str_starts_with($line, '+') && trim(substr($line, 1)) === $after);
        }
        if ($removed && $added) {
            $matches[] = $mutant;
        }
    }
    if (count($matches) !== 1) {
        throw new RuntimeException('Expected exactly one ' . $mutator . ' control, got ' . count($matches) . '.');
    }
    return $matches[0];
}

$positive = control(
    $report['killed'],
    'FalseValue',
    'if (!enum_exists($stateEnum, false) || !$initial instanceof $stateEnum) {',
    'if (!enum_exists($stateEnum, true) || !$initial instanceof $stateEnum) {',
);
if (!str_contains($positive['processOutput'], 'invalid state enum names do not invoke application autoloaders')
    || !str_contains($positive['processOutput'], 'Failed asserting')) {
    throw new RuntimeException('Positive mutation control did not fail the intended assertion.');
}

$negative = control(
    $report['escaped'],
    'Concat',
    "return is_string(\$trigger) ? 's:' . \$trigger : 'e:' . \$trigger::class . ':' . \$trigger->name;",
    "return is_string(\$trigger) ? \$trigger . 's:' : 'e:' . \$trigger::class . ':' . \$trigger->name;",
);
if (!str_contains($negative['processOutput'], 'OK (')) {
    throw new RuntimeException('Negative mutation control did not complete successfully.');
}

echo "Mutation controls passed: autoload assertion failed; equivalent encoding survived.\n";
