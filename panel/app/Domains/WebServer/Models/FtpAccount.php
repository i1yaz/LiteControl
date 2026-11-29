<?php

namespace App\Domains\WebServer\Models;

use App\Domains\Shared\Concerns\BelongsToTenant;
use App\Domains\Shared\Contracts\TenantOwned;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FtpAccount extends Model implements TenantOwned
{
    use BelongsToTenant;
    use HasFactory;

    protected $fillable = [
        'domain_id',
        'username',
        'password_hash',
        'uid',
        'gid',
        'dir',
        'quota_mb',
        'status',
    ];

    protected $hidden = [
        'password_hash',
    ];

    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }
}
