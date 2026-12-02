<script setup>
import { computed, ref } from 'vue';
import { sortMatcherValues } from './siteRoutingMatchers.js';

const props = defineProps({
    type: { type: String, required: true },
    label: { type: String, required: true },
    placeholder: { type: String, required: true },
});
const model = defineModel({ type: [Array, String, Number], required: true });
const input = ref('');
const split = (value) => String(value ?? '').split(/[,\n]+/).map((token) => token.trim()).filter(Boolean);
const values = computed(() => sortMatcherValues(
    props.type,
    Array.isArray(model.value) ? model.value.map(String) : split(model.value),
));

const publish = (next) => {
    model.value = props.type === 'port' ? next.join(',') : sortMatcherValues(props.type, next);
};

const commit = (text = input.value) => {
    const added = split(text).map((token) => props.type === 'domain' && !token.includes(':') ? `domain:${token}` : token);
    if (added.length) publish([...new Set([...values.value, ...added])]);
    input.value = '';
};

const paste = (event) => {
    const text = event.clipboardData?.getData('text') || '';
    if (split(text).length > 1) {
        event.preventDefault();
        commit(`${input.value}\n${text}`);
    }
};

const commitOnComma = (event) => {
    if (event.key !== ',') return;
    event.preventDefault();
    commit();
};
</script>

<template>
    <div class="match-values">
        <span v-for="(token, index) in values" :key="index" class="match-value">
            {{ token }}
            <button type="button" :aria-label="`Удалить ${token}`"
                @click="publish(values.filter((_, position) => position !== index))">×</button>
        </span>
        <input v-model="input" type="text" :aria-label="label" :placeholder="placeholder" autocomplete="off"
            @keydown.enter.prevent="commit()" @keydown="commitOnComma" @paste="paste" @blur="commit()">
    </div>
</template>

<style scoped>
.match-values {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.35rem;
    padding: 0.35rem 0.5rem;
    border: 1px solid var(--border, #b8c7db);
    border-radius: 8px;
}

.match-values:focus-within {
    border-color: var(--p-primary-color);
}

.match-value {
    display: inline-flex;
    align-items: center;
    gap: 0.3rem;
    max-width: 100%;
    padding: 0.2rem 0.45rem;
    background: var(--p-content-hover-background, #eaf0f6);
    border-radius: 6px;
    overflow-wrap: anywhere;
}

.match-value button {
    border: 0;
    background: transparent;
    color: var(--muted);
    cursor: pointer;
    font: inherit;
}

.match-values input {
    flex: 1 1 12rem;
    min-width: 8rem;
    min-height: 1.8rem;
    padding: 0.2rem;
    border: 0;
    outline: none;
    box-shadow: none;
    background: transparent;
    color: inherit;
    font: inherit;
}
</style>
