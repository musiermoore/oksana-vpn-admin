<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\XrayCustomConfig\DeleteXrayCustomConfigRequest;
use App\Models\XrayCustomConfig;
use App\Services\Crud\XrayCustomConfigDeletionService;
use Illuminate\Http\RedirectResponse;

final class XrayCustomConfigDeletionController extends Controller
{
    public function destroy(
        DeleteXrayCustomConfigRequest $request,
        XrayCustomConfig $xrayCustomConfig,
        XrayCustomConfigDeletionService $service,
    ): RedirectResponse {
        $service->delete($request->toData());

        return redirect()->route('xray-custom-configs.index')->with('success', 'Конфигурация удалена.');
    }
}
