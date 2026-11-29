<?php

declare(strict_types=1);

use App\Domains\Backup\Models\Backup;
use App\Domains\Backup\Models\BackupSchedule;
use App\Domains\Backup\Policies\BackupPolicy;
use App\Domains\Backup\Policies\BackupSchedulePolicy;
use App\Domains\Database\Models\Database;
use App\Domains\Database\Models\DatabaseUser;
use App\Domains\Database\Policies\DatabasePolicy;
use App\Domains\Database\Policies\DatabaseUserPolicy;
use App\Domains\HostingPlans\Policies\PackagePolicy;
use App\Domains\Identity\Policies\AccountMemberPolicy;
use App\Domains\Identity\Policies\UserPolicy;
use App\Domains\Mail\Models\MailDomain;
use App\Domains\Mail\Policies\MailAccountPolicy;
use App\Domains\Mail\Policies\MailAliasPolicy;
use App\Domains\Mail\Policies\MailDkimKeyPolicy;
use App\Domains\Mail\Policies\MailDomainPolicy;
use App\Domains\Shared\Contracts\TenantOwned;
use App\Domains\Shared\Policies\OwnedResourcePolicy;
use App\Domains\SourceControl\Models\GitProvider;
use App\Domains\SourceControl\Policies\GitProviderPolicy;
use App\Domains\WebServer\Models\Domain;
use App\Domains\WebServer\Models\FtpAccount;
use App\Domains\WebServer\Policies\DomainPolicy;
use App\Domains\WebServer\Policies\FtpAccountPolicy;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

uses(TestCase::class);

arch('policies for TenantOwned models extend OwnedResourcePolicy')
    ->expect([
        DomainPolicy::class,
        FtpAccountPolicy::class,
        BackupPolicy::class,
        BackupSchedulePolicy::class,
        DatabasePolicy::class,
        DatabaseUserPolicy::class,
        GitProviderPolicy::class,
        MailDomainPolicy::class,
        MailAccountPolicy::class,
        MailAliasPolicy::class,
        MailDkimKeyPolicy::class,
    ])
    ->toExtend(OwnedResourcePolicy::class);

arch('special policies remain explicit and do not extend OwnedResourcePolicy')
    ->expect([
        UserPolicy::class,
        AccountMemberPolicy::class,
        PackagePolicy::class,
    ])
    ->not->toExtend(OwnedResourcePolicy::class);

it('ensures every TenantOwned model has an OwnedResourcePolicy and excludes user_id from fillable', function (): void {
    $tenantOwnedModels = [
        Domain::class,
        FtpAccount::class,
        Backup::class,
        BackupSchedule::class,
        Database::class,
        DatabaseUser::class,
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

it('forbids direct isAdmin(), isReseller(), and isTeamMember() calls in all HTTP controllers', function (): void {
    $controllersDir = app_path('Http/Controllers');
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($controllersDir));
    $violations = [];

    foreach ($iterator as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $relativePath = str_replace('\\', '/', substr($file->getPathname(), strlen($controllersDir) + 1));

        $contents = file_get_contents($file->getPathname());
        if ($contents !== false && preg_match('/->(isAdmin|isReseller|isTeamMember)\s*\(/', $contents) === 1) {
            $violations[] = $relativePath;
        }
    }

    expect($violations)->toBe([], 'Unexpected direct isAdmin()/isReseller()/isTeamMember() calls found in controllers: '.implode(', ', $violations));
});
