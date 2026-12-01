<?php
declare(strict_types=1);

namespace Componenta\StateMachine\Tests;

use Componenta\StateMachine\{CallbackGuard, DecisionStatus, Definition, GuardDecision, StateMachine, Transition, TransitionRejectedException};
use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Throwable;

/** Test fixtures deliberately include colliding case names and backed values. */
enum Status { case Pending; case Paid; case Cancelled; case Isolated; }
enum OtherStatus { case Pending; case Paid; }
enum Action: string { case Pay = 'pay'; case Cancel = 'cancel'; }
enum OtherAction: string { case Pay = 'pay'; }
enum IntState: int { case Start = 0; case Finish = 1; }
enum IntAction: int { case Run = 0; }
enum Split { case TailEnd; }
enum SplitTail { case End; }

final class ContractSuite
{
    public static function same(mixed $expected, mixed $actual): void
    {
        if (class_exists(Assert::class)) {
            Assert::assertSame($expected, $actual);
        } elseif ($expected !== $actual) {
            throw new RuntimeException('Unexpected result: ' . var_export($actual, true));
        }
    }

    /** @param class-string<Throwable> $type */
    public static function throws(string $type, callable $call): Throwable
    {
        try {
            $call();
        } catch (Throwable $e) {
            if (class_exists(Assert::class)) {
                Assert::assertInstanceOf($type, $e);
            } elseif (!$e instanceof $type) {
                throw $e;
            }
            return $e;
        }
        throw new RuntimeException('Expected ' . $type);
    }

    /** @return iterable<string, \Closure(): void> */
    public static function cases(): iterable
    {
        yield 'named edge and isolated states are explicit and immutable' => static function (): void {
            $edge = new Transition(Status::Pending, Action::Pay, Status::Paid);
            $graph = new Definition(Status::class, Status::Pending, [$edge]);
            self::same(Status::Pending, $graph->initial);
            self::same([Status::Pending, Status::Paid, Status::Cancelled, Status::Isolated], $graph->states());
            self::same([$edge], $graph->transitions());
            self::same([$edge], $graph->candidates(Status::Pending, Action::Pay));
            self::same([], $graph->transitionsFrom(Status::Isolated));
            self::same([], $graph->triggersFrom(Status::Paid));
        };
        yield 'named transition returns the next state without modifying a subject' => static function (): void {
            $edge = new Transition(Status::Pending, Action::Pay, Status::Paid);
            $machine = new StateMachine(new Definition(Status::class, Status::Pending, [$edge]));
            $state = Status::Pending;
            $decision = $machine->decide($state, Action::Pay);
            self::same(DecisionStatus::Allowed, $decision->status);
            self::same($edge, $decision->transition);
            self::same(Status::Paid, $machine->next($state, Action::Pay));
            self::same(Status::Pending, $state);
            self::same(true, $machine->can($state, Action::Pay));
            self::same(DecisionStatus::Unavailable, $machine->decide(Status::Paid, Action::Pay)->status);
            self::same(false, $machine->can(Status::Paid, Action::Pay));
            $error = self::throws(TransitionRejectedException::class, fn () => $machine->next(Status::Paid, Action::Pay));
            self::same(DecisionStatus::Unavailable, $error->decision->status);
            self::same(null, $error->decision->transition);
        };
        yield 'guarded alternatives resolve uniquely and report every candidate' => static function (): void {
            $calls = [];
            $pay = new Transition(Status::Pending, Action::Pay, Status::Paid, new CallbackGuard(
                static function (mixed $context) use (&$calls): GuardDecision {
                    $calls[] = 'pay';
                    return $context === 'approved' ? GuardDecision::allow() : GuardDecision::deny('not-approved');
                },
            ));
            $cancel = new Transition(Status::Pending, Action::Pay, Status::Cancelled, new CallbackGuard(
                static function (mixed $context) use (&$calls): GuardDecision {
                    $calls[] = 'cancel';
                    return $context === 'declined' ? GuardDecision::allow() : GuardDecision::deny('not-declined');
                },
            ));
            $graph = new Definition(Status::class, Status::Pending, [$pay, $cancel]);
            $machine = new StateMachine($graph);
            self::same([$pay, $cancel], $graph->candidates(Status::Pending, Action::Pay));
            self::same([], $calls);
            $decision = $machine->decide(Status::Pending, Action::Pay, 'approved');
            self::same(DecisionStatus::Allowed, $decision->status);
            self::same($pay, $decision->transition);
            self::same(['pay', 'cancel'], $calls);
            self::same('not-declined', $decision->evaluations[1]->verdict->reason);
            self::same(Status::Cancelled, $machine->next(Status::Pending, Action::Pay, 'declined'));
            self::same(['pay', 'cancel', 'pay', 'cancel'], $calls);
            $decision = $machine->decide(Status::Pending, Action::Pay);
            self::same(DecisionStatus::Blocked, $decision->status);
            self::same(null, $decision->transition);
            self::same(['not-approved', 'not-declined'], array_map(static fn ($e) => $e->verdict->reason, $decision->evaluations));
            self::same(false, $machine->can(Status::Pending, Action::Pay));
            $e = self::throws(TransitionRejectedException::class, fn () => $machine->next(Status::Pending, Action::Pay));
            self::same(DecisionStatus::Blocked, $e->decision->status);
        };
        yield 'overlapping guards reject the trigger instead of choosing the first edge' => static function (): void {
            $guard = new CallbackGuard(static fn (): GuardDecision => GuardDecision::allow());
            $a = new Transition(Status::Pending, 'resolve', Status::Paid, $guard);
            $b = new Transition(Status::Pending, 'resolve', Status::Cancelled, $guard);
            $machine = new StateMachine(new Definition(Status::class, Status::Pending, [$a, $b]));
            $decision = $machine->decide(Status::Pending, 'resolve');
            self::same(DecisionStatus::Ambiguous, $decision->status);
            self::same(null, $decision->transition);
            self::same([$a, $b], array_map(static fn ($e) => $e->transition, $decision->evaluations));
            self::same([true, true], array_map(static fn ($e) => $e->verdict->isAllowed(), $decision->evaluations));
            self::same(false, $machine->can(Status::Pending, 'resolve'));
            $error = self::throws(TransitionRejectedException::class, fn () => $machine->next(Status::Pending, 'resolve'));
            self::same(DecisionStatus::Ambiguous, $error->decision->status);
            self::same('Multiple candidate transitions are enabled.', $error->getMessage());
        };
        yield 'edge and graph validation reject mixed state enum classes and malformed triggers' => static function (): void {
            self::throws(InvalidArgumentException::class, fn () => new Transition(Status::Pending, 'pay', OtherStatus::Paid));
            self::throws(InvalidArgumentException::class, fn () => new Transition(Status::Pending, '', Status::Paid));
            $edge = new Transition(OtherStatus::Pending, 'pay', OtherStatus::Paid);
            self::throws(InvalidArgumentException::class, fn () => new Definition(Status::class, Status::Pending, [$edge]));
            self::throws(InvalidArgumentException::class, fn () => new Definition(Status::class, Status::Pending, ['bad']));
            $graph = new Definition(Status::class, Status::Pending, []);
            self::throws(InvalidArgumentException::class, fn () => $graph->candidates(Status::Pending, ''));
            self::throws(InvalidArgumentException::class, fn () => $graph->candidates(OtherStatus::Pending, 'pay'));
            self::throws(InvalidArgumentException::class, fn () => $graph->transitionsFrom(OtherStatus::Pending));
            self::throws(InvalidArgumentException::class, fn () => $graph->triggersFrom(OtherStatus::Pending));
            $machine = new StateMachine($graph);
            self::throws(InvalidArgumentException::class, fn () => $machine->can(OtherStatus::Pending, 'pay'));
            self::same(DecisionStatus::Unavailable, $machine->decide(Status::Pending, 'pay')->status);
            self::same([], $machine->decisionsFrom(Status::Isolated));
        };
        yield 'ambiguous unconditional definitions and duplicate edges fail at construction' => static function (): void {
            $guard = new CallbackGuard(static fn (): GuardDecision => GuardDecision::allow());
            $a = new Transition(Status::Pending, 'go', Status::Paid);
            $b = new Transition(Status::Pending, 'go', Status::Cancelled, $guard);
            $c = new Transition(Status::Pending, 'go', Status::Paid, $guard);
            $d = new Transition(Status::Pending, 'go', Status::Cancelled);
            foreach ([[$a, $a], [$a, $b], [$b, $a], [$b, $d], [$a, $d], [$c, $c]] as $edges) {
                self::throws(InvalidArgumentException::class, fn () => new Definition(Status::class, Status::Pending, $edges));
            }
            $anotherGuard = new CallbackGuard(static fn (): GuardDecision => GuardDecision::deny('denied'));
            $duplicate = new Transition(Status::Pending, 'go', Status::Paid, $anotherGuard);
            self::throws(InvalidArgumentException::class, fn () => new Definition(Status::class, Status::Pending, [$c, $duplicate]));
            self::same([$b, $c], (new Definition(Status::class, Status::Pending, [$b, $c]))->transitions());
        };
        yield 'enum and string triggers have exact noncolliding identities' => static function (): void {
            $triggers = [Action::Pay, OtherAction::Pay, 'pay', 'Pay', '0', '00', "\0", 'e:' . Action::class . ':Pay', IntAction::Run, 'Run'];
            $edges = [];
            foreach ($triggers as $i => $trigger) {
                $edges[] = new Transition(Status::Pending, $trigger, $i % 2 === 0 ? Status::Paid : Status::Cancelled);
            }
            $graph = new Definition(Status::class, Status::Pending, $edges);
            $machine = new StateMachine($graph);
            self::same($triggers, $graph->triggersFrom(Status::Pending));
            foreach ($triggers as $i => $trigger) {
                self::same([$edges[$i]], $graph->candidates(Status::Pending, $trigger));
                self::same($i % 2 === 0 ? Status::Paid : Status::Cancelled, $machine->next(Status::Pending, $trigger));
            }
            self::same(false, $machine->can(Status::Pending, ' pay'));
            self::same(false, $machine->can(Status::Pending, Action::Cancel));
        };
        yield 'each decision and every evaluated edge carry exactly the requested trigger identity' => static function (): void {
            $guard = new CallbackGuard(static fn (mixed $context): GuardDecision =>
                $context === true ? GuardDecision::allow() : GuardDecision::deny('denied')
            );
            $a = new Transition(Status::Pending, Action::Pay, Status::Paid, $guard);
            $b = new Transition(Status::Pending, Action::Pay, Status::Cancelled, $guard);
            $c = new Transition(Status::Pending, 'pay', Status::Paid);
            $d = new Transition(Status::Pending, OtherAction::Pay, Status::Cancelled);
            $machine = new StateMachine(new Definition(Status::class, Status::Pending, [$a, $c, $b, $d]));
            foreach ([
                [Action::Pay, true, DecisionStatus::Ambiguous, [$a, $b], null],
                [Action::Pay, false, DecisionStatus::Blocked, [$a, $b], null],
                ['pay', false, DecisionStatus::Allowed, [$c], $c],
                [OtherAction::Pay, null, DecisionStatus::Allowed, [$d], $d],
                [Action::Cancel, null, DecisionStatus::Unavailable, [], null],
                ["pay\0", true, DecisionStatus::Unavailable, [], null],
            ] as [$trigger, $context, $status, $edges, $selected]) {
                $decision = $machine->decide(Status::Pending, $trigger, $context);
                self::same(Status::Pending, $decision->from);
                self::same($trigger, $decision->trigger);
                self::same($status, $decision->status);
                self::same($selected, $decision->transition);
                self::same($edges, array_map(static fn ($evaluation) => $evaluation->transition, $decision->evaluations));
                foreach ($decision->evaluations as $evaluation) {
                    self::same($trigger, $evaluation->transition->trigger);
                }
            }
        };
        yield 'enum class and case boundaries cannot alias even when concatenated names match' => static function (): void {
            $first = new Transition(Status::Pending, Split::TailEnd, Status::Paid);
            $second = new Transition(Status::Pending, SplitTail::End, Status::Cancelled);
            $definition = new Definition(Status::class, Status::Pending, [$first, $second]);
            $machine = new StateMachine($definition);
            self::same([$first], $definition->candidates(Status::Pending, Split::TailEnd));
            self::same([$second], $definition->candidates(Status::Pending, SplitTail::End));
            self::same(Status::Paid, $machine->next(Status::Pending, Split::TailEnd));
            self::same(Status::Cancelled, $machine->next(Status::Pending, SplitTail::End));
        };
        yield 'integer backed states and explicit self loops remain native enum cases' => static function (): void {
            $stay = new Transition(IntState::Start, IntAction::Run, IntState::Start);
            $finish = new Transition(IntState::Start, 'finish', IntState::Finish);
            $machine = new StateMachine(new Definition(IntState::class, IntState::Start, [$stay, $finish]));
            self::same(IntState::Start, $machine->next(IntState::Start, IntAction::Run));
            self::same(IntState::Finish, $machine->next(IntState::Start, 'finish'));
            self::same(false, $machine->can(IntState::Finish, IntAction::Run));
            self::same([IntState::Start, IntState::Finish], $machine->definition->states());
        };
        yield 'definition consumes a generator once, keeps order and ignores supplied keys' => static function (): void {
            $a = new Transition(Status::Pending, 'a', Status::Paid);
            $b = new Transition(Status::Paid, 'b', Status::Cancelled);
            $c = new Transition(Status::Pending, 'c', Status::Cancelled);
            $reads = 0;
            $source = (static function () use ($a, $b, $c, &$reads): iterable {
                ++$reads; yield 'duplicate' => $a;
                ++$reads; yield 'duplicate' => $b;
                ++$reads; yield 0 => $c;
            })();
            $graph = new Definition(Status::class, Status::Pending, $source);
            self::same(3, $reads);
            self::same([$a, $b, $c], $graph->transitions());
            self::same([$a, $c], $graph->transitionsFrom(Status::Pending));
            self::same(['a', 'c'], $graph->triggersFrom(Status::Pending));
            $snapshot = $graph->transitions();
            array_pop($snapshot);
            self::same([$a, $b, $c], $graph->transitions());
            self::same(3, $reads);
        };
        yield 'referenced input entries and returned graph lists cannot rewrite the graph' => static function (): void {
            $guard = new CallbackGuard(static fn (): GuardDecision => GuardDecision::allow());
            $a = new Transition(Status::Pending, Action::Pay, Status::Paid, $guard);
            $b = new Transition(Status::Pending, Action::Pay, Status::Cancelled, $guard);
            $c = new Transition(Status::Paid, 'return', Status::Pending);
            $first = $a;
            $second = $b;
            $source = [&$first, &$second, $c];
            $graph = new Definition(Status::class, Status::Pending, $source);
            $machine = new StateMachine($graph);
            $decision = $machine->decide(Status::Pending, Action::Pay);

            $first = $c;
            $second = $a;
            $source[] = new Transition(Status::Isolated, 'leave', Status::Pending);
            $all = $graph->transitions();
            $outgoing = $graph->transitionsFrom(Status::Pending);
            $candidates = $graph->candidates(Status::Pending, Action::Pay);
            $triggers = $graph->triggersFrom(Status::Pending);
            $states = $graph->states();
            $evaluations = $decision->evaluations;
            $all[0] = $c;
            $outgoing[0] = $c;
            $candidates[1] = $c;
            $triggers[0] = 'return';
            $states[0] = Status::Isolated;
            array_pop($evaluations);

            self::same([$a, $b, $c], $graph->transitions());
            self::same([$a, $b], $graph->transitionsFrom(Status::Pending));
            self::same([$a, $b], $graph->candidates(Status::Pending, Action::Pay));
            self::same([Action::Pay], $graph->triggersFrom(Status::Pending));
            self::same([Status::Pending, Status::Paid, Status::Cancelled, Status::Isolated], $graph->states());
            self::same([], $graph->transitionsFrom(Status::Isolated));
            self::same(DecisionStatus::Ambiguous, $decision->status);
            self::same([$a, $b], array_map(static fn ($evaluation) => $evaluation->transition, $decision->evaluations));
            self::same(DecisionStatus::Ambiguous, $machine->decide(Status::Pending, Action::Pay)->status);
            self::same(Status::Pending, $machine->next(Status::Paid, 'return'));
        };
        yield 'a compiled graph does not retain its iterator aggregate or iterator' => static function (): void {
            $edge = new Transition(Status::Pending, 'pay', Status::Paid);
            $source = new class($edge) implements \IteratorAggregate {
                public int $opens = 0;
                public ?\WeakReference $iterator = null;

                public function __construct(private Transition $edge) {}

                #[\Override]
                public function getIterator(): \Traversable
                {
                    ++$this->opens;
                    $iterator = new \ArrayIterator([$this->edge]);
                    $this->iterator = \WeakReference::create($iterator);
                    return $iterator;
                }
            };
            $reference = \WeakReference::create($source);
            $graph = new Definition(Status::class, Status::Pending, $source);
            self::same(1, $source->opens);
            self::same(null, $source->iterator->get());
            unset($source);
            self::same(null, $reference->get());
            self::same([$edge], $graph->transitions());
            self::same(Status::Paid, (new StateMachine($graph))->next(Status::Pending, 'pay'));
        };
        yield 'decisionsFrom groups by trigger in first declaration order and does not evaluate unrelated guards' => static function (): void {
            $calls = [];
            $guard = static function (string $name, bool $allowed) use (&$calls): CallbackGuard {
                return new CallbackGuard(static function () use (&$calls, $name, $allowed): GuardDecision {
                    $calls[] = $name;
                    return $allowed ? GuardDecision::allow() : GuardDecision::deny($name);
                });
            };
            $a = new Transition(Status::Pending, 'choose', Status::Paid, $guard('a', true));
            $b = new Transition(Status::Pending, 'cancel', Status::Cancelled, $guard('b', false));
            $c = new Transition(Status::Pending, 'choose', Status::Cancelled, $guard('c', false));
            $d = new Transition(Status::Paid, 'finish', Status::Cancelled, $guard('d', true));
            $graph = new Definition(Status::class, Status::Pending, [$a, $b, $c, $d]);
            $machine = new StateMachine($graph);
            self::same([$a, $b, $c], $graph->transitionsFrom(Status::Pending));
            self::same(['choose', 'cancel'], $graph->triggersFrom(Status::Pending));
            self::same([], $calls);
            $decisions = $machine->decisionsFrom(Status::Pending);
            self::same(['choose', 'cancel'], array_map(static fn ($d) => $d->trigger, $decisions));
            self::same([DecisionStatus::Allowed, DecisionStatus::Blocked], array_map(static fn ($d) => $d->status, $decisions));
            self::same(['a', 'c', 'b'], $calls);
            self::same($a, $decisions[0]->transition);
            self::same('b', $decisions[1]->evaluations[0]->verdict->reason);
        };
        yield 'all guards are evaluated once, and failures are not swallowed after a successful guard' => static function (): void {
            $calls = [];
            $failure = new RuntimeException('provider unavailable');
            $a = new Transition(Status::Pending, 'go', Status::Paid, new CallbackGuard(static function () use (&$calls): GuardDecision {
                $calls[] = 'first'; return GuardDecision::allow();
            }));
            $b = new Transition(Status::Pending, 'go', Status::Cancelled, new CallbackGuard(static function () use (&$calls, $failure): never {
                $calls[] = 'second'; throw $failure;
            }));
            $machine = new StateMachine(new Definition(Status::class, Status::Pending, [$a, $b]));
            self::same($failure, self::throws(RuntimeException::class, fn () => $machine->next(Status::Pending, 'go')));
            self::same(['first', 'second'], $calls);
            self::same(DecisionStatus::Unavailable, $machine->decide(Status::Paid, 'go')->status);
            self::same(['first', 'second'], $calls);
            $bad = new Transition(Status::Pending, 'bad', Status::Paid, new CallbackGuard(static fn () => true));
            $machine = new StateMachine(new Definition(Status::class, Status::Pending, [$bad]));
            self::throws(\TypeError::class, fn () => $machine->can(Status::Pending, 'bad'));
        };
        yield 'guard verdicts are not cached and earlier decisions are stable snapshots' => static function (): void {
            $context = (object) ['approved' => false];
            $guard = new CallbackGuard(static fn ($ctx): GuardDecision => $ctx->approved ? GuardDecision::allow() : GuardDecision::deny('not-approved'));
            $edge = new Transition(Status::Pending, 'pay', Status::Paid, $guard);
            $machine = new StateMachine(new Definition(Status::class, Status::Pending, [$edge]));
            $old = $machine->decide(Status::Pending, 'pay', $context);
            self::same(DecisionStatus::Blocked, $old->status);
            $context->approved = true;
            self::same(Status::Paid, $machine->next(Status::Pending, 'pay', $context));
            self::same(DecisionStatus::Blocked, $old->status);
            self::same('not-approved', $old->evaluations[0]->verdict->reason);
        };
        yield 'nested and overlapping calls do not retain a current state or context' => static function (): void {
            $machine = null;
            $a = new Transition(Status::Pending, 'go', Status::Paid, new CallbackGuard(static function ($ctx) use (&$machine): GuardDecision {
                if ($ctx === 'suspend') {
                    \Fiber::suspend();
                }
                return $machine->next(Status::Paid, 'cancel') === Status::Cancelled ? GuardDecision::allow() : GuardDecision::deny('nested');
            }));
            $b = new Transition(Status::Paid, 'cancel', Status::Cancelled);
            $machine = new StateMachine(new Definition(Status::class, Status::Pending, [$a, $b]));
            $fiber = new \Fiber(static fn () => $machine->next(Status::Pending, 'go', 'suspend'));
            $fiber->start();
            self::same(Status::Cancelled, $machine->next(Status::Paid, 'cancel'));
            $fiber->resume();
            self::same(Status::Paid, $fiber->getReturn());
            self::same(Status::Pending, $machine->definition->initial);
        };
        yield 'retained decisions do not keep transient contexts alive' => static function (): void {
            $guard = new CallbackGuard(static fn (mixed $context): GuardDecision =>
                $context->approved ? GuardDecision::allow() : GuardDecision::deny('not-approved')
            );
            $edge = new Transition(Status::Pending, 'pay', Status::Paid, $guard);
            $machine = new StateMachine(new Definition(Status::class, Status::Pending, [$edge]));
            foreach ([true, false] as $approved) {
                $context = (object) ['approved' => $approved];
                $reference = \WeakReference::create($context);
                $decision = $machine->decide(Status::Pending, 'pay', $context);
                $batch = $machine->decisionsFrom(Status::Pending, $context);
                self::same($approved, $machine->can(Status::Pending, 'pay', $context));
                if ($approved) {
                    self::same(Status::Paid, $machine->next(Status::Pending, 'pay', $context));
                }
                unset($context);
                self::same(null, $reference->get());
                $expected = $approved ? DecisionStatus::Allowed : DecisionStatus::Blocked;
                self::same($expected, $decision->status);
                self::same($expected, $batch[0]->status);
                self::same($approved ? $edge : null, $decision->transition);
                self::same([$edge], $machine->definition->transitions());
            }
        };
        yield 'denial reasons preserve bytes and empty reasons are invalid' => static function (): void {
            self::same(true, GuardDecision::allow()->isAllowed());
            self::same(null, GuardDecision::allow()->reason);
            self::throws(InvalidArgumentException::class, fn () => GuardDecision::deny(''));
            $verdict = GuardDecision::deny("0\0");
            self::same(false, $verdict->isAllowed());
            self::same("0\0", $verdict->reason);
        };
        yield 'configuration and decisions cannot bypass invariants via native serialization' => static function (): void {
            $guard = new CallbackGuard(static fn (): GuardDecision => GuardDecision::allow());
            $transition = new Transition(Status::Pending, 'pay', Status::Paid, $guard);
            $graph = new Definition(Status::class, Status::Pending, [$transition]);
            $machine = new StateMachine($graph);
            $decision = $machine->decide(Status::Pending, 'pay');
            foreach ([$guard, $transition, $graph, $machine, $decision, $decision->evaluations[0], GuardDecision::allow()] as $object) {
                self::throws(\LogicException::class, fn () => serialize($object));
                $class = $object::class;
                self::throws(\LogicException::class, fn () => unserialize(sprintf('O:%d:"%s":0:{}', strlen($class), $class)));
            }
        };
        yield 'declared enum class anchors all states and rejects a mismatched initial state' => static function (): void {
            $definition = new Definition(Status::class, Status::Pending, []);
            self::same(Status::cases(), $definition->states());
            $machine = new StateMachine($definition);
            self::same(DecisionStatus::Unavailable, $machine->decide(Status::Isolated, OtherAction::Pay)->status);
            self::throws(InvalidArgumentException::class, fn () => new Definition(OtherStatus::class, Status::Pending, []));
            self::throws(InvalidArgumentException::class, fn () => new Definition(\UnitEnum::class, Status::Pending, []));
            self::throws(InvalidArgumentException::class, fn () => new Definition('NotAnEnum', Status::Pending, []));
            $alias = __NAMESPACE__ . '\\StatusAliasForGraph';
            class_alias(Status::class, $alias);
            self::same(Status::cases(), (new Definition($alias, Status::Pending, []))->states());
        };
        yield 'duplicate edges and unconditional conflicts are scoped to exactly one state and trigger' => static function (): void {
            $guard = new CallbackGuard(static fn (): GuardDecision => GuardDecision::deny('blocked'));
            $a = new Transition(Status::Pending, 'choose', Status::Paid, $guard);
            $b = new Transition(Status::Paid, 'choose', Status::Paid);
            $c = new Transition(Status::Pending, Action::Pay, Status::Paid);
            $d = new Transition(Status::Pending, 'choose', Status::Cancelled, $guard);
            $e = new Transition(Status::Pending, 'choose', Status::Isolated, $guard);
            $definition = new Definition(Status::class, Status::Pending, [$a, $b, $c, $d, $e]);
            self::same([$a, $d, $e], $definition->candidates(Status::Pending, 'choose'));
            self::same([$b], $definition->candidates(Status::Paid, 'choose'));
            self::same([$c], $definition->candidates(Status::Pending, Action::Pay));
            self::same(['choose', Action::Pay], $definition->triggersFrom(Status::Pending));
            self::throws(InvalidArgumentException::class, fn () => new Definition(Status::class, Status::Pending, [$a, $b, $c, $d, $e, $a]));
            $unconditional = new Transition(Status::Pending, 'choose', Status::Pending);
            self::throws(InvalidArgumentException::class, fn () => new Definition(Status::class, Status::Pending, [$a, $b, $c, $d, $e, $unconditional]));
        };
        yield 'configuration and rejection failures redact guard-bearing arguments in library trace frames' => static function (): void {
            $previous = ini_get('zend.exception_ignore_args');
            ini_set('zend.exception_ignore_args', '0');
            try {
                $secret = 'private-guard-configuration';
                $guard = new CallbackGuard(static fn (): GuardDecision => GuardDecision::deny($secret));
                $edge = new Transition(Status::Pending, 'go', Status::Paid, $guard);
                $definition = new Definition(Status::class, Status::Pending, [$edge]);
                $decision = (new StateMachine($definition))->decide(Status::Pending, 'go');
                $allowed = (new StateMachine(new Definition(Status::class, Status::Pending, [new Transition(Status::Pending, 'go', Status::Paid)])))->decide(Status::Pending, 'go');
                $cases = [
                    [fn () => new Transition(Status::Pending, 'go', OtherStatus::Paid, $guard), Transition::class, 3],
                    [fn () => new Definition(Status::class, Status::Pending, [$edge, $edge]), Definition::class, 2],
                    [fn () => new TransitionRejectedException($allowed), TransitionRejectedException::class, 0],
                ];
                foreach ($cases as [$call, $class, $index]) {
                    $failure = self::throws(InvalidArgumentException::class, $call);
                    $frames = array_values(array_filter($failure->getTrace(), static fn (array $frame): bool => ($frame['class'] ?? null) === $class && $frame['function'] === '__construct'));
                    self::same(1, count($frames));
                    self::same(\SensitiveParameterValue::class, get_debug_type($frames[0]['args'][$index] ?? null));
                }
                // The explicit diagnostic API still exposes the verdict, by design.
                self::same($secret, $decision->evaluations[0]->verdict->reason);
            } finally {
                ini_set('zend.exception_ignore_args', (string) $previous);
            }
        };
        yield 'guard-bearing public constructor failures redact their arguments' => static function (): void {
            $previous = ini_get('zend.exception_ignore_args');
            ini_set('zend.exception_ignore_args', '0');
            try {
                $guard = new CallbackGuard(static fn (): GuardDecision => GuardDecision::deny('private-reason'));
                $edge = new Transition(Status::Pending, 'go', Status::Paid, $guard);
                $definition = new Definition(Status::class, Status::Pending, [$edge]);
                $machine = new StateMachine($definition);
                $decision = $machine->decide(Status::Pending, 'go');
                $evaluation = $decision->evaluations[0];
                $cases = [
                    [\TypeError::class, fn () => new \Componenta\StateMachine\TransitionEvaluation($edge, null), \Componenta\StateMachine\TransitionEvaluation::class, [0]],
                    [\Error::class, fn () => $evaluation->__construct($edge, $evaluation->verdict), \Componenta\StateMachine\TransitionEvaluation::class, [0, 1]],
                    [\Error::class, fn () => $machine->__construct($definition), StateMachine::class, [0]],
                    [\Error::class, fn () => $decision->__construct(Status::Pending, 'go', [$evaluation]), \Componenta\StateMachine\Decision::class, [2]],
                ];
                foreach ($cases as [$type, $call, $class, $indices]) {
                    $failure = self::throws($type, $call);
                    $frames = array_values(array_filter($failure->getTrace(), static fn (array $frame): bool => ($frame['class'] ?? null) === $class && $frame['function'] === '__construct'));
                    self::same(1, count($frames));
                    foreach ($indices as $index) {
                        self::same(\SensitiveParameterValue::class, get_debug_type($frames[0]['args'][$index] ?? null));
                    }
                }
                self::same($definition, $machine->definition);
                self::same($edge, $evaluation->transition);
                self::same('private-reason', $evaluation->verdict->reason);
            } finally {
                ini_set('zend.exception_ignore_args', (string) $previous);
            }
        };
        yield 'rejected transition exceptions cannot be restored without their diagnostic invariant' => static function (): void {
            $machine = new StateMachine(new Definition(Status::class, Status::Pending, []));
            $failure = self::throws(TransitionRejectedException::class, fn () => $machine->next(Status::Pending, 'missing'));
            self::throws(\LogicException::class, fn () => serialize($failure));
            $class = TransitionRejectedException::class;
            self::throws(\LogicException::class, fn () => unserialize(sprintf('O:%d:"%s":0:{}', strlen($class), $class)));
        };
        yield 'generated graphs agree with a linear oracle for identity, ordering and evaluation' => static function (): void {
            $random = new \Random\Randomizer(new \Random\Engine\Mt19937(2026));
            $states = Status::cases();
            $triggers = ['0', '00', "\0", 'pay', Action::Pay, OtherAction::Pay];
            for ($round = 0; $round < 8; ++$round) {
                $edges = [];
                $allowedMasks = [];
                foreach ($states as $source) {
                    foreach ($triggers as $trigger) {
                        foreach ($states as $target) {
                            if ($random->getInt(0, 2) === 0) {
                                continue;
                            }
                            $mask = $random->getInt(0, 7);
                            $edge = new Transition($source, $trigger, $target, new CallbackGuard(
                                static fn (mixed $context): GuardDecision => (($mask >> $context) & 1) === 1
                                    ? GuardDecision::allow() : GuardDecision::deny('denied'),
                            ));
                            $edges[] = $edge;
                            $allowedMasks[spl_object_id($edge)] = $mask;
                        }
                    }
                }
                $edges = $random->shuffleArray($edges);
                $graph = new Definition(Status::class, Status::Pending, $edges);
                $machine = new StateMachine($graph);
                self::same($edges, $graph->transitions());
                foreach ($states as $source) {
                    $outgoing = array_values(array_filter($edges, static fn (Transition $edge): bool => $edge->from === $source));
                    self::same($outgoing, $graph->transitionsFrom($source));
                    $ordered = [];
                    foreach ($outgoing as $edge) {
                        if (!in_array($edge->trigger, $ordered, true)) {
                            $ordered[] = $edge->trigger;
                        }
                    }
                    self::same($ordered, $graph->triggersFrom($source));
                    foreach ($triggers as $trigger) {
                        $candidates = array_values(array_filter($outgoing, static fn (Transition $edge): bool => $edge->trigger === $trigger));
                        self::same($candidates, $graph->candidates($source, $trigger));
                        for ($context = 0; $context < 3; ++$context) {
                            $enabled = array_values(array_filter($candidates, static fn (Transition $edge): bool => (bool) ($allowedMasks[spl_object_id($edge)] & (1 << $context))));
                            $expected = $candidates === [] ? DecisionStatus::Unavailable : match (count($enabled)) {
                                0 => DecisionStatus::Blocked,
                                1 => DecisionStatus::Allowed,
                                default => DecisionStatus::Ambiguous,
                            };
                            $decision = $machine->decide($source, $trigger, $context);
                            self::same($expected, $decision->status);
                            self::same(count($enabled) === 1 ? $enabled[0] : null, $decision->transition);
                            self::same($candidates, array_map(static fn ($evaluation) => $evaluation->transition, $decision->evaluations));
                            self::same($enabled, array_values(array_map(static fn ($evaluation) => $evaluation->transition, array_filter($decision->evaluations, static fn ($evaluation) => $evaluation->verdict->isAllowed()))));
                        }
                    }
                }
            }
        };
        yield 'invalid state enum names do not invoke application autoloaders' => static function (): void {
            $unknown = __NAMESPACE__ . '\\UnloadedStateEnum';
            $loads = [];
            $loader = static function (string $class) use (&$loads, $unknown): void {
                if ($class === $unknown) {
                    $loads[] = $class;
                }
            };
            spl_autoload_register($loader, prepend: true);
            try {
                self::throws(InvalidArgumentException::class, fn () => new Definition($unknown, Status::Pending, []));
                self::same([], $loads);
                self::same(Status::cases(), (new Definition(Status::class, Status::Pending, []))->states());
            } finally {
                spl_autoload_unregister($loader);
            }
        };
        yield 'global enum class names cannot collide with string triggers' => static function (): void {
            require_once __DIR__ . '/fixtures/global-trigger.php';
            $string = new Transition(Status::Pending, 'Pay', Status::Paid);
            $enum = new Transition(Status::Pending, \s::Pay, Status::Cancelled);
            $machine = new StateMachine(new Definition(Status::class, Status::Pending, [$string, $enum]));
            self::same(['Pay', \s::Pay], $machine->definition->triggersFrom(Status::Pending));
            self::same(Status::Paid, $machine->next(Status::Pending, 'Pay'));
            self::same(Status::Cancelled, $machine->next(Status::Pending, \s::Pay));
            self::same(DecisionStatus::Unavailable, $machine->decide(Status::Pending, 's:Pay')->status);
        };
        yield 'batch evaluation stops at the original guard failure and leaves the resolver reusable' => static function (): void {
            $calls = [];
            $cause = new RuntimeException('Guard unavailable');
            $edges = [];
            foreach (['first', 'second', 'third'] as $name) {
                $edges[] = new Transition(Status::Pending, $name, Status::Paid, new CallbackGuard(
                    static function (mixed $context) use ($name, &$calls, $cause): GuardDecision {
                        $calls[] = $name;
                        if ($name === 'second' && $context === 'fail') {
                            throw $cause;
                        }
                        return GuardDecision::allow();
                    },
                ));
            }
            $machine = new StateMachine(new Definition(Status::class, Status::Pending, $edges));
            self::same($cause, self::throws(RuntimeException::class, fn () => $machine->decisionsFrom(Status::Pending, 'fail')));
            self::same(['first', 'second'], $calls);
            $calls = [];
            $decisions = $machine->decisionsFrom(Status::Pending, 'ok');
            self::same(['first', 'second', 'third'], $calls);
            self::same(['first', 'second', 'third'], array_map(static fn ($decision) => $decision->trigger, $decisions));
            self::same([$edges[0], $edges[1], $edges[2]], array_map(static fn ($decision) => $decision->transition, $decisions));
        };
        yield 'a failing transition iterable propagates its original error and is not traversed again' => static function (): void {
            $reads = 0;
            $cause = new RuntimeException('Configuration source unavailable');
            $edge = new Transition(Status::Pending, 'pay', Status::Paid);
            $source = (static function () use (&$reads, $edge, $cause): iterable {
                ++$reads;
                yield $edge;
                ++$reads;
                throw $cause;
            })();
            self::same($cause, self::throws(RuntimeException::class, fn () => new Definition(Status::class, Status::Pending, $source)));
            self::same(2, $reads);
            $machine = new StateMachine(new Definition(Status::class, Status::Pending, [$edge]));
            self::same(Status::Paid, $machine->next(Status::Pending, 'pay'));
        };
        // A separate truth table, not a reconstruction of resolver internals.
        $expected = [
            0 => [DecisionStatus::Blocked, null],
            1 => [DecisionStatus::Allowed, Status::Paid],
            2 => [DecisionStatus::Allowed, Status::Cancelled],
            3 => [DecisionStatus::Ambiguous, null],
            4 => [DecisionStatus::Allowed, Status::Isolated],
            5 => [DecisionStatus::Ambiguous, null],
            6 => [DecisionStatus::Ambiguous, null],
            7 => [DecisionStatus::Ambiguous, null],
        ];
        foreach ($expected as $mask => [$status, $next]) {
            yield "three-way conditional truth table / mask $mask" => static function () use ($mask, $status, $next): void {
                $calls = 0;
                $edges = [];
                foreach ([1 => Status::Paid, 2 => Status::Cancelled, 4 => Status::Isolated] as $bit => $target) {
                    $edges[] = new Transition(Status::Pending, 'resolve', $target, new CallbackGuard(
                        static function (mixed $context) use ($bit, &$calls): GuardDecision {
                            ++$calls;
                            return ($context & $bit) !== 0 ? GuardDecision::allow() : GuardDecision::deny('blocked-' . $bit);
                        },
                    ));
                }
                $machine = new StateMachine(new Definition(Status::class, Status::Pending, $edges));
                $decision = $machine->decide(Status::Pending, 'resolve', $mask);
                self::same($status, $decision->status);
                self::same($next, $decision->transition?->to);
                self::same($edges, array_map(static fn ($e) => $e->transition, $decision->evaluations));
                self::same(3, $calls);
                self::same($status === DecisionStatus::Allowed, $machine->can(Status::Pending, 'resolve', $mask));
                self::same(6, $calls);
                if ($next !== null) {
                    self::same($next, $machine->next(Status::Pending, 'resolve', $mask));
                } else {
                    $failure = self::throws(TransitionRejectedException::class, fn () => $machine->next(Status::Pending, 'resolve', $mask));
                    self::same($status, $failure->decision->status);
                    self::same(null, $failure->decision->transition);
                }
                self::same(9, $calls);
                self::same($status, $machine->decisionsFrom(Status::Pending, $mask)[0]->status);
                self::same(12, $calls);
                foreach ([Status::Paid, Status::Cancelled, Status::Isolated] as $unrelated) {
                    self::same(DecisionStatus::Unavailable, $machine->decide($unrelated, 'resolve', $mask)->status);
                }
                self::same(12, $calls);
            };
        }
        yield 'direct decision construction rejects inconsistent snapshots' => static function (): void {
            $guard = new CallbackGuard(static fn (): GuardDecision => GuardDecision::allow());
            $allow = GuardDecision::allow();
            $deny = GuardDecision::deny('blocked');
            $first = new \Componenta\StateMachine\TransitionEvaluation(new Transition(Status::Pending, 'pay', Status::Paid, $guard), $allow);
            $second = new \Componenta\StateMachine\TransitionEvaluation(new Transition(Status::Pending, 'pay', Status::Cancelled, $guard), $deny);
            $sameTarget = new \Componenta\StateMachine\TransitionEvaluation(new Transition(Status::Pending, 'pay', Status::Paid, $guard), $deny);
            $foreign = new \Componenta\StateMachine\TransitionEvaluation(new Transition(OtherStatus::Pending, 'pay', OtherStatus::Paid, $guard), $allow);
            $otherSource = new \Componenta\StateMachine\TransitionEvaluation(new Transition(Status::Cancelled, 'pay', Status::Paid, $guard), $allow);
            $otherTrigger = new \Componenta\StateMachine\TransitionEvaluation(new Transition(Status::Pending, Action::Pay, Status::Paid, $guard), $allow);
            $unconditional = new \Componenta\StateMachine\TransitionEvaluation(new Transition(Status::Pending, 'pay', Status::Isolated), $allow);
            foreach ([[$foreign], [$otherSource], [$otherTrigger], [$first, $first], [$first, $sameTarget], [$first, $unconditional], [$unconditional, $first], [new \stdClass()]] as $evaluations) {
                self::throws(InvalidArgumentException::class, fn () => new \Componenta\StateMachine\Decision(Status::Pending, 'pay', $evaluations));
            }
            self::throws(InvalidArgumentException::class, fn () => new \Componenta\StateMachine\Decision(Status::Pending, '', []));
            self::throws(InvalidArgumentException::class, fn () => new \Componenta\StateMachine\TransitionEvaluation($unconditional->transition, $deny));

            $entry = $first;
            $snapshot = new \Componenta\StateMachine\Decision(Status::Pending, 'pay', [&$entry, $second]);
            $entry = $second;
            self::same([$first, $second], $snapshot->evaluations);
            self::same(DecisionStatus::Allowed, $snapshot->status);
            self::same($first->transition, $snapshot->transition);
            $single = new \Componenta\StateMachine\Decision(Status::Pending, 'pay', [$unconditional]);
            self::same(DecisionStatus::Allowed, $single->status);
            self::same($unconditional->transition, $single->transition);
        };
        yield 'single candidate fast paths preserve guard calls and complete failure diagnostics' => static function (): void {
            $allow = GuardDecision::allow();
            $deny = GuardDecision::deny('denied');
            $calls = [];
            $edge = new Transition(Status::Pending, 'pay', Status::Paid, new CallbackGuard(
                static function (mixed $context) use ($allow, $deny, &$calls): GuardDecision {
                    $calls[] = $context;
                    return $context === true ? $allow : $deny;
                },
            ));
            $machine = new StateMachine(new Definition(Status::class, Status::Pending, [$edge]));
            self::same(true, $machine->can(Status::Pending, 'pay', true));
            self::same(false, $machine->can(Status::Pending, 'pay', false));
            self::same(Status::Paid, $machine->next(Status::Pending, 'pay', true));
            $failure = self::throws(TransitionRejectedException::class, fn () => $machine->next(Status::Pending, 'pay', false));
            self::same([true, false, true, false], $calls);
            self::same(Status::Pending, $failure->decision->from);
            self::same('pay', $failure->decision->trigger);
            self::same(DecisionStatus::Blocked, $failure->decision->status);
            self::same(null, $failure->decision->transition);
            self::same(1, count($failure->decision->evaluations));
            self::same($edge, $failure->decision->evaluations[0]->transition);
            self::same($deny, $failure->decision->evaluations[0]->verdict);
            foreach (['can', 'next', 'decide'] as $method) {
                self::throws(InvalidArgumentException::class, fn () => $machine->$method(Status::Pending, ''));
                self::throws(InvalidArgumentException::class, fn () => $machine->$method(OtherStatus::Pending, 'pay'));
            }
            self::same([true, false, true, false], $calls);
        };
        yield 'resolution cannot skip later guards even when ambiguity is already certain' => static function (): void {
            $cause = new RuntimeException('late failure');
            $calls = [];
            $edges = [];
            foreach ([Status::Paid, Status::Cancelled, Status::Isolated, Status::Pending] as $i => $target) {
                $edges[] = new Transition(Status::Pending, 'go', $target, new CallbackGuard(
                    static function (mixed $context) use (&$calls, $cause, $i): GuardDecision {
                        $calls[] = $i;
                        if ($i === 2) {
                            throw $cause;
                        }
                        return GuardDecision::allow();
                    },
                ));
            }
            $machine = new StateMachine(new Definition(Status::class, Status::Pending, $edges));
            foreach (['can', 'next', 'decide'] as $method) {
                $calls = [];
                self::same($cause, self::throws(RuntimeException::class, fn () => $machine->$method(Status::Pending, 'go')));
                self::same([0, 1, 2], $calls);
            }
        };
        yield 'user guard implementations need no dependency on the machine or graph' => static function (): void {
            $guard = new class implements \Componenta\StateMachine\GuardInterface {
                #[\Override]
                public function evaluate(mixed $context): GuardDecision
                {
                    return $context === 42 ? GuardDecision::allow() : GuardDecision::deny('wrong-context');
                }
            };
            $machine = new StateMachine(new Definition(Status::class, Status::Pending, [new Transition(Status::Pending, 'pay', Status::Paid, $guard)]));
            self::same(Status::Paid, $machine->next(Status::Pending, 'pay', 42));
            self::same('wrong-context', $machine->decide(Status::Pending, 'pay', '42')->evaluations[0]->verdict->reason);
        };
    }
}
