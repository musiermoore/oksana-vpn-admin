<script setup>
import AppIcon from '../../Shared/AppIcon.vue';

const props = defineProps({
    label: { type: String, required: true },
    icon: { type: String, required: true },
});
</script>

<template>
    <AppButton size="small" :title="props.label" :aria-label="props.label">
        <AppIcon :name="props.icon" />
    </AppButton>
</template>
