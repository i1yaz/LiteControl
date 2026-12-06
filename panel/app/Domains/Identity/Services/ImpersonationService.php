<?php

declare(strict_types=1);

namespace App\Domains\Identity\Services;

use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ImpersonationService
{
    public const SESSION_KEY = 'impersonator_id';

    public function __construct(
        protected ?AuditLoggerInterface $auditLogger = null,
    ) {}

    /**
     * Start an impersonation session from $actor into $target.
     *
     * - Forbids nested impersonation (403).
     * - Enforces UserPolicy::impersonate (blocks impersonating Admins, other Resellers, or foreign users; checks UsersImpersonate ACL).
     * - Records dual-ID audit log (user_id = actor, impersonated_user_id = target).
     */
    public function start(Request $request, User $actor, User $target): void
    {
        if ($request->session()->has(self::SESSION_KEY)) {
            abort(403, 'Nested impersonation is forbidden. Stop the current impersonation session first.');
        }

        if ($actor->cannot('impersonate', $target)) {
            abort(403, 'You are not authorized to impersonate this user account.');
        }

        ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
            'user_id' => $actor->id,
            'impersonated_user_id' => $target->id,
            'action' => 'user.impersonate.start',
            'command' => "impersonate start {$target->username}",
            'status' => 'success',
            'ip_address' => $request->ip(),
            'details' => [
                'actor_id' => $actor->id,
                'actor_username' => $actor->username,
                'impersonated_user_id' => $target->id,
                'impersonated_username' => $target->username,
            ],
        ]);

        $request->session()->put(self::SESSION_KEY, (int) $actor->id);
        Auth::login($target);
    }

    /**
     * Stop the active impersonation session and restore the original actor.
     */
    public function stop(Request $request): ?User
    {
        $impersonatorId = $request->session()->get(self::SESSION_KEY);
        if (! $impersonatorId) {
            return null;
        }

        $impersonator = User::query()->findOrFail((int) $impersonatorId);
        $impersonated = $request->user();

        $request->session()->forget(self::SESSION_KEY);

        if (! $impersonator->isEffectivelyActive()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return null;
        }

        Auth::login($impersonator);

        ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
            'user_id' => $impersonator->id,
            'impersonated_user_id' => $impersonated?->id,
            'action' => 'user.impersonate.stop',
            'command' => 'impersonate stop '.($impersonated?->username ?? 'unknown'),
            'status' => 'success',
            'ip_address' => $request->ip(),
            'details' => [
                'actor_id' => $impersonator->id,
                'actor_username' => $impersonator->username,
                'impersonated_user_id' => $impersonated?->id,
                'impersonated_username' => $impersonated?->username,
            ],
        ]);

        return $impersonator;
    }
}
