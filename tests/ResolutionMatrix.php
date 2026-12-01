<?php
declare(strict_types=1);

namespace Componenta\StateMachine\Tests;

use Componenta\StateMachine\{CallbackGuard, Decision, DecisionStatus, Definition, GuardDecision, StateMachine, Transition, TransitionRejectedException};
use RuntimeException;
use UnitEnum;

enum MatrixState { case A; case B; case C; case D; case E; case F; case G; case H; }
enum MatrixTrigger { case Go; }

final class CallableFixture
{
    public function __invoke(mixed $context): GuardDecision
    {
        return self::check($context);
    }

    public function method(mixed $context): GuardDecision
    {
        return self::check($context);
    }

    public static function check(mixed $context): GuardDecision
    {
        return $context === 42 ? GuardDecision::allow() : GuardDecision::deny('not-int-42');
    }
}

final class ResolutionMatrix
{
    public static function truthTable(): void
    {
        // Non-enum order and binary/enum triggers ensure identity, not ordering
        // of enum declarations, controls the result.
        foreach (["go\0", MatrixTrigger::Go] as $trigger) {
            $calls = [];
            $edges = [];
            foreach ([MatrixState::H, MatrixState::C, MatrixState::F, MatrixState::A, MatrixState::B, MatrixState::G, MatrixState::D, MatrixState::E] as $i => $target) {
                $edges[] = new Transition(MatrixState::A, $trigger, $target, new CallbackGuard(
                    static function (mixed $context) use ($i, &$calls): GuardDecision {
                        $calls[] = $i;
                        return is_int($context) && ($context & (1 << $i)) !== 0
                            ? GuardDecision::allow() : GuardDecision::deny('denied-' . $i);
                    },
                ));
            }
            $machine = new StateMachine(new Definition(MatrixState::class, MatrixState::A, $edges));
            for ($mask = 0; $mask < 256; ++$mask) {
                $enabled = [];
                $reasons = [];
                foreach ($edges as $i => $edge) {
                    if (($mask & (1 << $i)) !== 0) {
                        $enabled[] = $edge;
                        $reasons[] = null;
                    } else {
                        $reasons[] = 'denied-' . $i;
                    }
                }
                $status = match (count($enabled)) {
                    0 => DecisionStatus::Blocked,
                    1 => DecisionStatus::Allowed,
                    default => DecisionStatus::Ambiguous,
                };
                $selected = count($enabled) === 1 ? $enabled[0] : null;
                $calls = [];
                self::verify($machine->decide(MatrixState::A, $trigger, $mask), $trigger, $status, $selected, $edges, $reasons);
                ContractSuite::same(range(0, 7), $calls);
                $calls = [];
                ContractSuite::same($selected !== null, $machine->can(MatrixState::A, $trigger, $mask));
                ContractSuite::same(range(0, 7), $calls);
                $calls = [];
                if ($selected !== null) {
                    ContractSuite::same($selected->to, $machine->next(MatrixState::A, $trigger, $mask));
                } else {
                    $failure = ContractSuite::throws(TransitionRejectedException::class, fn () => $machine->next(MatrixState::A, $trigger, $mask));
                    if (!$failure instanceof TransitionRejectedException) {
                        throw $failure;
                    }
                    self::verify($failure->decision, $trigger, $status, null, $edges, $reasons);
                }
                ContractSuite::same(range(0, 7), $calls);
                $calls = [];
                $batch = $machine->decisionsFrom(MatrixState::A, $mask);
                ContractSuite::same(1, count($batch));
                self::verify($batch[0], $trigger, $status, $selected, $edges, $reasons);
                ContractSuite::same(range(0, 7), $calls);
            }
        }
    }

    public static function failurePositions(): void
    {
        $calls = [];
        $cause = new RuntimeException('original guard failure');
        $edges = [];
        foreach (MatrixState::cases() as $i => $target) {
            $edges[] = new Transition(MatrixState::A, MatrixTrigger::Go, $target, new CallbackGuard(
                static function (mixed $context) use ($i, &$calls, $cause): GuardDecision {
                    $calls[] = $i;
                    if ($context === $i) {
                        throw $cause;
                    }
                    return GuardDecision::allow();
                },
            ));
        }
        $machine = new StateMachine(new Definition(MatrixState::class, MatrixState::A, $edges));
        for ($position = 0; $position < 8; ++$position) {
            $operations = [
                fn () => $machine->decide(MatrixState::A, MatrixTrigger::Go, $position),
                fn () => $machine->can(MatrixState::A, MatrixTrigger::Go, $position),
                fn () => $machine->next(MatrixState::A, MatrixTrigger::Go, $position),
                fn () => $machine->decisionsFrom(MatrixState::A, $position),
            ];
            foreach ($operations as $operation) {
                $calls = [];
                ContractSuite::same($cause, ContractSuite::throws(RuntimeException::class, $operation));
                ContractSuite::same(range(0, $position), $calls);
            }
        }
        $calls = [];
        ContractSuite::same(DecisionStatus::Ambiguous, $machine->decide(MatrixState::A, MatrixTrigger::Go)->status);
        ContractSuite::same(range(0, 7), $calls);
    }

    public static function callableForms(): void
    {
        $fixture = new CallableFixture();
        $forms = [
            $fixture,
            [$fixture, 'method'],
            [CallableFixture::class, 'check'],
            CallableFixture::class . '::check',
            CallableFixture::check(...),
        ];
        foreach ($forms as $form) {
            $guard = new CallbackGuard($form);
            ContractSuite::same(true, $guard->evaluate(42)->isAllowed());
            ContractSuite::same('not-int-42', $guard->evaluate('42')->reason);
            ContractSuite::same('not-int-42', $guard->evaluate(null)->reason);
        }
    }

    /**
     * @param Decision<UnitEnum, string|UnitEnum> $decision
     * @param Transition<MatrixState, string|UnitEnum>|null $selected
     * @param list<Transition<MatrixState, string|UnitEnum>> $edges
     * @param list<string|null> $reasons
     */
    private static function verify(Decision $decision, string|UnitEnum $trigger, DecisionStatus $status, ?Transition $selected, array $edges, array $reasons): void
    {
        ContractSuite::same(MatrixState::A, $decision->from);
        ContractSuite::same($trigger, $decision->trigger);
        ContractSuite::same($status, $decision->status);
        ContractSuite::same($selected, $decision->transition);
        ContractSuite::same($edges, array_map(static fn ($evaluation) => $evaluation->transition, $decision->evaluations));
        ContractSuite::same($reasons, array_map(static fn ($evaluation) => $evaluation->verdict->reason, $decision->evaluations));
    }
}
