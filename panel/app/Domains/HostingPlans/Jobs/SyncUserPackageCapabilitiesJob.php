<?php

declare(strict_types=1);

namespace App\Domains\HostingPlans\Jobs;

use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\Identity\Models\User;
use App\Domains\WebServer\Models\FtpAccount;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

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
}
