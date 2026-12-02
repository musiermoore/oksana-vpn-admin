<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\DTOs\XrayRouting\XraySiteRoutingData;
use App\Enums\XrayRoutingOutbound;
use App\Http\Requests\XrayRouting\SaveXraySiteRoutingRequest;
use App\Http\Resources\XraySiteRoutingResource;
use App\Models\XrayRouting;
use Illuminate\Http\JsonResponse;

class XraySiteRoutingController extends Controller
{
    public function store(SaveXraySiteRoutingRequest $request): JsonResponse
    {
        /** @var XraySiteRoutingData $data */
        $data = $request->toData();
        $routing = XrayRouting::query()->create([
            'name' => $data->name,
            'source' => 'custom_site',
            'is_active' => $data->isActive,
            'rules' => $data->rules,
        ]);

        return response()->json(['resource' => new XraySiteRoutingResource($routing)], 201);
    }

    public function update(SaveXraySiteRoutingRequest $request, XrayRouting $xrayRouting): JsonResponse
    {
        /** @var XraySiteRoutingData $data */
        $data = $request->toData();
        $attributes = ['name' => $data->name, 'is_active' => $data->isActive, 'rules' => $data->rules];

        if ($xrayRouting->outbound !== null) {
            $rule = $data->rules[0];
            $attributes['outbound'] = XrayRoutingOutbound::from($rule['outboundTag'] === 'block' ? 'blocked' : $rule['outboundTag']);
            unset($rule['outboundTag'], $rule['type']);
            $attributes['rules'] = $rule;
        }

        $xrayRouting->update($attributes);

        return response()->json(['resource' => new XraySiteRoutingResource($xrayRouting)]);
    }
}
