<script setup lang="ts">
import { ref, watch, computed } from 'vue';
import { ShieldOff, AlertTriangle } from '@lucide/vue';
import UiModal from '@shared/Ui/UiModal.vue';
import UiButton from '@shared/Ui/UiButton.vue';
import UiInput from '@shared/Ui/UiInput.vue';
import UiAlert from '@shared/Ui/UiAlert.vue';

export interface ExclusionDraft {
    ruleId: number;
    ruleMessage?: string;
    uriPrefix: string;
    scope: 'uri' | 'domain';
}

const props = defineProps<{
    show: boolean;
    domainName: string;
    draft: ExclusionDraft | null;
    submitting?: boolean;
}>();

const emit = defineEmits<{
    (e: 'close'): void;
    (e: 'submit', payload: { scope: 'uri' | 'domain'; rule_id: number; uri_prefix?: string; reason: string }): void;
}>();

const scope = ref<'uri' | 'domain'>('uri');
const uriPrefix = ref('/');
const reason = ref('');

watch(
    () => props.draft,
    (val) => {
        if (!val) return;
        scope.value = val.scope || 'uri';
        uriPrefix.value = val.uriPrefix || '/';
        reason.value = val.ruleMessage ? `False positive: ${val.ruleMessage}`.slice(0, 180) : '';
    },
    { immediate: true },
);

const canSubmit = computed(() => {
    if (!props.draft || !props.draft.ruleId) return false;
    if (scope.value === 'uri') {
        return uriPrefix.value.trim().startsWith('/');
    }
    return true;
});

const handleSubmit = () => {
    if (!props.draft || !canSubmit.value) return;
    emit('submit', {
        scope: scope.value,
        rule_id: props.draft.ruleId,
        uri_prefix: scope.value === 'uri' ? uriPrefix.value.trim() : undefined,
        reason: reason.value.trim(),
    });
};
</script>

<template>
    <UiModal
        :show="show"
        :title="`Exclude WAF Rule #${draft?.ruleId ?? ''}`"
        max-width="lg"
        @close="emit('close')"
    >
        <div v-if="draft" class="space-y-4">
            <div class="p-3 rounded-theme-md bg-theme-bg-surface border border-theme-border text-xs space-y-1">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-theme-text-muted">Domain</span>
                    <span class="font-mono font-semibold text-theme-text-primary">{{ domainName }}</span>
                </div>
                <div class="flex items-center justify-between gap-2">
                    <span class="text-theme-text-muted">Rule ID</span>
                    <span class="font-mono font-semibold text-theme-accent-text">#{{ draft.ruleId }}</span>
                </div>
                <p v-if="draft.ruleMessage" class="text-theme-text-secondary pt-1 border-t border-theme-border-subtle">
                    {{ draft.ruleMessage }}
                </p>
            </div>

            <!-- Scope Selector -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <button
                    type="button"
                    @click="scope = 'uri'"
                    :class="[
                        'p-3 rounded-theme-md border text-left transition-colors cursor-pointer space-y-1',
                        scope === 'uri'
                            ? 'bg-theme-accent-subtle border-theme-accent text-theme-text-primary'
                            : 'bg-theme-bg-card border-theme-border text-theme-text-secondary hover:bg-theme-bg-surface',
                    ]"
                >
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-semibold">This URI Path Only</span>
                        <span class="text-[10px] font-semibold uppercase px-1.5 py-0.5 rounded-theme-badge bg-theme-success-bg text-theme-success-text border border-theme-success-border">
                            Recommended
                        </span>
                    </div>
                    <p class="text-[11px] text-theme-text-muted">
                        Disables this rule only for requests matching the URI prefix below.
                    </p>
                </button>

                <button
                    type="button"
                    @click="scope = 'domain'"
                    :class="[
                        'p-3 rounded-theme-md border text-left transition-colors cursor-pointer space-y-1',
                        scope === 'domain'
                            ? 'bg-theme-warning-bg border-theme-warning-border text-theme-text-primary'
                            : 'bg-theme-bg-card border-theme-border text-theme-text-secondary hover:bg-theme-bg-surface',
                    ]"
                >
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-semibold">Entire Domain</span>
                        <AlertTriangle class="w-3.5 h-3.5 text-theme-warning-text" />
                    </div>
                    <p class="text-[11px] text-theme-text-muted">
                        Disables this rule across all URLs on {{ domainName }}.
                    </p>
                </button>
            </div>

            <UiInput
                v-if="scope === 'uri'"
                id="waf-exclusion-uri-prefix"
                v-model="uriPrefix"
                label="URI Prefix"
                placeholder="/wp-admin/post.php"
                hint="Must start with '/'. No whitespace, quotes, backticks, semicolons, or '..'."
                required
            />

            <UiAlert v-else variant="warning">
                Excluding Rule #{{ draft.ruleId }} for the entire domain reduces WAF coverage across all endpoints of
                <strong>{{ domainName }}</strong>. Prefer a URI-scoped exclusion whenever possible.
            </UiAlert>

            <UiInput
                id="waf-exclusion-reason"
                v-model="reason"
                label="Reason / Note (Optional)"
                placeholder="e.g. CMS editor rich-text payload false positive"
            />
        </div>

        <template #footer>
            <UiButton variant="ghost" :disabled="submitting" @click="emit('close')">
                Cancel
            </UiButton>
            <UiButton
                :variant="scope === 'domain' ? 'warning' : 'primary'"
                :disabled="!canSubmit || submitting"
                @click="handleSubmit"
            >
                <ShieldOff class="w-4 h-4" />
                <span>{{ submitting ? 'Applying...' : 'Apply Exclusion' }}</span>
            </UiButton>
        </template>
    </UiModal>
</template>
