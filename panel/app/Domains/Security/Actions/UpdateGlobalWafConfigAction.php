<?php

declare(strict_types=1);

namespace App\Domains\Security\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\Security\Contracts\WafDriverInterface;
use App\Domains\Security\Models\WafDomainSetting;
use App\Domains\Security\Models\WafGlobalSetting;
use App\Domains\Security\ValueObjects\WafMode;
use App\Domains\Security\ValueObjects\WafRuleId;
use App\Domains\Security\ValueObjects\WafRuleValidator;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use App\Exceptions\System\LcCliException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

final class UpdateGlobalWafConfigAction
{
    public function __construct(
        private readonly WafDriverInterface $wafDriver,
        private readonly ?AuditLoggerInterface $auditLogger = null,
    ) {}

    /**
     * Validate global WAF settings, apply OS-first via lc-cli waf apply-global,
     * persist to database in a transaction, and write an audit log entry.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidArgumentException
     * @throws LcCliException
     */
    public function handle(array $data, ?User $actor = null, ?string $ipAddress = null): WafGlobalSetting
    {
        $setting = WafGlobalSetting::current();

        $mode = WafMode::from((string) ($data['mode'] ?? $setting->mode->value));
        if ($mode === WafMode::Inherit) {
            throw new InvalidArgumentException('Global server WAF mode cannot be inherit.');
        }

        $paranoiaLevel = (int) ($data['paranoia_level'] ?? $setting->paranoia_level);
        $detectionParanoiaLevel = (int) ($data['detection_paranoia_level'] ?? $setting->detection_paranoia_level);
        WafRuleValidator::assertValidDetectionParanoiaLevel($paranoiaLevel, $detectionParanoiaLevel);

        $inboundThreshold = (int) ($data['anomaly_inbound_threshold'] ?? $setting->anomaly_inbound_threshold);
        $outboundThreshold = (int) ($data['anomaly_outbound_threshold'] ?? $setting->anomaly_outbound_threshold);
        if ($inboundThreshold < 1 || $inboundThreshold > 100) {
            throw new InvalidArgumentException("Invalid anomaly_inbound_threshold {$inboundThreshold}: must be between 1 and 100.");
        }
        if ($outboundThreshold < 1 || $outboundThreshold > 100) {
            throw new InvalidArgumentException("Invalid anomaly_outbound_threshold {$outboundThreshold}: must be between 1 and 100.");
        }

        $bodyLimit = (int) ($data['request_body_limit'] ?? $setting->request_body_limit);
        $bodyNoFilesLimit = (int) ($data['request_body_no_files_limit'] ?? $setting->request_body_no_files_limit);
        WafRuleValidator::assertValidBodyLimits($bodyLimit, $bodyNoFilesLimit);

        $responseInspection = (bool) ($data['response_inspection_enabled'] ?? $setting->response_inspection_enabled);

        $rawRuleIds = $data['global_disabled_rule_ids'] ?? $setting->global_disabled_rule_ids ?? [];
        $validatedRuleIds = [];
        foreach ($rawRuleIds as $rawId) {
            $validatedRuleIds[] = WafRuleId::fromInt((int) $rawId)->value;
        }
        $validatedRuleIds = array_values(array_unique($validatedRuleIds));
        sort($validatedRuleIds);

        $globalPayload = [
            'mode' => $mode->value,
            'paranoia_level' => $paranoiaLevel,
            'detection_paranoia_level' => $detectionParanoiaLevel,
            'anomaly_inbound_threshold' => $inboundThreshold,
            'anomaly_outbound_threshold' => $outboundThreshold,
            'request_body_limit' => $bodyLimit,
            'request_body_no_files_limit' => $bodyNoFilesLimit,
            'response_inspection_enabled' => $responseInspection,
            'global_disabled_rule_ids' => $validatedRuleIds,
        ];

        $domainPayloads = $this->buildDomainPayloadsWithModeCap($mode);

        // OS-first mutation: if CLI validation/reload fails, DB remains untouched.
        $this->wafDriver->applyGlobalConfig($globalPayload, $domainPayloads);

        return DB::transaction(function () use ($setting, $globalPayload, $actor, $ipAddress): WafGlobalSetting {
            $setting->fill([
                'mode' => $globalPayload['mode'],
                'paranoia_level' => $globalPayload['paranoia_level'],
                'detection_paranoia_level' => $globalPayload['detection_paranoia_level'],
                'anomaly_inbound_threshold' => $globalPayload['anomaly_inbound_threshold'],
                'anomaly_outbound_threshold' => $globalPayload['anomaly_outbound_threshold'],
                'request_body_limit' => $globalPayload['request_body_limit'],
                'request_body_no_files_limit' => $globalPayload['request_body_no_files_limit'],
                'response_inspection_enabled' => $globalPayload['response_inspection_enabled'],
                'global_disabled_rule_ids' => $globalPayload['global_disabled_rule_ids'],
                'sync_status' => 'synced',
                'last_error' => null,
                'applied_at' => now(),
            ]);
            $setting->save();

            Log::info('WAF global configuration applied', [
                'mode' => $globalPayload['mode'],
                'paranoia_level' => $globalPayload['paranoia_level'],
                'actor_id' => $actor?->id,
            ]);

            ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
                'user_id' => $actor?->id,
                'action' => 'update_waf_global_config',
                'command' => 'lc-cli waf apply-global',
                'status' => 'success',
                'ip_address' => $ipAddress,
                'details' => json_encode($globalPayload),
            ]);

            return $setting->fresh();
        });
    }

    /**
     * Collect all domain WAF payloads with URI exclusions, capping any domain mode
     * that would exceed the new global mode so global-before.conf stays valid.
     *
     * @return list<array<string, mixed>>
     */
    private function buildDomainPayloadsWithModeCap(WafMode $globalMode): array
    {
        $payloads = [];
        $domains = WafDomainSetting::query()->with(['domain', 'uriExclusions'])->get();

        foreach ($domains as $domSetting) {
            if (! $domSetting->domain) {
                continue;
            }
            $payload = $domSetting->toCliPayload();
            $domMode = WafMode::from((string) $payload['mode']);
            if ($domMode !== WafMode::Inherit && $domMode->strictnessRank() > $globalMode->strictnessRank()) {
                $payload['mode'] = $globalMode->value;
            }
            $payloads[] = $payload;
        }

        return $payloads;
    }
}
