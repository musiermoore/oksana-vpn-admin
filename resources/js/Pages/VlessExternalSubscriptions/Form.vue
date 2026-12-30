<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
import { submitEmbeddedSource } from '../XrayCustomConfigs/submitEmbeddedSource';
import { ref } from 'vue';
import GeodataDetails from './GeodataDetails.vue';

defineOptions({ layout: AppLayout });

const props = defineProps({
    embedded: { type: Boolean, default: false },
    mode: String,
    method: String,
    submit_url: String,
    preview_url: String,
    subscription: Object,
    types: Array,
    source_formats: Array,
    fetch_servers: { type: Array, default: () => [] },
    geodata: { type: Array, default: () => [] },
    groups: { type: Array, default: () => [] },
});

const emit = defineEmits(['created', 'cancel', 'busy']);
const submitError = ref('');

const form = useForm({
    name: props.subscription?.name ?? '',
    subtitle: props.subscription?.subtitle ?? '',
    description: props.subscription?.description ?? '',
    type: props.subscription?.type ?? 'subscription',
    source_format: props.subscription?.source_format ?? 'direct',
    source_url: props.subscription?.source_url ?? '',
    fetch_server_id: props.subscription?.fetch_server_id ?? '',
    filter_pattern: props.subscription?.filter_pattern ?? '',
    except_pattern: props.subscription?.except_pattern ?? '',
    connect_name_prefix: props.subscription?.connect_name_prefix ?? '',
    geodata_id: props.subscription?.geodata_id ?? '',
    geodata_source: props.subscription?.geodata_source ?? 'source',
    group_id: props.subscription?.group_id ?? '',
    include_in_main_subscription: props.subscription?.include_in_main_subscription ?? false,
    include_in_whitelist: props.subscription?.include_in_whitelist ?? false,
    include_in_connect_v2: props.subscription?.include_in_connect_v2 ?? false,
    is_free: props.subscription?.is_free ?? false,
    is_active: props.subscription?.is_active ?? true,
    is_ready: props.subscription?.is_ready ?? true,
    health_check_enabled: props.subscription?.health_check_enabled ?? false,
});

const preview = ref(null);
const previewError = ref('');
const previewLoading = ref(false);
const regexHelpOpen = ref(false);
const skipReasons = {
    unsupported_protocol: 'Протокол не поддерживается при загрузке подписки',
    invalid_uri: 'Не удалось распознать или разобрать ссылку',
    invalid_json_profile: 'JSON-профиль не удалось преобразовать в поддерживаемую ссылку',
    invalid_json: 'Некорректный JSON в ответе источника',
};
const sourceFormats = { uri: 'URI', json: 'JSON', base64_uri: 'Base64 / URI', base64_json: 'Base64 / JSON' };
const typeOptions = props.types;
const sourceFormatOptions = props.source_formats;
const fetchServerOptions = [
    { value: '', label: 'Напрямую с сервера админки' },
    ...props.fetch_servers,
];
if (form.fetch_server_id && !fetchServerOptions.some((item) => item.value === form.fetch_server_id)) {
    fetchServerOptions.push({ value: form.fetch_server_id, label: `Сервер #${form.fetch_server_id} (SSH недоступен)` });
}
const geodataOptions = props.geodata;
const geodataSourceOptions = [
    { value: 'source', label: 'Из конфига с резервом' },
    { value: 'admin', label: 'Из админки' },
];
const geodataResourceOptions = [
    { value: '', label: 'Без выбранного источника' },
    ...geodataOptions.map((item) => ({ value: item.id, label: item.name })),
];
const groupOptions = [{ value: '', label: 'Без группы' }, ...props.groups.map((group) => ({ value: group.id, label: group.name }))];

const submit = () => {
    if (props.embedded) {
        return submitEmbeddedSource(form, props.submit_url, emit, submitError);
    }

    return props.method === 'patch' ? form.patch(props.submit_url) : form.post(props.submit_url);
};

const loadPreview = async () => {
    previewLoading.value = true;
    previewError.value = '';

    try {
        const response = await window.axios.post(props.preview_url, form.data());
        preview.value = response.data ?? null;
    } catch (error) {
        previewError.value = error?.response?.data?.message ?? 'Не удалось получить конфиги.';
    } finally {
        previewLoading.value = false;
    }
};
</script>

<template>
    <Head v-if="!embedded" :title="mode === 'edit' ? 'Редактирование внешней подписки' : 'Создание внешней подписки'" />

    <section :class="embedded ? 'stack' : 'page-card stack'">
        <div v-if="!embedded" class="page-header">
            <div>
                <h1>{{ mode === 'edit' ? 'Редактирование внешней подписки' : 'Создание внешней подписки' }}</h1>
            </div>
        </div>

        <form class="grid grid--two" @submit.prevent="submit">
            <label class="field">
                <span>Название</span>
                <AppInput v-model="form.name" required />
            </label>

            <label class="field">
                <span>Подпись в клиенте</span>
                <AppInput v-model="form.subtitle" placeholder="Например: Популярные сервисы через VPN" />
            </label>

            <label class="field">
                <span>Тип</span>
                <AppSelect v-model="form.type" :options="typeOptions" required />
            </label>

            <label class="field">
                <span>Формат источника</span>
                <AppSelect v-model="form.source_format" :options="sourceFormatOptions" required />
            </label>

            <label class="field">
                <span>Группа конфигураций</span>
                <AppSelect v-model="form.group_id" :options="groupOptions" />
            </label>

            <label class="field" style="grid-column: 1 / -1;">
                <span>
                    {{
                        form.source_format === 'incy'
                            ? 'Ссылка INCY или перенаправление по HTTPS'
                            : (form.type === 'subscription' ? 'URL подписки' : 'Прямая ссылка на конфиг')
                    }}
                </span>
                <AppTextarea v-model="form.source_url" required  />
            </label>

            <label class="field">
                <span>Сервер загрузки подписки</span>
                <AppSelect v-model="form.fetch_server_id" :options="fetchServerOptions" />
                <small>Выбранный сервер загружает HTTPS-подписку через существующий SSH-доступ. Если он недоступен, конфиги не перезаписываются.</small>
                <small v-if="form.errors.fetch_server_id" class="field-error">{{ form.errors.fetch_server_id }}</small>
            </label>

            <div class="field regex-pattern-field">
                <span>Регулярное выражение для имени</span>
                <AppInput v-model="form.filter_pattern" :disabled="form.type !== 'subscription'" placeholder="Например: Германия|Франция" />
                <small>Проверяется без учёта регистра. Пустое поле включает все конфиги.</small>
                <AppButton variant="secondary" type="button" @click="regexHelpOpen = true">Примеры регулярных выражений</AppButton>
            </div>

            <label class="field regex-pattern-field">
                <span>Исключить по регулярному выражению</span>
                <AppInput v-model="form.except_pattern" :disabled="form.type !== 'subscription'" placeholder="Например: тест|резерв" />
                <small>Совпавшие имена будут исключены из результата.</small>
            </label>

            <label class="field">
                <span>Название в подписке белых списков</span>
                <AppInput v-model="form.connect_name_prefix" placeholder="Например: Сервер" />
            </label>

            <label class="field">
                <span>Источник геоданных</span>
                <AppSelect v-model="form.geodata_source" :options="geodataSourceOptions" />
                <small>Глобальные геоданные добавляют недостающие файлы. При выборе админки геоданные провайдера не используются.</small>
            </label>

            <label class="field">
                <span>{{ form.geodata_source === 'admin' ? 'Геоданные из админки' : 'Резервные геоданные' }}</span>
                <AppSelect v-model="form.geodata_id" :options="geodataResourceOptions" />
                <small v-if="form.errors.geodata_id" class="field-error">{{ form.errors.geodata_id }}</small>
            </label>

            <label class="field">
                <span>Старая выдача: основная подписка<AppHelpTip text="Для новых источников оставьте выключенным и добавьте готовую конфигурацию в подписку." /></span>
                <AppCheckbox v-model="form.include_in_main_subscription" />
            </label>

            <label class="field">
                <span>Старая выдача: белые списки<AppHelpTip text="Для новых источников оставьте выключенным и добавьте готовую конфигурацию в подписку." /></span>
                <AppCheckbox v-model="form.include_in_whitelist" />
            </label>

            <label class="field">
                <span>Старая выдача: JSON-подписка<AppHelpTip text="Для новых источников оставьте выключенным и добавьте готовую конфигурацию в подписку." /></span>
                <AppCheckbox v-model="form.include_in_connect_v2" />
            </label>

            <label class="field">
                <span>Бесплатная</span>
                <AppCheckbox v-model="form.is_free" />
            </label>

            <label class="field">
                <span>Активна</span>
                <AppCheckbox v-model="form.is_active" />
            </label>

            <label class="field">
                <span>Health Checker<AppHelpTip text="Проверять соединения через этот источник. Выключение не влияет на выдачу подписки клиентам и синхронизацию." /></span>
                <AppCheckbox v-model="form.health_check_enabled" />
            </label>

            <label class="field">
                <span>Подписка готова<AppHelpTip text="Готовая подписка доступна всем пользователям. Если подписка не готова, её видят только администраторы." /></span>
                <AppCheckbox v-model="form.is_ready" enabled-label="Все пользователи" disabled-label="Только администраторы" />
            </label>

            <label class="field" style="grid-column: 1 / -1;">
                <span>Описание</span>
                <AppTextarea v-model="form.description"  />
            </label>

            <div v-if="embedded && (submitError || Object.keys(form.errors).length)" class="field-error" role="alert" style="grid-column: 1 / -1;">
                <p v-if="submitError">{{ submitError }}</p>
                <ul v-if="Object.keys(form.errors).length">
                    <li v-for="(message, field) in form.errors" :key="field">{{ message }}</li>
                </ul>
            </div>

            <div class="actions" style="grid-column: 1 / -1;">
                <AppButton type="submit" :disabled="form.processing">Сохранить</AppButton>
                <AppButton variant="secondary" type="button" :disabled="previewLoading" @click="loadPreview">
                    {{ previewLoading ? 'Загружаем...' : 'Получить конфиги' }}
                </AppButton>
                <AppButton v-if="embedded" variant="secondary" type="button" :disabled="form.processing" @click="emit('cancel')">Отмена</AppButton>
                <AppButton v-else variant="secondary" href="/vless-external-subscriptions">Назад</AppButton>
            </div>
        </form>
    </section>

    <Dialog v-model:visible="regexHelpOpen" modal header="Примеры регулярных выражений"
        :style="{ width: 'min(38rem, calc(100vw - 2rem))' }">
        <section class="stack">
            <p>Введите выражение без слешей вокруг. Совпадение проверяется без учёта регистра.</p>

            <div class="regex-help-modal__examples">
                <strong>Включить</strong>
                <div><code>Германия|Франция</code><span>Имя содержит «Германия» или «Франция».</span></div>
                <div><code>^(DE|FR)\b</code><span>Имя начинается с кода DE или FR.</span></div>
                <div><code>\d+$</code><span>Имя заканчивается цифрами, например «Сервер 12».</span></div>
                <strong>Исключить</strong>
                <div><code>тест|резерв</code><span>Исключает имена, содержащие «тест» или «резерв».</span></div>
            </div>

            <div class="actions">
                <AppButton variant="secondary" type="button" @click="regexHelpOpen = false">Закрыть</AppButton>
            </div>
        </section>
    </Dialog>

    <section v-if="previewError" class="page-card stack">
        <p class="field-error">{{ previewError }}</p>
    </section>

    <section v-if="preview" class="grid grid--two subscription-preview">
        <div class="page-card subscription-preview__column">
            <h2>Полный список</h2>
            <p v-if="preview.source" class="subscription-preview__summary">
                Получено: {{ preview.source.candidates }} · {{ sourceFormats[preview.source.format] || preview.source.format }}<template v-if="preview.source.http_status"> · HTTP {{ preview.source.http_status }}</template>
            </p>
            <p>Найдено: {{ preview.full?.length ?? 0 }}</p>
            <ul class="subscription-preview__list">
                <li v-for="(item, index) in preview.full" :key="`${item.config_key}-${index}`">
                    <strong>{{ item.name }}</strong>
                    <div>{{ item.protocol || 'неизвестный протокол' }}</div>
                    <GeodataDetails :geodata="item.json?.geodata" />
                </li>
            </ul>
            <div v-if="preview.skipped?.length" class="subscription-preview__skipped">
                <h3>Пропущенные конфиги ({{ preview.skipped.length }})</h3>
                <ul class="subscription-preview__list">
                    <li v-for="item in preview.skipped" :key="item.position">
                        <strong>№{{ item.position }}<template v-if="item.name"> · {{ item.name }}</template></strong>
                        <small v-if="item.protocol">{{ item.protocol }}</small>
                        <small class="field-error">{{ skipReasons[item.reason] || item.reason }}</small>
                    </li>
                </ul>
            </div>
        </div>

        <div class="page-card subscription-preview__column">
            <h2>Отфильтрованный список</h2>
            <p>Найдено: {{ preview.filtered?.length ?? 0 }}</p>
            <ul class="subscription-preview__list">
                <li v-for="(item, index) in preview.filtered" :key="`${item.config_key}-${index}`">
                    <strong>{{ item.name }}</strong>
                    <div>{{ item.protocol || 'неизвестный протокол' }}</div>
                    <GeodataDetails :geodata="item.json?.geodata" />
                </li>
            </ul>
        </div>
    </section>

    <section v-if="subscription?.configs?.length" class="page-card subscription-preview__column">
        <h2>Синхронизированные конфиги</h2>
        <ul class="subscription-preview__list">
            <li v-for="item in subscription.configs" :key="item.id">
                <strong>{{ item.name }}</strong>
                <div>{{ item.protocol || 'неизвестный протокол' }}</div>
                <GeodataDetails :geodata="item.json?.geodata" />
            </li>
        </ul>
    </section>
</template>

<style scoped>
.subscription-preview {
    align-items: start;
}

.subscription-preview__column,
.subscription-preview__skipped,
.subscription-preview__list,
.subscription-preview__list > li {
    display: flex;
    flex-direction: column;
    align-items: stretch;
    justify-content: flex-start;
    min-width: 0;
    gap: 8px;
}

.subscription-preview__column h2,
.subscription-preview__column h3,
.subscription-preview__column p {
    margin: 0;
}

.subscription-preview__summary {
    font-size: 0.9rem;
}

.subscription-preview__list {
    list-style: none;
    padding: 0;
    margin: 0;
}

.subscription-preview__list > li {
    gap: 2px;
    padding: 8px 0;
    border-top: 1px solid var(--border);
    overflow-wrap: anywhere;
}

.subscription-preview__skipped {
    margin-top: 8px;
}

.regex-pattern-field {
    grid-column: 1 / -1;
}

.regex-pattern-field :deep(input) {
    width: 100%;
}

.regex-help-modal__examples {
    display: grid;
    gap: 1rem;
}

.regex-help-modal__examples > div {
    display: grid;
    gap: 0.3rem;
}

.regex-help-modal__examples code {
    overflow-wrap: anywhere;
    font-size: 0.95rem;
}
</style>
