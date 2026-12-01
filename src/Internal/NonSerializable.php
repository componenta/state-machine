<?php
declare(strict_types=1);

namespace Componenta\StateMachine\Internal;

/** @internal */
trait NonSerializable
{
    /** @return array<string, mixed> */
    final public function __serialize(): array
    {
        throw new \LogicException('Native serialization is not supported.');
    }

    /** @param array<array-key, mixed> $data */
    final public function __unserialize(array $data): void
    {
        throw new \LogicException('Native deserialization is not supported.');
    }
}
