<script setup>
import Select from 'primevue/select';

defineProps({
    options: { type: Array, required: true },
    placeholder: { type: String, required: true },
});
const model = defineModel({ type: Number, default: null });
</script>

<template>
    <Select v-model="model" :options="options" option-label="label" option-value="value"
        :placeholder="placeholder" :aria-label="placeholder" filter filter-placeholder="Поиск по названию или ID" fluid>
        <template #option="{ option }">
            <span class="routing-option">
                <span>{{ option.name }}<small v-if="!option.isActive"> · отключён</small></span>
                <small class="routing-id">#{{ option.value }}</small>
            </span>
        </template>
    </Select>
</template>

<style scoped>
.routing-option {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 0.75rem;
    width: 100%;
}

.routing-option > span {
    min-width: 0;
    overflow-wrap: anywhere;
}

.routing-option small {
    color: var(--muted);
}

.routing-id {
    flex-shrink: 0;
    padding: 0.1rem 0.35rem;
    border-radius: 4px;
    background: var(--p-content-hover-background, #eaf0f6);
    font-variant-numeric: tabular-nums;
}
</style>
