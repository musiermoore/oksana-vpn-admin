<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\DTOs\XrayGeodata\XrayGeodataData;
use App\Http\Requests\XrayGeodata\SaveXrayGeodataRequest;
use App\Models\XrayRoutingGeodata;
use App\Models\XrayGeodataBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class XrayGeodataController extends Controller
{
    public function index()
    {
        $geodata = XrayRoutingGeodata::query()
            ->with(['builder:id,geodata_id', 'testGrant:id,resource_id,profile_id'])->withCount(['customConfigs', 'externalSubscriptions', 'clientMappings'])
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->map(fn (XrayRoutingGeodata $resource): array => $this->payload($resource))
            ->values();

        return $this->inertia('XrayGeodata/Index', [
            'create_url' => route('xray-geodata.create'),
            'geodata' => $geodata,
            'builder_create_url' => auth()->user()?->is_admin ? route('xray-geodata.builders.create') : null,
            'builders' => auth()->user()?->is_admin ? XrayGeodataBuilder::query()->withCount('versions')->orderBy('name')->get()
                ->map(fn (XrayGeodataBuilder $builder): array => [
                    'id' => $builder->id, 'name' => $builder->name, 'published_version' => $builder->published_version,
                    'versions_count' => $builder->versions_count, 'auto_update' => $builder->auto_update,
                    'last_error' => $builder->last_error, 'edit_url' => route('xray-geodata.builders.edit', $builder),
                ]) : [],
        ]);
    }

    public function create()
    {
        return $this->inertia('XrayGeodata/Form', [
            'mode' => 'create',
            'submit_url' => route('xray-geodata.store'),
            'resource' => null,
        ]);
    }

    public function store(SaveXrayGeodataRequest $request): JsonResponse|RedirectResponse
    {
        /** @var XrayGeodataData $data */
        $data = $request->toData();
        $resource = XrayRoutingGeodata::query()->create($data->toModelAttributes());

        if ($request->expectsJson()) {
            return response()->json(['resource' => ['id' => $resource->id, 'name' => $resource->name]]);
        }

        return redirect()->route('xray-geodata.edit', $resource)
            ->with('success', 'Источник геоданных создан.');
    }

    public function edit(XrayRoutingGeodata $xrayRoutingGeodata)
    {
        if ($grant = $xrayRoutingGeodata->testGrant()->first()) {
            return redirect()->route('xray-custom-configs.edit', $grant->profile_id);
        }
        if ($builder = $xrayRoutingGeodata->builder()->first()) {
            return redirect()->route('xray-geodata.builders.edit', $builder);
        }
        $xrayRoutingGeodata->loadCount(['customConfigs', 'externalSubscriptions', 'clientMappings']);

        return $this->inertia('XrayGeodata/Form', [
            'mode' => 'edit',
            'submit_url' => route('xray-geodata.update', $xrayRoutingGeodata),
            'resource' => $this->payload($xrayRoutingGeodata),
        ]);
    }

    public function update(
        SaveXrayGeodataRequest $request,
        XrayRoutingGeodata $xrayRoutingGeodata,
    ): RedirectResponse {
        /** @var XrayGeodataData $data */
        $data = $request->toData();
        if ($xrayRoutingGeodata->builder()->exists() || $xrayRoutingGeodata->testGrant()->exists()) {
            return redirect()->back()->withErrors(['geodata' => 'Измените источник через конструктор.']);
        }
        $xrayRoutingGeodata->fill($data->toModelAttributes())->save();

        return redirect()->back()->with('success', 'Источник геоданных обновлён.');
    }

    public function destroy(XrayRoutingGeodata $xrayRoutingGeodata): RedirectResponse
    {
        if ($xrayRoutingGeodata->builder()->exists() || $xrayRoutingGeodata->testGrant()->exists() || $this->isInUse($xrayRoutingGeodata)) {
            return redirect()->back()->withErrors([
                'geodata' => 'Нельзя удалить источник геоданных, пока он выбран в конфигурациях или внешних подписках.',
            ]);
        }

        $xrayRoutingGeodata->delete();

        return redirect()->route('xray-geodata.index')->with('success', 'Источник геоданных удалён.');
    }

    private function isInUse(XrayRoutingGeodata $resource): bool
    {
        return $resource->customConfigs()->exists()
            || $resource->externalSubscriptions()->exists()
            || $resource->clientMappings()->exists();
    }

    /** @return array<string, mixed> */
    private function payload(XrayRoutingGeodata $resource): array
    {
        return [
            'id' => (int) $resource->id,
            'name' => $resource->name,
            'description' => $resource->description,
            'geoip_url' => $resource->geoip_url,
            'geosite_url' => $resource->geosite_url,
            'is_active' => (bool) $resource->is_active,
            'is_generated' => ($resource->relationLoaded('builder') && $resource->builder !== null)
                || ($resource->relationLoaded('testGrant') && $resource->testGrant !== null),
            'custom_configs_count' => (int) $resource->custom_configs_count,
            'external_subscriptions_count' => (int) $resource->external_subscriptions_count,
            'client_mappings_count' => (int) $resource->client_mappings_count,
            'links' => [
                'edit' => route('xray-geodata.edit', $resource),
                'destroy' => route('xray-geodata.destroy', $resource),
            ],
        ];
    }
}
