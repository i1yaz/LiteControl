<?php

declare(strict_types=1);

namespace App\Domains\Security\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\Security\Contracts\WafDriverInterface;
use App\Domains\Security\Models\WafDomainSetting;
use App\Domains\Security\Models\WafGlobalSetting;
use App\Domains\Security\Models\WafUriExclusion;
use App\Domains\Security\ValueObjects\WafMode;
use App\Domains\Security\ValueObjects\WafRuleId;
use App\Domains\Security\ValueObjects\WafRuleValidator;
use App\Domains\Security\ValueObjects\WafUriPrefix;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use App\Domains\WebServer\Models\Domain;
use App\Exceptions\System\LcCliException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class UpdateDomainWafConfigAction
{
    public function __construct(
        private readonly WafDriverInterface $wafDriver,
        private readonly ?AuditLoggerInterface $auditLogger = null,
    ) {}

    /**
     * Validate per-domain WAF configuration against server mode caps and protected rule guardrails,
     * apply OS-first via lc-cli waf apply-domain, persist in a DB transaction, and audit log.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidArgumentException
     * @throws LcCliException
     */
    public function handle(Domain $domain, array $data, ?User $actor = null, ?string $ipAddress = null): WafDomainSetting
    {
        WafRuleValidator::assertValidDomainName($domain->domain);

        $globalSetting = WafGlobalSetting::current();
        $serverMode = $globalSetting->mode instanceof WafMode
            ? $globalSetting->mode
            : WafMode::from((string) $globalSetting->mode);

        $domainMode = WafMode::from((string) ($data['mode'] ?? WafMode::Inherit->value));
        // Enforces strict hierarchy: domain mode may never exceed global server mode.
        $domainMode->resolveEffective($serverMode);

        $validatedRuleIds = [];
        foreach ($data['disabled_rule_ids'] ?? [] as $rawId) {
            $validatedRuleIds[] = WafRuleId::fromInt((int) $rawId)->value;
        }
        $validatedRuleIds = array_values(array_unique($validatedRuleIds));
        sort($validatedRuleIds);

        $allowHtaccess = (bool) ($data['allow_htaccess_override'] ?? false);

        // Prepare validated URI exclusions with collision-free modsec_rule_id allocation.
        $existingById = WafUriExclusion::query()
            ->where('domain_id', $domain->id)
            ->get()
            ->keyBy('id');

        $nextModSecId = WafUriExclusion::allocateNextModSecRuleId();
        $preparedExclusions = [];
        foreach ($data['uri_rule_exclusions'] ?? [] as $item) {
            $prefix = WafUriPrefix::fromString((string) ($item['uri_prefix'] ?? ''))->value;
            $ruleId = WafRuleId::fromInt((int) ($item['rule_id'] ?? 0))->value;
            $reason = isset($item['reason']) ? (string) $item['reason'] : null;
            WafRuleValidator::assertValidReason($reason);

            $existing = isset($item['id']) ? $existingById->get((string) $item['id']) : null;
            if ($existing !== null) {
                $modSecId = (int) $existing->modsec_rule_id;
                $id = (string) $existing->id;
            } else {
                $modSecId = $nextModSecId++;
                WafRuleValidator::assertValidModSecExclusionId($modSecId);
                $id = (string) Str::uuid();
            }

            $preparedExclusions[] = [
                'id' => $id,
                'modsec_rule_id' => $modSecId,
                'uri_prefix' => $prefix,
                'rule_id' => $ruleId,
                'reason' => $reason,
            ];
        }

        $domainPayload = [
            'domain' => $domain->domain,
            'mode' => $domainMode->value,
            'disabled_rule_ids' => $validatedRuleIds,
            'uri_rule_exclusions' => $preparedExclusions,
            'allow_htaccess_override' => $allowHtaccess,
        ];

        $allDomainPayloads = $this->buildAllDomainPayloads($domain->id, $domainPayload);

        // OS-first mutation: if CLI validation/reload fails, DB remains untouched.
        $this->wafDriver->applyDomainConfig(
            $globalSetting->toCliPayload(),
            $domainPayload,
            $allDomainPayloads
        );

        return DB::transaction(function () use ($domain, $domainMode, $validatedRuleIds, $allowHtaccess, $preparedExclusions, $domainPayload, $actor, $ipAddress): WafDomainSetting {
            $setting = WafDomainSetting::query()->updateOrCreate(
                ['domain_id' => $domain->id],
                [
                    'mode' => $domainMode->value,
                    'disabled_rule_ids' => $validatedRuleIds,
                    'allow_htaccess_override' => $allowHtaccess,
                    'sync_status' => 'synced',
                    'last_error' => null,
                    'applied_at' => now(),
                ]
            );

            $keepIds = array_column($preparedExclusions, 'id');
            WafUriExclusion::query()
                ->where('domain_id', $domain->id)
                ->when($keepIds !== [], fn ($q) => $q->whereNotIn('id', $keepIds))
                ->delete();

            foreach ($preparedExclusions as $ex) {
                WafUriExclusion::query()->updateOrCreate(
                    ['id' => $ex['id']],
                    [
                        'domain_id' => $domain->id,
                        'modsec_rule_id' => $ex['modsec_rule_id'],
                        'uri_prefix' => $ex['uri_prefix'],
                        'rule_id' => $ex['rule_id'],
                        'reason' => $ex['reason'],
                        'created_by' => $actor?->id,
                    ]
                );
            }

            Log::info('WAF domain configuration applied', [
                'domain' => $domain->domain,
                'mode' => $domainMode->value,
                'disabled_rules_count' => count($validatedRuleIds),
                'uri_exclusions_count' => count($preparedExclusions),
                'actor_id' => $actor?->id,
            ]);

            ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
                'user_id' => $actor?->id,
                'action' => 'update_waf_domain_config',
                'command' => "lc-cli waf apply-domain {$domain->domain}",
                'status' => 'success',
                'ip_address' => $ipAddress,
                'details' => json_encode($domainPayload),
            ]);

            return $setting->fresh(['uriExclusions', 'domain']);
        });
    }

    /**
     * @param  array<string, mixed>  $updatedDomainPayload
     * @return list<array<string, mixed>>
     */
    private function buildAllDomainPayloads(int $targetDomainId, array $updatedDomainPayload): array
    {
        $payloads = [$updatedDomainPayload];
        $others = WafDomainSetting::query()
            ->with(['domain', 'uriExclusions'])
            ->where('domain_id', '!=', $targetDomainId)
            ->get();

        foreach ($others as $other) {
            if (! $other->domain) {
                continue;
            }
            $payloads[] = $other->toCliPayload();
        }

        return $payloads;
    }
}
