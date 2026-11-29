<?php

declare(strict_types=1);

namespace App\Domains\HostingPlans\Jobs;

use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\Identity\Contracts\UserDriverInterface;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\ValueObjects\LinuxUsername;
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

    public function handle(UserDriverInterface $userDriver): void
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

        if (in_array(PanelFeature::SshAccess->value, $revoked, true)) {
            $this->revokeSshAccess($user, $userDriver);
        }

        if (in_array(PanelFeature::Ftp->value, $revoked, true)) {
            $this->revokeFtpAccess($user);
        }

        if (in_array(PanelFeature::Cron->value, $revoked, true)) {
            $this->revokeCronAccess($user);
        }
    }

    private function revokeSshAccess(User $user, UserDriverInterface $userDriver): void
    {
        // Non-destructive: clear OS-level authorized_keys without wiping users.ssh_public_key in DB
        // so re-enabling SshAccess later can restore the user's saved key cleanly.
        try {
            $userDriver->updateSshKey(new LinuxUsername($user->username), null);
        } catch (Throwable $e) {
            Log::error('SyncUserPackageCapabilitiesJob: failed to clear OS SSH authorized keys.', [
                'user_id' => $user->id,
                'username' => $user->username,
                'error' => $e->getMessage(),
            ]);
        }

        // TODO: Invoke `lc-cli user set-shell <username> /usr/sbin/nologin` once the Go daemon supports shell toggling.
        Log::info('SyncUserPackageCapabilitiesJob: revoked OS SSH access.', [
            'user_id' => $user->id,
            'username' => $user->username,
            'feature' => PanelFeature::SshAccess->value,
        ]);
    }

    private function revokeFtpAccess(User $user): void
    {
        $suspendedCount = FtpAccount::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->update(['status' => 'suspended']);

        // TODO: Invoke `lc-cli ftp disconnect <username>` to terminate active Pure-FTPd sessions once built.
        Log::info('SyncUserPackageCapabilitiesJob: suspended active FTP accounts.', [
            'user_id' => $user->id,
            'username' => $user->username,
            'feature' => PanelFeature::Ftp->value,
            'suspended_ftp_accounts' => $suspendedCount,
        ]);
    }

    private function revokeCronAccess(User $user): void
    {
        // TODO: Invoke `lc-cli cron pause <username>` to suspend user crontab entries once Cron daemon adapter is built.
        Log::info('SyncUserPackageCapabilitiesJob: cron access revocation queued for OS reconciliation.', [
            'user_id' => $user->id,
            'username' => $user->username,
            'feature' => PanelFeature::Cron->value,
        ]);
    }
}
