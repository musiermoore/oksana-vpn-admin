<script setup>
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    type: { type: Object, default: null },
    catalog: { type: Array, default: () => [] },
    freeSourceAccounts: { type: Array, default: () => [] },
    defaultResponseHeaders: { type: Array, default: () => [] },
    incyGeodataOptions: { type: Array, default: () => [] },
});

const page = usePage();
const errors = computed(() => page.props.errors ?? {});
const copyHeaders = (headers) => (headers ?? props.defaultResponseHeaders).map((header) => ({ ...header }));
const localType = ref(props.type
    ? { ...props.type, response_headers: copyHeaders(props.type.response_headers), items: props.type.items.map((item) => ({ ...item })) }
    : {
        id: null,
        name: '',
        slug: '',
        kind: 'connect',
        format: 'uri',
        is_active: true,
        requires_user_token: true,
        free_source_user_id: null,
        incy_geodata_id: null,
        show_expired_placeholder: true,
        is_system: false,
        response_headers: copyHeaders(),
        items: [],
    });
const isEdit = computed(() => Number(localType.value.id) > 0);
const saving = ref(false);
const userUuid = ref('');
const dragKey = ref(null);
const previewAudience = ref('active');
const previewVariant = ref('incy-happ');
const previewUserSearch = ref('');
const previewUsers = ref([]);
const selectedPreviewUser = ref(null);
const previewResult = ref(null);
const previewLoading = ref(false);
const previewUserSearchLoading = ref(false);
const previewError = ref('');

watch(() => props.type, (type) => {
    if (type) {
        localType.value = { ...type, response_headers: copyHeaders(type.response_headers), items: type.items.map((item) => ({ ...item })) };
    }
});

const kindOptions = [
    { value: 'connect', label: 'V1 — Connect' },
    { value: 'connect_v2', label: 'V2 — JSON' },
    { value: 'connect_free', label: 'Free — бесплатный доступ' },
];
const formatOptions = [
    { value: 'uri', label: 'URI / base64' },
    { value: 'json', label: 'Xray JSON' },
    { value: 'clash', label: 'Clash / Mihomo' },
    { value: 'sing-box', label: 'sing-box' },
];
const previewVariantOptions = [
    { value: 'incy-happ', label: 'Incy / Happ' },
    { value: 'oksana', label: 'Oksana Client' },
    { value: 'json', label: 'JSON' },
];
const previewAudienceOptions = [
    { value: 'active', label: 'Активный пользователь' },
    { value: 'admin', label: 'Администратор' },
    { value: 'inactive', label: 'Без активной подписки или с долгом' },
    { value: 'user', label: 'Выбрать пользователя' },
];

const pageTitle = computed(() => isEdit.value ? 'Редактирование типа подписки' : 'Новый тип подписки');
const sourceKey = (item) => item.source_type + ':' + item.source_id;
const orderedItemData = ({ source_type, source_id, is_free, is_enabled }, sort_order) => ({
    source_type, source_id, sort_order, is_free: Boolean(is_free), is_enabled: is_enabled !== false,
});
const sourceAccessBadge = (source) => {
    if (!['external_subscription', 'xray_custom_config'].includes(source.source_type)) return null;
    if (!source.is_free) return { label: 'Платная · нужен активный доступ', isFree: false };
    if (source.source_type === 'xray_custom_config' && !source.is_public) {
        return { label: 'Бесплатная · назначенным (с токеном)', isFree: true };
    }

    return {
        label: source.can_publish_static ? 'Бесплатная · можно включить в статическую Free JSON'
            : source.source_type === 'xray_custom_config'
            ? 'Бесплатная · доступна без доступа (с токеном)'
            : 'Бесплатная · доступна без доступа',
        isFree: true,
    };
};
const catalogByKey = computed(() => new Map(props.catalog.map((source) => [
    source.source_type + ':' + source.source_id,
    source,
])));
const selectedItems = computed(() => localType.value.items
    .slice()
    .sort((left, right) => left.sort_order - right.sort_order)
    .map((item) => ({ ...item, key: sourceKey(item), source: catalogByKey.value.get(sourceKey(item)) })));
function sourceFormatConflict(source) {
    return source.source_type === 'xray_custom_config' && localType.value.format !== (source.source?.output_format || source.output_format || 'json');
}
const isStaticFreeJson = computed(() => !localType.value.requires_user_token
    && localType.value.kind === 'connect_free' && localType.value.format === 'json');
const freeAccountOptions = computed(() => [
    { value: null, label: 'Health-check (только внешние источники)' },
    ...props.freeSourceAccounts,
]);
const hasMissingFreeAccount = computed(() => isStaticFreeJson.value && localType.value.free_source_user_id != null
    && !props.freeSourceAccounts.some((account) => account.value === localType.value.free_source_user_id));
function canPublishStatic(source) {
    return source.can_publish_static === true || (source.needs_free_source_account === true
        && localType.value.free_source_user_id != null && !hasMissingFreeAccount.value);
}
function staticSourceConflict(source, isFree = false) {
    if (localType.value.requires_user_token) return false;
    if (source.source_type === 'external_subscription') return !isFree && source.is_free !== true;
    return !(source.source_type === 'xray_custom_config'
        && isStaticFreeJson.value && canPublishStatic(source) && isFree);
}
const isSelectableSource = (item) => ['xray_custom_config', 'external_subscription'].includes(item.source_type);
const sourceGroups = computed(() => props.catalog.filter(isSelectableSource).reduce((groups, source) => {
    (groups[source.group] ??= []).push(source);
    return groups;
}, {}));
const availableSourceGroups = computed(() => Object.entries(sourceGroups.value).map(([label, sources]) => ({
    label,
    items: sources.map((source) => ({
        value: source.source_type + ':' + source.source_id,
        label: source.name + (source.detail ? ' · ' + source.detail : '')
            + (sourceAccessBadge(source) ? ' · ' + sourceAccessBadge(source).label : ''),
    })),
})));
const sourceSelection = computed({
    get: () => localType.value.items.filter(isSelectableSource).map(sourceKey),
    set: syncSourceSelection,
});
const enabledItems = computed(() => selectedItems.value.filter((item) => item.is_enabled !== false));
const hasFormatConflict = computed(() => enabledItems.value.some(sourceFormatConflict));
const hasStaticSourceConflict = computed(() => !localType.value.requires_user_token
    && (enabledItems.value.length === 0 || enabledItems.value.some((item) =>
        staticSourceConflict(item.source ?? item, item.is_free))));
const outputUrl = computed(() => localType.value.requires_user_token
    ? '/subscription/' + localType.value.slug + '?token=' + (userUuid.value || '{user_uuid}')
    : '/subscription/' + localType.value.slug);
const hasChanges = computed(() => !props.type
    || JSON.stringify(props.type) !== JSON.stringify(localType.value));
const canSave = computed(() => Boolean(localType.value.name.trim())
    && Boolean(localType.value.slug.trim())
    && !saving.value
    && !hasFormatConflict.value
    && !hasStaticSourceConflict.value
    && !hasMissingFreeAccount.value
    && (!isEdit.value || hasChanges.value));

watch(() => localType.value.requires_user_token, (requiresUserToken) => {
    if (!requiresUserToken) {
        localType.value.show_expired_placeholder = false;
    }
});

function syncSourceSelection(values) {
    const selectedKeys = Array.isArray(values) ? [...new Set(values)] : [];
    const selectedKeySet = new Set(selectedKeys);
    localType.value.items = localType.value.items.filter((item) => !isSelectableSource(item) || selectedKeySet.has(sourceKey(item)));
    const existing = new Set(localType.value.items.map(sourceKey));

    selectedKeys.forEach((key) => {
        const source = catalogByKey.value.get(key);
        if (!source || !isSelectableSource(source) || existing.has(key)) return;

        localType.value.items.push({
            source_type: source.source_type,
            source_id: Number(source.source_id),
            sort_order: localType.value.items.length,
            is_free: false,
            is_enabled: !sourceFormatConflict(source) && !staticSourceConflict(source),
        });
        existing.add(key);
    });
    normalizeOrder();
}

const removeSource = (item) => {
    localType.value.items = localType.value.items.filter((source) => sourceKey(source) !== item.key);
    normalizeOrder();
};

const reorderItems = (fromIndex, toIndex) => {
    const items = selectedItems.value.slice();
    if (fromIndex < 0 || fromIndex >= items.length || toIndex < 0 || toIndex >= items.length || fromIndex === toIndex) return;
    const [moving] = items.splice(fromIndex, 1);
    items.splice(toIndex, 0, moving);
    localType.value.items = items.map(orderedItemData);
};

const moveItem = (index, offset) => reorderItems(index, index + offset);

function setItemOrder(index, event) {
    const requestedPosition = Number.parseInt(event.target.value, 10);
    if (!Number.isFinite(requestedPosition)) {
        event.target.value = String(index + 1);
        return;
    }

    const targetIndex = Math.max(0, Math.min(selectedItems.value.length - 1, requestedPosition - 1));
    event.target.value = String(targetIndex + 1);
    reorderItems(index, targetIndex);
}

const dropOn = (targetKey) => {
    const fromIndex = selectedItems.value.findIndex((item) => item.key === dragKey.value);
    const toIndex = selectedItems.value.findIndex((item) => item.key === targetKey);
    reorderItems(fromIndex, toIndex);
};

function normalizeOrder() {
    localType.value.items = selectedItems.value.map(orderedItemData);
}

function setItemFree(key, isFree) {
    const item = localType.value.items.find((source) => sourceKey(source) === key);
    if (item) item.is_free = isFree;
}

function setItemEnabled(key, isEnabled) {
    const item = localType.value.items.find((source) => sourceKey(source) === key);
    if (item) item.is_enabled = isEnabled;
}

const saveType = () => {
    if (!canSave.value) return;

    const payload = {
        incy_geodata_id: localType.value.incy_geodata_id || null,
        free_source_user_id: isStaticFreeJson.value ? localType.value.free_source_user_id : null,
        name: localType.value.name,
        slug: localType.value.slug,
        kind: localType.value.kind,
        format: localType.value.format,
        is_active: Boolean(localType.value.is_active),
        requires_user_token: Boolean(localType.value.requires_user_token),
        show_expired_placeholder: Boolean(localType.value.show_expired_placeholder),
        items: selectedItems.value.map(orderedItemData),
        response_headers: localType.value.response_headers.map(({ name, value }) => ({ name: name.trim(), value: value?.trim() || null })),
    };
    saving.value = true;
    const options = { preserveScroll: true, onFinish: () => { saving.value = false; } };

    if (isEdit.value) {
        router.put('/subscription-types/' + localType.value.id, payload, options);
        return;
    }

    router.post('/subscription-types', payload, options);
};

const deleteType = () => {
    if (!isEdit.value || localType.value.is_system) return;
    if (window.confirm('Удалить тип «' + localType.value.name + '»?')) {
        router.delete('/subscription-types/' + localType.value.id);
    }
};

watch(previewUserSearch, () => {
    previewUsers.value = [];
    selectedPreviewUser.value = null;
});

const searchPreviewUsers = async () => {
    const search = previewUserSearch.value.trim();
    if (!search) {
        previewUsers.value = [];
        return;
    }

    previewUserSearchLoading.value = true;
    previewError.value = '';
    try {
        const { data } = await window.axios.get('/subscription-types/users', { params: { search } });
        previewUsers.value = data.users ?? [];
    } catch (error) {
        previewError.value = error.response?.data?.message ?? 'Не удалось найти пользователей.';
    } finally {
        previewUserSearchLoading.value = false;
    }
};

const previewRequest = computed(() => {
    if (hasFormatConflict.value || hasStaticSourceConflict.value) return null;

    const { kind, format, requires_user_token, show_expired_placeholder, id } = localType.value;
    const payload = {
        kind,
        format,
        requires_user_token,
        show_expired_placeholder: requires_user_token && show_expired_placeholder,
        free_source_user_id: isStaticFreeJson.value ? localType.value.free_source_user_id : null,
        items: selectedItems.value.map(orderedItemData),
    };

    if (requires_user_token) {
        payload.audience = previewAudience.value;
        if (previewAudience.value === 'user') {
            if (!selectedPreviewUser.value) return null;
            payload.user_id = selectedPreviewUser.value.id;
        }
    }

    const endpoint = isEdit.value ? '/subscription-types/' + id + '/preview' : '/subscription-types/preview';
    return JSON.stringify({ endpoint, payload });
});

watch(previewRequest, (request, previousRequest, onCleanup) => {
    if (typeof window === 'undefined') return;

    previewError.value = '';
    previewLoading.value = request !== null;
    if (request === null) {
        previewResult.value = null;
        return;
    }

    const controller = new AbortController();
    const timeout = setTimeout(async () => {
        const { endpoint, payload } = JSON.parse(request);
        try {
            const { data } = await window.axios.post(endpoint, payload, { signal: controller.signal });
            if (!controller.signal.aborted) previewResult.value = data;
        } catch (error) {
            if (controller.signal.aborted) return;
            previewResult.value = null;
            previewError.value = error.response?.data?.errors?.audience?.[0]
                ?? Object.values(error.response?.data?.errors ?? {}).flat()[0]
                ?? error.response?.data?.message
                ?? 'Не удалось собрать предпросмотр.';
        } finally {
            if (!controller.signal.aborted) previewLoading.value = false;
        }
    }, 250);

    onCleanup(() => {
        clearTimeout(timeout);
        controller.abort();
    });
}, { immediate: true });
</script>

<template>
    <Head :title="pageTitle" />

    <section class="page-card stack">
        <div class="page-header">
            <div>
                <AppButton variant="ghost" href="/subscription-types">← Все типы подписки</AppButton>
                <h1>{{ pageTitle }}<template v-if="isEdit">: {{ localType.name }}</template></h1>
                <p>Добавляйте готовые конфигурации и меняйте порядок их выдачи.</p>
            </div>
            <div class="page-actions">
                <AppButton v-if="isEdit && !localType.is_system" variant="danger" @click="deleteType">Удалить тип</AppButton>
                <AppButton :disabled="!canSave" @click="saveType">{{ saving ? 'Сохраняем…' : 'Сохранить' }}</AppButton>
            </div>
        </div>
        <p v-if="hasFormatConflict" class="form-error">Отключите несовместимые профили или выберите соответствующий формат подписки.</p>

    </section>

    <section class="page-card stack">
        <div class="page-header">
            <div>
                <h2>1. Информация о типе</h2>
                <p>Название, адрес и формат этой подписки.</p>
            </div>
        </div>

        <div class="grid grid--two">
            <label class="field">
                <span>Название</span>
                <AppInput v-model="localType.name" required maxlength="120" />
                <small v-if="errors.name" class="field-error">{{ errors.name }}</small>
            </label>
            <label class="field">
                <span>Slug ссылки</span>
                <AppInput v-model="localType.slug" required maxlength="64" pattern="[a-z0-9]+(?:-[a-z0-9]+)*" />
                <small v-if="errors.slug" class="field-error">{{ errors.slug }}</small>
            </label>
            <label class="field">
                <span>Основа генерации</span>
                <AppSelect v-model="localType.kind" :options="kindOptions" />
            </label>
            <label class="field">
                <span>Формат</span>
                <AppSelect v-model="localType.format" :options="formatOptions" />
            </label>
        </div>

        <div class="type-toggle-row">
            <label class="type-toggle">
                <AppCheckbox v-model="localType.is_active" />
                <span class="type-toggle-copy">
                    <strong>Ссылка активна</strong>
                    <small>Отключённый тип не выдаёт конфигурацию.</small>
                </span>
            </label>
            <label class="type-toggle">
                <AppCheckbox v-model="localType.show_expired_placeholder" :disabled="!localType.requires_user_token" />
                <span class="type-toggle-copy">
                    <strong>Показывать заглушку без доступа</strong>
                    <small>Для персональных ссылок без активной подписки.</small>
                </span>
            </label>
            <label class="type-toggle">
                <AppCheckbox v-model="localType.requires_user_token" />
                <span class="type-toggle-copy">
                    <strong>Требовать токен пользователя</strong>
                    <small>{{ localType.requires_user_token ? 'Персональная ссылка по UUID.' : 'Статическая ссылка, доступная без UUID.' }}</small>
                </span>
            </label>
        </div>

        <div v-if="localType.requires_user_token" class="link-preview">
            <label class="field">
                <span>UUID пользователя для открытия ссылки</span>
                <AppInput v-model="userUuid" placeholder="Вставьте UUID пользователя" />
            </label>
            <AppButton v-if="isEdit && userUuid" variant="secondary" :href="outputUrl" target="_blank">Открыть ссылку</AppButton>
        </div>
        <div v-else class="static-link-preview">
            <span>Статическая ссылка: <code>{{ outputUrl }}</code></span>
            <AppButton v-if="isEdit" variant="secondary" :href="outputUrl" target="_blank">Открыть ссылку</AppButton>
        </div>
        <p v-if="localType.requires_user_token" class="hint">UUID передаётся в параметре <code>token</code>. Существующие /connect и /connect-v2 продолжают работать без изменений.</p>
    </section>

    <section class="page-card stack source-composition">
        <div class="page-header">
            <div>
                <h2>2. Наполнение подписки</h2>
                <p>Выберите готовые конфигурации или внешние подписки и меняйте их порядок перетаскиванием или номером позиции.</p>
            </div>
        </div>

        <label v-if="isStaticFreeJson" class="field">
            <span>Аккаунт для узлов Free</span>
            <AppSelect v-model="localType.free_source_user_id" :options="freeAccountOptions" filter placeholder="Health-check (только внешние источники)" />
            <small>Для локальных узлов и прокси нужен отдельный служебный аккаунт без пользовательских токенов. <a href="/users/create" target="_blank" rel="noopener">Создать аккаунт</a></small>
            <small v-if="hasMissingFreeAccount || errors.free_source_user_id" class="field-error">{{ errors.free_source_user_id ?? 'Выбранный аккаунт больше недоступен. Выберите другой.' }}</small>
        </label>

        <label class="field">
            <span>Конфигурации и внешние подписки</span>
            <MultiSelect
                v-model="sourceSelection"
                :options="availableSourceGroups"
                option-label="label"
                option-value="value"
                option-group-label="label"
                option-group-children="items"
                class="source-picker"
                display="chip"
                filter
                fluid
                :max-selected-labels="4"
                placeholder="Выберите источники"
            />
        </label>
        <p class="hint">Новый профиль можно подготовить в разделе <a href="/xray-custom-configs" target="_blank" rel="noopener">Конфигурации</a>.</p>
        <p v-if="selectedItems.some(item => !isSelectableSource(item))" class="hint">Старые источники сохранены для совместимости. Чтобы заменить такой источник, сначала создайте готовую конфигурацию, добавьте её сюда и удалите старую запись.</p>
        <p v-if="isStaticFreeJson" class="hint">Для выдачи без токена включите публичный бесплатный Xray-профиль и отметьте Free. Для прокси и локальных узлов привяжите к выбранному аккаунту отдельные VPN-ключи Free. Ключи мониторинга не выдаются.</p>
        <p v-else-if="!localType.requires_user_token" class="hint">Для добавления новой публичной конфигурации без токена выберите тип Free и формат Xray JSON. Бесплатные внешние подписки можно добавлять напрямую.</p>
        <p v-if="hasStaticSourceConflict" class="form-error">Включите хотя бы один допустимый бесплатный источник и выключите несовместимые источники.</p>
        <p v-for="(message, field) in errors" v-show="field === 'items' || field.startsWith('items.')" :key="field" class="form-error">{{ message }}</p>

        <div class="subscription-source-list">
            <div
                v-for="(item, index) in selectedItems"
                :key="item.key"
                class="subscription-source-row"
                draggable="true"
                @dragstart="dragKey = item.key"
                @dragend="dragKey = null"
                @dragover.prevent
                @drop="dropOn(item.key)"
            >
                <input
                    class="source-position"
                    type="number"
                    min="1"
                    :max="selectedItems.length"
                    step="1"
                    :value="index + 1"
                    :aria-label="'Позиция ' + (item.source?.name ?? 'источника')"
                    title="Введите номер позиции"
                    @dragstart.stop.prevent
                    @change="setItemOrder(index, $event)"
                >
                <span class="source-handle" aria-hidden="true">⠿</span>
                <span class="source-copy">
                    <span class="source-copy-title">
                        <strong>{{ item.source?.name ?? item.source_type + ' #' + item.source_id }}</strong>
                        <span v-if="!isSelectableSource(item)" class="source-badge">Старый источник (legacy)</span>
                        <span
                            v-if="item.is_free || (item.source && sourceAccessBadge(item.source))"
                            class="source-badge"
                            :class="{ 'source-badge--free': item.is_free || sourceAccessBadge(item.source)?.isFree }"
                        >{{ item.is_free ? 'Бесплатная в этой подписке' : sourceAccessBadge(item.source).label }}</span>
                    </span>
                    <small>{{ item.source?.group ?? item.source_type }}<template v-if="item.source?.detail"> · {{ item.source.detail }}</template></small>
                    <span v-if="isStaticFreeJson && item.source_type === 'xray_custom_config' && (!item.source || !canPublishStatic(item.source))" class="source-state">{{ item.source?.static_publish_warning ?? 'Профиль Xray не найден.' }}</span>
                    <span v-if="item.is_enabled === false" class="source-state">Выключен в этой подписке</span>
                    <span v-else-if="item.source && !item.source.active" class="source-state">Источник выключен глобально</span>
                    <span v-else-if="item.source?.source_type === 'external_subscription' && item.source.ready === false" class="source-state">Источник не готов: доступен только администратору</span>
                </span>
                <div class="source-actions">
                    <label class="type-toggle" title="Включить источник в выдачу этой подписки">
                        <AppCheckbox :model-value="item.is_enabled !== false" @update:model-value="setItemEnabled(item.key, $event)" />
                        <span>Включён</span>
                    </label>
                    <label class="type-toggle source-free" title="Бесплатный доступ к источнику в этой подписке">
                        <AppCheckbox :model-value="Boolean(item.is_free)" @update:model-value="setItemFree(item.key, $event)" />
                        <span>Free</span>
                    </label>
                    <AppButton v-if="item.source?.edit_url" variant="secondary" :href="item.source.edit_url" target="_blank">Настроить</AppButton>
                    <AppButton variant="secondary" :disabled="index === 0" title="Переместить вверх" @click="moveItem(index, -1)">↑</AppButton>
                    <AppButton variant="secondary" :disabled="index === selectedItems.length - 1" title="Переместить вниз" @click="moveItem(index, 1)">↓</AppButton>
                    <AppButton
                        variant="ghost"
                        rounded
                        size="small"
                        title="Убрать из типа"
                        :aria-label="'Убрать ' + (item.source?.name ?? 'источник') + ' из типа'"
                        @click="removeSource(item)"
                    >
                        <AppIcon name="trash" />
                    </AppButton>
                </div>
            </div>
            <p v-if="!selectedItems.length" class="empty-state">Выберите конфигурацию или внешнюю подписку выше.</p>
        </div>
    </section>

    <section class="page-card stack">
        <div class="page-header">
            <div>
                <h2>3. Заголовки ответа</h2>
                <p>Настройте название в приложении, частоту обновления, ссылки на бота, сайт и дополнительные заголовки клиента.</p>
            </div>
            <div class="page-actions">
                <AppButton variant="secondary" type="button" @click="localType.response_headers = copyHeaders()">По умолчанию</AppButton>
                <AppButton variant="secondary" type="button" :disabled="localType.response_headers.length >= 20"
                    @click="localType.response_headers.push({ name: '', value: '' })">Добавить заголовок</AppButton>
            </div>
        </div>
        <label class="field">
            <span>Геоданные для INCY</span>
            <AppSelect v-model="localType.incy_geodata_id" :options="[{ value: null, label: 'Автоматически (по конфигурациям)' }, ...incyGeodataOptions]" placeholder="Автоматически (по конфигурациям)" />
            <small v-if="errors.incy_geodata_id" class="field-error">{{ errors.incy_geodata_id }}</small>
            <small>Выбранная пара GeoIP/GeoSite скачивается INCY при обновлении подписки и применяется ко всем её конфигурациям. Полные правила Xray сохраняются; закрытые и другие собственные наборы разворачиваются отдельно. Убедитесь, что общий набор содержит нужные категории.</small>
        </label>
        <p class="hint">Без Profile-Title используется название подписки, без Profile-Update-Interval — 24 часа. Данные трафика, срок действия и лимиты устройств рассчитываются автоматически.</p>
        <div class="header-suggestions">
            <AppButton v-for="name in ['Profile-Title', 'Profile-Update-Interval', 'Support-Url', 'Profile-Web-Page-Url', 'Announce-Url', 'Bot-Url', 'Telegram-Url']"
                :key="name" variant="ghost" size="small" type="button"
                :disabled="localType.response_headers.length >= 20 || localType.response_headers.some(header => header.name.toLowerCase() === name.toLowerCase())"
                @click="localType.response_headers.push({ name, value: '' })">+ {{ name }}</AppButton>
        </div>
        <div v-if="!localType.response_headers.length" class="hint">Дополнительных заголовков нет.</div>
        <div v-for="(header, index) in localType.response_headers" :key="index" class="response-header-row">
            <label class="field">
                <span>Заголовок</span>
                <AppInput v-model="header.name" maxlength="80" placeholder="X-Profile-Example" />
                <small v-if="errors['response_headers.' + index + '.name']" class="field-error">{{ errors['response_headers.' + index + '.name'] }}</small>
            </label>
            <label class="field">
                <span>Значение</span>
                <AppInput v-model="header.value" maxlength="1024" :placeholder="header.name.toLowerCase() === 'profile-update-interval' ? '1–168 часов' : 'Значение или ссылка'" />
                <small v-if="errors['response_headers.' + index + '.value']" class="field-error">{{ errors['response_headers.' + index + '.value'] }}</small>
            </label>
            <AppButton variant="danger" type="button" @click="localType.response_headers.splice(index, 1)" title="Удалить заголовок">
                <i class="pi pi-trash" aria-hidden="true"></i>
            </AppButton>
        </div>
        <p v-if="errors.response_headers" class="field-error">{{ errors.response_headers }}</p>
        <p class="hint">Разрешены заголовки метаданных профиля и приложения. Служебные HTTP-заголовки, Cookie, трафик и лимиты устройств менять нельзя. Пустое значение не отправляется.</p>
    </section>

    <section class="page-card stack">
        <div class="page-header">
            <div>
                <h2>4. Предпросмотр для пользователя</h2>
                <p>Предпросмотр использует текущий состав и порядок, даже если изменения ещё не сохранены.</p>
            </div>
        </div>

        <fieldset class="preview-variants">
            <legend>Вид предпросмотра</legend>
            <div class="preview-variant-options">
                <label v-for="option in previewVariantOptions" :key="option.value" class="preview-variant-option">
                    <input v-model="previewVariant" type="radio" name="subscription-preview-variant" :value="option.value">
                    {{ option.label }}
                </label>
            </div>
        </fieldset>

        <template v-if="localType.requires_user_token">
            <div class="grid grid--two preview-controls">
                <label class="field">
                    <span>Кого посмотреть</span>
                    <AppSelect v-model="previewAudience" :options="previewAudienceOptions" />
                </label>
                <div v-if="previewAudience === 'user'" class="field">
                    <span>Найти пользователя по имени, Telegram или ID</span>
                    <div class="preview-search-row">
                        <AppInput v-model="previewUserSearch" placeholder="Например, @telegram или 12345" @keyup.enter="searchPreviewUsers" />
                        <AppButton variant="secondary" :disabled="previewUserSearchLoading || !previewUserSearch.trim()" @click="searchPreviewUsers">
                            {{ previewUserSearchLoading ? 'Поиск…' : 'Найти' }}
                        </AppButton>
                    </div>
                </div>
            </div>

            <div v-if="previewAudience === 'user'" class="preview-user-results">
                <button
                    v-for="user in previewUsers"
                    :key="user.id"
                    type="button"
                    class="preview-user-option"
                    :class="{ 'is-selected': selectedPreviewUser?.id === user.id }"
                    @click="selectedPreviewUser = user"
                >
                    <span><strong>{{ user.telegram || user.name }}</strong><small>{{ user.name }} · #{{ user.id }}</small></span>
                    <span class="preview-user-status">{{ user.is_admin ? 'Администратор' : user.has_active_subscription ? 'Активная подписка' : 'Без подписки' }}<template v-if="user.has_debt"> · долг {{ user.debt_amount }}</template></span>
                </button>
                <p v-if="previewUserSearch.trim() && !previewUsers.length && !previewUserSearchLoading" class="hint">Пользователи не найдены.</p>
                <p v-if="selectedPreviewUser" class="hint">Выбран: {{ selectedPreviewUser.telegram || selectedPreviewUser.name }} · #{{ selectedPreviewUser.id }}</p>
            </div>

            <p class="hint">Вариант «без подписки или с долгом» выберет подходящего пользователя и покажет его фактический статус доступа.</p>
            <p v-if="previewAudience === 'user' && !selectedPreviewUser" class="hint">Выберите пользователя для предпросмотра.</p>
        </template>
        <p v-else class="hint">Предпросмотр статической конфигурации без пользовательского токена.</p>

        <p v-if="previewLoading" class="hint" role="status">Обновляем предпросмотр…</p>
        <p v-if="previewError" class="form-error">{{ previewError }}</p>

        <div v-if="previewResult" class="preview-result stack" :aria-busy="previewLoading">
            <div v-if="previewResult.is_static" class="preview-user-summary">
                <strong>Статическая конфигурация</strong>
                <span>Токен пользователя не требуется</span>
            </div>
            <div v-else-if="previewResult.user" class="preview-user-summary">
                <strong>{{ previewResult.user.telegram || previewResult.user.name }} · #{{ previewResult.user.id }}</strong>
                <span>{{ previewResult.user.is_admin ? 'Администратор' : 'Пользователь' }}</span>
                <span>Активная подписка: {{ previewResult.user.has_active_subscription ? 'да' : 'нет' }}</span>
                <span>Доступ по текущим правилам: {{ previewResult.user.has_active_access ? 'есть' : 'нет' }}</span>
                <span>Долг: {{ previewResult.user.has_debt ? previewResult.user.debt_amount : 'нет' }}</span>
            </div>
            <template v-if="previewVariant === 'json'">
                <p v-if="!previewResult.content_type.startsWith('application/json')" class="hint">Предпросмотр в формате Xray JSON.</p>
                <pre class="preview-content">{{ previewResult.json }}</pre>
            </template>
            <ol v-else-if="previewResult.profiles.length" class="preview-profiles">
                <li v-for="(profile, index) in previewResult.profiles" :key="index" class="preview-profile">
                    <strong>{{ profile.name }}</strong>
                    <template v-if="previewVariant === 'oksana'">
                        <small v-if="profile.category" class="preview-category">{{ profile.category }}</small>
                        <small v-if="profile.subtitle" class="preview-subtitle">{{ profile.subtitle }}</small>
                    </template>
                </li>
            </ol>
            <p v-else class="empty-state">Для выбранного пользователя нет конфигураций.</p>
            <details>
                <summary>Точный ответ ссылки подписки</summary>
                <small>{{ previewResult.format }} · {{ previewResult.content_type }}</small>
                <pre class="preview-content preview-content--raw">{{ previewResult.content }}</pre>
            </details>
            <details v-if="previewResult.readable_content !== previewResult.content">
                <summary>Декодированные ссылки</summary>
                <pre class="preview-content preview-content--raw">{{ previewResult.readable_content }}</pre>
            </details>
        </div>
    </section>

    <div class="form-footer">
        <AppButton variant="secondary" href="/subscription-types">Отмена</AppButton>
        <AppButton :disabled="!canSave" @click="saveType">{{ saving ? 'Сохраняем…' : 'Сохранить' }}</AppButton>
    </div>
</template>

<style scoped>
.response-header-row { display: grid; grid-template-columns: minmax(12rem, 1fr) minmax(12rem, 2fr) auto; gap: .75rem; align-items: start; }
.response-header-row > :last-child { margin-top: 1.4rem; }
.header-suggestions { display: flex; flex-wrap: wrap; gap: .25rem; }
@media (max-width: 700px) { .response-header-row { grid-template-columns: 1fr; } .response-header-row > :last-child { margin-top: 0; justify-self: end; } }

.page-actions,
.form-footer {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 10px;
}

.link-preview,
.preview-search-row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: end;
    gap: 10px;
}

.type-toggle-row {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    align-items: center;
    gap: 16px;
}

.type-toggle {
    display: flex;
    align-items: center;
    gap: 12px;
    min-width: 0;
}

.type-toggle-copy { display: grid; gap: 3px; }
.type-toggle-copy small { color: var(--muted, #687386); }
.static-link-preview { display: flex; align-items: center; justify-content: space-between; gap: 12px; }

.source-composition { grid-template-columns: minmax(0, 1fr); }
.source-composition .field { min-width: 0; }
.source-picker { min-width: 0; max-width: 100%; }
.source-picker :deep(.p-multiselect-label-container),
.source-picker :deep(.p-multiselect-chip-item),
.source-picker :deep(.p-multiselect-chip),
.source-picker :deep(.p-chip-label) { min-width: 0; max-width: 100%; }
.source-picker :deep(.p-chip-label) { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.source-picker :deep(.p-chip-remove-icon) { flex-shrink: 0; }

.subscription-source-list,
.preview-user-results {
    display: grid;
    gap: 10px;
}

.subscription-source-row {
    display: grid;
    grid-template-columns: auto auto minmax(0, 1fr) auto;
    align-items: start;
    min-width: 0;
    gap: 10px 12px;
    padding: 12px 14px;
    border: 1px solid rgba(148, 163, 184, .32);
    border-radius: 12px;
    background: rgba(255, 255, 255, .76);
    cursor: grab;
}

.source-position {
    width: 58px;
    min-width: 58px;
    height: 36px;
    flex: 0 0 auto;
    padding: 0 6px;
    border: 1px solid rgba(148, 163, 184, .45);
    border-radius: 9px;
    background: rgba(100, 125, 232, .08);
    color: inherit;
    font: inherit;
    text-align: center;
}

.source-handle { color: var(--muted, #687386); }
.source-copy { min-width: 0; display: grid; gap: 4px; overflow-wrap: anywhere; }
.source-copy-title { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; }
.source-badge { display: inline-flex; align-items: center; padding: 2px 8px; border-radius: 999px; background: rgba(180, 83, 9, .1); color: #9a5b16; font-size: .75rem; font-weight: 600; }
.source-badge--free { background: rgba(5, 150, 105, .12); color: #087450; }
.source-copy small, .hint { color: var(--muted, #687386); }
.source-state { color: #a16449; font-size: .85rem; }
.source-actions { display: flex; align-items: center; justify-content: flex-end; flex-wrap: wrap; gap: 6px; }
.source-actions .type-toggle { flex-shrink: 0; white-space: nowrap; }
.source-free { gap: 6px; margin-right: 6px; }

.preview-user-results {
    max-height: 300px;
    overflow: auto;
}

.preview-user-option {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 10px 12px;
    color: inherit;
    text-align: left;
    border: 1px solid rgba(148, 163, 184, .32);
    border-radius: 10px;
    background: rgba(255, 255, 255, .7);
    cursor: pointer;
}

.preview-user-option.is-selected { border-color: var(--accent, #647de8); box-shadow: 0 0 0 2px rgba(100, 125, 232, .12); }
.preview-user-option > span:first-child { display: grid; gap: 3px; }
.preview-user-option small, .preview-user-status { color: var(--muted, #687386); }
.preview-user-status { text-align: right; font-size: .88rem; }
.preview-result { padding-top: 14px; border-top: 1px solid rgba(148, 163, 184, .3); }
.preview-user-summary { display: flex; flex-wrap: wrap; gap: 8px 16px; }
.preview-user-summary span { color: var(--muted, #687386); }
.preview-variants { min-width: 0; margin: 0; padding: 0; border: 0; }
.preview-variants legend { margin-bottom: 6px; font-weight: 600; }
.preview-variant-options { display: flex; flex-wrap: wrap; gap: 8px 16px; }
.preview-variant-option { display: inline-flex; align-items: center; gap: 6px; cursor: pointer; }
.preview-variant-option input { margin: 0; accent-color: var(--accent, #647de8); }
.preview-profiles { display: grid; gap: 8px; margin: 0; padding-left: 30px; }
.preview-profile { padding: 10px 12px; border: 1px solid rgba(148, 163, 184, .32); border-radius: 10px; }
.preview-profile::marker { color: var(--muted, #687386); }
.preview-category { display: inline-block; margin-left: 8px; color: var(--muted, #687386); }
.preview-subtitle { display: block; margin-top: 3px; color: var(--muted, #687386); }
.preview-content { max-height: 520px; overflow: auto; margin: 0; padding: 14px; white-space: pre-wrap; overflow-wrap: anywhere; border-radius: 10px; background: rgba(15, 23, 42, .06); font-size: .82rem; }
.preview-content--raw { max-height: 300px; margin-top: 10px; }
.preview-result details summary { cursor: pointer; color: var(--muted, #687386); }
.form-footer { padding-bottom: 10px; }

@media (max-width: 1040px) {
    .subscription-source-row { grid-template-columns: auto auto minmax(0, 1fr); }
    .source-actions { grid-column: 1 / -1; }
}

@media (max-width: 650px) {
    .preview-user-option {
        align-items: flex-start;
        flex-direction: column;
    }

    .source-actions { justify-content: flex-start; }
    .preview-user-status { text-align: left; }
    .link-preview,
    .preview-search-row {
        grid-template-columns: 1fr;
    }

    .type-toggle-row { grid-template-columns: 1fr; }
    .static-link-preview { align-items: flex-start; flex-direction: column; }
}
</style>
