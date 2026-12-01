<?php
declare(strict_types=1);

// Treat unexpected PHP diagnostics as failures, including without PHPUnit.
error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/ContractSuite.php';

use Componenta\StateMachine\Tests\ContractSuite;

$passed = $failed = 0;
foreach (ContractSuite::cases() as $name => $case) {
    try {
        $case();
        ++$passed;
        echo "PASS $name\n";
    } catch (Throwable $e) {
        ++$failed;
        fwrite(STDERR, "FAIL $name: {$e->getMessage()}\n");
    }
}
printf("%d passed, %d failed\n", $passed, $failed);
if ($passed + $failed === 0) {
    fwrite(STDERR, "No contract scenarios executed.\n");
    exit(1);
}
exit($failed === 0 ? 0 : 1);
