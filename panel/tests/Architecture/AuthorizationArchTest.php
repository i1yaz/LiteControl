<?php

declare(strict_types=1);

use App\Domains\Backup\Models\Backup;
use App\Domains\Backup\Policies\BackupPolicy;
use App\Domains\Database\Models\Database;
use App\Domains\Database\Policies\DatabasePolicy;
use App\Domains\HostingPlans\Policies\PackagePolicy;
use App\Domains\Identity\Policies\UserPolicy;
use App\Domains\Mail\Models\MailDomain;
use App\Domains\Mail\Policies\MailDomainPolicy;
use App\Domains\Shared\Contracts\TenantOwned;
use App\Domains\Shared\Policies\OwnedResourcePolicy;
use App\Domains\SourceControl\Models\GitProvider;
use App\Domains\SourceControl\Policies\GitProviderPolicy;
use App\Domains\WebServer\Models\Domain;
use App\Domains\WebServer\Policies\DomainPolicy;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

uses(TestCase::class);

arch('policies for TenantOwned models extend OwnedResourcePolicy')
    ->expect([
        DomainPolicy::class,
        BackupPolicy::class,
        DatabasePolicy::class,
        GitProviderPolicy::class,
        MailDomainPolicy::class,
    ])
    ->toExtend(OwnedResourcePolicy::class);

arch('special policies remain explicit and do not extend OwnedResourcePolicy')
    ->expect([
        UserPolicy::class,
        PackagePolicy::class,
    ])
    ->not->toExtend(OwnedResourcePolicy::class);

it('ensures every TenantOwned model has an OwnedResourcePolicy and excludes user_id from fillable', function (): void {
    $tenantOwnedModels = [
        Domain::class,
        Backup::class,
        Database::class,
        GitProvider::class,
        MailDomain::class,
    ];

    foreach ($tenantOwnedModels as $modelClass) {
        expect(is_subclass_of($modelClass, TenantOwned::class))
            ->toBeTrue("{$modelClass} must implement TenantOwned.");

        $model = new $modelClass;
        expect($model->getFillable())
            ->not->toContain('user_id', "{$modelClass} must not include user_id in \$fillable.");

        $policy = Gate::getPolicyFor($modelClass);
        expect($policy)
            ->toBeInstanceOf(OwnedResourcePolicy::class, "Policy for {$modelClass} must extend OwnedResourcePolicy.");
    }
});

it('forbids direct isAdmin() calls in HTTP controllers outside the documented Phase 1B legacy allowlist', function (): void {
    /**
     * Explicit Phase 1B legacy allowlist.
     * Phase 1A migrated controllers (DomainController, DomainDeploymentController,
     * GitHubAppController, SourceControlController) and all newly created controllers
     * are strictly forbidden from calling isAdmin() directly.
     */
    $legacyAllowlist = [
        'Backup/BackupController.php',
        'Database/DatabaseController.php',
        'Deployment/DomainDeploymentHookController.php',
        'FileManager/FileManagerController.php',
        'Identity/UserController.php',
        'Mail/MailAccountController.php',
        'Mail/MailDkimController.php',
        'Mail/MailDomainController.php',
        'Mail/MailForwarderController.php',
        'Mail/MailSpamFilterController.php',
        'PhpRuntime/PhpController.php',
        'Security/SecurityController.php',
        'ServerOps/DashboardController.php',
        'WebServer/FtpController.php',
    ];

    $controllersDir = app_path('Http/Controllers');
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($controllersDir));
    $violations = [];

    foreach ($iterator as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $relativePath = str_replace('\\', '/', substr($file->getPathname(), strlen($controllersDir) + 1));

        if (in_array($relativePath, $legacyAllowlist, true)) {
            continue;
        }

        $contents = file_get_contents($file->getPathname());
        if ($contents !== false && preg_match('/->isAdmin\s*\(/', $contents) === 1) {
            $violations[] = $relativePath;
        }
    }

    expect($violations)->toBe([], 'Unexpected direct isAdmin() calls found in controllers: '.implode(', ', $violations));
});
