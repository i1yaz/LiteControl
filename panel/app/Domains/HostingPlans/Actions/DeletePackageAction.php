<?php

declare(strict_types=1);

namespace App\Domains\HostingPlans\Actions;

use App\Domains\HostingPlans\Models\Package;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use DomainException;
use Illuminate\Support\Facades\DB;

class DeletePackageAction
{
    public function __construct(
        protected ?AuditLoggerInterface $auditLogger = null
    ) {}

    public function handle(
        Package $package,
        ?int $actorId,
        ?string $ipAddress,
    ): string {
        $name = DB::transaction(function () use ($package): string {
            $lockedPackage = Package::query()->whereKey($package->getKey())->lockForUpdate()->first();
            if (! $lockedPackage instanceof Package) {
                throw new DomainException("Package '{$package->name}' no longer exists.");
            }

            if ($lockedPackage->users()->exists()) {
                throw new DomainException("Cannot delete package '{$lockedPackage->name}' because it still has assigned users.");
            }

            $packageName = $lockedPackage->name;
            $lockedPackage->delete();

            return $packageName;
        });

        ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
            'user_id' => $actorId,
            'action' => 'package.delete',
            'command' => "package delete {$name}",
            'status' => 'success',
            'ip_address' => $ipAddress,
            'details' => ['name' => $name],
        ]);

        return $name;
    }
}
