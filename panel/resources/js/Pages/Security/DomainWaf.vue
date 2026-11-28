<script setup lang="ts">
import { ref, computed, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    ChevronLeft,
    ShieldCheck,
    SlidersHorizontal,
    FileText,
    ShieldOff,
    Save,
    Trash2,
    Plus,
    Lock,
    AlertTriangle,
} from '@lucide/vue';
import UiCard from '@shared/Ui/UiCard.vue';
import UiButton from '@shared/Ui/UiButton.vue';
import UiBadge from '@shared/Ui/UiBadge.vue';
import UiAlert from '@shared/Ui/UiAlert.vue';
import UiInput from '@shared/Ui/UiInput.vue';
import UiToggle from '@shared/Ui/UiToggle.vue';
import UiTabs from '@shared/Ui/UiTabs.vue';
import WafStatusBadge from '@domains/Security/Components/WafStatusBadge.vue';
import WafAuditLogTable from '@domains/Security/Components/WafAuditLogTable.vue';
import WafExclusionModal, { type ExclusionDraft } from '@domains/Security/Components/WafExclusionModal.vue';

interface UriExclusion {
    id: string;
    modsec_rule_id: number;
    uri_prefix: string;
    rule_id: number;
    reason: string | null;
    created_at: string | null;
}

const props = defineProps<{
    domain: {
        id: number;
        domain: string;
        status: string;
        ssl_enabled: boolean;
        user: { id: number; username: string } | null;
    };
    engine: {
        engine: string;
        engine_version: string;
        waf_engine: string;
        module_installed: boolean;
        crs_version: string;
    };
    capabilities: {
        supports_htaccess_override: boolean;
        supports_json_audit_log: boolean;
        supports_concurrent_audit_log: boolean;
        supports_captcha_action: boolean;
    };
    engineError?: string | null;
    globalSettings: {
        mode: string;
        paranoia_level: number;
        global_disabled_rule_ids: number[];
    };
    domainSetting: {
        mode: string;
        effective_mode: string;
        disabled_rule_ids: number[];
        uri_rule_exclusions: UriExclusion[];
        allow_htaccess_override: boolean;
        sync_status: string;
        last_error: string | null;
        applied_at: string | null;
    };
    guardrails: {
        min_rule_id: number;
        max_rule_id: number;
        protected_core_rule_ids: number[];
        protected_setup_min: number;
        protected_setup_max: number;
        max_uri_prefix_length: number;
    };
}>();

const activeTab = ref('settings');
const logRefreshKey = ref(0);

const tabs = [
    { id: 'settings', label: 'Protection Mode', icon: SlidersHorizontal },
    { id: 'logs', label: 'Blocked & Detected Hits', icon: FileText },
    { id: 'exclusions', label: 'Active Exclusions', icon: ShieldOff },
];

const strictnessRank: Record<string, number> = {
    off: 0,
    detection_only: 1,
    on: 2,
};

const globalRank = computed(() => strictnessRank[props.globalSettings.mode] ?? 0);

const modeOptions = computed(() => [
    {
        value: 'inherit',
        label: `Inherit Server Mode (${props.globalSettings.mode.replace('_', ' ')})`,
        description: 'Follows the global server WAF enforcement mode automatically.',
        disabled: false,
    },
    {
        value: 'on',
        label: 'On (Blocking)',
        description: 'Actively blocks malicious requests matching OWASP CRS rules.',
        disabled: strictnessRank.on > globalRank.value,
    },
    {
        value: 'detection_only',
        label: 'Detection Only',
        description: 'Logs matched rules without blocking traffic. Ideal for tuning false positives.',
        disabled: strictnessRank.detection_only > globalRank.value,
    },
    {
        value: 'off',
        label: 'Off',
        description: 'Disables WAF inspection for this domain only.',
        disabled: false,
    },
]);

const settingsForm = useForm({
    mode: props.domainSetting.mode,
    disabled_rule_ids: [...props.domainSetting.disabled_rule_ids],
    uri_rule_exclusions: props.domainSetting.uri_rule_exclusions.map((ex) => ({
        id: ex.id,
        uri_prefix: ex.uri_prefix,
        rule_id: ex.rule_id,
        reason: ex.reason || '',
    })),
    allow_htaccess_override: props.domainSetting.allow_htaccess_override,
});

watch(
    () => props.domainSetting,
    (val) => {
        settingsForm.mode = val.mode;
        settingsForm.disabled_rule_ids = [...val.disabled_rule_ids];
        settingsForm.uri_rule_exclusions = val.uri_rule_exclusions.map((ex) => ({
            id: ex.id,
            uri_prefix: ex.uri_prefix,
            rule_id: ex.rule_id,
            reason: ex.reason || '',
        }));
        settingsForm.allow_htaccess_override = val.allow_htaccess_override;
    },
    { deep: true },
);

const saveDomainSettings = () => {
    settingsForm.put(`/domains/${props.domain.id}/waf`, {
        preserveScroll: true,
    });
};

// 1-Click Exclusion Modal State
const exclusionModalOpen = ref(false);
const exclusionDraft = ref<ExclusionDraft | null>(null);
const exclusionSubmitting = ref(false);

const openExclusionModal = (draft: ExclusionDraft) => {
    exclusionDraft.value = draft;
    exclusionModalOpen.value = true;
};

const submitExclusionModal = (payload: { scope: 'uri' | 'domain'; rule_id: number; uri_prefix?: string; reason: string }) => {
    exclusionSubmitting.value = true;
    router.post(`/domains/${props.domain.id}/waf/exclusions`, payload, {
        preserveScroll: true,
        onFinish: () => {
            exclusionSubmitting.value = false;
            exclusionModalOpen.value = false;
            logRefreshKey.value++;
        },
    });
};

// Manual Add Exclusion Form (in Exclusions tab)
const manualExclusionForm = useForm({
    scope: 'uri' as 'uri' | 'domain',
    rule_id: '',
    uri_prefix: '/',
    reason: '',
});

const submitManualExclusion = () => {
    manualExclusionForm
        .transform((data) => ({
            scope: data.scope,
            rule_id: Number.parseInt(String(data.rule_id), 10),
            uri_prefix: data.scope === 'uri' ? data.uri_prefix.trim() : undefined,
            reason: data.reason.trim() || undefined,
        }))
        .post(`/domains/${props.domain.id}/waf/exclusions`, {
            preserveScroll: true,
            onSuccess: () => {
                manualExclusionForm.reset('rule_id', 'reason');
                manualExclusionForm.uri_prefix = '/';
            },
        });
};

const removingKey = ref<string | null>(null);

const removeUriExclusion = (id: string) => {
    removingKey.value = `uri:${id}`;
    router.delete(`/domains/${props.domain.id}/waf/exclusions`, {
        data: { scope: 'uri', id },
        preserveScroll: true,
        onFinish: () => {
            removingKey.value = null;
        },
    });
};

const removeDomainRuleExclusion = (ruleId: number) => {
    removingKey.value = `domain:${ruleId}`;
    router.delete(`/domains/${props.domain.id}/waf/exclusions`, {
        data: { scope: 'domain', rule_id: ruleId },
        preserveScroll: true,
        onFinish: () => {
            removingKey.value = null;
        },
    });
};
</script>

<template>
    <Head :title="`WAF Protection: ${domain.domain}`" />

    <div class="max-w-6xl mx-auto space-y-6">
        <!-- Back Navigation & Header -->
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div class="flex items-center gap-3">
                <a
                    :href="`/domains/${domain.id}/manage`"
                    class="p-2 rounded-theme-md bg-theme-bg-surface hover:bg-theme-border text-theme-text-secondary hover:text-theme-text-primary border border-theme-border transition-colors"
                    title="Back to Website Management"
                >
                    <ChevronLeft class="w-4 h-4" />
                </a>

                <div>
                    <div class="flex flex-wrap items-center gap-2.5">
                        <ShieldCheck class="w-5 h-5 text-theme-accent" />
                        <h1 class="text-xl sm:text-2xl font-extrabold text-theme-text-primary tracking-tight">
                            {{ domain.domain }} — WAF
                        </h1>
                        <WafStatusBadge :mode="domainSetting.mode" :effective-mode="domainSetting.effective_mode" />
                    </div>
                    <p class="text-xs text-theme-text-secondary mt-1">
                        OWASP CRS {{ engine.crs_version || '4.x' }} · Server Paranoia Level PL{{ globalSettings.paranoia_level }}
                        <span v-if="domain.user"> · Owner: <strong class="text-theme-text-primary">{{ domain.user.username }}</strong></span>
                    </p>
                </div>
            </div>
        </div>

        <UiAlert v-if="engineError" variant="warning">
            Engine status telemetry unavailable: {{ engineError }}.
        </UiAlert>

        <UiAlert v-if="domainSetting.last_error" variant="danger">
            Last WAF sync error: {{ domainSetting.last_error }}
        </UiAlert>

        <!-- Tabs -->
        <UiTabs v-model="activeTab" :tabs="tabs" />

        <!-- Tab 1: Protection Mode & Capability-Driven Options -->
        <UiCard v-if="activeTab === 'settings'" class="space-y-6">
            <form class="space-y-6" @submit.prevent="saveDomainSettings">
                <div class="space-y-2">
                    <h2 class="text-sm font-bold text-theme-text-primary">Domain WAF Enforcement Mode</h2>
                    <p class="text-xs text-theme-text-secondary">
                        Choose how the Web Application Firewall inspects requests for <strong>{{ domain.domain }}</strong>.
                        Options stricter than the server-wide mode (<strong>{{ globalSettings.mode.replace('_', ' ') }}</strong>) are automatically disabled.
                    </p>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    <label
                        v-for="opt in modeOptions"
                        :key="opt.value"
                        :class="[
                            'p-4 rounded-theme-md border transition-colors flex items-start gap-3',
                            opt.disabled
                                ? 'bg-theme-bg-surface/50 border-theme-border-subtle opacity-60 cursor-not-allowed'
                                : settingsForm.mode === opt.value
                                    ? 'bg-theme-accent-subtle border-theme-accent cursor-pointer'
                                    : 'bg-theme-bg-card border-theme-border hover:bg-theme-bg-surface cursor-pointer',
                        ]"
                    >
                        <input
                            v-model="settingsForm.mode"
                            type="radio"
                            name="waf_domain_mode"
                            :value="opt.value"
                            :disabled="opt.disabled"
                            class="mt-1 accent-theme-accent"
                        />
                        <div class="space-y-1 flex-1">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-xs sm:text-sm font-semibold text-theme-text-primary">{{ opt.label }}</span>
                                <span
                                    v-if="opt.disabled"
                                    class="inline-flex items-center gap-1 text-[10px] font-medium px-1.5 py-0.5 rounded-theme-badge bg-theme-bg-surface text-theme-text-muted border border-theme-border"
                                >
                                    <Lock class="w-2.5 h-2.5" />
                                    Capped by Server
                                </span>
                            </div>
                            <p class="text-[11px] text-theme-text-secondary">{{ opt.description }}</p>
                        </div>
                    </label>
                </div>

                <p v-if="settingsForm.errors.mode" class="text-xs text-theme-danger-text">
                    {{ settingsForm.errors.mode }}
                </p>

                <!-- Capability-Driven Engine Toggles (renders automatically when supported by active engine) -->
                <div
                    v-if="capabilities.supports_htaccess_override || capabilities.supports_captcha_action"
                    class="pt-4 border-t border-theme-border-subtle space-y-4"
                >
                    <h3 class="text-xs font-bold uppercase tracking-wider text-theme-text-secondary">
                        Engine-Supported Options
                    </h3>

                    <UiToggle
                        v-if="capabilities.supports_htaccess_override"
                        v-model="settingsForm.allow_htaccess_override"
                        label="Allow .htaccess WAF Override"
                        description="Allow ModSecurity directives inside this domain's .htaccess file. Keep disabled to prevent CMS files from disabling WAF."
                    />

                    <div
                        v-if="capabilities.supports_captcha_action"
                        class="p-3 rounded-theme-md bg-theme-info-bg border border-theme-info-border text-xs text-theme-info-text"
                    >
                        This web server engine supports native CAPTCHA challenge actions for triggered WAF rules.
                    </div>
                </div>

                <div class="pt-4 border-t border-theme-border-subtle flex items-center justify-end">
                    <UiButton type="submit" variant="primary" :disabled="settingsForm.processing">
                        <Save class="w-4 h-4" />
                        <span>{{ settingsForm.processing ? 'Applying...' : 'Save Domain WAF Mode' }}</span>
                    </UiButton>
                </div>
            </form>
        </UiCard>

        <!-- Tab 2: Blocked / Detected Hits Viewer with 1-Click Exclusions -->
        <UiCard v-if="activeTab === 'logs'" class="space-y-4">
            <div>
                <h2 class="text-sm font-bold text-theme-text-primary">WAF Security Hits for {{ domain.domain }}</h2>
                <p class="text-xs text-theme-text-secondary">
                    Expand any hit to inspect matched OWASP CRS rules and apply a 1-click URI-scoped or domain-wide exclusion for false positives.
                </p>
            </div>

            <WafAuditLogTable
                :endpoint="`/domains/${domain.id}/waf/logs`"
                :show-domain-column="false"
                :allow-exclude="true"
                :protected-core-rule-ids="guardrails.protected_core_rule_ids"
                :protected-setup-min="guardrails.protected_setup_min"
                :protected-setup-max="guardrails.protected_setup_max"
                :refresh-key="logRefreshKey"
                @exclude-rule="openExclusionModal"
            />
        </UiCard>

        <!-- Tab 3: Active Exclusions & Manual Rule Exclusion -->
        <div v-if="activeTab === 'exclusions'" class="space-y-6">
            <!-- Add Manual Exclusion -->
            <UiCard class="space-y-4">
                <div>
                    <h2 class="text-sm font-bold text-theme-text-primary">Add Rule Exclusion</h2>
                    <p class="text-xs text-theme-text-secondary">
                        Exclude a specific OWASP CRS Rule ID for a URI path prefix (recommended) or across the entire domain.
                    </p>
                </div>

                <form class="space-y-4" @submit.prevent="submitManualExclusion">
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 items-end">
                        <div class="space-y-1.5">
                            <label class="block text-xs font-medium text-theme-text-secondary">Scope</label>
                            <div class="grid grid-cols-2 gap-1.5">
                                <button
                                    type="button"
                                    @click="manualExclusionForm.scope = 'uri'"
                                    :class="[
                                        'px-3 py-2 rounded-theme-md text-xs font-medium border transition-colors cursor-pointer',
                                        manualExclusionForm.scope === 'uri'
                                            ? 'bg-theme-accent text-theme-text-on-accent border-theme-accent'
                                            : 'bg-theme-bg-input text-theme-text-secondary border-theme-border hover:bg-theme-bg-surface',
                                    ]"
                                >
                                    URI Path
                                </button>
                                <button
                                    type="button"
                                    @click="manualExclusionForm.scope = 'domain'"
                                    :class="[
                                        'px-3 py-2 rounded-theme-md text-xs font-medium border transition-colors cursor-pointer',
                                        manualExclusionForm.scope === 'domain'
                                            ? 'bg-theme-accent text-theme-text-on-accent border-theme-accent'
                                            : 'bg-theme-bg-input text-theme-text-secondary border-theme-border hover:bg-theme-bg-surface',
                                    ]"
                                >
                                    Domain-Wide
                                </button>
                            </div>
                        </div>

                        <UiInput
                            id="manual-rule-id"
                            v-model="manualExclusionForm.rule_id"
                            type="number"
                            label="Rule ID"
                            placeholder="e.g. 941100"
                            :error="manualExclusionForm.errors.rule_id"
                            required
                        />

                        <UiInput
                            v-if="manualExclusionForm.scope === 'uri'"
                            id="manual-uri-prefix"
                            v-model="manualExclusionForm.uri_prefix"
                            label="URI Prefix"
                            placeholder="/wp-admin/post.php"
                            :error="manualExclusionForm.errors.uri_prefix"
                            required
                        />

                        <UiInput
                            id="manual-reason"
                            v-model="manualExclusionForm.reason"
                            label="Reason (Optional)"
                            placeholder="e.g. Rich text editor"
                            :error="manualExclusionForm.errors.reason"
                        />
                    </div>

                    <UiAlert v-if="manualExclusionForm.scope === 'domain'" variant="warning">
                        <div class="flex items-center gap-2">
                            <AlertTriangle class="w-4 h-4 shrink-0" />
                            <span>Domain-wide exclusions disable the rule for every URL on <strong>{{ domain.domain }}</strong>. Prefer URI Path exclusions whenever possible.</span>
                        </div>
                    </UiAlert>

                    <div class="flex justify-end">
                        <UiButton type="submit" variant="primary" size="sm" :disabled="manualExclusionForm.processing">
                            <Plus class="w-4 h-4" />
                            <span>{{ manualExclusionForm.processing ? 'Adding...' : 'Add Exclusion' }}</span>
                        </UiButton>
                    </div>
                </form>
            </UiCard>

            <!-- URI-Scoped Exclusions Table -->
            <UiCard class="space-y-4">
                <div class="flex items-center justify-between">
                    <div>
                        <h3 class="text-sm font-bold text-theme-text-primary">URI-Scoped Exclusions</h3>
                        <p class="text-xs text-theme-text-secondary">
                            Rules disabled only when the request path starts with the specified URI prefix.
                        </p>
                    </div>
                    <UiBadge variant="info">{{ domainSetting.uri_rule_exclusions.length }}</UiBadge>
                </div>

                <div v-if="domainSetting.uri_rule_exclusions.length > 0" class="overflow-x-auto rounded-theme-md border border-theme-border">
                    <table class="w-full text-left border-collapse text-xs">
                        <thead>
                            <tr class="border-b border-theme-border bg-theme-bg-surface text-theme-text-secondary uppercase tracking-wider text-[11px]">
                                <th class="px-3 py-2 font-semibold">URI Prefix</th>
                                <th class="px-3 py-2 font-semibold">Rule ID</th>
                                <th class="px-3 py-2 font-semibold">Reason</th>
                                <th class="px-3 py-2 font-semibold text-right">Action</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-theme-border-subtle">
                            <tr v-for="ex in domainSetting.uri_rule_exclusions" :key="ex.id" class="hover:bg-theme-bg-surface/50">
                                <td class="px-3 py-2.5 font-mono text-theme-text-primary">{{ ex.uri_prefix }}</td>
                                <td class="px-3 py-2.5 font-mono font-semibold text-theme-accent-text">#{{ ex.rule_id }}</td>
                                <td class="px-3 py-2.5 text-theme-text-secondary">{{ ex.reason || '—' }}</td>
                                <td class="px-3 py-2.5 text-right">
                                    <UiButton
                                        size="xs"
                                        variant="danger"
                                        :disabled="removingKey === `uri:${ex.id}`"
                                        @click="removeUriExclusion(ex.id)"
                                    >
                                        <Trash2 class="w-3.5 h-3.5" />
                                        <span>Revert</span>
                                    </UiButton>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div v-else class="p-6 rounded-theme-md bg-theme-bg-surface border border-theme-border text-center text-xs text-theme-text-muted">
                    No URI-scoped exclusions configured for {{ domain.domain }}.
                </div>
            </UiCard>

            <!-- Domain-Wide Disabled Rules -->
            <UiCard class="space-y-4">
                <div class="flex items-center justify-between">
                    <div>
                        <h3 class="text-sm font-bold text-theme-text-primary">Domain-Wide Disabled Rules</h3>
                        <p class="text-xs text-theme-text-secondary">
                            Rules disabled across all paths of {{ domain.domain }}.
                        </p>
                    </div>
                    <UiBadge variant="warning">{{ domainSetting.disabled_rule_ids.length }}</UiBadge>
                </div>

                <div v-if="domainSetting.disabled_rule_ids.length > 0" class="flex flex-wrap gap-2">
                    <div
                        v-for="ruleId in domainSetting.disabled_rule_ids"
                        :key="ruleId"
                        class="inline-flex items-center gap-2 px-3 py-1.5 rounded-theme-md bg-theme-bg-surface border border-theme-border text-xs font-mono text-theme-text-primary"
                    >
                        <span>#{{ ruleId }}</span>
                        <button
                            type="button"
                            :disabled="removingKey === `domain:${ruleId}`"
                            @click="removeDomainRuleExclusion(ruleId)"
                            class="text-theme-text-muted hover:text-theme-danger-text transition-colors cursor-pointer"
                            :title="`Re-enable rule #${ruleId}`"
                        >
                            <Trash2 class="w-3.5 h-3.5" />
                        </button>
                    </div>
                </div>
                <div v-else class="p-6 rounded-theme-md bg-theme-bg-surface border border-theme-border text-center text-xs text-theme-text-muted">
                    No domain-wide rule exclusions configured.
                </div>

                <!-- Read-only Globally Disabled Rules Notice -->
                <div
                    v-if="globalSettings.global_disabled_rule_ids.length > 0"
                    class="pt-4 border-t border-theme-border-subtle space-y-2"
                >
                    <p class="text-xs text-theme-text-secondary flex items-center gap-1.5">
                        <Lock class="w-3.5 h-3.5 text-theme-text-muted" />
                        <span>Disabled globally by server administrator (read-only):</span>
                    </p>
                    <div class="flex flex-wrap gap-1.5">
                        <UiBadge v-for="gid in globalSettings.global_disabled_rule_ids" :key="gid" variant="neutral">
                            #{{ gid }}
                        </UiBadge>
                    </div>
                </div>
            </UiCard>
        </div>

        <!-- 1-Click Exclusion Modal -->
        <WafExclusionModal
            :show="exclusionModalOpen"
            :domain-name="domain.domain"
            :draft="exclusionDraft"
            :submitting="exclusionSubmitting"
            @close="exclusionModalOpen = false"
            @submit="submitExclusionModal"
        />
    </div>
</template>
