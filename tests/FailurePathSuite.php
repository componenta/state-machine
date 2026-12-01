<?php
declare(strict_types=1);

namespace Componenta\StateMachine\Tests;

use Componenta\StateMachine\{CallbackGuard, DecisionStatus, Definition, GuardDecision, StateMachine, Transition};
use Error;
use Fiber;
use RuntimeException;
use SensitiveParameterValue;
use TypeError;
use WeakReference;

enum FailureState { case A; case B; case C; }

final class FailurePathSuite
{
    public static function guardErrorsAndTraces(): void
    {
        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        try {
            $secret = (object) ['private' => 'guard context'];
            foreach ([false, true] as $alternatives) {
                foreach (['can', 'next', 'decide', 'decisionsFrom'] as $method) {
                    $calls = [];
                    $cause = new Error('original guard error');
                    $mode = 'error';
                    $guard = new CallbackGuard(static function (mixed $context) use (&$calls, &$mode, $cause, $secret) {
                        $calls[] = 'first';
                        ContractSuite::same($secret, $context);
                        return match ($mode) {
                            'error' => throw $cause,
                            'type' => true, // Intentionally violates the callback return contract.
                            'trace' => throw new RuntimeException('guard failure'),
                            default => GuardDecision::allow(),
                        };
                    });
                    $edges = [new Transition(FailureState::A, 'go', FailureState::B, $guard)];
                    if ($alternatives) {
                        $edges[] = new Transition(FailureState::A, 'go', FailureState::C, new CallbackGuard(static function () use (&$calls): GuardDecision {
                            $calls[] = 'second';
                            return GuardDecision::deny('other');
                        }));
                    }
                    $machine = new StateMachine(new Definition(FailureState::class, FailureState::A, $edges));
                    $operation = static fn () => $method === 'decisionsFrom'
                        ? $machine->decisionsFrom(FailureState::A, $secret)
                        : $machine->$method(FailureState::A, 'go', $secret);
                    ContractSuite::same($cause, ContractSuite::throws(Error::class, $operation));
                    ContractSuite::same(['first'], $calls);
                    $calls = [];
                    $mode = 'type';
                    ContractSuite::throws(TypeError::class, $operation);
                    ContractSuite::same(['first'], $calls);
                    $calls = [];
                    $mode = 'trace';
                    $error = ContractSuite::throws(RuntimeException::class, $operation);
                    ContractSuite::same('guard failure', $error->getMessage());
                    ContractSuite::same(['first'], $calls);
                    $seen = [];
                    foreach ($error->getTrace() as $frame) {
                        $class = $frame['class'] ?? null;
                        if ($class !== StateMachine::class && $class !== CallbackGuard::class) {
                            continue;
                        }
                        $function = $frame['function'];
                        $index = $class === CallbackGuard::class ? 0 : ($function === 'decisionsFrom' ? 1 : ($function === 'evaluateCandidates' ? 3 : 2));
                        $argument = $frame['args'][$index] ?? null;
                        ContractSuite::same(SensitiveParameterValue::class, get_debug_type($argument));
                        ContractSuite::same($secret, $argument->getValue());
                        if ($function === 'evaluateCandidates') {
                            ContractSuite::same(SensitiveParameterValue::class, get_debug_type($frame['args'][2] ?? null));
                        }
                        $seen[] = $class . '::' . $function;
                    }
                    ContractSuite::same(true, in_array(StateMachine::class . '::' . $method, $seen, true));
                    ContractSuite::same(true, in_array(CallbackGuard::class . '::evaluate', $seen, true));
                    $calls = [];
                    $mode = 'allow';
                    ContractSuite::same(FailureState::B, $machine->next(FailureState::A, 'go', $secret));
                    ContractSuite::same($alternatives ? ['first', 'second'] : ['first'], $calls);
                }
            }
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
    }

    public static function cancelledFibers(): void
    {
        foreach (['can', 'next', 'decide', 'decisionsFrom'] as $method) {
            $first = new CallbackGuard(static function (mixed $context): GuardDecision {
                if ($context->suspend) {
                    Fiber::suspend('first');
                }
                return $context->target === FailureState::B ? GuardDecision::allow() : GuardDecision::deny('first');
            });
            $second = new CallbackGuard(static function (mixed $context): GuardDecision {
                if ($context->suspend) {
                    Fiber::suspend('second');
                }
                return $context->target === FailureState::C ? GuardDecision::allow() : GuardDecision::deny('second');
            });
            $machine = new StateMachine(new Definition(FailureState::class, FailureState::A, [
                new Transition(FailureState::A, 'go', FailureState::B, $first),
                new Transition(FailureState::A, 'go', FailureState::C, $second),
            ]));
            $context = (object) ['suspend' => true, 'target' => FailureState::B];
            $reference = WeakReference::create($context);
            $fiber = new Fiber(static fn () => $method === 'decisionsFrom'
                ? $machine->decisionsFrom(FailureState::A, $context)
                : $machine->$method(FailureState::A, 'go', $context));
            unset($context);
            ContractSuite::same('first', $fiber->start());
            ContractSuite::same('second', $fiber->resume());
            $cancel = new RuntimeException('cancelled evaluation');
            ContractSuite::same($cancel, ContractSuite::throws(RuntimeException::class, static fn () => $fiber->throw($cancel)));
            ContractSuite::same(true, $fiber->isTerminated());
            unset($fiber, $cancel);
            gc_collect_cycles();
            ContractSuite::same(null, $reference->get());
            $fresh = (object) ['suspend' => false, 'target' => FailureState::C];
            $decision = $machine->decide(FailureState::A, 'go', $fresh);
            ContractSuite::same(DecisionStatus::Allowed, $decision->status);
            ContractSuite::same(FailureState::C, $decision->transition?->to);
            ContractSuite::same(true, $machine->can(FailureState::A, 'go', $fresh));
            ContractSuite::same(FailureState::C, $machine->next(FailureState::A, 'go', $fresh));
        }
    }
}
