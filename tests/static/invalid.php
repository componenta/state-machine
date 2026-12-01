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
    $machine->next(ForeignState::Pending, ExpectedTrigger::Pay); // expect-argument-type
    // A foreign trigger is a valid unconfigured trigger at runtime.
    $machine->next(ExpectedState::Pending, ForeignTrigger::Pay);
}

function invalidInferredArgument(): void
{
    $machine = new StateMachine(new Definition(ExpectedState::class, ExpectedState::Pending, [
        new Transition(ExpectedState::Pending, ExpectedTrigger::Pay, ExpectedState::Paid),
    ]));
    $machine->next(ForeignState::Pending, ExpectedTrigger::Pay); // expect-argument-type
}

/** @param Definition<ExpectedState|ForeignState, ExpectedTrigger> $definition */
function widerStateDefinition(Definition $definition): void
{
    $definition->candidates(ForeignState::Pending, ExpectedTrigger::Pay);
}

/** @param StateMachine<ExpectedState|ForeignState, ExpectedTrigger> $machine */
function widerStateMachine(StateMachine $machine): void
{
    $machine->can(ForeignState::Pending, ExpectedTrigger::Pay);
}

function cannotWidenStateDomain(): void
{
    $definition = new Definition(ExpectedState::class, ExpectedState::Pending, [
        new Transition(ExpectedState::Pending, ExpectedTrigger::Pay, ExpectedState::Paid),
    ]);
    widerStateDefinition($definition); // expect-argument-type
    widerStateMachine(new StateMachine($definition)); // expect-argument-type
}

function malformedGraphConstruction(): void
{
    // Both calls must be rejected at runtime. Observe what PHPStan infers.
    new Definition(ExpectedState::class, ForeignState::Pending, []); // expect-argument-type
    new Definition(ExpectedState::class, ExpectedState::Pending, [
        new Transition(ForeignState::Pending, ExpectedTrigger::Pay, ForeignState::Pending),
    ]); // expect-argument-type
    new Transition(ExpectedState::Pending, ExpectedTrigger::Pay, ForeignState::Pending); // expect-argument-type
}
