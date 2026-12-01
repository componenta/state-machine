<?php
declare(strict_types=1);

namespace Componenta\StateMachine\Tests;

use Componenta\StateMachine\{CallbackGuard, Definition, GuardDecision, StateMachine, Transition};
use InvalidArgumentException;
use Stringable;
use TypeError;

enum NativeState { case A; case B; }
enum ForeignNativeState { case A; }
enum NativeTrigger: string { case Pay = '1'; }

/** Invalid native arguments are intentional runtime contract probes. */
final class NativeArgumentsSuite
{
    public static function check(): void
    {
        $calls = 0;
        $guard = new CallbackGuard(static function (mixed $context) use (&$calls): GuardDecision {
            ++$calls;
            return $context === 42 ? GuardDecision::allow() : GuardDecision::deny('wrong-context');
        });
        $string = new Transition(NativeState::A, '1', NativeState::B, $guard);
        $enum = new Transition(NativeState::A, NativeTrigger::Pay, NativeState::A);
        $graph = new Definition(NativeState::class, NativeState::A, [$string, $enum]);
        $machine = new StateMachine($graph);
        $stringable = new class implements Stringable {
            public function __toString(): string
            {
                return '1';
            }
        };

        // This fixture deliberately omits strict_types, so invocation happens
        // in weak mode, rather than via reflection or an internal PHP function.
        $weakCall = require __DIR__ . '/fixtures/weak-call.php';
        foreach (['candidates', 'can', 'next', 'decide'] as $method) {
            $receiver = $method === 'candidates' ? $graph : $machine;
            foreach ([1, 1.0, true, false, null, [], new \stdClass(), $stringable] as $trigger) {
                ContractSuite::throws(TypeError::class, static fn () => $receiver->$method(NativeState::A, $trigger));
            }
            ContractSuite::throws(InvalidArgumentException::class, static fn () => $receiver->$method(NativeState::A, ''));
            ContractSuite::throws(InvalidArgumentException::class, static fn () => $receiver->$method(ForeignNativeState::A, '1'));
            foreach (['A', 1, null, []] as $state) {
                ContractSuite::throws(TypeError::class, static fn () => $receiver->$method($state, '1'));
            }
            ContractSuite::throws(InvalidArgumentException::class, static fn () => $weakCall($receiver, $method, [NativeState::A, false]));
            ContractSuite::throws(TypeError::class, static fn () => $weakCall($receiver, $method, [NativeState::A, null]));
        }
        foreach (['transitionsFrom', 'triggersFrom', 'decisionsFrom'] as $method) {
            $receiver = $method === 'decisionsFrom' ? $machine : $graph;
            ContractSuite::throws(TypeError::class, static fn () => $receiver->$method('A'));
            ContractSuite::throws(InvalidArgumentException::class, static fn () => $receiver->$method(ForeignNativeState::A));
        }
        ContractSuite::same(0, $calls);
        foreach ([1, 1.0, true, $stringable] as $trigger) {
            ContractSuite::same([$string], $weakCall($graph, 'candidates', [NativeState::A, $trigger]));
            ContractSuite::same(true, $weakCall($machine, 'can', [NativeState::A, $trigger, 42]));
            ContractSuite::same(NativeState::B, $weakCall($machine, 'next', [NativeState::A, $trigger, 42]));
            $decision = $weakCall($machine, 'decide', [NativeState::A, $trigger, 42]);
            ContractSuite::same('1', $decision->trigger);
            ContractSuite::same($string, $decision->transition);
        }
        ContractSuite::same(12, $calls);
        ContractSuite::same([$enum], $graph->candidates(NativeState::A, NativeTrigger::Pay));
        ContractSuite::same(NativeState::A, $machine->next(NativeState::A, NativeTrigger::Pay));
        ContractSuite::same(false, $machine->can(NativeState::A, '1', '42'));
        ContractSuite::same(13, $calls);
    }
}
