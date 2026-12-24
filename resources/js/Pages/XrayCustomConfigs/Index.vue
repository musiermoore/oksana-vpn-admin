<script setup>
import NetworkActionButton from './NetworkActionButton.vue';
import { computed, ref } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';

defineOptions({ layout: AppLayout });

const props = defineProps({
    create_page_url: String,
    configs: { type: Array, default: () => [] },
    tools: { type: Array, default: () => [] },
});
const formatOptions = [{ value: '', label: 'Все форматы' }, { value: 'json', label: 'JSON' }, { value: 'uri', label: 'URI' }];
const status = ref('');
const deletionError = ref('');
const params = new URLSearchParams(usePage().url.split('?')[1] || '');
const format = ref('');
const search = ref(params.get('search') || '');
const rows = computed(() => {
    const profiles = props.configs.map((config) => ({
        ...config, key: 'profile:' + config.id,
        format: config.output_format || 'json',
        active: config.is_active,
        detail: [config.dns_settings?.name, config.geodata?.name, config.group_name].filter(Boolean).join(' · '),
        composition: [config.xray_inbound_ids?.length && `Инбаунды: ${config.xray_inbound_ids.length}`, config.proxy_ids?.length && `Прокси: ${config.proxy_ids.length}`, config.external_subscription_ids?.length && `Внешние подписки: ${config.external_subscription_ids.length}`].filter(Boolean).join(' · '),
    }));
    return profiles.filter((row) => (!format.value || row.format === format.value)
        && (!status.value || (status.value === 'active' ? row.active : !row.active))
        && [row.name, row.slug, row.detail, row.composition, row.format].some((value) => String(value || '').toLocaleLowerCase().includes(search.value.trim().toLocaleLowerCase())));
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
            <div><h1>Конфигурации</h1><p>Готовые профили для добавления в подписки.</p></div>
            <div class="actions catalog-header-actions">
                <NetworkActionButton icon="plus" label="Создать конфигурацию" :href="props.create_page_url" />
            </div>
        </div>
        <div class="catalog-toolbar">
            <AppInput v-model="search" placeholder="Поиск конфигурации" />
            <AppSelect v-model="format" placeholder="Все форматы" :options="formatOptions" />
            <AppSelect v-model="status" placeholder="Все статусы" :options="[{ value: '', label: 'Все статусы' }, { value: 'active', label: 'Активные' }, { value: 'inactive', label: 'Неактивные' }]" />
        </div>
        <p v-if="deletionError" class="form-error" role="alert">{{ deletionError }}</p>
        <div class="catalog-table">
            <table>
                <thead><tr><th>Название</th><th>Формат</th><th>Настройки</th><th>Статус</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="row in rows" :key="row.key">
                        <td><strong>{{ row.name }}</strong><small v-if="row.composition" class="catalog-kind">{{ row.composition }}</small></td>
                        <td>{{ row.format.toUpperCase() }}</td>
                        <td>{{ row.detail || '—' }}<small class="catalog-kind">{{ row.is_public ? 'Публичный' : 'Назначенным пользователям' }}</small></td>
                        <td>{{ row.active ? 'Активна' : 'Неактивна' }}</td>
                        <td>
                            <div class="actions catalog-row-actions">
                                <NetworkActionButton variant="secondary" icon="edit" label="Редактировать" :href="row.links.edit" />
                                <NetworkActionButton variant="secondary" icon="copy" label="Дублировать" @click="duplicateConfig(row)" />
                                <NetworkActionButton variant="danger" icon="trash" label="Удалить" @click="deleteProfile(row)" />
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p v-if="!rows.length" class="empty-state">Нет подходящих конфигураций.</p>
    </section>
    <section class="page-card stack">
        <div class="page-header"><div><h2>Дополнительные настройки</h2><p>Библиотеки общих правил и служебные операции.</p></div></div>
        <div class="catalog-tools">
            <AppButton v-for="tool in props.tools" :key="tool.url" variant="secondary" :href="tool.url">{{ tool.name }}</AppButton>
        </div>
    </section>
</template>

<style scoped>
.catalog-toolbar { display: grid; grid-template-columns: minmax(0, 2fr) repeat(2, minmax(0, 1fr)); gap: .75rem; }
.catalog-header-actions { flex-wrap: wrap; }
.catalog-table { overflow-x: auto; }
.catalog-row-actions { gap: .35rem; min-width: max-content; flex-wrap: nowrap; justify-content: flex-end; }
.catalog-kind { display: block; opacity: .75; margin-top: .25rem; }
.catalog-tools { display: flex; flex-wrap: wrap; gap: .6rem; }
@media (max-width: 760px) { .catalog-toolbar { grid-template-columns: 1fr; } }
</style>
