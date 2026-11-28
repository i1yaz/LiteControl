<script setup lang="ts">
import { ref, computed, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    ShieldCheck,
    Download,
    SlidersHorizontal,
    ShieldOff,
    FileText,
    Plus,
    Trash2,
    Save,
    Server,
    Lock,
    CheckCircle2,
    AlertTriangle,
} from '@lucide/vue';
import UiPageHeader from '@shared/Ui/UiPageHeader.vue';
import UiCard from '@shared/Ui/UiCard.vue';
import UiButton from '@shared/Ui/UiButton.vue';
import UiBadge from '@shared/Ui/UiBadge.vue';
import UiAlert from '@shared/Ui/UiAlert.vue';
import UiInput from '@shared/Ui/UiInput.vue';
import UiSelect from '@shared/Ui/UiSelect.vue';
import UiToggle from '@shared/Ui/UiToggle.vue';
import UiTabs from '@shared/Ui/UiTabs.vue';
import WafStatusBadge from '@domains/Security/Components/WafStatusBadge.vue';
import WafAuditLogTable from '@domains/Security/Components/WafAuditLogTable.vue';

interface WafCapabilities {
    supports_htaccess_override: boolean;
    supports_json_audit_log: boolean;
    supports_concurrent_audit_log: boolean;
    supports_captcha_action: boolean;
}

interface WafEngineInfo {
    engine: string;
    engine_version: string;
    waf_engine: string;
    module_installed: boolean;
    crs_version: string;
    os_family: string;
    selinux_enforcing: boolean;
    capabilities: WafCapabilities;
}

interface GlobalWafSettings {
    mode: string;
    paranoia_level: number;
    detection_paranoia_level: number;
    anomaly_inbound_threshold: number;
    anomaly_outbound_threshold: number;
    request_body_limit: number;
    request_body_no_files_limit: number;
    response_inspection_enabled: boolean;
    global_disabled_rule_ids: number[];
    sync_status: string;
    last_error: string | null;
    applied_at: string | null;
}

interface WafGuardrails {
    min_rule_id: number;
    max_rule_id: number;
    protected_core_rule_ids: number[];
    protected_setup_min: number;
    protected_setup_max: number;
    min_request_body_limit: number;
    max_request_body_limit: number;
    min_request_body_no_files_limit: number;
    max_request_body_no_files_limit: number;
}

const props = withDefaults(
    defineProps<{
        installed: boolean;
        status: string;
        engine?: WafEngineInfo;
        capabilities?: WafCapabilities;
        engineError?: string | null;
        settings?: GlobalWafSettings;
        domains?: Array<{ id: number; domain: string }>;
        guardrails?: WafGuardrails;
    }>(),
    {
        engine: () => ({
            engine: 'unknown',
            engine_version: '',
            waf_engine: '',
            module_installed: false,
            crs_version: '',
            os_family: '',
            selinux_enforcing: false,
            capabilities: {
                supports_htaccess_override: false,
                supports_json_audit_log: false,
                supports_concurrent_audit_log: false,
                supports_captcha_action: false,
            },
        }),
        capabilities: () => ({
            supports_htaccess_override: false,
            supports_json_audit_log: false,
            supports_concurrent_audit_log: false,
            supports_captcha_action: false,
        }),
        engineError: null,
        settings: () => ({
            mode: 'detection_only',
            paranoia_level: 1,
            detection_paranoia_level: 0,
            anomaly_inbound_threshold: 5,
            anomaly_outbound_threshold: 4,
            request_body_limit: 13107200,
            request_body_no_files_limit: 1048576,
            response_inspection_enabled: false,
            global_disabled_rule_ids: [],
            sync_status: 'synced',
            last_error: null,
            applied_at: null,
        }),
        domains: () => [],
        guardrails: () => ({
            min_rule_id: 100000,
            max_rule_id: 999999,
            protected_core_rule_ids: [949110, 959100, 980130, 980140],
            protected_setup_min: 900000,
            protected_setup_max: 901999,
            min_request_body_limit: 131072,
            max_request_body_limit: 104857600,
            min_request_body_no_files_limit: 65536,
            max_request_body_no_files_limit: 16777216,
        }),
    },
);

const activeTab = ref('settings');
const newRuleIdInput = ref('');
const ruleInputError = ref('');

const tabs = [
    { id: 'settings', label: 'Global Settings', icon: SlidersHorizontal },
    { id: 'exclusions', label: 'Global Disabled Rules', icon: ShieldOff },
    { id: 'logs', label: 'Audit Logs', icon: FileText },
];

const form = useForm({
    mode: props.settings.mode,
    paranoia_level: props.settings.paranoia_level,
    detection_paranoia_level: props.settings.detection_paranoia_level,
    anomaly_inbound_threshold: props.settings.anomaly_inbound_threshold,
    anomaly_outbound_threshold: props.settings.anomaly_outbound_threshold,
    request_body_limit: props.settings.request_body_limit,
    request_body_no_files_limit: props.settings.request_body_no_files_limit,
    response_inspection_enabled: props.settings.response_inspection_enabled,
    global_disabled_rule_ids: [...(props.settings.global_disabled_rule_ids || [])],
});

watch(
    () => props.settings,
    (s) => {
        if (!s) return;
        form.mode = s.mode;
        form.paranoia_level = s.paranoia_level;
        form.detection_paranoia_level = s.detection_paranoia_level;
        form.anomaly_inbound_threshold = s.anomaly_inbound_threshold;
        form.anomaly_outbound_threshold = s.anomaly_outbound_threshold;
        form.request_body_limit = s.request_body_limit;
        form.request_body_no_files_limit = s.request_body_no_files_limit;
        form.response_inspection_enabled = s.response_inspection_enabled;
        form.global_disabled_rule_ids = [...(s.global_disabled_rule_ids || [])];
    },
    { deep: true },
);

const bodyLimitMb = computed({
    get: () => Number((form.request_body_limit / 1048576).toFixed(2)),
    set: (val: string | number) => {
        const mb = Number(val);
        if (!Number.isNaN(mb) && mb > 0) {
            form.request_body_limit = Math.round(mb * 1048576);
        }
    },
});

const bodyNoFilesLimitKb = computed({
    get: () => Math.round(form.request_body_no_files_limit / 1024),
    set: (val: string | number) => {
        const kb = Number(val);
        if (!Number.isNaN(kb) && kb > 0) {
            form.request_body_no_files_limit = Math.round(kb * 1024);
        }
    },
});

const engineLabel = computed(() => {
    const map: Record<string, string> = {
        openlitespeed: 'OpenLiteSpeed',
        litespeed_enterprise: 'LiteSpeed Enterprise',
    };
    const base = map[props.engine.engine] || props.engine.engine || 'Web Server';
    return props.engine.engine_version ? `${base} ${props.engine.engine_version}` : base;
});

const detectionPlOptions = computed(() => {
    const pl = Number(form.paranoia_level);
    const opts = [{ value: 0, label: 'Disabled (Same as Blocking PL)' }];
    for (let lvl = pl; lvl <= 4; lvl++) {
        opts.push({ value: lvl, label: `PL${lvl} (Log-only above blocking PL)` });
    }
    return opts;
});

watch(
    () => form.paranoia_level,
    (newPl) => {
        const pl = Number(newPl);
        if (Number(form.detection_paranoia_level) > 0 && Number(form.detection_paranoia_level) < pl) {
            form.detection_paranoia_level = pl;
        }
    },
);

const addGlobalDisabledRule = () => {
    ruleInputError.value = '';
    const parsed = Number.parseInt(newRuleIdInput.value.trim(), 10);

    if (Number.isNaN(parsed) || parsed < props.guardrails.min_rule_id || parsed > props.guardrails.max_rule_id) {
        ruleInputError.value = `Rule ID must be a number between ${props.guardrails.min_rule_id} and ${props.guardrails.max_rule_id}.`;
        return;
    }

    if (props.guardrails.protected_core_rule_ids.includes(parsed)) {
        ruleInputError.value = `Rule #${parsed} is a protected core anomaly/blocking rule and cannot be disabled.`;
        return;
    }

    if (parsed >= props.guardrails.protected_setup_min && parsed <= props.guardrails.protected_setup_max) {
        ruleInputError.value = `Rule #${parsed} is in the protected OWASP CRS setup range (${props.guardrails.protected_setup_min}–${props.guardrails.protected_setup_max}).`;
        return;
    }

    if (form.global_disabled_rule_ids.includes(parsed)) {
        ruleInputError.value = `Rule #${parsed} is already in the global disabled list.`;
        return;
    }

    form.global_disabled_rule_ids = [...form.global_disabled_rule_ids, parsed].sort((a, b) => a - b);
    newRuleIdInput.value = '';
};

const removeGlobalDisabledRule = (ruleId: number) => {
    form.global_disabled_rule_ids = form.global_disabled_rule_ids.filter((id) => id !== ruleId);
};

const saveGlobalSettings = () => {
    form.transform((data) => ({
        ...data,
        paranoia_level: Number(data.paranoia_level),
        detection_paranoia_level: Number(data.detection_paranoia_level),
        anomaly_inbound_threshold: Number(data.anomaly_inbound_threshold),
        anomaly_outbound_threshold: Number(data.anomaly_outbound_threshold),
        request_body_limit: Number(data.request_body_limit),
        request_body_no_files_limit: Number(data.request_body_no_files_limit),
    })).put('/security/modsecurity/global', {
        preserveScroll: true,
    });
};

const installModSec = () => {
    router.post('/modules/modsecurity/install');
};
</script>

<template>
    <Head :title="__('ModSecurity WAF')" />

    <div class="max-w-6xl mx-auto space-y-6">
        <UiPageHeader
            :title="__('Web Application Firewall (ModSecurity + OWASP CRS)')"
            subtitle="Engine-agnostic WAF protection against SQLi, XSS, LFI, and RCE with atomic validation and rollback."
        >
            <template #icon>
                <ShieldCheck class="w-6 h-6 text-theme-accent" />
            </template>
            <template #actions>
                <WafStatusBadge v-if="installed && status !== 'not_installed'" :mode="settings.mode" />
            </template>
        </UiPageHeader>

        <!-- Not Installed State -->
        <UiCard v-if="!installed || status === 'not_installed'" class="p-8 text-center space-y-6">
            <div class="w-16 h-16 rounded-theme-lg bg-theme-accent-subtle border border-theme-accent-border text-theme-accent-text flex items-center justify-center mx-auto">
                <ShieldCheck class="w-8 h-8" />
            </div>
            <div class="max-w-md mx-auto space-y-2">
                <h2 class="text-lg font-bold text-theme-text-primary">{{ __('ModSecurity is Not Installed') }}</h2>
                <p class="text-xs text-theme-text-secondary leading-relaxed">
                    ModSecurity is an on-demand security module in LiteControl. Installing it configures the web server WAF engine and deploys OWASP Core Rule Set (CRS) 4.x automatically.
                </p>
            </div>
            <div>
                <UiButton variant="primary" @click="installModSec">
                    <Download class="w-4 h-4" />
                    <span>{{ __('Install ModSecurity Module') }}</span>
                </UiButton>
            </div>
        </UiCard>

        <!-- Installed Admin Dashboard -->
        <template v-else>
            <UiAlert v-if="engineError" variant="warning">
                Could not query live engine telemetry: {{ engineError }}. Showing persisted database configuration.
            </UiAlert>

            <UiAlert v-if="settings.last_error" variant="danger">
                Last sync error: {{ settings.last_error }}
            </UiAlert>

            <!-- Engine & CRS Status Card -->
            <UiCard class="space-y-4">
                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                    <div class="flex items-center gap-3">
                        <div class="p-2.5 rounded-theme-md bg-theme-success-bg text-theme-success-text border border-theme-success-border">
                            <Server class="w-5 h-5" />
                        </div>
                        <div>
                            <h2 class="text-sm sm:text-base font-bold text-theme-text-primary">
                                Engine &amp; OWASP CRS Status
                            </h2>
                            <p class="text-xs text-theme-text-secondary">
                                {{ engineLabel }}
                                <span v-if="engine.waf_engine"> · {{ engine.waf_engine }}</span>
                                <span v-if="engine.os_family"> · {{ engine.os_family }}</span>
                            </p>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <UiBadge variant="info">
                            CRS {{ engine.crs_version || '4.x' }}
                        </UiBadge>
                        <UiBadge :variant="settings.sync_status === 'synced' ? 'success' : 'warning'">
                            <CheckCircle2 v-if="settings.sync_status === 'synced'" class="w-3 h-3" />
                            <AlertTriangle v-else class="w-3 h-3" />
                            {{ settings.sync_status }}
                        </UiBadge>
                        <UiBadge v-if="engine.selinux_enforcing" variant="warning">
                            SELinux Enforcing
                        </UiBadge>
                    </div>
                </div>

                <!-- Capability Flags Row -->
                <div class="pt-3 border-t border-theme-border-subtle flex flex-wrap items-center gap-2 text-[11px] text-theme-text-secondary">
                    <span class="font-semibold text-theme-text-muted uppercase tracking-wider mr-1">Engine Capabilities:</span>
                    <UiBadge :variant="capabilities.supports_htaccess_override ? 'info' : 'neutral'">
                        .htaccess Override: {{ capabilities.supports_htaccess_override ? 'Supported' : 'Not Applicable' }}
                    </UiBadge>
                    <UiBadge :variant="capabilities.supports_json_audit_log ? 'info' : 'neutral'">
                        Audit Format: {{ capabilities.supports_json_audit_log ? 'JSON' : 'Serial' }}
                    </UiBadge>
                    <UiBadge :variant="capabilities.supports_captcha_action ? 'info' : 'neutral'">
                        CAPTCHA Action: {{ capabilities.supports_captcha_action ? 'Supported' : 'Unavailable' }}
                    </UiBadge>
                </div>
            </UiCard>

            <!-- Navigation Tabs -->
            <UiTabs v-model="activeTab" :tabs="tabs" />

            <!-- Tab 1: Global Settings -->
            <UiCard v-if="activeTab === 'settings'" class="space-y-6">
                <form class="space-y-6" @submit.prevent="saveGlobalSettings">
                    <!-- Engine Mode & Paranoia -->
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <UiSelect
                            id="waf-global-mode"
                            v-model="form.mode"
                            label="Global WAF Mode"
                            hint="Per-domain modes can never exceed this server-wide ceiling."
                            :error="form.errors.mode"
                            :options="[
                                { value: 'on', label: 'On (Block & Log Attacks)' },
                                { value: 'detection_only', label: 'Detection Only (Log Only, Never Block)' },
                                { value: 'off', label: 'Off (Disabled Globally)' },
                            ]"
                        />

                        <UiSelect
                            id="waf-paranoia-level"
                            v-model="form.paranoia_level"
                            label="Blocking Paranoia Level (PL)"
                            hint="PL1 is recommended for general hosting; PL3–PL4 increases false positives."
                            :error="form.errors.paranoia_level"
                            :options="[
                                { value: 1, label: 'PL1 — Standard (Recommended)' },
                                { value: 2, label: 'PL2 — Elevated' },
                                { value: 3, label: 'PL3 — High' },
                                { value: 4, label: 'PL4 — Strict / Paranoid' },
                            ]"
                        />

                        <UiSelect
                            id="waf-detection-paranoia-level"
                            v-model="form.detection_paranoia_level"
                            label="Detection Paranoia Level"
                            hint="Optionally evaluate higher PL rules in log-only mode before raising blocking PL."
                            :error="form.errors.detection_paranoia_level"
                            :options="detectionPlOptions"
                        />
                    </div>

                    <!-- Anomaly Thresholds -->
                    <div class="pt-4 border-t border-theme-border-subtle grid grid-cols-1 md:grid-cols-2 gap-4">
                        <UiInput
                            id="waf-inbound-threshold"
                            v-model="form.anomaly_inbound_threshold"
                            type="number"
                            min="1"
                            max="100"
                            label="Inbound Anomaly Score Threshold"
                            hint="OWASP CRS default is 5 (Critical=5, Error=4, Warning=3, Notice=2)."
                            :error="form.errors.anomaly_inbound_threshold"
                        />

                        <UiInput
                            id="waf-outbound-threshold"
                            v-model="form.anomaly_outbound_threshold"
                            type="number"
                            min="1"
                            max="100"
                            label="Outbound Anomaly Score Threshold"
                            hint="OWASP CRS default is 4 (applies when outbound response inspection is enabled)."
                            :error="form.errors.anomaly_outbound_threshold"
                        />
                    </div>

                    <!-- Request Body Limits -->
                    <div class="pt-4 border-t border-theme-border-subtle space-y-3">
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <UiInput
                                id="waf-body-limit-mb"
                                v-model="bodyLimitMb"
                                type="number"
                                step="0.5"
                                min="0.13"
                                max="100"
                                label="Request Body Limit (MiB)"
                                hint="Maximum total request body inspected including file uploads (0.13–100 MiB; default 12.5 MiB)."
                                :error="form.errors.request_body_limit"
                            />

                            <UiInput
                                id="waf-body-no-files-kb"
                                v-model="bodyNoFilesLimitKb"
                                type="number"
                                step="64"
                                min="64"
                                max="16384"
                                label="Request Body Limit Without Files (KiB)"
                                hint="Maximum non-multipart JSON/form/CMS POST body (64–16384 KiB; default 1024 KiB)."
                                :error="form.errors.request_body_no_files_limit"
                            />
                        </div>

                        <UiAlert variant="info">
                            Setting the non-file body limit too low (e.g., 128 KiB) can cause unexpected HTTP 413/403 rejections on WordPress Gutenberg, page builders, or large JSON API payloads. Keep at least 1024 KiB (1 MiB) for CMS hosting.
                        </UiAlert>
                    </div>

                    <!-- Outbound Response Inspection Toggle -->
                    <div class="pt-4 border-t border-theme-border-subtle space-y-3">
                        <UiToggle
                            v-model="form.response_inspection_enabled"
                            label="Enable Outbound Response Body Inspection"
                            description="Inspects HTTP response bodies for data leaks and error disclosures (maps to CRS rule 900500)."
                        />

                        <UiAlert v-if="form.response_inspection_enabled" variant="warning">
                            <strong>RFDoS Notice:</strong> Enabling outbound response inspection increases CPU/memory usage per response and can expose servers to Response-Flood Denial-of-Service (RFDoS) if large dynamic pages are buffered. Leave disabled unless strictly required by compliance.
                        </UiAlert>
                    </div>

                    <!-- Submit Footer -->
                    <div class="pt-4 border-t border-theme-border-subtle flex items-center justify-end gap-3">
                        <UiButton type="submit" variant="primary" :disabled="form.processing">
                            <Save class="w-4 h-4" />
                            <span>{{ form.processing ? 'Validating & Applying...' : 'Save & Apply Global Config' }}</span>
                        </UiButton>
                    </div>
                </form>
            </UiCard>

            <!-- Tab 2: Global Disabled Rules -->
            <UiCard v-if="activeTab === 'exclusions'" class="space-y-6">
                <div class="space-y-1">
                    <h3 class="text-sm font-bold text-theme-text-primary">Global Disabled Rule IDs</h3>
                    <p class="text-xs text-theme-text-secondary">
                        Rules disabled here apply server-wide across all hosted domains. Site owners cannot re-enable globally disabled rules.
                    </p>
                </div>

                <UiAlert variant="info">
                    Protected core anomaly/blocking rules ({{ guardrails.protected_core_rule_ids.join(', ') }}) and OWASP CRS setup rules ({{ guardrails.protected_setup_min }}–{{ guardrails.protected_setup_max }}) cannot be excluded.
                </UiAlert>

                <div class="flex flex-col sm:flex-row gap-3 items-start sm:items-end">
                    <div class="w-full sm:w-72">
                        <UiInput
                            id="waf-add-global-rule"
                            v-model="newRuleIdInput"
                            type="number"
                            label="Add Rule ID to Disable Globally"
                            placeholder="e.g. 941100"
                            :error="ruleInputError"
                            @keyup.enter.prevent="addGlobalDisabledRule"
                        />
                    </div>
                    <UiButton variant="secondary" @click="addGlobalDisabledRule">
                        <Plus class="w-4 h-4" />
                        <span>Add Rule ID</span>
                    </UiButton>
                </div>

                <!-- Active Global Disabled Rules List -->
                <div v-if="form.global_disabled_rule_ids.length > 0" class="flex flex-wrap gap-2">
                    <div
                        v-for="ruleId in form.global_disabled_rule_ids"
                        :key="ruleId"
                        class="inline-flex items-center gap-2 px-3 py-1.5 rounded-theme-md bg-theme-bg-surface border border-theme-border text-xs font-mono text-theme-text-primary"
                    >
                        <span>#{{ ruleId }}</span>
                        <button
                            type="button"
                            @click="removeGlobalDisabledRule(ruleId)"
                            class="text-theme-text-muted hover:text-theme-danger-text transition-colors cursor-pointer"
                            :title="`Re-enable rule #${ruleId}`"
                        >
                            <Trash2 class="w-3.5 h-3.5" />
                        </button>
                    </div>
                </div>
                <div v-else class="p-6 rounded-theme-md bg-theme-bg-surface border border-theme-border text-center text-xs text-theme-text-muted">
                    No rules are currently disabled globally. All active OWASP CRS rules are enforced.
                </div>

                <div class="pt-4 border-t border-theme-border-subtle flex items-center justify-between gap-3">
                    <span class="inline-flex items-center gap-1.5 text-[11px] text-theme-text-muted">
                        <Lock class="w-3.5 h-3.5" />
                        Changes take effect after clicking Save &amp; Apply.
                    </span>
                    <UiButton variant="primary" :disabled="form.processing" @click="saveGlobalSettings">
                        <Save class="w-4 h-4" />
                        <span>{{ form.processing ? 'Applying...' : 'Save & Apply Global Rules' }}</span>
                    </UiButton>
                </div>
            </UiCard>

            <!-- Tab 3: Global Audit Logs -->
            <UiCard v-if="activeTab === 'logs'" class="space-y-4">
                <div>
                    <h3 class="text-sm font-bold text-theme-text-primary">Server-Wide WAF Audit Logs</h3>
                    <p class="text-xs text-theme-text-secondary">
                        Inspect blocked and detected requests across all domains. Sensitive headers and credentials are automatically redacted.
                    </p>
                </div>

                <WafAuditLogTable
                    endpoint="/security/modsecurity/logs"
                    :show-domain-column="true"
                    :domains="domains"
                    :allow-exclude="false"
                    :protected-core-rule-ids="guardrails.protected_core_rule_ids"
                    :protected-setup-min="guardrails.protected_setup_min"
                    :protected-setup-max="guardrails.protected_setup_max"
                />
            </UiCard>
        </template>
    </div>
</template>
