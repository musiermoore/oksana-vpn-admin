<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\DTOs\XrayCustomConfig\XrayCustomConfigData;
use App\DTOs\Subscription\SubscriptionBuildResult;
use App\Services\Subscriptions\ConfigurationCatalog;
use App\Http\Requests\XrayCustomConfig\StoreXrayDnsSettingsRequest;
use App\Http\Requests\XrayCustomConfig\UpdateXrayCustomConfigRequest;
use App\Models\ConfigGroup;
use App\Models\Proxy;
use App\Models\Server;
use App\Models\User;
use App\Models\VlessExternalSubscription;
use App\Models\VlessExternalSubscriptionConfig;
use App\Models\XrayCustomConfig;
use App\Models\XrayCustomConfigGeodata;
use App\Models\XrayCustomConfigOutboundGroup;
use App\Http\Resources\XraySiteRoutingResource;
use App\Models\XrayRouting;
use App\Models\XrayRoutingDnsSettings;
use App\Models\XrayRoutingGeodata;
use App\Repositories\SubscriptionTypeRepository;
use App\Repositories\XrayCustomConfigRoutingRepository;
use App\Services\ConfigGroupAssignmentService;
use App\Services\SubscriptionMetadataService;
use App\Services\Subscriptions\XrayCustomConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class XrayCustomConfigController extends Controller
{
    public function __construct(
        private readonly ConfigGroupAssignmentService $configGroupAssignment,
        private readonly XrayCustomConfigRoutingRepository $routingRepository,
        private readonly SubscriptionTypeRepository $subscriptionTypes,
    ) {}

    public function index(ConfigurationCatalog $catalog): \Inertia\Response
    {
        return $this->inertia('XrayCustomConfigs/Index', [
            'create_page_url' => route('xray-custom-configs.create'),
            'sources' => $catalog->sources(),
            'tools' => [
                ['name' => 'Управление прокси', 'url' => route('proxies.index')],
                ['name' => 'Управление внешними подписками', 'url' => route('vless-external-subscriptions.index')],
                ['name' => 'Маршрутизация', 'url' => route('xray-routings.index')],
                ['name' => 'Геоданные', 'url' => route('xray-geodata.index')],
                ['name' => 'Общие настройки JSON', 'url' => route('xray-global-config.edit')],
                ['name' => 'Группы в клиенте', 'url' => route('config-groups.index')],
                ['name' => 'Каскады HAProxy', 'url' => route('proxy-groups.index')],
                ['name' => 'Проверка узлов', 'url' => route('xray-inbound-health.index')],
                ['name' => 'Ключи пользователей', 'url' => route('xray-configs.index')],
                ['name' => 'Порядок старой выдачи', 'url' => route('servers.connect-order')],
            ],
            'configs' => XrayCustomConfig::query()->with(['dnsSettings', 'geodata', 'clientGeodata', 'userAssignments', 'configGroups'])->latest('id')->get()->map(
                fn (XrayCustomConfig $config): array => $this->payload($config)
            )->values(),
        ]);
    }

    public function create(Request $request, ConfigurationCatalog $catalog): \Inertia\Response
    {
        return $this->inertia('XrayCustomConfigs/Form', [
            ...$this->formProps(),
            'mode' => 'create',
            'submit_url' => route('xray-custom-configs.store'),
            'method' => 'post',
            'config' => [
                'sort_order' => (int) XrayCustomConfig::query()->max('sort_order') + 1,
                'is_active' => true,
                'is_public' => true,
                'is_free' => false,
                'user_ids' => [],
                ...$catalog->prefill((string) $request->query('type', ''), $request->integer('source')),
            ],
            'create_dns_url' => route('xray-dns-settings.store'),
            'create_geodata_url' => route('xray-geodata.store'),
        ]);
    }

    public function store(UpdateXrayCustomConfigRequest $request): RedirectResponse
    {
        /** @var XrayCustomConfigData $data */
        $data = $request->toDto();
        $config = $this->saveConfig(new XrayCustomConfig, $data);

        return redirect()->route('xray-custom-configs.edit', $config)->with('success', 'Пользовательская конфигурация Xray создана.');
    }

    public function duplicate(XrayCustomConfig $xrayCustomConfig): RedirectResponse
    {
        $copy = DB::transaction(function () use ($xrayCustomConfig): XrayCustomConfig {
            $source = $xrayCustomConfig->load(['clientGeodata', 'outboundGroups', 'siteRoutings']);
            $copy = $source->replicate();
            $copy->name = $source->name.' (копия)';
            $copy->slug = $this->duplicateSlug($source->slug);
            $copy->is_active = false;
            $copy->include_in_legacy = false;
            $copy->sort_order = (int) XrayCustomConfig::query()->max('sort_order') + 1;
            $copy->save();

            foreach ($source->clientGeodata as $mapping) {
                $copy->clientGeodata()->create([
                    'client_key' => $mapping->client_key,
                    'geodata_id' => $mapping->geodata_id,
                ]);
            }

            $groupsById = [];
            foreach ($source->outboundGroups as $group) {
                $groupCopy = $group->replicate(['fallback_group_id']);
                $groupCopy->xray_custom_config_id = $copy->id;
                $groupCopy->fallback_group_id = null;
                $groupCopy->save();
                $groupsById[$group->id] = $groupCopy;
            }

            foreach ($source->outboundGroups as $group) {
                if ($group->fallback_group_id !== null && isset($groupsById[$group->fallback_group_id])) {
                    $groupsById[$group->id]->fallback_group_id = $groupsById[$group->fallback_group_id]->id;
                    $groupsById[$group->id]->save();
                }
            }

            $this->routingRepository->copy($source, $copy);

            return $copy;
        });

        return redirect()->route('xray-custom-configs.edit', $copy)->with('success', 'Копия конфигурации Xray создана.');
    }

    private function duplicateSlug(string $slug): string
    {
        $baseSlug = $slug.'-copy';
        $duplicateSlug = $baseSlug;
        $suffix = 2;
        $existingSlugs = XrayCustomConfig::query()
            ->where('slug', 'like', $baseSlug.'%')
            ->pluck('slug')
            ->all();

        while (in_array($duplicateSlug, $existingSlugs, true)) {
            $duplicateSlug = $baseSlug.'-'.$suffix;
            $suffix++;
        }

        return $duplicateSlug;
    }

    public function edit(XrayCustomConfig $xrayCustomConfig)
    {
        $xrayCustomConfig->load(['outboundGroups.fallbackGroup', 'siteRoutings', 'clientGeodata', 'userAssignments', 'configGroups']);

        return $this->inertia('XrayCustomConfigs/Form', [
            ...$this->formProps(),
            'mode' => 'edit',
            'submit_url' => route('xray-custom-configs.update', $xrayCustomConfig),
            'method' => 'put',
            'config' => $this->payload($xrayCustomConfig),
            'create_dns_url' => route('xray-dns-settings.store'),
            'create_geodata_url' => route('xray-geodata.store'),
        ]);
    }

    public function update(UpdateXrayCustomConfigRequest $request, XrayCustomConfig $xrayCustomConfig): RedirectResponse
    {
        /** @var XrayCustomConfigData $data */
        $data = $request->toDto();
        $this->saveConfig($xrayCustomConfig, $data);

        return redirect()->back()->with('success', 'Пользовательская конфигурация Xray обновлена.');
    }

    private function saveConfig(XrayCustomConfig $config, XrayCustomConfigData $data): XrayCustomConfig
    {
        return DB::transaction(function () use ($config, $data): XrayCustomConfig {
            $config->fill($this->configAttributes($data))->save();
            $this->syncUserAssignments($config, $data->user_ids);
            $this->configGroupAssignment->assign($config, $data->group_id);
            $this->syncGroups($config, $data);
            $this->routingRepository->sync($config, $data->site_routing_ids);

            return $config;
        });
    }

    private function configAttributes(XrayCustomConfigData $data): array
    {
        return Arr::except($data->toArray(), ['user_ids', 'group_id', 'geodata_by_client', 'outbound_groups', 'site_routing_ids']);
    }

    public function preview(
        Request $request,
        XrayCustomConfig $xrayCustomConfig,
        XrayCustomConfigService $service,
    ): JsonResponse {
        $user = $this->previewUser($request);

        $result = $service->build($user, $xrayCustomConfig, $this->clientKey($request->query('app')), includeConfigGroup: true);

        return $this->previewResponse($result, $user);
    }

    public function previewDraft(
        UpdateXrayCustomConfigRequest $request,
        XrayCustomConfigService $service,
        ?XrayCustomConfig $xrayCustomConfig = null,
    ): JsonResponse {
        /** @var XrayCustomConfigData $data */
        $data = $request->toDto();
        $config = new XrayCustomConfig($this->configAttributes($data));
        $this->setDraftGroups($config, $data);
        $config->setRelation('siteRoutings', $this->routingRepository->forDraft($config, $xrayCustomConfig, $data->site_routing_ids));
        $config->setRelation('clientGeodata', collect($data->geodata_by_client)
            ->filter(static fn (mixed $id): bool => $id !== null)
            ->map(fn (mixed $id, string $clientKey): XrayCustomConfigGeodata => new XrayCustomConfigGeodata([
                'client_key' => $clientKey,
                'geodata_id' => (int) $id,
            ]))
            ->values());
        $config->load(['dnsSettings', 'geodata']);
        $config->setRelation('configGroups', ConfigGroup::query()->whereKey($data->group_id ?? 0)->get());

        $user = $this->previewUser($request);

        $result = $service->build($user, $config, $this->clientKey($request->query('app')), includeConfigGroup: true);

        return $this->previewResponse($result, $user);
    }

    private function previewResponse(SubscriptionBuildResult $result, User $user): JsonResponse
    {
        $isUri = $result->fileExtension === 'txt';

        return response()->json([
            'user_id' => $user->id,
            'format' => $isUri ? 'uri' : 'json',
            'content' => $isUri ? base64_decode($result->content, true) : json_decode($result->content, false, flags: JSON_THROW_ON_ERROR),
        ]);
    }

    public function connect(
        Request $request,
        XrayCustomConfig $xrayCustomConfig,
        XrayCustomConfigService $service,
        SubscriptionMetadataService $metadataService,
    ) {
        if (! $xrayCustomConfig->is_active) {
            abort(404);
        }

        $credentials = $this->credentials($request);
        $user = $credentials === null
            ? null
            : User::query()->whereTelegramId($credentials['tg'])->find($credentials['id']);

        if ($user === null) {
            return null;
        }

        if (! $user->is_health_check_user
            && ! $xrayCustomConfig->is_public
            && ! $xrayCustomConfig->userAssignments()->where('user_id', $user->id)->exists()) {
            abort(404);
        }

        $result = $service->build($user, $xrayCustomConfig, $this->clientKey($request->query('app')));
        $response = response($request->boolean('base64') && $result->fileExtension !== 'txt' ? base64_encode($result->content) : $result->content);

        foreach ($metadataService->buildHeaders(
            $user,
            $result->fileExtension,
            $result->contentType,
            (string) $xrayCustomConfig->name,
            true,
            true,
            true,
            '1',
        ) as $name => $value) {
            $response->header($name, $value);
        }

        return $response;
    }

    public function storeDnsSettings(StoreXrayDnsSettingsRequest $request): JsonResponse
    {
        $data = $request->toDto();

        $settings = XrayRoutingDnsSettings::query()->create([
            ...$data->toModelAttributes(),
            'is_active' => true,
        ]);

        $this->unsetOtherDefaultDnsSettings($settings);

        return response()->json(['resource' => $this->dnsSettingsPayload($settings)]);
    }

    public function updateDnsSettings(
        StoreXrayDnsSettingsRequest $request,
        XrayRoutingDnsSettings $xrayRoutingDnsSettings,
    ): JsonResponse {
        $data = $request->toDto();
        $xrayRoutingDnsSettings->fill($data->toModelAttributes())->save();
        $this->unsetOtherDefaultDnsSettings($xrayRoutingDnsSettings);

        return response()->json(['resource' => $this->dnsSettingsPayload($xrayRoutingDnsSettings)]);
    }

    private function unsetOtherDefaultDnsSettings(XrayRoutingDnsSettings $settings): void
    {
        if ($settings->is_default) {
            XrayRoutingDnsSettings::query()
                ->where('id', '!=', $settings->id)
                ->update(['is_default' => false]);
        }
    }

    /** @return array<string, mixed> */
    private function dnsSettingsPayload(XrayRoutingDnsSettings $settings): array
    {
        return [
            'id' => $settings->id,
            'name' => $settings->name,
            'description' => $settings->description,
            'servers' => $settings->servers,
            'query_strategy' => $settings->query_strategy,
            'enable_parallel_query' => $settings->enable_parallel_query,
            'is_default' => $settings->is_default,
            'update_url' => route('xray-dns-settings.update', $settings),
        ];
    }

    /** @return array<string, mixed> */
    private function formProps(): array
    {
        return [
            'groups' => ConfigGroup::query()->ordered()->get(['id', 'name'])->map(fn (ConfigGroup $group): array => [
                'id' => (int) $group->id,
                'name' => (string) $group->name,
            ])->all(),
            'dns_settings' => XrayRoutingDnsSettings::query()->active()->latest('id')->get()
                ->map(fn (XrayRoutingDnsSettings $settings): array => $this->dnsSettingsPayload($settings))
                ->values(),
            'geodata' => XrayRoutingGeodata::query()->active()->latest('id')->get(['id', 'name']),
            'users' => User::query()
                ->whereNull('is_health_check_user')
                ->orderBy('id')
                ->get(['id', 'name', 'telegram', 'telegram_id'])
                ->map(fn (User $user): array => [
                    'id' => $user->id,
                    'full_name' => $user->full_name,
                    'telegram_id' => $user->telegram_id,
                ])
                ->values(),
            'site_routings' => XraySiteRoutingResource::collection(XrayRouting::query()->ordered()->get())->resolve(),
            'create_site_routing_url' => route('xray-site-routings.store'),
            'targets' => [
                'servers' => Server::query()->whereHas('xrayInbounds')->with([
                    'xrayInbounds' => fn ($query) => $query->select('id', 'server_id', 'external_id', 'params'),
                ])->ordered()->get()->map(fn (Server $server): array => [
                    'id' => $server->id,
                    'name' => $server->name,
                    'xray_inbounds' => $server->xrayInbounds->map(fn ($inbound): array => [
                        'id' => $inbound->id,
                        'external_id' => $inbound->external_id,
                        'protocol' => (string) data_get($inbound->params, 'protocol', ''),
                        'remark' => (string) data_get($inbound->params, 'remark', ''),
                    ])->values()->all(),
                ])->values()->all(),
                'external_subscriptions' => VlessExternalSubscription::query()->with('configs:id,vless_external_subscription_id,name')
                    ->ordered()->get(['id', 'name']),

                'proxies' => Proxy::query()->with('server:id,name')->orderBy('server_id')->orderBy('sort_order')->get(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function payload(XrayCustomConfig $config): array
    {
        return [
            'id' => $config->id,
            'name' => $config->name,
            'configuration_type' => $config->configuration_type,
            'output_format' => $config->output_format,
            'preserve_source_json' => $config->preserve_source_json,
            'include_in_legacy' => $config->include_in_legacy,
            'subtitle' => $config->subtitle,
            'slug' => $config->slug,
            'description' => $config->description,
            'dns_settings_id' => $config->dns_settings_id,
            'geodata_id' => $config->geodata_id,
            'geodata_by_client' => $config->relationLoaded('clientGeodata')
                ? $config->clientGeodata->mapWithKeys(fn ($mapping): array => [(string) $mapping->client_key => (int) $mapping->geodata_id])->all()
                : [],
            'xray_inbound_ids' => $config->xray_inbound_ids ?? [],
            'external_subscription_config_ids' => $config->external_subscription_config_ids ?? [],
            'external_subscription_ids' => $config->external_subscription_ids
                ?? $this->subscriptionIdsForConfigIds($config->external_subscription_config_ids ?? []),
            'proxy_ids' => $config->proxy_ids ?? [],
            'site_routing_ids' => $config->relationLoaded('siteRoutings') ? $config->siteRoutings->modelKeys() : [],
            'base_settings' => $config->base_settings ?? [],
            'outbound_groups' => $config->relationLoaded('outboundGroups')
                ? $config->outboundGroups->map(fn ($group): array => [
                    'name' => $group->name,
                    'tag' => $group->tag,
                    'strategy' => $group->strategy?->value ?? (string) $group->strategy,
                    'fallback_group_tag' => $group->fallbackGroup?->tag,
                    'xray_inbound_ids' => $group->xray_inbound_ids ?? [],
                    'external_subscription_config_ids' => $group->external_subscription_config_ids ?? [],
                    'external_subscription_ids' => $group->external_subscription_ids
                        ?? $this->subscriptionIdsForConfigIds($group->external_subscription_config_ids ?? []),
                    'proxy_ids' => $group->proxy_ids ?? [],
                    'strategy_settings' => $group->strategy_settings ?? [],
                    'sort_order' => $group->sort_order,
                    'is_active' => $group->is_active,
                ])->values()->all()
                : [],
            'is_active' => $config->is_active,
            'is_public' => $config->is_public,
            'is_free' => $config->is_free,
            'user_ids' => $config->relationLoaded('userAssignments')
                ? $config->userAssignments->pluck('user_id')->map(static fn ($id): int => (int) $id)->all()
                : [],
            'sort_order' => $config->sort_order,
            'group_name' => $config->relationLoaded('configGroups') ? $config->configGroups->first()?->name : null,
            'group_id' => $config->relationLoaded('configGroups') ? $config->configGroups->first()?->id : $config->configGroups()->value('config_groups.id'),
            'dns_settings' => $config->relationLoaded('dnsSettings') && $config->dnsSettings !== null
                ? ['id' => $config->dnsSettings->id, 'name' => $config->dnsSettings->name]
                : null,
            'geodata' => $config->relationLoaded('geodata') && $config->geodata !== null
                ? ['id' => $config->geodata->id, 'name' => $config->geodata->name]
                : null,
            'connect_url' => route('vless.custom-connect', $config),
            'links' => [
                'edit' => route('xray-custom-configs.edit', $config),
                'duplicate' => route('xray-custom-configs.duplicate', $config),
            ],
        ];
    }


    /** @param array<int, int> $userIds */
    private function syncUserAssignments(XrayCustomConfig $config, array $userIds): void
    {
        // The editor can hold a stale manual-assignment list while an active Free type owns a source binding.
        $userIds = array_values(array_unique([
            ...array_map('intval', $userIds),
            ...$this->subscriptionTypes->requiredPublicSourceUserIds($config),
        ]));

        $assignments = $config->userAssignments();
        if ($userIds === []) {
            $assignments->delete();

            return;
        }

        $assignments->whereNotIn('user_id', $userIds)->delete();

        $existingUserIds = $config->userAssignments()
            ->whereIn('user_id', $userIds)
            ->pluck('user_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        $missingUserIds = array_values(array_diff($userIds, $existingUserIds));

        if ($missingUserIds === []) {
            return;
        }

        $timestamp = now();
        DB::table('xray_custom_config_user')->insertOrIgnore(array_map(
            static fn (int $userId): array => [
                'xray_custom_config_id' => $config->id,
                'user_id' => $userId,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
            $missingUserIds,
        ));
    }

    /** @return array{tg:string,id:int}|null */
    private function credentials(Request $request): ?array
    {
        $tg = $request->query('tg');
        $id = $request->query('i');

        if (! is_string($tg) || ! is_string($id) || $tg === '' || $id === '') {
            return null;
        }

        try {
            return ['tg' => (string) Crypt::decryptString($tg), 'id' => (int) Crypt::decryptString($id)];
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }
    }

    private function previewUser(Request $request): User
    {
        if ($request->input('preview_mode', 'admin') === 'admin') {
            return User::query()
                ->where('is_admin', true)
                ->where('is_active', true)
                ->orderBy('id')
                ->firstOrFail();
        }

        return User::query()
            ->where('is_active', true)
            ->findOrFail($request->integer('user_id'));
    }

    private function clientKey(mixed $app): string
    {
        $client = is_string($app) ? mb_strtolower(trim($app)) : '';

        return in_array($client, ['incy', 'happ', 'v2raytun'], true) ? $client : 'other';
    }

    private function syncGroups(XrayCustomConfig $config, XrayCustomConfigData $data): void
    {
        $config->outboundGroups()->delete();
        $config->clientGeodata()->delete();

        foreach ($data->geodata_by_client as $clientKey => $geodataId) {
            if ($geodataId !== null && in_array($clientKey, ['incy', 'happ', 'v2raytun', 'other'], true)) {
                $config->clientGeodata()->create([
                    'client_key' => $clientKey,
                    'geodata_id' => $geodataId,
                ]);
            }
        }
        $groupsByTag = [];

        foreach ($data->outbound_groups as $index => $group) {
            $created = $config->outboundGroups()->create([
                'name' => (string) ($group['name'] ?? 'Group '.($index + 1)),
                'tag' => (string) ($group['tag'] ?? 'group-'.($index + 1)),
                'strategy' => (string) ($group['strategy'] ?? 'roundRobin'),
                'xray_inbound_ids' => $this->selectedGroupIds($group['xray_inbound_ids'] ?? [], $data->xray_inbound_ids),
                'external_subscription_config_ids' => $this->selectedGroupIds(
                    $group['external_subscription_config_ids'] ?? [],
                    $data->external_subscription_config_ids,
                ),
                'external_subscription_ids' => $this->selectedGroupIds(
                    $group['external_subscription_ids'] ?? [],
                    $data->external_subscription_ids,
                ),
                'proxy_ids' => $this->selectedGroupIds($group['proxy_ids'] ?? [], $data->proxy_ids),
                'strategy_settings' => $group['strategy_settings'] ?? [],
                'sort_order' => (int) ($group['sort_order'] ?? $index),
                'is_active' => (bool) ($group['is_active'] ?? true),
            ]);
            $groupsByTag[(string) $created->tag] = $created;
        }

        foreach ($data->outbound_groups as $index => $group) {
            $created = $groupsByTag[(string) ($group['tag'] ?? 'group-'.($index + 1))] ?? null;
            $fallback = $groupsByTag[(string) ($group['fallback_group_tag'] ?? '')] ?? null;
            if ($created !== null && $fallback !== null) {
                $created->update(['fallback_group_id' => $fallback->id]);
            }
        }

    }

    /**
     * @param array<int, int> $selectedIds
     * @return array<int, int>
     */
    private function selectedGroupIds(mixed $groupIds, array $selectedIds): array
    {
        if (! is_array($groupIds)) {
            return [];
        }

        $selectedIdSet = array_fill_keys(array_map('intval', $selectedIds), true);
        $groupIds = array_filter(
            $groupIds,
            static fn (mixed $id): bool => (is_int($id) || (is_string($id) && ctype_digit($id)))
                && isset($selectedIdSet[(int) $id]),
        );

        return array_values(array_unique(array_filter(
            array_map('intval', $groupIds),
            static fn (int $id): bool => $id > 0,
        )));
    }

    private function setDraftGroups(XrayCustomConfig $config, XrayCustomConfigData $data): void
    {
        $groups = [];
        $groupsByTag = [];

        foreach ($data->outbound_groups as $index => $group) {
            $model = new XrayCustomConfigOutboundGroup([
                'name' => (string) ($group['name'] ?? 'Group '.($index + 1)),
                'tag' => (string) ($group['tag'] ?? 'group-'.($index + 1)),
                'strategy' => (string) ($group['strategy'] ?? 'roundRobin'),
                'xray_inbound_ids' => $group['xray_inbound_ids'] ?? [],
                'external_subscription_config_ids' => $group['external_subscription_config_ids'] ?? [],
                'external_subscription_ids' => $group['external_subscription_ids'] ?? [],
                'proxy_ids' => $group['proxy_ids'] ?? [],
                'strategy_settings' => $group['strategy_settings'] ?? [],
                'sort_order' => (int) ($group['sort_order'] ?? $index),
                'is_active' => (bool) ($group['is_active'] ?? true),
            ]);
            $groups[] = $model;
            $groupsByTag[(string) $model->tag] = $model;
        }

        foreach ($data->outbound_groups as $index => $group) {
            $model = $groupsByTag[(string) ($group['tag'] ?? 'group-'.($index + 1))] ?? null;
            $fallback = $groupsByTag[(string) ($group['fallback_group_tag'] ?? '')] ?? null;
            if ($model !== null) {
                $model->setRelation('fallbackGroup', $fallback);
            }
        }

        $config->setRelation('outboundGroups', collect($groups)->sortBy('sort_order')->values());
    }

    /** @param array<int, int|string> $configIds */
    private function subscriptionIdsForConfigIds(array $configIds): array
    {
        if ($configIds === []) {
            return [];
        }

        return VlessExternalSubscriptionConfig::query()
            ->whereIn('id', array_map('intval', $configIds))
            ->pluck('vless_external_subscription_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }
}
