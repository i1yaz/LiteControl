<?php

declare(strict_types=1);

namespace App\Domains\Security\Models;

use App\Domains\Identity\Models\User;
use App\Domains\Security\ValueObjects\WafRuleValidator;
use App\Domains\WebServer\Models\Domain;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OverflowException;

class WafUriExclusion extends Model
{
    use HasUuids;

    protected $fillable = [
        'domain_id',
        'modsec_rule_id',
        'uri_prefix',
        'rule_id',
        'reason',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'modsec_rule_id' => 'integer',
            'rule_id' => 'integer',
        ];
    }

    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Allocate the next collision-free ModSecurity rule ID in LiteControl's
     * private 1000000-1999999 range (completely disjoint from OWASP CRS 900000-999999).
     */
    public static function allocateNextModSecRuleId(): int
    {
        $max = (int) (self::query()->max('modsec_rule_id') ?? (WafRuleValidator::MIN_URI_EXCLUSION_MODSEC_ID - 1));
        $next = max(WafRuleValidator::MIN_URI_EXCLUSION_MODSEC_ID, $max + 1);

        if ($next > WafRuleValidator::MAX_URI_EXCLUSION_MODSEC_ID) {
            throw new OverflowException('Exhausted LiteControl private ModSecurity URI exclusion rule ID range (1000000-1999999).');
        }

        return $next;
    }

    /**
     * @return array<string, mixed>
     */
    public function toCliArray(): array
    {
        return [
            'id' => (string) $this->id,
            'modsec_rule_id' => (int) $this->modsec_rule_id,
            'uri_prefix' => (string) $this->uri_prefix,
            'rule_id' => (int) $this->rule_id,
            'reason' => $this->reason,
        ];
    }
}
