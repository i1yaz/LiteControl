<script setup lang="ts">
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { Users } from '@lucide/vue';

interface TeamContext {
    owner_id: number;
    owner_username: string;
    owner_name: string;
    role: string;
    role_label: string;
}

const page = usePage();

const teamContext = computed<TeamContext | null>(() => {
    return ((page.props.auth as Record<string, any>)?.team_context as TeamContext | null) || null;
});
</script>

<template>
    <div
        v-if="teamContext"
        class="w-full px-4 py-1.5 text-xs flex flex-wrap items-center justify-between gap-2 border-b"
        style="
            background: color-mix(in srgb, var(--theme-accent, #3b82f6) 10%, var(--theme-bg-surface, #111827));
            border-color: color-mix(in srgb, var(--theme-accent, #3b82f6) 28%, transparent);
            color: var(--theme-text-primary, #f9fafb);
        "
    >
        <div class="flex items-center gap-2 min-w-0">
            <Users class="w-3.5 h-3.5 shrink-0" style="color: var(--theme-accent, #3b82f6)" />
            <span class="truncate">
                Collaborating on
                <strong class="font-semibold">{{ teamContext.owner_username }}</strong>
                <span v-if="teamContext.owner_name && teamContext.owner_name !== teamContext.owner_username" class="opacity-75">
                    ({{ teamContext.owner_name }})
                </span>
            </span>
        </div>

        <span
            class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium"
            style="
                background: color-mix(in srgb, var(--theme-accent, #3b82f6) 18%, transparent);
                color: var(--theme-accent, #3b82f6);
            "
        >
            Role: {{ teamContext.role_label }}
        </span>
    </div>
</template>
