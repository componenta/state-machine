<?php
declare(strict_types=1);

require __DIR__ . '/../tests/bootstrap.php';

use Componenta\StateMachine\{CallbackGuard, DecisionStatus, Definition, GuardDecision, StateMachine, Transition};

enum OrderStatus
{
    case Pending;
    case Paid;
    case Cancelled;
}

enum PaymentOutcome
{
    case Confirmed;
    case Rejected;
}

$machine = new StateMachine(new Definition(OrderStatus::class, OrderStatus::Pending, [
    new Transition(OrderStatus::Pending, 'settle', OrderStatus::Paid, new CallbackGuard(
        static fn (mixed $context): GuardDecision => $context === PaymentOutcome::Confirmed
            ? GuardDecision::allow() : GuardDecision::deny('payment-not-confirmed'),
    )),
    new Transition(OrderStatus::Pending, 'settle', OrderStatus::Cancelled, new CallbackGuard(
        static fn (mixed $context): GuardDecision => $context === PaymentOutcome::Rejected
            ? GuardDecision::allow() : GuardDecision::deny('payment-not-rejected'),
    )),
]));

$state = OrderStatus::Pending;
$decision = $machine->decide($state, 'settle', PaymentOutcome::Confirmed);
if ($decision->status !== DecisionStatus::Allowed || $decision->transition?->to !== OrderStatus::Paid || $state !== OrderStatus::Pending) {
    throw new RuntimeException('Unexpected decision.');
}
// Application performs authorization and a conditional update in its own transaction.
// This demonstration merely assigns the computed result to a local variable.
$state = $machine->next($state, 'settle', PaymentOutcome::Confirmed);
echo $state->name, PHP_EOL;
