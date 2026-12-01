# Componenta State Machine

[![CI](https://github.com/componenta/state-machine/actions/workflows/ci.yml/badge.svg)](https://github.com/componenta/state-machine/actions/workflows/ci.yml)
[![PHP 8.4+](https://img.shields.io/badge/PHP-8.4%2B-777bb4)](composer.json)
[![MIT](https://img.shields.io/badge/license-MIT-blue)](LICENSE)

[Русская документация](README.ru.md)

A small, framework-independent finite-state machine for PHP. Define a graph once,
then evaluate named transitions against an explicit current enum state and context.
The machine returns a decision or next state; it never changes the domain entity.

- Native pure and backed enum states; string or enum triggers.
- Immutable graph with validated, indexed transitions.
- Context-dependent guards, denial diagnostics and detection of ambiguous alternatives.
- No reflection, persistence, framework, or runtime package dependencies.

## Installation

PHP 8.4+ within PHP 8.x. Until a stable release is published, install the development branch:

```sh
composer config repositories.componenta-state-machine vcs https://github.com/componenta/state-machine.git
composer require componenta/state-machine:dev-main
```

Once a stable package is available: `composer require componenta/state-machine`.

## Quick start

```php
use Componenta\StateMachine\{Definition, StateMachine, Transition};

enum OrderStatus { case Pending; case Paid; case Cancelled; }

$machine = new StateMachine(new Definition(OrderStatus::class, OrderStatus::Pending, [
    new Transition(OrderStatus::Pending, 'pay', OrderStatus::Paid),
    new Transition(OrderStatus::Pending, 'cancel', OrderStatus::Cancelled),
]));

$current = OrderStatus::Pending;
$next = $machine->next($current, 'pay'); // OrderStatus::Paid
// $current is still OrderStatus::Pending.
```

Use the returned enum case to update the entity within the application's own
transaction. `can()` is advisory; do not rely on an earlier check to authorize or
commit a concurrent update.

## Conditional transitions

A guard implements `GuardInterface::evaluate(mixed $context): GuardDecision`.
For a short predicate, use `CallbackGuard` with a callback returning a verdict:

```php
use Componenta\StateMachine\{CallbackGuard, GuardDecision};

$guard = new CallbackGuard(static fn (mixed $context): GuardDecision =>
    $context === true ? GuardDecision::allow() : GuardDecision::deny('payment-not-confirmed')
);

$edge = new Transition(OrderStatus::Pending, 'pay', OrderStatus::Paid, $guard);
```

A graph can contain alternatives for the same source and trigger if every edge
has a guard and targets a different state. The resolver evaluates all relevant
guards exactly once per evaluation. It selects a target only if exactly one
candidate is enabled. No declaration-order priority or automatic fallback.

See the [runnable conditional example](examples/basic.php).

## Public API

All types are in `Componenta\StateMachine`. PHPDoc generics retain the enum and
trigger types in static analysis.

| Method | Result / guarantee |
| --- | --- |
| `StateMachine::decide(state, trigger, context = null)` | `Decision` including every evaluated candidate |
| `StateMachine::can(state, trigger, context = null)` | `true` only for a uniquely enabled transition |
| `StateMachine::next(state, trigger, context = null)` | Destination enum case or `TransitionRejectedException` |
| `StateMachine::decisionsFrom(state, context = null)` | Decisions for all configured triggers from that state, including denied/ambiguous ones |
| `Definition::states()` | All cases of the state enum, in enum declaration order |
| `Definition::transitions()` | All edges in declaration order |
| `Definition::transitionsFrom(state)` | Structural outgoing edges, in declaration order |
| `Definition::triggersFrom(state)` | Distinct structural triggers, in first declaration order |
| `Definition::candidates(state, trigger)` | Structural edges matching the pair, without running guards |

The explicit enum class argument (e.g. `OrderStatus::class`) lets PHPStan infer
the entire state enum, including cases with no edges. Only this class-string
anchors the state type; a generally typed configuration cannot widen it.
The constructor validates the initial case and every edge at runtime, even
when their static types are broad. PHPStan does not prove that the configured
cases belong to the declared enum before the constructor runs. Invalid class names are rejected without invoking an
autoloader. Unconfigured triggers of any supported type remain valid
queries; the generic trigger type describes the configured graph. This type is
covariant: a graph or resolver configured for a subset of triggers can be
passed to a consumer of a wider trigger type. The state type stays invariant
because the graph and resolver accept states as input. Each individual
`decide()` result carries the type of the requested trigger, not a union of all
configured triggers; all its evaluated transitions have that same identity.
`candidates()` narrows its result to the requested trigger type when that type
is a subtype of the configured trigger type; otherwise it retains the configured
type (including for valid unconfigured queries). PHPStan may generalize string
literals to `string` during inference.

`Definition::$initial` is the explicit initial enum case, not an internally
stored current state. `Transition` has readonly `from`, `trigger`, `to`, `guard`
properties. The graph accepts an iterable of edges and consumes it once. States
with no outgoing edges, empty graphs, cycles and explicit self-loops are valid.
Duplicate edges and unconditional edges with alternatives are rejected.

State enums must be from the same enum class. Trigger identity distinguishes
strings by exact bytes and enum triggers by enum class and case. A string and
an enum with the same backed value are different triggers. Empty strings and
foreign state enums are invalid inputs; a valid unconfigured trigger is simply
unavailable. The graph does not normalize strings.

### Decisions and errors

| `DecisionStatus` | Meaning |
| --- | --- |
| `Allowed` | Exactly one candidate is enabled |
| `Unavailable` | No candidate is configured |
| `Blocked` | Every candidate was denied |
| `Ambiguous` | More than one candidate was enabled |

A decision returned by the machine exposes readonly `from`, `trigger`, `status`, `transition` (non-null
only when allowed) and `evaluations`. Each `TransitionEvaluation` contains its
`transition` and `verdict`; a denied verdict contains its nonempty `reason`.
`TransitionRejectedException::$decision` preserves this information. The
`Decision` constructor is internal; obtain decisions from the resolver. It
rejects inconsistent source/trigger pairs, duplicate targets, invalid evaluation
items and unconditional alternatives; `TransitionEvaluation` rejects a denied
unconditional edge. These checks do not prove a snapshot came from a particular
graph. Semantically invalid values (such as an empty trigger or a foreign state
case) and invalid graph contents raise `InvalidArgumentException`. Violations of
native parameter types raise `TypeError`. PHP weak-mode call sites can coerce
scalar or stringable values to strings before the library receives them; use
`declare(strict_types=1)` in callers when exact native argument types are required.
Guard failures, including invalid return types, propagate instead of being
interpreted as denials.

The graph and decisions do not store the evaluation context directly. Guard
objects are shared collaborators; keep their predicates free of side effects
and avoid capturing or retaining per-call subjects in guard dependencies.
Guard results are not cached, so calling `can()` then `next()` evaluates twice.
Use one `decide()` or `next()` when one evaluation is required. `can()` does
not allocate a diagnostic decision, and `next()` avoids diagnostic allocations
when a single candidate is allowed. All relevant guards still run in order,
unless a guard throws; `next()` retains full diagnostics on rejection. Native PHP
serialization of graph/guard/decision objects and transition rejection exceptions
is unsupported. The standard object format is rejected by serialization hooks;
PHP may emit a warning and create an uninitialized object for a crafted legacy
`C:` format. Never deserialize untrusted data or use such objects. Sensitive
guard-bearing constructor arguments and
context are redacted in the library’s own exception frames; explicit decisions
and application-owned traces are not a confidentiality boundary. PHP's
SensitiveParameterValue wrapper can still retain the original value in an
exception trace; redaction does not erase it or shorten its lifetime.

## Scope and integration

The library does not write state, enforce authorization, publish events, execute
entry/exit actions or implement transactions, concurrency control, statecharts,
parallel workflows or timers. An application must ensure that the state and
context used to make the decision are still valid when it commits a change.
Guard diagnostics are application data; do not expose confidential reasons to
untrusted clients. See the [normative contract and research](docs/design.md).

## Development

```sh
composer install
composer test
composer analyse
php examples/basic.php
# Dependency-free contract test runner:
php tests/run.php
# Exhaustive graph and decision configuration checks:
php tests/extended/configuration.php
# Dependency-free microbenchmark:
php benchmarks/run.php
```

CI checks PHP 8.4 and 8.5, PHPStan with positive and negative consumer generic
checks (including inferred machines and empty graphs), PHPUnit line and
branch/path coverage, and Infection mutation testing. The mutation job verifies
a known assertion failure and a known equivalent surviving mutation in the
full JSON report, independently of mutation IDs and line numbers. CI enforces
100% line coverage, at least 95% branch coverage, 90% path coverage, and 95%
full and covered MSI; no source files are excluded. The independent linear
oracle covers heterogeneous graphs with string/enum and binary triggers,
up to eight alternatives per group, all resolution methods, and diagnostic
identity. Contract tests also cover all verdict combinations for up to eight
guarded alternatives, failure positions and overlapping/cancelled Fiber calls.
The dependency-free extended oracle exhausts ordered sequences of up to four
entries from fixed graph and evaluation catalogs, checks rejection of malformed
configurations, first-conflict detection, ordering and diagnostic invariants.
CI runs it on both supported PHP versions outside the mutation loop. The
standalone runner fails on unexpected PHP diagnostics and empty test runs;
control scenarios verify its exit codes. Benchmarks report median timings and
memory use, without environment-dependent timing thresholds. No stateful
integration is included.

[MIT license](LICENSE).
