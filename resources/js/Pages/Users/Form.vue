<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '../../Layouts/AppLayout.vue';

defineOptions({ layout: AppLayout });

const props = defineProps({
    mode: String,
    submit_url: String,
    user: Object,
    payments: Array,
    subscription_links: Object,
    xray_custom_config_assignments: { type: Array, default: () => [] },
    available_xray_custom_configs: { type: Array, default: () => [] },
    xray_custom_config_price_store_url: String,
});

const copiedSubscriptionLink = ref('');

const copySubscriptionLink = async (name, value) => {
    if (!value) {
        return;
    }

    try {
        await navigator.clipboard.writeText(value);
        copiedSubscriptionLink.value = name;
        window.setTimeout(() => {
            if (copiedSubscriptionLink.value === name) {
                copiedSubscriptionLink.value = '';
            }
        }, 2000);
    } catch {
        copiedSubscriptionLink.value = '';
    }
};

const formatDateTimeLocal = (value) => {
    if (!value) {
        return '';
    }

    const date = new Date(value);

    if (Number.isNaN(date.getTime())) {
        return '';
    }

    const pad = (part) => String(part).padStart(2, '0');

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
};

const form = useForm({
    name: props.user?.name ?? '',
    telegram: props.user?.telegram ?? '',
    description: props.user?.description ?? '',
    join_at: props.user?.join_at ?? props.payments[0]?.start_date ?? '',
    create_configs: true,
    is_free_source_user: props.user?.is_free_source_user ?? false,
    is_active: props.user?.is_active ?? true,
    max_devices: props.user?.max_devices ?? 10,
    traffic_limit_bytes: props.user?.traffic_limit_bytes ?? 0,
    subscription_expires_at: formatDateTimeLocal(props.user?.subscription_expires_at),
});

const submit = () => {
    if (props.mode === 'edit') {
        form.put(props.submit_url);
        return;
    }

    form.post(props.submit_url);
};

const toggleConfig = (config) => router.post(config.is_active ? config.links.disable : config.links.enable);
const destroyConfig = (config) => confirm(`Удалить конфиг ${config.name}?`) && router.delete(config.links.destroy);
const unlinkXrayConfig = (config) => confirm(`Отвязать Xray-конфиг ${config.name}?`) && router.delete(config.links.destroy);
const unlinkPersonalXrayConfig = (assignment) => confirm(`Снять назначение ${assignment.config.name}? История цен этого назначения тоже будет удалена.`) && router.delete(assignment.destroy_url, { preserveScroll: true });
const toggleXrayConfig = (config) => {
    if (!config.supports_toggle) {
        return;
    }

    router.post(config.enable ? config.links.disable : config.links.enable);
};
const approveTransaction = (transaction) => router.post(transaction.links.approve);
const declineTransaction = (transaction) => confirm('Отклонить транзакцию?') && router.delete(transaction.links.decline);
const destroyTransaction = (transaction) => confirm('Удалить транзакцию?') && router.delete(transaction.links.destroy);
const joinAtOptions = props.payments.map((payment) => ({
    label: `${payment.formatted_start_date} (${payment.amount}₽)`,
    value: payment.start_date,
}));
const xrayCustomConfigOptions = props.available_xray_custom_configs.map((config) => ({
    label: `${config.name} (${config.slug})`,
    value: config.id,
}));

const localDate = () => {
    const date = new Date();
    const pad = (part) => String(part).padStart(2, '0');

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
};

const xrayPriceForm = useForm({
    xray_custom_config_id: props.available_xray_custom_configs[0]?.id ?? '',
    price: '',
    effective_from: localDate(),
});
const editingXrayPriceId = ref(null);
const xrayPriceEditForm = useForm({ price: '', effective_from: '' });

const saveXrayCustomConfigPrice = () => xrayPriceForm.post(props.xray_custom_config_price_store_url, {
    preserveScroll: true,
    onSuccess: () => {
        xrayPriceForm.price = '';
        xrayPriceForm.effective_from = localDate();
    },
});
const editXrayCustomConfigPrice = (price) => {
    editingXrayPriceId.value = price.id;
    xrayPriceEditForm.price = price.price;
    xrayPriceEditForm.effective_from = price.effective_from;
    xrayPriceEditForm.clearErrors();
};
const saveXrayCustomConfigPriceEdit = (price) => xrayPriceEditForm.put(price.update_url, {
    preserveScroll: true,
    onSuccess: () => { editingXrayPriceId.value = null; },
});
const setPriceForAssignment = (assignment) => {
    xrayPriceForm.xray_custom_config_id = assignment.config.id;
    document.getElementById('xray-custom-config-price-form')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
};
</script>

<template>
    <Head :title="mode === 'edit' ? 'Редактирование участника' : 'Создание участника'" />

    <details class="page-card stack user-collapsible" open>
        <summary class="user-collapsible__summary">
            <h1>{{ mode === 'edit' ? 'Редактирование участника' : 'Создание участника' }}</h1>
            <span aria-hidden="true">⌄</span>
        </summary>

        <div v-if="mode === 'edit' && subscription_links" class="grid grid--two">
            <label class="field">
                <span>Новая подписка</span>
                <AppInput :model-value="subscription_links.connect_v2" readonly />
            </label>

            <label class="field">
                <span>Стандартная подписка</span>
                <AppInput :model-value="subscription_links.standard" readonly />
            </label>

            <label class="field">
                <span>Белые списки</span>
                <AppInput :model-value="subscription_links.whitelist" readonly />
            </label>

            <div class="actions" style="grid-column: 1 / -1;">
                <AppButton variant="secondary" :href="subscription_links.connect_v2" target="_blank">Открыть новую подписку</AppButton>
                <AppButton variant="secondary" type="button" @click="copySubscriptionLink('connect_v2', subscription_links.connect_v2)">
                    {{ copiedSubscriptionLink === 'connect_v2' ? 'Скопировано' : 'Копировать ссылку новой подписки' }}
                </AppButton>
                <AppButton variant="secondary" :href="subscription_links.standard" target="_blank">Открыть стандартную</AppButton>
                <AppButton variant="secondary" :href="subscription_links.whitelist" target="_blank">Открыть подписку с обходом блокировок</AppButton>
            </div>
        </div>

        <form class="grid grid--two" @submit.prevent="submit">
            <label v-if="mode === 'edit'" class="field">
                <span>Активен</span>
                <AppCheckbox v-model="form.is_active" />
            </label>

            <label class="field">
                <span>Имя</span>
                <AppInput v-model="form.name" type="text" required />
            </label>

            <label v-if="mode !== 'edit'" class="field">
                <span>Служебный источник Free</span>
                <AppCheckbox v-model="form.is_free_source_user" @update:model-value="(enabled) => { if (enabled) form.telegram = ''; }" />
                <small>Отдельная учётная запись без Telegram. Привяжите к ней только новые VPN-ключи, предназначенные для общей выдачи Free.</small>
            </label>
            <label class="field">
                <span>Имя пользователя в Telegram</span>
                <AppInput v-model="form.telegram" type="text" :disabled="form.is_free_source_user" />
            </label>

            <label class="field">
                <span>Дата присоединения</span>
                <AppSelect v-model="form.join_at" :options="joinAtOptions" />
            </label>

            <label class="field">
                <span>Лимит устройств</span>
                <AppInput v-model="form.max_devices" type="number" min="0" step="1" />
            </label>

            <label class="field">
                <span>Лимит трафика (байт)</span>
                <AppInput v-model="form.traffic_limit_bytes" type="number" min="0" step="1" />
            </label>

            <label v-if="mode === 'edit'" class="field">
                <span>Подписка активна до</span>
                <AppInput v-model="form.subscription_expires_at" type="datetime-local" />
            </label>

            <label class="field" style="grid-column: 1 / -1;">
                <span>Описание</span>
                <AppTextarea v-model="form.description"  />
            </label>

            <label v-if="mode === 'create'" class="field">
                <span>Дефолтные конфиги</span>
                <AppCheckbox v-model="form.create_configs" />
            </label>

            <div class="actions" style="grid-column: 1 / -1;">
                <AppButton type="submit" :disabled="form.processing">Сохранить</AppButton>
                <AppButton variant="secondary" href="/users">Назад</AppButton>
            </div>
        </form>
    </details>

    <template v-if="mode === 'edit' && user">
        <details class="page-card stack user-collapsible">
            <summary class="user-collapsible__summary">
                <div><h2 class="section-title">Конфигурации</h2><p v-if="user.subscription_expires_at">Подписка активна до {{ new Date(user.subscription_expires_at).toLocaleString('ru-RU') }}</p></div>
                <span aria-hidden="true">⌄</span>
            </summary>
            <div class="actions"><AppButton href="/configs/create">Создать</AppButton></div>

            <div v-if="user.configs.length" class="list">
                <div v-for="config in user.configs" :key="config.id" class="item-row">
                    <Link :href="config.links.edit">{{ config.server.code }}: {{ config.name }}</Link>
                    <div class="actions">
                        <AppButton variant="secondary" :href="config.links.edit">Открыть</AppButton>
                        <AppButton
                            :variant="config.is_active ? 'danger' : 'success'"
                            type="button"
                            @click="toggleConfig(config)"
                        >
                            {{ config.is_active ? 'Отключить' : 'Включить' }}
                        </AppButton>
                        <AppButton variant="danger" type="button" @click="destroyConfig(config)">Удалить</AppButton>
                    </div>
                </div>
            </div>
            <div v-else class="empty-state">У пользователя пока нет конфигов.</div>
        </details>

        <details class="page-card stack user-collapsible">
            <summary class="user-collapsible__summary"><h2 class="section-title">Конфигурации Xray</h2><span aria-hidden="true">⌄</span></summary>
            <div class="actions"><AppButton :href="`/xray-configs/create?user_id=${user.id}`">Создать</AppButton></div>

            <div v-if="user.xray_configs?.length" class="list">
                <div v-for="config in user.xray_configs" :key="`${config.protocol}-${config.id}`" class="item-row">
                    <Link :href="config.links.edit">
                        <strong>[{{ config.protocol_label }}]</strong>
                        {{ config.server?.code }}: {{ config.name }}
                    </Link>
                    <div class="actions">
                        <AppButton variant="secondary" :href="config.links.edit">Открыть</AppButton>
                        <AppButton
                            v-if="config.supports_toggle"
                            :variant="config.enable ? 'danger' : 'success'"
                            type="button"
                            @click="toggleXrayConfig(config)"
                        >
                            {{ config.enable ? 'Отключить' : 'Включить' }}
                        </AppButton>
                        <AppButton variant="danger" type="button" @click="unlinkXrayConfig(config)">Отвязать</AppButton>
                    </div>
                </div>
            </div>
            <div v-else class="empty-state">У пользователя пока нет Xray-конфигов.</div>
        </details>

        <details class="page-card stack user-collapsible" open>
            <summary class="user-collapsible__summary">
                <div><h2 class="section-title">Персональные JSON-конфигурации Xray</h2><p>Назначьте конфигурацию пользователю и укажите разовую цену. Новая дата добавит запись в историю цен; сохранение цены не списывает баланс.</p></div>
                <span aria-hidden="true">⌄</span>
            </summary>

            <form v-if="available_xray_custom_configs.length" id="xray-custom-config-price-form" class="grid grid--two" @submit.prevent="saveXrayCustomConfigPrice">
                <label class="field">
                    <span>Конфиг</span>
                    <AppSelect
                        v-model="xrayPriceForm.xray_custom_config_id"
                        :options="xrayCustomConfigOptions"
                    />
                    <small v-if="xrayPriceForm.errors.xray_custom_config_id" class="field-error">{{ xrayPriceForm.errors.xray_custom_config_id }}</small>
                </label>

                <label class="field">
                    <span>Разовая цена</span>
                    <AppInput v-model="xrayPriceForm.price" type="number" min="0" step="0.01" required />
                    <small v-if="xrayPriceForm.errors.price" class="field-error">{{ xrayPriceForm.errors.price }}</small>
                </label>

                <label class="field">
                    <span>Действует с</span>
                    <AppInput v-model="xrayPriceForm.effective_from" type="date" required />
                    <small v-if="xrayPriceForm.errors.effective_from" class="field-error">{{ xrayPriceForm.errors.effective_from }}</small>
                </label>

                <div class="actions" style="grid-column: 1 / -1;">
                    <AppButton type="submit" :disabled="xrayPriceForm.processing">Сохранить цену</AppButton>
                </div>
            </form>
            <div v-else class="empty-state">Сначала создайте пользовательскую конфигурацию Xray.</div>

            <div v-if="xray_custom_config_assignments.length" class="list">
                <div v-for="assignment in xray_custom_config_assignments" :key="assignment.id" class="item-row">
                    <div>
                        <strong>{{ assignment.config.name }}</strong>
                        <span> · {{ assignment.config.slug }}</span>
                        <div v-if="assignment.prices.length" class="muted">
                            <div v-for="price in assignment.prices" :key="price.id" class="xray-price-row">
                                <form v-if="editingXrayPriceId === price.id" class="xray-price-edit" @submit.prevent="saveXrayCustomConfigPriceEdit(price)">
                                    <label class="field"><span>Разовая цена</span><AppInput v-model="xrayPriceEditForm.price" type="number" min="0" step="0.01" required /></label>
                                    <label class="field"><span>Действует с</span><AppInput v-model="xrayPriceEditForm.effective_from" type="date" required /></label>
                                    <small v-if="xrayPriceEditForm.errors.price" class="field-error">{{ xrayPriceEditForm.errors.price }}</small>
                                    <small v-if="xrayPriceEditForm.errors.effective_from" class="field-error">{{ xrayPriceEditForm.errors.effective_from }}</small>
                                    <div class="actions">
                                        <AppButton type="submit" :disabled="xrayPriceEditForm.processing">Сохранить</AppButton>
                                        <AppButton variant="secondary" type="button" @click="editingXrayPriceId = null">Отмена</AppButton>
                                    </div>
                                </form>
                                <template v-else>
                                    <span>{{ price.price }} ₽ с {{ price.effective_from }}</span>
                                    <AppButton variant="secondary" type="button" @click="editXrayCustomConfigPrice(price)">Изменить</AppButton>
                                </template>
                            </div>
                        </div>
                        <div v-else class="muted xray-price-row">
                            <span>Цена пока не задана.</span>
                            <AppButton variant="secondary" type="button" @click="setPriceForAssignment(assignment)">Задать цену</AppButton>
                        </div>
                    </div>
                    <AppButton variant="danger" type="button" @click="unlinkPersonalXrayConfig(assignment)">Снять назначение</AppButton>
                </div>
            </div>
            <div v-else class="empty-state">У пользователя пока нет персональных JSON-конфигураций Xray.</div>
        </details>

        <details class="page-card stack user-collapsible">
            <summary class="user-collapsible__summary"><h2 class="section-title">Транзакции</h2><span aria-hidden="true">⌄</span></summary>
            <div class="actions"><AppButton href="/transactions/create">Создать</AppButton></div>

            <div v-if="user.transactions.length" class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Сумма</th>
                            <th>Дата</th>
                            <th>Статус</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="transaction in user.transactions" :key="transaction.id">
                            <td>{{ transaction.amount }}<template v-if="transaction.type"> · {{ transaction.type.name }}</template></td>
                            <td>{{ transaction.formatted_created_at }}</td>
                            <td>
                                <div v-if="transaction.is_approved" class="actions">
                                    <span class="badge badge--success">Принята</span>
                                    <AppButton variant="secondary" :href="transaction.links.edit">Изменить</AppButton>
                                    <AppButton variant="danger" type="button" @click="destroyTransaction(transaction)">Удалить</AppButton>
                                </div>
                                <div v-else class="actions">
                                    <span class="badge">На рассмотрении</span>
                                    <AppButton variant="success" type="button" @click="approveTransaction(transaction)">Принять</AppButton>
                                    <AppButton variant="danger" type="button" @click="declineTransaction(transaction)">Отклонить</AppButton>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div v-else class="empty-state">Транзакций пока нет.</div>
        </details>
    </template>
</template>

<style scoped>
.user-collapsible__summary {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    cursor: pointer;
    list-style: none;
}

.user-collapsible__summary::-webkit-details-marker {
    display: none;
}

.user-collapsible__summary > span {
    color: var(--muted);
    font-size: 1.25rem;
    transition: transform 150ms ease;
}

.user-collapsible:not([open]) .user-collapsible__summary > span {
    transform: rotate(-90deg);
}

.xray-price-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    padding-top: 0.5rem;
}

.xray-price-edit {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 0.75rem;
    width: min(100%, 42rem);
    padding: 0.75rem 0;
}

.xray-price-edit .actions,
.xray-price-edit .field-error {
    grid-column: 1 / -1;
}
</style>
