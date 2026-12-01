<?php
declare(strict_types=1);

namespace Componenta\StateMachine;

use Componenta\StateMachine\Internal\NonSerializable;
use UnitEnum;

/**
 * An evaluation snapshot, not an authorization or persistence capability.
 *
 * @template-covariant TState of UnitEnum
 * @template-covariant TTrigger of string|UnitEnum
 */
final readonly class Decision
{
    use NonSerializable;

    public DecisionStatus $status;
    /** @var Transition<TState, TTrigger>|null */
    public ?Transition $transition;
    /** @var list<TransitionEvaluation<TState, TTrigger>> */
    public array $evaluations;

    /**
     * @internal Constructed by StateMachine.
     * @param TState $from
     * @param TTrigger $trigger
     * @param list<TransitionEvaluation<TState, TTrigger>> $evaluations
     */
    public function __construct(public UnitEnum $from, public string|UnitEnum $trigger, #[\SensitiveParameter] array $evaluations)
    {
        if ($trigger === '') {
            throw new \InvalidArgumentException('Trigger must not be empty.');
        }
        $copy = [];
        $targets = [];
        $enabledCount = 0;
        $selected = null;
        foreach ($evaluations as $evaluation) {
            if (!$evaluation instanceof TransitionEvaluation) {
                throw new \InvalidArgumentException('Every evaluation must be a TransitionEvaluation.');
            }
            $edge = $evaluation->transition;
            if ($edge->from !== $from || $edge->trigger !== $trigger) {
                throw new \InvalidArgumentException('Evaluation does not match the decision state and trigger.');
            }
            if (isset($targets[$edge->to->name])) {
                throw new \InvalidArgumentException('Duplicate evaluated transition target.');
            }
            if ($edge->guard === null && count($evaluations) !== 1) {
                throw new \InvalidArgumentException('An unconditional evaluation cannot have alternatives.');
            }
            $targets[$edge->to->name] = true;
            $copy[] = $evaluation;
            if ($evaluation->verdict->isAllowed()) {
                ++$enabledCount;
                $selected = $edge;
            }
        }
        $this->evaluations = $copy;
        $this->status = match ($enabledCount) {
            0 => $copy === [] ? DecisionStatus::Unavailable : DecisionStatus::Blocked,
            1 => DecisionStatus::Allowed,
            default => DecisionStatus::Ambiguous,
        };
        $this->transition = $this->status === DecisionStatus::Allowed ? $selected : null;
    }
}
