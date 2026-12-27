<?php

namespace App\Domains\WebServer\Contracts;

interface FtpDriverInterface
{
    public function ensureDirectory(string $path): void;

    /**
     * @return array{uid: int, gid: int}
     */
    public function resolveUidGid(string $username): array;

    /**
     * Terminate active Pure-FTPd sessions for the given FTP account username.
     *
     * @return array<string, mixed>
     */
    public function disconnectUser(string $username): array;
}
