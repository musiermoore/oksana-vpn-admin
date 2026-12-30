<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';

defineOptions({ layout: AppLayout });

defineProps({
    subscriptions: Array,
});

const destroySubscription = (subscription) => {
    if (confirm(`Удалить внешнюю подписку ${subscription.name}?`)) {
        router.delete(`/vless-external-subscriptions/${subscription.id}`);
    }
};

const syncSubscription = (subscription) => {
    router.post(subscription.links.sync);
};
</script>

<template>
    <Head title="Внешние подписки" />

    <section class="page-card stack">
        <div class="page-header">
            <div>
                <h1>Внешние подписки</h1>
                <p>Внешние подписки и прямые конфигурации для выдачи пользователям.</p>
            </div>

            <div class="actions">
                <AppButton href="/vless-external-subscriptions/create">Создать</AppButton>
            </div>
        </div>
    </section>

    <section class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Порядок</th>
                    <th>ID</th>
                    <th>Имя</th>
                    <th>Тип</th>
                    <th>Формат</th>
                    <th>В осн.</th>
                    <th>В белом списке</th>
                    <th>В новом формате</th>
                    <th>Бесплатная</th>
                    <th>Активна</th>
                    <th>Готова</th>
                    <th>Health Checker</th>
                    <th>Конфигов</th>
                    <th>Последняя синхронизация</th>
                    <th>Действия</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="subscription in subscriptions" :key="subscription.id">
                    <td>{{ subscription.sort_order }}</td>
                    <td>{{ subscription.id }}</td>
                    <td>
                        <strong>{{ subscription.name }}</strong>
                        <div v-if="subscription.description">{{ subscription.description }}</div>
                        <div v-if="subscription.last_sync_error" class="field-error">{{ subscription.last_sync_error }}</div>
                    </td>
                    <td>{{ subscription.type === 'subscription' ? 'Подписка' : 'Прямая ссылка' }}</td>
                    <td>{{ subscription.source_format === 'incy' ? 'INCY' : 'Прямая ссылка' }}</td>
                    <td>{{ subscription.include_in_main_subscription ? 'Да' : 'Нет' }}</td>
                    <td>{{ subscription.include_in_whitelist ? 'Да' : 'Нет' }}</td>
                    <td>{{ subscription.include_in_connect_v2 ? 'Да' : 'Нет' }}</td>
                    <td>{{ subscription.is_free ? 'Да' : 'Нет' }}</td>
                    <td>{{ subscription.is_active ? 'Да' : 'Нет' }}</td>
                    <td>{{ subscription.is_ready ? 'Все пользователи' : 'Только администраторы' }}</td>
                    <td>{{ subscription.health_check_enabled ? 'Включён' : 'Выключен' }}</td>
                    <td>{{ subscription.configs_count ?? 0 }}</td>
                    <td>{{ subscription.last_synced_at || '—' }}</td>
                    <td>
                        <div class="actions">
                            <AppButton type="button" @click="syncSubscription(subscription)">Синхронизировать</AppButton>
                            <AppButton variant="secondary" :href="subscription.links.edit">Изменить</AppButton>
                            <AppButton variant="danger" type="button" @click="destroySubscription(subscription)">Удалить</AppButton>
                        </div>
                    </td>
                </tr>
            </tbody>
        </table>
    </section>
</template>
