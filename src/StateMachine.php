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
        $evaluations = [];
        foreach ($this->definition->candidates($state, $trigger) as $edge) {
            // Every candidate has exactly the requested trigger identity.
            /** @var Transition<TState, TRequested> $edge */
            $verdict = $edge->guard === null ? GuardDecision::allow() : $edge->guard->evaluate($context);
            $evaluations[] = new TransitionEvaluation($edge, $verdict);
        }
        return new Decision($state, $trigger, $evaluations);
    }

    /**
     * @param TState $state
     */
    public function can(UnitEnum $state, string|UnitEnum $trigger, #[\SensitiveParameter] mixed $context = null): bool
    {
        return $this->decide($state, $trigger, $context)->status === DecisionStatus::Allowed;
    }

    /**
     * @param TState $state
     * @return TState
     * @throws TransitionRejectedException When no unique transition is enabled.
     */
    public function next(UnitEnum $state, string|UnitEnum $trigger, #[\SensitiveParameter] mixed $context = null): UnitEnum
    {
        $decision = $this->decide($state, $trigger, $context);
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
}
