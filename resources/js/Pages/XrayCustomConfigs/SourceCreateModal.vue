<script setup>
import { computed, onMounted, onBeforeUnmount, ref } from 'vue';
import ProxyForm from '../Proxies/Form.vue';
import ExternalSubscriptionForm from '../VlessExternalSubscriptions/Form.vue';

const props = defineProps({
    type: {
        type: String,
        required: true,
        validator: (type) => ['proxy', 'external_subscription'].includes(type),
    },
});
const emit = defineEmits(['close', 'created']);

const proxy = computed(() => props.type === 'proxy');
const title = computed(() => proxy.value ? 'Новый прокси' : 'Новая внешняя подписка');
const formComponent = computed(() => proxy.value ? ProxyForm : ExternalSubscriptionForm);
const url = computed(() => proxy.value ? '/proxies/create' : '/vless-external-subscriptions/create');

const formProps = ref(null);
const loading = ref(false);
const busy = ref(false);
const errorMessage = ref('');
let request;

const load = async () => {
    loading.value = true;
    errorMessage.value = '';
    request = new AbortController();
    try {
        const { data } = await window.axios.get(url.value, {
            headers: { Accept: 'application/json' },
            signal: request.signal,
        });
        if (data?.mode !== 'create' || !data.submit_url) throw new Error('Invalid source creation form');
        formProps.value = data;
    } catch (error) {
        if (error.code !== 'ERR_CANCELED') {
            errorMessage.value = 'Не удалось загрузить форму источника.';
        }
    } finally {
        loading.value = false;
    }
};

onMounted(load);
onBeforeUnmount(() => request?.abort());

const close = () => {
    if (!busy.value) emit('close');
};

const created = (source) => {
    emit('created', {
        type: props.type,
        id: source.id,
        name: source.name,
        syncError: source.syncError ?? null,
    });
};
</script>

<template>
    <Dialog :visible="true" modal :header="title" :closable="!busy" :close-on-escape="!busy"
        :draggable="false" :style="{ width: 'min(68rem, calc(100vw - 2rem))' }"
        @update:visible="(visible) => { if (!visible) close(); }">
        <p v-if="loading" role="status">Загружаем настройки источника…</p>
        <div v-else-if="errorMessage" class="stack">
            <p role="alert" class="field-error">{{ errorMessage }}</p>
            <div class="actions">
                <AppButton type="button" @click="load">Повторить</AppButton>
                <AppButton type="button" variant="secondary" @click="close">Отмена</AppButton>
            </div>
        </div>
        <component v-else-if="formProps" :is="formComponent" v-bind="formProps" embedded
            @created="created" @cancel="close" @busy="busy = $event" />
    </Dialog>
</template>
