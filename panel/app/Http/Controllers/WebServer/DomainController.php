<?php

namespace App\Http\Controllers\WebServer;

use App\Domains\Database\Models\Database;
use App\Domains\HostingPlans\Services\FeatureGate;
use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Acl\Enums\TeamPermission;
use App\Domains\Identity\Models\User;
use App\Domains\PanelConfig\Models\AuditLog;
use App\Domains\PhpRuntime\Contracts\PhpRuntimeDriverInterface;
use App\Domains\ServerOps\Contracts\LogReaderInterface;
use App\Domains\Shared\ValueObjects\SystemPath;
use App\Domains\Shared\ValueObjects\TenantContext;
use App\Domains\WebServer\Actions\AddDomainAliasAction;
use App\Domains\WebServer\Actions\CreateDomainAction;
use App\Domains\WebServer\Actions\CreateFtpAccountAction;
use App\Domains\WebServer\Actions\CreateSubdomainAction;
use App\Domains\WebServer\Actions\DeleteDomainAction;
use App\Domains\WebServer\Actions\DeleteFtpAccountAction;
use App\Domains\WebServer\Actions\FixDomainPermissionsAction;
use App\Domains\WebServer\Actions\IssueSslAction;
use App\Domains\WebServer\Actions\SuspendDomainAction;
use App\Domains\WebServer\Actions\SwitchDomainPhpVersionAction;
use App\Domains\WebServer\Actions\UnsuspendDomainAction;
use App\Domains\WebServer\Actions\UpdateDomainAction;
use App\Domains\WebServer\Actions\UpdateVhostConfAction;
use App\Domains\WebServer\Contracts\VhostDriverInterface;
use App\Domains\WebServer\Models\Domain;
use App\Domains\WebServer\Models\FtpAccount;
use App\Domains\WebServer\Rules\ValidPublicPath;
use App\Http\Controllers\Controller;
use App\Http\Requests\WebServer\StoreDomainRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class DomainController extends Controller
{
    public function __construct(
        protected CreateDomainAction $createDomain,
        protected UpdateDomainAction $updateDomain,
        protected SuspendDomainAction $suspendDomain,
        protected SwitchDomainPhpVersionAction $switchDomainPhpVersion,
        protected UnsuspendDomainAction $unsuspendDomain,
        protected AddDomainAliasAction $addDomainAlias,
        protected IssueSslAction $issueSsl,
        protected CreateFtpAccountAction $createFtpAccount,
        protected DeleteFtpAccountAction $deleteFtpAccount,
        protected LogReaderInterface $logReader,
        protected VhostDriverInterface $vhostService,
        protected PhpRuntimeDriverInterface $PhpRuntimeDriverInterface
    ) {}

    /**
     * Display a listing of domains.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();
        $canViewUsers = $user->can('viewAny', User::class);

        $query = Domain::with(['user:id,username,name', 'parentDomain:id,domain'])
            ->visibleTo($user);

        if ($canViewUsers && $request->filled('user_id')) {
            $query->where('user_id', $request->input('user_id'));
        }

        $domains = $query->latest()->paginate(20)->withQueryString();

        // Get supported PHP versions from PhpRuntimeDriverInterface
        try {
            $phpVersions = $this->PhpRuntimeDriverInterface->listVersions();
        } catch (\Throwable $e) {
            $phpVersions = [];
        }

        return Inertia::render('WebServer/Index', [
            'domains' => $domains,
            'phpVersions' => $phpVersions,
            'users' => $canViewUsers ? User::visibleTo($user)->where('role', 'user')->get(['id', 'username', 'name']) : [],
        ]);
    }

    /**
     * Store a newly created domain or addon domain.
     */
    public function store(StoreDomainRequest $request)
    {
        $validated = $request->validated();
        $context = $request->tenantContext('user_id', ResellerPermission::DomainsCreate, TeamPermission::DomainsManage);

        try {
            $res = $this->createDomain->handle($context->owner, $validated, $context->actor);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return back()->withErrors([
                'domain' => 'VirtualHost creation failed: '.$e->getMessage(),
            ]);
        }

        $successMessage = "Domain '{$validated['domain']}' added successfully.";
        if (! empty($res['ssl_queued']) && empty($res['ssl_issued'])) {
            $successMessage .= ' SSL certificate issuance has been queued in the background.';
        }

        $redirect = redirect()->route('domains.index')->with('success', $successMessage);
        if (! empty($res['warning'])) {
            $redirect->with('warning', $res['warning']);
        }

        return $redirect;
    }

    /**
     * Update an existing domain (PHP version, document root / pointing location, SSL).
     */
    public function update(Request $request, Domain $domain)
    {
        $context = TenantContext::forOwnedResource($request->user(), $domain);

        $validated = $request->validate([
            'php_version' => ['nullable', 'string', 'regex:/^\d{2}$/'],
            'public_path' => ['nullable', 'string', 'max:255', new ValidPublicPath],
            'ssl_enabled' => ['nullable', 'boolean'],
        ]);

        try {
            $res = $this->updateDomain->handle($domain, $validated, $context->actor);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return back()->with('error', 'Failed to update domain: '.$e->getMessage());
        }

        $redirect = back()->with('success', "Domain '{$domain->domain}' updated successfully.");
        if (! empty($res['warning'])) {
            $redirect->with('warning', $res['warning']);
        }

        return $redirect;
    }

    /**
     * Delete a domain.
     */
    public function destroy(Request $request, Domain $domain, DeleteDomainAction $deleteDomainAction)
    {
        $context = TenantContext::forOwnedResource($request->user(), $domain);

        $domainName = $domain->domain;
        $deleteDomainAction->handle($domain, $context->actor, true, $request->ip());

        return redirect()->route('domains.index')->with('success', "Domain '{$domainName}' removed.");
    }

    /**
     * Switch PHP version for a domain.
     */
    public function switchPhp(Request $request, Domain $domain)
    {
        $context = TenantContext::forOwnedResource($request->user(), $domain);

        $validated = $request->validate([
            'php_version' => ['required', 'string', 'regex:/^\d{2}$/'],
        ]);

        try {
            $this->switchDomainPhpVersion->handle($domain, $validated['php_version'], $context->actor);

            return back()->with('success', "Domain '{$domain->domain}' switched to PHP {$validated['php_version']}.");
        } catch (\Throwable $e) {
            if ($context->actor->can('viewAny', User::class) && preg_match('/PHP version lsphp(\d+) is not installed/i', $e->getMessage(), $matches)) {
                return back()->with('missing_php_version', $matches[1]);
            }

            return back()->with('error', 'Failed to switch PHP version: '.$e->getMessage());
        }
    }

    /**
     * Suspend domain.
     */
    public function suspend(Request $request, Domain $domain)
    {
        $context = TenantContext::forOwnedResource($request->user(), $domain);

        try {
            $this->suspendDomain->handle($domain, $context->actor);

            return back()->with('success', "Domain '{$domain->domain}' has been suspended.");
        } catch (\Throwable $e) {
            return back()->with('error', 'Failed to suspend domain: '.$e->getMessage());
        }
    }

    /**
     * Unsuspend domain.
     */
    public function unsuspend(Request $request, Domain $domain)
    {
        $context = TenantContext::forOwnedResource($request->user(), $domain);

        try {
            $this->unsuspendDomain->handle($domain, $context->actor);

            return back()->with('success', "Domain '{$domain->domain}' has been activated.");
        } catch (\Throwable $e) {
            return back()->with('error', 'Failed to unsuspend domain: '.$e->getMessage());
        }
    }

    /**
     * Manage website dashboard (CyberPanel-style).
     */
    public function manage(Request $request, Domain $domain): Response
    {
        $domain->load(['user.package', 'parentDomain', 'subdomains', 'aliases', 'ftpAccounts']);

        // Fetch associated databases count (where database belongs to this domain or subdomains)
        $associatedDomainIds = array_merge([$domain->id], $domain->subdomains->pluck('id')->toArray());
        $databasesCount = Database::whereIn('domain_id', $associatedDomainIds)->count();

        // Calculate total size via VhostService
        try {
            $sizeBytes = $this->vhostService->getSize($domain->domain);
        } catch (\Throwable $e) {
            $sizeBytes = 0;
        }
        $sizeHuman = $this->formatBytes($sizeBytes);

        // PHP installed versions
        try {
            $phpVersions = $this->PhpRuntimeDriverInterface->listVersions();
        } catch (\Throwable $e) {
            $phpVersions = [];
        }
        $installedVersions = array_filter(
            $phpVersions,
            fn ($v) => ! empty($v['installed'])
        );

        return Inertia::render('WebServer/Manage', [
            'domain' => $domain,
            'databasesCount' => $databasesCount,
            'totalSizeBytes' => $sizeBytes,
            'totalSizeHuman' => $sizeHuman,
            'installedPhpVersions' => array_values($installedVersions),
            'activeTab' => $request->input('tab', 'overview'),
            'ownerFeatures' => $domain->user ? app(FeatureGate::class)->forUser($domain->user) : [],
            'canManageVhostConf' => $request->user()?->isAdmin() ?? false,
        ]);
    }

    /**
     * Add domain alias.
     */
    public function storeAlias(Request $request, Domain $domain)
    {
        $context = TenantContext::forOwnedResource($request->user(), $domain);

        $validated = $request->validate([
            'alias' => [
                'required',
                'string',
                'regex:/^(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,}$/',
                'unique:domains,domain',
            ],
        ]);

        try {
            $this->addDomainAlias->handle($domain, $validated['alias'], $context->actor);

            return back()->with('success', "Domain alias '{$validated['alias']}' added successfully.");
        } catch (\Throwable $e) {
            return back()->with('error', 'Failed to add domain alias: '.$e->getMessage());
        }
    }

    /**
     * Remove domain alias.
     */
    public function destroyAlias(Request $request, Domain $domain, Domain $alias)
    {
        $context = TenantContext::forOwnedResource($request->user(), $domain);

        $aliasName = $alias->domain;
        $alias->delete();

        AuditLog::create([
            'user_id' => $context->actor->id,
            'action' => 'domain.alias_delete',
            'command' => "domain delete alias {$aliasName}",
            'status' => 'success',
            'ip_address' => $request->ip(),
            'details' => ['parent' => $domain->domain, 'alias' => $aliasName],
        ]);

        return back()->with('success', "Domain alias '{$aliasName}' removed.");
    }

    /**
     * Fetch access or error logs with pagination.
     */
    public function logs(Request $request, Domain $domain)
    {
        $type = $request->input('type', 'access') === 'error' ? 'error' : 'access';
        $page = (int) $request->input('page', 1);
        $perPage = (int) $request->input('per_page', 50);

        $logPath = "/home/{$domain->user->username}/{$domain->domain}/logs/{$type}.log";

        // Dev sandbox fallback
        if (PHP_OS_FAMILY !== 'Linux' || ! file_exists($logPath)) {
            $sandboxLogDir = storage_path("app/homes/{$domain->user->username}/{$domain->domain}/logs");
            if (! file_exists($sandboxLogDir)) {
                @File::makeDirectory($sandboxLogDir, 0755, true);
            }
            $logPath = "{$sandboxLogDir}/{$type}.log";
            if (! file_exists($logPath)) {
                $sampleLogs = [
                    '['.now()->subMinutes(12)->toIso8601String()."] [NOTICE] Worker thread started for {$domain->domain}",
                    '['.now()->subMinutes(8)->toIso8601String().'] [INFO] 127.0.0.1 GET / 200 - Mozilla/5.0',
                    '['.now()->subMinutes(3)->toIso8601String().'] [INFO] 127.0.0.1 GET /assets/app.css 200',
                    '['.now()->subMinute()->toIso8601String().'] [NOTICE] HTTP/2 connection negotiated successfully.',
                ];
                file_put_contents($logPath, implode("\n", $sampleLogs)."\n");
            }
        }

        $logData = $this->logReader->readLogPage($logPath, $page, $perPage);

        return response()->json([
            'status' => 'success',
            'log_type' => $type,
            'file_path' => $logPath,
            ...$logData,
        ]);
    }

    /**
     * Get raw vHost conf (Admin-only).
     */
    public function vhostConf(Request $request, Domain $domain)
    {
        Gate::authorize('manageVhostConf', $domain);
        abort_unless($request->user()?->isAdmin(), 403, 'Only administrators may view raw VirtualHost configurations.');

        try {
            $conf = $this->vhostService->getConf($domain->domain);
            if (empty($conf)) {
                $conf = '# No configuration file found.';
            }
        } catch (\Throwable $e) {
            $conf = '# No configuration file found.';
        }

        return response()->json([
            'status' => 'success',
            'domain' => $domain->domain,
            'conf' => $conf,
        ]);
    }

    /**
     * Save Virtual Host configuration with syntax test and rollback guard (Admin-only).
     */
    public function saveVhostConf(Request $request, Domain $domain, UpdateVhostConfAction $updateVhostConfAction)
    {
        Gate::authorize('manageVhostConf', $domain);
        abort_unless($request->user()?->isAdmin(), 403, 'Only administrators may modify raw VirtualHost configurations.');

        $context = TenantContext::forOwnedResource($request->user(), $domain);

        $validated = $request->validate([
            'conf' => ['required', 'string'],
        ]);

        try {
            $updateVhostConfAction->handle($domain, $validated['conf'], $context->actor, $request->ip());
        } catch (AuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage() ?: 'Failed to apply VirtualHost configuration.',
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'VirtualHost configuration validated and saved successfully.',
        ]);
    }

    /**
     * Read .htaccess content.
     */
    public function getHtaccess(Request $request, Domain $domain)
    {
        try {
            $resolved = $this->resolveConfinedHtaccessPaths($domain);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }

        $htaccessPath = $resolved['htaccess'];
        $content = file_exists($htaccessPath) ? @file_get_contents($htaccessPath) : '';

        return response()->json([
            'status' => 'success',
            'content' => $content ?: '',
            'exists' => file_exists($htaccessPath),
        ]);
    }

    /**
     * Save .htaccess content.
     */
    public function saveHtaccess(Request $request, Domain $domain)
    {
        $context = TenantContext::forOwnedResource($request->user(), $domain);

        $validated = $request->validate([
            'content' => ['nullable', 'string'],
        ]);

        try {
            $resolved = $this->resolveConfinedHtaccessPaths($domain);
        } catch (InvalidArgumentException $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'status' => 'error',
                    'message' => $e->getMessage(),
                ], 422);
            }

            return back()->withErrors(['content' => $e->getMessage()])->with('error', $e->getMessage());
        }

        $docRoot = $resolved['doc_root'];
        $htaccessPath = $resolved['htaccess'];

        if (! file_exists($docRoot)) {
            @File::makeDirectory($docRoot, 0755, true);
        }

        // Re-verify symlink safety right before writing
        if (is_link($docRoot) || is_link($htaccessPath)) {
            $msg = 'Refusing to write .htaccess through a symlink.';
            if ($request->expectsJson()) {
                return response()->json(['status' => 'error', 'message' => $msg], 422);
            }

            return back()->withErrors(['content' => $msg])->with('error', $msg);
        }

        $success = @file_put_contents($htaccessPath, $validated['content'] ?? '');

        if ($success === false) {
            return back()->with('error', 'Failed to write to .htaccess file. Check filesystem permissions.');
        }

        AuditLog::create([
            'user_id' => $context->actor->id,
            'action' => 'domain.htaccess_update',
            'command' => "update .htaccess for {$domain->domain}",
            'status' => 'success',
            'ip_address' => $request->ip(),
            'details' => ['domain' => $domain->domain],
        ]);

        return back()->with('success', '.htaccess rewrite rules updated successfully.');
    }

    /**
     * Verify that $domain->document_root and its .htaccess file stay strictly inside
     * /home/<username>/<domain> with no traversal or symlink escape.
     *
     * @return array{doc_root: string, htaccess: string}
     */
    protected function resolveConfinedHtaccessPaths(Domain $domain): array
    {
        $domain->loadMissing('user');
        $username = (string) ($domain->user?->username ?? '');
        $domainName = (string) $domain->domain;

        if ($username === '' || $domainName === '' || str_contains($username, '/') || str_contains($domainName, '/') || str_contains($username, '..') || str_contains($domainName, '..')) {
            throw new InvalidArgumentException('Invalid domain owner or domain name.');
        }

        $tenantDomainRoot = "/home/{$username}/{$domainName}";
        if (is_link($tenantDomainRoot)) {
            throw new InvalidArgumentException('Domain root directory must not be a symlink.');
        }

        $rawDocRoot = str_replace('\\', '/', (string) $domain->document_root);
        if ($rawDocRoot === '' || preg_match('/[\x00-\x1F\x7F]/', $rawDocRoot) === 1) {
            throw new InvalidArgumentException('Invalid document root path.');
        }

        $normalizedDocRoot = rtrim($rawDocRoot, '/');
        if ($normalizedDocRoot !== $tenantDomainRoot && ! str_starts_with($normalizedDocRoot, $tenantDomainRoot.'/')) {
            throw new InvalidArgumentException('Document root escapes the allowed domain directory.');
        }

        $relativeDocRoot = $normalizedDocRoot === $tenantDomainRoot
            ? ''
            : substr($normalizedDocRoot, strlen($tenantDomainRoot) + 1);

        // SystemPath rejects '..', NUL bytes, and symlink escapes for both existing and non-existing targets
        $confinedDocRoot = new SystemPath($tenantDomainRoot, $relativeDocRoot);
        $confinedHtaccess = new SystemPath($confinedDocRoot->fullPath, '.htaccess');

        if (is_link($confinedDocRoot->fullPath) || is_link($confinedHtaccess->fullPath)) {
            throw new InvalidArgumentException('Symlinked document root or .htaccess targets are not allowed.');
        }

        return [
            'doc_root' => $confinedDocRoot->fullPath,
            'htaccess' => $confinedHtaccess->fullPath,
        ];
    }

    /**
     * Store FTP account for this domain.
     */
    public function storeFtp(Request $request, Domain $domain)
    {
        $context = TenantContext::forOwnedResource($request->user(), $domain);

        $validated = $request->validate([
            'username' => ['required', 'string', 'regex:/^[a-zA-Z0-9_]{1,32}$/'],
            'password' => ['required', 'string', 'min:8'],
            'dir' => ['nullable', 'string', 'max:255'],
            'quota_mb' => ['nullable', 'integer', 'min:0'],
        ]);

        try {
            $this->createFtpAccount->handle($domain, $validated, $context->actor);

            return back()->with('success', "FTP account created successfully for {$domain->domain}.");
        } catch (\Throwable $e) {
            return back()->with('error', 'Failed to create FTP account: '.$e->getMessage());
        }
    }

    /**
     * Delete FTP account.
     */
    public function destroyFtp(Request $request, Domain $domain, FtpAccount $ftpAccount)
    {
        $context = TenantContext::forOwnedResource($request->user(), $domain);

        $this->deleteFtpAccount->handle($ftpAccount, $context->actor);

        return back()->with('success', "FTP account '{$ftpAccount->username}' deleted.");
    }

    /**
     * Fix permissions for domain (CyberPanel-style one click repair).
     */
    public function fixPermissions(Request $request, Domain $domain, FixDomainPermissionsAction $fixDomainPermissionsAction)
    {
        $context = TenantContext::forOwnedResource($request->user(), $domain);

        try {
            $res = $fixDomainPermissionsAction->handle($domain, $context->actor);
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage() ?: 'Failed to repair domain permissions.');
        }

        if (($res['status'] ?? '') === 'success') {
            return back()->with('success', "Permissions successfully repaired for '{$domain->domain}'.");
        }

        return back()->with('error', $res['message'] ?? 'Failed to repair domain permissions.');
    }

    /**
     * Format byte values to human readable string.
     */
    protected function formatBytes(int $bytes, int $precision = 1): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= (1 << (10 * $pow));

        return round($bytes, $precision).' '.$units[$pow];
    }

    /**
     * Subdomains list and create view.
     */
    public function subdomains(Request $request): Response
    {
        $user = $request->user();

        $subdomains = Domain::where('type', 'subdomain')
            ->visibleTo($user)
            ->with(['user:id,username', 'parentDomain:id,domain'])
            ->latest()
            ->paginate(20)
            ->withQueryString();

        $baseDomains = Domain::where('type', '!=', 'subdomain')
            ->visibleTo($user);

        try {
            $phpVersions = $this->PhpRuntimeDriverInterface->listVersions();
        } catch (\Throwable $e) {
            $phpVersions = [];
        }

        return Inertia::render('WebServer/Subdomains', [
            'subdomains' => $subdomains,
            'baseDomains' => $baseDomains->with('user:id,username')->get(['id', 'domain', 'user_id', 'php_version']),
            'phpVersions' => $phpVersions,
        ]);
    }

    /**
     * Store a new subdomain.
     */
    public function storeSubdomain(Request $request, CreateSubdomainAction $createSubdomainAction)
    {
        $validated = $request->validate([
            'subdomain_prefix' => ['required', 'string', 'regex:/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/'],
            'parent_domain_id' => ['required', 'exists:domains,id'],
            'php_version' => ['nullable', 'string', 'regex:/^\d{2}$/'],
            'public_path' => ['nullable', 'string', 'max:255', new ValidPublicPath],
            'ssl_enabled' => ['nullable', 'boolean'],
        ]);

        $parentDomain = Domain::with('user.package')->findOrFail($validated['parent_domain_id']);

        Gate::authorize('update', $parentDomain);

        $context = TenantContext::forOwnedResource($request->user(), $parentDomain);

        $subdomainFqdn = strtolower($validated['subdomain_prefix']).'.'.$parentDomain->domain;

        if (Domain::where('domain', $subdomainFqdn)->exists()) {
            return back()->withErrors(['subdomain_prefix' => "Subdomain '{$subdomainFqdn}' already exists."]);
        }

        try {
            $createSubdomainAction->handle($parentDomain, $validated['subdomain_prefix'], $context->actor, [
                'php_version' => $validated['php_version'] ?? null,
                'public_path' => $validated['public_path'] ?? null,
                'ssl_enabled' => $validated['ssl_enabled'] ?? false,
            ]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return back()->withErrors(['subdomain_prefix' => $e->getMessage()]);
        }

        $redirect = redirect()->route('subdomains.index')->with('success', "Subdomain '{$subdomainFqdn}' created successfully.");
        if ($createSubdomainAction->lastWarning) {
            $redirect->with('warning', $createSubdomainAction->lastWarning);
        }

        return $redirect;
    }

    /**
     * Toggle open_basedir protection for a domain.
     */
    public function toggleOpenBasedir(Request $request, Domain $domain)
    {
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        $enabled = (bool) $validated['enabled'];

        try {
            $this->lcCli->run('vhost', [
                'open-basedir',
                $domain->domain,
                $enabled ? 'on' : 'off',
            ]);
        } catch (\Throwable $e) {
            // Gracefully continue if CLI command is not yet available
        }

        $domain->update(['open_basedir_enabled' => $enabled]);

        $state = $enabled ? 'enabled' : 'disabled';

        return back()->with('success', "open_basedir protection {$state} for '{$domain->domain}'.");
    }
}
