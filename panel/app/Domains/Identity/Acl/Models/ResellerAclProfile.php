<?php

declare(strict_types=1);

namespace App\Domains\Identity\Acl\Models;

use App\Domains\Identity\Acl\Enums\ResellerPermission;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ResellerAclProfile extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'description',
        'permissions',
        'is_system',
    ];

    protected function casts(): array
    {
        return [
            'permissions' => 'array',
            'is_system' => 'boolean',
        ];
    }

    public function resellerProfiles(): HasMany
    {
        return $this->hasMany(ResellerProfile::class, 'acl_profile_id');
    }

    public function hasPermission(ResellerPermission $permission): bool
    {
        $permissions = $this->permissions;
        if (! is_array($permissions)) {
            return false;
        }

        return in_array($permission->value, $permissions, true);
    }
}
