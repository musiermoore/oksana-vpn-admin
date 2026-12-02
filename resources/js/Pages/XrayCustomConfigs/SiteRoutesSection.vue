<script setup>
import { computed, ref } from 'vue';
import Dialog from 'primevue/dialog';
import JsonSectionEditor from '../../Shared/JsonSectionEditor.vue';

const props = defineProps({
    routings: { type: Array, required: true },
    createUrl: { type: String, required: true },
    error: { type: String, default: '' },
});
const emit = defineEmits(['saved']);
const ids = defineModel({ type: Array, required: true });

const selected = computed(() => {
    const routingsById = new Map(props.routings.map((routing) => [routing.id, routing]));
    return ids.value.map((id) => routingsById.get(id)).filter(Boolean);
});
const available = computed(() => props.routings
    .filter((routing) => !ids.value.includes(routing.id))
    .map((routing) => ({ value: routing.id, label: routing.is_active ? routing.name : routing.name + ' · отключён' })));
const selectedId = ref(null);
const draggedIndex = ref(null);
const modalOpen = ref(false);
const editing = ref(null);
const draft = ref({});
const saving = ref(false);
const saveError = ref('');
const pretty = (value) => JSON.stringify(value, null, 2);
const jsonPreview = computed(() => pretty({
    rules: selected.value.filter((routing) => routing.is_active).flatMap((routing) => routing.routing.rules),
}));

const attach = (id) => {
    if (id && !ids.value.includes(id)) ids.value = [...ids.value, id];
    selectedId.value = null;
};

const detach = (id) => {
    ids.value = ids.value.filter((attached) => attached !== id);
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
    draft.value = {
        name: routing?.name || '',
        is_active: routing?.is_active ?? true,
        routing_json: pretty(routing?.routing || {
            rules: [{ type: 'field', domain: ['domain:example.org'], outboundTag: 'direct' }],
        }),
    };
    saveError.value = '';
    modalOpen.value = true;
};

const save = async () => {
    saving.value = true;
    saveError.value = '';
    try {
        const response = await fetch(editing.value?.update_url || props.createUrl, {
            method: editing.value ? 'PUT' : 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
            },
            body: JSON.stringify(draft.value),
        });
        const payload = await response.json();
        if (!response.ok) {
            saveError.value = Object.values(payload.errors || {}).flat().join(' ')
                || payload.message || 'Не удалось сохранить маршрут.';
            return;
        }

        emit('saved', payload.resource);
        if (!editing.value) attach(payload.resource.id);
        modalOpen.value = false;
    } catch {
        saveError.value = 'Не удалось сохранить маршрут. Повторите попытку.';
    } finally {
        saving.value = false;
    }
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
                <AppSelect v-model="selectedId" :options="available" filter placeholder="Выбрать существующий маршрут"
                    aria-label="Существующий маршрут" />
                <AppButton variant="secondary" type="button" :disabled="!selectedId" @click="attach(selectedId)">Подключить</AppButton>
                <AppButton variant="secondary" type="button" @click="openEditor()">+ Создать маршрут</AppButton>
            </div>
            <p v-if="!selected.length" class="route-muted">Маршруты сайтов пока не подключены.</p>
            <article v-for="(routing, index) in selected" :key="routing.id" class="site-route"
                @dragover.prevent @drop.prevent="drop(index)">
                <div class="site-route__header">
                    <span class="route-drag" draggable="true" title="Перетащите, чтобы изменить порядок"
                        @dragstart="draggedIndex = index" @dragend="draggedIndex = null">⠿</span>
                    <div class="site-route__title">
                        <strong>{{ routing.name }}</strong>
                        <small class="route-muted">{{ routing.is_active ? 'Включён' : 'Отключён' }}</small>
                    </div>
                    <div class="route-actions">
                        <AppButton variant="secondary" type="button" :disabled="index === 0" title="Выше"
                            aria-label="Переместить выше" @click="move(index, index - 1)">↑</AppButton>
                        <AppButton variant="secondary" type="button" :disabled="index === selected.length - 1" title="Ниже"
                            aria-label="Переместить ниже" @click="move(index, index + 1)">↓</AppButton>
                        <AppButton variant="secondary" type="button" @click="openEditor(routing)">Изменить</AppButton>
                        <AppButton variant="secondary" type="button" @click="detach(routing.id)">Отвязать</AppButton>
                    </div>
                </div>
                <ul class="site-route__preview">
                    <li v-for="(rule, ruleIndex) in routing.routing.rules" :key="ruleIndex">{{ summarize(rule) }}</li>
                </ul>
            </article>
        </div>
    </JsonSectionEditor>

    <Dialog v-model:visible="modalOpen" modal :closable="!saving" :close-on-escape="!saving"
        :header="editing ? 'Изменить маршрут' : 'Создать маршрут'" :style="{ width: 'min(44rem, calc(100vw - 2rem))' }">
        <form class="site-routes" @submit.prevent="save">
            <p v-if="editing" class="route-muted">Сохранение обновит маршрут во всех привязанных конфигурациях.</p>
            <label class="field"><span>Название</span><AppInput v-model="draft.name" required maxlength="255" /></label>
            <label class="field"><span>Статус</span><AppCheckbox v-model="draft.is_active" /></label>
            <label class="field">
                <span>Маршрутизация JSON</span>
                <AppTextarea v-model="draft.routing_json" :auto-resize="false" rows="12" spellcheck="false" required />
                <small v-if="editing?.is_managed">Правило подписок поддерживает одно назначение в rules. Используйте direct, proxy или block.</small>
                <small v-else>Используйте outboundTag для direct, proxy или block. Для конкретной группы укажите её метку в balancerTag.</small>
            </label>
            <p v-if="saveError" class="form-error" role="alert">{{ saveError }}</p>
            <div class="actions">
                <AppButton type="submit" :disabled="saving">{{ saving ? 'Сохранение…' : 'Сохранить маршрут' }}</AppButton>
                <AppButton variant="secondary" type="button" :disabled="saving" @click="modalOpen = false">Отмена</AppButton>
            </div>
        </form>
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
