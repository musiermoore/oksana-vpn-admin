<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
import JsonSectionEditor from '../../Shared/JsonSectionEditor.vue';
import SiteRoutesSection from './SiteRoutesSection.vue';
import SourceCreateModal from './SourceCreateModal.vue';

defineOptions({ layout: AppLayout });

const props = defineProps({
    submit_url: String,
    method: { type: String, default: 'post' },
    config: Object,
    dns_settings: { type: Array, default: () => [] },
    geodata: { type: Array, default: () => [] },
    users: { type: Array, default: () => [] },
    targets: { type: Object, default: () => ({}) },
    create_dns_url: String,
    create_geodata_url: String,
    create_site_routing_url: String,
    site_routings: { type: Array, default: () => [] },
    groups: { type: Array, default: () => [] },
});

const initial = props.config || {};
const initialBase = initial.base_settings || {};
const transliteration = Object.fromEntries([...('абвгдеёжзийклмнопрстуфхцчшщъыьэюя')].map((letter, index) => [letter,
    ['a','b','v','g','d','e','yo','zh','z','i','y','k','l','m','n','o','p','r','s','t','u','f','kh','ts','ch','sh','sch','','y','','e','yu','ya'][index]]));
const slugify = (value) => String(value || '').trim().toLowerCase().replace(/[а-яё]/g, (letter) => transliteration[letter] ?? '').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
const form = useForm({
    configuration_type: initial.configuration_type || (props.method === 'put' ? 'custom' : ''),
    output_format: initial.output_format || 'json',
    preserve_source_json: Boolean(initial.preserve_source_json),
    protocols: initial.protocols || [],
    external_mode: initial.external_mode || 'per_node',
    name: initial.name || '', slug: initial.slug || slugify(initial.name), description: initial.description || '', subtitle: initial.subtitle || '',
    dns_settings_id: initial.dns_settings_id || '', geodata_id: initial.geodata_id || '', geodata_by_client: initial.geodata_by_client || { incy: null, happ: null, v2raytun: null, other: null },
    xray_inbound_ids: initial.xray_inbound_ids || [], external_subscription_config_ids: initial.external_subscription_config_ids || [], external_subscription_ids: initial.external_subscription_ids || [],
    proxy_ids: initial.proxy_ids || [], site_routing_ids: initial.site_routing_ids || [], user_ids: initial.user_ids || [],
    group_id: initial.group_id || '',
    is_active: initial.is_active ?? true, is_public: initial.is_public ?? true, is_free: initial.is_free ?? false, sort_order: initial.sort_order ?? 0,
});
const steps = [
    { key: 'basic', label: 'Основное' },
    { key: 'source', label: 'Тип и источник' },
    { key: 'format', label: 'Формат' },
    { key: 'routing', label: 'Роутинг' },
    { key: 'groups', label: 'Группы' },
    { key: 'preview', label: 'Превью' },
];
const activeStep = ref('basic');
const stepIndex = computed(() => steps.findIndex((step) => step.key === activeStep.value));
const typeOptions = [
    { value: 'inbound', label: 'Инбаунд', hint: 'Уже синхронизированный входящий узел сервера' },
    { value: 'custom', label: 'Кастомный конфиг', hint: 'Комбинация любых источников' },
    { value: 'proxy', label: 'Прокси', hint: 'Существующий прокси-узел' },
    { value: 'external_subscription', label: 'Внешняя подписка', hint: 'Все актуальные конфиги выбранной подписки' },
];
const sourceFields = { inbound: 'xray_inbound_ids', proxy: 'proxy_ids', external_subscription: 'external_subscription_ids' };
const jsonOptionsAvailable = computed(() => form.output_format === 'json' && !form.preserve_source_json);
const externalMode = computed(() => form.configuration_type === 'external_subscription' && form.output_format === 'json' && !form.preserve_source_json);
const canBalance = computed(() => Boolean(form.configuration_type) && jsonOptionsAvailable.value && (form.configuration_type !== 'external_subscription' || form.external_mode === 'combined'));
const sourceCreateType = ref(null);
const sourceMessage = ref('');
const handleSourceCreated = (item) => {
    sourceCreateType.value = null;
    sourceMessage.value = item.syncError || 'Источник добавлен';
    router.reload({ only: ['targets'], onSuccess: () => {
        if (form.configuration_type === 'custom') {
            toggle(sourceFields[item.type], item.id, true);
        } else if (form.configuration_type === item.type) {
            singleSource.value = item.id;
        }
    } });
};
const protocolNames = { vless: 'VLESS', vmess: 'VMess', trojan: 'Trojan', shadowsocks: 'Shadowsocks', wireguard: 'WireGuard', amneziawg: 'AmneziaWG', hysteria: 'Hysteria', hysteria2: 'Hysteria2', mtproto: 'MTProto', socks: 'SOCKS', http: 'HTTP' };
const protocolLabel = (protocol) => protocolNames[protocol] || String(protocol || 'Неизвестен');
const pluralRu = (count, words) => count + ' ' + words[new Intl.PluralRules('ru').select(count)];
const protocolsFor = (source) => (form.output_format === 'uri' && source.uri_protocols ? source.uri_protocols : source.protocols) || (source.protocol ? [source.protocol] : []);
const showProtocols = (source) => protocolsFor(source).map(protocolLabel).join(' / ') || 'Протокол не определён';
const matchesProtocols = (source) => !form.protocols.length || protocolsFor(source).some((protocol) => form.protocols.includes(protocol));
const matchesNodeProtocols = (source) => !form.protocols.length || (protocolsFor(source).length > 0 && protocolsFor(source).every((protocol) => form.protocols.includes(protocol)));
const protocolOptions = computed(() => [...new Set([
    ...(props.targets.servers || []).flatMap((server) => server.xray_inbounds.flatMap(protocolsFor)),
    ...(props.targets.proxies || []).flatMap(protocolsFor),
    ...(props.targets.external_subscriptions || []).flatMap(protocolsFor),
    ...form.protocols,
])].filter(Boolean).sort());
const toggleProtocol = (protocol) => { form.protocols = form.protocols.includes(protocol) ? form.protocols.filter((item) => item !== protocol) : [...form.protocols, protocol]; };
const selectedProtocols = computed(() => [...new Set([
    ...(props.targets.servers || []).flatMap((server) => server.xray_inbounds.filter((node) => checked('xray_inbound_ids', node.id)).flatMap(protocolsFor)),
    ...(props.targets.proxies || []).filter((proxy) => checked('proxy_ids', proxy.id)).flatMap(protocolsFor),
    ...(props.targets.external_subscriptions || []).flatMap((source) => checked('external_subscription_ids', source.id) ? protocolsFor(source) : (source.configs || []).filter((node) => checked('external_subscription_config_ids', node.id)).flatMap(protocolsFor)),
])].filter(Boolean));
const eligibleProtocols = computed(() => selectedProtocols.value.filter((protocol) => !form.protocols.length || form.protocols.includes(protocol)));
const sourceStatusFilter = ref('');
const statusMatch = (source) => !sourceStatusFilter.value || (sourceStatusFilter.value === 'active' ? source.active !== false && source.is_ready !== false : source.active === false || source.is_ready === false);
const sourceMatchesFilters = (source) => matchesProtocols(source) && statusMatch(source);
const selectFormat = (format) => {
    form.output_format = format;
    if (format === 'uri') { form.preserve_source_json = false; form.external_mode = 'per_node'; }
};
const selectExternalMode = (mode) => {
    if (mode === 'per_node' && groups.value.length && !window.confirm('Каждый узел станет отдельной конфигурацией. Группы балансировки не будут сохранены. Продолжить?')) return;
    form.external_mode = mode;
};
const chooseType = (type) => {
    if (form.configuration_type === type) return;
    if (props.method === 'put') return;
    form.configuration_type = type;
    Object.values(sourceFields).forEach((field) => { form[field] = []; });
    form.external_subscription_config_ids = [];
    form.preserve_source_json = false;
    form.external_mode = 'per_node';
    form.protocols = [];
    groups.value = [];
};
const singleSource = computed({
    get: () => form[sourceFields[form.configuration_type]]?.[0] ?? '',
    set: (value) => {
        const field = sourceFields[form.configuration_type];
        if (field) form[field] = value ? [Number(value)] : [];
    },
});
const singleSourceOptions = computed(() => {
    const targets = props.targets;
    const field = sourceFields[form.configuration_type];
    const include = (source) => sourceMatchesFilters(source) || checked(field, source.id);
    if (form.configuration_type === 'inbound') {
        return (targets.servers || []).flatMap((server) => server.xray_inbounds.filter(include).map((node) => ({ value: node.id, label: server.name + ' · ' + inboundLabel(node) })));
    }
    if (form.configuration_type === 'proxy') {
        return (targets.proxies || []).filter(include).map((proxy) => ({ value: proxy.id, label: (proxy.server?.name || 'Авто') + ' · ' + proxy.name + ' · ' + showProtocols(proxy) }));
    }
    return (targets.external_subscriptions || []).filter(include).map((source) => ({ value: source.id, label: source.name + ' · ' + pluralRu(source.configs?.length || 0, { one: 'узел', few: 'узла', many: 'узлов', other: 'узлов' }) + ' · ' + showProtocols(source) }));
});
const canChooseSource = computed(() => Boolean(form.configuration_type) && (form.configuration_type === 'custom'
    ? [form.xray_inbound_ids, form.proxy_ids, form.external_subscription_ids, form.external_subscription_config_ids].some((items) => items?.length)
    : singleSourceOptions.value.some((item) => item.value === singleSource.value)));
const previewReady = computed(() => canChooseSource.value && Boolean(form.name.trim()) && Boolean(form.slug.trim()));
const goToStep = (key) => { activeStep.value = key; };
const slugManuallyEdited = ref(Boolean(initial.slug && initial.slug !== slugify(initial.name)));
watch(() => form.name, (name) => {
    if (!slugManuallyEdited.value) {
        form.slug = slugify(name);
    }
});
const settings = ref({ domainStrategy: initialBase.routing?.domainStrategy || 'AsIs', loglevel: initialBase.log?.loglevel || 'warning' });
const baseSettingsJson = ref(JSON.stringify(initialBase, null, 2));
const baseSettingsError = ref('');
const groupSlug = (value) => `group-${slugify(value) || 'new-group'}`;
const groups = ref((initial.outbound_groups || []).map((group) => ({ ...group, xray_inbound_ids: group.xray_inbound_ids || [], external_subscription_config_ids: group.external_subscription_config_ids || [], external_subscription_ids: group.external_subscription_ids || [], proxy_ids: group.proxy_ids || [], _tagManuallyEdited: Boolean(group.tag && group.tag !== groupSlug(group.name)) })));
const expandedGroups = ref(new Set(groups.value.length ? [0] : []));
const groupMemberPickerIndex = ref(null);
const groupMemberSearch = ref('');
const groupMemberType = ref('all');
const groupMemberCountry = ref('');
const groupMemberExpandedServers = ref(new Set());
const groupMemberExpandedSubscriptions = ref(new Set());
const groupMemberSnapshot = ref(null);
const siteRoutings = ref([...props.site_routings]);
const updateSiteRouting = (routing) => {
    const index = siteRoutings.value.findIndex((item) => item.id === routing.id);
    if (index === -1) siteRoutings.value.unshift(routing);
    else siteRoutings.value[index] = routing;
};
const dnsOptions = ref([...props.dns_settings]);
const geodataOptions = ref([...props.geodata]);
const previewMode = ref('admin');
const previewClient = ref('other');
const previewUserId = ref(props.users[0]?.id || '');
const previewContent = ref(null);
const previewError = ref('');
const previewing = ref(false);
const previewExpanded = ref(true);
const previewVariant = ref('visual');
const previewCopied = ref(false);
const previewRefreshScheduled = ref(false);
let previewRefreshTimer = null;
let previewRevision = 0;
let previewRequest = 0;
const modal = ref(null);
const modalForm = ref({});
const modalError = ref('');
const editingDnsId = ref(null);
const hasUnsavedChanges = ref(false);
const localSearch = ref('');
const localCountry = ref('');
const proxySearch = ref('');
const proxyCountry = ref('');
const proxyStatus = ref('');
const subscriptionSearch = ref('');
const expandedServers = ref(new Set());
const expandedSubscriptions = ref(new Set());

const strategyOptions = [
    { value: 'roundRobin', label: 'По очереди' }, { value: 'leastPing', label: 'С наименьшим откликом' },
    { value: 'leastLoad', label: 'С наименьшей нагрузкой' }, { value: 'random', label: 'Случайно' },
];
const domainStrategyOptions = [
    { value: 'AsIs', label: 'AsIs — использовать домены без изменений' },
    { value: 'IPIfNonMatch', label: 'IPIfNonMatch — разрешать домен, если правила не совпали' },
    { value: 'IPOnDemand', label: 'IPOnDemand — разрешать домен при необходимости' },
];
const logLevelOptions = [
    { value: 'debug', label: 'Отладка' },
    { value: 'info', label: 'Информация' },
    { value: 'warning', label: 'Предупреждение' },
    { value: 'error', label: 'Ошибка' },
    { value: 'none', label: 'Отключено' },
];
const groupOptions = computed(() => (canBalance.value ? (form.configuration_type === 'external_subscription' && form.external_mode === 'combined' && !groups.value.length ? [{ tag: 'external-pool', name: 'Автоматическая группа' }] : groups.value) : []).map((group) => ({ value: group.tag, label: group.name || group.tag })));
const strategyLabel = (value) => strategyOptions.find((option) => option.value === value)?.label || value;

const ids = (field) => (form[field] || []).map(Number);
const checked = (field, id) => ids(field).includes(Number(id));
const toggle = (field, id, value) => { const current = ids(field); form[field] = value ? [...new Set([...current, Number(id)])] : current.filter((item) => item !== Number(id)); };
const normalized = (value) => String(value || '').toLocaleLowerCase();
const userSearch = ref('');
const visibleUsers = computed(() => {
    const query = normalized(userSearch.value).trim();

    return props.users.filter((user) => !query || normalized(`${user.full_name || ''} ${user.telegram_id || ''}`).includes(query));
});
const inboundLabel = (inbound) => [
    `Узел №${inbound.external_id}`,
    inbound.protocol,
    inbound.remark,
].map((value) => String(value || '').trim()).filter(Boolean).join(' · ');
const countryFlag = (value) => ({ Finland: '🇫🇮', Germany: '🇩🇪', Netherlands: '🇳🇱', Sweden: '🇸🇪', France: '🇫🇷', Poland: '🇵🇱', UnitedKingdom: '🇬🇧', 'United Kingdom': '🇬🇧' }[String(value)] || '');
const serverMatches = (server) => {
    const query = normalized(localSearch.value).trim();
    const countryMatches = !localCountry.value || server.name === localCountry.value;
    if (!countryMatches) return false;
    return (server.xray_inbounds || []).some((inbound) => (sourceMatchesFilters(inbound) || checked('xray_inbound_ids', inbound.id))
        && (!query || normalized(server.name).includes(query) || normalized(inboundLabel(inbound)).includes(query)));
};
const visibleServers = computed(() => (props.targets.servers || []).filter(serverMatches));
const visibleInbounds = (server) => {
    const query = normalized(localSearch.value).trim();
    return (server.xray_inbounds || []).filter((inbound) => (sourceMatchesFilters(inbound) || checked('xray_inbound_ids', inbound.id))
        && (!query || normalized(server.name).includes(query) || normalized(inboundLabel(inbound)).includes(query)));
};
const countries = computed(() => [...new Set((props.targets.servers || []).map((server) => server.name).filter(Boolean))]);
const serverState = (server) => {
    const total = visibleInbounds(server).length;
    const selected = visibleInbounds(server).filter((inbound) => checked('xray_inbound_ids', inbound.id)).length;
    return { total, selected, checked: total > 0 && selected === total, indeterminate: selected > 0 && selected < total };
};
const toggleServer = (server, value) => visibleInbounds(server).forEach((inbound) => toggle('xray_inbound_ids', inbound.id, value));
const selectVisibleInbounds = (value) => visibleServers.value.flatMap((server) => visibleInbounds(server)).forEach((inbound) => toggle('xray_inbound_ids', inbound.id, value));
const isServerExpanded = (id) => expandedServers.value.has(Number(id));
const toggleServerExpanded = (id) => {
    const next = new Set(expandedServers.value);
    next.has(Number(id)) ? next.delete(Number(id)) : next.add(Number(id));
    expandedServers.value = next;
};
const subscriptionMatches = (subscription) => {
    const query = normalized(subscriptionSearch.value).trim();
    if (!sourceMatchesFilters(subscription) && !checked('external_subscription_ids', subscription.id)) return false;
    if (!query) return true;
    return normalized(subscription.name).includes(query) || (subscription.configs || []).some((config) => normalized(config.name).includes(query));
};
const visibleSubscriptions = computed(() => (props.targets.external_subscriptions || []).filter(subscriptionMatches));
const visibleConfigs = (subscription) => {
    const query = normalized(subscriptionSearch.value).trim();
    return (subscription.configs || []).filter((config) => matchesNodeProtocols(config)
        && (!query || normalized(subscription.name).includes(query) || normalized(config.name).includes(query)));
};
const subscriptionSelectedCount = (subscription) => checked('external_subscription_ids', subscription.id) ? subscription.configs.length : 0;
const subscriptionState = (subscription) => {
    const total = (subscription.configs || []).length;
    const selected = subscriptionSelectedCount(subscription);
    return { total, selected, checked: total > 0 && selected === total, indeterminate: selected > 0 && selected < total };
};
const selectVisibleSubscriptions = (value) => visibleSubscriptions.value.forEach((subscription) => toggle('external_subscription_ids', subscription.id, value));
const isSubscriptionExpanded = (id) => expandedSubscriptions.value.has(Number(id));
const toggleSubscriptionExpanded = (id) => {
    const next = new Set(expandedSubscriptions.value);
    next.has(Number(id)) ? next.delete(Number(id)) : next.add(Number(id));
    expandedSubscriptions.value = next;
};
const proxyMatches = (proxy) => {
    const query = normalized(proxySearch.value).trim();
    const countryMatches = !proxyCountry.value || proxy.server?.name === proxyCountry.value;
    const statusMatches = !proxyStatus.value || (proxyStatus.value === 'available' ? proxy.is_ready : !proxy.is_ready);
    if (!countryMatches || !statusMatches || (!sourceMatchesFilters(proxy) && !checked('proxy_ids', proxy.id))) return false;
    return !query || normalized(`${proxy.server?.name || ''} ${proxy.name}`).includes(query);
};
const visibleProxies = computed(() => (props.targets.proxies || []).filter(proxyMatches));
const proxyCountries = computed(() => [...new Set((props.targets.proxies || []).map((proxy) => proxy.server?.name).filter(Boolean))]);
const selectVisibleProxies = (value) => visibleProxies.value.forEach((proxy) => toggle('proxy_ids', proxy.id, value));
const totalSourcesSelected = computed(() => ids('xray_inbound_ids').length + ids('external_subscription_ids').length + ids('proxy_ids').length);
const localSelectedCount = computed(() => ids('xray_inbound_ids').length);
const externalSelectedCount = computed(() => ids('external_subscription_ids').length);
const proxySelectedCount = computed(() => ids('proxy_ids').length);
const groupChecked = (group, field, id) => (group[field] || []).map(Number).includes(Number(id));
const toggleGroup = (group, field, id, value) => { const current = (group[field] || []).map(Number); group[field] = value ? [...new Set([...current, Number(id)])] : current.filter((item) => item !== Number(id)); };
const externalIds = (subscription) => (subscription.configs || []).map((item) => Number(item.id));
const subscriptionChecked = (subscription) => checked('external_subscription_ids', subscription.id);
const toggleSubscription = (subscription, value) => toggle('external_subscription_ids', subscription.id, value);
const availableServers = computed(() => (props.targets.servers || []).map((server) => ({ ...server, xray_inbounds: (server.xray_inbounds || []).filter((inbound) => checked('xray_inbound_ids', inbound.id)) })).filter((server) => server.xray_inbounds.length));
const availableSubscriptions = computed(() => (props.targets.external_subscriptions || []).filter((subscription) => checked('external_subscription_ids', subscription.id)));
const availableProxies = computed(() => (props.targets.proxies || []).filter((proxy) => checked('proxy_ids', proxy.id)));
const groupMemberCount = (group) => idsForGroup(group).length;
const idsForGroup = (group) => [...(group.xray_inbound_ids || []), ...(group.external_subscription_config_ids || []), ...(group.external_subscription_ids || []), ...(group.proxy_ids || [])].map(Number);
const groupSelectedInbounds = (group, server) => (server.xray_inbounds || []).filter((inbound) => groupChecked(group, 'xray_inbound_ids', inbound.id));
const groupSelectedConfigs = (group, subscription) => groupChecked(group, 'external_subscription_ids', subscription.id) ? (subscription.configs || []) : [];
const groupSelectedProxies = (group) => availableProxies.value.filter((proxy) => groupChecked(group, 'proxy_ids', proxy.id));
const groupInvalidMemberCount = (group) => [
    ...(group.xray_inbound_ids || []).filter((id) => !checked('xray_inbound_ids', id)),
    ...(group.external_subscription_config_ids || []).filter((id) => !checked('external_subscription_config_ids', id)),
    ...(group.external_subscription_ids || []).filter((id) => !checked('external_subscription_ids', id)),
    ...(group.proxy_ids || []).filter((id) => !checked('proxy_ids', id)),
].length;
const groupInvalidMemberWarning = (group) => {
    const count = groupInvalidMemberCount(group);
    const lastTwoDigits = count % 100;
    const lastDigit = count % 10;
    const noun = lastTwoDigits >= 11 && lastTwoDigits <= 14
        ? 'участников'
        : lastDigit === 1
            ? 'участник'
            : lastDigit >= 2 && lastDigit <= 4
                ? 'участника'
                : 'участников';
    const reference = count === 1 ? 'который больше не включён' : 'которых больше нет';

    return `В группе ${count} ${noun}, ${reference} в выбранных источниках. При сохранении они будут исключены из этой группы; сами источники останутся активными.`;
};
const isGroupExpanded = (index) => expandedGroups.value.has(index);
const toggleGroupExpanded = (index) => {
    const next = new Set(expandedGroups.value);
    next.has(index) ? next.delete(index) : next.add(index);
    expandedGroups.value = next;
};
const onGroupNameInput = (group) => { if (!group._tagManuallyEdited) group.tag = groupSlug(group.name); };
const fallbackCreatesCycle = (group, candidateTag) => {
    let tag = candidateTag;
    const visited = new Set();
    while (tag) {
        if (tag === group.tag) return true;
        if (visited.has(tag)) return true;
        visited.add(tag);
        tag = groups.value.find((item) => item.tag === tag)?.fallback_group_tag || '';
    }
    return false;
};
const fallbackOptions = (group) => [{ value: '', label: 'Резерв не выбран' }, ...groupOptions.value.filter((item) => item.value !== group.tag && !fallbackCreatesCycle(group, item.value))];
const fallbackChain = (group) => {
    const chain = [group.name || group.tag];
    let nextTag = group.fallback_group_tag;
    const visited = new Set();
    while (nextTag && !visited.has(nextTag)) {
        visited.add(nextTag);
        const next = groups.value.find((item) => item.tag === nextTag);
        if (!next) break;
        chain.push(next.name || next.tag);
        nextTag = next.fallback_group_tag;
    }
    return chain;
};
const addGroup = () => { groups.value.push({ name: `Group ${groups.value.length + 1}`, tag: groupSlug(`Group ${groups.value.length + 1}`), strategy: 'roundRobin', fallback_group_tag: '', xray_inbound_ids: [], external_subscription_config_ids: [], external_subscription_ids: [], proxy_ids: [], is_active: true, _tagManuallyEdited: false }); expandedGroups.value = new Set([...expandedGroups.value, groups.value.length - 1]); };
const duplicateGroup = (group, index) => { const copy = JSON.parse(JSON.stringify(group)); copy.name = `${group.name || 'Group'} copy`; copy.tag = groupSlug(copy.name); copy._tagManuallyEdited = false; copy.fallback_group_tag = ''; groups.value.splice(index + 1, 0, copy); expandedGroups.value = new Set([...expandedGroups.value, index + 1]); };
const removeGroup = (group, index) => {
    const dependentRoutes = siteRoutings.value.some((routing) => form.site_routing_ids.includes(routing.id)
        && routing.routing.rules.some((rule) => rule.balancerTag === group.tag));
    const dependentGroups = groups.value.some((item, itemIndex) => itemIndex !== index && item.fallback_group_tag === group.tag);
    const routeWarning = dependentRoutes ? ' Проверьте назначения в маршрутах, которые используют эту группу.' : '';
    const fallbackWarning = dependentGroups ? ' Ссылки на эту резервную группу будут очищены.' : '';
    if (!window.confirm(`Удалить группу исходящих подключений «${group.name || group.tag}»?${routeWarning}${fallbackWarning}`)) return;
    groups.value.forEach((item) => { if (item.fallback_group_tag === group.tag) item.fallback_group_tag = ''; });
    groups.value.splice(index, 1);
};
const openGroupMemberPicker = (index) => { groupMemberPickerIndex.value = index; groupMemberSnapshot.value = JSON.parse(JSON.stringify({ xray_inbound_ids: groups.value[index].xray_inbound_ids, external_subscription_config_ids: groups.value[index].external_subscription_config_ids, external_subscription_ids: groups.value[index].external_subscription_ids, proxy_ids: groups.value[index].proxy_ids })); groupMemberSearch.value = ''; groupMemberType.value = 'all'; groupMemberCountry.value = ''; };
const closeGroupMemberPicker = (save = false) => { if (!save && activeGroup.value && groupMemberSnapshot.value) Object.assign(activeGroup.value, groupMemberSnapshot.value); groupMemberSnapshot.value = null; groupMemberPickerIndex.value = null; };
const activeGroup = computed(() => groupMemberPickerIndex.value === null ? null : groups.value[groupMemberPickerIndex.value]);
const memberMatches = (value) => normalized(value).includes(normalized(groupMemberSearch.value).trim());
const memberServerMatches = (server) => (!groupMemberCountry.value || server.name === groupMemberCountry.value) && (memberMatches(server.name) || server.xray_inbounds.some((inbound) => memberMatches(inboundLabel(inbound))));
const memberVisibleServers = computed(() => !['subscription', 'proxy'].includes(groupMemberType.value) && availableServers.value.filter(memberServerMatches));
const memberVisibleSubscriptions = computed(() => groupMemberType.value !== 'local' && groupMemberType.value !== 'proxy' && availableSubscriptions.value.filter((subscription) => memberMatches(subscription.name) || subscription.configs.some((config) => memberMatches(config.name))));
const memberVisibleProxies = computed(() => groupMemberType.value !== 'local' && groupMemberType.value !== 'subscription' && availableProxies.value.filter((proxy) => (!groupMemberCountry.value || proxy.server?.name === groupMemberCountry.value) && memberMatches(`${proxy.server?.name || ''} ${proxy.name}`)));
const memberVisibleInbounds = (server) => memberMatches(server.name) ? server.xray_inbounds : server.xray_inbounds.filter((inbound) => memberMatches(inboundLabel(inbound)));
const memberVisibleConfigs = (subscription) => memberMatches(subscription.name) ? subscription.configs : subscription.configs.filter((config) => memberMatches(config.name));
const memberServerState = (server) => { const items = server.xray_inbounds; const selected = items.filter((inbound) => activeGroup.value && groupChecked(activeGroup.value, 'xray_inbound_ids', inbound.id)).length; return { total: items.length, selected, checked: items.length > 0 && selected === items.length, indeterminate: selected > 0 && selected < items.length }; };
const memberSubscriptionState = (subscription) => { const selected = activeGroup.value && groupChecked(activeGroup.value, 'external_subscription_ids', subscription.id); return { total: subscription.configs.length, selected: selected ? subscription.configs.length : 0, checked: selected, indeterminate: false }; };
const memberCountries = computed(() => [...new Set([...availableServers.value.map((server) => server.name), ...availableProxies.value.map((proxy) => proxy.server?.name)].filter(Boolean))]);
const isMemberServerExpanded = (id) => groupMemberExpandedServers.value.has(Number(id));
const toggleMemberServerExpanded = (id) => { const next = new Set(groupMemberExpandedServers.value); next.has(Number(id)) ? next.delete(Number(id)) : next.add(Number(id)); groupMemberExpandedServers.value = next; };
const isMemberSubscriptionExpanded = (id) => groupMemberExpandedSubscriptions.value.has(Number(id));
const toggleMemberSubscriptionExpanded = (id) => { const next = new Set(groupMemberExpandedSubscriptions.value); next.has(Number(id)) ? next.delete(Number(id)) : next.add(Number(id)); groupMemberExpandedSubscriptions.value = next; };
const toggleAllGroupMembers = (field, members, value) => members.forEach((member) => activeGroup.value && toggleGroup(activeGroup.value, field, member.id, value));
const toggleMemberServer = (server, value) => server.xray_inbounds.forEach((inbound) => activeGroup.value && toggleGroup(activeGroup.value, 'xray_inbound_ids', inbound.id, value));
const toggleMemberSubscription = (subscription, value) => activeGroup.value && toggleGroup(activeGroup.value, 'external_subscription_ids', subscription.id, value);
const buildGroups = () => groups.value.map(({ _tagManuallyEdited, _menuOpen, ...group }, index) => ({ ...group, xray_inbound_ids: group.xray_inbound_ids.filter((id) => checked('xray_inbound_ids', id)), external_subscription_config_ids: (group.external_subscription_config_ids || []).filter((id) => checked('external_subscription_config_ids', id)), external_subscription_ids: (group.external_subscription_ids || []).filter((id) => checked('external_subscription_ids', id)), proxy_ids: group.proxy_ids.filter((id) => checked('proxy_ids', id)), sort_order: index }));
watch([() => form.data(), settings, baseSettingsJson, groups], () => { hasUnsavedChanges.value = true; }, { deep: true });
watch([() => form.data(), settings, baseSettingsJson, groups, siteRoutings, previewMode, previewClient, previewUserId], () => {
    previewRevision += 1;
    previewContent.value = null;
    previewError.value = '';
    if (previewRefreshTimer) window.clearTimeout(previewRefreshTimer);
    previewRefreshScheduled.value = false;
    if (!previewReady.value) return;
    previewRefreshScheduled.value = true;
    previewRefreshTimer = window.setTimeout(async () => {
        previewRefreshScheduled.value = false;
        await preview();
    }, 850);
}, { deep: true, immediate: true });
watch(baseSettingsJson, (value) => {
    try {
        const parsed = JSON.parse(value || '{}');
        if (parsed && !Array.isArray(parsed) && typeof parsed === 'object') {
            settings.value = {
                domainStrategy: parsed.routing?.domainStrategy || settings.value.domainStrategy,
                loglevel: parsed.log?.loglevel || settings.value.loglevel,
            };
        }
    } catch {
        // Keep the in-progress JSON text until it becomes valid again.
    }
});
const cancelEditing = () => { if (!hasUnsavedChanges.value || window.confirm('Отменить несохранённые изменения?')) window.location.href = '/xray-custom-configs'; };

const parseBaseSettings = () => {
    try {
        const parsed = JSON.parse(baseSettingsJson.value || '{}');
        if (!parsed || Array.isArray(parsed) || typeof parsed !== 'object') {
            throw new Error('Основные настройки должны быть JSON-объектом.');
        }
        baseSettingsError.value = '';
        return parsed;
    } catch (error) {
        baseSettingsError.value = error.message || 'Основные настройки должны быть корректным JSON.';
        return null;
    }
};
const buildBaseSettings = () => {
    if (!jsonOptionsAvailable.value) return {};
    const base = parseBaseSettings();
    if (base === null) return null;
    return { ...base, log: { ...(base.log || {}), loglevel: settings.value.loglevel }, routing: { ...(base.routing || {}), domainStrategy: settings.value.domainStrategy } };
};
const sectionJson = (value) => JSON.stringify(value, null, 2);
const parseSection = (value, fallback, onValue) => {
    try {
        const parsed = JSON.parse(value);
        onValue(parsed);
    } catch {
        onValue(fallback);
    }
};
const groupsJson = computed({
    get: () => sectionJson(buildGroups().map(({ xray_inbound_ids, external_subscription_config_ids, external_subscription_ids, proxy_ids, sort_order, ...group }) => group)),
    set: (value) => parseSection(value, buildGroups(), (parsed) => {
        if (Array.isArray(parsed)) groups.value = parsed.map((group, index) => {
            const existing = groups.value.find((item) => item.tag === group.tag) || groups.value[index] || {};
            const { xray_inbound_ids, external_subscription_config_ids, external_subscription_ids, proxy_ids, sort_order, ...xrayGroup } = group;

            return {
                ...xrayGroup,
                name: xrayGroup.name || `Group ${index + 1}`,
                tag: xrayGroup.tag || groupSlug(xrayGroup.name),
                strategy: xrayGroup.strategy || 'roundRobin',
                fallback_group_tag: xrayGroup.fallback_group_tag || '',
                xray_inbound_ids: existing.xray_inbound_ids || [],
                external_subscription_config_ids: existing.external_subscription_config_ids || [],
                external_subscription_ids: existing.external_subscription_ids || [],
                proxy_ids: existing.proxy_ids || [],
                _tagManuallyEdited: true,
                _menuOpen: false,
            };
        });
    }),
});
const resourcesJson = computed({
    get: () => sectionJson({ dns_settings_id: form.dns_settings_id || null, geodata_id: form.geodata_id || null, geodata_by_client: form.geodata_by_client }),
    set: (value) => parseSection(value, { dns_settings_id: form.dns_settings_id || null, geodata_id: form.geodata_id || null, geodata_by_client: form.geodata_by_client }, (parsed) => {
        if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
            form.dns_settings_id = parsed.dns_settings_id || null;
            form.geodata_id = parsed.geodata_id || null;
            form.geodata_by_client = { ...form.geodata_by_client, ...(parsed.geodata_by_client || {}) };
        }
    }),
});
const requestPayload = (baseSettings = buildBaseSettings()) => ({
    group_id: form.group_id || null,
    is_active: Boolean(form.is_active),
    is_public: Boolean(form.is_public),
    is_free: Boolean(form.is_free),
    user_ids: ids('user_ids'),
    external_subscription_config_ids: form.external_subscription_ids.length > 0 ? [] : ids('external_subscription_config_ids'),
    dns_settings_id: jsonOptionsAvailable.value ? form.dns_settings_id || null : null,
    geodata_id: jsonOptionsAvailable.value ? form.geodata_id || null : null,
    geodata_by_client: jsonOptionsAvailable.value ? Object.fromEntries(Object.entries(form.geodata_by_client || {}).map(([key, id]) => [key, id || null])) : {},
    site_routing_ids: jsonOptionsAvailable.value ? ids('site_routing_ids') : [],
    preserve_source_json: form.output_format === 'json' && form.configuration_type === 'external_subscription' && form.preserve_source_json,
    base_settings_json: JSON.stringify(baseSettings || {}),
    external_mode: externalMode.value ? form.external_mode : 'per_node',
    outbound_groups_json: JSON.stringify(canBalance.value ? buildGroups() : []),
});
const deleteProfile = () => {
    if (!props.config?.id || !window.confirm('Удалить этот профиль? Исходные узлы и общие правила останутся.')) return;
    router.delete(props.config.links?.destroy || '/xray-custom-configs/' + props.config.id, {
        onError: (errors) => { form.setError('configuration', errors.configuration || 'Не удалось удалить конфигурацию.'); },
    });
};
const submit = () => {
    if (!canChooseSource.value) { goToStep('source'); return; }
    const baseSettings = buildBaseSettings();
    if (baseSettings === null) { goToStep('routing'); return; }
    if (!jsonOptionsAvailable.value && props.method === 'put' && (props.config?.output_format === 'json' || !props.config?.output_format)
        && !props.config?.preserve_source_json && !window.confirm('В выбранном режиме собственный роутинг, DNS и балансировка не сохраняются. Продолжить?')) return;
    const request = form.transform((data) => ({ ...data, ...requestPayload(baseSettings) }));
    const options = { preserveScroll: true, onSuccess: () => { hasUnsavedChanges.value = false; } };
    props.method === 'put' ? request.put(props.submit_url, options) : request.post(props.submit_url, options);
};
const preview = async () => {
    if (previewRefreshTimer) window.clearTimeout(previewRefreshTimer);
    previewRefreshScheduled.value = false;
    const baseSettings = buildBaseSettings();
    if (baseSettings === null || !previewReady.value) return;
    const revision = previewRevision;
    const requestId = ++previewRequest;
    previewContent.value = null;
    previewing.value = true;
    previewError.value = '';
    try {
        const url = props.method === 'put' ? props.submit_url + '/preview-draft' : '/xray-custom-configs/preview';
        const response = await fetch(url + '?app=' + encodeURIComponent(previewClient.value), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '', Accept: 'application/json' },
            body: JSON.stringify({
                ...form.data(),
                ...requestPayload(baseSettings),
                preview_mode: previewMode.value,
                user_id: previewMode.value === 'user' ? Number(previewUserId.value) : undefined,
            }),
        });
        const payload = await response.json();
        if (revision !== previewRevision || requestId !== previewRequest) return;
        if (!response.ok) {
            previewError.value = Object.values(payload.errors || {}).flat().join(' · ') || payload.message || 'Не удалось построить предпросмотр.';
            return;
        }
        previewContent.value = payload;
    } catch {
        if (revision === previewRevision && requestId === previewRequest) previewError.value = 'Не удалось построить предпросмотр.';
    } finally {
        if (requestId === previewRequest) previewing.value = false;
    }
};
const previewJson = computed(() => previewContent.value
    ? (previewContent.value.format === 'uri' ? previewContent.value.content || 'Нет доступных URI' : JSON.stringify(previewContent.value.content, null, 2))
    : '');
const previewFormatLabel = computed(() => form.output_format === 'uri' ? 'URI' : 'JSON');
const copyPreview = async () => {
    if (!previewJson.value) return;
    await navigator.clipboard.writeText(previewJson.value);
    previewCopied.value = true;
    window.setTimeout(() => { previewCopied.value = false; }, 1800);
};
onBeforeUnmount(() => {
    if (previewRefreshTimer) {
        window.clearTimeout(previewRefreshTimer);
    }
});
const openResourceModal = (type, resource = null) => {
    modal.value = type;
    modalError.value = '';
    editingDnsId.value = type === 'dns' ? resource?.id || null : null;
    modalForm.value = type === 'dns'
        ? { name: resource?.name || '', description: resource?.description || '', servers: resource ? JSON.stringify(resource.servers || [], null, 2) : '', query_strategy: resource?.query_strategy || 'UseIPv4', enable_parallel_query: resource?.enable_parallel_query || false, is_default: resource?.is_default || false }
        : { name: '', description: '', geoip_url: '', geosite_url: '' };
};
const closeResourceModal = () => { modal.value = null; };
const parseDnsServers = (value) => {
    const input = value.trim();
    if (!input) return [];

    try {
        const parsed = JSON.parse(input);
        if (!Array.isArray(parsed)) throw new Error('DNS servers must be a JSON array.');
        return parsed;
    } catch (error) {
        if (input.startsWith('[') || input.startsWith('{')) throw error;
        return input.split(',').map((item) => item.trim()).filter(Boolean);
    }
};
const saveResource = async () => {
    const dns = modal.value === 'dns';
    let body = { ...modalForm.value };
    if (dns) {
        try {
            body.servers = parseDnsServers(modalForm.value.servers);
        } catch (error) {
            modalError.value = error.message || 'DNS-серверы должны быть JSON-массивом.';
            return;
        }
    }
    const url = dns && editingDnsId.value ? dnsOptions.value.find((item) => item.id === editingDnsId.value)?.update_url : dns ? props.create_dns_url : props.create_geodata_url;
    const response = await fetch(url, { method: dns && editingDnsId.value ? 'PUT' : 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '', Accept: 'application/json' }, body: JSON.stringify(body) });
    const payload = await response.json();
    if (!response.ok) { modalError.value = payload.message || 'Не удалось сохранить настройку.'; return; }
    if (dns) {
        const index = dnsOptions.value.findIndex((item) => item.id === payload.resource.id);
        if (index === -1) dnsOptions.value.unshift(payload.resource); else dnsOptions.value[index] = payload.resource;
        form.dns_settings_id = payload.resource.id;
    } else { geodataOptions.value.unshift(payload.resource); form.geodata_id = payload.resource.id; }
    closeResourceModal();
};
</script>

<template>
    <Head :title="props.method === 'put' ? 'Редактирование конфигурации Xray' : 'Создание конфигурации Xray'" />
    <div class="configuration-workspace">
    <section class="page-card stack xray-config-form">
        <div class="page-header"><div><h1>{{ props.method === 'put' ? 'Редактирование конфигурации Xray' : 'Создание конфигурации Xray' }}</h1></div></div>
        <form class="grid grid--two" novalidate @submit.prevent="submit">
            <div class="configuration-steps">
                <button v-for="(step, index) in steps" :key="step.key" type="button" class="configuration-step"
                    :class="{ 'is-current': activeStep === step.key }" :aria-current="activeStep === step.key ? 'step' : undefined"
                    @click="goToStep(step.key)">
                    <span>{{ index + 1 }}</span>{{ step.label }}
                </button>
            </div>
            <div v-if="Object.keys(form.errors).length" class="configuration-errors" role="alert">
                <strong>Проверьте настройки</strong>
                <div v-for="(error, field) in form.errors" :key="field">{{ error }}</div>
            </div>
            <div v-show="activeStep === 'basic'" class="configuration-panel">
            <div class="form-section">
                <h2>Основная информация</h2>
                <div class="grid grid--two">
                    <label class="field"><span>Название конфигурации</span><AppInput v-model="form.name" required /></label>
                    <label class="field"><span>Подпись в клиенте</span><AppInput v-model="form.subtitle" placeholder="Например: Только мессенджеры через VPN" /></label>
                    <label class="field"><span>Короткое имя</span><AppInput v-model="form.slug" required @input="slugManuallyEdited = true" /><small>Создаётся автоматически на основе названия.</small></label>
                    <label class="field"><span>Порядок конфигурации</span><AppInput v-model="form.sort_order" type="number" min="0" /></label>
                    <label class="field basic-description"><span>Описание</span><AppTextarea v-model="form.description" rows="3" /></label>
                    <label class="field basic-status"><span>Статус</span><AppCheckbox v-model="form.is_active" enabled-label="Активна" disabled-label="Отключена" /></label>
                    <label class="field basic-status"><span>Доступна всем<AppHelpTip text="Если выключить, конфигурация будет доступна только выбранным пользователям из списка ниже." /></span><AppCheckbox v-model="form.is_public" enabled-label="Все пользователи" disabled-label="Только выбранные" /></label>
                    <label class="field basic-status"><span>Бесплатная<AppHelpTip text="В новых типах подписок такая конфигурация может выдаваться пользователям без активного доступа через персональную ссылку. Для закрытой конфигурации также требуется назначение пользователю." /></span><AppCheckbox v-model="form.is_free" enabled-label="Доступна без доступа" disabled-label="Требует активного доступа" /></label>
                </div>
            </div>
            <div v-if="!form.is_public" class="source-section user-assignment-section">
                <div class="source-section__header">
                    <div><h2>Назначенные пользователи</h2><p>Закрытая конфигурация появится только в подписках выбранных пользователей.</p></div>
                    <strong>{{ ids('user_ids').length }} выбрано</strong>
                </div>
                <AppInput v-model="userSearch" placeholder="Найти пользователя по имени или ID в Telegram" />
                <div class="user-assignment-list">
                    <label v-for="user in visibleUsers" :key="user.id" class="user-assignment-row">
                        <input type="checkbox" :checked="checked('user_ids', user.id)" @change="toggle('user_ids', user.id, $event.target.checked)">
                    <span><strong>{{ user.full_name || user.telegram_id }}</strong><small>ID в Telegram: {{ user.telegram_id || '—' }}</small></span>
                    </label>
                    <p v-if="visibleUsers.length === 0" class="source-empty">Нет пользователей, подходящих под поиск.</p>
                </div>
                <small v-if="form.errors.user_ids" class="field-error">{{ form.errors.user_ids }}</small>
            </div>
            </div>
            <div v-show="activeStep === 'source'" class="configuration-panel">
                <div class="form-section">
                    <h2>Тип конфигурации</h2>
                    <div class="configuration-types">
                        <button v-for="type in typeOptions" :key="type.value" type="button" class="configuration-type"
                            :class="{ 'is-current': form.configuration_type === type.value }"
                            :aria-pressed="form.configuration_type === type.value" :disabled="props.method === 'put' && form.configuration_type !== type.value"
                            @click="chooseType(type.value)">
                            <strong>{{ type.label }}</strong><small>{{ type.hint }}</small>
                        </button>
                    </div>
                    <div v-if="form.configuration_type" class="source-filters">
                        <label class="field"><span>Активность источников</span><AppSelect v-model="sourceStatusFilter" placeholder="Все источники" :options="[{ value: '', label: 'Все источники' }, { value: 'active', label: 'Активные' }, { value: 'inactive', label: 'Неактивные' }]" /></label>
                        <div class="field"><span>Протоколы выдачи</span><div class="protocol-filters">
                            <button type="button" class="protocol-chip" :class="{ 'is-selected': !form.protocols.length }" @click="form.protocols = []">Все</button>
                            <button v-for="protocol in protocolOptions" :key="protocol" type="button" class="protocol-chip" :class="{ 'is-selected': form.protocols.includes(protocol) }" :aria-pressed="form.protocols.includes(protocol)" @click="toggleProtocol(protocol)">{{ protocolLabel(protocol) }}</button>
                        </div><small>Выбранные протоколы ограничивают фактическую выдачу при обновлении внешней подписки. Смешанный JSON-узел включается только при совпадении всех его протоколов.</small></div>
                        <p v-if="selectedProtocols.length > 1" class="protocol-warning"><strong>Выбраны источники с несколькими протоколами:</strong> {{ selectedProtocols.map(protocolLabel).join(' · ') }}. {{ eligibleProtocols.length === 1 ? 'Фильтр разрешает только ' + protocolLabel(eligibleProtocols[0]) + '; фактический результат ниже.' : 'Проверьте итоговый набор в превью.' }}</p>
                        <p v-if="selectedProtocols.length && !eligibleProtocols.length" class="protocol-warning">Выбранные источники не соответствуют фильтру протоколов.</p>
                    </div>
                    <label v-if="form.configuration_type && form.configuration_type !== 'custom'" class="field">
                        <span>Существующий источник</span>
                        <AppSelect v-model="singleSource" :options="singleSourceOptions" filter placeholder="Выберите источник" />
                        <small v-if="singleSource && !singleSourceOptions.some((source) => source.value === singleSource)">Источник недоступен. Выберите другой.</small>
                    </label>
                    <div v-if="form.configuration_type === 'proxy' || form.configuration_type === 'external_subscription'" class="resource-actions source-create-actions">
                        <AppButton variant="secondary" type="button" @click="sourceCreateType = form.configuration_type">Новый источник</AppButton>
                        <AppButton variant="secondary" type="button" @click="router.reload({ only: ['targets'] })">Обновить список</AppButton>
                    </div>
                    <small v-if="sourceMessage">{{ sourceMessage }}</small>
                </div>
            <div v-if="form.configuration_type === 'custom'" class="source-section">
                <div class="source-section__header"><div><h2>Источники</h2><p>Выберите источники исходящих подключений для этой конфигурации.</p></div><strong>{{ totalSourcesSelected }} выбрано</strong></div>
                <div class="source-picker">
                    <div class="source-picker__header"><h3>Локальные серверы и входящие узлы</h3><strong>{{ localSelectedCount }} выбрано</strong></div>
                    <div class="source-toolbar"><AppInput v-model="localSearch" placeholder="Поиск серверов или входящих узлов…" /><AppSelect v-model="localCountry" :options="countries.map((country) => ({ value: country, label: country }))" placeholder="Страна" /></div>
                    <div class="source-actions"><label class="field-row"><input type="checkbox" :checked="visibleServers.length > 0 && visibleServers.every((server) => visibleInbounds(server).length > 0 && visibleInbounds(server).every((inbound) => checked('xray_inbound_ids', inbound.id)))" @change="selectVisibleInbounds($event.target.checked)"> Выбрать все видимые</label><button type="button" class="picker-text-button" @click="selectVisibleInbounds(false)">Снять выделение</button></div>
                    <div class="source-list">
                        <div v-for="server in visibleServers" :key="server.id" class="source-group">
                            <div class="source-parent-row">
                                <input type="checkbox" :checked="serverState(server).checked" :indeterminate="serverState(server).indeterminate" @change="toggleServer(server, $event.target.checked)">
                                <button type="button" class="source-expand" :aria-expanded="isServerExpanded(server.id)" @click="toggleServerExpanded(server.id)"><span>{{ countryFlag(server.name) }} {{ server.name }}</span><span class="source-count">{{ serverState(server).selected }} / {{ serverState(server).total }} выбрано</span><span class="source-chevron">{{ isServerExpanded(server.id) ? '⌄' : '›' }}</span></button>
                            </div>
                            <div v-if="isServerExpanded(server.id)" class="source-children"><label v-for="inbound in visibleInbounds(server)" :key="inbound.id" class="source-child-row"><input type="checkbox" :checked="checked('xray_inbound_ids', inbound.id)" @change="toggle('xray_inbound_ids', inbound.id, $event.target.checked)"><span>{{ inboundLabel(inbound) }}</span></label></div>
                        </div>
                        <p v-if="visibleServers.length === 0" class="source-empty">Не найдено подходящих серверов или входящих узлов.</p>
                    </div>
                </div>
                <div class="source-picker">
                    <div class="source-picker__header"><h3>Внешние подписки</h3><AppButton variant="secondary" type="button" @click="sourceCreateType = 'external_subscription'">+ Добавить</AppButton><strong>{{ externalSelectedCount }} выбрано</strong></div>
                    <div class="source-toolbar source-toolbar--single"><AppInput v-model="subscriptionSearch" placeholder="Поиск подписок…" /></div>
                    <div class="source-actions"><label class="field-row"><input type="checkbox" :checked="visibleSubscriptions.length > 0 && visibleSubscriptions.every((subscription) => subscriptionChecked(subscription))" @change="selectVisibleSubscriptions($event.target.checked)"> Выбрать все видимые</label><button type="button" class="picker-text-button" @click="selectVisibleSubscriptions(false)">Снять выделение</button></div>
                    <div class="source-list">
                        <div v-for="subscription in visibleSubscriptions" :key="subscription.id" class="source-group">
                            <div class="source-parent-row">
                                <input type="checkbox" :checked="subscriptionState(subscription).checked" :indeterminate="subscriptionState(subscription).indeterminate" @change="toggleSubscription(subscription, $event.target.checked)">
                                <button type="button" class="source-expand" :aria-expanded="isSubscriptionExpanded(subscription.id)" @click="toggleSubscriptionExpanded(subscription.id)"><span>{{ subscription.name }} <small>{{ showProtocols(subscription) }}</small></span><span class="source-count">{{ subscriptionState(subscription).selected }} / {{ subscriptionState(subscription).total }} конфигураций выбрано</span><span class="source-chevron">{{ isSubscriptionExpanded(subscription.id) ? '⌄' : '›' }}</span></button>
                            </div>
                            <div v-if="isSubscriptionExpanded(subscription.id)" class="source-children"><span v-for="config in visibleConfigs(subscription)" :key="config.id" class="source-child-row">{{ config.name }} · {{ showProtocols(config) }}</span></div>
                        </div>
                        <p v-if="visibleSubscriptions.length === 0" class="source-empty">Не найдено подходящих подписок.</p>
                    </div>
                </div>
                <div class="source-picker">
                    <div class="source-picker__header"><h3>Прокси-узлы</h3><AppButton variant="secondary" type="button" @click="sourceCreateType = 'proxy'">+ Добавить</AppButton><strong>{{ proxySelectedCount }} выбрано</strong></div>
                    <div class="source-toolbar source-toolbar--triple"><AppInput v-model="proxySearch" placeholder="Поиск прокси-узлов…" /><AppSelect v-model="proxyCountry" :options="proxyCountries.map((country) => ({ value: country, label: country }))" placeholder="Страна" /><AppSelect v-model="proxyStatus" :options="[{ value: 'available', label: 'Доступен' }, { value: 'unavailable', label: 'Недоступен' }]" placeholder="Состояние" /></div>
                    <div class="source-actions"><label class="field-row"><input type="checkbox" :checked="visibleProxies.length > 0 && visibleProxies.every((proxy) => checked('proxy_ids', proxy.id))" @change="selectVisibleProxies($event.target.checked)"> Выбрать все видимые</label><button type="button" class="picker-text-button" @click="selectVisibleProxies(false)">Снять выделение</button></div>
                    <div class="source-list source-list--flat"><label v-for="proxy in visibleProxies" :key="proxy.id" class="source-child-row"><input type="checkbox" :checked="checked('proxy_ids', proxy.id)" @change="toggle('proxy_ids', proxy.id, $event.target.checked)"><span>{{ countryFlag(proxy.server?.name) }} {{ proxy.server?.name || 'Авто' }} · {{ proxy.name }} · {{ showProtocols(proxy) }}<small>{{ proxy.is_ready ? 'Доступен' : 'Недоступен' }}</small></span></label><p v-if="visibleProxies.length === 0" class="source-empty">Нет прокси-узлов по заданным условиям.</p></div>
                </div>
            </div>
            </div>
            <div v-show="activeStep === 'format'" class="configuration-panel">
                <div class="form-section">
                    <h2>Формат выдачи</h2>
                    <div class="configuration-types configuration-types--two">
                        <button type="button" class="configuration-type" :class="{ 'is-current': form.output_format === 'json' }" :aria-pressed="form.output_format === 'json'" @click="selectFormat('json')">
                            <strong>Xray JSON</strong><small>Роутинг, DNS, геоданные, балансировка и группы.</small>
                        </button>
                        <button type="button" class="configuration-type" :class="{ 'is-current': form.output_format === 'uri' }" :aria-pressed="form.output_format === 'uri'" @click="selectFormat('uri')">
                            <strong>URI / Base64</strong><small>Стандартные ссылки; произвольные правила Xray не передаются.</small>
                        </button>
                    </div>
                    <label v-if="form.output_format === 'json' && form.configuration_type === 'external_subscription'" class="field-row">
                        <input v-model="form.preserve_source_json" type="checkbox" @change="form.preserve_source_json && (form.external_mode = 'per_node')">
                        Использовать роутинг и настройки исходного JSON
                    </label>
                    <div v-if="form.configuration_type === 'external_subscription'" class="field external-mode">
                        <span>Как выдавать внешнюю подписку</span>
                        <label class="field-row"><input type="radio" :checked="form.external_mode === 'per_node'" @change="selectExternalMode('per_node')"> Отдельная конфигурация на каждый узел</label>
                        <small>Одинаковые правила применяются к каждому актуальному конфигу при получении подписки.</small>
                        <label class="field-row"><input type="radio" :checked="form.external_mode === 'combined'" :disabled="!externalMode" @change="selectExternalMode('combined')"> Объединить в один профиль</label>
                        <small>Все совместимые узлы объединяются в группу балансировки. Доступно для JSON с собственными правилами.</small>
                    </div>
                    <small v-if="!jsonOptionsAvailable">Собственные настройки роутинга и балансировки в этом режиме не применяются.</small>
                    <small>Для URI из импортированного JSON передаётся только совместимая ссылка узла, без исходной маршрутизации и балансировки.</small>
                    <small>Формат должен совпадать с форматом подписки, в которую будет добавлена конфигурация.</small>
                </div>
            </div>
            <div v-show="activeStep === 'routing'" class="configuration-panel">
                <p v-if="!jsonOptionsAvailable" class="configuration-note">{{ form.output_format === 'uri' ? 'URI не поддерживает произвольные настройки DNS и маршрутизации.' : 'Используются правила и настройки импортированного JSON; для URI-узлов — стандартные настройки.' }}</p>
                <template v-if="jsonOptionsAvailable">
            <JsonSectionEditor v-model="resourcesJson" title="Ресурсы" description="Выберите DNS и геоданные для этой конфигурации." :json-editable="false">
                <div class="grid grid--two">
                    <div class="field resource-field"><span>Настройки DNS</span><AppSelect v-model="form.dns_settings_id" :options="dnsOptions.map((item) => ({ value: item.id, label: item.name }))" placeholder="Выберите настройки DNS" /><div class="resource-actions"><AppButton class="resource-action" variant="secondary" type="button" @click="openResourceModal('dns')">+ Создать настройки DNS</AppButton><AppButton v-if="dnsOptions.find((item) => item.id === Number(form.dns_settings_id))" class="resource-action" variant="secondary" type="button" @click="openResourceModal('dns', dnsOptions.find((item) => item.id === Number(form.dns_settings_id)))">Изменить выбранные настройки DNS</AppButton></div></div>
                    <div class="field resource-field"><span>Резервные геоданные</span><AppSelect v-model="form.geodata_id" :options="geodataOptions.map((item) => ({ value: item.id, label: item.name }))" placeholder="Выберите источник геоданных" /><AppButton class="resource-action" variant="secondary" type="button" @click="openResourceModal('geodata')">+ Создать источник</AppButton></div>
                </div>
                <div class="client-geodata-grid">
                    <label v-for="client in [{ key: 'incy', label: 'Incy' }, { key: 'happ', label: 'Happ' }, { key: 'v2raytun', label: 'V2RayTun' }, { key: 'other', label: 'Другое' }]" :key="client.key" class="field"><span>{{ client.label }}</span><AppSelect v-model="form.geodata_by_client[client.key]" :options="geodataOptions.map((item) => ({ value: item.id, label: item.name }))" placeholder="Без отдельного выбора" /></label>
                </div>
                <small class="form-hint">Если отдельный источник не выбран, используется резервный. Названия геоданных могут быть любыми.</small>
            </JsonSectionEditor>
            <JsonSectionEditor v-model="baseSettingsJson" title="Основные настройки" description="Основные настройки профиля Xray: маршрутизация, журналирование, policy и observatory.">
                <div class="grid grid--two">
                    <label class="field"><span>Стратегия доменов</span><AppSelect v-model="settings.domainStrategy" :options="domainStrategyOptions" /></label>
                    <label class="field"><span>Уровень журнала</span><AppSelect v-model="settings.loglevel" :options="logLevelOptions" /></label>
                </div>
                <small v-if="baseSettingsError" class="form-error">{{ baseSettingsError }}</small>
            </JsonSectionEditor>
            <SiteRoutesSection v-model="form.site_routing_ids" :routings="siteRoutings"
                :create-url="props.create_site_routing_url"
                :groups="groupOptions"
                :error="form.errors.site_routing_ids || form.errors['site_routing_ids.0']"
                @saved="updateSiteRouting" />
                </template>
            </div>
            <div v-show="activeStep === 'groups'" class="configuration-panel">
                <div class="form-section">
                    <h2>Группа в клиенте</h2>
                    <p>Группа отображения профиля, не группа каскада HAProxy.</p>
                    <label class="field"><span>Группа конфигураций</span><AppSelect v-model="form.group_id" placeholder="Без группы" :options="[{ value: '', label: 'Без группы' }, ...props.groups.map((group) => ({ value: group.id, label: group.name }))]" /></label>
                    <div class="resource-actions"><AppButton variant="secondary" target="_blank" href="/config-groups">Управление группами</AppButton><AppButton variant="secondary" type="button" @click="router.reload({ only: ['groups'] })">Обновить список</AppButton></div>
                    <small v-if="form.output_format === 'uri'">URI-ссылки не передают отдельное поле группы; оно используется в каталоге и JSON-предпросмотре.</small>
                </div>
                <template v-if="canBalance">
            <JsonSectionEditor v-model="groupsJson" title="Группы исходящих подключений" description="Объединяйте серверы, подписки и proxy-ноды в группы с балансировкой и резервными маршрутами.">
                <div class="groups-section">
                    <div class="groups-section__header"><AppButton variant="secondary" type="button" @click="addGroup">+ Добавить группу</AppButton></div>
                    <div v-if="groups.length === 0" class="groups-empty">Групп исходящих подключений пока нет. Добавьте группу для создания пула балансировки.</div>
                    <article v-for="(group, index) in groups" :key="index" class="group-card" :class="{ 'group-card--collapsed': !isGroupExpanded(index) }">
                        <div class="group-card__header"><button type="button" class="group-card__toggle" :aria-expanded="isGroupExpanded(index)" @click="toggleGroupExpanded(index)"><span><strong>{{ group.name || 'Новая группа выходов' }}</strong><small>{{ group.tag }}</small></span><span class="group-card__summary"><b>{{ groupMemberCount(group) }} участников</b><span>{{ strategyLabel(group.strategy) }}</span><span>{{ group.fallback_group_tag ? `Резерв → ${groups.find((item) => item.tag === group.fallback_group_tag)?.name || group.fallback_group_tag}` : 'Резерв не выбран' }}</span></span><span class="source-chevron">{{ isGroupExpanded(index) ? '⌄' : '›' }}</span></button><div class="group-card__menu"><button type="button" aria-label="Действия с группой" @click.stop="group._menuOpen = !group._menuOpen">⋯</button><div v-if="group._menuOpen" class="group-card__menu-popover"><button type="button" @click="duplicateGroup(group, index)">Дублировать группу</button><button type="button" class="is-danger" @click="removeGroup(group, index)">Удалить группу</button></div></div></div>
                        <div v-if="isGroupExpanded(index)" class="group-card__body">
                            <div class="grid grid--two"><label class="field"><span>Название группы</span><AppInput v-model="group.name" @input="onGroupNameInput(group)" /></label><label class="field"><span>Метка группы</span><AppInput v-model="group.tag" @input="group._tagManuallyEdited = true" /><small>Создаётся автоматически на основе названия группы.</small></label><label class="field"><span>Стратегия балансировки</span><AppSelect v-model="group.strategy" :options="strategyOptions" /></label><label class="field"><span>Резервная группа</span><AppSelect v-model="group.fallback_group_tag" :options="fallbackOptions(group)" /></label></div>
                            <p v-if="groupInvalidMemberCount(group)" class="group-warning">{{ groupInvalidMemberWarning(group) }}</p>
                            <div class="group-members"><h3>Узлы</h3><div class="group-member-type"><div class="group-member-type__header"><strong>Локальные серверы и входящие узлы</strong><span>{{ availableServers.flatMap((server) => groupSelectedInbounds(group, server)).length }} выбрано</span></div><div v-if="availableServers.flatMap((server) => groupSelectedInbounds(group, server)).length" class="group-member-list"><span v-for="inbound in availableServers.flatMap((server) => groupSelectedInbounds(group, server))" :key="`gm-i-${inbound.id}`">{{ countryFlag(availableServers.find((server) => server.xray_inbounds.some((item) => item.id === inbound.id))?.name) }} {{ availableServers.find((server) => server.xray_inbounds.some((item) => item.id === inbound.id))?.name }} · {{ inboundLabel(inbound) }}</span></div><small v-else class="group-member-empty">Локальные серверы и входящие узлы не добавлены.</small></div><div class="group-member-type"><div class="group-member-type__header"><strong>Внешние подписки</strong><span>{{ group.external_subscription_ids.length }} выбрано</span></div><div v-if="availableSubscriptions.filter((subscription) => group.external_subscription_ids.includes(subscription.id)).length" class="group-member-list"><span v-for="subscription in availableSubscriptions.filter((item) => group.external_subscription_ids.includes(item.id))" :key="`gm-s-${subscription.id}`">{{ subscription.name }} · все текущие конфигурации</span></div><small v-else class="group-member-empty">Конфигурации подписки не добавлены.</small></div><div class="group-member-type"><div class="group-member-type__header"><strong>Прокси-узлы</strong><span>{{ groupSelectedProxies(group).length }} выбрано</span></div><div v-if="groupSelectedProxies(group).length" class="group-member-list"><span v-for="proxy in groupSelectedProxies(group)" :key="`gm-p-${proxy.id}`">{{ countryFlag(proxy.server?.name) }} {{ proxy.server?.name || 'Авто' }} · {{ proxy.name }}</span></div><small v-else class="group-member-empty">Прокси-узлы не добавлены.</small></div></div>
                            <div class="group-card__actions"><AppButton variant="secondary" type="button" @click="openGroupMemberPicker(index)">+ Добавить участников</AppButton><button type="button" class="picker-text-button" @click="openGroupMemberPicker(index)">Настроить состав</button></div><div v-if="group.fallback_group_tag" class="fallback-chain"><strong>Цепочка резервов</strong><span>{{ fallbackChain(group).join(' → ') }}</span></div>
                        </div>
                    </article>
                </div>
            </JsonSectionEditor>
                </template>
                <p v-else class="configuration-note">Балансировка доступна для объединённого JSON-профиля с собственными настройками.</p>
                <p v-if="externalMode && form.external_mode === 'combined' && !groups.length" class="configuration-note">Если не добавить группу вручную, все актуальные совместимые узлы войдут в автоматическую группу external-pool.</p>
            </div>
            <div v-show="activeStep === 'preview'" class="configuration-panel">
                <p class="configuration-note">Проверьте итоговый результат в блоке предпросмотра. Для добавления в выдачу используйте раздел «Подписки» после сохранения.</p>
            </div>
            <div class="configuration-step-actions">
                <AppButton v-if="stepIndex > 0" variant="secondary" type="button" @click="goToStep(steps[stepIndex - 1].key)">Назад</AppButton>
                <AppButton v-if="stepIndex < steps.length - 1" type="button" @click="goToStep(steps[stepIndex + 1].key)">Далее</AppButton>
            </div>
            <div class="config-form-footer"><span :class="{ 'is-dirty': hasUnsavedChanges }">{{ props.method === 'post' ? 'Новая конфигурация' : (hasUnsavedChanges ? 'Есть несохранённые изменения' : 'Все изменения сохранены') }}</span><div class="actions"><AppButton v-if="props.method === 'put'" variant="danger" type="button" @click="deleteProfile">Удалить профиль</AppButton><button type="button" class="footer-cancel" @click="cancelEditing">Отмена</button><AppButton type="submit" :disabled="form.processing || !canChooseSource">Сохранить конфигурацию</AppButton></div></div>
        </form>
        <div v-if="activeGroup" class="group-member-modal" @click.self="closeGroupMemberPicker">
            <section class="group-member-modal__card page-card stack">
                <div class="group-member-modal__header"><div><h2>Добавить узлы в группу «{{ activeGroup.name || activeGroup.tag }}»</h2><p>В группу можно добавить только источники, выбранные в этой конфигурации.</p></div><button type="button" class="group-member-modal__close" aria-label="Закрыть" @click="closeGroupMemberPicker">×</button></div>
                <div class="source-toolbar source-toolbar--triple"><AppInput v-model="groupMemberSearch" placeholder="Поиск источников…" /><AppSelect v-model="groupMemberType" :options="[{ value: 'local', label: 'Локальные серверы и входящие узлы' }, { value: 'subscription', label: 'Внешние подписки' }, { value: 'proxy', label: 'Прокси-узлы' }]" placeholder="Тип" /><AppSelect v-model="groupMemberCountry" :options="memberCountries.map((country) => ({ value: country, label: country }))" placeholder="Страна" /></div>
                <div class="source-actions"><span>Выбрано узлов: {{ activeGroup ? groupMemberCount(activeGroup) : 0 }}</span><button type="button" class="picker-text-button" @click="toggleAllGroupMembers('xray_inbound_ids', memberVisibleServers.flatMap((server) => memberVisibleInbounds(server)), true); toggleAllGroupMembers('external_subscription_ids', memberVisibleSubscriptions, true); toggleAllGroupMembers('proxy_ids', memberVisibleProxies, true)">Выбрать все видимые</button><button type="button" class="picker-text-button" @click="toggleAllGroupMembers('xray_inbound_ids', memberVisibleServers.flatMap((server) => memberVisibleInbounds(server)), false); toggleAllGroupMembers('external_subscription_ids', memberVisibleSubscriptions, false); toggleAllGroupMembers('proxy_ids', memberVisibleProxies, false)">Снять выделение</button></div>
                <div class="group-member-modal__list">
                    <div v-if="memberVisibleServers.length" class="member-picker-section"><div class="member-picker-section__header"><strong>Локальные серверы и входящие узлы</strong><span>{{ memberVisibleServers.flatMap((server) => server.xray_inbounds).filter((inbound) => groupChecked(activeGroup, 'xray_inbound_ids', inbound.id)).length }} выбрано</span></div><div v-for="server in memberVisibleServers" :key="`mp-s-${server.id}`" class="source-group"><div class="source-parent-row"><input type="checkbox" :checked="memberServerState(server).checked" :indeterminate="memberServerState(server).indeterminate" @change="toggleMemberServer(server, $event.target.checked)"><button type="button" class="source-expand" :aria-expanded="isMemberServerExpanded(server.id)" @click="toggleMemberServerExpanded(server.id)"><span>{{ countryFlag(server.name) }} {{ server.name }}</span><span class="source-count">{{ memberServerState(server).selected }} / {{ memberServerState(server).total }} доступно</span><span class="source-chevron">{{ isMemberServerExpanded(server.id) ? '⌄' : '›' }}</span></button></div><div v-if="isMemberServerExpanded(server.id)" class="source-children"><label v-for="inbound in memberVisibleInbounds(server)" :key="`mp-i-${inbound.id}`" class="source-child-row"><input type="checkbox" :checked="groupChecked(activeGroup, 'xray_inbound_ids', inbound.id)" @change="toggleGroup(activeGroup, 'xray_inbound_ids', inbound.id, $event.target.checked)"><span>{{ inboundLabel(inbound) }}</span></label></div></div></div>
                    <div v-if="memberVisibleSubscriptions.length" class="member-picker-section"><div class="member-picker-section__header"><strong>Внешние подписки</strong><span>{{ memberVisibleSubscriptions.filter((subscription) => groupChecked(activeGroup, 'external_subscription_ids', subscription.id)).length }} выбрано</span></div><div v-for="subscription in memberVisibleSubscriptions" :key="`mp-e-${subscription.id}`" class="source-group"><div class="source-parent-row"><input type="checkbox" :checked="memberSubscriptionState(subscription).checked" @change="toggleMemberSubscription(subscription, $event.target.checked)"><button type="button" class="source-expand" :aria-expanded="isMemberSubscriptionExpanded(subscription.id)" @click="toggleMemberSubscriptionExpanded(subscription.id)"><span>{{ subscription.name }}</span><span class="source-count">{{ memberSubscriptionState(subscription).selected }} / {{ memberSubscriptionState(subscription).total }} текущих конфигураций</span><span class="source-chevron">{{ isMemberSubscriptionExpanded(subscription.id) ? '⌄' : '›' }}</span></button></div><div v-if="isMemberSubscriptionExpanded(subscription.id)" class="source-children"><span v-for="config in memberVisibleConfigs(subscription)" :key="`mp-c-${config.id}`" class="source-child-row">{{ config.name }}</span></div></div></div>
                    <div v-if="memberVisibleProxies.length" class="member-picker-section"><div class="member-picker-section__header"><strong>Прокси-узлы</strong><span>{{ memberVisibleProxies.filter((proxy) => groupChecked(activeGroup, 'proxy_ids', proxy.id)).length }} выбрано</span></div><label v-for="proxy in memberVisibleProxies" :key="`mp-p-${proxy.id}`" class="source-child-row"><input type="checkbox" :checked="groupChecked(activeGroup, 'proxy_ids', proxy.id)" @change="toggleGroup(activeGroup, 'proxy_ids', proxy.id, $event.target.checked)"><span>{{ countryFlag(proxy.server?.name) }} {{ proxy.server?.name || 'Авто' }} · {{ proxy.name }}<small>{{ proxy.is_ready ? 'Доступен' : 'Недоступен' }}</small></span></label></div>
                    <p v-if="!memberVisibleServers.length && !memberVisibleSubscriptions.length && !memberVisibleProxies.length" class="source-empty">Нет активных источников, подходящих под фильтры.</p>
                </div>
                <div class="actions"><AppButton variant="secondary" type="button" @click="closeGroupMemberPicker">Отмена</AppButton><AppButton type="button" @click="closeGroupMemberPicker(true)">Добавить {{ activeGroup ? groupMemberCount(activeGroup) : 0 }} участников</AppButton></div>
            </section>
        </div>
    </section>
    <section class="page-card stack preview-section">
        <div class="preview-section__header">
            <button type="button" class="preview-section__toggle" :aria-expanded="previewExpanded" @click="previewExpanded = !previewExpanded">
                <span><strong>Предпросмотр {{ previewFormatLabel }}</strong><small>Проверка итоговой конфигурации до сохранения</small></span>
                <span class="source-chevron">{{ previewExpanded ? '⌄' : '›' }}</span>
            </button>
            <span v-if="previewRefreshScheduled" class="preview-section__status">Обновляется…</span>
        </div>
        <div v-if="previewExpanded" class="preview-section__body">
            <label class="field-row"><input v-model="previewMode" type="radio" value="admin"> От имени администратора</label>
            <label class="field-row"><input v-model="previewMode" type="radio" value="user"> От имени пользователя</label>
            <AppSelect v-if="previewMode === 'user'" v-model="previewUserId" :options="props.users.map((user) => ({ value: user.id, label: user.full_name || user.telegram_id }))" />
            <AppSelect v-if="form.output_format === 'json'" v-model="previewClient" :options="[{ value: 'incy', label: 'Incy' }, { value: 'happ', label: 'Happ' }, { value: 'v2raytun', label: 'V2RayTun' }, { value: 'other', label: 'Другое' }]" />
            <div class="preview-section__actions">
                <AppButton variant="secondary" type="button" :disabled="previewing || !previewReady" @click="preview">{{ previewing ? 'Загрузка…' : 'Предпросмотр ' + previewFormatLabel }}</AppButton>
                <AppButton v-if="previewContent" variant="secondary" type="button" @click="copyPreview">{{ previewCopied ? 'Скопировано' : 'Копировать ' + previewFormatLabel }}</AppButton>
            </div>
            <p v-if="previewError" class="form-error" role="alert">{{ previewError }}</p>
            <p v-if="!previewReady" class="configuration-note">Заполните название, короткое имя и выберите источник, чтобы увидеть фактическую выдачу.</p>
            <div v-if="previewContent" class="preview-result">
                <div class="preview-mode-switch">
                    <button type="button" class="protocol-chip" :class="{ 'is-selected': previewVariant === 'visual' }" @click="previewVariant = 'visual'">Визуально</button>
                    <button type="button" class="protocol-chip" :class="{ 'is-selected': previewVariant === 'raw' }" @click="previewVariant = 'raw'">{{ previewFormatLabel }}</button>
                </div>
                <div v-if="previewContent.protocols?.length" class="preview-protocols">
                    <strong>Итоговые протоколы</strong>
                    <span v-for="protocol in previewContent.protocols" :key="protocol" class="protocol-pill">{{ protocolLabel(protocol) }}</span>
                </div>
                <p v-if="previewContent.protocols?.length > 1" class="protocol-warning">В итоговой выдаче несколько протоколов.</p>
                <p v-for="(warning, index) in previewContent.warnings || []" :key="index" class="protocol-warning">{{ warning }}</p>
                <template v-if="previewVariant === 'visual'">
                    <p class="configuration-note">{{ pluralRu(previewContent.profiles?.length || 0, { one: 'конфигурация', few: 'конфигурации', many: 'конфигураций', other: 'конфигураций' }) }} в выдаче</p>
                    <div v-for="(profile, index) in previewContent.profiles || []" :key="index" class="visual-profile">
                        <small v-if="profile.category" class="visual-category">{{ profile.category }}</small>
                        <div class="visual-profile-title"><span class="visual-status-dot"></span><strong>{{ profile.name }}</strong></div>
                        <small v-if="profile.subtitle" class="visual-subtitle">{{ profile.subtitle }}</small>
                        <div class="visual-protocols"><span v-for="protocol in profile.protocols" :key="protocol" class="protocol-pill">{{ protocolLabel(protocol) }}</span><small v-if="!profile.protocols?.length">Протокол не определён</small></div>
                    </div>
                    <p v-if="!previewContent.profiles?.length" class="configuration-note">Для выбранного пользователя нет доступных конфигураций.</p>
                </template>
                <pre v-else class="preview-json">{{ previewJson }}</pre>
            </div>
            <div v-else-if="form.name && !previewReady" class="visual-profile"><small>Черновик</small><strong>{{ form.name }}</strong><small v-if="form.subtitle">{{ form.subtitle }}</small></div>
        </div>
    </section>
    </div>
    <SourceCreateModal v-if="sourceCreateType" :type="sourceCreateType" @close="sourceCreateType = null" @created="handleSourceCreated" />
    <div v-if="modal" class="resource-modal" @click.self="closeResourceModal"><section class="page-card stack resource-modal__card"><h2>{{ modal === 'dns' ? 'Новые настройки DNS' : 'Новые геоданные' }}</h2><label class="field"><span>Название</span><AppInput v-model="modalForm.name" /></label><label class="field"><span>Описание</span><AppTextarea v-model="modalForm.description" rows="2" /></label><template v-if="modal === 'dns'"><label class="field"><span>DNS-серверы: JSON-массив или через запятую</span><AppTextarea v-model="modalForm.servers" rows="8" spellcheck="false" placeholder='[{"address":"8.8.8.8","skipFallback":false}]' /></label><label class="field"><span>Стратегия запросов</span><AppSelect v-model="modalForm.query_strategy" :options="[{ value: 'UseIPv4', label: 'Только IPv4' }, { value: 'UseIPv6', label: 'Только IPv6' }, { value: 'UseIP', label: 'IPv4 и IPv6' }, { value: 'AsIs', label: 'Без изменения' }]" /></label><label class="field-row"><input v-model="modalForm.enable_parallel_query" type="checkbox"> Параллельные DNS-запросы</label><label class="field-row"><input v-model="modalForm.is_default" type="checkbox"> Использовать для всех простых JSON-конфигураций</label></template><template v-else><label class="field"><span>URL geoip.dat</span><AppInput v-model="modalForm.geoip_url" /></label><label class="field"><span>URL geosite.dat</span><AppInput v-model="modalForm.geosite_url" /></label></template><p v-if="modalError" class="form-error">{{ modalError }}</p><div class="actions"><AppButton type="button" @click="saveResource">Сохранить</AppButton><AppButton variant="secondary" type="button" @click="closeResourceModal">Отмена</AppButton></div></section></div>
</template>

<style scoped>
.configuration-workspace { display: grid; grid-template-columns: minmax(0, 1fr) minmax(260px, 320px); gap: 1rem; align-items: start; }
.xray-config-form { min-width: 0; }
.configuration-workspace > .preview-section { position: sticky; top: 5.5rem; min-width: 0; max-height: calc(100vh - 6.5rem); overflow: auto; margin: 0; }
.source-filters { display: grid; gap: .75rem; margin-bottom: 1rem; }
.source-create-actions { margin-top: .75rem; }
.protocol-filters, .preview-mode-switch, .visual-protocols, .preview-protocols { display: flex; flex-wrap: wrap; align-items: center; gap: .4rem; }
.protocol-chip { border: 1px solid #aeb8c9; border-radius: .55rem; padding: .35rem .7rem; background: transparent; color: inherit; cursor: pointer; }
.protocol-chip.is-selected { border-color: #4285ed; box-shadow: inset 0 0 0 1px #4285ed; }
.protocol-warning { background: #e7a53218; border-left: 3px solid #d69a16; padding: .6rem; border-radius: .35rem; font-size: .88rem; margin: .25rem 0; }
.protocol-pill { display: inline-flex; background: #4285ed18; border: 1px solid #4285ed44; border-radius: .4rem; padding: .16rem .4rem; font-size: .75rem; font-weight: 600; }
.preview-result { display: grid; gap: .65rem; }
.visual-profile { border: 1px solid #aeb8c944; border-radius: .75rem; padding: .8rem; display: grid; gap: .4rem; min-width: 0; overflow-wrap: anywhere; background: #4285ed08; }
.visual-category, .visual-subtitle { opacity: .8; }
.visual-profile-title { display: flex; align-items: center; gap: .5rem; }
.visual-status-dot { height: .6rem; width: .6rem; border-radius: 50%; flex-shrink: 0; background: #8c9fb4; }
.external-mode { margin-top: .75rem; padding: .65rem; border: 1px solid #aeb8c944; border-radius: .5rem; }
@media (max-width: 1180px) { .configuration-workspace { grid-template-columns: minmax(0,1fr); } .configuration-workspace > .preview-section { position: static; max-height: none; } }

.configuration-steps, .configuration-step-actions { display: flex; flex-wrap: wrap; gap: .6rem; grid-column: 1 / -1; }
.configuration-step-actions { justify-content: flex-end; }
.configuration-step { display: flex; align-items: center; gap: .5rem; border: 1px solid var(--border, #b9c3d2); border-radius: .65rem; background: transparent; color: inherit; padding: .65rem .85rem; cursor: pointer; }
.configuration-step span { font-size: .75rem; opacity: .8; }
.configuration-step.is-current, .configuration-type.is-current { border-color: #4285ed; box-shadow: inset 0 0 0 1px #4285ed; }
.configuration-step:disabled, .configuration-type:disabled { opacity: .55; cursor: default; }
.configuration-panel { grid-column: 1 / -1; display: grid; gap: 1rem; min-width: 0; }
.configuration-types { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr)); gap: .7rem; margin-bottom: 1rem; }
.configuration-type { display: grid; text-align: left; gap: .4rem; padding: 1rem; border: 1px solid var(--border, #b9c3d2); border-radius: .75rem; background: transparent; color: inherit; cursor: pointer; }
.configuration-type small, .configuration-note { opacity: .8; }
.configuration-errors { grid-column: 1 / -1; color: var(--danger, #d33); display: grid; gap: .35rem; }
.configuration-panel > .source-section, .configuration-panel > .form-section, .configuration-panel > :deep(.json-section) { margin: 0; }

.xray-config-form > form {
    row-gap: 1rem;
}

.xray-config-form > form > .form-section,
.xray-config-form > form > :deep(.json-section),
.xray-config-form > form > .source-section {
    margin: 0;
}

.form-section {
    grid-column: 1 / -1;
    padding: 1.25rem 0 1.5rem;
    border-bottom: 1px solid var(--border, rgba(184, 199, 219, 0.55));
}

.client-geodata-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 0.85rem;
    margin-top: 1rem;
    padding-top: 1rem;
    border-top: 1px solid var(--border, rgba(184, 199, 219, 0.45));
}

.form-hint {
    display: block;
    margin-top: 0.75rem;
    color: var(--muted);
}

.user-assignment-section {
    display: grid;
    gap: 1rem;
}

.user-assignment-list {
    display: grid;
    gap: 0.5rem;
    max-height: 22rem;
    overflow: auto;
    padding: 0.5rem;
    border: 1px solid var(--border, rgba(184, 199, 219, 0.55));
    border-radius: 14px;
}

.user-assignment-row {
    display: flex;
    align-items: center;
    gap: 0.75rem;
    padding: 0.65rem;
    border-radius: 10px;
    background: var(--surface, #fff);
}

.user-assignment-row > span {
    display: grid;
    gap: 0.15rem;
}

.user-assignment-row small {
    color: var(--muted);
}

.form-section:first-child {
    padding-top: 0;
}

.form-section h2 {
    margin: 0 0 1rem;
    font-size: 1.05rem;
}

.form-section .grid {
    gap: 1rem;
}

.xray-config-form :deep(.p-inputtext),
.xray-config-form :deep(.p-select) {
    min-height: 42px;
}

.resource-field {
    align-content: start;
}

.resource-action {
    justify-self: start;
    margin-top: 0.1rem;
}

.resource-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 0.5rem;
}

.field small {
    margin-top: -0.25rem;
}

@media (max-width: 700px) {
    .form-section .grid--two {
        grid-template-columns: 1fr;
    }

    .client-geodata-grid {
        grid-template-columns: 1fr;
    }
}

.source-section {
    grid-column: 1 / -1;
    display: grid;
    gap: 1rem;
    padding-top: 1.5rem;
}

.source-section__header,
.source-picker__header,
.source-actions,
.source-parent-row {
    display: flex;
    align-items: center;
    gap: 0.75rem;
}

.source-section__header {
    justify-content: space-between;
    align-items: flex-start;
}

.source-section__header h2,
.source-picker__header h3 {
    margin: 0;
}

.source-section__header p {
    margin: 0.3rem 0 0;
    color: var(--muted);
}

.source-section__header > strong,
.source-picker__header > strong {
    white-space: nowrap;
    color: var(--muted);
    font-size: 0.9rem;
}

.source-picker {
    display: grid;
    gap: 0.75rem;
    padding: 1rem;
    border: 1px solid var(--border, rgba(184, 199, 219, 0.72));
    border-radius: 14px;
    background: rgba(248, 250, 252, 0.56);
}

.source-toolbar {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(10rem, 0.35fr);
    gap: 0.65rem;
}

.source-toolbar--triple {
    grid-template-columns: minmax(0, 1fr) minmax(10rem, 0.35fr) minmax(10rem, 0.35fr);
}

.source-toolbar--single {
    grid-template-columns: minmax(0, 1fr);
}

.source-actions {
    justify-content: space-between;
    min-height: 2rem;
    color: var(--muted);
    font-size: 0.9rem;
}

.source-actions .field-row {
    gap: 0.5rem;
}

.picker-text-button {
    border: 0;
    padding: 0;
    background: transparent;
    color: var(--primary);
    font: inherit;
    cursor: pointer;
}

.source-list {
    max-height: 24rem;
    overflow-y: auto;
    padding-right: 0.25rem;
}

.source-group + .source-group {
    border-top: 1px solid rgba(184, 199, 219, 0.45);
}

.source-parent-row {
    min-height: 2.75rem;
}

.source-parent-row > input,
.source-child-row > input {
    flex: 0 0 auto;
}

.source-expand {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto auto;
    align-items: center;
    gap: 0.75rem;
    min-width: 0;
    flex: 1;
    border: 0;
    padding: 0.55rem 0;
    background: transparent;
    color: var(--text);
    text-align: left;
    font: inherit;
    cursor: pointer;
}

.source-expand > span:first-child {
    overflow-wrap: anywhere;
    font-weight: 650;
}

.source-count,
.source-chevron {
    color: var(--muted);
    font-size: 0.86rem;
    white-space: nowrap;
}

.source-chevron {
    width: 1rem;
    text-align: center;
    font-size: 1.2rem;
}

.source-children {
    display: grid;
    gap: 0.25rem;
    margin: 0 0 0.5rem 2rem;
}

.source-child-row {
    min-height: 2.25rem;
    padding: 0.35rem 0.5rem;
    border-radius: 8px;
    color: var(--text);
}

.source-child-row:hover {
    background: rgba(226, 232, 240, 0.55);
}

.source-child-row > span {
    min-width: 0;
}

.source-child-row small {
    display: block;
    margin-top: 0.15rem;
    color: var(--muted);
    font-size: 0.82rem;
}

.source-empty {
    margin: 0;
    padding: 0.75rem 0.5rem;
    color: var(--muted);
    font-size: 0.9rem;
}

@media (max-width: 700px) {
    .source-section__header,
    .source-picker__header {
        align-items: flex-start;
        flex-direction: column;
        gap: 0.25rem;
    }

    .source-toolbar {
        grid-template-columns: 1fr;
    }
}

.groups-section {
    display: grid;
    gap: 1rem;
}

.groups-section__header {
    display: flex;
    align-items: flex-start;
    justify-content: flex-end;
    gap: 1rem;
}

.group-members h3 {
    margin: 0;
}

.group-member-modal__header p {
    max-width: 48rem;
    margin: 0.3rem 0 0;
    color: var(--muted);
}

.groups-empty,
.group-member-empty {
    color: var(--muted);
}

.group-card {
    position: relative;
    display: grid;
    overflow: visible;
    border: 1px solid var(--border, rgba(184, 199, 219, 0.72));
    border-radius: 14px;
    background: #fff;
}

.group-card__header {
    display: flex;
    align-items: stretch;
    min-width: 0;
}

.group-card__toggle {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    min-width: 0;
    flex: 1;
    border: 0;
    padding: 1rem 0 1rem 1rem;
    background: transparent;
    color: var(--text);
    text-align: left;
    font: inherit;
    cursor: pointer;
}

.group-card__toggle > span:first-child {
    display: grid;
    min-width: 0;
}

.group-card__toggle strong {
    overflow-wrap: anywhere;
    font-size: 1.05rem;
}

.group-card__toggle small {
    margin-top: 0.2rem;
    color: var(--muted);
}

.group-card__summary {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    gap: 0.75rem;
    color: var(--muted);
    font-size: 0.86rem;
}

.group-card__summary b {
    color: var(--text);
}

.group-card__menu {
    position: relative;
    padding: 0.75rem 0.75rem 0 0;
}

.group-card__menu > button,
.group-member-modal__close {
    border: 0;
    background: transparent;
    color: var(--muted);
    font: inherit;
    cursor: pointer;
}

.group-card__menu > button {
    padding: 0.25rem 0.5rem;
    font-size: 1.25rem;
}

.group-card__menu-popover {
    position: absolute;
    top: 2.5rem;
    right: 0.5rem;
    z-index: 5;
    display: grid;
    min-width: 10rem;
    padding: 0.35rem;
    border: 1px solid var(--border, rgba(184, 199, 219, 0.72));
    border-radius: 10px;
    background: #fff;
    box-shadow: 0 10px 28px rgba(15, 23, 42, 0.14);
}

.group-card__menu-popover button {
    border: 0;
    padding: 0.55rem 0.65rem;
    background: transparent;
    color: var(--text);
    text-align: left;
    font: inherit;
    cursor: pointer;
}

.group-card__menu-popover button:hover {
    background: #f1f5f9;
}

.group-card__menu-popover .is-danger {
    color: var(--danger);
}

.group-card__body {
    display: grid;
    gap: 1rem;
    padding: 0 1rem 1rem;
}

.group-members {
    display: grid;
    gap: 0.65rem;
}

.group-member-type {
    display: grid;
    gap: 0.35rem;
}

.group-member-type__header,
.member-picker-section__header {
    display: flex;
    justify-content: space-between;
    gap: 1rem;
    color: var(--muted);
    font-size: 0.88rem;
}

.group-member-type__header strong,
.member-picker-section__header strong {
    color: var(--text);
}

.group-member-list {
    display: grid;
    gap: 0.2rem;
    padding: 0.5rem 0.65rem;
    border: 1px solid rgba(184, 199, 219, 0.55);
    border-radius: 9px;
    background: #f8fafc;
}

.group-member-list span {
    overflow-wrap: anywhere;
    font-size: 0.9rem;
}

.group-card__actions,
.fallback-chain {
    display: flex;
    align-items: center;
    gap: 1rem;
}

.fallback-chain {
    justify-content: space-between;
    padding-top: 0.75rem;
    border-top: 1px solid rgba(184, 199, 219, 0.45);
    color: var(--muted);
}

.fallback-chain span {
    color: var(--text);
}

.group-warning {
    margin: 0;
    color: var(--danger);
    font-size: 0.88rem;
}

.group-member-modal {
    position: fixed;
    inset: 0;
    z-index: 60;
    display: grid;
    place-items: center;
    padding: 1rem;
    background: rgb(15 23 42 / 45%);
}

.group-member-modal__card {
    width: min(52rem, 100%);
    max-height: 90vh;
    overflow: auto;
}

.group-member-modal__header {
    display: flex;
    justify-content: space-between;
    gap: 1rem;
}

.group-member-modal__header h2 {
    margin: 0;
}

.group-member-modal__close {
    font-size: 1.75rem;
    line-height: 1;
}

.group-member-modal__list {
    max-height: 28rem;
    overflow-y: auto;
    padding-right: 0.25rem;
}

.member-picker-section {
    display: grid;
    gap: 0.4rem;
    padding: 0.75rem 0;
}

.member-picker-section + .member-picker-section {
    border-top: 1px solid rgba(184, 199, 219, 0.55);
}

@media (max-width: 700px) {
    .groups-section__header,
    .group-card__toggle,
    .group-card__summary,
    .fallback-chain {
        align-items: flex-start;
        flex-direction: column;
    }

    .group-card__toggle {
        gap: 0.5rem;
    }
}

.resource-modal { position: fixed; inset: 0; z-index: 50; display: grid; place-items: center; padding: 1rem; background: rgb(0 0 0 / 45%); }
.resource-modal__card { width: min(36rem, 100%); max-height: 90vh; overflow: auto; }

.basic-description {
    grid-column: 1 / -1;
}

.basic-status {
    align-content: start;
}

.config-form-footer {
    grid-column: 1 / -1;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    margin-top: 1rem;
    padding-top: 1rem;
    border-top: 1px solid var(--border, rgba(184, 199, 219, 0.72));
}

.config-form-footer > span {
    color: var(--muted);
    font-size: 0.9rem;
}

.config-form-footer > span.is-dirty {
    color: var(--text);
    font-weight: 600;
}

.footer-cancel {
    border: 0;
    padding: 0.65rem 0.8rem;
    background: transparent;
    color: var(--muted);
    font: inherit;
    cursor: pointer;
}

.preview-section {
    margin-top: 1.5rem;
}

.preview-section__header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
}

.preview-section__toggle {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex: 1;
    gap: 1rem;
    border: 0;
    padding: 0;
    background: transparent;
    color: var(--text);
    text-align: left;
    font: inherit;
    cursor: pointer;
}

.preview-section__toggle > span:first-child {
    display: grid;
    gap: 0.25rem;
}

.preview-section__toggle small,
.preview-section__status {
    color: var(--muted);
    font-size: 0.86rem;
}

.preview-section__status {
    white-space: nowrap;
}

.preview-section__body {
    display: grid;
    gap: 0.75rem;
}

.preview-section__actions {
    display: flex;
    flex-wrap: wrap;
    gap: 0.65rem;
}

.preview-json {
    max-height: 36rem;
    overflow: auto;
    margin: 0;
    padding: 1rem;
    border-radius: 10px;
    background: #111827;
    color: #e5e7eb;
    font-size: 0.8rem;
    line-height: 1.5;
    white-space: pre;
}

@media (max-width: 700px) {
    .config-form-footer {
        align-items: flex-start;
        flex-direction: column;
    }

}
</style>
