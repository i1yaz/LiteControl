<?php

declare(strict_types=1);

namespace App\Domains\Security\ValueObjects;

use InvalidArgumentException;

enum WafMode: string
{
    case Off = 'off';
    case DetectionOnly = 'detection_only';
    case On = 'on';
    case Inherit = 'inherit';

    /**
     * Strictness rank for non-inherit modes: off (0) < detection_only (1) < on (2).
     */
    public function strictnessRank(): int
    {
        return match ($this) {
            self::Off => 0,
            self::DetectionOnly => 1,
            self::On => 2,
            self::Inherit => throw new InvalidArgumentException('Inherit mode does not have an absolute strictness rank.'),
        };
    }

    /**
     * Resolve effective domain mode and enforce that domain mode never exceeds server mode.
     */
    public function resolveEffective(self $serverMode): self
    {
        if ($serverMode === self::Inherit) {
            throw new InvalidArgumentException('Global server WAF mode cannot be inherit.');
        }

        if ($this === self::Inherit) {
            return $serverMode;
        }

        if ($this->strictnessRank() > $serverMode->strictnessRank()) {
            throw new InvalidArgumentException(
                "Domain WAF mode '{$this->value}' cannot exceed global server mode '{$serverMode->value}'."
            );
        }

        return $this;
    }

    /**
     * @return list<string>
     */
    public static function globalValues(): array
    {
        return [self::Off->value, self::DetectionOnly->value, self::On->value];
    }

    /**
     * @return list<string>
     */
    public static function domainValues(): array
    {
        return [self::Inherit->value, self::Off->value, self::DetectionOnly->value, self::On->value];
    }
}
