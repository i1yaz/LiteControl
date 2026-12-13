<?php

declare(strict_types=1);

namespace App\Http\Requests\ServerOps;

use App\Rules\AllowedIpList;
use Illuminate\Foundation\Http\FormRequest;

class EnableWebAdminRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'allowed_ips' => ['nullable', 'string', 'max:500', new AllowedIpList],
        ];
    }

    public function normalizedAllowedIps(): string
    {
        return AllowedIpList::normalize($this->validated('allowed_ips'));
    }
}
