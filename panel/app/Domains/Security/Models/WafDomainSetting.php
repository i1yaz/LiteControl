<?php

declare(strict_types=1);

namespace App\Domains\Security\Models;

use App\Domains\Security\ValueObjects\WafMode;
use App\Domains\WebServer\Models\Domain;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WafDomainSetting extends Model
{
    protected $fillable = [
        'domain_id',
        'mode',
        'disabled_rule_ids',
        'allow_htaccess_override',
        'sync_status',
        'last_error',
        'applied_at',
    ];

    protected function casts(): array
    {
        return [
            'mode' => WafMode::class,
            'disabled_rule_ids' => 'array',
            'allow_htaccess_override' => 'boolean',
            'applied_at' => 'datetime',
        ];
    }

    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    public function uriExclusions(): HasMany
    {
        return $this->hasMany(WafUriExclusion::class, 'domain_id', 'domain_id');
    }

    /**
     * Serialize to the locked engine-agnostic CLI JSON contract.
     *
     * @return array<string, mixed>
     */
    public function toCliPayload(): array
    {
        $ids = array_values(array_unique(array_map('intval', $this->disabled_rule_ids ?? [])));
        sort($ids);

        $exclusions = $this->uriExclusions()
            ->orderBy('modsec_rule_id')
            ->get()
            ->map(fn (WafUriExclusion $ex) => $ex->toCliArray())
            ->all();

        return [
            'domain' => (string) $this->domain?->domain,
            'mode' => ($this->mode instanceof WafMode ? $this->mode : WafMode::from((string) $this->mode))->value,
            'disabled_rule_ids' => $ids,
            'uri_rule_exclusions' => $exclusions,
            'allow_htaccess_override' => (bool) $this->allow_htaccess_override,
        ];
    }
}
