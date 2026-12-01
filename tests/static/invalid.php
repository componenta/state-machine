<?php
declare(strict_types=1);

namespace Componenta\StateMachine\Tests\StaticAnalysis;

use Componenta\StateMachine\{Definition, StateMachine, Transition};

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

function invalidInferredArgument(): void
{
    $machine = new StateMachine(new Definition(ExpectedState::class, ExpectedState::Pending, [
        new Transition(ExpectedState::Pending, ExpectedTrigger::Pay, ExpectedState::Paid),
    ]));
    $machine->next(ForeignState::Pending, ExpectedTrigger::Pay);
}
