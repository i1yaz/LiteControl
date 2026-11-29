<?php

declare(strict_types=1);

namespace App\Domains\Identity\Actions;

use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\Identity\Acl\Models\ResellerProfile;
use App\Domains\Identity\Enums\UserRole;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class UpsertResellerProfileAction
{
    public function __construct(
        protected ?AuditLoggerInterface $auditLogger = null,
    ) {}

    /**
     * Promote an eligible account to Reseller (ensuring reseller_id = null) and create/update its ResellerProfile.
     *
     * @param  array<string, mixed>  $data
     */
    public function handle(User $user, array $data, ?User $actor = null, ?string $ipAddress = null): ResellerProfile
    {
        if ($user->isAdmin()) {
            throw new InvalidArgumentException('Administrator accounts cannot be converted into resellers.');
        }

        if ($user->isTeamMember()) {
            throw new InvalidArgumentException('Team member accounts cannot be promoted to resellers.');
        }

        $allowedFeatures = $data['allowed_features'] ?? PanelFeature::defaults();
        if (is_array($allowedFeatures) && ! array_is_list($allowedFeatures)) {
            $allowedFeatures = PanelFeature::normalize($allowedFeatures, PanelFeature::allDisabled());
        }

        $overrides = [
            'grant' => array_values(array_unique(array_filter(
                is_array($data['permission_overrides']['grant'] ?? null) ? $data['permission_overrides']['grant'] : [],
                'is_string',
            ))),
            'revoke' => array_values(array_unique(array_filter(
                is_array($data['permission_overrides']['revoke'] ?? null) ? $data['permission_overrides']['revoke'] : [],
                'is_string',
            ))),
        ];

        $profile = DB::transaction(function () use ($user, $data, $allowedFeatures, $overrides, $actor, $ipAddress): ResellerProfile {
            if (! $user->isReseller() || $user->reseller_id !== null) {
                $user->role = UserRole::Reseller;
                $user->reseller_id = null;
                $user->save();
            }

            $profile = ResellerProfile::updateOrCreate(
                ['user_id' => $user->id],
                [
                    'acl_profile_id' => $data['acl_profile_id'] ?? null,
                    'permission_overrides' => $overrides,
                    'allowed_features' => $allowedFeatures,
                    'max_users' => array_key_exists('max_users', $data) && $data['max_users'] !== '' ? (int) $data['max_users'] : null,
                    'max_disk_mb' => array_key_exists('max_disk_mb', $data) && $data['max_disk_mb'] !== '' ? (int) $data['max_disk_mb'] : null,
                    'max_bandwidth_mb' => array_key_exists('max_bandwidth_mb', $data) && $data['max_bandwidth_mb'] !== '' ? (int) $data['max_bandwidth_mb'] : null,
                    'allow_overselling' => (bool) ($data['allow_overselling'] ?? false),
                ],
            );

            if ($actor instanceof User) {
                ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
                    'user_id' => $actor->id,
                    'action' => 'reseller.profile.upsert',
                    'command' => "reseller configure {$user->username}",
                    'status' => 'success',
                    'ip_address' => $ipAddress,
                    'details' => [
                        'reseller_user_id' => $user->id,
                        'acl_profile_id' => $profile->acl_profile_id,
                        'max_users' => $profile->max_users,
                        'max_disk_mb' => $profile->max_disk_mb,
                        'max_bandwidth_mb' => $profile->max_bandwidth_mb,
                        'allow_overselling' => $profile->allow_overselling,
                    ],
                ]);
            }

            return $profile;
        });

        return $profile->load('aclProfile');
    }
}
