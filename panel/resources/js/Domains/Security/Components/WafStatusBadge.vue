<script setup lang="ts">
import { computed } from 'vue';
import UiBadge from '@shared/Ui/UiBadge.vue';

const props = defineProps<{
    mode: string;
    effectiveMode?: string;
}>();

const resolvedMode = computed(() => props.effectiveMode || props.mode || 'off');

const variant = computed(() => {
    switch (resolvedMode.value) {
        case 'on':
            return 'success';
        case 'detection_only':
            return 'warning';
        case 'off':
            return 'danger';
        default:
            return 'neutral';
    }
});

const label = computed(() => {
    const modeMap: Record<string, string> = {
        on: 'Blocking (On)',
        detection_only: 'Detection Only',
        off: 'Off',
        inherit: 'Inherit',
    };

    if (props.mode === 'inherit' && props.effectiveMode) {
        return `Inherit (${modeMap[props.effectiveMode] || props.effectiveMode})`;
    }

    return modeMap[props.mode] || props.mode;
});
</script>

<template>
    <UiBadge :variant="variant" class="uppercase tracking-wider">
        {{ label }}
    </UiBadge>
</template>
