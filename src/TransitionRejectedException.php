<?php
declare(strict_types=1);

namespace Componenta\StateMachine;

use Componenta\StateMachine\Internal\NonSerializable;
use UnitEnum;

final class TransitionRejectedException extends \DomainException
{
    use NonSerializable;

    /** @param Decision<UnitEnum, string|UnitEnum> $decision */
    public function __construct(#[\SensitiveParameter] public readonly Decision $decision)
    {
        parent::__construct(match ($decision->status) {
            DecisionStatus::Unavailable => 'No transition is configured for this state and trigger.',
            DecisionStatus::Blocked => 'Every candidate was denied by its guard.',
            DecisionStatus::Ambiguous => 'Multiple candidate transitions are enabled.',
            DecisionStatus::Allowed => throw new \InvalidArgumentException('An allowed decision cannot be rejected.'),
        });
    }
}
