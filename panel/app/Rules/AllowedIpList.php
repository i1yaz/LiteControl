<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;

class AllowedIpList implements ValidationRule
{
    /**
     * Validate and normalize a comma-separated list of IPv4, IPv6, or CIDR entries.
     *
     * @throws InvalidArgumentException when the input contains control characters or malformed entries.
     */
    public static function normalize(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        // Reject newlines, carriage returns, NUL bytes, and all ASCII control characters immediately.
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException('The allowed IPs list must not contain newlines or control characters.');
        }

        $trimmed = trim($value, ' ');
        if ($trimmed === '') {
            return '';
        }

        $tokens = explode(',', $trimmed);
        $normalized = [];

        foreach ($tokens as $rawToken) {
            $token = trim($rawToken, ' ');
            if ($token === '' || ! self::isValidIpOrCidr($token)) {
                throw new InvalidArgumentException("Invalid IP or CIDR entry '{$token}' in allowed IPs.");
            }
            $normalized[] = $token;
        }

        return implode(',', $normalized);
    }

    public static function isValid(?string $value): bool
    {
        try {
            self::normalize($value);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public static function isValidIpOrCidr(string $token): bool
    {
        if ($token === '' || str_starts_with($token, '-') || preg_match('/\s/', $token) === 1) {
            return false;
        }

        if (str_contains($token, '/')) {
            if (substr_count($token, '/') !== 1) {
                return false;
            }

            [$ip, $prefix] = explode('/', $token, 2);

            // Strict non-negative integer prefix without leading zeros (except "0").
            if (preg_match('/^(0|[1-9][0-9]*)$/', $prefix) !== 1) {
                return false;
            }

            $prefixInt = (int) $prefix;

            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                return $prefixInt >= 0 && $prefixInt <= 32;
            }

            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                return $prefixInt >= 0 && $prefixInt <= 128;
            }

            return false;
        }

        return filter_var($token, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            || filter_var($token, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_string($value)) {
            $fail("The {$attribute} must be a valid comma-separated list of IP addresses or CIDR ranges.");

            return;
        }

        try {
            self::normalize($value);
        } catch (InvalidArgumentException $e) {
            $fail($e->getMessage());
        }
    }
}
