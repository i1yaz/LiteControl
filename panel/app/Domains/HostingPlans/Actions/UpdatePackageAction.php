<?php

declare(strict_types=1);

namespace App\Domains\HostingPlans\Actions;

use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Jobs\SyncUserDiskQuotaJob;
use App\Domains\HostingPlans\Jobs\SyncUserPackageCapabilitiesJob;
use App\Domains\HostingPlans\Models\Package;
use App\Domains\HostingPlans\ValueObjects\PackageName;
use App\Domains\HostingPlans\ValueObjects\ResourceQuotas;
use App\Domains\Identity\Acl\Models\ResellerProfile;
use App\Domains\Identity\Acl\ResellerPoolGate;
use App\Domains\Identity\Enums\UserRole;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdatePackageAction
{
    public function __construct(
        protected ?AuditLoggerInterface $auditLogger = null,
        protected ?ResellerPoolGate $poolGate = null,
    ) {}

    /**
     * @param  array<string, mixed>|null  $features
     */
    public function handle(
        Package $package,
        PackageName $name,
        ResourceQuotas $quotas,
        ?int $actorId,
        ?string $ipAddress,
        ?array $features = null,
        ?User $actor = null,
    ): Package {
        $resolvedActor = $actor ?? ($actorId !== null ? User::query()->find($actorId) : null);

        // Enforce scoped name uniqueness within package's reseller_id scope.
        $nameExistsQuery = Package::query()
            ->where('name', $name->value)
            ->whereKeyNot($package->id);
        if ($package->reseller_id === null) {
            $nameExistsQuery->whereNull('reseller_id');
        } else {
            $nameExistsQuery->where('reseller_id', $package->reseller_id);
        }

        if ($nameExistsQuery->exists()) {
            throw ValidationException::withMessages([
                'name' => "A hosting package named '{$name->value}' already exists in this scope.",
            ]);
        }

        $previousFeatures = $package->resolvedFeatures();
        $previousDiskQuotaMb = (int) $package->disk_quota_mb;
        $attributes = array_merge(['name' => $name->value], $quotas->toArray());

        if ($features !== null) {
            $normalizedFeatures = PanelFeature::normalize($features, $previousFeatures);
            $attributes['features'] = $normalizedFeatures;
        } else {
            $normalizedFeatures = $previousFeatures;
        }

        DB::transaction(function () use ($resolvedActor, $package, $quotas, $normalizedFeatures, $attributes): void {
            if ($resolvedActor instanceof User && $resolvedActor->isReseller()) {
                // Serialize concurrent reseller pool checks & package updates using the same lock key
                // as CreateUserAction / UpdateUserAction to prevent TOCTOU pool-cap bypass.
                ResellerProfile::query()->where('user_id', $resolvedActor->id)->lockForUpdate()->first();

                $poolGate = $this->poolGate ?? app(ResellerPoolGate::class);
                $poolGate->assertPackageFeaturesAllowed($resolvedActor, $normalizedFeatures);
                $poolGate->assertPackageQuotaUpdateAllowed(
                    reseller: $resolvedActor,
                    package: $package,
                    newDiskQuotaMb: $quotas->diskQuotaMb,
                    newBandwidthMb: $quotas->bandwidthMb,
                );
            }

            $package->update($attributes);
        });

        // Dispatch queued OS side-effect jobs only after the transaction commits.
        $updatedFeatures = $package->resolvedFeatures();
        $revokedOsFeatures = [];
        foreach (PanelFeature::osBacked() as $osFeature) {
            $wasEnabled = ($previousFeatures[$osFeature->value] ?? false) === true;
            $isEnabled = ($updatedFeatures[$osFeature->value] ?? false) === true;
            if ($wasEnabled && ! $isEnabled) {
                $revokedOsFeatures[] = $osFeature->value;
            }
        }

        if ($revokedOsFeatures !== []) {
            $package->users()
                ->where('role', '!=', UserRole::Admin->value)
                ->select('id')
                ->chunkById(100, function ($users) use ($revokedOsFeatures): void {
                    foreach ($users as $user) {
                        SyncUserPackageCapabilitiesJob::dispatch((int) $user->id, $revokedOsFeatures);
                    }
                });
        }

        if ($previousDiskQuotaMb !== $quotas->diskQuotaMb) {
            $package->users()
                ->where('role', '!=', UserRole::Admin->value)
                ->select('id')
                ->chunkById(100, function ($users) use ($quotas): void {
                    foreach ($users as $user) {
                        SyncUserDiskQuotaJob::dispatch((int) $user->id, $quotas->diskQuotaMb);
                    }
                });
        }

        ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
            'user_id' => $actorId ?? $resolvedActor?->id,
            'action' => 'package.update',
            'command' => "package update {$package->name}",
            'status' => 'success',
            'ip_address' => $ipAddress,
            'details' => $attributes,
        ]);

        return $package;
    }
}
