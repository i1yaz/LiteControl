<?php

declare(strict_types=1);

namespace App\Http\Requests\Security;

use App\Domains\Security\ValueObjects\WafRuleValidator;
use App\Domains\WebServer\Models\Domain;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

class AddDomainWafExclusionRequest extends FormRequest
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
            'rule_id' => ['required', 'integer'],
            'uri_prefix' => ['required_if:scope,uri', 'nullable', 'string', 'max:'.WafRuleValidator::MAX_URI_PREFIX_LENGTH],
            'reason' => ['nullable', 'string', 'max:'.WafRuleValidator::MAX_REASON_LENGTH],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                try {
                    WafRuleValidator::assertValidRuleId((int) $this->input('rule_id'));
                } catch (InvalidArgumentException $e) {
                    $validator->errors()->add('rule_id', $e->getMessage());
                }

                if ($this->input('scope') === 'uri') {
                    try {
                        WafRuleValidator::assertValidUriPrefix((string) $this->input('uri_prefix', ''));
                    } catch (InvalidArgumentException $e) {
                        $validator->errors()->add('uri_prefix', $e->getMessage());
                    }
                }

                try {
                    WafRuleValidator::assertValidReason($this->filled('reason') ? (string) $this->input('reason') : null);
                } catch (InvalidArgumentException $e) {
                    $validator->errors()->add('reason', $e->getMessage());
                }
            },
        ];
    }
}
