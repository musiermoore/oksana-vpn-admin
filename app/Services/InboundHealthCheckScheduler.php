<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\CheckSubscriptionProfilesHealthJob;
use App\Jobs\CheckXrayInboundHealthJob;
use App\Models\Proxy;
use App\Models\SubscriptionType;
use App\Models\SubscriptionTypeItem;
use App\Models\XrayCustomConfig;
use App\Models\XrayInbound;
use Illuminate\Support\Facades\Bus;
use Throwable;

final class InboundHealthCheckScheduler
{
    public function __construct(private readonly InboundHealthCheckSettings $settings) {}

    public function dispatch(): int
    {
        if (! $this->settings->enabled()) {
            return 0;
        }

        $types = SubscriptionType::query()->active()->with('items')->get();
        $items = $types->where('requires_user_token', true)->flatMap->items->where('is_enabled', true);
        $custom = XrayCustomConfig::query()->active()->whereIn('id', $items->where('source_type', SubscriptionTypeItem::SOURCE_XRAY_CUSTOM_CONFIG)->pluck('source_id'))->get();
        $proxyIds = $items->where('source_type', SubscriptionTypeItem::SOURCE_PROXY)->pluck('source_id')
            ->merge($custom->pluck('proxy_ids')->flatten()->filter());
        $inboundIds = $custom->pluck('xray_inbound_ids')->flatten()->filter()
            ->merge(Proxy::query()->whereIn('id', $proxyIds)->where('is_ready', true)->pluck('xray_inbound_id')->filter());
        $serverIds = $items->where('source_type', SubscriptionTypeItem::SOURCE_SERVER)->pluck('source_id');

        $jobs = XrayInbound::query()->where('is_active', true)->where('is_public', true)
            ->whereHas('server', fn ($query) => $query->where('is_active', true)->where('is_ready', true))
            ->where(fn ($query) => $query->whereIn('id', $inboundIds)->orWhereIn('server_id', $serverIds))
            ->whereDoesntHave('vlessConfigs', fn ($query) => $query->where('is_active', true)->where('enable', true)
                ->whereHas('user', fn ($user) => $user->where('is_health_check_user', true)))
            ->pluck('id')
            ->map(fn (mixed $id): CheckXrayInboundHealthJob => new CheckXrayInboundHealthJob((int) $id, provisionOnly: true))
            ->all();

        // Provision only missing technical credentials, never probe individual sources.
        $jobs[] = new CheckSubscriptionProfilesHealthJob();
        Bus::chain($jobs)->catch(static function (Throwable $exception): void {
            report($exception);
            CheckSubscriptionProfilesHealthJob::dispatch();
        })->dispatch();

        return $types->count();
    }
}
