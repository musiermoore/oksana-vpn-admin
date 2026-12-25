<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import AppLayout from '../../Layouts/AppLayout.vue';

defineOptions({ layout: AppLayout });

const props = defineProps({
    resource: Object,
    catalog: Object,
    preset: Object,
    submit_url: String,
    build_url: String,
    versions: { type: Array, default: () => [] },
    published_manifest: Object,
});

const clone = value => JSON.parse(JSON.stringify(value));
const form = useForm({
    name: props.resource?.name ?? '',
    description: props.resource?.description ?? '',
    sources: clone(props.resource?.sources ?? []),
    categories: clone(props.resource?.categories ?? []),
    auto_update: props.resource?.auto_update ?? false,
});

const working = ref(false);
const search = ref('');
const selectedVersion = ref(props.versions[0]?.version ?? '');
const confirmed = ref(false);
const sourceInfo = ref({});
const liveSources = ref({});
const sourceLoading = ref({});
const sourceErrors = ref({});
const sourceSearch = ref({});
const error = ref('');
const selected = computed(() => props.versions.find(version => version.version === selectedVersion.value));
const activeVersion = computed(() => props.resource?.published_version);
const tableRows = computed(() => {
    const current = selected.value?.categories ?? {};
    const previous = props.published_manifest?.categories ?? {};
    const rows = [];
    for (const kind of ['geosite', 'geoip']) {
        const before = previous[kind] ?? {};
        const after = current[kind] ?? {};
        for (const name of [...new Set([...Object.keys(before), ...Object.keys(after)])].sort()) {
            const count = after[name] ?? 0;
            const old = before[name] ?? 0;
            const previousHash = props.published_manifest?.category_hashes?.[kind]?.[name];
            const currentHash = selected.value?.category_hashes?.[kind]?.[name];
            const status = !previous[kind] || !(name in before) ? 'Новая'
                : !(name in after) ? 'Удалена' : count !== old || (previousHash && currentHash && previousHash !== currentHash) ? 'Изменена' : 'Без изменений';
            if (!search.value || `${kind}:${name}`.includes(search.value.toLowerCase())) {
                rows.push({ kind, name, count, old, status });
            }
        }
    }
    return rows;
});
const changes = computed(() => tableRows.value.filter(row => row.status !== 'Без изменений').length);

const source = key => form.sources.find(item => item.key === key);
const toggleSource = key => {
    if (source(key)) form.sources = form.sources.filter(item => item.key !== key);
    else form.sources.push({ key, categories: '' });
};
const sourceCatalog = key => liveSources.value[key] ?? sourceInfo.value[key];
const sourceLabels = key => Object.keys(sourceCatalog(key)?.available ?? {}).filter(name => name.includes((sourceSearch.value[key] ?? '').toLowerCase())).slice(0, 150);
const typedCategories = key => (source(key)?.categories ?? '').toLowerCase().split(/[\s,]+/).filter(Boolean);
const toggleCategory = (key, name) => {
    const categories = new Set(typedCategories(key));
    if (categories.has(name)) categories.delete(name);
    else categories.add(name);
    source(key).categories = [...categories].sort().join(', ');
};
const loadSource = async key => {
    sourceLoading.value[key] = true;
    sourceErrors.value[key] = '';
    try {
        const response = await fetch(props.catalog[key].catalog_url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const data = await response.json();
        if (!response.ok) throw new Error(data.message ?? 'Не удалось получить категории.');
        liveSources.value[key] = data;
    } catch (e) {
        sourceErrors.value[key] = e.message;
    } finally {
        sourceLoading.value[key] = false;
    }
};
const applyPreset = () => {
    if ((form.sources.length || form.categories.length) && !window.confirm('Заменить текущие настройки пресетом Oksana?')) return;
    if (!form.name.trim()) form.name = props.preset.name;
    if (!form.description?.trim()) form.description = props.preset.description;
    form.sources = clone(props.preset.sources);
    form.categories = clone(props.preset.categories);
};

const addCategory = () => form.categories.push({ kind: 'geosite', name: '', rules: '' });
const submit = () => {
    const options = { preserveScroll: true, onSuccess: () => form.defaults() };
    if (props.resource) form.put(props.submit_url, options);
    else form.post(props.submit_url, options);
};
const build = () => {
    working.value = true;
    router.post(props.build_url, {}, { preserveScroll: true, onFinish: () => { working.value = false; } });
};
const publish = () => {
    if (!selected.value || !confirmed.value) return;
    working.value = true;
    router.post(selected.value.publish_url, { confirm_publication: true }, {
        preserveScroll: true,
        onSuccess: () => { confirmed.value = false; },
        onFinish: () => { working.value = false; },
    });
};

watch(() => props.versions[0]?.version, version => {
    if (version) selectedVersion.value = version;
});
watch(selectedVersion, async version => {
    confirmed.value = false;
    sourceInfo.value = {};
    error.value = '';
    const target = props.versions.find(item => item.version === version);
    if (!target) return;
    try {
        const response = await fetch(target.manifest_url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!response.ok) throw new Error('Не удалось загрузить список категорий источников.');
        const manifest = await response.json();
        if (selectedVersion.value === version) sourceInfo.value = manifest.sources ?? {};
    } catch (e) {
        if (selectedVersion.value === version) error.value = e.message;
    }
}, { immediate: true });

const downloadLinks = computed(() => selected.value?.published_at
    ? Object.keys(selected.value.files).map(file => ({ file, url: `/geodata-assets/${props.resource.id}/${selected.value.version}/${file}` })) : []);
</script>

<template>
    <Head title="Конструктор геоданных" />
    <section class="page-card stack">
        <div class="page-header">
            <div>
                <h1>{{ resource ? resource.name : 'Новый набор геоданных' }}</h1>
                <p>Соберите GeoSite и GeoIP из существующих источников и собственных категорий.</p>
            </div>
            <div class="actions">
                <AppButton variant="secondary" type="button" @click="applyPreset">Пресет Oksana Universal</AppButton>
                <AppButton variant="secondary" href="/xray-geodata">Назад</AppButton>
            </div>
        </div>

        <form class="stack" @submit.prevent="submit">
            <div class="grid grid--two">
                <label class="field"><span>Название</span><AppInput v-model="form.name" required /><small class="field-error" v-if="form.errors.name">{{ form.errors.name }}</small></label>
                <label class="field field--checkbox"><span>Автоматическая ежедневная сборка черновика</span><AppCheckbox v-model="form.auto_update" /></label>
                <label class="field wide"><span>Описание</span><AppTextarea v-model="form.description" /></label>
            </div>

            <div class="section-header"><h2>Источники</h2><p>Пустой список категорий означает наследование всех. При конфликте имён приоритет у RoscomVPN.</p></div>
            <div class="grid grid--two">
                <div v-for="(item, key) in catalog" :key="key" class="source-row">
                    <label class="field field--checkbox">
                        <span>{{ item.name }} <small>({{ item.kind }})</small></span>
                        <AppCheckbox :model-value="!!source(key)" @update:model-value="toggleSource(key)" />
                    </label>
                    <template v-if="source(key)">
                        <label class="field"><span>Категории (через пробел или запятую)</span>
                            <AppTextarea v-model="source(key).categories" placeholder="Все категории" rows="2" />
                        </label>
                        <small class="muted-text">{{ item.license }}</small>
                        <div class="actions">
                            <AppButton type="button" variant="secondary" :disabled="sourceLoading[key]" @click="loadSource(key)">{{ sourceLoading[key] ? 'Загрузка…' : 'Получить категории' }}</AppButton>
                            <AppButton type="button" variant="secondary" @click="source(key).categories = ''">Наследовать все</AppButton>
                        </div>
                        <small v-if="sourceErrors[key]" class="field-error">{{ sourceErrors[key] }}</small>
                        <details v-if="sourceCatalog(key)?.available">
                            <summary>Доступные категории ({{ Object.keys(sourceCatalog(key).available).length }}) · {{ sourceCatalog(key).tag }}</summary>
                            <AppInput v-model="sourceSearch[key]" placeholder="Поиск категории" />
                            <div class="source-categories">
                                <label v-for="name in sourceLabels(key)" :key="name" class="field-row">
                                    <input type="checkbox" :checked="typedCategories(key).includes(name)" @change="toggleCategory(key, name)" />
                                    <span>{{ name }} ({{ sourceCatalog(key).available[name] }})</span>
                                </label>
                            </div>
                            <small v-if="sourceLabels(key).length === 150">Показано до 150 категорий, уточните поиск.</small>
                            <small v-if="!typedCategories(key).length">Сейчас наследуются все. Выбор категории переключает на выбранные.</small>
                        </details>
                    </template>
                </div>
            </div>
            <small v-for="(message, key) in form.errors" :key="key" class="field-error" v-show="key.startsWith('sources')">{{ message }}</small>

            <div class="page-header"><div><h2>Собственные категории</h2><p>Одна запись на строку: домен, domain:, full:, keyword:, regexp: или CIDR. <code>include:имя</code> наследует однотипную категорию, не меняя её.</p></div><AppButton variant="secondary" type="button" @click="addCategory">Добавить категорию</AppButton></div>
            <div v-for="(category, index) in form.categories" :key="index" class="category-row">
                <div class="grid grid--two">
                    <label class="field"><span>Тип</span><AppSelect v-model="category.kind" :options="[{value: 'geosite', label: 'GeoSite'}, {value: 'geoip', label: 'GeoIP'}]" /></label>
                    <label class="field"><span>Имя категории</span><AppInput v-model="category.name" placeholder="my-sites" required /><small><code>{{ category.kind }}:{{ category.name || 'my-sites' }}</code></small></label>
                    <label class="field wide"><span>Правила</span><AppTextarea v-model="category.rules" rows="6" required :placeholder="category.kind === 'geosite' ? 'domain:example.org\nfull:api.example.org\ninclude:telegram' : '192.0.2.0/24\n2001:db8::/32\ninclude:private'" /></label>
                </div>
                <div class="actions"><AppButton variant="danger" type="button" @click="form.categories.splice(index, 1)">Удалить</AppButton></div>
            </div>
            <div v-if="!form.categories.length" class="empty-state">Добавьте собственную категорию или наследуйте готовые данные.</div>
            <small v-for="(message, key) in form.errors" :key="'cat-' + key" class="field-error" v-show="key.startsWith('categories')">{{ message }}</small>
            <div class="actions">
                <AppButton type="submit" :disabled="form.processing || working">Сохранить настройки</AppButton>
                <AppButton v-if="build_url" type="button" variant="secondary" :disabled="form.isDirty || working || form.processing" @click="build">{{ working ? 'Выполняется…' : 'Собрать и проверить' }}</AppButton>
                <small v-if="form.isDirty && resource" class="muted-text">Перед сборкой сохраните изменения.</small>
            </div>
            <small v-if="$page.props.errors.build || resource?.last_error" class="field-error">{{ $page.props.errors.build || resource?.last_error }}</small>
        </form>
    </section>

    <section v-if="resource" class="page-card stack geodata-versions">
        <div class="page-header"><div><h2>Версии и предпросмотр</h2><p>Сборка не меняет опубликованные наборы. Публикуется только выбранная проверенная версия.</p></div></div>
        <div v-if="!versions.length" class="empty-state">Соберите первую версию для просмотра категорий.</div>
        <template v-else>
            <div class="grid grid--two">
                <label class="field"><span>Версия ({{ versions.length }})</span><AppSelect v-model="selectedVersion" :options="versions.map(version => ({ value: version.version, label: version.version.slice(0, 12) + ' · ' + new Date(version.created_at).toLocaleString() + (version.version === activeVersion ? ' · Опубликована' : version.published_at ? ' · Архив' : ' · Черновик') }))" /></label>
                <label class="field"><span>Фильтр категорий</span><AppInput v-model="search" placeholder="geosite:..." /></label>
            </div>
            <div class="muted-text">GeoSite: {{ Object.keys(selected?.categories?.geosite ?? {}).length }} · GeoIP: {{ Object.keys(selected?.categories?.geoip ?? {}).length }} · Изменений: {{ changes }}</div>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Категория</th><th>Записей</th><th>В опубликованной</th><th>Статус</th></tr></thead>
                    <tbody><tr v-for="row in tableRows" :key="row.kind + ':' + row.name"><td><code>{{ row.kind }}:{{ row.name }}</code></td><td>{{ row.count }}</td><td>{{ row.old }}</td><td>{{ row.status }}</td></tr></tbody>
                </table>
            </div>
            <div v-if="error" class="field-error">{{ error }}</div>
            <div v-for="link in downloadLinks" :key="link.file"><a :href="link.url" target="_blank" rel="noopener">{{ link.file }}</a></div>
            <template v-if="selected && selected.version !== activeVersion">
                <label class="field field--checkbox"><span>Подтверждаю права на распространение всех исходных данных и разрешаю публичную выдачу этой версии. При публикации существующий связанный источник будет переключён.</span><AppCheckbox v-model="confirmed" /></label>
                <div class="actions"><AppButton type="button" :disabled="!confirmed || working" @click="publish">{{ selected.published_at ? 'Вернуть эту версию' : 'Опубликовать версию' }}</AppButton></div>
                <small v-if="$page.props.errors.publish || $page.props.errors.confirm_publication" class="field-error">{{ $page.props.errors.publish || $page.props.errors.confirm_publication }}</small>
            </template>
        </template>
    </section>
</template>

<style scoped>
.wide { grid-column: 1 / -1; }
.source-row, .category-row { border: 1px solid var(--border, #d9e0e8); padding: 1rem; display: grid; gap: .75rem; }
.source-categories { max-height: 10rem; overflow: auto; overflow-wrap: anywhere; padding-top: .5rem; }
.table-wrap { max-height: 28rem; overflow: auto; }
.geodata-versions { margin-top: 1rem; }
</style>
