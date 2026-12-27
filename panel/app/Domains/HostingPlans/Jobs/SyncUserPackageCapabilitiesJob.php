<?php

declare(strict_types=1);

namespace App\Domains\HostingPlans\Jobs;

use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\Identity\Models\User;
use App\Domains\Mail\Contracts\MailServerDriverInterface;
use App\Domains\Mail\Models\MailAccount;
use App\Domains\Mail\Models\MailDomain;
use App\Domains\Shared\Contracts\ModuleRegistryQueryInterface;
use App\Domains\WebServer\Contracts\FtpDriverInterface;
use App\Domains\WebServer\Models\FtpAccount;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncUserPackageCapabilitiesJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * @param  list<string>  $revokedFeatures  Canonical PanelFeature string values revoked for this user.
     */
    public function __construct(
        public readonly int $userId,
        public readonly array $revokedFeatures,
    ) {}

    public function handle(): void
    {
        if ($this->revokedFeatures === []) {
            return;
        }

        $user = User::query()->find($this->userId);
        if (! $user || ! is_string($user->username) || trim($user->username) === '') {
            Log::warning('SyncUserPackageCapabilitiesJob skipped: target user not found or missing username.', [
                'user_id' => $this->userId,
                'revoked_features' => $this->revokedFeatures,
            ]);

            return;
        }

        if ($user->isAdmin()) {
            return;
        }

        $revoked = array_values(array_unique($this->revokedFeatures));

        if (in_array(PanelFeature::Ftp->value, $revoked, true)) {
            $this->revokeFtpAccess($user);
        }

        if (in_array(PanelFeature::Mail->value, $revoked, true)) {
            $this->revokeMailAccess($user);
        }
    }

    private function revokeFtpAccess(User $user): void
    {
        $ftpUsernames = FtpAccount::query()
            ->where('user_id', $user->id)
            ->pluck('username')
            ->all();

        $suspendedCount = FtpAccount::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->update(['status' => 'suspended']);

        $ftpDriver = app(FtpDriverInterface::class);
        $disconnectedCount = 0;

        foreach ($ftpUsernames as $ftpUsername) {
            if (! is_string($ftpUsername) || trim($ftpUsername) === '') {
                continue;
            }

            try {
                $ftpDriver->disconnectUser($ftpUsername);
                $disconnectedCount++;
            } catch (Throwable $e) {
                Log::warning('SyncUserPackageCapabilitiesJob: failed to disconnect active FTP session.', [
                    'user_id' => $user->id,
                    'username' => $user->username,
                    'ftp_username' => $ftpUsername,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Log::info('SyncUserPackageCapabilitiesJob: suspended active FTP accounts.', [
            'user_id' => $user->id,
            'username' => $user->username,
            'feature' => PanelFeature::Ftp->value,
            'suspended_ftp_accounts' => $suspendedCount,
            'disconnected_ftp_users' => $disconnectedCount,
        ]);
    }

    private function revokeMailAccess(User $user): void
    {
        $mailDomainIds = MailDomain::query()
            ->where('user_id', $user->id)
            ->pluck('id');

        if ($mailDomainIds->isEmpty()) {
            return;
        }

        $activeEmails = MailAccount::query()
            ->whereIn('mail_domain_id', $mailDomainIds)
            ->where('active', true)
            ->pluck('email')
            ->all();

        $suspendedCount = MailAccount::query()
            ->whereIn('mail_domain_id', $mailDomainIds)
            ->where('active', true)
            ->update(['active' => false]);

        $evictedCount = 0;
        $mailCoreActive = app(ModuleRegistryQueryInterface::class)->isActive('mail_core');

        if ($mailCoreActive && $activeEmails !== []) {
            $mailDriver = app(MailServerDriverInterface::class);
            foreach ($activeEmails as $email) {
                if (! is_string($email) || trim($email) === '') {
                    continue;
                }

                try {
                    $mailDriver->evictSession($email);
                    $evictedCount++;
                } catch (Throwable $e) {
                    Log::warning('SyncUserPackageCapabilitiesJob: failed to evict active mail session.', [
                        'user_id' => $user->id,
                        'username' => $user->username,
                        'email' => $email,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        Log::info('SyncUserPackageCapabilitiesJob: suspended active mail accounts.', [
            'user_id' => $user->id,
            'username' => $user->username,
            'feature' => PanelFeature::Mail->value,
            'suspended_mail_accounts' => $suspendedCount,
            'evicted_mail_sessions' => $evictedCount,
        ]);
    }
}
