<?php

declare(strict_types=1);

namespace App\Http\Controllers\Security;

use App\Domains\Security\Actions\GetWafStatusAction;
use App\Domains\Security\Actions\QueryWafAuditLogsAction;
use App\Domains\Security\Actions\UpdateGlobalWafConfigAction;
use App\Domains\Security\Models\WafGlobalSetting;
use App\Domains\Security\ValueObjects\WafRuleValidator;
use App\Domains\ServerOps\Contracts\ModuleDriverInterface;
use App\Domains\WebServer\Models\Domain;
use App\Exceptions\System\LcCliException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Security\QueryWafLogsRequest;
use App\Http\Requests\Security\UpdateGlobalWafRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class WafController extends Controller
{
    public function __construct(
        private readonly ModuleDriverInterface $moduleCli,
        private readonly GetWafStatusAction $getWafStatus,
    ) {}

    /**
     * Admin WAF Management View (Engine & CRS status, global settings, global audit logs).
     */
    public function adminIndex(): Response
    {
        $moduleData = $this->moduleCli->getModuleStatus('modsecurity');
        $status = (string) ($moduleData['status'] ?? $moduleData['state'] ?? 'not_installed');
        $installed = ! empty($moduleData['installed']) && $status !== 'not_installed';

        $engineError = null;
        try {
            $wafStatus = $this->getWafStatus->handle();
            $engine = $this->normalizeEngine($wafStatus['engine']);
            $settings = $wafStatus['settings'];
        } catch (LcCliException $e) {
            $engineError = $e->getMessage();
            $engine = $this->normalizeEngine([]);
            $settings = WafGlobalSetting::current();
        }

        if ($installed && ! $engine['module_installed'] && $engineError === null) {
            $engine['module_installed'] = true;
        }

        $domains = Domain::query()
            ->select(['id', 'domain'])
            ->orderBy('domain')
            ->get();

        return Inertia::render('Security/ModSecurity', [
            'installed' => $installed,
            'status' => $status,
            'cli_output' => $moduleData,
            'engine' => $engine,
            'capabilities' => $engine['capabilities'],
            'engineError' => $engineError,
            'settings' => $this->serializeGlobalSettings($settings),
            'domains' => $domains,
            'guardrails' => [
                'min_rule_id' => WafRuleValidator::MIN_RULE_ID,
                'max_rule_id' => WafRuleValidator::MAX_RULE_ID,
                'protected_core_rule_ids' => WafRuleValidator::PROTECTED_CORE_RULE_IDS,
                'protected_setup_min' => WafRuleValidator::PROTECTED_SETUP_RULE_MIN,
                'protected_setup_max' => WafRuleValidator::PROTECTED_SETUP_RULE_MAX,
                'min_request_body_limit' => WafRuleValidator::MIN_REQUEST_BODY_LIMIT,
                'max_request_body_limit' => WafRuleValidator::MAX_REQUEST_BODY_LIMIT,
                'min_request_body_no_files_limit' => WafRuleValidator::MIN_REQUEST_BODY_NO_FILES_LIMIT,
                'max_request_body_no_files_limit' => WafRuleValidator::MAX_REQUEST_BODY_NO_FILES_LIMIT,
            ],
        ]);
    }

    /**
     * Update global WAF settings (OS-first with automatic rollback on validation/reload failure).
     */
    public function updateGlobal(
        UpdateGlobalWafRequest $request,
        UpdateGlobalWafConfigAction $action,
    ): RedirectResponse {
        try {
            $action->handle($request->validated(), $request->user(), $request->ip());

            return redirect()->back()->with('success', 'Global WAF configuration applied and reloaded.');
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->withErrors(['mode' => $e->getMessage()]);
        } catch (LcCliException $e) {
            return redirect()->back()->with('error', $e->getMessage() ?: 'Failed to apply global WAF configuration.');
        }
    }

    /**
     * Query global redacted WAF audit hits (Admin only).
     */
    public function adminLogs(
        QueryWafLogsRequest $request,
        QueryWafAuditLogsAction $action,
    ): JsonResponse {
        $filters = $request->validated();
        $filters['limit'] = (int) ($filters['limit'] ?? 25);
        $filters['offset'] = (int) ($filters['offset'] ?? 0);

        try {
            $result = $action->handle($filters);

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

    /**
     * @return array<string, mixed>
     */
    private function serializeGlobalSettings(WafGlobalSetting $settings): array
    {
        return [
            'mode' => is_string($settings->mode) ? $settings->mode : $settings->mode->value,
            'paranoia_level' => (int) $settings->paranoia_level,
            'detection_paranoia_level' => (int) $settings->detection_paranoia_level,
            'anomaly_inbound_threshold' => (int) $settings->anomaly_inbound_threshold,
            'anomaly_outbound_threshold' => (int) $settings->anomaly_outbound_threshold,
            'request_body_limit' => (int) $settings->request_body_limit,
            'request_body_no_files_limit' => (int) $settings->request_body_no_files_limit,
            'response_inspection_enabled' => (bool) $settings->response_inspection_enabled,
            'global_disabled_rule_ids' => array_values(array_map('intval', $settings->global_disabled_rule_ids ?? [])),
            'sync_status' => (string) ($settings->sync_status ?? 'synced'),
            'last_error' => $settings->last_error,
            'applied_at' => $settings->applied_at?->toIso8601String(),
        ];
    }
}
