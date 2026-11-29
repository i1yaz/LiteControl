<?php

namespace App\Domains\WebServer\Models;

use App\Domains\Database\Models\Database;
use App\Domains\Deployment\Models\DomainDeployment;
use App\Domains\Shared\Concerns\BelongsToTenant;
use App\Domains\Shared\Contracts\TenantOwned;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Domain extends Model implements TenantOwned
{
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'domain',
        'type',
        'parent_domain_id',
        'document_root',
        'public_path',
        'php_version',
        'ssl_enabled',
        'open_basedir_enabled',
        'ssl_expires_at',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'ssl_enabled' => 'boolean',
            'open_basedir_enabled' => 'boolean',
            'ssl_expires_at' => 'datetime',
        ];
    }

    public function parentDomain(): BelongsTo
    {
        return $this->belongsTo(Domain::class, 'parent_domain_id');
    }

    public function subdomains(): HasMany
    {
        return $this->hasMany(Domain::class, 'parent_domain_id');
    }

    public function ftpAccounts(): HasMany
    {
        return $this->hasMany(FtpAccount::class);
    }

    public function databases(): HasMany
    {
        return $this->hasMany(Database::class);
    }

    public function aliases(): HasMany
    {
        return $this->hasMany(Domain::class, 'parent_domain_id')->where('type', 'alias');
    }

    public function tuning(): HasOne
    {
        return $this->hasOne(SiteTuning::class);
    }

    public function deployments(): HasMany
    {
        return $this->hasMany(DomainDeployment::class);
    }
}
