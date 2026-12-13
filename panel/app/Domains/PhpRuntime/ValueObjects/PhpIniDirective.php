<?php

declare(strict_types=1);

namespace App\Domains\PhpRuntime\ValueObjects;

use DateTimeZone;
use InvalidArgumentException;

final readonly class PhpIniDirective
{
    /**
     * Explicit allowlist of safe MultiPHP INI directives exposed to Basic Mode
     * and `lc-cli php ini-set`, mapped to their expected value format.
     *
     * Sensitive directives (`auto_prepend_file`, `auto_append_file`, `extension`,
     * `zend_extension`, `open_basedir`, `disable_functions`, `sendmail_path`, etc.)
     * are intentionally excluded.
     *
     * @var array<string, string>
     */
    public const ALLOWED_DIRECTIVES = [
        'memory_limit' => 'byte_size_or_unlimited',
        'upload_max_filesize' => 'byte_size',
        'post_max_size' => 'byte_size',
        'max_execution_time' => 'non_negative_int',
        'max_input_time' => 'int_or_unlimited',
        'max_input_vars' => 'positive_int',
        'max_file_uploads' => 'positive_int',
        'display_errors' => 'boolean',
        'log_errors' => 'boolean',
        'expose_php' => 'boolean',
        'file_uploads' => 'boolean',
        'allow_url_fopen' => 'boolean',
        'short_open_tag' => 'boolean',
        'date.timezone' => 'timezone',
        'session.gc_maxlifetime' => 'positive_int',
        'zlib.output_compression' => 'boolean',
        'opcache.enable' => 'boolean',
        'opcache.memory_consumption' => 'positive_int',
        'opcache.max_accelerated_files' => 'positive_int',
        'opcache.revalidate_freq' => 'non_negative_int',
    ];

    public const MAX_VALUE_LENGTH = 128;

    public string $key;

    public string $value;

    public function __construct(string $key, string $value)
    {
        $keyError = self::validationErrorForKey($key);
        if ($keyError !== null) {
            throw new InvalidArgumentException($keyError);
        }

        $valueError = self::validationErrorForValue($key, $value);
        if ($valueError !== null) {
            throw new InvalidArgumentException($valueError);
        }

        $this->key = $key;
        $this->value = $value;
    }

    /**
     * @return list<string>
     */
    public static function allowedKeys(): array
    {
        return array_keys(self::ALLOWED_DIRECTIVES);
    }

    public static function isAllowedKey(string $key): bool
    {
        return array_key_exists($key, self::ALLOWED_DIRECTIVES);
    }

    public static function validationErrorForKey(string $key): ?string
    {
        if (! self::isAllowedKey($key)) {
            return "PHP INI directive '{$key}' is not allowed.";
        }

        return null;
    }

    public static function validationErrorForValue(string $key, string $value): ?string
    {
        if (! self::isAllowedKey($key)) {
            return "PHP INI directive '{$key}' is not allowed.";
        }

        if ($value === '') {
            return "PHP INI directive '{$key}' value cannot be empty.";
        }

        if (strlen($value) > self::MAX_VALUE_LENGTH) {
            return "PHP INI directive '{$key}' value exceeds maximum length.";
        }

        // Reject ASCII control characters (\x00-\x1F, \x7F including \r, \n, \0), pipe (|), and backslash (\).
        if (preg_match('/[\x00-\x1F\x7F|\\\\]/', $value) === 1) {
            return "PHP INI directive '{$key}' contains forbidden control, pipe, or backslash characters.";
        }

        $format = self::ALLOWED_DIRECTIVES[$key];

        return match ($format) {
            'byte_size_or_unlimited' => preg_match('/^(?:-1|[0-9]+[KMGkmg]?)$/', $value) === 1
                ? null
                : "PHP INI directive '{$key}' must be a valid byte size (e.g. 256M, 1G) or -1.",
            'byte_size' => preg_match('/^[0-9]+[KMGkmg]?$/', $value) === 1
                ? null
                : "PHP INI directive '{$key}' must be a valid byte size (e.g. 64M, 128M).",
            'non_negative_int' => preg_match('/^[0-9]+$/', $value) === 1
                ? null
                : "PHP INI directive '{$key}' must be a non-negative integer.",
            'int_or_unlimited' => preg_match('/^(?:-1|[0-9]+)$/', $value) === 1
                ? null
                : "PHP INI directive '{$key}' must be a non-negative integer or -1.",
            'positive_int' => preg_match('/^[1-9][0-9]*$/', $value) === 1
                ? null
                : "PHP INI directive '{$key}' must be a positive integer.",
            'boolean' => preg_match('/^(?:On|Off|on|off|1|0)$/', $value) === 1
                ? null
                : "PHP INI directive '{$key}' must be On, Off, 1, or 0.",
            'timezone' => self::isValidTimezone($value)
                ? null
                : "PHP INI directive '{$key}' must be a valid IANA timezone (e.g. UTC, America/New_York).",
            default => "Unsupported directive format for '{$key}'.",
        };
    }

    private static function isValidTimezone(string $value): bool
    {
        if (preg_match('/^[A-Za-z0-9_\/+-]+$/', $value) !== 1) {
            return false;
        }

        return in_array($value, DateTimeZone::listIdentifiers(), true);
    }
}
