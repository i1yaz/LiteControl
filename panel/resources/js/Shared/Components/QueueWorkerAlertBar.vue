<script setup lang="ts">
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { AlertTriangle } from '@lucide/vue';

interface QueueWorkerState {
    status: 'running' | 'failed' | 'stopped' | 'unknown';
    running: boolean;
    raw_state: string;
}

const page = usePage();

const queueWorker = computed<QueueWorkerState | null>(
    () => (page.props.queue_worker as QueueWorkerState | null) ?? null
);

const isDown = computed(() => queueWorker.value !== null && !queueWorker.value.running);

const statusLabel = computed(() => {
    const status = queueWorker.value?.status;
    if (status === 'failed') return 'failed';
    if (status === 'stopped') return 'stopped';
    return 'not running';
});
</script>

<template>
    <div
        v-if="isDown"
        role="alert"
        class="bg-theme-danger-bg border-b border-theme-danger-border px-5 py-2 text-xs flex flex-wrap items-center justify-between gap-2 text-theme-danger-text"
    >
        <div class="flex items-center gap-2">
            <AlertTriangle class="w-4 h-4 text-theme-danger shrink-0" />
            <span>
                <strong class="font-semibold">{{ __('Queue worker is not running') }}</strong>
                <span class="opacity-90">
                    ({{ statusLabel }}) — {{ __('Background tasks such as module installations will not process until litecontrol-worker is active.') }}
                </span>
            </span>
        </div>
        <Link
            href="/server/services"
            class="px-2.5 py-1 rounded-theme-sm bg-theme-danger text-theme-text-on-accent font-semibold hover:opacity-90 transition-opacity"
        >
            {{ __('Check Services') }}
        </Link>
    </div>
</template>
