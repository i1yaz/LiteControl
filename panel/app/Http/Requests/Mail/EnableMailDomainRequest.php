<?php

declare(strict_types=1);

namespace App\Http\Requests\Mail;

use App\Domains\Mail\Models\MailDomain;
use App\Http\Requests\Concerns\ResolvesTargetOwner;
use Illuminate\Foundation\Http\FormRequest;

class EnableMailDomainRequest extends FormRequest
{
    use ResolvesTargetOwner;

    public function authorize(): bool
    {
        return $this->user()?->can('create', MailDomain::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(
            [
                'domain' => ['required', 'string', 'max:255'],
                'mail_subdomain' => ['nullable', 'string', 'max:63'],
                'use_shared_mail_host' => ['sometimes', 'boolean'],
                'admin_override' => ['sometimes', 'boolean'],
                'verify_dns_txt' => ['sometimes', 'boolean'],
                'default_quota_mb' => ['sometimes', 'integer', 'min:0'],
                'max_accounts' => ['sometimes', 'integer', 'min:0'],
                'outbound_hourly_limit' => ['sometimes', 'integer', 'min:1', 'max:'.MailDomain::ADMIN_MAX_OUTBOUND_HOURLY_LIMIT],
            ],
            $this->targetOwnerRules('owner_user_id', requiredForAdmin: false),
        );
    }
}
