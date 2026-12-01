<?php
declare(strict_types=1);

namespace Componenta\StateMachine;

/** A side-effect-free, context-dependent condition for an edge. */
interface GuardInterface
{
    public function evaluate(#[\SensitiveParameter] mixed $context): GuardDecision;
}
