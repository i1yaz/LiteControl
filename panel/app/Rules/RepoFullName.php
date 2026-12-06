<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class RepoFullName implements ValidationRule
{
    public const PATTERN = '/^[a-zA-Z0-9][a-zA-Z0-9._-]*\/(?!\.\.?$)[a-zA-Z0-9._][a-zA-Z0-9._-]*$/';

    public static function isValid(string $value): bool
    {
        if ($value === '' || strlen($value) > 255) {
            return false;
        }

        return preg_match(self::PATTERN, $value) === 1;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! self::isValid($value)) {
            $fail("The {$attribute} must be a valid owner/repository identifier.");
        }
    }
}
