<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class SafeRelativePath implements ValidationRule
{
    public static function isValid(string $value): bool
    {
        if ($value === '') {
            return false;
        }

        if (str_contains($value, "\0") || str_contains($value, '\\')) {
            return false;
        }

        if (str_starts_with($value, '/') || str_ends_with($value, '/')) {
            return false;
        }

        foreach (explode('/', $value) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! self::isValid($value)) {
            $fail("The {$attribute} must be a safe relative path without leading/trailing slashes, backslashes, or traversal segments.");
        }
    }
}
