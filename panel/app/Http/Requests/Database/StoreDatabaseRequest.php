<?php

declare(strict_types=1);

namespace App\Http\Requests\Database;

use App\Domains\Database\Models\Database;
use App\Http\Requests\Concerns\ResolvesTargetOwner;
use Illuminate\Foundation\Http\FormRequest;

class StoreDatabaseRequest extends FormRequest
{
    use ResolvesTargetOwner;

    public function authorize(): bool
    {
        return $this->user()?->can('create', Database::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(
            [
                'db_name' => ['required', 'string', 'regex:/^[a-zA-Z0-9_]{1,64}$/'],
                'domain_id' => ['nullable', 'exists:domains,id'],
            ],
            $this->targetOwnerRules('user_id', requiredForAdmin: true),
        );
    }
}
