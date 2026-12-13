<?php

declare(strict_types=1);

namespace App\Domains\WebServer\ValueObjects;

use InvalidArgumentException;

final readonly class PublicPath
{
    public ?string $value;

    private function __construct(?string $value)
    {
        $this->value = $value;
    }

    public static function fromNullable(?string $raw): self
    {
        if ($raw === null || $raw === '') {
            return new self(null);
        }

        // Reject ASCII control characters (including \r, \n, \0, \t, 0x00-0x1F, 0x7F)
        if (preg_match('/[\x00-\x1F\x7F]/', $raw) === 1) {
            throw new InvalidArgumentException('Public path must not contain control characters or newlines.');
        }

        // Reject backslashes and shell/sed metacharacters
        if (preg_match('/[\\\\|&`$;]/', $raw) === 1) {
            throw new InvalidArgumentException('Public path contains disallowed characters.');
        }

        // Reject leading slash (must be relative to public_html)
        if (str_starts_with($raw, '/')) {
            throw new InvalidArgumentException('Public path must be a relative path without a leading slash.');
        }

        // Strip trailing slashes only after rejecting leading slash and control chars
        $normalized = rtrim($raw, '/');
        if ($normalized === '') {
            return new self(null);
        }

        $segments = explode('/', $normalized);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new InvalidArgumentException('Public path must not contain empty, ".", or ".." segments.');
            }

            if (preg_match('/^[A-Za-z0-9._-]+$/', $segment) !== 1) {
                throw new InvalidArgumentException('Public path segments may only contain letters, numbers, dots, underscores, and hyphens.');
            }
        }

        return new self(implode('/', $segments));
    }

    public function value(): ?string
    {
        return $this->value;
    }

    /**
     * Build and verify that the resulting document root stays strictly inside
     * /home/<username>/<domain>/public_html.
     */
    public function resolveDocRoot(string $username, string $domain): string
    {
        $baseDocRoot = "/home/{$username}/{$domain}/public_html";
        $docRoot = $this->value !== null ? "{$baseDocRoot}/{$this->value}" : $baseDocRoot;

        if ($docRoot !== $baseDocRoot && ! str_starts_with($docRoot, $baseDocRoot.'/')) {
            throw new InvalidArgumentException('Resolved document root escapes the domain public_html directory.');
        }

        return $docRoot;
    }

    public function __toString(): string
    {
        return $this->value ?? '';
    }
}
