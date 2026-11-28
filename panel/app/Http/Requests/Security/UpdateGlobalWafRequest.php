<?php

declare(strict_types=1);

namespace App\Http\Requests\Security;

use App\Domains\Security\ValueObjects\WafMode;
use App\Domains\Security\ValueObjects\WafRuleValidator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

class UpdateGlobalWafRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'mode' => ['required', 'string', Rule::in(WafMode::globalValues())],
            'paranoia_level' => ['required', 'integer', 'min:1', 'max:4'],
            'detection_paranoia_level' => ['required', 'integer', 'min:0', 'max:4'],
            'anomaly_inbound_threshold' => ['required', 'integer', 'min:1', 'max:100'],
            'anomaly_outbound_threshold' => ['required', 'integer', 'min:1', 'max:100'],
            'request_body_limit' => [
                'required',
                'integer',
                'min:'.WafRuleValidator::MIN_REQUEST_BODY_LIMIT,
                'max:'.WafRuleValidator::MAX_REQUEST_BODY_LIMIT,
            ],
            'request_body_no_files_limit' => [
                'required',
                'integer',
                'min:'.WafRuleValidator::MIN_REQUEST_BODY_NO_FILES_LIMIT,
                'max:'.WafRuleValidator::MAX_REQUEST_BODY_NO_FILES_LIMIT,
            ],
            'response_inspection_enabled' => ['required', 'boolean'],
            'global_disabled_rule_ids' => ['nullable', 'array', 'max:200'],
            'global_disabled_rule_ids.*' => ['integer'],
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
                    WafRuleValidator::assertValidDetectionParanoiaLevel(
                        (int) $this->input('paranoia_level'),
                        (int) $this->input('detection_paranoia_level'),
                    );
                } catch (InvalidArgumentException $e) {
                    $validator->errors()->add('detection_paranoia_level', $e->getMessage());
                }

                try {
                    WafRuleValidator::assertValidBodyLimits(
                        (int) $this->input('request_body_limit'),
                        (int) $this->input('request_body_no_files_limit'),
                    );
                } catch (InvalidArgumentException $e) {
                    $validator->errors()->add('request_body_no_files_limit', $e->getMessage());
                }

                foreach ((array) $this->input('global_disabled_rule_ids', []) as $index => $ruleId) {
                    try {
                        WafRuleValidator::assertValidRuleId((int) $ruleId);
                    } catch (InvalidArgumentException $e) {
                        $validator->errors()->add("global_disabled_rule_ids.{$index}", $e->getMessage());
                    }
                }
            },
        ];
    }
}
