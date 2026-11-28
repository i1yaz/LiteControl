<?php

declare(strict_types=1);

namespace App\Http\Requests\Security;

use App\Domains\Security\Models\WafGlobalSetting;
use App\Domains\Security\ValueObjects\WafMode;
use App\Domains\Security\ValueObjects\WafRuleValidator;
use App\Domains\WebServer\Models\Domain;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

class UpdateDomainWafRequest extends FormRequest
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
            'mode' => ['required', 'string', Rule::in(WafMode::domainValues())],
            'disabled_rule_ids' => ['nullable', 'array', 'max:200'],
            'disabled_rule_ids.*' => ['integer'],
            'uri_rule_exclusions' => ['nullable', 'array', 'max:200'],
            'uri_rule_exclusions.*.id' => ['nullable', 'string', 'max:64'],
            'uri_rule_exclusions.*.uri_prefix' => ['required', 'string', 'max:'.WafRuleValidator::MAX_URI_PREFIX_LENGTH],
            'uri_rule_exclusions.*.rule_id' => ['required', 'integer'],
            'uri_rule_exclusions.*.reason' => ['nullable', 'string', 'max:'.WafRuleValidator::MAX_REASON_LENGTH],
            'allow_htaccess_override' => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $globalSetting = WafGlobalSetting::current();
                $serverMode = $globalSetting->mode instanceof WafMode
                    ? $globalSetting->mode
                    : WafMode::from((string) $globalSetting->mode);

                try {
                    WafMode::from((string) $this->input('mode'))->resolveEffective($serverMode);
                } catch (InvalidArgumentException $e) {
                    $validator->errors()->add('mode', $e->getMessage());
                }

                foreach ((array) $this->input('disabled_rule_ids', []) as $index => $ruleId) {
                    try {
                        WafRuleValidator::assertValidRuleId((int) $ruleId);
                    } catch (InvalidArgumentException $e) {
                        $validator->errors()->add("disabled_rule_ids.{$index}", $e->getMessage());
                    }
                }

                foreach ((array) $this->input('uri_rule_exclusions', []) as $index => $item) {
                    try {
                        WafRuleValidator::assertValidUriPrefix((string) ($item['uri_prefix'] ?? ''));
                    } catch (InvalidArgumentException $e) {
                        $validator->errors()->add("uri_rule_exclusions.{$index}.uri_prefix", $e->getMessage());
                    }

                    try {
                        WafRuleValidator::assertValidRuleId((int) ($item['rule_id'] ?? 0));
                    } catch (InvalidArgumentException $e) {
                        $validator->errors()->add("uri_rule_exclusions.{$index}.rule_id", $e->getMessage());
                    }

                    try {
                        WafRuleValidator::assertValidReason(isset($item['reason']) ? (string) $item['reason'] : null);
                    } catch (InvalidArgumentException $e) {
                        $validator->errors()->add("uri_rule_exclusions.{$index}.reason", $e->getMessage());
                    }
                }
            },
        ];
    }
}
