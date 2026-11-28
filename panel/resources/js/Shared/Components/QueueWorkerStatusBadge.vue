<script setup lang="ts">
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';

interface QueueWorkerState {
    status: 'running' | 'failed' | 'stopped' | 'unknown';
    running: boolean;
    raw_state: string;
}

const page = usePage();

const queueWorker = computed<QueueWorkerState | null>(
    () => (page.props.queue_worker as QueueWorkerState | null) ?? null
);

const isRunning = computed(() => Boolean(queueWorker.value?.running));

const label = computed(() => {
    const status = queueWorker.value?.status;
    if (status === 'running') return 'Running';
    if (status === 'failed') return 'Failed';
    if (status === 'stopped') return 'Stopped';
    return 'Unknown';
});
</script>

<template>
    <Link
        v-if="queueWorker"
        href="/server/services"
        class="inline-flex items-center gap-2 px-3 py-1.5 rounded-theme-sm border text-xs font-medium transition-colors"
        :class="
            isRunning
                ? 'bg-theme-success-bg border-theme-success-border text-theme-success-text hover:opacity-90'
                : 'bg-theme-danger-bg border-theme-danger-border text-theme-danger-text hover:opacity-90'
        "
        :title="`litecontrol-worker: ${queueWorker.raw_state}`"
    >
        <span
            class="w-2 h-2 rounded-full shrink-0"
            :class="isRunning ? 'bg-theme-success' : 'bg-theme-danger animate-pulse'"
        ></span>
        <span>{{ __('Queue:') }} <strong class="font-semibold">{{ __(label) }}</strong></span>
    </Link>
</template>
