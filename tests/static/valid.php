<?php
declare(strict_types=1);

namespace Componenta\StateMachine\Tests\StaticAnalysis;

use Componenta\StateMachine\{Decision, Definition, StateMachine, Transition};

enum Status { case Pending; case Paid; case Isolated; }
enum Command { case Pay; case Cancel; }
enum Unconfigured { case Pay; }

/** A consumer can query an arbitrary case, including an isolated state. */
function nextStatus(Status $state, Command $command): Status
{
    $machine = new StateMachine(new Definition(Status::class, Status::Pending, [
        new Transition(Status::Pending, Command::Pay, Status::Paid),
    ]));
    $machine->can($state, Unconfigured::Pay);
    return $machine->next($state, $command);
}

/** @return list<Decision<Status, Command>> */
function decisions(Status $state): array
{
    $machine = new StateMachine(new Definition(Status::class, Status::Pending, [
        new Transition(Status::Pending, Command::Pay, Status::Paid),
    ]));
    return $machine->decisionsFrom($state);
}

/** @return list<Transition<Status, string|Command>> */
function mixedTriggers(Status $state): array
{
    $definition = new Definition(Status::class, Status::Pending, [
        new Transition(Status::Pending, Command::Pay, Status::Paid),
        new Transition(Status::Pending, 'cancel', Status::Isolated),
    ]);
    return $definition->transitionsFrom($state);
}

/** An empty graph still knows the complete state enum. */
function emptyGraph(Status $state): Status
{
    $machine = new StateMachine(new Definition(Status::class, Status::Pending, []));
    $machine->can($state, 'unconfigured');
    return $machine->next($state, Command::Cancel);
}

/** @param Definition<Status, Command> $definition */
function readCommandGraph(Definition $definition): void
{
    $definition->candidates(Status::Pending, Command::Cancel);
}

/** @param StateMachine<Status, Command> $machine */
function readCommandMachine(StateMachine $machine): void
{
    $machine->can(Status::Pending, Command::Cancel);
}

function narrowTriggerGraphIsReusable(): void
{
    $definition = new Definition(Status::class, Status::Pending, [
        new Transition(Status::Pending, Command::Pay, Status::Paid),
    ]);
    readCommandGraph($definition);
    readCommandMachine(new StateMachine($definition));
}

/**
 * @param iterable<Transition<\UnitEnum, Command>> $edges
 * @return Definition<Status, Command>
 */
function buildFromGeneralConfiguration(\UnitEnum $initial, iterable $edges): Definition
{
    // The constructor validates the configuration against Status::class.
    return new Definition(Status::class, $initial, $edges);
}

/** @return Decision<Status, Command::Pay> */
function exactRequestedEnumDecision(): Decision
{
    $machine = new StateMachine(new Definition(Status::class, Status::Pending, [
        new Transition(Status::Pending, Command::Pay, Status::Paid),
        new Transition(Status::Pending, Command::Cancel, Status::Isolated),
    ]));
    return $machine->decide(Status::Pending, Command::Pay);
}

/** @return Decision<Status, string> */
function exactUnavailableStringDecision(): Decision
{
    $machine = new StateMachine(new Definition(Status::class, Status::Pending, [
        new Transition(Status::Pending, Command::Pay, Status::Paid),
    ]));
    return $machine->decide(Status::Pending, 'missing');
}

/** @return list<Transition<Status, Command::Pay>> */
function exactEnumCandidates(): array
{
    $definition = new Definition(Status::class, Status::Pending, [
        new Transition(Status::Pending, Command::Pay, Status::Paid),
        new Transition(Status::Pending, Command::Cancel, Status::Isolated),
    ]);
    return $definition->candidates(Status::Pending, Command::Pay);
}

/** @return list<Transition<Status, string>> */
function exactStringCandidates(string $trigger): array
{
    $definition = new Definition(Status::class, Status::Pending, [
        new Transition(Status::Pending, Command::Pay, Status::Paid),
        new Transition(Status::Pending, 'cancel', Status::Isolated),
    ]);
    return $definition->candidates(Status::Pending, $trigger);
}

/** @return list<Transition<Status, Command>> */
function configuredCandidatesRemainTyped(string|\UnitEnum $trigger): array
{
    $definition = new Definition(Status::class, Status::Pending, [
        new Transition(Status::Pending, Command::Pay, Status::Paid),
        new Transition(Status::Pending, Command::Cancel, Status::Isolated),
    ]);
    return $definition->candidates(Status::Pending, $trigger);
}
