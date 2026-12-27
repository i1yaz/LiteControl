<?php

use App\Http\Controllers\Backup\BackupController;
use App\Http\Controllers\Database\DatabaseController;
use App\Http\Controllers\Deployment\DomainDeploymentController;
use App\Http\Controllers\Deployment\DomainDeploymentEnvController;
use App\Http\Controllers\Deployment\DomainDeploymentHookController;
use App\Http\Controllers\Dns\PdnsAutoprimaryController;
use App\Http\Controllers\Dns\PdnsConfigController;
use App\Http\Controllers\Dns\PdnsRecordController;
use App\Http\Controllers\Dns\PdnsTemplateController;
use App\Http\Controllers\Dns\PdnsZoneController;
use App\Http\Controllers\Dns\PdnsZoneModeController;
use App\Http\Controllers\FileManager\FileManagerController;
use App\Http\Controllers\HostingPlans\PackageController;
use App\Http\Controllers\Identity\AccountMemberController;
use App\Http\Controllers\Identity\AuthController;
use App\Http\Controllers\Identity\ResellerController;
use App\Http\Controllers\Identity\UserController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\Mail\MailAccountController;
use App\Http\Controllers\Mail\MailDkimController;
use App\Http\Controllers\Mail\MailDomainController;
use App\Http\Controllers\Mail\MailForwarderController;
use App\Http\Controllers\Mail\MailSpamFilterController;
use App\Http\Controllers\PanelConfig\ConfigurationController;
use App\Http\Controllers\PanelConfig\ThemeController;
use App\Http\Controllers\PhpRuntime\PhpController;
use App\Http\Controllers\Security\DomainWafController;
use App\Http\Controllers\Security\SecurityController;
use App\Http\Controllers\Security\WafController;
use App\Http\Controllers\ServerOps\DashboardController;
use App\Http\Controllers\ServerOps\ModuleController;
use App\Http\Controllers\ServerOps\ServerController;
use App\Http\Controllers\SourceControl\GitHubAppController;
use App\Http\Controllers\SourceControl\SourceControlController;
use App\Http\Controllers\WebServer\DomainController;
use App\Http\Controllers\WebServer\FtpController;
use Illuminate\Support\Facades\Route;

Route::post('/theme/switch', [ThemeController::class, 'switch'])->name('theme.switch');
Route::post('/locale', [LocaleController::class, 'update'])->name('locale.update');
Route::get('/settings/source-control/github/callback', [GitHubAppController::class, 'callback'])
    ->middleware('active')
    ->name('source-control.github.callback');

Route::get('/', function () {
    return auth()->check() ? redirect()->route('dashboard') : redirect()->route('login');
});

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'create'])->name('login');
    Route::post('/login', [AuthController::class, 'store'])->middleware('throttle:10,1')->name('login.store');
    Route::get('/two-factor-challenge', [AuthController::class, 'twoFactorChallenge'])->name('two-factor.login');
    Route::post('/two-factor-challenge', [AuthController::class, 'verifyTwoFactorChallenge'])->middleware('throttle:5,1')->name('two-factor.login.store');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'destroy'])->name('logout');

    // Impersonation revert (kept accessible even if impersonated account is suspended)
    Route::post('/impersonation/revert', [UserController::class, 'revertImpersonation'])->name('impersonation.revert');
});

Route::middleware(['auth', 'active'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // Domains & Subdomains
    Route::get('/domains', [DomainController::class, 'index'])->middleware(['can:viewAny,App\Domains\WebServer\Models\Domain', 'feature:domains'])->name('domains.index');
    Route::post('/domains', [DomainController::class, 'store'])->middleware(['can:create,App\Domains\WebServer\Models\Domain', 'feature:domains'])->name('domains.store');
    Route::get('/domains/{domain}/manage', [DomainController::class, 'manage'])->middleware(['can:view,domain', 'feature:domains,domain'])->name('domains.manage');
    Route::put('/domains/{domain}', [DomainController::class, 'update'])->middleware(['can:update,domain', 'feature:domains,domain'])->name('domains.update');
    Route::delete('/domains/{domain}', [DomainController::class, 'destroy'])->middleware(['can:delete,domain', 'feature:domains,domain'])->name('domains.destroy');
    Route::post('/domains/{domain}/suspend', [DomainController::class, 'suspend'])->middleware(['can:update,domain', 'feature:domains,domain'])->name('domains.suspend');
    Route::post('/domains/{domain}/unsuspend', [DomainController::class, 'unsuspend'])->middleware(['can:update,domain', 'feature:domains,domain'])->name('domains.unsuspend');
    Route::post('/domains/{domain}/php', [DomainController::class, 'switchPhp'])->middleware(['can:update,domain', 'feature:php_settings,domain'])->name('domains.php');
    Route::post('/domains/{domain}/aliases', [DomainController::class, 'storeAlias'])->middleware(['can:update,domain', 'feature:domains,domain'])->name('domains.aliases.store');
    Route::delete('/domains/{domain}/aliases/{alias}', [DomainController::class, 'destroyAlias'])->middleware(['can:update,domain', 'feature:domains,domain'])->scopeBindings()->name('domains.aliases.destroy');
    Route::get('/domains/{domain}/logs', [DomainController::class, 'logs'])->middleware(['can:view,domain', 'feature:domains,domain'])->name('domains.logs');
    Route::get('/domains/{domain}/vhost-conf', [DomainController::class, 'vhostConf'])->middleware(['can:manageVhostConf,domain', 'feature:domains,domain'])->name('domains.vhost-conf');
    Route::post('/domains/{domain}/vhost-conf', [DomainController::class, 'saveVhostConf'])->middleware(['can:manageVhostConf,domain', 'feature:domains,domain'])->name('domains.vhost-conf.save');
    Route::get('/domains/{domain}/htaccess', [DomainController::class, 'getHtaccess'])->middleware(['can:view,domain', 'feature:domains,domain'])->name('domains.htaccess.get');
    Route::post('/domains/{domain}/htaccess', [DomainController::class, 'saveHtaccess'])->middleware(['can:update,domain', 'feature:domains,domain'])->name('domains.htaccess.save');
    Route::middleware('module:ftp')->group(function () {
        Route::post('/domains/{domain}/ftp', [DomainController::class, 'storeFtp'])->middleware(['can:update,domain', 'feature:ftp,domain'])->name('domains.ftp.store');
        Route::delete('/domains/{domain}/ftp/{ftpAccount}', [DomainController::class, 'destroyFtp'])->middleware(['can:update,domain', 'feature:ftp,domain'])->scopeBindings()->name('domains.ftp.destroy');
    });
    Route::post('/domains/{domain}/fix-permissions', [DomainController::class, 'fixPermissions'])->middleware(['can:update,domain', 'feature:domains,domain'])->name('domains.fix-permissions');
    Route::post('/domains/{domain}/open-basedir', [DomainController::class, 'toggleOpenBasedir'])->middleware(['can:update,domain', 'feature:domains,domain'])->name('domains.open-basedir');
    Route::get('/subdomains', [DomainController::class, 'subdomains'])->middleware(['can:viewAny,App\Domains\WebServer\Models\Domain', 'feature:domains'])->name('subdomains.index');
    Route::post('/subdomains', [DomainController::class, 'storeSubdomain'])->middleware(['can:create,App\Domains\WebServer\Models\Domain', 'feature:domains'])->name('subdomains.store');

    // Domain Zero-Downtime Deployment
    Route::get('/domains/{domain}/deploy', [DomainDeploymentController::class, 'show'])->middleware(['can:view,domain', 'feature:atomic_deployment,domain'])->name('domains.deploy.show');
    Route::put('/domains/{domain}/deploy/config', [DomainDeploymentController::class, 'updateConfig'])->middleware(['can:deploy,domain', 'feature:atomic_deployment,domain'])->name('domains.deploy.config');
    Route::put('/domains/{domain}/deploy/source-control', [DomainDeploymentController::class, 'bindSourceControl'])->middleware(['can:deploy,domain', 'feature:atomic_deployment,domain'])->name('domains.deploy.source-control.bind');
    Route::post('/domains/{domain}/deploy/source-mode', [DomainDeploymentController::class, 'switchSourceMode'])->middleware(['can:deploy,domain', 'feature:atomic_deployment,domain'])->name('domains.deploy.source-mode.switch');
    Route::post('/domains/{domain}/deploy/key', [DomainDeploymentController::class, 'generateDeployKey'])->middleware(['can:deploy,domain', 'feature:atomic_deployment,domain'])->name('domains.deploy.key');
    Route::post('/domains/{domain}/deploy/run', [DomainDeploymentController::class, 'deploy'])->middleware(['can:deploy,domain', 'feature:atomic_deployment,domain'])->name('domains.deploy.run');
    Route::post('/domains/{domain}/deploy/cancel/{deployment}', [DomainDeploymentController::class, 'cancel'])->middleware(['can:deploy,domain', 'feature:atomic_deployment,domain'])->scopeBindings()->name('domains.deploy.cancel');
    Route::post('/domains/{domain}/deploy/rollback/{deployment}', [DomainDeploymentController::class, 'rollback'])->middleware(['can:deploy,domain', 'feature:atomic_deployment,domain'])->scopeBindings()->name('domains.deploy.rollback');
    Route::get('/domains/{domain}/deploy/logs/{deployment}', [DomainDeploymentController::class, 'log'])->middleware(['can:deploy,domain', 'feature:atomic_deployment,domain'])->scopeBindings()->name('domains.deploy.log');
    Route::get('/domains/{domain}/deploy/env', [DomainDeploymentEnvController::class, 'show'])->middleware(['can:view,domain', 'feature:atomic_deployment,domain'])->name('domains.deploy.env.show');
    Route::put('/domains/{domain}/deploy/env', [DomainDeploymentEnvController::class, 'update'])->middleware(['can:deploy,domain', 'feature:atomic_deployment,domain'])->name('domains.deploy.env.update');
    Route::get('/domains/{domain}/deploy/pipeline', [DomainDeploymentHookController::class, 'pipeline'])->middleware(['can:view,domain', 'feature:atomic_deployment,domain'])->name('domains.deploy.pipeline.show');
    Route::put('/domains/{domain}/deploy/pipeline/install-script', [DomainDeploymentHookController::class, 'updateInstallScript'])->middleware(['can:deploy,domain', 'feature:atomic_deployment,domain'])->name('domains.deploy.pipeline.install-script');
    Route::post('/domains/{domain}/deploy/hooks', [DomainDeploymentHookController::class, 'store'])->middleware(['can:deploy,domain', 'feature:atomic_deployment,domain'])->name('domains.deploy.hooks.store');
    Route::put('/domains/{domain}/deploy/hooks/reorder', [DomainDeploymentHookController::class, 'reorder'])->middleware(['can:deploy,domain', 'feature:atomic_deployment,domain'])->name('domains.deploy.hooks.reorder');
    Route::put('/domains/{domain}/deploy/hooks/{hook}', [DomainDeploymentHookController::class, 'update'])->middleware(['can:deploy,domain', 'feature:atomic_deployment,domain'])->name('domains.deploy.hooks.update');
    Route::delete('/domains/{domain}/deploy/hooks/{hook}', [DomainDeploymentHookController::class, 'destroy'])->middleware(['can:deploy,domain', 'feature:atomic_deployment,domain'])->name('domains.deploy.hooks.destroy');

    // PHP Management (Per-Domain MultiPHP Manager; global INI & Extensions are Admin-only)
    Route::get('/php/manager', [PhpController::class, 'manager'])->middleware(['can:viewAny,App\Domains\WebServer\Models\Domain', 'feature:php_settings'])->name('php.manager');

    // MySQL Databases
    Route::get('/databases', [DatabaseController::class, 'index'])->middleware(['can:viewAny,App\Domains\Database\Models\Database', 'feature:databases'])->name('databases.index');
    Route::post('/databases', [DatabaseController::class, 'store'])->middleware(['can:create,App\Domains\Database\Models\Database', 'feature:databases'])->name('databases.store');
    Route::delete('/databases/{database}', [DatabaseController::class, 'destroy'])->middleware(['can:delete,database', 'feature:databases,database'])->name('databases.destroy');
    Route::post('/databases/users', [DatabaseController::class, 'storeUser'])->middleware(['can:create,App\Domains\Database\Models\DatabaseUser', 'feature:databases'])->name('databases.users.store');
    Route::post('/databases/users/{dbUser}/password', [DatabaseController::class, 'updatePassword'])->middleware(['can:update,dbUser', 'feature:databases,dbUser'])->name('databases.users.password');
    Route::delete('/databases/users/{dbUser}', [DatabaseController::class, 'destroyUser'])->middleware(['can:delete,dbUser', 'feature:databases,dbUser'])->name('databases.users.destroy');
    Route::post('/databases/grant', [DatabaseController::class, 'grantPrivileges'])->middleware(['can:viewAny,App\Domains\Database\Models\Database', 'feature:databases'])->name('databases.grant');
    Route::post('/phpmyadmin/sso', [DatabaseController::class, 'phpmyadminSso'])->middleware('can:access-phpmyadmin-sso')->name('phpmyadmin.sso');

    // Email Management
    Route::middleware('module:mail_core')->group(function () {
        Route::get('/email/domains', [MailDomainController::class, 'index'])->middleware(['can:viewAny,App\Domains\Mail\Models\MailDomain', 'feature:mail'])->name('email.domains.index');
        Route::post('/email/domains', [MailDomainController::class, 'store'])->middleware(['can:create,App\Domains\Mail\Models\MailDomain', 'feature:mail'])->name('email.domains.store');
        Route::put('/email/domains/{mailDomain}', [MailDomainController::class, 'update'])->middleware(['can:update,mailDomain', 'feature:mail,mailDomain'])->name('email.domains.update');
        Route::delete('/email/domains/{mailDomain}', [MailDomainController::class, 'destroy'])->middleware(['can:delete,mailDomain', 'feature:mail,mailDomain'])->name('email.domains.destroy');
        Route::get('/email/accounts', [MailAccountController::class, 'index'])->middleware(['can:viewAny,App\Domains\Mail\Models\MailAccount', 'feature:mail'])->name('email.accounts.index');
        Route::get('/email/domains/dns-challenge', [MailAccountController::class, 'dnsVerificationChallenge'])->middleware(['can:create,App\Domains\Mail\Models\MailDomain', 'feature:mail'])->name('email.domains.dns-challenge');
        Route::post('/email/domains/{mailDomain}/issue-tls', [MailAccountController::class, 'issueStandaloneTls'])->middleware(['can:update,mailDomain', 'feature:mail,mailDomain'])->name('email.domains.issue-tls');
        Route::post('/email/accounts', [MailAccountController::class, 'store'])->middleware(['can:create,App\Domains\Mail\Models\MailAccount', 'feature:mail'])->name('email.accounts.store');
        Route::put('/email/accounts/{mailAccount}', [MailAccountController::class, 'update'])->middleware(['can:update,mailAccount', 'feature:mail,mailAccount'])->name('email.accounts.update');
        Route::delete('/email/accounts/{mailAccount}', [MailAccountController::class, 'destroy'])->middleware(['can:delete,mailAccount', 'feature:mail,mailAccount'])->name('email.accounts.destroy');
        Route::get('/email/forwarders', [MailForwarderController::class, 'index'])->middleware(['can:viewAny,App\Domains\Mail\Models\MailAlias', 'feature:mail'])->name('email.forwarders.index');
        Route::post('/email/forwarders', [MailForwarderController::class, 'store'])->middleware(['can:create,App\Domains\Mail\Models\MailAlias', 'feature:mail'])->name('email.forwarders.store');
        Route::put('/email/forwarders/{mailAlias}', [MailForwarderController::class, 'update'])->middleware(['can:update,mailAlias', 'feature:mail,mailAlias'])->name('email.forwarders.update');
        Route::delete('/email/forwarders/{mailAlias}', [MailForwarderController::class, 'destroy'])->middleware(['can:delete,mailAlias', 'feature:mail,mailAlias'])->name('email.forwarders.destroy');
        Route::get('/email/dkim', [MailDkimController::class, 'index'])->middleware(['can:viewAny,App\Domains\Mail\Models\MailDomain', 'feature:mail'])->name('email.dkim.index');
        Route::post('/email/dkim', [MailDkimController::class, 'store'])->middleware(['can:create,App\Domains\Mail\Models\MailDkimKey', 'feature:mail'])->name('email.dkim.store');
        Route::post('/email/dkim/{mailDkimKey}/verify', [MailDkimController::class, 'verify'])->middleware(['can:update,mailDkimKey', 'feature:mail,mailDkimKey'])->name('email.dkim.verify');
        Route::post('/email/dkim/domains/{mailDomain}/verify-dns', [MailDkimController::class, 'verifyDns'])->middleware(['can:update,mailDomain', 'feature:mail,mailDomain'])->name('email.dkim.verify-dns');
        Route::middleware('module:mail_filter')->group(function () {
            Route::get('/email/spam', [MailSpamFilterController::class, 'index'])->middleware(['can:viewAny,App\Domains\Mail\Models\MailDomain', 'feature:mail'])->name('email.spam.index');
            Route::get('/email/spam-filter', [MailSpamFilterController::class, 'index'])->middleware(['can:viewAny,App\Domains\Mail\Models\MailDomain', 'feature:mail'])->name('email.spam-filter.index');
            Route::put('/email/domains/{mailDomain}/spam-policy', [MailSpamFilterController::class, 'update'])->middleware(['can:update,mailDomain', 'feature:mail,mailDomain'])->name('email.domains.spam-policy.update');
        });
    });

    // FTP Management
    Route::middleware('module:ftp')->group(function () {
        Route::get('/ftp', [FtpController::class, 'index'])->middleware(['can:viewAny,App\Domains\WebServer\Models\FtpAccount', 'feature:ftp'])->name('ftp.index');
        Route::post('/ftp', [FtpController::class, 'store'])->middleware(['can:create,App\Domains\WebServer\Models\FtpAccount', 'feature:ftp'])->name('ftp.store');
        Route::put('/ftp/{ftpUser}', [FtpController::class, 'update'])->middleware(['can:update,ftpUser', 'feature:ftp,ftpUser'])->name('ftp.update');
        Route::patch('/ftp/{ftpUser}/password', [FtpController::class, 'updatePassword'])->middleware(['can:update,ftpUser', 'feature:ftp,ftpUser'])->name('ftp.password');
        Route::delete('/ftp/{ftpUser}', [FtpController::class, 'destroy'])->middleware(['can:delete,ftpUser', 'feature:ftp,ftpUser'])->name('ftp.destroy');
    });

    // Web File Manager
    Route::middleware(['can:manage-files', 'feature:file_manager'])->group(function () {
        Route::get('/files', [FileManagerController::class, 'index'])->name('files.index');
        Route::get('/files/list', [FileManagerController::class, 'list'])->name('files.list');
        Route::get('/files/content', [FileManagerController::class, 'content'])->name('files.content');
        Route::post('/files/save', [FileManagerController::class, 'save'])->name('files.save');
        Route::post('/files/create', [FileManagerController::class, 'create'])->name('files.create');
        Route::post('/files/delete', [FileManagerController::class, 'delete'])->name('files.delete');
        Route::post('/files/chmod', [FileManagerController::class, 'chmod'])->name('files.chmod');
        Route::post('/files/upload', [FileManagerController::class, 'upload'])->name('files.upload');
    });

    // Backup & Restore
    Route::get('/backups', [BackupController::class, 'index'])->middleware(['can:viewAny,App\Domains\Backup\Models\Backup', 'feature:backups'])->name('backups.index');
    Route::post('/backups/create', [BackupController::class, 'create'])->middleware(['can:create,App\Domains\Backup\Models\Backup', 'feature:backups'])->name('backups.create');
    Route::post('/backups/restore', [BackupController::class, 'restore'])->middleware(['can:viewAny,App\Domains\Backup\Models\Backup', 'feature:backups'])->name('backups.restore');
    Route::delete('/backups/{backup}', [BackupController::class, 'destroy'])->middleware(['can:delete,backup', 'feature:backups,backup'])->name('backups.destroy');
    Route::post('/backups/schedules', [BackupController::class, 'storeSchedule'])->middleware(['can:create,App\Domains\Backup\Models\BackupSchedule', 'feature:backups'])->name('backups.schedules.store');
    Route::delete('/backups/schedules/{schedule}', [BackupController::class, 'destroySchedule'])->middleware(['can:delete,schedule', 'feature:backups,schedule'])->name('backups.schedules.destroy');

    // Security (User + Admin accessible)
    Route::get('/security/ssl', [SecurityController::class, 'ssl'])->middleware(['can:manage-security', 'can:viewAny,App\Domains\WebServer\Models\Domain', 'feature:ssl'])->name('security.ssl');
    Route::post('/security/ssl/issue', [SecurityController::class, 'issueSsl'])->middleware(['can:manage-security', 'can:viewAny,App\Domains\WebServer\Models\Domain', 'feature:ssl'])->name('security.ssl.issue');
    Route::post('/security/ssl/custom', [SecurityController::class, 'customSsl'])->middleware(['can:manage-security', 'can:viewAny,App\Domains\WebServer\Models\Domain', 'feature:ssl'])->name('security.ssl.custom');
    Route::post('/security/ssl/{domain}/renew', [SecurityController::class, 'renewSsl'])->middleware(['can:manage-security', 'can:update,domain', 'feature:ssl,domain'])->name('security.ssl.renew');
    Route::get('/security/password', [SecurityController::class, 'password'])->name('security.password');
    Route::post('/security/password', [SecurityController::class, 'updatePassword'])->name('security.password.update');
    Route::get('/security/two-factor', [SecurityController::class, 'twoFactor'])->name('security.two-factor');
    Route::post('/security/two-factor/confirm', [SecurityController::class, 'confirmTwoFactor'])->name('security.two-factor.confirm');
    Route::post('/security/two-factor/toggle', [SecurityController::class, 'toggleTwoFactor'])->name('security.two-factor.toggle');

    // Per-Domain WAF (Site-Owner + Admin, authorization-scoped via DomainPolicy + TeamPermission::SecurityManage + modsecurity module)
    Route::middleware('module:modsecurity')->group(function () {
        Route::get('/domains/{domain}/waf', [DomainWafController::class, 'show'])->middleware(['can:manage-security', 'can:view,domain', 'feature:waf,domain'])->name('domains.waf.show');
        Route::put('/domains/{domain}/waf', [DomainWafController::class, 'update'])->middleware(['can:manage-security', 'can:update,domain', 'feature:waf,domain'])->name('domains.waf.update');
        Route::get('/domains/{domain}/waf/logs', [DomainWafController::class, 'logs'])->middleware(['can:manage-security', 'can:view,domain', 'feature:waf,domain'])->name('domains.waf.logs');
        Route::post('/domains/{domain}/waf/exclusions', [DomainWafController::class, 'addExclusion'])->middleware(['can:manage-security', 'can:update,domain', 'feature:waf,domain'])->name('domains.waf.exclusions.store');
        Route::delete('/domains/{domain}/waf/exclusions', [DomainWafController::class, 'removeExclusion'])->middleware(['can:manage-security', 'can:update,domain', 'feature:waf,domain'])->name('domains.waf.exclusions.destroy');
    });

    // DNS Zones & Records (Tenant-scoped via DnsZoneAuthorizer against Domain::visibleTo(); requires dns module)
    Route::middleware('module:dns')->group(function () {
        Route::get('/dns/zones', [PdnsZoneController::class, 'index'])->middleware(['can:manage-dns-zones', 'feature:dns'])->name('dns.zones.index');
        Route::get('/dns/zones/{zone}/records', [PdnsRecordController::class, 'show'])->where('zone', '[^/]+')->middleware('can:manage-dns-zones')->name('dns.zones.records.show');
        Route::patch('/dns/zones/{zone}/records', [PdnsRecordController::class, 'updateRrsets'])->where('zone', '[^/]+')->middleware('can:manage-dns-zones')->name('dns.zones.records.patch');
        Route::put('/dns/zones/{zone}/soa', [PdnsRecordController::class, 'updateSoa'])->where('zone', '[^/]+')->middleware('can:manage-dns-zones')->name('dns.zones.soa.update');
        Route::get('/dns/zones/{zone}/export', [PdnsZoneController::class, 'export'])->where('zone', '[^/]+')->middleware('can:manage-dns-zones')->name('dns.zones.export');
    });

    // Source Control — Settings, GitHub App Manifest & Setup Flow
    Route::get('/settings/source-control', [SourceControlController::class, 'index'])
        ->middleware(['can:viewAny,App\Domains\SourceControl\Models\GitProvider', 'feature:atomic_deployment'])
        ->name('source-control.index');
    Route::delete('/settings/source-control/providers/{gitProvider}', [SourceControlController::class, 'destroy'])
        ->middleware(['can:delete,gitProvider', 'feature:atomic_deployment,gitProvider'])
        ->name('source-control.providers.destroy');
    Route::get('/settings/source-control/providers/{gitProvider}/repositories', [SourceControlController::class, 'repositories'])
        ->middleware(['can:view,gitProvider', 'feature:atomic_deployment,gitProvider'])
        ->name('source-control.providers.repositories');
    Route::get('/settings/source-control/providers/{gitProvider}/branches', [SourceControlController::class, 'branches'])
        ->middleware(['can:view,gitProvider', 'feature:atomic_deployment,gitProvider'])
        ->name('source-control.providers.branches');
    Route::post('/settings/source-control/github/manifest', [GitHubAppController::class, 'manifest'])
        ->middleware(['can:viewAny,App\Domains\SourceControl\Models\GitProvider', 'feature:atomic_deployment'])
        ->name('source-control.github.manifest');
    Route::get('/settings/source-control/github/setup', [GitHubAppController::class, 'setup'])
        ->middleware(['can:viewAny,App\Domains\SourceControl\Models\GitProvider', 'feature:atomic_deployment'])
        ->name('source-control.github.setup');
    Route::post('/settings/source-control/providers/{gitProvider}/repair-webhook', [GitHubAppController::class, 'repairWebhook'])
        ->middleware(['can:update,gitProvider', 'feature:atomic_deployment,gitProvider'])
        ->name('source-control.providers.repair-webhook');
    Route::get('/settings/source-control/providers/{gitProvider}/health', [GitHubAppController::class, 'health'])
        ->middleware(['can:view,gitProvider', 'feature:atomic_deployment,gitProvider'])
        ->name('source-control.providers.health');

    // Team Collaborators Management (End-Users, Admins, and Resellers via AccountMemberPolicy; denied for TeamMembers)
    Route::get('/team', [AccountMemberController::class, 'index'])->middleware('can:viewAny,App\Domains\Identity\Models\AccountMember')->name('team.index');
    Route::post('/team', [AccountMemberController::class, 'store'])->middleware('can:create,App\Domains\Identity\Models\AccountMember')->name('team.store');
    Route::put('/team/{accountMember}', [AccountMemberController::class, 'update'])->middleware('can:update,accountMember')->name('team.update');
    Route::post('/team/{accountMember}/suspend', [AccountMemberController::class, 'suspend'])->middleware('can:update,accountMember')->name('team.suspend');
    Route::post('/team/{accountMember}/unsuspend', [AccountMemberController::class, 'unsuspend'])->middleware('can:update,accountMember')->name('team.unsuspend');
    Route::delete('/team/{accountMember}', [AccountMemberController::class, 'destroy'])->middleware('can:delete,accountMember')->name('team.destroy');

    // Users Management (Admin + Resellers via UserPolicy & AclGate)
    Route::get('/users', [UserController::class, 'index'])->middleware('can:viewAny,App\Domains\Identity\Models\User')->name('users.index');
    Route::get('/users/create', [UserController::class, 'create'])->middleware('can:create,App\Domains\Identity\Models\User')->name('users.create');
    Route::post('/users', [UserController::class, 'store'])->middleware('can:create,App\Domains\Identity\Models\User')->name('users.store');
    Route::put('/users/{user}', [UserController::class, 'update'])->middleware('can:update,user')->name('users.update');
    Route::patch('/users/{user}/php-cli-version', [UserController::class, 'updatePhpCliVersion'])->middleware('can:update,user')->name('users.php-cli-version');
    Route::post('/users/{user}/suspend', [UserController::class, 'suspend'])->middleware('can:suspend,user')->name('users.suspend');
    Route::post('/users/{user}/unsuspend', [UserController::class, 'unsuspend'])->middleware('can:suspend,user')->name('users.unsuspend');
    Route::delete('/users/{user}', [UserController::class, 'destroy'])->middleware('can:delete,user')->name('users.destroy');
    Route::post('/users/{user}/impersonate', [UserController::class, 'impersonate'])->middleware('can:impersonate,user')->name('users.impersonate');

    // Packages Management (Admin + Resellers via PackagePolicy & AclGate)
    Route::get('/packages', [PackageController::class, 'index'])->middleware('can:viewAny,App\Domains\HostingPlans\Models\Package')->name('packages.index');
    Route::post('/packages', [PackageController::class, 'store'])->middleware('can:create,App\Domains\HostingPlans\Models\Package')->name('packages.store');
    Route::put('/packages/{package}', [PackageController::class, 'update'])->middleware('can:update,package')->name('packages.update');
    Route::delete('/packages/{package}', [PackageController::class, 'destroy'])->middleware('can:delete,package')->name('packages.destroy');

    // Admin Only Routes
    Route::middleware('admin')->group(function () {
        // Reseller Tier & ACL Management (Admin Only)
        Route::get('/resellers', [ResellerController::class, 'index'])->name('resellers.index');
        Route::put('/resellers/{user}', [ResellerController::class, 'upsert'])->name('resellers.upsert');
        Route::post('/resellers/{reseller}/reassign', [ResellerController::class, 'reassign'])->name('resellers.reassign');
        Route::post('/resellers/acl-profiles', [ResellerController::class, 'storeAclProfile'])->name('resellers.acl-profiles.store');
        Route::put('/resellers/acl-profiles/{profile}', [ResellerController::class, 'updateAclProfile'])->name('resellers.acl-profiles.update');

        // Admin PHP Actions (Global server-wide lsphp INI, extensions & versions)
        Route::get('/php/ini', [PhpController::class, 'ini'])->middleware('can:manage-php-runtime')->name('php.ini');
        Route::post('/php/ini', [PhpController::class, 'updateIni'])->middleware('can:manage-php-runtime')->name('php.ini.update');
        Route::get('/php/ini/raw', [PhpController::class, 'rawIni'])->middleware('can:manage-php-runtime')->name('php.ini.raw');
        Route::post('/php/ini/raw', [PhpController::class, 'updateRawIni'])->middleware('can:manage-php-runtime')->name('php.ini.raw.update');
        Route::get('/php/extensions', [PhpController::class, 'extensions'])->middleware('can:manage-php-runtime')->name('php.extensions');
        Route::post('/php/extensions/install', [PhpController::class, 'installExtension'])->middleware('can:manage-php-runtime')->name('php.extensions.install');
        Route::post('/php/extensions/uninstall', [PhpController::class, 'uninstallExtension'])->middleware('can:manage-php-runtime')->name('php.extensions.uninstall');
        Route::get('/php/versions', [PhpController::class, 'versions'])->middleware('can:manage-php-runtime')->name('php.versions');
        Route::post('/php/versions/install', [PhpController::class, 'installVersion'])->name('php.versions.install');
        Route::get('/php/versions/install-status', [PhpController::class, 'installStatus'])->name('php.versions.install-status');
        Route::post('/php/versions/install-status/dismiss', [PhpController::class, 'dismissInstallStatus'])->name('php.versions.install-status.dismiss');
        Route::post('/php/versions/remove', [PhpController::class, 'removeVersion'])->name('php.versions.remove');

        // Configuration (Admin Only)
        Route::get('/configuration/settings', [ConfigurationController::class, 'settings'])->name('configuration.settings');
        Route::post('/configuration/settings', [ConfigurationController::class, 'updateSettings'])->name('configuration.settings.update');
        Route::get('/configuration/tuning', [ConfigurationController::class, 'tuning'])->name('configuration.tuning');
        Route::post('/configuration/tuning', [ConfigurationController::class, 'updateTuning'])->name('configuration.tuning.update');
        Route::get('/configuration/tuning/site/{domain}', [ConfigurationController::class, 'showSiteTuning'])->name('configuration.tuning.site.show');
        Route::post('/configuration/tuning/site/{domain}', [ConfigurationController::class, 'updateSiteTuning'])->name('configuration.tuning.site.update');
        Route::get('/configuration/error-logs', [ConfigurationController::class, 'errorLogs'])->name('configuration.error-logs');

        // Server Management (Admin Only)
        Route::get('/server/services', [ServerController::class, 'services'])->name('server.services');
        Route::get('/server/ols-status', [ServerController::class, 'olsStatus'])->name('server.ols-status');
        Route::post('/server/services/{service}/{action}', [ServerController::class, 'serviceAction'])->name('server.services.action');
        Route::post('/server/webadmin/enable', [ServerController::class, 'enableWebAdmin'])->name('server.webadmin.enable');
        Route::post('/server/webadmin/disable', [ServerController::class, 'disableWebAdmin'])->name('server.webadmin.disable');
        Route::get('/server/processes', [ServerController::class, 'processes'])->name('server.processes');
        Route::post('/server/processes/{pid}/kill', [ServerController::class, 'killProcess'])->name('server.processes.kill');
        Route::get('/server/timezone', [ServerController::class, 'timezone'])->name('server.timezone');
        Route::post('/server/timezone', [ServerController::class, 'updateTimezone'])->name('server.timezone.update');
        Route::get('/server/hostname', [ServerController::class, 'hostname'])->name('server.hostname');
        Route::post('/server/hostname', [ServerController::class, 'updateHostname'])->name('server.hostname.update');
        Route::get('/server/restart', [ServerController::class, 'restart'])->name('server.restart');
        Route::post('/server/restart', [ServerController::class, 'executeRestart'])->name('server.restart.execute');
        Route::get('/server/statistics', [ServerController::class, 'statistics'])->name('server.statistics');

        // Security (Admin Only)
        Route::get('/security/ufw', [SecurityController::class, 'ufw'])->name('security.ufw');
        Route::post('/security/ufw/rules', [SecurityController::class, 'storeUfwRule'])->name('security.ufw.store');
        Route::delete('/security/ufw/rules/{rule}', [SecurityController::class, 'deleteUfwRule'])
            ->whereNumber('rule')
            ->name('security.ufw.destroy');
        Route::get('/security/port', [SecurityController::class, 'portFirewall'])->name('security.port');
        Route::get('/security/panel-port', [SecurityController::class, 'panelPort'])->name('security.panel-port');
        Route::post('/security/panel-port', [SecurityController::class, 'updatePanelPort'])->name('security.panel-port.update');
        Route::get('/security/ssh-port', [SecurityController::class, 'sshPort'])->name('security.ssh-port');
        Route::post('/security/ssh-port', [SecurityController::class, 'updateSshPort'])->name('security.ssh-port.update');
        Route::get('/security/panel-ssl', [SecurityController::class, 'panelSsl'])->name('security.panel-ssl');
        Route::post('/security/panel-ssl', [SecurityController::class, 'updatePanelSsl'])->name('security.panel-ssl.update');
        Route::get('/security/modsecurity', [WafController::class, 'adminIndex'])->name('security.modsecurity');
        Route::put('/security/modsecurity/global', [WafController::class, 'updateGlobal'])->name('security.modsecurity.global.update');
        Route::get('/security/modsecurity/logs', [WafController::class, 'adminLogs'])->name('security.modsecurity.logs');
        Route::get('/security/imunifyav', [SecurityController::class, 'imunifyAv'])->name('security.imunifyav');

        // Module Manager (Admin Only)
        Route::get('/modules', [ModuleController::class, 'index'])->name('modules.index');
        Route::get('/modules/install-status', [ModuleController::class, 'installStatus'])->name('modules.install-status');
        Route::post('/modules/install-status/dismiss', [ModuleController::class, 'dismissInstallStatus'])->name('modules.install-status.dismiss');
        Route::post('/modules/{module}/install', [ModuleController::class, 'install'])->name('modules.install');
        Route::post('/modules/{module}/remove', [ModuleController::class, 'remove'])->name('modules.remove');

        // DNS Management (Admin Only + requires dns module)
        Route::middleware('module:dns')->group(function () {
            // PowerDNS Daemon & HTTP API Configuration
            Route::get('/dns/settings', [PdnsConfigController::class, 'index'])->name('dns.settings');
            Route::post('/dns/settings', [PdnsConfigController::class, 'update'])->name('dns.settings.update');
            Route::post('/dns/settings/rotate-key', [PdnsConfigController::class, 'rotateKey'])->name('dns.settings.rotate-key');
            Route::post('/dns/settings/test-connection', [PdnsConfigController::class, 'testConnection'])->name('dns.settings.test-connection');
            Route::put('/dns/settings/cache/flush', [PdnsConfigController::class, 'flushCache'])->name('dns.settings.cache.flush');

            // PowerDNS Autoprimaries / Supermasters
            Route::post('/dns/autoprimaries', [PdnsAutoprimaryController::class, 'store'])->name('dns.autoprimaries.store');
            Route::delete('/dns/autoprimaries/{ip}/{nameserver}', [PdnsAutoprimaryController::class, 'destroy'])
                ->where(['ip' => '[^/]+', 'nameserver' => '[^/]+'])
                ->name('dns.autoprimaries.destroy');

            // PowerDNS Zone Lifecycle & Mode Operations (Admin Only)
            Route::post('/dns/zones', [PdnsZoneController::class, 'store'])->name('dns.zones.store');
            Route::put('/dns/zones/{zone}/mode', [PdnsZoneModeController::class, 'updateMode'])->where('zone', '[^/]+')->name('dns.zones.mode.update');
            Route::put('/dns/zones/{zone}/notify', [PdnsZoneModeController::class, 'notify'])->where('zone', '[^/]+')->name('dns.zones.notify');
            Route::put('/dns/zones/{zone}/axfr-retrieve', [PdnsZoneModeController::class, 'axfrRetrieve'])->where('zone', '[^/]+')->name('dns.zones.axfr-retrieve');
            Route::put('/dns/zones/{zone}/rectify', [PdnsZoneModeController::class, 'rectify'])->where('zone', '[^/]+')->name('dns.zones.rectify');
            Route::put('/dns/zones/{zone}/cache/flush', [PdnsZoneModeController::class, 'flushCache'])->where('zone', '[^/]+')->name('dns.zones.cache.flush');
            Route::delete('/dns/zones/{zone}', [PdnsZoneController::class, 'destroy'])->where('zone', '[^/]+')->name('dns.zones.destroy');

            // PowerDNS Default Nameservers & Zone Templates
            Route::get('/dns/templates', [PdnsTemplateController::class, 'index'])->name('dns.templates.index');
            Route::post('/dns/templates', [PdnsTemplateController::class, 'store'])->name('dns.templates.store');
            Route::put('/dns/templates/{template}', [PdnsTemplateController::class, 'update'])->name('dns.templates.update');
            Route::post('/dns/templates/{template}/default', [PdnsTemplateController::class, 'setDefault'])->name('dns.templates.default');
            Route::delete('/dns/templates/{template}', [PdnsTemplateController::class, 'destroy'])->name('dns.templates.destroy');
            Route::post('/dns/nameservers', [PdnsTemplateController::class, 'updateNameservers'])->name('dns.nameservers.update');
        });
    });
});
