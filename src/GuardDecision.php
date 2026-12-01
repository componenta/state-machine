<?php
declare(strict_types=1);

namespace Componenta\StateMachine;

use Componenta\StateMachine\Internal\NonSerializable;

final readonly class GuardDecision
{
    use NonSerializable;

    private function __construct(public ?string $reason) {}

    public static function allow(): self
    {
        return new self(null);
    }

    public static function deny(string $reason): self
    {
        if ($reason === '') {
            throw new \InvalidArgumentException('A denial reason must not be empty.');
        }
        return new self($reason);
    }

    public function isAllowed(): bool
    {
        return $this->reason === null;
    }
}
