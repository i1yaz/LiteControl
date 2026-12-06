<?php

declare(strict_types=1);

use App\Domains\Deployment\Actions\BuildDeploymentPayloadAction;
use App\Domains\Deployment\Contracts\DeploymentDriverInterface;
use App\Domains\Deployment\Jobs\RunAtomicDeploymentJob;
use App\Domains\Deployment\Models\DomainDeployment;
use App\Domains\Deployment\Models\DomainDeploymentConfig;
use App\Domains\HostingPlans\Models\Package;
use App\Domains\Identity\Acl\Enums\TeamRole;
use App\Domains\Identity\Models\AccountMember;
use App\Domains\Identity\Models\User;
use App\Domains\SourceControl\Enums\SourceMode;
use App\Domains\WebServer\Models\Domain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

uses(Tests\TestCase::class, RefreshDatabase::class);

function makeAtomicDeployContext(): array
{
    $package = Package::create([
        'name' => 'Pro Plan',
        'features' => ['domains' => true, 'atomic_deployment' => true],
    ]);

    $owner = User::factory()->create([
        'username' => 'secowner',
        'role' => 'user',
        'status' => 'active',
        'package_id' => $package->id,
    ]);

    $domain = Domain::forceCreate([
        'user_id' => $owner->id,
        'domain' => 'sec-deploy.example.com',
        'document_root' => '/home/secowner/sec-deploy.example.com/public_html',
        'php_version' => '8.3',
    ]);

    return [$owner, $domain];
}

function validDeployConfigPayload(array $overrides = []): array
{
    return array_merge([
        'mode' => 'atomic',
        'preset' => 'laravel',
        'repo_provider' => 'github',
        'repo_url' => 'https://github.com/org/repo',
        'branch' => 'main',
        'fetch_driver' => 'provider_tarball',
        'web_subpath' => 'public',
        'php_version' => '83',
        'keep_releases' => 5,
        'shared_dirs' => ['storage/logs'],
        'shared_files' => ['.env'],
        'health_check_enabled' => true,
        'health_check_path' => '/up',
        'auto_rollback' => true,
    ], $overrides);
}

it('rejects malicious repo_url, health_check_path, web_subpath, shared_dirs, and shared_files with 422', function (array $overrides, string $errorKey) {
    [$owner, $domain] = makeAtomicDeployContext();

    $response = $this->actingAs($owner)
        ->putJson("/domains/{$domain->id}/deploy/config", validDeployConfigPayload($overrides));

    $response->assertStatus(422)
        ->assertJsonValidationErrors([$errorKey]);
})->with([
    'loopback repo_url' => [['repo_url' => 'http://127.0.0.1:8080/secret'], 'repo_url'],
    'metadata repo_url' => [['repo_url' => 'http://169.254.169.254/latest/meta-data/'], 'repo_url'],
    'userinfo repo_url' => [['repo_url' => 'https://user:pass@github.com/org/repo'], 'repo_url'],
    'at-prefixed health_check_path' => [['health_check_path' => '@evil.example.com/canary'], 'health_check_path'],
    'protocol-relative health_check_path' => [['health_check_path' => '//evil.example.com/canary'], 'health_check_path'],
    'full-url health_check_path' => [['health_check_path' => 'http://evil.example.com'], 'health_check_path'],
    'traversal web_subpath' => [['web_subpath' => '../../tmp/lc_poc_canary'], 'web_subpath'],
    'traversal shared_dirs' => [['shared_dirs' => ['../../tmp/lc_poc_shared']], 'shared_dirs.0'],
    'absolute shared_files' => [['shared_files' => ['/etc/passwd']], 'shared_files.0'],
]);

it('accepts valid deployment configuration payloads', function () {
    Process::fake();
    [$owner, $domain] = makeAtomicDeployContext();

    $response = $this->actingAs($owner)
        ->put("/domains/{$domain->id}/deploy/config", validDeployConfigPayload());

    $response->assertRedirect();
    $response->assertSessionHasNoErrors();

    $config = DomainDeploymentConfig::where('domain_id', $domain->id)->firstOrFail();
    expect($config->repo_url)->toBe('https://github.com/org/repo');
    expect($config->health_check_path)->toBe('/up');
    expect($config->web_subpath)->toBe('public');
    expect($config->shared_dirs)->toBe(['storage/logs']);
    expect($config->shared_files)->toBe(['.env']);
});

it('rejects disallowed repo_url in BuildDeploymentPayloadAction even for pre-existing DB rows', function () {
    [$owner, $domain] = makeAtomicDeployContext();

    $config = DomainDeploymentConfig::create([
        'domain_id' => $domain->id,
        'mode' => 'atomic',
        'preset' => 'laravel',
        'repo_provider' => 'custom',
        'repo_url' => 'http://169.254.169.254/latest/meta-data/',
        'branch' => 'main',
        'fetch_driver' => 'provider_tarball',
        'webhook_token' => 'tok-ssrf',
        'health_check_path' => '/up',
    ]);

    $deployment = DomainDeployment::create([
        'domain_id' => $domain->id,
        'release_id' => '20261206_010000',
        'trigger_type' => 'manual',
        'status' => 'queued',
    ]);

    $tempHome = sys_get_temp_dir().DIRECTORY_SEPARATOR.'lc_sec_test_'.uniqid();

    try {
        expect(fn () => (new BuildDeploymentPayloadAction)->execute($config, $deployment, $tempHome))
            ->toThrow(InvalidArgumentException::class);
    } finally {
        File::deleteDirectory($tempHome);
    }
});

it('restricts deployment log endpoint to users with deploy permission', function () {
    [$owner, $domain] = makeAtomicDeployContext();

    $deployment = DomainDeployment::create([
        'domain_id' => $domain->id,
        'release_id' => '20261206_020000',
        'trigger_type' => 'manual',
        'status' => 'active',
    ]);

    $nonDeployerUser = User::factory()->create([
        'username' => 'viewonly',
        'role' => 'team_member',
        'status' => 'active',
    ]);
    AccountMember::forceCreate([
        'account_owner_id' => $owner->id,
        'member_user_id' => $nonDeployerUser->id,
        'role' => TeamRole::Database,
        'status' => 'active',
    ]);

    $deployerUser = User::factory()->create([
        'username' => 'deployer',
        'role' => 'team_member',
        'status' => 'active',
    ]);
    AccountMember::forceCreate([
        'account_owner_id' => $owner->id,
        'member_user_id' => $deployerUser->id,
        'role' => TeamRole::Web,
        'status' => 'active',
    ]);

    $this->actingAs($nonDeployerUser)
        ->getJson("/domains/{$domain->id}/deploy/logs/{$deployment->id}")
        ->assertForbidden();

    $this->actingAs($deployerUser)
        ->getJson("/domains/{$domain->id}/deploy/logs/{$deployment->id}")
        ->assertOk();
});

it('redacts api_token, bearer tokens, and URL credentials in manual-mode deployment logs', function () {
    [$owner, $domain] = makeAtomicDeployContext();

    $secretToken = 'ghp_manual_super_secret_token_987654';
    $config = DomainDeploymentConfig::create([
        'domain_id' => $domain->id,
        'source_mode' => SourceMode::Manual,
        'mode' => 'atomic',
        'preset' => 'laravel',
        'repo_provider' => 'github',
        'repo_url' => 'https://github.com/org/repo',
        'branch' => 'main',
        'fetch_driver' => 'provider_tarball',
        'api_token_encrypted' => $secretToken,
        'webhook_token' => 'tok-redact',
        'health_check_path' => '/up',
    ]);

    $deployment = DomainDeployment::create([
        'domain_id' => $domain->id,
        'release_id' => '20261206_030000_redact',
        'trigger_type' => 'manual',
        'status' => 'queued',
    ]);

    $fakeDriver = new class($secretToken) implements DeploymentDriverInterface
    {
        public function __construct(private readonly string $token) {}

        public function runAtomicDeploy(
            string $specPath,
            string $cancelFlagPath,
            \Closure $onOutput,
            ?string $stdinFetchPayload = null,
        ): array {
            $onOutput('err', "Fetching with token {$this->token}\n");
            $onOutput('err', "Header: Authorization: Bearer another_bearer_secret_123\n");
            $onOutput('err', "Remote: https://alice:s3cr3tpass@github.com/org/repo.git\n");

            return [
                'exit_code' => 0,
                'output' => json_encode(['status' => 'active', 'commit_sha' => 'abc1234']),
                'error_output' => '',
                'cancelled' => false,
            ];
        }
    };

    $job = new RunAtomicDeploymentJob($config, $deployment);
    $job->handle(new BuildDeploymentPayloadAction, null, $fakeDriver);

    $deployment->refresh();
    expect($deployment->status)->toBe('active');
    expect($deployment->log_path)->not->toBeNull();

    $logContent = File::get($deployment->log_path);
    expect($logContent)->not->toContain($secretToken);
    expect($logContent)->not->toContain('another_bearer_secret_123');
    expect($logContent)->not->toContain('s3cr3tpass');
    expect($logContent)->toContain('[REDACTED]');

    File::delete($deployment->log_path);
});
