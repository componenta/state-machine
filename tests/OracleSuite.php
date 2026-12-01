<?php
declare(strict_types=1);

namespace Componenta\StateMachine\Tests;

use Componenta\StateMachine\{CallbackGuard, Decision, DecisionStatus, Definition, GuardDecision, StateMachine, Transition, TransitionRejectedException};
use Random\Engine\Mt19937;
use Random\Randomizer;
use UnitEnum;

enum OracleState: int { case A = 0; case B = 1; case C = 2; case D = 3; case E = 4; case F = 5; case G = 6; case H = 7; }
enum OracleAction: string { case Pay = 'pay'; case Cancel = 'cancel'; }
enum OracleOtherAction: string { case Pay = 'pay'; }
enum OracleIntAction: int { case Zero = 0; }

/** An independent linear reference model, deliberately unaware of the compiled indexes. */
final class OracleSuite
{
    public static function check(): void
    {
        $random = new Randomizer(new Mt19937(14691));
        $states = OracleState::cases();
        $triggers = [OracleAction::Pay, OracleAction::Cancel, OracleOtherAction::Pay, OracleIntAction::Zero,
            'pay', 'Pay', '0', '-0', '00', "\0", "s:\0", 'e:' . OracleAction::class . ':Pay', "\xff", '   '];
        for ($i = 0; $i < 6; ++$i) {
            $bytes = $random->getBytes($random->getInt(1, 12));
            if (!in_array($bytes, $triggers, true)) {
                $triggers[] = $bytes;
            }
        }

        for ($round = 0; $round < 6; ++$round) {
            /** @var list<Transition<OracleState, string|UnitEnum>> $edges */
            $edges = [];
            /** @var array<int, int> $masks */
            $masks = [];
            foreach ($states as $source) {
                foreach ($triggers as $trigger) {
                    $count = $random->getInt(0, count($states));
                    $targets = array_slice($random->shuffleArray($states), 0, $count);
                    $unconditional = $count === 1 && $random->getInt(0, 1) === 1;
                    foreach ($targets as $target) {
                        $mask = $unconditional ? 255 : $random->getInt(0, 255);
                        $guard = $unconditional ? null : new CallbackGuard(
                            static fn (mixed $context): GuardDecision => is_int($context) && (($mask >> $context) & 1) === 1
                                ? GuardDecision::allow() : GuardDecision::deny('denied-' . $mask),
                        );
                        $edge = new Transition($source, $trigger, $target, $guard);
                        $edges[] = $edge;
                        $masks[spl_object_id($edge)] = $mask;
                    }
                }
            }
            $edges = $random->shuffleArray($edges);
            $graph = new Definition(OracleState::class, OracleState::A, $edges);
            $machine = new StateMachine($graph);
            ContractSuite::same($edges, $graph->transitions());
            ContractSuite::same($states, $graph->states());

            foreach ($states as $source) {
                $outgoing = array_values(array_filter($edges, static fn (Transition $edge): bool => $edge->from === $source));
                ContractSuite::same($outgoing, $graph->transitionsFrom($source));
                $ordered = [];
                foreach ($outgoing as $edge) {
                    if (!in_array($edge->trigger, $ordered, true)) {
                        $ordered[] = $edge->trigger;
                    }
                }
                ContractSuite::same($ordered, $graph->triggersFrom($source));

                foreach ([...$triggers, 'never-configured'] as $trigger) {
                    $candidates = array_values(array_filter($outgoing, static fn (Transition $edge): bool => $edge->trigger === $trigger));
                    ContractSuite::same($candidates, $graph->candidates($source, $trigger));
                    for ($context = 0; $context < 4; ++$context) {
                        $decision = $machine->decide($source, $trigger, $context);
                        self::verify($decision, $source, $trigger, $candidates, $masks, $context);
                        ContractSuite::same($decision->status === DecisionStatus::Allowed, $machine->can($source, $trigger, $context));
                        if ($decision->transition !== null) {
                            ContractSuite::same($decision->transition->to, $machine->next($source, $trigger, $context));
                        } else {
                            $failure = ContractSuite::throws(TransitionRejectedException::class, fn () => $machine->next($source, $trigger, $context));
                            if (!$failure instanceof TransitionRejectedException) {
                                throw $failure;
                            }
                            self::verify($failure->decision, $source, $trigger, $candidates, $masks, $context);
                        }
                    }
                }

                foreach ([0, 3] as $context) {
                    $decisions = $machine->decisionsFrom($source, $context);
                    ContractSuite::same($ordered, array_map(static fn (Decision $decision) => $decision->trigger, $decisions));
                    foreach ($decisions as $decision) {
                        $candidates = array_values(array_filter($outgoing, static fn (Transition $edge): bool => $edge->trigger === $decision->trigger));
                        self::verify($decision, $source, $decision->trigger, $candidates, $masks, $context);
                    }
                }
            }
        }
    }

    /**
     * @param Decision<UnitEnum, string|UnitEnum> $decision
     * @param list<Transition<OracleState, string|UnitEnum>> $candidates
     * @param array<int, int> $masks
     */
    private static function verify(Decision $decision, OracleState $source, string|UnitEnum $trigger, array $candidates, array $masks, int $context): void
    {
        $enabled = [];
        $reasons = [];
        foreach ($candidates as $edge) {
            $mask = $masks[spl_object_id($edge)];
            if (($mask & (1 << $context)) !== 0) {
                $enabled[] = $edge;
                $reasons[] = null;
            } else {
                $reasons[] = 'denied-' . $mask;
            }
        }
        $status = $candidates === [] ? DecisionStatus::Unavailable : match (count($enabled)) {
            0 => DecisionStatus::Blocked,
            1 => DecisionStatus::Allowed,
            default => DecisionStatus::Ambiguous,
        };
        ContractSuite::same($source, $decision->from);
        ContractSuite::same($trigger, $decision->trigger);
        ContractSuite::same($status, $decision->status);
        ContractSuite::same(count($enabled) === 1 ? $enabled[0] : null, $decision->transition);
        ContractSuite::same($candidates, array_map(static fn ($evaluation) => $evaluation->transition, $decision->evaluations));
        ContractSuite::same($reasons, array_map(static fn ($evaluation) => $evaluation->verdict->reason, $decision->evaluations));
        ContractSuite::same($enabled, array_values(array_map(static fn ($evaluation) => $evaluation->transition,
            array_filter($decision->evaluations, static fn ($evaluation) => $evaluation->verdict->isAllowed()))));
    }
}
