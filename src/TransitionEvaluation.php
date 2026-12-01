<?php
declare(strict_types=1);

namespace Componenta\StateMachine;

use Componenta\StateMachine\Internal\NonSerializable;
use UnitEnum;

/**
 * @template-covariant TState of UnitEnum
 * @template-covariant TTrigger of string|UnitEnum
 */
final readonly class TransitionEvaluation
{
    use NonSerializable;

    /** @param Transition<TState, TTrigger> $transition */
    public function __construct(
        #[\SensitiveParameter] public Transition $transition,
        #[\SensitiveParameter] public GuardDecision $verdict,
    ) {
        if ($transition->guard === null && !$verdict->isAllowed()) {
            throw new \InvalidArgumentException('An unconditional transition cannot be denied.');
        }
    }
}
