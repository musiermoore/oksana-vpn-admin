const sourceFields = ['xray_inbound_ids', 'proxy_ids', 'external_subscription_ids', 'external_subscription_config_ids'];
const ids = (source, field) => [...new Set((source[field] || []).map(Number))].sort((a, b) => a - b);

export const resolveProfileType = (source, initial = {}, editing = false) => {
    // Older custom profiles were published implicitly in legacy JSON subscriptions.
    // Retain their type; also retain the existing type on an unchanged source selection.
    if (editing && (initial.include_in_legacy || sourceFields.every((field) =>
        JSON.stringify(ids(source, field)) === JSON.stringify(ids(initial, field))))) {
        return initial.configuration_type || 'custom';
    }

    const [inbounds, proxies, feeds, configs] = sourceFields.map((field) => ids(source, field).length);
    if (inbounds + proxies + feeds + configs !== 1) return 'custom';
    return inbounds ? 'inbound' : proxies ? 'proxy' : feeds ? 'external_subscription' : 'custom';
};

export const editorSteps = (format, preserveSourceJson = false) => [
    { key: 'basic', label: 'Основное' },
    { key: 'source', label: 'Источники' },
    { key: 'format', label: 'Формат' },
    ...(format === 'json' && !preserveSourceJson ? [
        { key: 'routing', label: 'Роутинг' },
        { key: 'groups', label: 'Группы' },
    ] : []),
    { key: 'preview', label: 'Превью' },
];
