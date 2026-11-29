<script setup lang="ts">
import { computed } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { LogOut, ShieldAlert } from '@lucide/vue';

const page = usePage();

const isImpersonating = computed(() => Boolean((page.props.auth as Record<string, any>)?.is_impersonating));
const currentUser = computed(() => (page.props.auth as Record<string, any>)?.user || null);
const impersonator = computed(() => (page.props.auth as Record<string, any>)?.impersonator || null);

const stopImpersonating = () => {
    router.post('/impersonation/revert');
};
</script>

<template>
    <div
        v-if="isImpersonating"
        class="w-full px-4 py-2 text-xs flex flex-wrap items-center justify-between gap-3 border-b"
        style="
            background: color-mix(in srgb, var(--theme-warning, #f59e0b) 16%, var(--theme-bg-surface, #111827));
            border-color: color-mix(in srgb, var(--theme-warning, #f59e0b) 40%, transparent);
            color: var(--theme-text-primary, #f9fafb);
        "
    >
        <div class="flex items-center gap-2 min-w-0">
            <ShieldAlert class="w-4 h-4 shrink-0" style="color: var(--theme-warning, #f59e0b)" />
            <span class="truncate">
                Impersonating
                <strong class="font-semibold">{{ currentUser?.username || currentUser?.name }}</strong>
                <span v-if="impersonator" class="opacity-80">
                    (signed in as {{ impersonator.username }})
                </span>
            </span>
        </div>

        <button
            type="button"
            class="inline-flex items-center gap-1.5 px-3 py-1 rounded-md text-xs font-medium transition-opacity hover:opacity-90 cursor-pointer"
            style="
                background: var(--theme-warning, #f59e0b);
                color: #111827;
            "
            @click="stopImpersonating"
        >
            <LogOut class="w-3.5 h-3.5" />
            <span>Stop Impersonating</span>
        </button>
    </div>
</template>
