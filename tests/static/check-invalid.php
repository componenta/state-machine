<?php
declare(strict_types=1);

// Require precisely the marked argument-type errors, not an arbitrary failure
// of the analyser. Derive line numbers from the fixture, not a second list.
$data = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$fixture = __DIR__ . '/invalid.php';
$expected = [];
foreach (file($fixture) as $index => $line) {
    if (str_contains($line, '// expect-argument-type')) {
        $expected[] = [$index + 1, 'argument.type'];
    }
}
if ($expected === []
    || $data['totals']['errors'] !== 0
    || $data['totals']['file_errors'] !== count($expected)
    || count($data['files']) !== 1) {
    throw new RuntimeException('Unexpected PHPStan negative-control report.');
}
$path = array_key_first($data['files']);
if (realpath($path) !== realpath($fixture)) {
    throw new RuntimeException('Unexpected source file in PHPStan report.');
}
$errors = array_map(static fn (array $message): array => [$message['line'], $message['identifier'] ?? null], $data['files'][$path]['messages']);
sort($errors);
if ($errors !== $expected) {
    throw new RuntimeException('PHPStan did not reject exactly the marked arguments.');
}
echo "Static negative controls passed.\n";
