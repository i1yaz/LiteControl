<?php

declare(strict_types=1);

namespace App\Domains\Identity\Actions;

use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Jobs\SyncUserPackageCapabilitiesJob;
use App\Domains\HostingPlans\Models\Package;
use App\Domains\Identity\Contracts\UserDriverInterface;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\ValueObjects\LinuxUsername;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use Illuminate\Support\Facades\DB;

class UpdateUserAction
{
    public function __construct(
        protected UserDriverInterface $userDriver,
        protected ?AuditLoggerInterface $auditLogger = null
    ) {}

    /**
     * Update user profile, package quota, and SSH keys.
     *
     * @param  array<string, mixed>  $data
     */
    public function handle(User $user, array $data, ?User $actor = null, ?string $ipAddress = null): User
    {
        $username = new LinuxUsername($user->username);
        $previousPackage = $user->package;
        $packageChanged = (int) $user->package_id !== (int) $data['package_id'];
        $newPackage = null;

        if ($packageChanged) {
            $newPackage = Package::findOrFail($data['package_id']);
            $this->userDriver->updateQuota($username, (int) $newPackage->disk_quota_mb);
        }

        $newKey = $data['ssh_public_key'] ?? null;
        $keyChanged = $newKey !== $user->ssh_public_key;

        if ($keyChanged) {
            $this->userDriver->updateSshKey($username, $newKey);
        }

        DB::transaction(function () use ($user, $data, $packageChanged, $newPackage, $keyChanged, $newKey) {
            $user->name = $data['name'];
            $user->email = $data['email'];

            if (! empty($data['password'])) {
                $user->password = $data['password'];
            }

            if ($packageChanged && $newPackage) {
                $user->package_id = $newPackage->id;
            }

            if ($keyChanged) {
                $user->ssh_public_key = $newKey;
            }

            $user->save();
        });

        if ($packageChanged && $newPackage instanceof Package && ! $user->isAdmin()) {
            $revokedOsFeatures = [];
            foreach (PanelFeature::osBacked() as $osFeature) {
                $wasEnabled = $previousPackage instanceof Package && $previousPackage->hasFeature($osFeature);
                $isEnabled = $newPackage->hasFeature($osFeature);
                if ($wasEnabled && ! $isEnabled) {
                    $revokedOsFeatures[] = $osFeature->value;
                }
            }

            if ($revokedOsFeatures !== []) {
                SyncUserPackageCapabilitiesJob::dispatch((int) $user->id, $revokedOsFeatures);
            }
        }

        if ($actor) {
            ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
                'user_id' => $actor->id,
                'action' => 'user.update',
                'command' => "lc-cli user update {$user->username}",
                'status' => 'success',
                'ip_address' => $ipAddress,
                'details' => ['username' => $user->username, 'package_id' => $user->package_id],
            ]);
        }

        return $user;
    }
}
