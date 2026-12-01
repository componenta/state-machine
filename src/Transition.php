<?php
declare(strict_types=1);

namespace Componenta\StateMachine;

use Componenta\StateMachine\Internal\NonSerializable;
use UnitEnum;

/**
 * One explicit directed edge.
 *
 * @template-covariant TState of UnitEnum
 * @template-covariant TTrigger of string|UnitEnum
 */
final readonly class Transition
{
    use NonSerializable;

    /**
     * @param TState $from
     * @param TTrigger $trigger
     * @param TState $to
     */
    public function __construct(
        public UnitEnum $from,
        public string|UnitEnum $trigger,
        public UnitEnum $to,
        #[\SensitiveParameter] public ?GuardInterface $guard = null,
    ) {
        if ($from::class !== $to::class) {
            throw new \InvalidArgumentException('Source and destination must belong to the same enum.');
        }
        if ($trigger === '') {
            throw new \InvalidArgumentException('Trigger must not be empty.');
        }
    }
}
