<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class SafeGitRepoUrl implements ValidationRule
{
    /**
     * @var list<string>
     */
    public const ALLOWED_HOSTS = [
        'github.com',
        'gitlab.com',
        'bitbucket.org',
    ];

    public static function isValid(string $value): bool
    {
        $trimmed = trim($value);
        if ($trimmed === '' || preg_match('/[\s\x00-\x1f\x7f]/', $trimmed) === 1) {
            return false;
        }

        // Allow strict SSH Git remotes on allowlisted hosts: git@host:owner/repo(.git)?
        if (preg_match('#^git@([a-zA-Z0-9.-]+):([a-zA-Z0-9._/-]+?)(?:\.git)?$#', $trimmed, $matches) === 1) {
            $host = strtolower($matches[1]);
            $path = trim($matches[2], '/');

            return in_array($host, self::ALLOWED_HOSTS, true)
                && self::isValidRepoPath($path);
        }

        $parsed = parse_url($trimmed);
        if (! is_array($parsed)) {
            return false;
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        if ($scheme !== 'https') {
            return false;
        }

        // Reject embedded userinfo (user:pass@host)
        if (isset($parsed['user']) || isset($parsed['pass'])) {
            return false;
        }

        $host = strtolower((string) ($parsed['host'] ?? ''));
        if (! in_array($host, self::ALLOWED_HOSTS, true)) {
            return false;
        }

        $path = trim((string) ($parsed['path'] ?? ''), '/');
        if (str_ends_with($path, '.git')) {
            $path = substr($path, 0, -4);
        }

        return self::isValidRepoPath($path);
    }

    private static function isValidRepoPath(string $path): bool
    {
        if ($path === '' || ! str_contains($path, '/')) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! self::isValid($value)) {
            $fail("The {$attribute} must be a valid HTTPS or SSH Git URL for a supported provider (github.com, gitlab.com, bitbucket.org) without embedded credentials.");
        }
    }
}
