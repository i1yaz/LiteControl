<?php

declare(strict_types=1);

namespace App\Domains\HostingPlans\Actions;

use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Models\Package;
use App\Domains\HostingPlans\ValueObjects\PackageName;
use App\Domains\HostingPlans\ValueObjects\ResourceQuotas;
use App\Domains\Identity\Acl\ResellerPoolGate;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use Illuminate\Validation\ValidationException;

class CreatePackageAction
{
    public function __construct(
        protected ?AuditLoggerInterface $auditLogger = null,
        protected ?ResellerPoolGate $poolGate = null,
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
        ?User $actor = null,
    ): Package {
        $resolvedActor = $actor ?? ($actorId !== null ? User::query()->find($actorId) : null);
        $resellerId = ($resolvedActor instanceof User && $resolvedActor->isReseller())
            ? (int) $resolvedActor->id
            : null;

        // Enforce scoped uniqueness (SQLite/MySQL treat NULLs as distinct in composite unique indexes).
        $nameExistsQuery = Package::query()->where('name', $name->value);
        if ($resellerId === null) {
            $nameExistsQuery->whereNull('reseller_id');
        } else {
            $nameExistsQuery->where('reseller_id', $resellerId);
        }

        if ($nameExistsQuery->exists()) {
            throw ValidationException::withMessages([
                'name' => "A hosting package named '{$name->value}' already exists in this scope.",
            ]);
        }

        $normalizedFeatures = PanelFeature::normalize(
            $features,
            $resellerId !== null ? PanelFeature::allDisabled() : PanelFeature::defaults(),
        );

        if ($resolvedActor instanceof User && $resolvedActor->isReseller()) {
            ($this->poolGate ?? app(ResellerPoolGate::class))
                ->assertPackageFeaturesAllowed($resolvedActor, $normalizedFeatures);
        }

        $attributes = array_merge(
            ['name' => $name->value],
            $quotas->toArray(),
            ['features' => $normalizedFeatures],
        );

        $package = new Package($attributes);
        $package->reseller_id = $resellerId;
        $package->save();

        ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
            'user_id' => $actorId ?? $resolvedActor?->id,
            'action' => 'package.create',
            'command' => "package add {$package->name}",
            'status' => 'success',
            'ip_address' => $ipAddress,
            'details' => array_merge($attributes, ['reseller_id' => $resellerId]),
        ]);

        return $package;
    }
}
