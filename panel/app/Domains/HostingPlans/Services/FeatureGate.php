<?php

declare(strict_types=1);

namespace App\Domains\HostingPlans\Services;

use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Models\Package;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use App\Domains\Shared\ValueObjects\TenantContext;
use Illuminate\Support\Facades\Log;

class FeatureGate
{
    public function __construct(
        protected ?AuditLoggerInterface $auditLogger = null,
    ) {}

    /**
     * Evaluate whether the given resource owner's plan permits a feature.
     *
     * Admins always return true (even with package_id = null).
     * Non-admins fail closed (false) when package_id = null or feature is not explicitly true.
     */
    public function allows(User $owner, PanelFeature $feature): bool
    {
        if ($owner->isAdmin()) {
            return true;
        }

        $package = $this->resolvePackage($owner);
        if (! $package instanceof Package) {
            return false;
        }

        return $package->hasFeature($feature);
    }

    /**
     * Resolve the full canonical feature map (PanelFeature => bool) for a user.
     *
     * @return array<string, bool>
     */
    public function forUser(User $owner): array
    {
        if ($owner->isAdmin()) {
            return PanelFeature::allEnabled();
        }

        $package = $this->resolvePackage($owner);
        if (! $package instanceof Package) {
            return PanelFeature::allDisabled();
        }

        return $package->resolvedFeatures();
    }

    /**
     * Enforce a feature requirement against $context->owner.
     *
     * If $context->actor is an Admin and $allowAdminOverride is true when $context->owner lacks
     * the feature, permit the operation and emit a structured log + audit entry (when $recordAudit is true).
     */
    public function authorize(
        TenantContext $context,
        PanelFeature $feature,
        bool $allowAdminOverride = true,
        bool $recordAudit = true,
        ?string $ipAddress = null,
    ): void {
        if ($this->allows($context->owner, $feature)) {
            return;
        }

        if ($context->actor->isAdmin() && $allowAdminOverride) {
            if ($recordAudit) {
                $details = [
                    'admin_feature_override' => true,
                    'feature' => $feature->value,
                    'actor_id' => $context->actor->id,
                    'owner_id' => $context->owner->id,
                    'owner_package_id' => $context->owner->package_id,
                ];

                Log::warning('Admin feature override applied.', $details);

                ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
                    'user_id' => $context->actor->id,
                    'action' => 'feature.admin_override',
                    'command' => "feature override {$feature->value} owner:{$context->owner->id}",
                    'status' => 'warning',
                    'ip_address' => $ipAddress ?? request()?->ip(),
                    'details' => $details,
                ]);
            }

            return;
        }

        abort(403, "Feature '{$feature->label()}' is not enabled on this hosting package.");
    }

    /**
     * Isolated package lookup so swapping to a dedicated FeatureList relation later is a one-line change.
     */
    private function resolvePackage(User $owner): ?Package
    {
        $owner->loadMissing('package');

        return $owner->package;
    }
}
