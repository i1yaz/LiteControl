<?php

namespace App\Domains\Backup\Models;

use App\Domains\Shared\Concerns\BelongsToTenant;
use App\Domains\Shared\Contracts\TenantOwned;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BackupSchedule extends Model implements TenantOwned
{
    use BelongsToTenant;
    use HasFactory;

    protected $fillable = [
        'frequency',
        'retention_count',
        'destination',
        'config_json',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'config_json' => 'array',
            'is_active' => 'boolean',
        ];
    }
}
