<?php

declare(strict_types=1);

namespace App\Domains\Backup\Infrastructure;

use App\Domains\Backup\Contracts\BackupDriverInterface;
use App\Domains\Backup\ValueObjects\BackupFrequency;
use App\Domains\Backup\ValueObjects\RetentionCount;
use App\Domains\Shared\ValueObjects\SystemPath;
use App\Exceptions\System\LcCliException;
use App\Support\Cli\LcCliService;

class CliBackupAdapter implements BackupDriverInterface
{
    public function __construct(
        protected LcCliService $lcCli
    ) {}

    public function listBackups(string|array|null $username = null): array
    {
        if (is_array($username)) {
            $usernames = array_values(array_filter($username, static fn (mixed $u): bool => is_string($u) && $u !== ''));
            if ($usernames === []) {
                return [];
            }
            $args = array_merge(['list'], $usernames);
        } elseif (is_string($username) && $username !== '') {
            $args = ['list', $username];
        } else {
            $args = ['list'];
        }

        $res = $this->lcCli->run('backup', $args);

        if (($res['status'] ?? '') === 'success' && isset($res['data']) && is_array($res['data'])) {
            return $res['data'];
        }

        return [];
    }

    public function createBackup(string $username, bool $includeMail = false): array
    {
        $args = ['create', $username];
        if ($includeMail) {
            $args[] = '--include-mail';
        }

        $res = $this->lcCli->run('backup', $args);

        if (($res['status'] ?? '') !== 'success') {
            throw new LcCliException($res['message'] ?? "Failed to create backup for '{$username}'.", 'backup', $args, $res);
        }

        return $res['data'] ?? [];
    }

    public function restoreBackup(SystemPath $systemPath, string $username): array
    {
        $args = ['restore', $systemPath->value, $username];
        $res = $this->lcCli->run('backup', $args);

        if (($res['status'] ?? '') !== 'success') {
            throw new LcCliException($res['message'] ?? "Failed to restore backup from '{$systemPath->value}'.", 'backup', $args, $res);
        }

        return $res['data'] ?? [];
    }

    public function addSchedule(string $username, BackupFrequency $frequency, RetentionCount $retentionCount): array
    {
        $args = ['schedule', 'add', $username, $frequency->value, (string) $retentionCount->value];
        $res = $this->lcCli->run('backup', $args);

        if (($res['status'] ?? '') !== 'success') {
            throw new LcCliException($res['message'] ?? "Failed to register backup schedule for '{$username}'.", 'backup', $args, $res);
        }

        return $res['data'] ?? [];
    }

    public function removeSchedule(string $username): array
    {
        $args = ['schedule', 'remove', $username];
        $res = $this->lcCli->run('backup', $args);

        if (($res['status'] ?? '') !== 'success') {
            throw new LcCliException($res['message'] ?? "Failed to remove backup schedule for '{$username}'.", 'backup', $args, $res);
        }

        return $res['data'] ?? [];
    }
}
