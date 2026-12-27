<?php

namespace App\Domains\WebServer\Infrastructure;

use App\Domains\WebServer\Contracts\FtpDriverInterface;
use App\Support\Cli\LcCliService;

class CliFtpAdapter implements FtpDriverInterface
{
    public function __construct(
        protected ?LcCliService $lcCli = null,
    ) {}

    public function ensureDirectory(string $path): void
    {
        if (! file_exists($path)) {
            @mkdir($path, 0755, true);
        }
    }

    /**
     * @return array{uid: int, gid: int}
     */
    public function resolveUidGid(string $username): array
    {
        $uid = 5001;
        $gid = 5001;

        if (function_exists('posix_getpwnam')) {
            $pw = @posix_getpwnam($username);
            if ($pw) {
                $uid = (int) $pw['uid'];
                $gid = (int) $pw['gid'];
            }
        }

        return ['uid' => $uid, 'gid' => $gid];
    }

    /**
     * @return array<string, mixed>
     */
    public function disconnectUser(string $username): array
    {
        $cli = $this->lcCli ?? app(LcCliService::class);
        $res = $cli->run('ftp', ['disconnect', $username]);

        return is_array($res['data'] ?? null) ? $res['data'] : [];
    }
}
