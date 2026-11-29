<?php

declare(strict_types=1);

namespace App\Domains\HostingPlans\Actions;

use App\Domains\HostingPlans\Models\Package;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use DomainException;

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
        if ($package->users()->exists()) {
            throw new DomainException("Cannot delete package '{$package->name}' because it still has assigned users.");
        }

        $name = $package->name;
        $package->delete();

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
