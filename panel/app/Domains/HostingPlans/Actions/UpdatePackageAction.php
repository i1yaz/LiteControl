<?php

declare(strict_types=1);

namespace App\Domains\HostingPlans\Actions;

use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Jobs\SyncUserPackageCapabilitiesJob;
use App\Domains\HostingPlans\Models\Package;
use App\Domains\HostingPlans\ValueObjects\PackageName;
use App\Domains\HostingPlans\ValueObjects\ResourceQuotas;
use App\Domains\Identity\Acl\ResellerPoolGate;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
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
        $attributes = array_merge(['name' => $name->value], $quotas->toArray());

        if ($features !== null) {
            $normalizedFeatures = PanelFeature::normalize($features, $previousFeatures);
            $attributes['features'] = $normalizedFeatures;
        } else {
            $normalizedFeatures = $previousFeatures;
        }

        if ($resolvedActor instanceof User && $resolvedActor->isReseller()) {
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
            $package->users()->select('id')->chunkById(100, function ($users) use ($revokedOsFeatures): void {
                foreach ($users as $user) {
                    SyncUserPackageCapabilitiesJob::dispatch((int) $user->id, $revokedOsFeatures);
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
