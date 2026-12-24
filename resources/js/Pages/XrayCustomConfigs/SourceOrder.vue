<script setup>
import { ref } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
defineOptions({ layout: AppLayout });
const props = defineProps({ server_name: String, items: Array, submit_url: String });
const items = ref([...props.items]);
const form = useForm({ items: [] });
const move = (index, offset) => {
    const next = index + offset;
    if (next < 0 || next >= items.value.length) return;
    [items.value[index], items.value[next]] = [items.value[next], items.value[index]];
};
const save = () => form.transform(() => ({
    items: items.value.map((item, index) => ({ type: item.type, id: item.entity_id, sort_order: index })),
})).post(props.submit_url, { preserveScroll: true });
</script>

<template>
    <Head title="Порядок выдачи" />
    <section class="page-card stack">
        <div class="page-header"><div><h1>Порядок выдачи · {{ server_name }}</h1><p>Порядок инбаундов и прокси внутри сервера в старой выдаче.</p></div><AppButton variant="secondary" href="/xray-custom-configs">Назад</AppButton></div>
        <table><thead><tr><th>№</th><th>Источник</th><th>Порядок</th></tr></thead><tbody>
            <tr v-for="(item, index) in items" :key="item.key"><td>{{ index + 1 }}</td><td>{{ item.title }} · {{ item.subtitle }}</td><td><div class="actions">
                <AppButton variant="secondary" type="button" :disabled="index === 0" @click="move(index, -1)">↑</AppButton>
                <AppButton variant="secondary" type="button" :disabled="index === items.length - 1" @click="move(index, 1)">↓</AppButton>
            </div></td></tr>
        </tbody></table>
        <p v-for="(error, field) in form.errors" :key="field" class="field-error">{{ error }}</p>
        <AppButton :disabled="form.processing || !items.length" @click="save">Сохранить порядок</AppButton>
    </section>
</template>
