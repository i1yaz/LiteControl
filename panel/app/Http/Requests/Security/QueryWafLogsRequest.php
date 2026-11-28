<?php

declare(strict_types=1);

namespace App\Http\Requests\Security;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class QueryWafLogsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'domain' => ['nullable', 'string', 'max:253'],
            'client_ip' => ['nullable', 'string', 'max:64'],
            'rule_id' => ['nullable', 'integer', 'min:100000', 'max:999999'],
            'action' => ['nullable', 'string', Rule::in(['blocked', 'detected'])],
            'since' => ['nullable', 'string', 'max:64'],
            'until' => ['nullable', 'string', 'max:64'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'offset' => ['nullable', 'integer', 'min:0', 'max:10000'],
        ];
    }
}
