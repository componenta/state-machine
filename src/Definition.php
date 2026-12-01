<?php
declare(strict_types=1);

namespace Componenta\StateMachine;

use Componenta\StateMachine\Internal\NonSerializable;
use UnitEnum;

/**
 * A compiled graph, independent of subject and context.
 *
 * @template TState of UnitEnum
 * @template-covariant TTrigger of string|UnitEnum
 */
final readonly class Definition
{
    use NonSerializable;

    /** @var list<Transition<TState, TTrigger>> */
    private array $edges;
    /** @var array<string, list<Transition<TState, TTrigger>>> */
    private array $outgoing;
    /** @var array<string, array<string, non-empty-list<Transition<TState, TTrigger>>>> */
    private array $groups;

    /** @var TState */
    public UnitEnum $initial;

    /**
     * The declared enum anchors TState; initial and edges are validated inputs.
     *
     * @param enum-string<TState> $stateEnum
     * @param iterable<Transition<UnitEnum, TTrigger>> $transitions
     */
    public function __construct(string $stateEnum, UnitEnum $initial, #[\SensitiveParameter] iterable $transitions)
    {
        if (!enum_exists($stateEnum, false) || !$initial instanceof $stateEnum) {
            throw new \InvalidArgumentException('Initial state must belong to the declared state enum.');
        }
        $this->initial = $initial;
        $edges = $outgoing = $groups = [];
        foreach ($transitions as $edge) {
            if (!$edge instanceof Transition) {
                throw new \InvalidArgumentException('Every edge must be a Transition.');
            }
            // Transition already guarantees both ends belong to the same enum.
            $this->assertState($edge->from);
            /** @var Transition<TState, TTrigger> $edge */
            $source = $edge->from->name;
            $trigger = self::triggerKey($edge->trigger);
            $target = $edge->to->name;
            if (isset($groups[$source][$trigger])) {
                if (isset($groups[$source][$trigger][$target])) {
                    throw new \InvalidArgumentException('Duplicate transition edge.');
                }
                $first = $groups[$source][$trigger][array_key_first($groups[$source][$trigger])];
                if ($first->guard === null || $edge->guard === null) {
                    throw new \InvalidArgumentException('An unconditional edge cannot have alternatives.');
                }
            }
            $edges[] = $edge;
            $outgoing[$source][] = $edge;
            // Names are unique within the validated state enum. Use the existing
            // group as the duplicate index instead of scanning previous edges.
            $groups[$source][$trigger][$target] = $edge;
        }
        $compiled = [];
        foreach ($groups as $source => $byTrigger) {
            foreach ($byTrigger as $trigger => $byTarget) {
                $compiled[$source][$trigger] = array_values($byTarget);
            }
        }
        $this->edges = $edges;
        $this->outgoing = $outgoing;
        $this->groups = $compiled;
    }

    /** @return list<TState> */
    public function states(): array
    {
        return $this->initial::cases();
    }

    /** @return list<Transition<TState, TTrigger>> */
    public function transitions(): array
    {
        return $this->edges;
    }

    /**
     * @param TState $state
     * @return list<Transition<TState, TTrigger>>
     */
    public function transitionsFrom(UnitEnum $state): array
    {
        $this->assertState($state);
        return $this->outgoing[$state->name] ?? [];
    }

    /**
     * @param TState $state
     * @return list<TTrigger>
     */
    public function triggersFrom(UnitEnum $state): array
    {
        $this->assertState($state);
        $triggers = [];
        foreach ($this->groups[$state->name] ?? [] as $group) {
            $triggers[] = $group[0]->trigger;
        }
        return $triggers;
    }

    /**
     * Narrow the configured trigger type when the requested type is a subtype.
     * @template TRequested of string|UnitEnum
     * @param TState $state
     * @param TRequested $trigger
     * @return (TRequested is TTrigger ? list<Transition<TState, TRequested>> : list<Transition<TState, TTrigger>>)
     */
    public function candidates(UnitEnum $state, string|UnitEnum $trigger): array
    {
        $this->assertState($state);
        // Every returned edge belongs to the graph and matches the requested trigger.
        /** @var (TRequested is TTrigger ? list<Transition<TState, TRequested>> : list<Transition<TState, TTrigger>>) $candidates */
        $candidates = $this->groups[$state->name][self::triggerKey($trigger)] ?? [];
        return $candidates;
    }

    private function assertState(UnitEnum $state): void
    {
        if ($state::class !== $this->initial::class) {
            throw new \InvalidArgumentException('State belongs to a different enum.');
        }
    }

    private static function triggerKey(string|UnitEnum $trigger): string
    {
        if ($trigger === '') {
            throw new \InvalidArgumentException('Trigger must not be empty.');
        }
        return is_string($trigger) ? 's:' . $trigger : 'e:' . $trigger::class . ':' . $trigger->name;
    }
}
