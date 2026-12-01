<?php
declare(strict_types=1);

// Both explicitly typed and inferred machines must reject the foreign state.
$data = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
if ($data['totals']['errors'] !== 0 || $data['totals']['file_errors'] !== 2 || count($data['files']) !== 1) {
    throw new RuntimeException('Unexpected PHPStan negative-control report.');
}
$file = array_values($data['files'])[0];
$errors = array_map(static fn (array $message): array => [$message['line'], $message['identifier'] ?? null], $file['messages']);
if ($errors !== [[16, 'argument.type'], [26, 'argument.type']]) {
    throw new RuntimeException('PHPStan did not reject exactly the two foreign-state arguments.');
}
echo "Static negative controls passed.\n";
