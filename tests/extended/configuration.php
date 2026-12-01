<?php
declare(strict_types=1);

namespace Componenta\StateMachine\Tests\Extended;

use Componenta\StateMachine\{CallbackGuard, Decision, DecisionStatus, Definition, GuardDecision, Transition, TransitionEvaluation};
use ErrorException;
use InvalidArgumentException;
use RuntimeException;
use stdClass;

error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__ . '/../bootstrap.php';

// Deliberate invalid inputs are tested at runtime, independently of PHPStan.
enum ConfigurationState { case A; case B; }
enum ForeignState { case A; case B; }
enum ConfigurationTrigger: string { case Run = 'go'; }

final class ConfigurationOracle
{
    private int $assertions = 0;
    private int $guardCalls = 0;

    public function run(): void
    {
        $guard = new CallbackGuard(function (): GuardDecision {
            ++$this->guardCalls;
            return GuardDecision::allow();
        });
        $states = ConfigurationState::cases();
        $triggers = ['go', ConfigurationTrigger::Run];
        $catalog = [];
        foreach ($states as $source) {
            foreach ($triggers as $trigger) {
                foreach ($states as $target) {
                    foreach ([null, $guard] as $condition) {
                        $catalog[] = new Transition($source, $trigger, $target, $condition);
                    }
                }
            }
        }
        $accepted = $rejected = 0;
        foreach (self::sequences($catalog, 4) as $edges) {
            $this->checkGraph($edges) ? ++$accepted : ++$rejected;
        }
        $this->same(12937, $accepted, 'accepted graph configurations');
        $this->same(56968, $rejected, 'rejected graph configurations');
        printf("Graph configurations: %d accepted, %d rejected\n", $accepted, $rejected);

        $catalog = [];
        foreach ($states as $target) {
            $edge = new Transition(ConfigurationState::A, 'go', $target, $guard);
            $catalog[] = new TransitionEvaluation($edge, GuardDecision::allow());
            $catalog[] = new TransitionEvaluation($edge, GuardDecision::deny('denied'));
            $catalog[] = new TransitionEvaluation(new Transition(ConfigurationState::A, 'go', $target), GuardDecision::allow());
        }
        $catalog[] = new TransitionEvaluation(new Transition(ConfigurationState::B, 'go', ConfigurationState::A, $guard), GuardDecision::allow());
        $catalog[] = new TransitionEvaluation(new Transition(ConfigurationState::A, ConfigurationTrigger::Run, ConfigurationState::B, $guard), GuardDecision::allow());
        $catalog[] = new TransitionEvaluation(new Transition(ForeignState::A, 'go', ForeignState::B, $guard), GuardDecision::allow());
        $catalog[] = new stdClass();
        $accepted = $rejected = 0;
        foreach (self::sequences($catalog, 4) as $items) {
            $this->checkDecision($items) ? ++$accepted : ++$rejected;
        }
        $this->same(15, $accepted, 'accepted decision configurations');
        $this->same(11096, $rejected, 'rejected decision configurations');
        $this->same(0, $this->guardCalls, 'construction and structural queries must not invoke guards');
        printf("Decision configurations: %d accepted, %d rejected\n", $accepted, $rejected);
        printf("Configuration oracle: %d assertions passed\n", $this->assertions);
    }

    /** Enumerate all ordered sequences, including repetitions and the empty sequence. */
    private static function sequences(array $catalog, int $remaining, array $prefix = []): iterable
    {
        yield $prefix;
        if ($remaining === 0) {
            return;
        }
        foreach ($catalog as $item) {
            yield from self::sequences($catalog, $remaining - 1, [...$prefix, $item]);
        }
    }

    /** A linear pairwise oracle, independent of the graph's encoded indexes. */
    private static function firstConflict(array $edges): ?int
    {
        foreach ($edges as $index => $edge) {
            foreach (array_slice($edges, 0, $index) as $previous) {
                if ($previous->from === $edge->from && $previous->trigger === $edge->trigger
                    && ($previous->to === $edge->to || $previous->guard === null || $edge->guard === null)) {
                    return $index + 1;
                }
            }
        }
        return null;
    }

    private function checkGraph(array $edges): bool
    {
        $conflict = self::firstConflict($edges);
        $reads = 0;
        $source = (static function () use ($edges, &$reads): iterable {
            foreach ($edges as $edge) {
                ++$reads;
                yield 'duplicate-key' => $edge;
            }
        })();
        try {
            $definition = new Definition(ConfigurationState::class, ConfigurationState::A, $source);
        } catch (InvalidArgumentException) {
            $this->same(true, $conflict !== null, 'unexpected graph rejection');
            $this->same($conflict, $reads, 'first conflicting element');
            return false;
        }
        $this->same(null, $conflict, 'invalid graph accepted');
        $this->same(count($edges), $reads, 'generator read count');
        $this->same($edges, $definition->transitions(), 'global edge order');
        $this->same(ConfigurationState::cases(), $definition->states(), 'states');
        foreach (ConfigurationState::cases() as $state) {
            $outgoing = array_values(array_filter($edges, static fn (Transition $edge): bool => $edge->from === $state));
            $this->same($outgoing, $definition->transitionsFrom($state), 'outgoing order');
            $ordered = [];
            foreach ($outgoing as $edge) {
                if (!in_array($edge->trigger, $ordered, true)) {
                    $ordered[] = $edge->trigger;
                }
            }
            $this->same($ordered, $definition->triggersFrom($state), 'trigger order');
            foreach (['go', ConfigurationTrigger::Run] as $trigger) {
                $expected = array_values(array_filter($outgoing, static fn (Transition $edge): bool => $edge->trigger === $trigger));
                $this->same($expected, $definition->candidates($state, $trigger), 'candidate identity and order');
            }
        }
        $this->same(0, $this->guardCalls, 'structural queries invoked guard');
        return true;
    }

    private function checkDecision(array $items): bool
    {
        $expected = true;
        $edges = [];
        foreach ($items as $item) {
            if (!$item instanceof TransitionEvaluation || $item->transition->from !== ConfigurationState::A || $item->transition->trigger !== 'go') {
                $expected = false;
                break;
            }
            $edges[] = $item->transition;
        }
        $expected = $expected && self::firstConflict($edges) === null;
        $input = [];
        foreach ($items as $index => $item) {
            $input['item-' . $index] = $item;
        }
        try {
            $decision = new Decision(ConfigurationState::A, 'go', $input);
        } catch (InvalidArgumentException) {
            $this->same(false, $expected, 'unexpected decision rejection');
            return false;
        }
        $this->same(true, $expected, 'invalid decision accepted');
        $allowed = array_values(array_filter($items, static fn (TransitionEvaluation $item): bool => $item->verdict->reason === null));
        $status = $items === [] ? DecisionStatus::Unavailable : match (count($allowed)) {
            0 => DecisionStatus::Blocked,
            1 => DecisionStatus::Allowed,
            default => DecisionStatus::Ambiguous,
        };
        $this->same(ConfigurationState::A, $decision->from, 'decision source');
        $this->same('go', $decision->trigger, 'decision trigger');
        $this->same($status, $decision->status, 'decision status');
        $this->same(count($allowed) === 1 ? $allowed[0]->transition : null, $decision->transition, 'selected edge');
        $this->same($items, $decision->evaluations, 'normalized evaluations');
        $this->same(0, $this->guardCalls, 'decision construction invoked guard');
        return true;
    }

    private function same(mixed $expected, mixed $actual, string $where): void
    {
        ++$this->assertions;
        if ($expected !== $actual) {
            throw new RuntimeException(sprintf('Configuration assertion %d failed: %s', $this->assertions, $where));
        }
    }
}

(new ConfigurationOracle())->run();
