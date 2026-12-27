<?php

declare(strict_types=1);

namespace App\Http\Requests\Database;

use App\Domains\Database\Models\DatabaseUser;
use App\Http\Requests\Concerns\ResolvesTargetOwner;
use Illuminate\Foundation\Http\FormRequest;

class StoreDatabaseUserRequest extends FormRequest
{
    use ResolvesTargetOwner;

    public function authorize(): bool
    {
        return $this->user()?->can('create', DatabaseUser::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(
            [
                'username' => ['required', 'string', 'regex:/^[a-zA-Z0-9_]{1,32}$/'],
                'password' => ['required', 'string', 'min:8', 'not_regex:/\x00/'],
                'database_id' => ['nullable', 'integer'],
            ],
            $this->targetOwnerRules('user_id', requiredForAdmin: true),
        );
    }
}
