<?php

declare(strict_types=1);

namespace App\Domains\HostingPlans\Models;

use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\Identity\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Package extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'disk_quota_mb',
        'bandwidth_mb',
        'max_domains',
        'max_subdomains',
        'max_databases',
        'max_ftp_accounts',
        'max_email_accounts',
        'features',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $package): void {
            if ($package->features === null) {
                $package->features = PanelFeature::defaults();
            }
        });

        static::deleting(function (self $package): void {
            if ($package->users()->exists()) {
                throw new DomainException("Cannot delete package '{$package->name}' because it still has assigned users.");
            }
        });
    }

    protected function casts(): array
    {
        return [
            'features' => 'array',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * Strict fail-closed feature check: returns true ONLY when the feature key
     * is explicitly stored as boolean true in packages.features.
     */
    public function hasFeature(PanelFeature $feature): bool
    {
        $features = $this->features;
        if (! is_array($features)) {
            return false;
        }

        return ($features[$feature->value] ?? false) === true;
    }

    /**
     * Return a normalized array<string, bool> map across all canonical PanelFeature cases.
     * Any missing key fails closed (false).
     *
     * @return array<string, bool>
     */
    public function resolvedFeatures(): array
    {
        $resolved = [];
        foreach (PanelFeature::cases() as $feature) {
            $resolved[$feature->value] = $this->hasFeature($feature);
        }

        return $resolved;
    }
}
