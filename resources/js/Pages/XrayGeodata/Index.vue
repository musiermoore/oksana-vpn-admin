<script setup>
import { Head, router } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';

defineOptions({ layout: AppLayout });

const props = defineProps({
    create_url: String,
    geodata: { type: Array, default: () => [] },
    builders: { type: Array, default: () => [] },
    builder_create_url: String,
});

const deleteResource = (resource) => {
    if (window.confirm(`Удалить источник геоданных «${resource.name}»?`)) {
        router.delete(resource.links.destroy);
    }
};

const usageCount = (resource) => resource.custom_configs_count
    + resource.external_subscriptions_count
    + resource.client_mappings_count;
</script>

<template>
    <Head title="Геоданные Xray" />

    <section class="page-card stack">
        <div class="page-header">
            <div>
                <h1>Геоданные Xray</h1>
                <p>Источники GeoIP и GeoSite, доступные в JSON-профилях и внешних подписках.</p>
            </div>
            <div class="actions"><AppButton v-if="props.builder_create_url" :href="props.builder_create_url">Создать набор</AppButton><AppButton variant="secondary" :href="props.create_url">Добавить источник</AppButton></div>
        </div>

        <template v-if="props.builder_create_url">
            <h2>Собственные наборы</h2>
            <table v-if="props.builders.length">
                <thead><tr><th>Название</th><th>Версий</th><th>Опубликовано</th><th>Обновление</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="builder in props.builders" :key="builder.id">
                        <td><strong>{{ builder.name }}</strong><div v-if="builder.last_error" class="field-error">{{ builder.last_error }}</div></td>
                        <td>{{ builder.versions_count }}</td><td>{{ builder.published_version?.slice(0, 12) || 'Черновик' }}</td>
                        <td>{{ builder.auto_update ? 'Ежедневно' : 'Вручную' }}</td>
                        <td><AppButton variant="secondary" :href="builder.edit_url">Настроить</AppButton></td>
                    </tr>
                </tbody>
            </table>
            <div v-else class="empty-state">Создайте первый набор GeoSite и GeoIP.</div>
            <h2>Подключённые источники</h2>
        </template>

        <table>
            <thead>
                <tr>
                    <th>Название</th>
                    <th>GeoIP</th>
                    <th>GeoSite</th>
                    <th>Используется</th>
                    <th>Статус</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="resource in props.geodata" :key="resource.id">
                    <td>
                        <strong>{{ resource.name }}</strong>
                        <div v-if="resource.description" class="muted-text">{{ resource.description }}</div>
                    </td>
                    <td class="geodata-url">{{ resource.geoip_url || '—' }}</td>
                    <td class="geodata-url">{{ resource.geosite_url || '—' }}</td>
                    <td>{{ usageCount(resource) }}</td>
                    <td>{{ resource.is_active ? 'Активен' : 'Отключён' }}</td>
                    <td>
                        <div class="actions">
                            <AppButton variant="secondary" :href="resource.links.edit">Изменить</AppButton>
                            <AppButton v-if="!resource.is_generated" variant="danger" type="button" @click="deleteResource(resource)">Удалить</AppButton>
                        </div>
                    </td>
                </tr>
            </tbody>
        </table>

        <div v-if="!props.geodata.length" class="empty-state">Источников геоданных пока нет.</div>
    </section>
</template>

<style scoped>
.geodata-url {
    max-width: 28rem;
    overflow-wrap: anywhere;
}

.muted-text {
    margin-top: 0.25rem;
    color: var(--text-muted, #777);
}
</style>
