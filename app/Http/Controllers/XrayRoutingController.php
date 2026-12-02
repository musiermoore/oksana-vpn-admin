<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\DTOs\XrayRouting\XrayRoutingImportData;
use App\DTOs\XrayRouting\XrayRoutingData;
use App\Enums\XrayRoutingOutbound;
use App\Http\Requests\XrayRouting\ImportXrayRoutingSettingsRequest;
use App\Http\Requests\XrayRouting\UpdateXrayRoutingRequest;
use App\Http\Resources\XraySiteRoutingResource;
use App\Models\XrayJsonSetting;
use App\Models\Proxy;
use App\Models\XrayRouting;
use App\Models\XrayInbound;
use App\Models\Server;
use App\Models\VlessExternalSubscription;
use App\Models\XrayCustomConfig;
use App\Services\Subscriptions\RoscomVpnJsonSettingsImporter;
use App\Support\XrayRuleMatchers;
use Illuminate\Http\RedirectResponse;
use Inertia\Response;
use RuntimeException;

class XrayRoutingController extends Controller
{
    public function index(): Response
    {
        $activeSettings = XrayJsonSetting::query()
            ->latestActive()
            ->first();

        $routings = XrayRouting::query()
            ->ordered()
            ->paginate(15)
            ->withQueryString();

        return $this->inertia('XrayRoutings/Index', [
            'import_url' => route('xray-routings.import'),
            'create_page_url' => route('xray-routings.create'),
            'active_settings' => $activeSettings ? [
                'id' => $activeSettings->id,
                'name' => $activeSettings->name,
                'source' => $activeSettings->source,
                'dns' => $activeSettings->dns,
                'routing' => $activeSettings->routing,
                'geodata' => $activeSettings->geodata,
                'imported_at' => $activeSettings->imported_at?->toDateTimeString(),
                'created_at' => $activeSettings->created_at?->toDateTimeString(),
            ] : null,
            'routings' => $routings->through(fn (XrayRouting $routing): array => [
                ...$this->routingPayload($routing),
                'links' => [
                    'edit' => route('xray-routings.edit', $routing),
                    'update' => route($routing->outbound === null ? 'xray-site-routings.update' : 'xray-routings.update', $routing),
                ],
            ])->toArray(),
        ]);
    }

    public function create()
    {
        return $this->inertia('XrayRoutings/Create', [
            ...$this->formProps(),
            'submit_url' => route('xray-routings.store'),
            'routing' => [
                'sort_order' => XrayRouting::query()->managed()->count(),
            ],
        ]);
    }

    public function store(UpdateXrayRoutingRequest $request): RedirectResponse
    {
        /** @var XrayRoutingData $data */
        $data = $request->toDto();

        XrayRouting::query()->create([...$data->toArray(), 'source' => 'manual']);

        return redirect()
            ->route('xray-routings.index')
            ->with('success', 'Правило маршрутизации Xray создано.');
    }

    public function edit(XrayRouting $xrayRouting): Response
    {
        $form = $xrayRouting->outbound === null
            ? [
                'index_url' => route('xray-routings.index'),
                'site_routing' => (new XraySiteRoutingResource($xrayRouting))->resolve(),
            ]
            : [
                ...$this->formProps(),
                'submit_url' => route('xray-routings.update', $xrayRouting),
                'routing' => $this->routingPayload($xrayRouting),
            ];

        return $this->inertia('XrayRoutings/Edit', [
            ...$form,
            'linked_configs' => $xrayRouting->customConfigs()
                ->get(['xray_custom_configs.id', 'xray_custom_configs.name', 'xray_custom_configs.is_active'])
                ->map(fn (XrayCustomConfig $config): array => [
                    'id' => $config->id,
                    'name' => $config->name,
                    'is_active' => $config->is_active,
                    'edit_url' => route('xray-custom-configs.edit', $config),
                ])->all(),
        ]);
    }

    public function import(
        ImportXrayRoutingSettingsRequest $request,
        RoscomVpnJsonSettingsImporter $importer
    ): RedirectResponse {
        /** @var XrayRoutingImportData $data */
        $data = $request->toDto();

        try {
            $importer->import($data->payload);
        } catch (RuntimeException $exception) {
            return redirect()
                ->route('xray-routings.index')
                ->withErrors(['settings_json' => $exception->getMessage()]);
        }

        return redirect()
            ->route('xray-routings.index')
            ->with('success', 'Настройки маршрутизации Xray импортированы.');
    }

    public function update(UpdateXrayRoutingRequest $request, XrayRouting $xrayRouting): RedirectResponse
    {
        abort_if($xrayRouting->outbound === null, 404);

        /** @var XrayRoutingData $data */
        $data = $request->toDto();

        $xrayRouting->update($data->toArray());

        return redirect()
            ->route('xray-routings.index')
            ->with('success', 'Правило маршрутизации Xray обновлено.');
    }

    /**
     * @return array<string, mixed>
     */
    private function formProps(): array
    {
        return [
            'index_url' => route('xray-routings.index'),
            'outbound_options' => collect(XrayRoutingOutbound::cases())
                ->map(fn (XrayRoutingOutbound $outbound): array => [
                    'label' => match ($outbound) {
                        XrayRoutingOutbound::Direct => 'Напрямую',
                        XrayRoutingOutbound::Proxy => 'Через прокси',
                        XrayRoutingOutbound::Blocked => 'Заблокировать',
                    },
                    'value' => $outbound->value,
                ])
                ->values()
                ->all(),
            'subscription_type_options' => [
                [
                    'label' => 'Стандартная подписка',
                    'value' => XrayRouting::SUBSCRIPTION_CONNECT,
                ],
                [
                    'label' => 'Новая подписка',
                    'value' => XrayRouting::SUBSCRIPTION_CONNECT_V2,
                ],
                [
                    'label' => 'Бесплатная подписка',
                    'value' => XrayRouting::SUBSCRIPTION_CONNECT_FREE,
                ],
                [
                    'label' => 'Подписка белых списков',
                    'value' => XrayRouting::SUBSCRIPTION_CONNECT_WL,
                ],
                [
                    'label' => 'Внешние подписки',
                    'value' => XrayRouting::SUBSCRIPTION_EXTERNAL,
                ],
            ],
            'target_tree' => [
                'servers' => $this->serverTargets(),
                'external_subscriptions' => $this->externalSubscriptionTargets(),
                'proxies' => $this->proxyTargets(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function routingPayload(XrayRouting $routing): array
    {
        return [
            'id' => $routing->id,
            'name' => $routing->name,
            'description' => $routing->description,
            'outbound' => $routing->outbound?->value,
            'subscription_types' => $routing->subscription_types,
            'xray_inbound_ids' => $routing->xray_inbound_ids,
            'external_subscription_config_ids' => $routing->external_subscription_config_ids,
            'proxy_ids' => $routing->proxy_ids,
            'is_global' => $routing->is_global,
            'rules' => $routing->outbound === null
                ? array_map(XrayRuleMatchers::sort(...), $routing->rules)
                : XrayRuleMatchers::sort($routing->rules),
            'sort_order' => $routing->sort_order,
            'is_active' => $routing->is_active,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function serverTargets(): array
    {
        return Server::query()
            ->where('is_active', true)
            ->whereHas('xrayInbounds', fn ($query) => $query->where('is_active', true))
            ->with([
                'xrayInbounds' => fn ($query) => $query
                    ->where('is_active', true)
                    ->select('id', 'server_id', 'external_id', 'sort_order', 'is_active', 'is_public')
                    ->ordered(),
            ])
            ->ordered()
            ->get()
            ->map(fn (Server $server): array => [
                'id' => $server->id,
                'name' => $server->name,
                'inbounds' => $server->xrayInbounds
                    ->map(fn ($inbound): array => [
                        'id' => $inbound->id,
                        'external_id' => $inbound->external_id,
                        'label' => 'Узел №'.$inbound->external_id,
                        'is_active' => $inbound->is_active,
                        'is_public' => $inbound->is_public,
                    ])
                    ->values(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function externalSubscriptionTargets(): array
    {
        return VlessExternalSubscription::query()
            ->where('is_active', true)
            ->where('is_ready', true)
            ->whereHas('configs')
            ->with(['configs' => fn ($query) => $query->orderBy('sort_order')->orderBy('id')])
            ->ordered()
            ->get()
            ->map(fn (VlessExternalSubscription $subscription): array => [
                'id' => $subscription->id,
                'name' => $subscription->name,
                'configs' => $subscription->configs
                    ->map(fn ($config): array => [
                        'id' => $config->id,
                        'name' => $config->name,
                        'protocol' => $config->protocol,
                    ])
                    ->values(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array{id:int,name:string,server_name:string|null,inbound_id:int|null}>
     */
    private function proxyTargets(): array
    {
        return Proxy::query()
            ->where('is_ready', true)
            ->whereHas('server', fn ($query) => $query->where('is_active', true))
            ->where(function ($query): void {
                $query->whereNull('xray_inbound_id')
                    ->orWhereHas('xrayInbound', fn ($inboundQuery) => $inboundQuery->where('is_active', true));
            })
            ->with('server:id,name')
            ->orderBy('server_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (Proxy $proxy): array => [
                'id' => (int) $proxy->id,
                'name' => (string) $proxy->name,
                'server_name' => $proxy->server?->name,
                'inbound_id' => $proxy->inbound_id,
            ])
            ->values()
            ->all();
    }
}
