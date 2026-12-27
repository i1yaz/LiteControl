<?php

declare(strict_types=1);

namespace App\Domains\HostingPlans\Jobs;

use App\Domains\Identity\Contracts\UserDriverInterface;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\ValueObjects\LinuxUsername;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncUserDiskQuotaJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly int $userId,
        public readonly int $diskQuotaMb,
    ) {}

    public function handle(?UserDriverInterface $userDriver = null): void
    {
        $user = User::query()->find($this->userId);
        if (! $user || ! is_string($user->username) || trim($user->username) === '') {
            Log::warning('SyncUserDiskQuotaJob skipped: target user not found or missing username.', [
                'user_id' => $this->userId,
                'disk_quota_mb' => $this->diskQuotaMb,
            ]);

            return;
        }

        if ($user->isAdmin()) {
            return;
        }

        $driver = $userDriver ?? app(UserDriverInterface::class);

        try {
            $driver->updateQuota(new LinuxUsername($user->username), $this->diskQuotaMb);
        } catch (Throwable $e) {
            Log::warning('SyncUserDiskQuotaJob failed to sync OS disk quota for user.', [
                'user_id' => $user->id,
                'username' => $user->username,
                'disk_quota_mb' => $this->diskQuotaMb,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
