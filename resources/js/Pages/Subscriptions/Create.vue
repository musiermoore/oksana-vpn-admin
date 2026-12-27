<script setup>
import { computed } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';

defineOptions({ layout: AppLayout });

const props = defineProps({
    submit_url: String,
    selected_user_id: Number,
    users: Array,
});

const form = useForm({
    user_id: props.selected_user_id ?? null,
    days: 30,
});
const userOptions = computed(() => props.users.map((user) => ({
    value: user.id,
    label: `${user.name}${user.telegram ? ` (${user.telegram})` : ''}`,
})));
const selectedUser = computed(() => props.users.find((user) => user.id === Number(form.user_id)));
const submit = () => form.post(props.submit_url);
</script>

<template>
    <Head title="Начисление подписки" />

    <section class="page-card stack">
        <div class="page-header">
            <div>
                <h1>Начисление подписки</h1>
                <p>Добавить дни без оплаты и без изменения баланса пользователя.</p>
            </div>
        </div>

        <form class="grid grid--two" @submit.prevent="submit">
            <label class="field">
                <span>Пользователь</span>
                <AppSelect v-model="form.user_id" :options="userOptions" filter placeholder="Выберите пользователя" />
                <small v-if="selectedUser?.end_date">Последний срок: {{ selectedUser.end_date }}</small>
                <small v-if="form.errors.user_id" class="field-error">{{ form.errors.user_id }}</small>
            </label>

            <label class="field">
                <span>Количество дней</span>
                <AppInput v-model="form.days" type="number" min="1" max="3650" step="1" required />
                <small v-if="form.errors.days" class="field-error">{{ form.errors.days }}</small>
            </label>

            <p class="field-hint" style="grid-column: 1 / -1;">
                Дни добавляются после последнего действующего или запланированного периода. Если подписка истекла, новый период начинается сегодня.
            </p>

            <div class="actions" style="grid-column: 1 / -1;">
                <AppButton type="submit" :disabled="form.processing || !form.user_id">Начислить</AppButton>
                <AppButton variant="secondary" href="/subscriptions">Назад</AppButton>
            </div>
        </form>
    </section>
</template>
