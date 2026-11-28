<?php

declare(strict_types=1);

namespace App\Domains\Security\ValueObjects;

final readonly class WafRuleId
{
    public int $value;

    public function __construct(int $value)
    {
        WafRuleValidator::assertValidRuleId($value);
        $this->value = $value;
    }

    public static function fromInt(int $value): self
    {
        return new self($value);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return (string) $this->value;
    }
}
