<?php

declare(strict_types=1);

namespace App\Domains\Security\ValueObjects;

final readonly class WafUriPrefix
{
    public string $value;

    public function __construct(string $value)
    {
        WafRuleValidator::assertValidUriPrefix($value);
        $this->value = $value;
    }

    public static function fromString(string $value): self
    {
        return new self($value);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
