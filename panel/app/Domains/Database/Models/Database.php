<?php

namespace App\Domains\Database\Models;

use App\Domains\Shared\Concerns\BelongsToTenant;
use App\Domains\Shared\Contracts\TenantOwned;
use App\Domains\WebServer\Models\Domain;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Database extends Model implements TenantOwned
{
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'domain_id',
        'db_name',
        'size_bytes',
    ];

    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(DatabaseUser::class);
    }
}
