<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '../../Layouts/AppLayout.vue';

defineOptions({ layout: AppLayout });

const props = defineProps({
    mode: String,
    submit_url: String,
    method: String,
    server: Object,
    sort_connect_items_url: String,
});

const form = useForm({
    name: props.server?.name ?? '',
    code: props.server?.code ?? '',
    ip: props.server?.ip ?? '',
    type: props.server?.type ?? 'wireguard-old',
    is_https: props.server?.is_https ?? false,
    link_host: props.server?.link_host ?? '',
    panel_link: props.server?.panel_link ?? '',
    panel_username: props.server?.panel_username ?? '',
    panel_password: props.server?.panel_password ?? '',
    panel_api_version: props.server?.panel_api_version ?? 'v2.9.*',
    app_path: props.server?.app_path ?? '',
    ssh_private_key: '',
    ssh_public_key: props.server?.ssh_public_key ?? '',
    ssh_username: props.server?.ssh_username ?? 'root',
    ssh_port: props.server?.ssh_port ?? 22,
    ssh_password: '',
    is_active: props.server?.is_active ?? true,
    is_ready: props.server?.is_ready ?? false,
    hide_configs_for_non_admins: props.server?.hide_configs_for_non_admins ?? false,
    prices: props.server?.prices ?? [],
});
const isPanelPasswordVisible = ref(false);

const serverTypeOptions = [
    { label: 'WireGuard (старый вариант)', value: 'wireguard-old' },
    { label: 'WireGuard (API агента)', value: 'wireguard' },
    { label: 'VLESS', value: 'vless' },
];
const panelApiVersionOptions = [
    { label: 'v2.9.*', value: 'v2.9.*' },
    { label: 'v3.2.8', value: 'v3.2.8' },
];

const submit = () => props.method === 'patch' ? form.patch(props.submit_url) : form.post(props.submit_url);

const addPriceRow = () => {
    form.prices.push({
        effective_from: '',
        price: '',
    });
};

const removePriceRow = (index) => {
    form.prices.splice(index, 1);
};
</script>

<template>
    <Head :title="mode === 'edit' ? 'Редактирование сервера' : 'Создание сервера'" />

    <section class="page-card stack">
        <div class="page-header"><div><h1>{{ mode === 'edit' ? 'Редактирование сервера' : 'Создание сервера' }}</h1></div></div>

        <form class="grid grid--two" @submit.prevent="submit">
            <label class="field"><span>Имя</span><AppInput v-model="form.name" required /></label>
            <label class="field"><span>Сокращение</span><AppInput v-model="form.code" required /></label>
            <label class="field"><span>IP</span><AppInput v-model="form.ip" required /></label>
            <label class="field"><span>Тип</span>
                <AppSelect v-model="form.type" :options="serverTypeOptions" />
            </label>
            <label class="field"><span>Использовать HTTPS</span><AppCheckbox v-model="form.is_https" /></label>
            <label class="field"><span>Домен подключения</span><AppInput v-model="form.link_host" /></label>
            <label class="field"><span>Ссылка на панель</span><AppInput v-model="form.panel_link" /></label>
            <label class="field"><span>Имя пользователя панели</span><AppInput v-model="form.panel_username" /></label>
            <label class="field"><span>Версия API панели</span>
                <AppSelect v-model="form.panel_api_version" :options="panelApiVersionOptions" />
            </label>
            <label class="field" style="grid-column: 1 / -1;">
                <span>Пароль панели</span>
                <div class="password-field">
                    <AppInput v-model="form.panel_password" :type="isPanelPasswordVisible ? 'text' : 'password'" />
                    <button
                        class="password-toggle"
                        type="button"
                        @click="isPanelPasswordVisible = !isPanelPasswordVisible"
                    >
                        {{ isPanelPasswordVisible ? 'Скрыть пароль' : 'Показать пароль' }}
                    </button>
                </div>
            </label>
            <label class="field" style="grid-column: 1 / -1;"><span>Путь до приложения</span><AppInput v-model="form.app_path" required /></label>
            <label class="field" style="grid-column: 1 / -1;"><span>Закрытый SSH-ключ</span><AppTextarea v-model="form.ssh_private_key"  /></label>
            <label class="field" style="grid-column: 1 / -1;"><span>Открытый SSH-ключ</span><AppTextarea v-model="form.ssh_public_key"  /></label>
            <label class="field"><span>Имя пользователя SSH</span><AppInput v-model="form.ssh_username" required /></label>
            <label class="field"><span>Порт SSH</span><AppInput v-model="form.ssh_port" type="number" min="1" max="65535" required /></label>
            <label class="field" style="grid-column: 1 / -1;"><span>Пароль SSH {{ server?.ssh_password_configured ? '(оставьте пустым, чтобы не менять)' : '' }}</span><AppInput v-model="form.ssh_password" type="password" autocomplete="new-password" /></label>
            <label class="field"><span>Сервер активен</span><AppCheckbox v-model="form.is_active" /></label>
            <label class="field"><span>Сервер готов<AppHelpTip text="Готовый сервер участвует в создании конфигураций и проверках доступности." /></span><AppCheckbox v-model="form.is_ready" enabled-label="Готов" disabled-label="Не готов" /></label>
            <label class="field"><span>Скрывать конфигурации от пользователей<AppHelpTip text="При включении конфигурации этого сервера видны только администраторам. Это отдельная настройка от готовности сервера." /></span><AppCheckbox v-model="form.hide_configs_for_non_admins" enabled-label="Только администраторы" disabled-label="Все пользователи" /></label>

            <div class="field" style="grid-column: 1 / -1;">
                <div class="page-header">
                    <div>
                        <span>Цены сервера</span>
                        <p class="hint">История цен по периодам. Дата означает начало действия цены.</p>
                    </div>
                    <div class="actions">
                        <AppButton variant="secondary" type="button" @click="addPriceRow">Добавить цену</AppButton>
                    </div>
                </div>

                <div v-if="form.prices.length === 0" class="hint">
                    Цены пока не добавлены.
                </div>

                <div v-else class="price-list">
                    <div v-for="(priceRow, index) in form.prices" :key="priceRow.id ?? `new-${index}`" class="price-row">
                        <label class="field">
                            <span>С даты</span>
                            <AppInput v-model="priceRow.effective_from" type="date" required />
                        </label>
                        <label class="field">
                            <span>Цена</span>
                            <AppInput v-model="priceRow.price" type="number" min="0" step="0.01" required />
                        </label>
                        <div class="actions actions--end">
                            <AppButton variant="danger" type="button" @click="removePriceRow(index)">Удалить</AppButton>
                        </div>
                    </div>
                </div>
            </div>

            <div v-if="server?.id" class="field" style="grid-column: 1 / -1;">
                <span>Конфигурации сервера</span>
                <p class="hint">Инбаунды и настройки клиентской выдачи находятся в разделе «Конфигурации».</p>
                <div class="actions">
                    <AppButton variant="secondary" :href="'/xray-custom-configs?type=inbound&search=' + encodeURIComponent(server.name)">Инбаунды</AppButton>
                    <AppButton variant="secondary" :href="'/servers/' + server.id + '/connect-items'">Порядок старой выдачи</AppButton>
                </div>
            </div>

            <div class="actions" style="grid-column: 1 / -1;">
                <AppButton type="submit" :disabled="form.processing">Сохранить</AppButton>
                <AppButton variant="secondary" href="/servers">Назад</AppButton>
            </div>
        </form>
    </section>
</template>

<style scoped>
.password-field {
    display: flex;
    align-items: center;
    gap: 12px;
}

.password-toggle {
    border: 0;
    padding: 0;
    background: transparent;
    color: #2563eb;
    font: inherit;
    cursor: pointer;
    white-space: nowrap;
}

.password-toggle:hover {
    color: #1d4ed8;
    text-decoration: underline;
}
</style>

<style scoped>
.price-list {
    display: grid;
    gap: 12px;
    margin-top: 12px;
}

.price-row {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 12px;
    align-items: end;
}

.actions--end {
    justify-content: flex-end;
}

.server-sort-list {
    display: grid;
    gap: 12px;
    margin-top: 12px;
}

.server-sort-item {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px 14px;
    border: 1px solid rgba(148, 163, 184, 0.35);
    border-radius: 14px;
    background: rgba(248, 250, 252, 0.92);
    cursor: grab;
}

.server-sort-item__handle {
    font-weight: 700;
    color: #64748b;
    user-select: none;
}

.server-sort-item__body {
    display: grid;
    gap: 4px;
}
</style>
