<?php
declare(strict_types=1);

namespace Componenta\StateMachine;

use Componenta\StateMachine\Internal\NonSerializable;
use UnitEnum;

/**
 * Reusable, stateless resolver. The application owns the current state.
 *
 * @template TState of UnitEnum
 * @template-covariant TTrigger of string|UnitEnum
 */
final readonly class StateMachine
{
    use NonSerializable;

    /** @param Definition<TState, TTrigger> $definition */
    public function __construct(#[\SensitiveParameter] public Definition $definition) {}

    /**
     * @template TRequested of string|UnitEnum
     * @param TState $state
     * @param TRequested $trigger
     * @return Decision<TState, TRequested>
     */
    public function decide(UnitEnum $state, string|UnitEnum $trigger, #[\SensitiveParameter] mixed $context = null): Decision
    {
        return $this->evaluateCandidates($state, $trigger, $this->definition->candidates($state, $trigger), $context);
    }

    /**
     * @param TState $state
     */
    public function can(UnitEnum $state, string|UnitEnum $trigger, #[\SensitiveParameter] mixed $context = null): bool
    {
        $enabledCount = 0;
        foreach ($this->definition->candidates($state, $trigger) as $edge) {
            if ($edge->guard === null || $edge->guard->evaluate($context)->isAllowed()) {
                ++$enabledCount;
            }
        }
        return $enabledCount === 1;
    }

    /**
     * @param TState $state
     * @return TState
     * @throws TransitionRejectedException When no unique transition is enabled.
     */
    public function next(UnitEnum $state, string|UnitEnum $trigger, #[\SensitiveParameter] mixed $context = null): UnitEnum
    {
        $candidates = $this->definition->candidates($state, $trigger);
        if (count($candidates) === 1) {
            $edge = $candidates[0];
            if ($edge->guard === null) {
                return $edge->to;
            }
            $verdict = $edge->guard->evaluate($context);
            if ($verdict->isAllowed()) {
                return $edge->to;
            }
            throw new TransitionRejectedException(new Decision($state, $trigger, [new TransitionEvaluation($edge, $verdict)]));
        }
        $decision = $this->evaluateCandidates($state, $trigger, $candidates, $context);
        if ($decision->transition === null) {
            throw new TransitionRejectedException($decision);
        }
        return $decision->transition->to;
    }

    /**
     * @param TState $state
     * @return list<Decision<TState, TTrigger>>
     */
    public function decisionsFrom(UnitEnum $state, #[\SensitiveParameter] mixed $context = null): array
    {
        $decisions = [];
        foreach ($this->definition->triggersFrom($state) as $trigger) {
            $decisions[] = $this->decide($state, $trigger, $context);
        }
        return $decisions;
    }

    /**
     * @template TRequested of string|UnitEnum
     * @param TState $state
     * @param TRequested $trigger
     * @param list<Transition<TState, string|UnitEnum>> $candidates
     * @return Decision<TState, TRequested>
     */
    private function evaluateCandidates(UnitEnum $state, string|UnitEnum $trigger, #[\SensitiveParameter] array $candidates, #[\SensitiveParameter] mixed $context): Decision
    {
        $evaluations = [];
        foreach ($candidates as $edge) {
            // Every candidate has exactly the requested trigger identity.
            /** @var Transition<TState, TRequested> $edge */
            $verdict = $edge->guard === null ? GuardDecision::allow() : $edge->guard->evaluate($context);
            $evaluations[] = new TransitionEvaluation($edge, $verdict);
        }
        return new Decision($state, $trigger, $evaluations);
    }
}
