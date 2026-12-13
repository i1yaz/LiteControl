<?php

declare(strict_types=1);

namespace App\Http\Requests\PhpRuntime;

use App\Domains\PhpRuntime\ValueObjects\PhpIniDirective;
use App\Domains\PhpRuntime\ValueObjects\PhpVersion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdatePhpIniRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manage-php-runtime');
    }

    public function rules(): array
    {
        return [
            'version' => ['required', 'string', Rule::in(PhpVersion::SUPPORTED)],
            'directives' => ['required', 'array', 'min:1'],
            'directives.*' => ['nullable', 'string', 'max:'.PhpIniDirective::MAX_VALUE_LENGTH],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $directives = $this->input('directives');
                if (! is_array($directives)) {
                    return;
                }

                foreach ($directives as $key => $value) {
                    $keyStr = (string) $key;
                    $keyError = PhpIniDirective::validationErrorForKey($keyStr);
                    if ($keyError !== null) {
                        $validator->errors()->add("directives.{$keyStr}", $keyError);

                        continue;
                    }

                    if ($value === null || ! is_string($value)) {
                        continue;
                    }

                    $valueError = PhpIniDirective::validationErrorForValue($keyStr, $value);
                    if ($valueError !== null) {
                        $validator->errors()->add("directives.{$keyStr}", $valueError);
                    }
                }
            },
        ];
    }
}
