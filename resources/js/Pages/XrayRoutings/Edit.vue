<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
import Form from './Form.vue';
import SiteRoutingForm from './SiteRoutingForm.vue';

defineOptions({ layout: AppLayout });

defineProps({
    submit_url: String,
    index_url: String,
    routing: Object,
    site_routing: Object,
    linked_configs: { type: Array, default: () => [] },
    outbound_options: Array,
    subscription_type_options: Array,
    target_tree: Object,
});
</script>

<template>
    <Head title="Редактирование правила маршрутизации Xray" />

    <section class="page-card stack">
        <div class="page-header">
            <div>
                <h1>Редактирование правила</h1>
                <p>{{ site_routing ? `#${site_routing.id} · ${site_routing.name}` : routing?.name }}</p>
            </div>
        </div>

        <section class="routing-usage" aria-labelledby="routing-usage-heading">
            <h2 id="routing-usage-heading">Где используется</h2>
            <ul v-if="linked_configs.length">
                <li v-for="config in linked_configs" :key="config.id">
                    <Link :href="config.edit_url">{{ config.name }}</Link>
                    <small class="muted">#{{ config.id }} · {{ config.is_active ? 'Активен' : 'Отключён' }}</small>
                </li>
            </ul>
            <p v-else class="muted">Связанных кастомных конфигов пока нет.</p>
        </section>

        <SiteRoutingForm v-if="site_routing" :routing="site_routing" :cancel-href="index_url"
            @saved="router.visit(index_url)" />

        <Form v-else
            method="put"
            :submit-url="submit_url"
            :cancel-href="index_url"
            :initial-routing="routing"
            :outbound-options="outbound_options"
            :subscription-type-options="subscription_type_options"
            :target-tree="target_tree"
        />
    </section>
</template>

<style scoped>
.routing-usage {
    display: grid;
    gap: 0.5rem;
    padding: 0.85rem 1rem;
    border: 1px solid var(--border, #b8c7db);
    border-radius: 10px;
}

.routing-usage h2,
.routing-usage p,
.routing-usage ul {
    margin: 0;
}

.routing-usage ul {
    display: grid;
    gap: 0.4rem;
    padding: 0;
    list-style: none;
}

.routing-usage li {
    display: flex;
    align-items: baseline;
    flex-wrap: wrap;
    gap: 0.25rem 0.75rem;
}

.routing-usage a {
    overflow-wrap: anywhere;
}
</style>
