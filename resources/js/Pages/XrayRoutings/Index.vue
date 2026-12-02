<script setup>
import { Head, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
import { computed, ref } from 'vue';

defineOptions({ layout: AppLayout });

const props = defineProps({
    import_url: String,
    create_page_url: String,
    active_settings: Object,
    routings: {
        type: Object,
        default: () => ({ data: [], links: [], total: 0 }),
    },
});

const page = usePage();

const importForm = useForm({
    settings_json: '',
});

const isImportModalOpen = ref(Boolean(page.props.errors?.settings_json));

const openImportModal = () => {
    isImportModalOpen.value = true;
};

const closeImportModal = () => {
    isImportModalOpen.value = false;
    importForm.clearErrors();
};

const submitImport = () => importForm.post(props.import_url, {
    preserveScroll: true,
    onError: openImportModal,
    onSuccess: () => {
        importForm.reset();
        closeImportModal();
    },
});

const pretty = (value) => JSON.stringify(value ?? {}, null, 2);

const routingItems = computed(() => props.routings?.data ?? []);
const paginationLinks = computed(() => {
    const links = props.routings?.links ?? [];
    return links.map((link, index) => {
        if (index === 0) return { ...link, label: '←', ariaLabel: 'Предыдущая страница' };
        if (index === links.length - 1) return { ...link, label: '→', ariaLabel: 'Следующая страница' };
        return link;
    });
});

const subscriptionsLabel = (routing) => {
    const types = routing.subscription_types ?? [];
    const labels = {
        connect: 'V1',
        connect_v2: 'V2',
        connect_free: 'Free',
        connect_wl: 'Белый список',
        external: 'Внешние',
    };

    return types.length ? types.map((type) => labels[type] ?? type).join(', ') : 'Все подписки';
};

const targetLabel = (routing) => {
    const localCount = routing.xray_inbound_ids?.length ?? 0;
    const externalCount = routing.external_subscription_config_ids?.length ?? 0;
    const proxyCount = routing.proxy_ids?.length ?? 0;

    if (localCount === 0 && externalCount === 0 && proxyCount === 0) {
        return 'Не выбраны';
    }

    return [
        localCount > 0 ? `Входящие узлы: ${localCount}` : '',
        externalCount > 0 ? `Внешние конфигурации: ${externalCount}` : '',
        proxyCount > 0 ? `Прокси: ${proxyCount}` : '',
    ].filter(Boolean).join(', ');
};
</script>

<template>
    <Head title="Правила маршрутизации Xray" />

    <section class="page-card stack">
        <div class="page-header">
            <div>
                <h1>Правила маршрутизации Xray</h1>
                <p>Правила подписок и общие маршруты сайтов для кастомных конфигураций.</p>
            </div>
            <div class="actions">
                <AppButton variant="secondary" type="button" @click="openImportModal">Импорт</AppButton>
                <AppButton :href="create_page_url">Создать правило</AppButton>
            </div>
        </div>
    </section>

    <section class="stack">
        <div class="page-card stack">
            <h2>Активные настройки</h2>
            <div v-if="active_settings" class="stack">
                <div>
                    <strong>{{ active_settings.name }}</strong>
                    <div>{{ active_settings.imported_at || active_settings.created_at }}</div>
                </div>
                <pre>{{ pretty({
                    dns: active_settings.dns,
                    routing: active_settings.routing,
                    geodata: active_settings.geodata,
                }) }}</pre>
            </div>
            <p v-else>Нет активных настроек.</p>
        </div>

        <div class="page-card stack">
            <div class="page-header">
                <div>
                    <h2>Правила маршрутизации</h2>
                </div>
            </div>
            <table>
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Порядок</th>
                        <th>Название</th>
                        <th>Направление</th>
                        <th>Подписки</th>
                        <th>Цели</th>
                        <th>Статус</th>
                        <th>Правила</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="routing in routingItems" :key="routing.id">
                        <td>{{ routing.id }}</td>
                        <td>{{ routing.outbound === null ? '—' : routing.sort_order }}</td>
                        <td>{{ routing.name }}</td>
                        <td>{{ routing.outbound ?? 'Маршруты сайтов' }}</td>
                        <td>{{ routing.outbound === null ? 'Кастомные конфиги' : subscriptionsLabel(routing) }}</td>
                        <td>{{ routing.outbound === null ? 'При подключении' : targetLabel(routing) }}</td>
                        <td>{{ routing.is_active ? 'Активно' : 'Отключено' }}</td>
                        <td><pre>{{ pretty(routing.outbound === null ? { rules: routing.rules } : routing.rules) }}</pre></td>
                        <td>
                            <AppButton variant="secondary" :href="routing.links.edit">Изменить</AppButton>
                        </td>
                    </tr>
                </tbody>
            </table>
            <div v-if="!routingItems.length" class="empty-state">Правил пока нет.</div>

            <nav v-if="paginationLinks.length > 3" class="actions" aria-label="Страницы правил маршрутизации">
                <template v-for="(link, index) in paginationLinks" :key="index">
                    <AppButton
                        v-if="link.url || link.ariaLabel"
                        variant="secondary"
                        :class="{ 'is-active': link.active }"
                        :href="link.url || ''"
                        :disabled="!link.url"
                        :aria-label="link.ariaLabel"
                        :aria-current="link.active ? 'page' : undefined"
                    >
                        {{ link.label }}
                    </AppButton>
                    <span v-else class="pagination-pill">{{ link.label }}</span>
                </template>
            </nav>
        </div>
    </section>

    <div v-if="isImportModalOpen" class="routing-modal" @click.self="closeImportModal">
        <section class="page-card stack routing-modal__card">
            <div class="page-header">
                <div>
                    <h2>Импорт настроек</h2>
                    <p>Вставьте настройки маршрутизации в формате JSON для подписок.</p>
                </div>
                <AppButton variant="secondary" type="button" @click="closeImportModal">Закрыть</AppButton>
            </div>

            <form class="stack" @submit.prevent="submitImport">
                <label class="field">
                    <span>Файл настроек JSON</span>
                    <AppTextarea v-model="importForm.settings_json" rows="18" required />
                    <small v-if="importForm.errors.settings_json" class="field-error">{{ importForm.errors.settings_json }}</small>
                </label>

                <div class="actions">
                    <AppButton type="submit" :disabled="importForm.processing">Импортировать</AppButton>
                    <AppButton variant="secondary" type="button" @click="closeImportModal">Отмена</AppButton>
                </div>
            </form>
        </section>
    </div>
</template>

<style scoped>
.routing-modal {
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.42);
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 24px;
    z-index: 30;
}

.routing-modal__card {
    width: min(900px, 100%);
    max-height: calc(100vh - 48px);
    overflow: auto;
}
</style>
