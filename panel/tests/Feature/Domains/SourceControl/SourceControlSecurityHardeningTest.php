<?php

declare(strict_types=1);

use App\Domains\Deployment\Models\DomainDeploymentConfig;
use App\Domains\Identity\Models\User;
use App\Domains\SourceControl\Actions\ResolveSourceCredentialsAction;
use App\Domains\SourceControl\Contracts\GitProviderDriverInterface;
use App\Domains\SourceControl\Enums\GitProviderStatus;
use App\Domains\SourceControl\Enums\SourceMode;
use App\Domains\SourceControl\Models\GitProvider;
use App\Domains\WebServer\Models\Domain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function makeHardeningProvider(User $owner, string $secret = 'whsec_hardening_secret'): GitProvider
{
    return GitProvider::forceCreate([
        'user_id' => $owner->id,
        'provider' => 'github_app',
        'label' => 'Hardening Test App',
        'base_url' => 'https://api.github.com',
        'external_app_id' => '112233',
        'external_app_slug' => 'lc-hardening-test',
        'external_account_login' => 'acme',
        'external_account_type' => 'Organization',
        'installation_id' => 777888,
        'repository_selection' => 'selected',
        'credentials' => [
            'pem' => 'dummy-pem',
            'client_id' => 'Iv1.hardening',
            'client_secret' => 'hardening-secret',
        ],
        'webhook_secret' => $secret,
        'configured_webhook_url' => 'https://panel.example.com/api/webhooks/git-providers/test',
        'status' => GitProviderStatus::Active,
    ]);
}

function makeHardeningConfig(User $owner, GitProvider $provider, string $repoFullName = 'acme/original-repo'): DomainDeploymentConfig
{
    $domain = Domain::forceCreate([
        'user_id' => $owner->id,
        'domain' => 'hardening-'.uniqid().'.test',
        'document_root' => '/home/test/public_html',
        'php_version' => '8.3',
    ]);

    return DomainDeploymentConfig::create([
        'domain_id' => $domain->id,
        'mode' => 'atomic',
        'source_mode' => SourceMode::Provider,
        'git_provider_id' => $provider->id,
        'remote_repo_id' => '9001',
        'remote_repo_full_name' => $repoFullName,
        'auto_deploy' => true,
        'branch' => 'main',
        'webhook_token' => 'legacy-'.uniqid(),
    ]);
}

function postSignedRepoRenameWebhook(TestCase $test, GitProvider $provider, string $fullName, string $secret = 'whsec_hardening_secret')
{
    $body = json_encode([
        'action' => 'renamed',
        'repository' => [
            'id' => 9001,
            'full_name' => $fullName,
        ],
    ], JSON_THROW_ON_ERROR);

    $signature = 'sha256='.hash_hmac('sha256', $body, $secret);

    return $test->call(
        'POST',
        "/api/webhooks/git-providers/{$provider->uuid}",
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GITHUB_EVENT' => 'repository',
            'HTTP_X_GITHUB_DELIVERY' => 'deliv-'.uniqid(),
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ],
        $body,
    );
}

it('ignores signed repository renamed webhook with invalid full_name, logs warning, and keeps config unchanged', function (string $invalidFullName) {
    Log::spy();

    $owner = User::factory()->create(['username' => 'u'.substr(md5(uniqid('', true)), 0, 10)]);
    $provider = makeHardeningProvider($owner);
    $config = makeHardeningConfig($owner, $provider, 'acme/original-repo');

    $response = postSignedRepoRenameWebhook($this, $provider, $invalidFullName);

    $response->assertOk()
        ->assertJsonPath('status', 'ignored')
        ->assertJsonPath('reason', 'invalid_repository_full_name');

    expect($config->fresh()->remote_repo_full_name)->toBe('acme/original-repo');

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'invalid repository.full_name')
            && ($context['provider_uuid'] ?? null) === $provider->uuid
            && ($context['repo_id'] ?? null) === '9001'
            && ($context['action'] ?? null) === 'renamed');
})->with([
    'git flag injection' => '--upload-pack=evil',
    'path traversal' => '../etc/passwd',
    'leading dash owner' => '-owner/repo',
    'dotdot repo' => 'owner/..',
    'url injection' => 'https://evil.com/a/b',
]);

it('updates remote_repo_full_name for valid repository renamed webhooks including dot-prefixed repo names', function (string $validFullName) {
    $owner = User::factory()->create(['username' => 'u'.substr(md5(uniqid('', true)), 0, 10)]);
    $provider = makeHardeningProvider($owner);
    $config = makeHardeningConfig($owner, $provider, 'acme/original-repo');

    $response = postSignedRepoRenameWebhook($this, $provider, $validFullName);

    $response->assertOk()
        ->assertJsonPath('status', 'processed')
        ->assertJsonPath('updated_configs', 1);

    expect($config->fresh()->remote_repo_full_name)->toBe($validFullName);
})->with([
    'standard rename' => 'acme/new-repo',
    'dot-prefixed repo' => 'acme/.github',
]);

it('rejects pre-existing poisoned remote_repo_full_name in ResolveSourceCredentialsAction', function (string $poisonedFullName) {
    $owner = User::factory()->create(['username' => 'u'.substr(md5(uniqid('', true)), 0, 10)]);
    $provider = makeHardeningProvider($owner);

    $driver = Mockery::mock(GitProviderDriverInterface::class);
    $driver->shouldNotReceive('mintInstallationToken');

    $action = new ResolveSourceCredentialsAction($driver);

    expect(fn () => $action->execute(
        provider: $provider,
        domainOwnerUserId: $owner->id,
        remoteRepoId: '9001',
        remoteRepoFullName: $poisonedFullName,
        branch: 'main',
        fetchDriver: 'shallow_git',
        commitSha: 'deadbeef',
    ))->toThrow(RuntimeException::class, 'valid owner/repo');
})->with([
    '--upload-pack=evil',
    '../etc/passwd',
    '-owner/repo',
    'owner/..',
    'https://evil.com/a/b',
]);

it('rate limits rapid requests to the git provider webhook endpoint with 429', function () {
    $owner = User::factory()->create(['username' => 'u'.substr(md5(uniqid('', true)), 0, 10)]);
    $provider = makeHardeningProvider($owner);

    RateLimiter::clear('git-provider-webhooks');

    $body = json_encode(['zen' => 'Keep it logically awesome.'], JSON_THROW_ON_ERROR);
    $signature = 'sha256='.hash_hmac('sha256', $body, 'whsec_hardening_secret');

    for ($i = 0; $i < 60; $i++) {
        $this->call(
            'POST',
            "/api/webhooks/git-providers/{$provider->uuid}",
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_GITHUB_EVENT' => 'ping',
                'HTTP_X_GITHUB_DELIVERY' => 'ping-'.$i,
                'HTTP_X_HUB_SIGNATURE_256' => $signature,
            ],
            $body,
        )->assertOk();
    }

    $this->call(
        'POST',
        "/api/webhooks/git-providers/{$provider->uuid}",
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GITHUB_EVENT' => 'ping',
            'HTTP_X_GITHUB_DELIVERY' => 'ping-61',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ],
        $body,
    )->assertStatus(429);
});
