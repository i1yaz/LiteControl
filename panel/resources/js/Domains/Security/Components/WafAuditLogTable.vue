<script setup lang="ts">
import { ref, reactive, onMounted, watch } from 'vue';
import {
    RefreshCw,
    Search,
    ChevronDown,
    ChevronUp,
    ChevronLeft,
    ChevronRight,
    ShieldOff,
    Lock,
    FileWarning,
} from '@lucide/vue';
import UiButton from '@shared/Ui/UiButton.vue';
import UiBadge from '@shared/Ui/UiBadge.vue';
import UiInput from '@shared/Ui/UiInput.vue';
import UiSelect from '@shared/Ui/UiSelect.vue';
import UiAlert from '@shared/Ui/UiAlert.vue';

export interface WafAuditRuleMatch {
    id: number;
    message: string;
    tags?: string[];
}

export interface WafAuditHit {
    id: string;
    timestamp: string;
    domain: string;
    client_ip: string;
    method: string;
    uri: string;
    http_status: number;
    action: string;
    anomaly_score: number;
    rules: WafAuditRuleMatch[];
    redacted_request_summary: string;
}

const props = withDefaults(
    defineProps<{
        endpoint: string;
        showDomainColumn?: boolean;
        domains?: Array<{ id: number; domain: string }>;
        allowExclude?: boolean;
        protectedCoreRuleIds?: number[];
        protectedSetupMin?: number;
        protectedSetupMax?: number;
        refreshKey?: number;
    }>(),
    {
        showDomainColumn: false,
        domains: () => [],
        allowExclude: false,
        protectedCoreRuleIds: () => [949110, 959100, 980130, 980140],
        protectedSetupMin: 900000,
        protectedSetupMax: 901999,
        refreshKey: 0,
    },
);

const emit = defineEmits<{
    (e: 'exclude-rule', payload: { ruleId: number; ruleMessage: string; uriPrefix: string; scope: 'uri' | 'domain' }): void;
}>();

const hits = ref<WafAuditHit[]>([]);
const totalCount = ref(0);
const loading = ref(false);
const errorMessage = ref<string | null>(null);
const expandedId = ref<string | null>(null);

const filters = reactive({
    domain: '',
    client_ip: '',
    rule_id: '',
    action: '',
    since: '',
    until: '',
    limit: 25,
    offset: 0,
});

const isProtectedRule = (ruleId: number): boolean => {
    if (props.protectedCoreRuleIds.includes(ruleId)) return true;
    return ruleId >= props.protectedSetupMin && ruleId <= props.protectedSetupMax;
};

const normalizeUriPrefix = (rawUri: string): string => {
    const stripped = (rawUri || '/').split('?')[0].trim();
    if (!stripped.startsWith('/')) return '/';
    return stripped.slice(0, 256);
};

const fetchLogs = async () => {
    loading.value = true;
    errorMessage.value = null;

    try {
        const params = new URLSearchParams();
        if (props.showDomainColumn && filters.domain.trim()) params.set('domain', filters.domain.trim());
        if (filters.client_ip.trim()) params.set('client_ip', filters.client_ip.trim());
        if (filters.rule_id.trim()) params.set('rule_id', filters.rule_id.trim());
        if (filters.action) params.set('action', filters.action);
        if (filters.since) params.set('since', new Date(filters.since).toISOString());
        if (filters.until) params.set('until', new Date(filters.until).toISOString());
        params.set('limit', String(filters.limit));
        params.set('offset', String(filters.offset));

        const res = await fetch(`${props.endpoint}?${params.toString()}`, {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        });

        const data = await res.json();
        if (!res.ok) {
            errorMessage.value = data.error || data.message || 'Failed to load WAF audit logs.';
            hits.value = [];
            totalCount.value = 0;
            return;
        }

        hits.value = Array.isArray(data.hits) ? data.hits : [];
        totalCount.value = Number(data.count ?? hits.value.length);
    } catch {
        errorMessage.value = 'Network error while fetching WAF audit logs.';
        hits.value = [];
    } finally {
        loading.value = false;
    }
};

const applyFilters = () => {
    filters.offset = 0;
    fetchLogs();
};

const resetFilters = () => {
    filters.domain = '';
    filters.client_ip = '';
    filters.rule_id = '';
    filters.action = '';
    filters.since = '';
    filters.until = '';
    filters.offset = 0;
    fetchLogs();
};

const prevPage = () => {
    if (filters.offset <= 0) return;
    filters.offset = Math.max(0, filters.offset - filters.limit);
    fetchLogs();
};

const nextPage = () => {
    if (filters.offset + filters.limit >= totalCount.value) return;
    filters.offset += filters.limit;
    fetchLogs();
};

const toggleExpand = (id: string) => {
    expandedId.value = expandedId.value === id ? null : id;
};

const formatTimestamp = (ts: string): string => {
    if (!ts) return '—';
    const d = new Date(ts);
    return Number.isNaN(d.getTime()) ? ts : d.toLocaleString();
};

onMounted(fetchLogs);
watch(() => props.refreshKey, fetchLogs);
</script>

<template>
    <div class="space-y-4">
        <!-- Filters Bar -->
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 items-end">
            <UiSelect
                v-if="showDomainColumn"
                id="waf-log-domain"
                v-model="filters.domain"
                label="Domain"
            >
                <option value="">All Domains</option>
                <option v-for="d in domains" :key="d.id" :value="d.domain">
                    {{ d.domain }}
                </option>
            </UiSelect>

            <UiInput
                id="waf-log-ip"
                v-model="filters.client_ip"
                label="Client IP"
                placeholder="e.g. 203.0.113.10"
                @keyup.enter="applyFilters"
            />

            <UiInput
                id="waf-log-rule"
                v-model="filters.rule_id"
                label="Rule ID"
                placeholder="e.g. 941100"
                @keyup.enter="applyFilters"
            />

            <UiSelect
                id="waf-log-action"
                v-model="filters.action"
                label="Action"
                :options="[
                    { value: '', label: 'All Actions' },
                    { value: 'blocked', label: 'Blocked' },
                    { value: 'detected', label: 'Detected' },
                ]"
            />

            <UiInput
                id="waf-log-since"
                v-model="filters.since"
                type="datetime-local"
                label="Since"
            />

            <div class="flex items-center gap-2">
                <UiButton variant="primary" size="sm" :disabled="loading" @click="applyFilters">
                    <Search class="w-3.5 h-3.5" />
                    <span>Filter</span>
                </UiButton>
                <UiButton variant="ghost" size="sm" :disabled="loading" @click="resetFilters">
                    Reset
                </UiButton>
                <UiButton variant="secondary" size="sm" :disabled="loading" @click="fetchLogs" title="Refresh logs">
                    <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': loading }" />
                </UiButton>
            </div>
        </div>

        <UiAlert v-if="errorMessage" variant="danger">
            {{ errorMessage }}
        </UiAlert>

        <!-- Audit Hits Table -->
        <div class="overflow-x-auto rounded-theme-md border border-theme-border bg-theme-bg-card">
            <table class="w-full text-left border-collapse text-xs">
                <thead>
                    <tr class="border-b border-theme-border bg-theme-bg-surface text-theme-text-secondary uppercase tracking-wider text-[11px]">
                        <th class="px-3 py-2.5 font-semibold">Timestamp</th>
                        <th v-if="showDomainColumn" class="px-3 py-2.5 font-semibold">Domain</th>
                        <th class="px-3 py-2.5 font-semibold">Client IP</th>
                        <th class="px-3 py-2.5 font-semibold">Request</th>
                        <th class="px-3 py-2.5 font-semibold">Status</th>
                        <th class="px-3 py-2.5 font-semibold">Action</th>
                        <th class="px-3 py-2.5 font-semibold">Matched Rules</th>
                        <th class="px-3 py-2.5 font-semibold text-right">Details</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-theme-border-subtle">
                    <tr v-if="loading && hits.length === 0">
                        <td :colspan="showDomainColumn ? 8 : 7" class="px-4 py-8 text-center text-theme-text-muted">
                            Loading WAF audit logs...
                        </td>
                    </tr>
                    <tr v-else-if="hits.length === 0">
                        <td :colspan="showDomainColumn ? 8 : 7" class="px-4 py-8 text-center text-theme-text-muted">
                            <div class="flex flex-col items-center gap-2">
                                <FileWarning class="w-6 h-6 text-theme-text-muted" />
                                <span>No WAF audit hits match the current filters.</span>
                            </div>
                        </td>
                    </tr>

                    <template v-for="hit in hits" :key="hit.id">
                        <tr class="hover:bg-theme-bg-surface/60 transition-colors">
                            <td class="px-3 py-2.5 whitespace-nowrap text-theme-text-secondary font-mono text-[11px]">
                                {{ formatTimestamp(hit.timestamp) }}
                            </td>
                            <td v-if="showDomainColumn" class="px-3 py-2.5 whitespace-nowrap font-mono font-medium text-theme-text-primary">
                                {{ hit.domain || '—' }}
                            </td>
                            <td class="px-3 py-2.5 whitespace-nowrap font-mono text-theme-text-primary">
                                {{ hit.client_ip || '—' }}
                            </td>
                            <td class="px-3 py-2.5 max-w-xs truncate font-mono text-theme-text-primary" :title="`${hit.method} ${hit.uri}`">
                                <span class="font-bold text-theme-accent-text mr-1">{{ hit.method }}</span>
                                <span>{{ hit.uri }}</span>
                            </td>
                            <td class="px-3 py-2.5 whitespace-nowrap font-mono text-theme-text-secondary">
                                {{ hit.http_status || '—' }}
                            </td>
                            <td class="px-3 py-2.5 whitespace-nowrap">
                                <UiBadge :variant="hit.action === 'blocked' ? 'danger' : 'warning'" class="uppercase">
                                    {{ hit.action }}
                                </UiBadge>
                            </td>
                            <td class="px-3 py-2.5">
                                <div class="flex flex-wrap gap-1.5">
                                    <span
                                        v-for="rule in (hit.rules || []).slice(0, 3)"
                                        :key="rule.id"
                                        class="inline-flex items-center gap-1 px-2 py-0.5 rounded-theme-badge bg-theme-bg-surface border border-theme-border text-[11px] font-mono text-theme-text-primary"
                                        :title="rule.message"
                                    >
                                        #{{ rule.id }}
                                    </span>
                                    <span
                                        v-if="(hit.rules || []).length > 3"
                                        class="text-[11px] text-theme-text-muted self-center"
                                    >
                                        +{{ hit.rules.length - 3 }} more
                                    </span>
                                </div>
                            </td>
                            <td class="px-3 py-2.5 text-right whitespace-nowrap">
                                <button
                                    type="button"
                                    @click="toggleExpand(hit.id)"
                                    class="inline-flex items-center gap-1 px-2 py-1 rounded-theme-sm text-theme-accent-text hover:bg-theme-bg-surface transition-colors cursor-pointer"
                                >
                                    <span>{{ expandedId === hit.id ? 'Hide' : 'Inspect' }}</span>
                                    <ChevronUp v-if="expandedId === hit.id" class="w-3.5 h-3.5" />
                                    <ChevronDown v-else class="w-3.5 h-3.5" />
                                </button>
                            </td>
                        </tr>

                        <!-- Expandable Redacted Detail Drawer -->
                        <tr v-if="expandedId === hit.id" class="bg-theme-bg-surface/80">
                            <td :colspan="showDomainColumn ? 8 : 7" class="px-4 py-4 space-y-4">
                                <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                                    <!-- Matched Rules + 1-Click Exclusions -->
                                    <div class="space-y-2">
                                        <div class="flex items-center justify-between">
                                            <h4 class="text-xs font-semibold text-theme-text-primary uppercase tracking-wider">
                                                Matched Rules (Anomaly Score: {{ hit.anomaly_score }})
                                            </h4>
                                        </div>
                                        <div class="space-y-2">
                                            <div
                                                v-for="rule in hit.rules"
                                                :key="rule.id"
                                                class="p-2.5 rounded-theme-md bg-theme-bg-card border border-theme-border space-y-2"
                                            >
                                                <div class="flex items-start justify-between gap-2">
                                                    <div>
                                                        <span class="font-mono font-bold text-theme-accent-text">#{{ rule.id }}</span>
                                                        <p class="text-xs text-theme-text-primary mt-0.5">{{ rule.message || 'Rule matched' }}</p>
                                                    </div>

                                                    <div v-if="allowExclude" class="flex items-center gap-1.5 shrink-0">
                                                        <span
                                                            v-if="isProtectedRule(rule.id)"
                                                            class="inline-flex items-center gap-1 px-2 py-1 rounded-theme-badge bg-theme-bg-surface border border-theme-border text-[10px] text-theme-text-muted"
                                                            title="Core anomaly/blocking rules cannot be excluded"
                                                        >
                                                            <Lock class="w-3 h-3" />
                                                            Protected
                                                        </span>
                                                        <template v-else>
                                                            <UiButton
                                                                size="xs"
                                                                variant="secondary"
                                                                @click="emit('exclude-rule', {
                                                                    ruleId: rule.id,
                                                                    ruleMessage: rule.message || '',
                                                                    uriPrefix: normalizeUriPrefix(hit.uri),
                                                                    scope: 'uri',
                                                                })"
                                                            >
                                                                <ShieldOff class="w-3 h-3" />
                                                                <span>Exclude for URI</span>
                                                            </UiButton>
                                                            <UiButton
                                                                size="xs"
                                                                variant="ghost"
                                                                @click="emit('exclude-rule', {
                                                                    ruleId: rule.id,
                                                                    ruleMessage: rule.message || '',
                                                                    uriPrefix: normalizeUriPrefix(hit.uri),
                                                                    scope: 'domain',
                                                                })"
                                                            >
                                                                Domain-Wide
                                                            </UiButton>
                                                        </template>
                                                    </div>
                                                </div>

                                                <div v-if="rule.tags && rule.tags.length > 0" class="flex flex-wrap gap-1">
                                                    <span
                                                        v-for="tag in rule.tags.slice(0, 6)"
                                                        :key="tag"
                                                        class="px-1.5 py-0.5 rounded-theme-sm bg-theme-bg-surface text-[10px] font-mono text-theme-text-muted border border-theme-border-subtle"
                                                    >
                                                        {{ tag }}
                                                    </span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Redacted Request Summary -->
                                    <div class="space-y-2">
                                        <h4 class="text-xs font-semibold text-theme-text-primary uppercase tracking-wider">
                                            Redacted Request Summary
                                        </h4>
                                        <pre class="p-3 rounded-theme-md bg-theme-bg-card border border-theme-border font-mono text-[11px] text-theme-text-secondary whitespace-pre-wrap break-all max-h-64 overflow-y-auto">{{ hit.redacted_request_summary || 'No request summary captured.' }}</pre>
                                        <p class="text-[11px] text-theme-text-muted">
                                            Sensitive headers and fields (Authorization, Cookie, API keys, passwords, tokens) are automatically redacted before leaving the server.
                                        </p>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        <!-- Pagination Footer -->
        <div class="flex items-center justify-between text-xs text-theme-text-secondary">
            <span>
                Showing
                <strong>{{ hits.length > 0 ? filters.offset + 1 : 0 }}</strong>–<strong>{{ filters.offset + hits.length }}</strong>
                of <strong>{{ totalCount }}</strong> hits
            </span>
            <div class="flex items-center gap-2">
                <UiButton variant="secondary" size="xs" :disabled="loading || filters.offset <= 0" @click="prevPage">
                    <ChevronLeft class="w-3.5 h-3.5" />
                    <span>Previous</span>
                </UiButton>
                <UiButton
                    variant="secondary"
                    size="xs"
                    :disabled="loading || filters.offset + filters.limit >= totalCount"
                    @click="nextPage"
                >
                    <span>Next</span>
                    <ChevronRight class="w-3.5 h-3.5" />
                </UiButton>
            </div>
        </div>
    </div>
</template>
