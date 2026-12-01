<?php
declare(strict_types=1);

// Only the intentionally wrong state argument may be reported as errors.
$data = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
if ($data['totals']['errors'] !== 0 || $data['totals']['file_errors'] !== 1 || count($data['files']) !== 1) {
    throw new RuntimeException('Unexpected PHPStan negative-control report.');
}
$file = array_values($data['files'])[0];
$errors = array_map(static fn (array $message): array => [$message['line'], $message['identifier'] ?? null], $file['messages']);
if ($errors !== [[16, 'argument.type']]) {
    throw new RuntimeException('PHPStan did not reject exactly the foreign state.');
}
echo "Static negative controls passed.\n";
