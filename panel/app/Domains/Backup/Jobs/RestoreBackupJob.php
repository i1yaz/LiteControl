<?php

declare(strict_types=1);

namespace App\Domains\Backup\Jobs;

use App\Domains\Backup\Contracts\BackupDriverInterface;
use App\Domains\Backup\Models\Backup;
use App\Domains\Shared\Events\BackupRestored;
use App\Domains\Shared\ValueObjects\SystemPath;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class RestoreBackupJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly SystemPath $systemPath,
        public readonly ?Backup $backup = null,
    ) {
        $this->afterCommit();
    }

    public function handle(BackupDriverInterface $backupDriver): void
    {
        if ($this->backup === null) {
            Log::warning('Aborted backup restore job without Backup model.');

            return;
        }

        $owner = $this->backup->user()->first();
        if (! $owner || ! $owner->isActive() || empty($owner->username)) {
            $this->backup->update(['status' => 'failed']);

            Log::warning('Aborted backup restore job for inactive or missing owner.', [
                'backup_id' => $this->backup->id,
                'owner_id' => $this->backup->user_id,
                'owner_status' => $owner?->status,
            ]);

            return;
        }

        $this->backup->update(['status' => 'provisioning']);

        try {
            $backupDriver->restoreBackup($this->systemPath, $owner->username);
            $this->backup->update(['status' => 'active']);
            BackupRestored::dispatch($this->systemPath->fullPath, $this->backup->id);
        } catch (\Throwable $e) {
            $this->backup->update(['status' => 'failed']);
            throw $e;
        }
    }
}
