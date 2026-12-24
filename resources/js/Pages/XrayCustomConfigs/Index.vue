<script setup>
import { computed, ref } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
import SourceCreateModal from './SourceCreateModal.vue';

defineOptions({ layout: AppLayout });

const props = defineProps({
    create_page_url: String,
    configs: { type: Array, default: () => [] },
    sources: { type: Array, default: () => [] },
    tools: { type: Array, default: () => [] },
});
const typeNames = { inbound: 'Инбаунд', custom: 'Кастомный конфиг', proxy: 'Прокси', external_subscription: 'Внешняя подписка' };
const typeOptions = [{ value: '', label: 'Все типы' }, ...Object.entries(typeNames).map(([value, label]) => ({ value, label }))];
const view = ref('all');
const status = ref('');
const sourceCreateType = ref(null);
const deletionError = ref('');
const sourceMessage = ref('');
const handleSourceCreated = (item) => { sourceCreateType.value = null; sourceMessage.value = item.syncError || 'Источник создан'; router.reload({ only: ['sources', 'configs'] }); };
const params = new URLSearchParams(usePage().url.split('?')[1] || '');
const type = ref(typeNames[params.get('type')] ? params.get('type') : '');
const search = ref(params.get('search') || '');
const sourceField = { inbound: 'xray_inbound_ids', proxy: 'proxy_ids', external_subscription: 'external_subscription_ids' };
const profilesFor = (source) => props.configs.filter((profile) => profile.configuration_type === source.type
    && (profile[sourceField[source.type]] || []).map(Number).includes(source.id));
const rows = computed(() => {
    const profiles = props.configs.map((config) => ({
        ...config, key: 'profile:' + config.id, type: config.configuration_type || 'custom',
        kind: 'profile', active: config.is_active,
        detail: [config.output_format?.toUpperCase() || 'JSON', config.dns_settings?.name, config.geodata?.name, config.group_name].filter(Boolean).join(' · '),
    }));
    const sources = props.sources.map((source) => ({ ...source, key: source.type + ':' + source.id, kind: 'source' }));
    return [...profiles, ...sources].filter((row) => (!type.value || row.type === type.value)
        && (view.value === 'all' || row.kind === view.value)
        && (!status.value || (status.value === 'active' ? row.active : !row.active))
        && [row.name, row.slug, row.detail, typeNames[row.type]].some((value) => String(value || '').toLocaleLowerCase().includes(search.value.trim().toLocaleLowerCase())));
});
const duplicateConfig = (config) => router.post(config.links.duplicate);
const deleteProfile = (row) => {
    if (!window.confirm('Удалить профиль «' + row.name + '»? Исходный узел и общие правила останутся.')) return;
    deletionError.value = '';
    router.delete(row.links.destroy || '/xray-custom-configs/' + row.id, {
        preserveScroll: true,
        onError: (errors) => { deletionError.value = errors.configuration || 'Не удалось удалить профиль.'; },
    });
};
</script>

<template>
    <Head title="Конфигурации" />
    <section class="page-card stack">
        <div class="page-header">
            <div><h1>Конфигурации</h1><p>Инбаунды, кастомные конфиги, прокси и внешние подписки в едином каталоге.</p></div>
            <div class="actions catalog-header-actions">
                <AppButton variant="secondary" type="button" @click="sourceCreateType = 'proxy'">Добавить прокси</AppButton>
                <AppButton variant="secondary" type="button" @click="sourceCreateType = 'external_subscription'">Добавить внешнюю подписку</AppButton>
                <AppButton :href="props.create_page_url">Создать конфигурацию</AppButton>
            </div>
        </div>
        <div class="catalog-toolbar">
            <AppInput v-model="search" placeholder="Поиск конфигурации или источника" />
            <AppSelect v-model="type" placeholder="Все типы" :options="typeOptions" />
            <AppSelect v-model="view" :options="[{value:'all',label:'Все записи'}, {value:'profile',label:'Готовые профили'}, {value:'source',label:'Источники'}]" />
            <AppSelect v-model="status" placeholder="Все статусы" :options="[{ value: '', label: 'Все статусы' }, { value: 'active', label: 'Активные' }, { value: 'inactive', label: 'Неактивные' }]" />
        </div>
        <p v-if="deletionError" class="form-error" role="alert">{{ deletionError }}</p>
        <p v-if="sourceMessage" role="status">{{ sourceMessage }}</p>
        <div class="catalog-table">
            <table>
                <thead><tr><th>Название</th><th>Тип</th><th>Настройки</th><th>Статус</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="row in rows" :key="row.key">
                        <td><strong>{{ row.name }}</strong><small class="catalog-kind">{{ row.kind === 'profile' ? 'Профиль выдачи' : 'Исходный узел' }}</small></td>
                        <td>{{ typeNames[row.type] }}</td>
                        <td>{{ row.detail || '—' }}<small v-if="row.kind === 'profile'" class="catalog-kind">{{ row.is_public ? 'Публичный' : 'Назначенным пользователям' }}</small></td>
                        <td>{{ row.active ? 'Активна' : 'Неактивна' }}</td>
                        <td>
                            <div class="actions">
                                <template v-if="row.kind === 'profile'">
                                    <AppButton variant="secondary" :href="row.links.edit">Редактировать</AppButton>
                                    <AppButton variant="secondary" type="button" @click="duplicateConfig(row)">Дублировать</AppButton>
                                    <AppButton variant="danger" type="button" @click="deleteProfile(row)">Удалить</AppButton>
                                </template>
                                <template v-else>
                                    <AppButton v-if="profilesFor(row).length === 1" :href="profilesFor(row)[0].links.edit">Настроить профиль</AppButton>
                                    <AppButton v-else :href="row.create_url">Создать профиль</AppButton>
                                    <AppButton v-if="row.settings_url" variant="secondary" :href="row.settings_url">Источник</AppButton>
                                </template>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p v-if="!rows.length" class="empty-state">Нет подходящих конфигураций.</p>
    </section>
    <section class="page-card stack">
        <div class="page-header"><div><h2>Источники и инструменты</h2><p>Настройки инфраструктуры, библиотеки общих правил и служебные операции.</p></div></div>
        <div class="catalog-tools">
            <AppButton v-for="tool in props.tools" :key="tool.url" variant="secondary" :href="tool.url">{{ tool.name }}</AppButton>
        </div>
    </section>
    <SourceCreateModal v-if="sourceCreateType" :type="sourceCreateType" @close="sourceCreateType = null" @created="handleSourceCreated" />
</template>

<style scoped>
.catalog-toolbar { display: grid; grid-template-columns: minmax(0, 2fr) repeat(3, minmax(0, 1fr)); gap: .75rem; }
.catalog-header-actions { flex-wrap: wrap; }
.catalog-table { overflow-x: auto; }
.catalog-kind { display: block; opacity: .75; margin-top: .25rem; }
.catalog-tools { display: flex; flex-wrap: wrap; gap: .6rem; }
@media (max-width: 760px) { .catalog-toolbar { grid-template-columns: 1fr; } }
</style>
