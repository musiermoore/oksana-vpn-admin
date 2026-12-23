<script setup>
import { computed } from 'vue';

const props = defineProps({
    geodata: { type: [Object, Array], default: null },
});

const hasGeodata = computed(() => props.geodata !== null && Object.keys(props.geodata).length > 0);
</script>

<template>
    <details v-if="hasGeodata" class="geodata-details">
        <summary>Геоданные источника</summary>
        <pre>{{ JSON.stringify(geodata, null, 2) }}</pre>
    </details>
    <small v-else>Геоданные в источнике отсутствуют</small>
</template>

<style scoped>
.geodata-details summary {
    cursor: pointer;
}

.geodata-details pre {
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}
</style>
