<?php

declare(strict_types=1);

namespace App\Domains\Identity\Acl\Models;

use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ResellerProfile extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'acl_profile_id',
        'permission_overrides',
        'allowed_features',
        'max_users',
        'max_disk_mb',
        'max_bandwidth_mb',
        'allow_overselling',
    ];

    protected function casts(): array
    {
        return [
            'permission_overrides' => 'array',
            'allowed_features' => 'array',
            'max_users' => 'integer',
            'max_disk_mb' => 'integer',
            'max_bandwidth_mb' => 'integer',
            'allow_overselling' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function aclProfile(): BelongsTo
    {
        return $this->belongsTo(ResellerAclProfile::class, 'acl_profile_id');
    }

    /**
     * Check whether a PanelFeature is within the reseller's allowed_features ceiling.
     * Fails closed when allowed_features is empty or null.
     */
    public function isFeatureAllowed(PanelFeature $feature): bool
    {
        $allowed = $this->allowed_features;
        if (! is_array($allowed) || $allowed === []) {
            return false;
        }

        // Support both list<string> (['domains', 'databases']) and map<string, bool> (['domains' => true]).
        if (array_is_list($allowed)) {
            return in_array($feature->value, $allowed, true);
        }

        return ($allowed[$feature->value] ?? false) === true;
    }

    /**
     * Return normalized array<string, bool> map of allowed features.
     *
     * @return array<string, bool>
     */
    public function resolvedAllowedFeatures(): array
    {
        $resolved = [];
        foreach (PanelFeature::cases() as $feature) {
            $resolved[$feature->value] = $this->isFeatureAllowed($feature);
        }

        return $resolved;
    }
}
