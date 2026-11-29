<?php

namespace App\Domains\Backup\Models;

use App\Domains\Shared\Concerns\BelongsToTenant;
use App\Domains\Shared\Contracts\TenantOwned;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Backup extends Model implements TenantOwned
{
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'filename',
        'path',
        'size_bytes',
        'type',
        'status',
    ];
}
