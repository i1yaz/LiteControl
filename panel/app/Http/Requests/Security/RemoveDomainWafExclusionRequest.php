<?php

declare(strict_types=1);

namespace App\Http\Requests\Security;

use App\Domains\WebServer\Models\Domain;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class RemoveDomainWafExclusionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $domain = $this->route('domain');

        return $domain instanceof Domain && Gate::allows('update', $domain);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'scope' => ['required', 'string', Rule::in(['uri', 'domain'])],
            'id' => ['required_if:scope,uri', 'nullable', 'string', 'max:64'],
            'rule_id' => ['required_if:scope,domain', 'nullable', 'integer'],
        ];
    }
}
