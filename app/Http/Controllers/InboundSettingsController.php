<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\XrayCustomConfig\UpdateInboundSettingsRequest;
use App\Models\XrayInbound;
use Illuminate\Http\RedirectResponse;

final class InboundSettingsController extends Controller
{
    public function edit(XrayInbound $inbound): \Inertia\Response
    {
        return $this->inertia('XrayCustomConfigs/InboundSettings', [
            'inbound' => [
                'id' => $inbound->id,
                'server' => $inbound->server?->name,
                'external_id' => $inbound->external_id,
                'name' => data_get($inbound->params, 'remark'),
                'protocol' => data_get($inbound->params, 'protocol'),
                'port' => data_get($inbound->params, 'port'),
                ...$inbound->only(['is_active', 'is_public', 'is_visible_in_connect', 'is_visible_in_connect_v2']),
            ],
            'submit_url' => route('inbound-settings.update', $inbound),
            'create_url' => route('xray-custom-configs.create', ['type' => 'inbound', 'source' => $inbound->id]),
            'order_url' => route('servers.connect-items', $inbound->server_id),
        ]);
    }

    public function update(UpdateInboundSettingsRequest $request, XrayInbound $inbound): RedirectResponse
    {
        $inbound->update($request->toData()->toArray());

        return back()->with('success', 'Настройки выдачи инбаунда сохранены.');
    }
}
