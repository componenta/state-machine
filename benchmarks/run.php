<?php
declare(strict_types=1);

require __DIR__ . '/../tests/bootstrap.php';

use Componenta\StateMachine\{CallbackGuard, Definition, GuardDecision, StateMachine, Transition};

enum BenchmarkState { case A; case B; case C; case D; case E; case F; case G; case H; }

/** Median wall-clock nanoseconds per operation, excluding warmup and graph setup. */
function medianNs(callable $operation, int $iterations): float
{
    for ($i = 0; $i < min($iterations, 10000); ++$i) {
        $operation();
    }
    $runs = [];
    for ($run = 0; $run < 5; ++$run) {
        $start = hrtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $operation();
        }
        $runs[] = (hrtime(true) - $start) / $iterations;
    }
    sort($runs);
    return $runs[2];
}

$iterations = 100000;
if (isset($argv[1])) {
    $value = filter_var($argv[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($value === false) {
        throw new InvalidArgumentException('Expected a positive iteration count.');
    }
    $iterations = $value;
}
printf("PHP %s; %d iterations/run; 5 runs; opcache.enable_cli=%s\n", PHP_VERSION, $iterations, ini_get('opcache.enable_cli'));

foreach ([1000, 10000, 50000, 100000] as $count) {
    gc_collect_cycles();
    $baseline = memory_get_usage();
    memory_reset_peak_usage();
    $start = hrtime(true);
    $definition = new Definition(BenchmarkState::class, BenchmarkState::A, (static function () use ($count): iterable {
        for ($i = 0; $i < $count; ++$i) {
            yield new Transition(BenchmarkState::A, 't' . $i, BenchmarkState::B);
        }
    })());
    $construction = (hrtime(true) - $start) / 1e6;
    $retained = (memory_get_usage() - $baseline) / 1048576;
    $peak = (memory_get_peak_usage() - $baseline) / 1048576;
    $machine = new StateMachine($definition);
    $trigger = 't' . ($count - 1);
    printf(
        "edges=%d construction=%.2f ms retained=%.2f MiB peak=%.2f MiB candidates=%.0f ns can=%.0f ns next=%.0f ns\n",
        $count, $construction, $retained, $peak,
        medianNs(fn () => $definition->candidates(BenchmarkState::A, $trigger), $iterations),
        medianNs(fn () => $machine->can(BenchmarkState::A, $trigger), $iterations),
        medianNs(fn () => $machine->next(BenchmarkState::A, $trigger), $iterations),
    );
    unset($machine, $definition);
}

foreach ([1, 2, 4, 8] as $count) {
    $edges = [];
    foreach (array_slice(BenchmarkState::cases(), 0, $count) as $i => $target) {
        $edges[] = new Transition(BenchmarkState::A, 'go', $target, new CallbackGuard(
            static fn (mixed $context): GuardDecision => $context === $i
                ? GuardDecision::allow() : GuardDecision::deny('denied'),
        ));
    }
    $machine = new StateMachine(new Definition(BenchmarkState::class, BenchmarkState::A, $edges));
    printf("guards=%d decide=%.0f ns can=%.0f ns next=%.0f ns\n", $count,
        medianNs(fn () => $machine->decide(BenchmarkState::A, 'go', 0), $iterations),
        medianNs(fn () => $machine->can(BenchmarkState::A, 'go', 0), $iterations),
        medianNs(fn () => $machine->next(BenchmarkState::A, 'go', 0), $iterations),
    );
}
