<script setup>
import { computed, onUnmounted, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
import AppPageHeader from '../../Shared/AppPageHeader.vue';
import AppButton from '../../Shared/Admin/AppButton.vue';
import AppInput from '../../Shared/Admin/AppInput.vue';
import AppSelect from '../../Shared/Admin/AppSelect.vue';

defineOptions({ layout: AppLayout });
const props = defineProps({
    subscriptions: { type: Array, default: () => [] },
    healthChecksEnabled: { type: Boolean, default: true },
});

const activeEditor = ref(null);
const form = useForm({ profile_key: null, tests: [], inherit: false });
const refreshTimer = ref(null);
let refreshAttempts = 0;
const icon = (status) => ({ healthy: '✅', warning: '⚠️', unhealthy: '❌', pending: '⏳', unsupported: '➖', unknown: '—' }[status] ?? '—');
const label = (status) => ({ healthy: 'Пройдено', warning: 'Частично', unhealthy: 'Ошибка', pending: 'В очереди', unsupported: 'Не поддерживается', unknown: 'Не проверялся' }[status] ?? status);
const expectationOptions = [{ value: 'open', label: 'Открывается' }, { value: 'blocked', label: 'Не открывается' }, { value: 'direct', label: 'Открывается напрямую' }];
const expectationLabel = (value) => ({ open: 'Открывается', blocked: 'Не открывается', direct: 'Открывается напрямую' }[value] ?? value);
const healthyCount = (profiles) => profiles.filter((profile) => profile.status === 'healthy').length;
const groups = (profiles) => {
    const grouped = new Map();
    profiles.forEach((profile) => {
        if (!grouped.has(profile.group)) grouped.set(profile.group, []);
        grouped.get(profile.group).push(profile);
    });
    return [...grouped].map(([name, profiles]) => ({ name, profiles }));
};
const groupIcon = (profiles) => healthyCount(profiles) === profiles.length ? '✅'
    : profiles.every((profile) => profile.status === 'unhealthy') ? '❌' : '⚠️';
const total = computed(() => props.subscriptions.flatMap((subscription) => subscription.profiles));
const formatDate = (value) => value ? new Intl.DateTimeFormat('ru-RU', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—';
const cloneTests = (tests) => tests.map((test) => ({ ...test }));
const startEdit = (subscription, profile = null) => {
    activeEditor.value = { typeId: subscription.id, name: profile?.name ?? subscription.name, key: profile?.key ?? null };
    form.clearErrors();
    form.profile_key = profile?.key ?? null;
    form.tests = cloneTests(profile ? subscription.overrides[profile.key] ?? subscription.tests : subscription.tests);
    form.inherit = false;
};
const save = (inherit = false) => {
    form.inherit = inherit;
    form.put(`/xray-inbound-health/subscriptions/${activeEditor.value.typeId}/tests`, {
        preserveScroll: true,
        onSuccess: () => { activeEditor.value = null; },
    });
};
const refreshResults = () => {
    router.reload({ only: ['subscriptions'], preserveScroll: true });
    if (++refreshAttempts < 60) refreshTimer.value = window.setTimeout(refreshResults, 5000);
};
const runChecks = () => router.post('/xray-inbound-health/run', {}, {
    preserveScroll: true,
    onSuccess: () => {
        window.clearTimeout(refreshTimer.value);
        refreshAttempts = 0;
        refreshTimer.value = window.setTimeout(refreshResults, 5000);
    },
});
const sendSummary = () => router.post('/xray-inbound-health/telegram-summary', {}, { preserveScroll: true });
const toggleChecks = () => router.put('/xray-inbound-health/settings', { is_enabled: !props.healthChecksEnabled }, { preserveScroll: true });
onUnmounted(() => window.clearTimeout(refreshTimer.value));
</script>

<template>
    <Head title="Проверка подписок" />
    <main class="page-stack">
        <AppPageHeader eyebrow="Диагностика сети" title="Проверка подписок"
            description="Проверяются только итоговые профили активных подписок с их правилами маршрутизации."
            :stats="[{ label: 'Подписки', value: subscriptions.length }, { label: 'Профили', value: total.length }, { label: 'Пройдено', value: healthyCount(total) }]">
            <template #actions>
                <AppButton variant="secondary" type="button" @click="sendSummary">Сводка в Telegram</AppButton>
                <AppButton variant="secondary" type="button" @click="toggleChecks">{{ healthChecksEnabled ? 'Приостановить' : 'Возобновить' }}</AppButton>
                <AppButton type="button" :disabled="!healthChecksEnabled" @click="runChecks">Запустить проверку</AppButton>
            </template>
        </AppPageHeader>
        <p v-if="!healthChecksEnabled" class="muted">Проверки приостановлены. Результаты сохранены.</p>
        <section v-if="!subscriptions.length" class="panel-card health-section">Нет активных подписок.</section>
        <section v-for="subscription in subscriptions" :key="subscription.id" class="panel-card health-section">
            <header class="health-header">
                <div>
                    <h2>{{ subscription.name }} <small>{{ healthyCount(subscription.profiles) }}/{{ subscription.profiles.length }}</small></h2>
                    <p class="muted">{{ subscription.tests.length }} тестов по умолчанию · {{ Object.keys(subscription.overrides).length }} переопределений</p>
                </div>
                <AppButton variant="secondary" type="button" @click="startEdit(subscription)">Тесты подписки</AppButton>
            </header>
            <div class="test-list">
                <span v-for="(test, index) in subscription.tests" :key="index">{{ test.name }}: {{ expectationLabel(test.expectation) }}</span>
            </div>
            <p v-if="subscription.issue" class="muted">{{ subscription.issue.error }}</p>
            <p v-else-if="!subscription.profiles.length" class="muted">Запустите проверку, чтобы получить итоговые профили.</p>
            <template v-for="group in groups(subscription.profiles)" :key="group.name">
                <details class="health-group">
                    <summary>{{ groupIcon(group.profiles) }} {{ group.name }} <strong>{{ healthyCount(group.profiles) }}/{{ group.profiles.length }}</strong></summary>
                    <div class="table-scroll">
                        <table class="data-table">
                            <thead><tr><th>Конфигурация</th><th>Состояние / тесты</th><th>Проверено</th><th>Настройки</th></tr></thead>
                            <tbody>
                                <tr v-for="profile in group.profiles" :key="profile.key">
                                    <td>{{ profile.name }}</td>
                                    <td>
                                        {{ icon(profile.status) }} {{ label(profile.status) }}
                                        <p v-if="profile.error" class="muted">{{ profile.error }}</p>
                                        <div v-if="Object.keys(profile.results).length" class="test-list">
                                            <span v-for="(result, key) in profile.results" :key="key" :title="result.error || result.outbound || ''">
                                                {{ result.ok ? '✅' : '❌' }} {{ result.name || key }} · {{ expectationLabel(result.expectation) }}<template v-if="result.status"> · {{ result.status }}</template>
                                            </span>
                                        </div>
                                    </td>
                                    <td>{{ formatDate(profile.checked_at) }}</td>
                                    <td><AppButton variant="secondary" type="button" @click="startEdit(subscription, profile)">{{ subscription.overrides[profile.key] ? 'Свои тесты' : 'Как в подписке' }}</AppButton></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </details>
            </template>
            <form v-if="activeEditor?.typeId === subscription.id" class="health-editor" @submit.prevent="save()">
                <h3>Тесты: {{ activeEditor.name }}</h3>
                <p class="muted">HTTPS-проверки. «Напрямую» означает успешный запрос через профиль с подтверждённым выходом freedom, без обхода профиля. Ожидаемая недоступность без подтверждённого blackhole требует хотя бы одного успешного контрольного теста.</p>
                <div v-for="(test, index) in form.tests" :key="index" class="test-row">
                    <label>Название<AppInput v-model="test.name" required maxlength="60" placeholder="Telegram" /></label>
                    <label>Адрес<AppInput v-model="test.url" required type="url" placeholder="https://telegram.org/" /></label>
                    <label>Ожидание<AppSelect v-model="test.expectation" :options="expectationOptions" /></label>
                    <AppButton variant="secondary" type="button" :disabled="form.tests.length <= 1" @click="form.tests.splice(index, 1)">Удалить</AppButton>
                </div>
                <p v-for="(error, key) in form.errors" :key="key" class="health-error">{{ error }}</p>
                <div class="editor-actions">
                    <AppButton variant="secondary" type="button" :disabled="form.tests.length >= 6" @click="form.tests.push({ name: '', url: 'https://', expectation: 'open' })">Добавить сайт</AppButton>
                    <AppButton variant="secondary" type="button" :disabled="form.processing" @click="save(true)">{{ activeEditor.key ? 'Использовать тесты подписки' : 'Восстановить стандартные' }}</AppButton>
                    <AppButton variant="secondary" type="button" @click="activeEditor = null">Отмена</AppButton>
                    <AppButton type="submit" :disabled="form.processing">Сохранить</AppButton>
                </div>
            </form>
            <details v-if="Object.keys(subscription.overrides).some(key => !subscription.profiles.some(profile => profile.key === key))" class="health-group">
                <summary>Переопределения отсутствующих профилей</summary>
                <div v-for="(tests, key) in subscription.overrides" :key="key">
                    <div v-if="!subscription.profiles.some(profile => profile.key === key)" class="editor-actions">
                        {{ tests.map(test => test.name).join(', ') }}
                        <AppButton variant="secondary" type="button" @click="startEdit(subscription, { key, name: 'Отсутствующий профиль' }); save(true)">Удалить переопределение</AppButton>
                    </div>
                </div>
            </details>
        </section>
        <p class="muted">Проверка HTTPS не гарантирует работу всех функций приложения (например звонков или UDP). Профили неподдерживаемых протоколов отмечаются отдельно.</p>
    </main>
</template>

<style scoped>
.health-section { padding: 1.25rem; display: grid; gap: .75rem; }
.health-header, .editor-actions { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem; }
.health-header h2, .health-header p, .health-editor h3 { margin: 0; }
.health-header small, .muted { color: var(--text-muted, #64748b); font-size: .875rem; }
.health-header small { margin-left: .5rem; }
.health-group { border-top: 1px solid var(--border-color, #e5e7eb); }
.health-group summary { display: list-item; padding: .8rem 0; cursor: pointer; }
.health-group summary strong { margin-left: .5rem; }
.test-list { display: flex; flex-wrap: wrap; gap: .5rem; }
.test-list span { font-size: .8rem; padding: .3rem .5rem; background: var(--surface-muted, #f1f5f9); border-radius: .25rem; }
.health-editor { display: grid; gap: .8rem; border-top: 1px solid var(--border-color, #e5e7eb); padding-top: 1rem; }
.test-row { display: grid; grid-template-columns: minmax(8rem, 1fr) minmax(12rem, 2fr) minmax(10rem, 1fr) auto; gap: .75rem; align-items: end; }
.test-row label { display: grid; gap: .3rem; font-size: .875rem; }
.health-error { color: #b91c1c; margin: 0; }
.table-scroll { overflow-x: auto; }
@media (max-width: 720px) { .test-row { grid-template-columns: 1fr; } }
</style>
