<?php

declare(strict_types=1);

namespace App\Domains\Mail\Models;

use App\Domains\Shared\Concerns\BelongsToTenant;
use App\Domains\Shared\Contracts\TenantOwned;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MailDomain extends Model implements TenantOwned
{
    use BelongsToTenant;

    public const DEFAULT_OUTBOUND_HOURLY_LIMIT = 200;

    public const TENANT_MAX_OUTBOUND_HOURLY_LIMIT = 200;

    public const ADMIN_MAX_OUTBOUND_HOURLY_LIMIT = 10000;

    protected $fillable = [
        'domain',
        'mail_hostname',
        'uses_shared_mail_host',
        'ownership_source',
        'active',
        'default_quota_mb',
        'max_accounts',
        'dkim_enabled',
        'spam_filter_enabled',
        'spam_header_score',
        'spam_reject_score',
        'outbound_hourly_limit',
        'tls_sni_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'uses_shared_mail_host' => 'boolean',
            'active' => 'boolean',
            'default_quota_mb' => 'integer',
            'max_accounts' => 'integer',
            'dkim_enabled' => 'boolean',
            'spam_filter_enabled' => 'boolean',
            'spam_header_score' => 'float',
            'spam_reject_score' => 'float',
            'outbound_hourly_limit' => 'integer',
            'tls_sni_synced_at' => 'datetime',
        ];
    }

    /**
     * Effective mail server hostname for MX, SMTP/IMAP, and TLS SNI.
     * Falls back to `mail.<domain>` when no custom hostname is stored.
     */
    public function mailHost(): string
    {
        $custom = is_string($this->mail_hostname) ? strtolower(trim($this->mail_hostname)) : '';

        return $custom !== '' ? $custom : "mail.{$this->domain}";
    }

    /**
     * Scope to MailDomain records whose effective mail hostname matches $mailHost
     * (either explicitly stored in mail_hostname or via legacy default mail.<domain>).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeReferencingMailHost(Builder $query, string $mailHost): Builder
    {
        $normalized = strtolower(trim($mailHost));

        return $query->where(function (Builder $q) use ($normalized): void {
            $q->where('mail_hostname', $normalized);

            if (str_starts_with($normalized, 'mail.') && strlen($normalized) > 5) {
                $defaultDomain = substr($normalized, 5);
                $q->orWhere(function (Builder $legacy) use ($defaultDomain): void {
                    $legacy->where(function (Builder $empty): void {
                        $empty->whereNull('mail_hostname')->orWhere('mail_hostname', '');
                    })->where('domain', $defaultDomain);
                });
            }
        });
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(MailAccount::class);
    }

    public function aliases(): HasMany
    {
        return $this->hasMany(MailAlias::class);
    }

    public function dkimKeys(): HasMany
    {
        return $this->hasMany(MailDkimKey::class);
    }
}
