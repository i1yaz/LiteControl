<?php

declare(strict_types=1);

namespace App\Domains\Backup\Actions;

use App\Domains\Backup\Contracts\BackupDriverInterface;
use App\Domains\Backup\Jobs\RestoreBackupJob;
use App\Domains\Backup\Models\Backup;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use App\Domains\Shared\ValueObjects\SystemPath;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

class RestoreBackupAction
{
    public function __construct(
        protected ?BackupDriverInterface $backupDriver = null,
        protected ?AuditLoggerInterface $auditLogger = null
    ) {}

    public function handle(Backup $backup, User $actor, ?string $ipAddress = null): array
    {
        if (! Gate::forUser($actor)->allows('restore', $backup)) {
            throw new AuthorizationException('You are not authorized to restore this backup.');
        }

        $owner = $backup->user()->firstOrFail();
        $systemPath = new SystemPath($backup->path);
        $backup->update(['status' => 'pending']);

        ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
            'user_id' => $actor->id,
            'action' => 'backup.restore',
            'command' => "lc-cli backup restore {$systemPath->fullPath} {$owner->username}",
            'status' => 'success',
            'ip_address' => $ipAddress,
            'details' => [
                'backup_id' => $backup->id,
                'path' => $systemPath->fullPath,
                'target_username' => $owner->username,
            ],
        ]);

        RestoreBackupJob::dispatch($systemPath, $backup);

        return ['status' => 'queued', 'path' => $systemPath->fullPath];
    }
}
