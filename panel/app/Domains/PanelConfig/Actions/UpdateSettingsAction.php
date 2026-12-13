<?php

namespace App\Domains\PanelConfig\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\ServerOps\Contracts\ServerDriverInterface;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use App\Exceptions\System\LcCliException;

class UpdateSettingsAction
{
    public function __construct(
        protected ServerDriverInterface $serverCli,
        protected ?AuditLoggerInterface $auditLogger = null
    ) {}

    /**
     * Update general panel/server settings.
     *
     * Note: Only `timezone` mutates host state (via ServerDriverInterface::setTimezone).
     * `panel_name`, `admin_email`, and `default_php` are retained for UI compatibility
     * with Settings.vue and recorded as audit-only metadata.
     *
     * @param  array<string, mixed>  $validated
     *
     * @throws LcCliException
     */
    public function handle(array $validated, ?User $actor = null, ?string $ipAddress = null): void
    {
        // Only timezone mutates host state via ServerDriverInterface
        $this->serverCli->setTimezone($validated['timezone']);

        $auditDetails = array_intersect_key(
            $validated,
            array_flip(['panel_name', 'admin_email', 'timezone', 'default_php'])
        );

        ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
            'user_id' => $actor?->id,
            'action' => 'update_settings',
            'command' => 'configuration.settings',
            'status' => 'success',
            'ip_address' => $ipAddress,
            'details' => json_encode($auditDetails),
        ]);
    }
}
