<?php

declare(strict_types=1);

namespace App\Domains\HostingPlans\Models;

use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\Identity\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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

    public function reseller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reseller_id');
    }

    public function isGlobal(): bool
    {
        return $this->reseller_id === null;
    }

    public function isOwnedByReseller(User $user): bool
    {
        return $this->reseller_id !== null && (int) $this->reseller_id === (int) $user->getKey();
    }

    /**
     * Scope packages visible to the given actor:
     * - Admin: all packages.
     * - Reseller: global packages (reseller_id IS NULL) plus their own reseller-scoped packages.
     * - Regular user: global packages or their own assigned package.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeVisibleTo(Builder $query, User $actor): Builder
    {
        if ($actor->isAdmin()) {
            return $query;
        }

        if ($actor->isReseller()) {
            return $query->where(function (Builder $q) use ($actor): void {
                $q->whereNull($q->qualifyColumn('reseller_id'))
                    ->orWhere($q->qualifyColumn('reseller_id'), $actor->getKey());
            });
        }

        return $query->where(function (Builder $q) use ($actor): void {
            $q->whereNull($q->qualifyColumn('reseller_id'));
            if ($actor->package_id !== null) {
                $q->orWhere($q->qualifyColumn('id'), $actor->package_id);
            }
        });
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
