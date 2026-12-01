<?php
declare(strict_types=1);

// Run the actual standalone runner in isolation against controlled scenarios.
$directory = sys_get_temp_dir() . '/state-machine-runner-' . bin2hex(random_bytes(12));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Cannot create runner control directory.');
}
try {
    if (!copy(__DIR__ . '/run.php', $directory . '/run.php')
        || file_put_contents($directory . '/bootstrap.php', "<?php\n") === false
        || file_put_contents($directory . '/ContractSuite.php', <<<'FIXTURE'
<?php
declare(strict_types=1);
namespace Componenta\StateMachine\Tests;
final class ContractSuite
{
    public static function cases(): iterable
    {
        $mode = $GLOBALS['argv'][1];
        if ($mode === 'empty') {
            return;
        }
        yield 'probe' => static function () use ($mode): void {
            match ($mode) {
                'warning' => trigger_error('control warning', E_USER_WARNING),
                'notice' => trigger_error('control notice', E_USER_NOTICE),
                'deprecation' => trigger_error('control deprecation', E_USER_DEPRECATED),
                'suppressed' => @trigger_error('suppressed warning', E_USER_WARNING),
                'exception' => throw new \RuntimeException('control exception'),
                'success' => null,
                default => throw new \LogicException('Unknown control mode.'),
            };
        };
        yield 'later scenario' => static function (): void {};
    }
}
FIXTURE
        ) === false) {
        throw new RuntimeException('Cannot prepare runner controls.');
    }
    $cases = [
        'success' => [0, '2 passed, 0 failed', ''],
        'suppressed' => [0, '2 passed, 0 failed', ''],
        'warning' => [1, '1 passed, 1 failed', 'FAIL probe: control warning'],
        'notice' => [1, '1 passed, 1 failed', 'FAIL probe: control notice'],
        'deprecation' => [1, '1 passed, 1 failed', 'FAIL probe: control deprecation'],
        'exception' => [1, '1 passed, 1 failed', 'FAIL probe: control exception'],
        'empty' => [1, '0 passed, 0 failed', 'No contract scenarios executed.'],
    ];
    foreach ($cases as $mode => [$expectedExit, $expectedOutput, $expectedError]) {
        $process = proc_open([PHP_BINARY, $directory . '/run.php', $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start standalone runner control.');
        }
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        if ($exit !== $expectedExit || !str_contains($output, $expectedOutput)
            || ($expectedError === '' ? $error !== '' : !str_contains($error, $expectedError))) {
            throw new RuntimeException('Unexpected runner control result: ' . $mode . "\n" . $output . $error);
        }
    }
} finally {
    foreach (['run.php', 'bootstrap.php', 'ContractSuite.php'] as $name) {
        if (is_file($directory . '/' . $name)) {
            unlink($directory . '/' . $name);
        }
    }
    rmdir($directory);
}
printf("Standalone runner controls: %d passed\n", count($cases));
