<?php
// Intentionally weak call site: native PHP scalar/Stringable coercion is under test.
return static fn (object $receiver, string $method, array $arguments): mixed => $receiver->$method(...$arguments);
