<?php

declare(strict_types=1);

namespace App\Domains\HostingPlans\Actions;

use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Models\Package;
use App\Domains\HostingPlans\ValueObjects\PackageName;
use App\Domains\HostingPlans\ValueObjects\ResourceQuotas;
use App\Domains\Shared\Contracts\AuditLoggerInterface;

class CreatePackageAction
{
    public function __construct(
        protected ?AuditLoggerInterface $auditLogger = null
    ) {}

    /**
     * @param  array<string, mixed>|null  $features
     */
    public function handle(
        PackageName $name,
        ResourceQuotas $quotas,
        ?int $actorId,
        ?string $ipAddress,
        ?array $features = null,
    ): Package {
        $attributes = array_merge(
            ['name' => $name->value],
            $quotas->toArray(),
            ['features' => PanelFeature::normalize($features, PanelFeature::defaults())],
        );

        $package = Package::create($attributes);

        ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
            'user_id' => $actorId,
            'action' => 'package.create',
            'command' => "package add {$package->name}",
            'status' => 'success',
            'ip_address' => $ipAddress,
            'details' => $attributes,
        ]);

        return $package;
    }
}
