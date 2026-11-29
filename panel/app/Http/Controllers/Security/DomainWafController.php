<?php

declare(strict_types=1);

namespace App\Http\Controllers\Security;

use App\Domains\HostingPlans\Services\FeatureGate;
use App\Domains\Security\Actions\GetWafStatusAction;
use App\Domains\Security\Actions\QueryWafAuditLogsAction;
use App\Domains\Security\Actions\UpdateDomainWafConfigAction;
use App\Domains\Security\Models\WafDomainSetting;
use App\Domains\Security\Models\WafGlobalSetting;
use App\Domains\Security\Models\WafUriExclusion;
use App\Domains\Security\ValueObjects\WafMode;
use App\Domains\Security\ValueObjects\WafRuleValidator;
use App\Domains\WebServer\Models\Domain;
use App\Exceptions\System\LcCliException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Security\AddDomainWafExclusionRequest;
use App\Http\Requests\Security\QueryWafLogsRequest;
use App\Http\Requests\Security\RemoveDomainWafExclusionRequest;
use App\Http\Requests\Security\UpdateDomainWafRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class DomainWafController extends Controller
{
    public function __construct(
        private readonly GetWafStatusAction $getWafStatus,
    ) {}

    /**
     * Site-Owner / Per-Domain WAF View (strictly authorization-scoped via DomainPolicy).
     */
    public function show(Domain $domain): Response
    {
        Gate::authorize('view', $domain);

        $domain->loadMissing('user.package');

        $engineError = null;
        try {
            $wafStatus = $this->getWafStatus->handle();
            $engine = $this->normalizeEngine($wafStatus['engine']);
            $globalSettings = $wafStatus['settings'];
        } catch (LcCliException $e) {
            $engineError = $e->getMessage();
            $engine = $this->normalizeEngine([]);
            $globalSettings = WafGlobalSetting::current();
        }

        $serverMode = $globalSettings->mode instanceof WafMode
            ? $globalSettings->mode
            : WafMode::from((string) $globalSettings->mode);

        $domainSetting = WafDomainSetting::query()
            ->with(['uriExclusions' => fn ($q) => $q->orderBy('created_at', 'desc')])
            ->where('domain_id', $domain->id)
            ->first();

        $configuredMode = $domainSetting?->mode instanceof WafMode
            ? $domainSetting->mode
            : ($domainSetting ? WafMode::from((string) $domainSetting->mode) : WafMode::Inherit);

        $effectiveMode = $configuredMode === WafMode::Inherit
            ? $serverMode
            : ($configuredMode->strictnessRank() > $serverMode->strictnessRank() ? $serverMode : $configuredMode);

        return Inertia::render('Security/DomainWaf', [
            'domain' => [
                'id' => $domain->id,
                'domain' => $domain->domain,
                'status' => $domain->status,
                'ssl_enabled' => (bool) $domain->ssl_enabled,
                'user' => $domain->user ? [
                    'id' => $domain->user->id,
                    'username' => $domain->user->username,
                ] : null,
            ],
            'engine' => $engine,
            'capabilities' => $engine['capabilities'],
            'engineError' => $engineError,
            'ownerFeatures' => $domain->user ? app(FeatureGate::class)->forUser($domain->user) : [],
            'globalSettings' => [
                'mode' => $serverMode->value,
                'paranoia_level' => (int) $globalSettings->paranoia_level,
                'global_disabled_rule_ids' => array_values(array_map('intval', $globalSettings->global_disabled_rule_ids ?? [])),
            ],
            'domainSetting' => [
                'mode' => $configuredMode->value,
                'effective_mode' => $effectiveMode->value,
                'disabled_rule_ids' => array_values(array_map('intval', $domainSetting?->disabled_rule_ids ?? [])),
                'uri_rule_exclusions' => $domainSetting
                    ? $domainSetting->uriExclusions->map(fn (WafUriExclusion $ex) => [
                        'id' => (string) $ex->id,
                        'modsec_rule_id' => (int) $ex->modsec_rule_id,
                        'uri_prefix' => (string) $ex->uri_prefix,
                        'rule_id' => (int) $ex->rule_id,
                        'reason' => $ex->reason,
                        'created_at' => $ex->created_at?->toIso8601String(),
                    ])->values()->all()
                    : [],
                'allow_htaccess_override' => (bool) ($domainSetting?->allow_htaccess_override ?? false),
                'sync_status' => (string) ($domainSetting?->sync_status ?? 'synced'),
                'last_error' => $domainSetting?->last_error,
                'applied_at' => $domainSetting?->applied_at?->toIso8601String(),
            ],
            'guardrails' => [
                'min_rule_id' => WafRuleValidator::MIN_RULE_ID,
                'max_rule_id' => WafRuleValidator::MAX_RULE_ID,
                'protected_core_rule_ids' => WafRuleValidator::PROTECTED_CORE_RULE_IDS,
                'protected_setup_min' => WafRuleValidator::PROTECTED_SETUP_RULE_MIN,
                'protected_setup_max' => WafRuleValidator::PROTECTED_SETUP_RULE_MAX,
                'max_uri_prefix_length' => WafRuleValidator::MAX_URI_PREFIX_LENGTH,
            ],
        ]);
    }

    /**
     * Update per-domain WAF mode, exclusions, and capability-gated flags.
     */
    public function update(
        UpdateDomainWafRequest $request,
        Domain $domain,
        UpdateDomainWafConfigAction $action,
    ): RedirectResponse {
        $validated = $request->validated();

        try {
            $action->handle($domain, $validated, $request->user(), $request->ip());

            return redirect()->back()->with('success', "WAF settings updated for {$domain->domain}.");
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->withErrors(['mode' => $e->getMessage()]);
        } catch (LcCliException $e) {
            return redirect()->back()->with('error', $e->getMessage() ?: "Failed to apply WAF settings for {$domain->domain}.");
        }
    }

    /**
     * 1-Click Exclusion Endpoint: add either a URI-scoped or domain-wide rule exclusion.
     */
    public function addExclusion(
        AddDomainWafExclusionRequest $request,
        Domain $domain,
        UpdateDomainWafConfigAction $action,
    ): RedirectResponse {
        $validated = $request->validated();
        $payload = $this->currentDomainPayload($domain);
        $ruleId = (int) $validated['rule_id'];

        if ($validated['scope'] === 'uri') {
            $uriPrefix = (string) $validated['uri_prefix'];
            $reason = isset($validated['reason']) && $validated['reason'] !== '' ? (string) $validated['reason'] : null;

            $exists = collect($payload['uri_rule_exclusions'])->contains(
                fn (array $ex) => $ex['uri_prefix'] === $uriPrefix && (int) $ex['rule_id'] === $ruleId
            );

            if (! $exists) {
                $payload['uri_rule_exclusions'][] = [
                    'uri_prefix' => $uriPrefix,
                    'rule_id' => $ruleId,
                    'reason' => $reason,
                ];
            }
        } else {
            if (! in_array($ruleId, $payload['disabled_rule_ids'], true)) {
                $payload['disabled_rule_ids'][] = $ruleId;
            }
        }

        try {
            $action->handle($domain, $payload, $request->user(), $request->ip());

            $msg = $validated['scope'] === 'uri'
                ? "Excluded Rule #{$ruleId} for {$validated['uri_prefix']} on {$domain->domain}."
                : "Excluded Rule #{$ruleId} across all paths on {$domain->domain}.";

            return redirect()->back()->with('success', $msg);
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->withErrors(['rule_id' => $e->getMessage()]);
        } catch (LcCliException $e) {
            return redirect()->back()->with('error', $e->getMessage() ?: 'Failed to apply WAF rule exclusion.');
        }
    }

    /**
     * Instant delete/revert for a URI-scoped exclusion or domain-wide disabled rule.
     */
    public function removeExclusion(
        RemoveDomainWafExclusionRequest $request,
        Domain $domain,
        UpdateDomainWafConfigAction $action,
    ): RedirectResponse {
        $validated = $request->validated();
        $payload = $this->currentDomainPayload($domain);

        if ($validated['scope'] === 'uri') {
            $targetId = (string) $validated['id'];
            $payload['uri_rule_exclusions'] = array_values(array_filter(
                $payload['uri_rule_exclusions'],
                fn (array $ex) => (string) ($ex['id'] ?? '') !== $targetId
            ));
        } else {
            $targetRuleId = (int) $validated['rule_id'];
            $payload['disabled_rule_ids'] = array_values(array_filter(
                $payload['disabled_rule_ids'],
                fn (int $id) => $id !== $targetRuleId
            ));
        }

        try {
            $action->handle($domain, $payload, $request->user(), $request->ip());

            return redirect()->back()->with('success', "WAF exclusion removed for {$domain->domain}.");
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->withErrors(['exclusion' => $e->getMessage()]);
        } catch (LcCliException $e) {
            return redirect()->back()->with('error', $e->getMessage() ?: 'Failed to remove WAF exclusion.');
        }
    }

    /**
     * Domain-scoped redacted audit hits JSON endpoint.
     * Forcefully pins the domain filter via QueryWafAuditLogsAction so tenants can never read another tenant's logs.
     */
    public function logs(
        QueryWafLogsRequest $request,
        Domain $domain,
        QueryWafAuditLogsAction $action,
    ): JsonResponse {
        Gate::authorize('view', $domain);

        $filters = $request->validated();
        $filters['limit'] = (int) ($filters['limit'] ?? 25);
        $filters['offset'] = (int) ($filters['offset'] ?? 0);

        try {
            $result = $action->handle($filters, $domain);

            return response()->json([
                'hits' => $result['hits'],
                'count' => $result['count'],
                'limit' => $filters['limit'],
                'offset' => $filters['offset'],
            ]);
        } catch (LcCliException $e) {
            return response()->json([
                'hits' => [],
                'count' => 0,
                'limit' => $filters['limit'],
                'offset' => $filters['offset'],
                'error' => $e->getMessage() ?: 'Failed to query WAF audit logs.',
            ], 502);
        }
    }

    /**
     * Build the current domain WAF payload, clamping mode to global mode if the server mode was lowered.
     *
     * @return array{mode: string, disabled_rule_ids: list<int>, uri_rule_exclusions: list<array<string, mixed>>, allow_htaccess_override: bool}
     */
    private function currentDomainPayload(Domain $domain): array
    {
        $globalSetting = WafGlobalSetting::current();
        $serverMode = $globalSetting->mode instanceof WafMode
            ? $globalSetting->mode
            : WafMode::from((string) $globalSetting->mode);

        $setting = WafDomainSetting::query()
            ->with('uriExclusions')
            ->where('domain_id', $domain->id)
            ->first();

        $mode = $setting?->mode instanceof WafMode
            ? $setting->mode
            : ($setting ? WafMode::from((string) $setting->mode) : WafMode::Inherit);

        if ($mode !== WafMode::Inherit && $mode->strictnessRank() > $serverMode->strictnessRank()) {
            $mode = $serverMode;
        }

        return [
            'mode' => $mode->value,
            'disabled_rule_ids' => array_values(array_map('intval', $setting?->disabled_rule_ids ?? [])),
            'uri_rule_exclusions' => $setting
                ? $setting->uriExclusions->map(fn (WafUriExclusion $ex) => [
                    'id' => (string) $ex->id,
                    'uri_prefix' => (string) $ex->uri_prefix,
                    'rule_id' => (int) $ex->rule_id,
                    'reason' => $ex->reason,
                ])->values()->all()
                : [],
            'allow_htaccess_override' => (bool) ($setting?->allow_htaccess_override ?? false),
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function normalizeEngine(array $raw): array
    {
        $caps = is_array($raw['capabilities'] ?? null) ? $raw['capabilities'] : [];

        return [
            'engine' => (string) ($raw['engine'] ?? 'unknown'),
            'engine_version' => (string) ($raw['engine_version'] ?? ''),
            'waf_engine' => (string) ($raw['waf_engine'] ?? ''),
            'module_installed' => (bool) ($raw['module_installed'] ?? false),
            'crs_version' => (string) ($raw['crs_version'] ?? ''),
            'os_family' => (string) ($raw['os_family'] ?? ''),
            'selinux_enforcing' => (bool) ($raw['selinux_enforcing'] ?? false),
            'capabilities' => [
                'supports_htaccess_override' => (bool) ($caps['supports_htaccess_override'] ?? false),
                'supports_json_audit_log' => (bool) ($caps['supports_json_audit_log'] ?? false),
                'supports_concurrent_audit_log' => (bool) ($caps['supports_concurrent_audit_log'] ?? false),
                'supports_captcha_action' => (bool) ($caps['supports_captcha_action'] ?? false),
            ],
        ];
    }
}
