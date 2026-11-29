<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Services\FeatureGate;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\TenantOwned;
use App\Domains\Shared\ValueObjects\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePackageFeature
{
    public function __construct(
        private readonly FeatureGate $featureGate,
    ) {}

    /**
     * Enforce a PanelFeature either against the authenticated user (self-scoped: `feature:databases`)
     * or against a bound route resource's owner (`feature:atomic_deployment,domain`).
     */
    public function handle(
        Request $request,
        Closure $next,
        string $featureValue,
        ?string $routeParam = null,
    ): Response {
        $actor = $request->user();
        if (! $actor instanceof User) {
            abort(401);
        }

        $feature = PanelFeature::from($featureValue);
        $context = $this->resolveContext($request, $actor, $routeParam);

        // Audit admin overrides only on mutating requests to avoid spamming audit_logs on GET page loads.
        $recordAudit = ! $request->isMethodSafe();

        $this->featureGate->authorize(
            context: $context,
            feature: $feature,
            allowAdminOverride: true,
            recordAudit: $recordAudit,
            ipAddress: $request->ip(),
        );

        return $next($request);
    }

    private function resolveContext(Request $request, User $actor, ?string $routeParam): TenantContext
    {
        if ($routeParam !== null && $routeParam !== '') {
            $target = $request->route($routeParam);

            if ($target instanceof TenantOwned) {
                return TenantContext::forOwnedResource($actor, $target);
            }

            if (is_object($target) && method_exists($target, 'mailDomain')) {
                $parent = $target->mailDomain;
                if ($parent instanceof TenantOwned) {
                    return TenantContext::forOwnedResource($actor, $parent);
                }
            }
        }

        $owner = $actor->effectiveAccountOwner();
        if (! $owner instanceof User) {
            abort(403, 'Active account ownership could not be resolved.');
        }

        return new TenantContext(actor: $actor, owner: $owner);
    }
}
