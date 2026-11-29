<?php

namespace App\Domains\WebServer\Actions;

use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Services\FeatureGate;
use App\Domains\HostingPlans\Services\QuotaGate;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use App\Domains\Shared\ValueObjects\TenantContext;
use App\Domains\WebServer\Contracts\FtpDriverInterface;
use App\Domains\WebServer\Models\Domain;
use App\Domains\WebServer\Models\FtpAccount;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class CreateFtpAccountAction
{
    public function __construct(
        protected FtpDriverInterface $ftpDriver,
        protected ?AuditLoggerInterface $auditLogger = null,
        protected ?FeatureGate $featureGate = null,
        protected ?QuotaGate $quotaGate = null,
    ) {}

    /**
     * Create an FTP account tied to a domain.
     *
     * @throws RuntimeException
     */
    public function handle(Domain $domain, array $data, ?User $actor = null): FtpAccount
    {
        $actor = $actor ?? Auth::user() ?? $domain->user;
        $user = $domain->user;
        $context = new TenantContext(actor: $actor, owner: $user);

        $featureGate = $this->featureGate ?? app(FeatureGate::class);
        $quotaGate = $this->quotaGate ?? app(QuotaGate::class);

        $featureGate->authorize($context, PanelFeature::Ftp);
        $quotaGate->assertCanCreate(
            context: $context,
            resourceType: QuotaGate::RESOURCE_FTP_ACCOUNTS,
            currentActiveCount: $quotaGate->activeFtpAccountCount($user),
            errorField: 'username',
        );

        $rawUsername = strtolower(trim($data['username']));
        $prefix = $user->username.'_';
        $finalUsername = str_starts_with($rawUsername, $prefix) ? $rawUsername : $prefix.$rawUsername;

        if (FtpAccount::where('username', $finalUsername)->exists()) {
            throw new RuntimeException("FTP user '{$finalUsername}' already exists.");
        }

        $rawSubdir = trim($data['dir'] ?? '', ' /\\');
        $domainBase = "/home/{$user->username}/{$domain->domain}";
        $fullFtpDir = empty($rawSubdir) ? "{$domainBase}/public_html" : "{$domainBase}/public_html/{$rawSubdir}";

        $this->ftpDriver->ensureDirectory($fullFtpDir);
        ['uid' => $uid, 'gid' => $gid] = $this->ftpDriver->resolveUidGid($user->username);

        $passwordHash = password_hash($data['password'], PASSWORD_DEFAULT);

        return DB::transaction(function () use ($user, $domain, $finalUsername, $passwordHash, $uid, $gid, $fullFtpDir, $data, $actor) {
            $ftpAccount = new FtpAccount([
                'domain_id' => $domain->id,
                'username' => $finalUsername,
                'password_hash' => $passwordHash,
                'uid' => $uid,
                'gid' => $gid,
                'dir' => $fullFtpDir,
                'quota_mb' => (int) ($data['quota_mb'] ?? 0),
                'status' => 'active',
            ]);
            $ftpAccount->user_id = $user->id;
            $ftpAccount->save();

            $this->auditLogger?->log([
                'user_id' => $actor->id,
                'action' => 'ftp.create',
                'command' => "ftp create {$finalUsername}",
                'status' => 'success',
                'ip_address' => request()->ip(),
                'details' => [
                    'username' => $finalUsername,
                    'domain' => $domain->domain,
                    'dir' => $fullFtpDir,
                ],
            ]);

            return $ftpAccount;
        });
    }
}
