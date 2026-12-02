<script setup>
import { ref } from 'vue';
import SiteRoutingRule from './SiteRoutingRule.vue';
import { sortMatcherValues } from './siteRoutingMatchers.js';

const props = defineProps({
    routing: Object,
    createUrl: String,
    cancelHref: String,
    groups: { type: Array, default: () => [] },
});
const emit = defineEmits(['saved', 'cancel']);
const saving = defineModel('saving', { type: Boolean, default: false });
const saveError = ref('');
const mode = ref('visual');
const jsonDraft = ref('');
const draft = ref({
    name: props.routing?.name || '',
    is_active: props.routing?.is_active ?? true,
});

const defaultRule = () => ({ type: 'field', domain: [], outboundTag: 'direct' });
let nextRuleKey = 0;
const entry = (rule, index) => ({ key: nextRuleKey++, rule: { ...rule }, expanded: index === 0 });
const entries = ref((props.routing?.routing?.rules || [defaultRule()]).map(entry));
const matcherFields = ['domain', 'ip', 'port', 'network', 'protocol'];
const nonMatcherFields = ['type', 'outboundTag', 'balancerTag', 'ruleTag'];

const visualDocument = () => ({
    rules: entries.value.map(({ rule }) => Object.fromEntries(Object.entries(rule)
        .filter(([key, value]) => {
            if (!matcherFields.includes(key)) return true;
            if (Array.isArray(value)) return value.length > 0;
            return value !== null && value !== '';
        })
        .map(([key, value]) => [key, sortMatcherValues(key, value)]))),
});

const switchMode = (next) => {
    if (mode.value === next) return;
    saveError.value = '';
    if (next === 'json') {
        jsonDraft.value = JSON.stringify(visualDocument(), null, 2);
    } else {
        try {
            const parsed = JSON.parse(jsonDraft.value);
            if (!parsed || Object.keys(parsed).length !== 1 || !Array.isArray(parsed.rules) || !parsed.rules.length
                || !parsed.rules.every((rule) => rule && typeof rule === 'object' && !Array.isArray(rule))) {
                saveError.value = 'Укажите JSON-объект с непустым массивом rules.';
                return;
            }
            if (props.routing?.is_managed && parsed.rules.length !== 1) {
                saveError.value = 'Для правила подписок допустим один элемент в rules.';
                return;
            }
            entries.value = parsed.rules.map(entry);
        } catch {
            saveError.value = 'Исправьте синтаксис JSON, чтобы вернуться в конструктор.';
            return;
        }
    }
    mode.value = next;
};

const addRule = () => entries.value.push(entry(defaultRule(), 0));
const moveRule = (from, to) => {
    const [item] = entries.value.splice(from, 1);
    entries.value.splice(to, 0, item);
};

const save = async () => {
    if (saving.value) return;

    saveError.value = '';
    let routingJson = jsonDraft.value;
    if (mode.value === 'visual') {
        const document = visualDocument();
        const emptyRule = document.rules.findIndex((rule) =>
            Object.keys(rule).every((key) => nonMatcherFields.includes(key)));
        if (emptyRule !== -1) {
            saveError.value = `Добавьте условие для правила №${emptyRule + 1}.`;
            return;
        }
        routingJson = JSON.stringify(document);
    }

    saving.value = true;
    try {
        const response = await fetch(props.routing?.update_url || props.createUrl, {
            method: props.routing ? 'PUT' : 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
            },
            body: JSON.stringify({ ...draft.value, routing_json: routingJson }),
        });
        const payload = await response.json();
        if (!response.ok) {
            saveError.value = Object.values(payload.errors || {}).flat().join(' ')
                || payload.message || 'Не удалось сохранить маршрут.';
            return;
        }

        emit('saved', payload.resource);
    } catch {
        saveError.value = 'Не удалось сохранить маршрут. Повторите попытку.';
    } finally {
        saving.value = false;
    }
};
</script>

<template>
    <form class="stack" @submit.prevent="save">
        <p v-if="routing" class="muted">Сохранение обновит маршрут во всех привязанных конфигурациях.</p>
        <label class="field"><span>Название</span><AppInput v-model="draft.name" required maxlength="255" /></label>
        <label class="field"><span>Статус</span><AppCheckbox v-model="draft.is_active" /></label>
        <div class="editor-mode" role="group" aria-label="Режим редактирования">
            <button type="button" :aria-pressed="mode === 'visual'" @click="switchMode('visual')">Конструктор</button>
            <button type="button" :aria-pressed="mode === 'json'" @click="switchMode('json')">JSON</button>
        </div>
        <div v-if="mode === 'visual'" class="stack">
            <details v-for="(item, index) in entries" :key="item.key" :open="item.expanded" class="routing-rule"
                @toggle="item.expanded = $event.target.open">
                <summary>Правило {{ index + 1 }} · {{ item.rule.balancerTag || item.rule.outboundTag || 'Выберите назначение' }}</summary>
                <div class="stack routing-rule__body">
                    <SiteRoutingRule v-model="item.rule" :managed="routing?.is_managed" :groups="groups" />
                    <div v-if="entries.length > 1" class="actions">
                        <AppButton variant="secondary" type="button" size="small" :disabled="index === 0"
                            aria-label="Переместить правило выше" @click="moveRule(index, index - 1)">↑</AppButton>
                        <AppButton variant="secondary" type="button" size="small" :disabled="index === entries.length - 1"
                            aria-label="Переместить правило ниже" @click="moveRule(index, index + 1)">↓</AppButton>
                        <AppButton variant="ghost" type="button" size="small"
                            @click="entries.splice(index, 1)">Удалить правило</AppButton>
                    </div>
                </div>
            </details>
            <div v-if="!routing?.is_managed">
                <AppButton variant="secondary" type="button" @click="addRule">+ Добавить правило</AppButton>
            </div>
        </div>
        <label v-else class="field">
            <span>Маршрутизация JSON</span>
            <AppTextarea v-model="jsonDraft" :auto-resize="false" rows="12" spellcheck="false" required />
            <small v-if="routing?.is_managed">Правило подписок поддерживает одно назначение в rules. Используйте direct, proxy или block.</small>
            <small v-else>Используйте outboundTag для direct, proxy или block. Для конкретной группы укажите её метку в balancerTag.</small>
        </label>
        <p v-if="saveError" class="form-error" role="alert">{{ saveError }}</p>
        <div class="actions">
            <AppButton type="submit" :disabled="saving">{{ saving ? 'Сохранение…' : 'Сохранить маршрут' }}</AppButton>
            <AppButton variant="secondary" :href="cancelHref" type="button" :disabled="saving" @click="emit('cancel')">Отмена</AppButton>
        </div>
    </form>
</template>

<style scoped>
.editor-mode {
    display: inline-flex;
    justify-self: start;
    align-self: flex-start;
    gap: 0.15rem;
    padding: 0.2rem;
    border: 1px solid var(--border, #b8c7db);
    border-radius: 9px;
    background: var(--p-content-hover-background, #eaf0f6);
}

.editor-mode button {
    border: 0;
    border-radius: 6px;
    padding: 0.45rem 0.8rem;
    background: transparent;
    color: var(--muted);
    cursor: pointer;
    font: inherit;
}

.editor-mode button[aria-pressed="true"] {
    background: var(--p-content-background, #fff);
    color: var(--text);
    box-shadow: 0 1px 3px rgb(15 23 42 / 14%);
}

.editor-mode button:focus-visible {
    outline: 2px solid var(--p-primary-color);
    outline-offset: -2px;
}

.routing-rule {
    border: 1px solid var(--border, #b8c7db);
    border-radius: 10px;
}

.routing-rule summary {
    padding: 0.75rem;
    cursor: pointer;
    font-weight: 600;
    overflow-wrap: anywhere;
}

.routing-rule__body {
    padding: 0 0.75rem 0.75rem;
}
</style>
