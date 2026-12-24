<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
defineOptions({ layout: AppLayout });
const props = defineProps({ inbound: Object, submit_url: String, create_url: String, order_url: String });
const form = useForm({
    is_active: props.inbound.is_active,
    is_public: props.inbound.is_public,
    is_visible_in_connect: props.inbound.is_visible_in_connect,
    is_visible_in_connect_v2: props.inbound.is_visible_in_connect_v2,
});
</script>

<template>
    <Head title="Настройки инбаунда" />
    <section class="page-card stack">
        <div class="page-header"><div><h1>{{ inbound.server }} · {{ inbound.name || 'Инбаунд #' + inbound.external_id }}</h1><p>{{ inbound.protocol }} · порт {{ inbound.port }} · синхронизирован из 3x-ui</p></div><AppButton :href="create_url">Создать профиль</AppButton></div>
        <p>Меняются только локальные настройки выдачи. Параметры и пользователи в 3x-ui не редактируются.</p>
        <form class="grid grid--two" @submit.prevent="form.put(submit_url)">
            <label class="field"><span>Активен</span><AppCheckbox v-model="form.is_active" /></label>
            <label class="field"><span>Публичный</span><AppCheckbox v-model="form.is_public" enabled-label="Все пользователи" disabled-label="Только администраторы" /></label>
            <label class="field"><span>Основная подписка (V1)</span><AppCheckbox v-model="form.is_visible_in_connect" /></label>
            <label class="field"><span>JSON-подписка (V2)</span><AppCheckbox v-model="form.is_visible_in_connect_v2" /></label>
            <p v-for="(error, field) in form.errors" :key="field" class="field-error">{{ error }}</p>
            <div class="actions" style="grid-column: 1 / -1">
                <AppButton type="submit" :disabled="form.processing">Сохранить</AppButton>
                <AppButton variant="secondary" :href="order_url">Порядок старой выдачи</AppButton>
                <AppButton variant="secondary" href="/xray-custom-configs?type=inbound">Назад</AppButton>
            </div>
        </form>
    </section>
</template>
