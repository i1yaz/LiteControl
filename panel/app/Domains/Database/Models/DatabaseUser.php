<?php

namespace App\Domains\Database\Models;

use App\Domains\Shared\Concerns\BelongsToTenant;
use App\Domains\Shared\Contracts\TenantOwned;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DatabaseUser extends Model implements TenantOwned
{
    use BelongsToTenant;
    use HasFactory;

    protected $fillable = [
        'database_id',
        'db_username',
        'host',
    ];

    public function database(): BelongsTo
    {
        return $this->belongsTo(Database::class);
    }
}
