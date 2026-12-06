<?php

declare(strict_types=1);

namespace App\Http\Requests\Deployment;

use App\Rules\SafeGitRepoUrl;
use App\Rules\SafeRelativePath;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateDeploymentConfigRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'mode' => ['required', Rule::in(['simple', 'atomic'])],
            'preset' => ['required', Rule::in(['laravel', 'wordpress', 'nextjs', 'nodejs', 'static', 'custom'])],
            'repo_provider' => ['nullable', Rule::in(['github', 'gitlab', 'bitbucket', 'custom'])],
            'repo_url' => ['nullable', 'string', 'max:500', new SafeGitRepoUrl],
            'branch' => ['required', 'string', 'max:120'],
            'fetch_driver' => ['required', Rule::in(['shallow_git', 'provider_tarball'])],
            'web_subpath' => ['nullable', 'string', 'max:120', new SafeRelativePath],
            'php_version' => ['nullable', 'string', 'max:16'],
            'keep_releases' => ['required', 'integer', 'min:1', 'max:20'],
            'shared_dirs' => ['nullable', 'array'],
            'shared_dirs.*' => ['string', 'max:255', new SafeRelativePath],
            'shared_files' => ['nullable', 'array'],
            'shared_files.*' => ['string', 'max:255', new SafeRelativePath],
            'install_script' => ['sometimes', 'nullable', 'string', 'max:65535'],
            'health_check_enabled' => ['required', 'boolean'],
            'health_check_path' => ['required', 'string', 'max:255', 'regex:/^\/(?!\/)[^\s@\\\\\x00-\x1f\x7f]*$/'],
            'auto_rollback' => ['required', 'boolean'],
            'api_token' => ['nullable', 'string', 'max:500'],
            'webhook_secret' => ['nullable', 'string', 'max:255'],
            'deploy_key_public' => ['nullable', 'string', 'max:2000'],
            'deploy_key_private' => ['nullable', 'string', 'max:8000'],
        ];
    }
}
