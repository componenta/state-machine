<?php
declare(strict_types=1);

namespace Componenta\StateMachine\Tests\StaticAnalysis;

use Componenta\StateMachine\{Decision, Definition, StateMachine, Transition};

enum ExpectedState { case Pending; case Paid; }
enum ForeignState { case Pending; }
enum ExpectedTrigger { case Pay; case Cancel; }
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

function runtimeValidatedConfigurationDoesNotWidenStateDomain(): void
{
    // PHPStan checks the resulting domain, not the validity of runtime configuration.
    $machine = new StateMachine(new Definition(ExpectedState::class, ForeignState::Pending, [
        new Transition(ForeignState::Pending, ExpectedTrigger::Pay, ForeignState::Pending),
    ]));
    $machine->next(ForeignState::Pending, ExpectedTrigger::Pay); // expect-argument-type
}

/** @param list<Transition<ExpectedState, ExpectedTrigger::Cancel>> $candidates */
function requiresCancelCandidates(array $candidates): void {}

/** @param Decision<ExpectedState, ExpectedTrigger> $decision */
function requiresConfiguredDecision(Decision $decision): void {}

/** @param Decision<ExpectedState, ExpectedTrigger::Cancel> $decision */
function requiresCancelDecision(Decision $decision): void {}

/** @param list<Decision<ExpectedState, ExpectedTrigger::Cancel>> $decisions */
function requiresCancelDecisions(array $decisions): void {}

function requiresForeignState(ForeignState $state): void {}

/**
 * @param Definition<ExpectedState, ExpectedTrigger> $definition
 * @param StateMachine<ExpectedState, ExpectedTrigger> $machine
 */
function invalidResultConsumers(Definition $definition, StateMachine $machine): void
{
    requiresCancelCandidates($definition->candidates(ExpectedState::Pending, ExpectedTrigger::Pay)); // expect-argument-type
    requiresCancelDecision($machine->decide(ExpectedState::Pending, ExpectedTrigger::Pay)); // expect-argument-type
    requiresConfiguredDecision($machine->decide(ExpectedState::Pending, ForeignTrigger::Pay)); // expect-argument-type
    requiresConfiguredDecision($machine->decide(ExpectedState::Pending, 'unconfigured')); // expect-argument-type
    requiresCancelDecisions($machine->decisionsFrom(ExpectedState::Pending)); // expect-argument-type
    requiresForeignState($machine->next(ExpectedState::Pending, ExpectedTrigger::Pay)); // expect-argument-type
}

/**
 * @param Definition<ExpectedState, ExpectedTrigger> $definition
 * @param StateMachine<ExpectedState, ExpectedTrigger> $machine
 */
function everyStateQueryRetainsItsDomain(Definition $definition, StateMachine $machine): void
{
    $definition->transitionsFrom(ForeignState::Pending); // expect-argument-type
    $definition->triggersFrom(ForeignState::Pending); // expect-argument-type
    $definition->candidates(ForeignState::Pending, ExpectedTrigger::Pay); // expect-argument-type
    $machine->decide(ForeignState::Pending, ExpectedTrigger::Pay); // expect-argument-type
    $machine->can(ForeignState::Pending, ExpectedTrigger::Pay); // expect-argument-type
    $machine->decisionsFrom(ForeignState::Pending); // expect-argument-type
}
