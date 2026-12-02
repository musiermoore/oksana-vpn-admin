<script setup>
import { computed, ref } from 'vue';
import SiteRoutingMatchValues from './SiteRoutingMatchValues.vue';

const props = defineProps({
    managed: Boolean,
    groups: { type: Array, default: () => [] },
});
const rule = defineModel({ type: Object, required: true });
const newMatcher = ref(null);

const matchers = {
    domain: { label: 'Домены', placeholder: 'Домен или geosite:…' },
    ip: { label: 'IP-адреса', placeholder: 'IP-адрес, CIDR или geoip:…' },
    port: { label: 'Порты', placeholder: 'Порт или диапазон' },
    network: { label: 'Сеть' },
    protocol: { label: 'Протоколы', placeholder: 'Например, http или tls' },
};
const networkOptions = [
    { value: 'tcp', label: 'TCP' },
    { value: 'udp', label: 'UDP' },
    { value: 'tcp,udp', label: 'TCP + UDP' },
];
const subscriptionTargets = [
    { value: 'direct', label: 'Напрямую' },
    { value: 'proxy', label: 'Через прокси' },
    { value: 'block', label: 'Блокировать' },
];
const targets = computed(() => props.managed ? subscriptionTargets : [
    ...subscriptionTargets,
    { value: 'balancer', label: 'Группа исходящих подключений' },
    { value: 'outbound', label: 'Исходящее подключение по метке' },
]);

const has = (key) => Object.hasOwn(rule.value, key);
const activeMatchers = computed(() => Object.keys(matchers).filter(has));
const matcherOptions = computed(() => Object.entries(matchers)
    .filter(([key]) => !has(key))
    .map(([value, matcher]) => ({ value, label: matcher.label })));
const hasExtraFields = computed(() => Object.keys(rule.value)
    .some((key) => !Object.hasOwn(matchers, key) && !['type', 'outboundTag', 'balancerTag'].includes(key)));
const target = computed(() => {
    if (has('balancerTag')) return 'balancer';
    const tag = rule.value.outboundTag;
    if (tag === 'blocked') return 'block';
    return subscriptionTargets.some((option) => option.value === tag) ? tag : 'outbound';
});
const groupOptions = computed(() => {
    const tag = rule.value.balancerTag;
    return tag && !props.groups.some((group) => group.value === tag)
        ? [...props.groups, { value: tag, label: tag }]
        : props.groups;
});
const networks = computed(() => Array.isArray(rule.value.network)
    ? [...rule.value.network].sort().join(',')
    : String(rule.value.network ?? '').split(',').map((network) => network.trim()).sort().join(','));

const setField = (key, value) => {
    rule.value = { ...rule.value, [key]: value };
};

const setTarget = (value) => {
    const next = { ...rule.value };
    delete next.outboundTag;
    delete next.balancerTag;
    if (value === 'balancer') {
        next.balancerTag = props.groups[0]?.value ?? '';
    } else {
        next.outboundTag = value === 'outbound' ? '' : value;
    }
    rule.value = next;
};

const addMatcher = () => {
    if (!newMatcher.value) return;
    setField(newMatcher.value, newMatcher.value === 'network' ? 'tcp,udp' : []);
    newMatcher.value = null;
};

const removeMatcher = (key) => {
    const next = { ...rule.value };
    delete next[key];
    rule.value = next;
};

const matchValues = (value) => {
    if (typeof value === 'string') return value.split(',').map((token) => token.trim()).filter(Boolean);
    return Array.isArray(value) ? value : [];
};

const setMatcher = (key, values) => {
    if (key !== 'domain') {
        setField(key, values);
        return;
    }

    const ips = values.filter((token) => token.startsWith('geoip:'));
    if (ips.length === 0) {
        setField(key, values);
        return;
    }

    rule.value = {
        ...rule.value,
        domain: values.filter((token) => !token.startsWith('geoip:')),
        ip: [...new Set([...matchValues(rule.value.ip), ...ips])],
    };
};

const canEditMatcher = (value) => value === null || typeof value === 'string' || typeof value === 'number'
    || (Array.isArray(value) && value.every((item) => typeof item === 'string' || typeof item === 'number'));
</script>

<template>
    <div class="stack">
        <div class="grid grid--two">
            <label class="field">
                <span>Направить через</span>
                <AppSelect :model-value="target" :options="targets" @update:model-value="setTarget" />
            </label>
            <label v-if="target === 'balancer'" class="field">
                <span>Группа назначения</span>
                <AppSelect v-if="groups.length" :model-value="rule.balancerTag" :options="groupOptions"
                    placeholder="Выберите группу" filter @update:model-value="setField('balancerTag', $event)" />
                <AppInput v-else :model-value="rule.balancerTag" placeholder="Метка группы"
                    @update:model-value="setField('balancerTag', $event)" />
            </label>
            <label v-if="target === 'outbound'" class="field">
                <span>Метка исходящего подключения</span>
                <AppInput :model-value="rule.outboundTag" @update:model-value="setField('outboundTag', $event)" />
            </label>
        </div>

        <div v-for="key in activeMatchers" :key="key" class="rule-matcher">
            <div class="rule-matcher__header">
                <strong>{{ matchers[key].label }}</strong>
                <AppButton variant="ghost" type="button" size="small" @click="removeMatcher(key)">Удалить условие</AppButton>
            </div>
            <AppSelect v-if="key === 'network'" :model-value="networks" :options="networkOptions"
                aria-label="Сеть" @update:model-value="setField('network', $event)" />
            <SiteRoutingMatchValues v-else-if="canEditMatcher(rule[key])" :model-value="rule[key] ?? []"
                :type="key" :label="matchers[key].label" :placeholder="matchers[key].placeholder"
                @update:model-value="setMatcher(key, $event)" />
            <small v-else class="muted">Это условие доступно для редактирования в JSON.</small>
        </div>

        <div v-if="matcherOptions.length" class="matcher-actions">
            <AppSelect v-model="newMatcher" :options="matcherOptions" placeholder="Тип условия" aria-label="Тип нового условия" />
            <AppButton variant="secondary" type="button" :disabled="!newMatcher" @click="addMatcher">Добавить условие</AppButton>
        </div>
        <small v-if="hasExtraFields" class="muted">Дополнительные поля правила доступны в JSON.</small>
    </div>
</template>

<style scoped>
.rule-matcher {
    display: grid;
    gap: 0.35rem;
}

.rule-matcher__header,
.matcher-actions {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 0.5rem;
}

.rule-matcher__header {
    justify-content: space-between;
}

.matcher-actions :deep(.p-select) {
    flex: 1 1 12rem;
    width: auto;
}
</style>
