<?php
declare(strict_types=1);

namespace Componenta\StateMachine\Tests\StaticAnalysis;

use Componenta\StateMachine\StateMachine;

enum ExpectedState { case Pending; case Paid; }
enum ForeignState { case Pending; }
enum ExpectedTrigger { case Pay; }
enum ForeignTrigger { case Pay; }

/** @param StateMachine<ExpectedState, ExpectedTrigger> $machine */
function invalidArguments(StateMachine $machine): void
{
    $machine->next(ForeignState::Pending, ExpectedTrigger::Pay);
    // A foreign trigger is a valid unconfigured trigger at runtime.
    $machine->next(ExpectedState::Pending, ForeignTrigger::Pay);
}
