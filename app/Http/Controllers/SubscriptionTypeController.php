<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Subscription\PreviewSubscriptionTypeRequest;
use App\Http\Requests\Subscription\SaveSubscriptionTypeRequest;
use App\Models\Proxy;
use App\Models\Server;
use App\Models\SubscriptionType;
use App\Models\SubscriptionTypeItem;
use App\Models\User;
use App\Models\VlessExternalSubscription;
use App\Models\XrayCustomConfig;
use App\Models\XrayRoutingGeodata;
use App\Services\Geodata\IncyGeodataHeader;
use App\Services\Crud\SubscriptionTypeCrudService;
use App\Services\SubscriptionResponseHeaders;
use App\Services\Subscriptions\StaticFreeXrayProfiles;
use App\Services\Subscriptions\SubscriptionTypePreviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response as InertiaResponse;
use RuntimeException;

final class SubscriptionTypeController extends Controller
{
    public function index(SubscriptionTypeCrudService $types): InertiaResponse
    {
        return $this->inertia('SubscriptionTypes/Index', [
            'types' => $types->ordered()->map(fn (SubscriptionType $type): array => [
                'id' => (int) $type->id,
                'name' => (string) $type->name,
                'slug' => (string) $type->slug,
                'kind_label' => match ($type->kind) {
                    SubscriptionType::KIND_CONNECT_V2 => 'V2 — JSON',
                    SubscriptionType::KIND_CONNECT_FREE => 'Free',
                    default => 'V1 — Connect',
                },
                'format' => (string) $type->format,
                'is_active' => (bool) $type->is_active,
                'requires_user_token' => (bool) $type->requires_user_token,
                'is_system' => (bool) $type->is_system,
                'items_count' => $type->items->count(),
            ])->values()->all(),
        ]);
    }

    public function create(StaticFreeXrayProfiles $staticFreeXray): InertiaResponse
    {
        return $this->inertia('SubscriptionTypes/Create', [
            'catalog' => $this->sourceCatalog($staticFreeXray),
            'free_source_accounts' => $this->freeSourceAccounts(),
            'default_response_headers' => SubscriptionResponseHeaders::defaults(),
            'incy_geodata_options' => $this->incyGeodataOptions(),
        ]);
    }

    public function edit(SubscriptionType $subscriptionType, StaticFreeXrayProfiles $staticFreeXray): InertiaResponse
    {
        return $this->inertia('SubscriptionTypes/Edit', [
            'type' => $this->typeData($subscriptionType->load('items')),
            'catalog' => $this->sourceCatalog($staticFreeXray, $subscriptionType),
            'free_source_accounts' => $this->freeSourceAccounts(),
            'default_response_headers' => SubscriptionResponseHeaders::defaults(),
            'incy_geodata_options' => $this->incyGeodataOptions($subscriptionType),
        ]);
    }

    public function store(SaveSubscriptionTypeRequest $request, SubscriptionTypeCrudService $types): RedirectResponse
    {
        $type = $types->create($request->toData());

        return redirect()->route('subscription-types.edit', $type)
            ->with('success', 'Тип подписки создан.');
    }

    public function update(
        SaveSubscriptionTypeRequest $request,
        SubscriptionType $subscriptionType,
        SubscriptionTypeCrudService $types,
    ): RedirectResponse {
        $types->update($subscriptionType, $request->toData());

        return redirect()->route('subscription-types.edit', $subscriptionType)
            ->with('success', 'Настройки подписки сохранены.');
    }

    public function destroy(SubscriptionType $subscriptionType, SubscriptionTypeCrudService $types): RedirectResponse
    {
        try {
            $types->delete($subscriptionType);
        } catch (RuntimeException $exception) {
            return redirect()->back()->with('error', $exception->getMessage());
        }

        return redirect()->route('subscription-types.index')->with('success', 'Тип подписки удалён.');
    }

    public function searchUsers(Request $request, SubscriptionTypePreviewService $previews): JsonResponse
    {
        $search = $request->query('search', '');

        return response()->json([
            'users' => $previews->searchUsers(is_string($search) ? mb_substr($search, 0, 100) : ''),
        ]);
    }

    public function preview(
        PreviewSubscriptionTypeRequest $request,
        SubscriptionType $subscriptionType,
        SubscriptionTypePreviewService $previews,
    ): JsonResponse {
        return response()->json($previews->preview($request->toData()));
    }

    public function previewDraft(
        PreviewSubscriptionTypeRequest $request,
        SubscriptionTypePreviewService $previews,
    ): JsonResponse {
        return response()->json($previews->preview($request->toData()));
    }

    /** @return array<string, mixed> */
    private function typeData(SubscriptionType $type): array
    {
        return [
            'id' => (int) $type->id,
            'name' => (string) $type->name,
            'slug' => (string) $type->slug,
            'kind' => (string) $type->kind,
            'format' => (string) $type->format,
            'is_active' => (bool) $type->is_active,
            'requires_user_token' => (bool) $type->requires_user_token,
            'free_source_user_id' => $type->free_source_user_id,
            'incy_geodata_id' => $type->incy_geodata_id,
            'show_expired_placeholder' => (bool) $type->show_expired_placeholder,
            'response_headers' => $type->response_headers ?? SubscriptionResponseHeaders::defaults(),
            'is_system' => (bool) $type->is_system,
            'items' => $type->items->map(fn ($item): array => [
                'source_type' => (string) $item->source_type,
                'source_id' => (int) $item->source_id,
                'sort_order' => (int) $item->sort_order,
                'is_free' => (bool) $item->is_free,
                'is_enabled' => (bool) $item->is_enabled,
            ])->values()->all(),
        ];
    }

    /** @return list<array{value:int,label:string}> */
    private function incyGeodataOptions(?SubscriptionType $type = null): array
    {
        $header = app(IncyGeodataHeader::class);
        $options = XrayRoutingGeodata::query()->active()->whereDoesntHave('testGrant')->orderBy('name')->get()
            ->filter(fn (XrayRoutingGeodata $source): bool => $header->configuredPair($source) !== null)
            ->map(fn (XrayRoutingGeodata $source): array => ['value' => (int) $source->id, 'label' => $source->name])->values();
        if ($type?->incy_geodata_id !== null && ! $options->contains('value', $type->incy_geodata_id)) {
            $options->push(['value' => $type->incy_geodata_id, 'label' => 'Недоступный набор — выберите другой']);
        }

        return $options->all();
    }

    /** @return list<array{value:int,label:string}> */
    private function freeSourceAccounts(): array
    {
        return User::query()->freeSourceAccounts()->orderBy('name')->orderBy('id')->get(['id', 'name'])
            ->map(fn (User $user): array => ['value' => (int) $user->id, 'label' => $user->name.' #'.$user->id])
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function sourceCatalog(StaticFreeXrayProfiles $staticFreeXray, ?SubscriptionType $type = null): array
    {
        $legacySourceIds = static fn (string $sourceType): array => $type?->items
            ->where('source_type', $sourceType)->pluck('source_id')->all() ?? [];
        $servers = Server::query()
            ->whereIn('id', $legacySourceIds(SubscriptionTypeItem::SOURCE_SERVER))
            ->ordered()
            ->get(['id', 'name', 'code', 'is_active']);
        $proxies = Proxy::query()
            ->whereIn('id', $legacySourceIds(SubscriptionTypeItem::SOURCE_PROXY))
            ->with('server:id,name')
            ->orderBy('server_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
        $externalSubscriptions = VlessExternalSubscription::query()
            ->ordered()
            ->get(['id', 'name', 'is_active', 'is_ready', 'is_free']);
        $customConfigs = XrayCustomConfig::query()
            ->ordered()
            ->get(['id', 'name', 'is_active', 'is_public', 'is_free', 'configuration_type', 'output_format']);
        $staticCustomConfigs = $staticFreeXray->checkConfigs($customConfigs->modelKeys());

        return [
            ...$servers->map(fn (Server $server): array => [
                'source_type' => 'server',
                'source_id' => (int) $server->id,
                'name' => (string) $server->name,
                'detail' => (string) $server->code,
                'group' => 'Серверы',
                'active' => (bool) $server->is_active,
                'is_free' => false,
                'edit_url' => route('servers.edit', $server),
            ])->all(),
            ...$proxies->map(fn (Proxy $proxy): array => [
                'source_type' => 'proxy',
                'source_id' => (int) $proxy->id,
                'name' => (string) $proxy->name,
                'detail' => (string) ($proxy->server?->name ?? 'Сервер не назначен'),
                'group' => 'Прокси',
                'active' => (bool) $proxy->is_ready,
                'is_free' => false,
                'edit_url' => route('proxies.edit', $proxy),
            ])->all(),
            ...$externalSubscriptions->map(fn (VlessExternalSubscription $subscription): array => [
                'source_type' => 'external_subscription',
                'source_id' => (int) $subscription->id,
                'name' => (string) $subscription->name,
                'detail' => $subscription->is_free ? 'Бесплатная' : 'Платная',
                'group' => 'Внешние подписки',
                'active' => (bool) $subscription->is_active,
                'ready' => (bool) $subscription->is_ready,
                'is_free' => (bool) $subscription->is_free,
                'edit_url' => route('vless-external-subscriptions.edit', $subscription),
            ])->all(),
            ...$customConfigs->map(fn (XrayCustomConfig $config): array => [
                'source_type' => 'xray_custom_config',
                'source_id' => (int) $config->id,
                'name' => (string) $config->name,
                'detail' => strtoupper($config->output_format).' · '.($config->is_public ? 'Общая' : 'Назначается пользователям'),
                'group' => 'Конфигурации',
                'output_format' => $config->output_format,
                'configuration_type' => $config->configuration_type,
                'active' => (bool) $config->is_active,
                'is_free' => (bool) $config->is_free,
                'is_public' => (bool) $config->is_public,
                'can_publish_static' => $staticCustomConfigs->has($config->id) && $staticCustomConfigs[$config->id]['reason'] === null,
                'needs_free_source_account' => in_array($staticCustomConfigs->get($config->id)['reason'] ?? null, ['local', 'proxy'], true),
                'static_publish_warning' => ($reason = $staticCustomConfigs->get($config->id)['reason'] ?? null) === null
                    ? null : $staticFreeXray->errorMessage($reason),
                'edit_url' => route('xray-custom-configs.edit', $config),
            ])->all(),
        ];
    }
}
