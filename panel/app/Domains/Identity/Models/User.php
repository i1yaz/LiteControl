<?php

namespace App\Domains\Identity\Models;

use App\Domains\Backup\Models\Backup;
use App\Domains\Backup\Models\BackupSchedule;
use App\Domains\Database\Models\Database;
use App\Domains\Database\Models\DatabaseUser;
use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Models\Package;
use App\Domains\HostingPlans\Services\FeatureGate;
use App\Domains\Identity\Acl\Models\ResellerProfile;
use App\Domains\Identity\Enums\UserRole;
use App\Domains\PanelConfig\Models\AuditLog;
use App\Domains\WebServer\Models\Domain;
use App\Domains\WebServer\Models\FtpAccount;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }

    protected $fillable = [
        'name',
        'username',
        'email',
        'password',
        'role',
        'package_id',
        'system_uid',
        'home_directory',
        'status',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
        'avatar',
        'theme',
        'ssh_public_key',
        'php_cli_version',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
        ];
    }

    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
    }

    public function isReseller(): bool
    {
        return $this->role === UserRole::Reseller;
    }

    public function isTeamMember(): bool
    {
        return $this->role === UserRole::TeamMember;
    }

    public function isActive(): bool
    {
        return ($this->status ?? 'active') === 'active';
    }

    public function isSuspended(): bool
    {
        return ! $this->isActive();
    }

    /**
     * Gate 0 effective active status:
     * A TeamMember is only active when the member user, its account_members row,
     * and the parent account owner are all active.
     */
    public function isEffectivelyActive(): bool
    {
        if (! $this->isActive()) {
            return false;
        }

        if (! $this->isTeamMember()) {
            return true;
        }

        $owner = $this->effectiveAccountOwner();

        return $owner instanceof self && $owner->isActive();
    }

    /**
     * Resolve the effective hosting account owner.
     *
     * - Non-team-members return $this.
     * - TeamMembers return their bound parent account owner ONLY when an active
     *   account_members record exists; otherwise returns null (fail closed).
     */
    public function effectiveAccountOwner(): ?self
    {
        if (! $this->isTeamMember()) {
            return $this;
        }

        $this->loadMissing('accountMembership.accountOwner');

        $membership = $this->accountMembership;
        if (! $membership instanceof AccountMember || ! $membership->isActive()) {
            return null;
        }

        $owner = $membership->accountOwner;

        return $owner instanceof self ? $owner : null;
    }

    public function hasFeature(PanelFeature $feature): bool
    {
        return app(FeatureGate::class)->allows($this, $feature);
    }

    public function hasTwoFactorEnabled(): bool
    {
        return ! empty($this->two_factor_secret) && ! is_null($this->two_factor_confirmed_at);
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    public function reseller(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reseller_id');
    }

    public function childUsers(): HasMany
    {
        return $this->hasMany(self::class, 'reseller_id');
    }

    public function resellerProfile(): HasOne
    {
        return $this->hasOne(ResellerProfile::class);
    }

    public function accountMembership(): HasOne
    {
        return $this->hasOne(AccountMember::class, 'member_user_id');
    }

    public function accountMembers(): HasMany
    {
        return $this->hasMany(AccountMember::class, 'account_owner_id');
    }

    public function packages(): HasMany
    {
        return $this->hasMany(Package::class, 'reseller_id');
    }

    /**
     * Scope users visible to the given actor.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeVisibleTo(Builder $query, self $actor): Builder
    {
        if ($actor->isAdmin()) {
            return $query;
        }

        if ($actor->isReseller()) {
            return $query->where(function (Builder $q) use ($actor): void {
                $q->where($q->qualifyColumn('id'), $actor->getKey())
                    ->orWhere($q->qualifyColumn('reseller_id'), $actor->getKey());
            });
        }

        return $query->where($query->qualifyColumn('id'), $actor->getKey());
    }

    public function domains(): HasMany
    {
        return $this->hasMany(Domain::class);
    }

    public function databases(): HasMany
    {
        return $this->hasMany(Database::class);
    }

    public function databaseUsers(): HasMany
    {
        return $this->hasMany(DatabaseUser::class);
    }

    public function backups(): HasMany
    {
        return $this->hasMany(Backup::class);
    }

    public function backupSchedules(): HasMany
    {
        return $this->hasMany(BackupSchedule::class);
    }

    public function ftpAccounts(): HasMany
    {
        return $this->hasMany(FtpAccount::class);
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }
}
