<?php

declare(strict_types=1);

namespace App\Http\Requests\Backup;

use App\Domains\Backup\Models\Backup;
use App\Http\Requests\Concerns\ResolvesTargetOwner;
use Illuminate\Foundation\Http\FormRequest;

class CreateBackupRequest extends FormRequest
{
    use ResolvesTargetOwner;

    public function authorize(): bool
    {
        return $this->user()?->can('create', Backup::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->targetOwnerRules('user_id', requiredForAdmin: false);
    }
}
