<script setup>
import NetworkActionButton from './NetworkActionButton.vue';
import { computed, ref } from 'vue';
import Dialog from 'primevue/dialog';
import JsonSectionEditor from '../../Shared/JsonSectionEditor.vue';
import SiteRoutingForm from '../XrayRoutings/SiteRoutingForm.vue';
import SiteRoutingSelect from './SiteRoutingSelect.vue';

const props = defineProps({
    routings: { type: Array, required: true },
    createUrl: { type: String, required: true },
    error: { type: String, default: '' },
    groups: { type: Array, default: () => [] },
});
const emit = defineEmits(['saved']);
const ids = defineModel({ type: Array, required: true });

const selected = computed(() => {
    const routingsById = new Map(props.routings.map((routing) => [routing.id, routing]));
    return ids.value.map((id) => routingsById.get(id)).filter(Boolean);
});
const available = computed(() => props.routings
    .filter((routing) => !ids.value.includes(routing.id))
    .map((routing) => ({
        value: routing.id,
        name: routing.name,
        isActive: routing.is_active,
        label: `#${routing.id} · ${routing.name}${routing.is_active ? '' : ' · отключён'}`,
    })));
const selectedId = ref(null);
const replacingId = ref(null);
const replacementId = ref(null);
const draggedIndex = ref(null);
const modalOpen = ref(false);
const editing = ref(null);
const saving = ref(false);
const pretty = (value) => JSON.stringify(value, null, 2);
const jsonPreview = computed(() => pretty({
    rules: selected.value.filter((routing) => routing.is_active).flatMap((routing) => routing.routing.rules),
}));

const attach = (id) => {
    if (id && !ids.value.includes(id)) {
        ids.value = [...ids.value, id];
        if (replacementId.value === id) replacementId.value = null;
    }
    selectedId.value = null;
};

const startReplacement = (id) => {
    replacingId.value = id;
    replacementId.value = null;
};

const cancelReplacement = () => {
    replacingId.value = null;
    replacementId.value = null;
};

const replace = () => {
    const id = replacementId.value;
    if (!id || ids.value.includes(id)) return;

    ids.value = ids.value.map((attached) => attached === replacingId.value ? id : attached);
    if (selectedId.value === id) selectedId.value = null;
    cancelReplacement();
};

const detach = (id) => {
    ids.value = ids.value.filter((attached) => attached !== id);
    if (replacingId.value === id) cancelReplacement();
};

const move = (from, to) => {
    if (from === null || from === to || to < 0 || to >= ids.value.length) return;
    const reordered = [...ids.value];
    const [id] = reordered.splice(from, 1);
    reordered.splice(to, 0, id);
    ids.value = reordered;
};

const drop = (index) => {
    move(draggedIndex.value, index);
    draggedIndex.value = null;
};

const openEditor = (routing = null) => {
    editing.value = routing;
    modalOpen.value = true;
};

const routeSaved = (routing) => {
    emit('saved', routing);
    if (!editing.value) attach(routing.id);
    modalOpen.value = false;
};

const summarize = (rule) => {
    const conditions = Object.entries(rule)
        .filter(([key]) => !['type', 'outboundTag', 'balancerTag'].includes(key))
        .map(([key, value]) => `${key} ${Array.isArray(value) ? value.join(', ') : value}`);
    return `${conditions.join(' + ')} → ${rule.balancerTag || rule.outboundTag}`;
};
</script>

<template>
    <JsonSectionEditor :model-value="jsonPreview" title="Маршруты сайтов"
        description="Подключайте общие маршруты. Правила применяются сверху вниз."
        :error="error" json-readonly>
        <div class="site-routes">
            <div class="route-toolbar">
                <SiteRoutingSelect v-model="selectedId" :options="available" placeholder="Выбрать существующий маршрут" />
                <NetworkActionButton variant="secondary" icon="link" label="Подключить выбранный маршрут" :disabled="!selectedId" @click="attach(selectedId)" />
                <NetworkActionButton variant="secondary" icon="plus" label="Создать маршрут" @click="openEditor()" />
            </div>
            <p v-if="!selected.length" class="route-muted">Маршруты сайтов пока не подключены.</p>
            <article v-for="(routing, index) in selected" :key="routing.id" class="site-route"
                @dragover.prevent @drop.prevent="drop(index)">
                <div class="site-route__header">
                    <span class="route-drag" draggable="true" title="Перетащите, чтобы изменить порядок"
                        @dragstart="draggedIndex = index" @dragend="draggedIndex = null">⠿</span>
                    <div class="site-route__title">
                        <strong><small class="site-route__id">#{{ routing.id }}</small> {{ routing.name }}</strong>
                        <small class="route-muted">{{ routing.is_active ? 'Включён' : 'Отключён' }}</small>
                    </div>
                    <div class="route-actions">
                        <NetworkActionButton variant="secondary" icon="arrowUp" label="Переместить выше" :disabled="index === 0" @click="move(index, index - 1)" />
                        <NetworkActionButton variant="secondary" icon="arrowDown" label="Переместить ниже" :disabled="index === selected.length - 1" @click="move(index, index + 1)" />
                        <NetworkActionButton variant="secondary" icon="edit" label="Изменить маршрут" @click="openEditor(routing)" />
                        <NetworkActionButton v-if="available.length && replacingId !== routing.id" variant="secondary" icon="swap" label="Заменить маршрут" @click="startReplacement(routing.id)" />
                        <NetworkActionButton variant="secondary" icon="close" label="Отвязать маршрут" @click="detach(routing.id)" />
                    </div>
                </div>
                <div v-if="replacingId === routing.id" class="route-toolbar site-route__replacement">
                    <SiteRoutingSelect v-model="replacementId" :options="available" placeholder="Маршрут для замены" />
                    <AppButton variant="secondary" type="button" :disabled="!replacementId" @click="replace">Заменить</AppButton>
                    <AppButton variant="ghost" type="button" @click="cancelReplacement">Отмена</AppButton>
                </div>
                <ul class="site-route__preview">
                    <li v-for="(rule, ruleIndex) in routing.routing.rules" :key="ruleIndex">{{ summarize(rule) }}</li>
                </ul>
            </article>
        </div>
    </JsonSectionEditor>

    <Dialog v-model:visible="modalOpen" modal :closable="!saving" :close-on-escape="!saving"
        :header="editing ? 'Изменить маршрут' : 'Создать маршрут'" :style="{ width: 'min(44rem, calc(100vw - 2rem))' }">
        <SiteRoutingForm v-if="modalOpen" v-model:saving="saving" :routing="editing" :create-url="createUrl" :groups="groups"
            @saved="routeSaved" @cancel="modalOpen = false" />
    </Dialog>
</template>

<style scoped>
.site-routes {
    display: grid;
    gap: 1rem;
}

.route-toolbar,
.route-actions,
.site-route__header {
    align-items: center;
    display: flex;
    flex-wrap: wrap;
    gap: 0.5rem;
}

.route-toolbar :deep(.p-select) {
    flex: 1 1 16rem;
    width: auto;
}

.site-route {
    border: 1px solid var(--border, #b8c7db);
    border-radius: 14px;
    padding: 0.75rem;
}

.site-route__title {
    display: grid;
    flex: 1 1 10rem;
    overflow-wrap: anywhere;
}

.site-route__id {
    color: var(--muted);
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}

.site-route__replacement {
    margin-top: 0.75rem;
}

.site-route__preview {
    margin: 0.6rem 0 0;
    padding-left: 1.8rem;
    color: var(--muted);
    overflow-wrap: anywhere;
}

.route-drag {
    color: var(--muted);
    cursor: grab;
}

.route-muted {
    color: var(--muted);
    margin: 0;
}
</style>
