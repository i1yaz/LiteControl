<?php

declare(strict_types=1);

namespace App\Domains\WebServer\Rules;

use App\Domains\WebServer\ValueObjects\PublicPath;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;

final class ValidPublicPath implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_string($value)) {
            $fail('The :attribute must be a valid relative path string.');

            return;
        }

        try {
            PublicPath::fromNullable($value);
        } catch (InvalidArgumentException $e) {
            $fail($e->getMessage());
        }
    }
}
