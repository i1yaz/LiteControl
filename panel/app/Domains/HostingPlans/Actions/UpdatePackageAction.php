<?php

declare(strict_types=1);

namespace App\Domains\HostingPlans\Actions;

use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Jobs\SyncUserPackageCapabilitiesJob;
use App\Domains\HostingPlans\Models\Package;
use App\Domains\HostingPlans\ValueObjects\PackageName;
use App\Domains\HostingPlans\ValueObjects\ResourceQuotas;
use App\Domains\Shared\Contracts\AuditLoggerInterface;

class UpdatePackageAction
{
    public function __construct(
        protected ?AuditLoggerInterface $auditLogger = null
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
    ): Package {
        $previousFeatures = $package->resolvedFeatures();

        $attributes = array_merge(['name' => $name->value], $quotas->toArray());
        if ($features !== null) {
            $attributes['features'] = PanelFeature::normalize($features, $previousFeatures);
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
            'user_id' => $actorId,
            'action' => 'package.update',
            'command' => "package update {$package->name}",
            'status' => 'success',
            'ip_address' => $ipAddress,
            'details' => $attributes,
        ]);

        return $package;
    }
}
