<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\HealthCheck\UpdateInboundHealthCheckSettingsRequest;
use App\Http\Requests\HealthCheck\UpdateSubscriptionHealthTestsRequest;
use App\Jobs\SendSubscriptionHealthSummaryJob;
use App\Models\SubscriptionType;
use App\Services\InboundHealthCheckScheduler;
use App\Services\InboundHealthCheckSettings;
use App\Services\SubscriptionHealthOverview;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

final class XrayInboundHealthController
{
    public function index(InboundHealthCheckSettings $settings, SubscriptionHealthOverview $overview): Response
    {
        return Inertia::render('XrayInboundHealth/Index', [
            'subscriptions' => $overview->subscriptions(),
            'healthChecksEnabled' => $settings->enabled(),
        ]);
    }

    public function updateTests(UpdateSubscriptionHealthTestsRequest $request, SubscriptionType $subscriptionType, SubscriptionHealthOverview $overview): RedirectResponse
    {
        $overview->save($subscriptionType, $request->toData());

        return redirect()->route('xray-inbound-health.index')->with('success', 'Тесты сохранены. Запустите проверку, чтобы получить новые результаты.');
    }

    public function run(InboundHealthCheckScheduler $scheduler, InboundHealthCheckSettings $settings): RedirectResponse
    {
        if (! $settings->enabled()) {
            return redirect()->route('xray-inbound-health.index')->with('success', 'Проверки приостановлены. Возобновите их, чтобы запустить проверку.');
        }

        $scheduler->dispatch();

        return redirect()->route('xray-inbound-health.index')->with('success', 'Проверки подписок добавлены в очередь.');
    }

    public function sendTelegramSummary(): RedirectResponse
    {
        SendSubscriptionHealthSummaryJob::dispatch(includeStaleResults: true)->afterCommit();

        return redirect()->route('xray-inbound-health.index')->with('success', 'Сводка проверки добавлена в очередь Telegram.');
    }

    public function updateSettings(UpdateInboundHealthCheckSettingsRequest $request, InboundHealthCheckSettings $settings): RedirectResponse
    {
        $data = $request->toData();
        $settings->setEnabled($data->is_enabled);

        return redirect()->route('xray-inbound-health.index')->with('success', $data->is_enabled ? 'Проверки включены.' : 'Проверки приостановлены.');
    }
}
