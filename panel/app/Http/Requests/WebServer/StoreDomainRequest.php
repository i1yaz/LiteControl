<?php

declare(strict_types=1);

namespace App\Http\Requests\WebServer;

use App\Domains\WebServer\Models\Domain;
use App\Domains\WebServer\Rules\ValidPublicPath;
use App\Http\Requests\Concerns\ResolvesTargetOwner;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDomainRequest extends FormRequest
{
    use ResolvesTargetOwner;

    public function authorize(): bool
    {
        return $this->user()?->can('create', Domain::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge([
            'domain' => [
                'required',
                'string',
                'regex:/^(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,}$/',
                'unique:domains,domain',
            ],
            'php_version' => ['nullable', 'string', 'regex:/^\d{2}$/'],
            'type' => ['nullable', 'string', Rule::in(['primary', 'addon', 'subdomain'])],
            'public_path' => ['nullable', 'string', 'max:255', new ValidPublicPath],
            'ssl_enabled' => ['nullable', 'boolean'],
        ], $this->targetOwnerRules('user_id', requiredForAdmin: true));
    }
}
