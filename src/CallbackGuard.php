<?php
declare(strict_types=1);

namespace Componenta\StateMachine;

use Closure;
use Componenta\StateMachine\Internal\NonSerializable;

final readonly class CallbackGuard implements GuardInterface
{
    use NonSerializable;

    /** @var Closure(mixed): GuardDecision */
    private Closure $callback;

    /** @param callable(mixed): GuardDecision $callback */
    public function __construct(#[\SensitiveParameter] callable $callback)
    {
        $this->callback = Closure::fromCallable($callback);
    }

    #[\Override]
    public function evaluate(#[\SensitiveParameter] mixed $context): GuardDecision
    {
        return ($this->callback)($context);
    }
}
