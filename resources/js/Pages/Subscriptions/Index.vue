<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';

defineOptions({ layout: AppLayout });

const props = defineProps({
    filters: Object,
    subscriptions: Array,
});

const pageUrl = (status) => `/subscriptions?${new URLSearchParams({
    status,
    ...(props.filters.user_id ? { user_id: props.filters.user_id } : {}),
})}`;
const createUrl = props.filters.user_id ? `/subscriptions/create?user_id=${props.filters.user_id}` : '/subscriptions/create';
const statuses = { active: 'Активна', future: 'Запланирована', expired: 'Истекла' };
</script>

<template>
    <Head title="Подписки" />

    <section class="page-card stack">
        <div class="page-header">
            <div>
                <h1>Подписки ({{ subscriptions.length }})</h1>
                <p>Управление периодами подписок участников.</p>
            </div>
            <AppButton :href="createUrl">Начислить подписку</AppButton>
        </div>

        <div class="tabs">
            <Link class="chip" :class="{ 'is-active': filters.status === 'active' }" :href="pageUrl('active')">Активные</Link>
            <Link class="chip" :class="{ 'is-active': filters.status === 'future' }" :href="pageUrl('future')">Запланированные</Link>
            <Link class="chip" :class="{ 'is-active': filters.status === 'expired' }" :href="pageUrl('expired')">Истекшие</Link>
            <Link v-if="filters.user_id" class="chip" href="/subscriptions">Все пользователи</Link>
        </div>
    </section>

    <section class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Участник</th>
                    <th>Пользователь Telegram</th>
                    <th>Период</th>
                    <th>Стоимость</th>
                    <th>Статус</th>
                    <th>Действия</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="subscription in subscriptions" :key="subscription.id">
                    <td>
                        <Link
                            v-if="subscription.user?.is_active"
                            :href="subscription.user.edit_url"
                        >
                            {{ subscription.user.full_name }}
                        </Link>
                        <span v-else>{{ subscription.user?.full_name || '—' }}</span>
                    </td>
                    <td>{{ subscription.user?.telegram || '—' }}</td>
                    <td>{{ subscription.start_date }} - {{ subscription.end_date }}</td>
                    <td>{{ subscription.price }}<small v-if="subscription.source === 'admin'"> (Начисление)</small></td>
                    <td>
                        <span class="badge" :class="subscription.is_active ? 'badge--success' : ''">
                            {{ statuses[subscription.status] }}
                        </span>
                    </td>
                    <td>
                        <div class="actions">
                            <AppButton variant="secondary" :href="subscription.links.edit">Изменить</AppButton>
                        </div>
                    </td>
                </tr>
            </tbody>
        </table>
    </section>
</template>
