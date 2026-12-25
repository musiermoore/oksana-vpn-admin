<script setup>
import AppLayout from '../../Layouts/AppLayout.vue';
import SubscriptionTypeForm from './Form.vue';

defineOptions({ layout: AppLayout });

defineProps({
    catalog: { type: Array, default: () => [] },
    free_source_accounts: { type: Array, default: () => [] },
    default_response_headers: { type: Array, default: () => [] },
    incy_geodata_options: { type: Array, default: () => [] },
});
</script>

<template>
    <SubscriptionTypeForm :catalog="catalog" :free-source-accounts="free_source_accounts" :default-response-headers="default_response_headers" :incy-geodata-options="incy_geodata_options" />
</template>
