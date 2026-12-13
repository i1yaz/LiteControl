<?php

declare(strict_types=1);

namespace App\Http\Requests\Security;

use Illuminate\Foundation\Http\FormRequest;

class StoreUfwRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            'port' => ['required', 'integer', 'min:1', 'max:65535'],
            'protocol' => ['required', 'string', 'in:tcp,udp'],
            'action' => ['required', 'string', 'in:allow,deny'],
            'source_ip' => [
                'nullable',
                'string',
                'max:45',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value === null || $value === '') {
                        return;
                    }

                    if (! is_string($value) || ! self::isValidIpOrCidr($value)) {
                        $fail("The {$attribute} must be a valid IPv4/IPv6 address or CIDR block.");
                    }
                },
            ],
        ];
    }

    public static function isValidIpOrCidr(string $value): bool
    {
        if ($value === '' || preg_match('/[\s\x00-\x1f\x7f]/', $value) || str_starts_with($value, '-')) {
            return false;
        }

        if (str_contains($value, '/')) {
            $parts = explode('/', $value);
            if (count($parts) !== 2) {
                return false;
            }

            [$ip, $prefix] = $parts;
            if (! preg_match('/^(0|[1-9][0-9]*)$/', $prefix)) {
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

        return filter_var($value, FILTER_VALIDATE_IP) !== false;
    }
}
