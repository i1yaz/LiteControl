<?php

declare(strict_types=1);

namespace App\Domains\ServerOps\Queries;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;

class QueueWorkerStatusQuery
{
    public const CACHE_KEY = 'server_ops.queue_worker_status';

    public const CACHE_TTL_SECONDS = 30;

    /**
     * Return lightweight cached status of the litecontrol-worker systemd service.
     *
     * @return array{status: 'running'|'failed'|'stopped'|'unknown', running: bool, raw_state: string}
     */
    public function get(): array
    {
        return Cache::remember(
            self::CACHE_KEY,
            now()->addSeconds(self::CACHE_TTL_SECONDS),
            fn (): array => $this->probe()
        );
    }

    public function forgetCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Probe systemd without sudo (sub-millisecond D-Bus check).
     *
     * @return array{status: 'running'|'failed'|'stopped'|'unknown', running: bool, raw_state: string}
     */
    protected function probe(): array
    {
        if (PHP_OS_FAMILY === 'Windows' || (bool) env('LC_DEV_MOCK', false)) {
            return [
                'status' => 'running',
                'running' => true,
                'raw_state' => 'active',
            ];
        }

        try {
            $result = Process::timeout(2)->run(['systemctl', 'is-active', 'litecontrol-worker']);
            $raw = strtolower(trim($result->output()));
        } catch (\Throwable) {
            return [
                'status' => 'unknown',
                'running' => false,
                'raw_state' => 'unknown',
            ];
        }

        return match ($raw) {
            'active' => [
                'status' => 'running',
                'running' => true,
                'raw_state' => 'active',
            ],
            'failed', 'activating' => [
                'status' => 'failed',
                'running' => false,
                'raw_state' => $raw,
            ],
            'inactive', 'deactivating' => [
                'status' => 'stopped',
                'running' => false,
                'raw_state' => $raw,
            ],
            default => [
                'status' => 'unknown',
                'running' => false,
                'raw_state' => $raw !== '' ? $raw : 'unknown',
            ],
        };
    }
}
