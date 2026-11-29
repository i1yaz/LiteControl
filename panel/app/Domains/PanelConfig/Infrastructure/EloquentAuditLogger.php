<?php

namespace App\Domains\PanelConfig\Infrastructure;

use App\Domains\PanelConfig\Models\AuditLog;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use Illuminate\Support\Facades\Auth;

class EloquentAuditLogger implements AuditLoggerInterface
{
    /**
     * Record an audit log entry.
     * Automatically stamps both actor (user_id = impersonator) and impersonated_user_id
     * whenever an active impersonation session is in progress.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function log(array $attributes): void
    {
        if (! array_key_exists('impersonated_user_id', $attributes) && app()->bound('session.store')) {
            $impersonatorId = session('impersonator_id');
            $currentAuthId = Auth::id();

            if ($impersonatorId !== null && $currentAuthId !== null && (int) $impersonatorId !== (int) $currentAuthId) {
                $attributes['user_id'] = (int) $impersonatorId;
                $attributes['impersonated_user_id'] = (int) $currentAuthId;
            }
        }

        AuditLog::create($attributes);
    }
}
