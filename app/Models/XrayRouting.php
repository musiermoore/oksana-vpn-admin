<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\XrayRoutingOutbound;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class XrayRouting extends Model
{
    public const SUBSCRIPTION_CONNECT = 'connect';

    public const SUBSCRIPTION_CONNECT_V2 = 'connect_v2';

    public const SUBSCRIPTION_CONNECT_FREE = 'connect_free';

    public const SUBSCRIPTION_CONNECT_WL = 'connect_wl';

    public const SUBSCRIPTION_EXTERNAL = 'external';

    protected $fillable = [
        'name',
        'description',
        'source',
        'source_key',
        'outbound',
        'subscription_types',
        'xray_inbound_ids',
        'external_subscription_config_ids',
        'proxy_ids',
        'is_global',
        'rules',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'outbound' => XrayRoutingOutbound::class,
            'subscription_types' => 'array',
            'xray_inbound_ids' => 'array',
            'external_subscription_config_ids' => 'array',
            'proxy_ids' => 'array',
            'rules' => 'array',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
            'is_global' => 'boolean',
        ];
    }

    public function customConfigs(): BelongsToMany
    {
        return $this->belongsToMany(XrayCustomConfig::class, 'xray_custom_config_routing')
            ->orderBy('xray_custom_configs.name')
            ->orderBy('xray_custom_configs.id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeManaged(Builder $query): Builder
    {
        return $query->whereNotNull('outbound');
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function scopeForSubscriptionType(Builder $query, string $subscriptionType): Builder
    {
        return $query->where(function (Builder $query) use ($subscriptionType): void {
            $query
                ->whereNull('subscription_types')
                ->orWhereJsonLength('subscription_types', 0)
                ->orWhereJsonContains('subscription_types', $subscriptionType);
        });
    }

    public function scopeForAnyTarget(
        Builder $query,
        ?int $xrayInboundId,
        ?int $externalSubscriptionConfigId,
        ?int $proxyId = null,
    ): Builder {
        if ($xrayInboundId === null && $externalSubscriptionConfigId === null && $proxyId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $query) use (
            $xrayInboundId,
            $externalSubscriptionConfigId,
            $proxyId,
        ): void {
            if ($xrayInboundId !== null) {
                $query->orWhereJsonContains('xray_inbound_ids', $xrayInboundId);
            }

            if ($externalSubscriptionConfigId !== null) {
                $query->orWhereJsonContains('external_subscription_config_ids', $externalSubscriptionConfigId);
            }

            if ($proxyId !== null) {
                $query->orWhereJsonContains('proxy_ids', $proxyId);
            }
        });
    }

    public function appliesTo(string $subscriptionType): bool
    {
        $subscriptionTypes = $this->subscription_types;

        if (! is_array($subscriptionTypes) || $subscriptionTypes === []) {
            return true;
        }

        return in_array($subscriptionType, $subscriptionTypes, true);
    }

    public function appliesToInbound(?int $xrayInboundId): bool
    {
        $xrayInboundIds = $this->xray_inbound_ids;

        if (! is_array($xrayInboundIds) || $xrayInboundIds === [] || $xrayInboundId === null) {
            return false;
        }

        return in_array($xrayInboundId, array_map('intval', $xrayInboundIds), true);
    }

    public function appliesToExternalSubscriptionConfig(?int $externalSubscriptionConfigId): bool
    {
        $externalSubscriptionConfigIds = $this->external_subscription_config_ids;

        if (! is_array($externalSubscriptionConfigIds)
            || $externalSubscriptionConfigIds === []
            || $externalSubscriptionConfigId === null) {
            return false;
        }

        return in_array($externalSubscriptionConfigId, array_map('intval', $externalSubscriptionConfigIds), true);
    }

    public function appliesToAnyTarget(?int $xrayInboundId, ?int $externalSubscriptionConfigId): bool
    {
        return $this->appliesToInbound($xrayInboundId)
            || $this->appliesToExternalSubscriptionConfig($externalSubscriptionConfigId);
    }

    public function appliesToProxy(?int $proxyId): bool
    {
        $proxyIds = $this->proxy_ids;

        return is_array($proxyIds)
            && $proxyId !== null
            && in_array($proxyId, array_map('intval', $proxyIds), true);
    }

    public function appliesToAnyTargetWithProxy(
        ?int $xrayInboundId,
        ?int $externalSubscriptionConfigId,
        ?int $proxyId,
    ): bool {
        return $this->appliesToAnyTarget($xrayInboundId, $externalSubscriptionConfigId)
            || $this->appliesToProxy($proxyId);
    }

    /**
     * @return array<string, mixed>
     */
    public function toXrayRule(string $directTag, string $proxyTag, string $blockTag): array
    {
        $rules = is_array($this->rules) ? $this->rules : [];

        return [
            'type' => 'field',
            ...$rules,
            'outboundTag' => $this->resolveOutboundTag($directTag, $proxyTag, $blockTag),
        ];
    }

    private function resolveOutboundTag(string $directTag, string $proxyTag, string $blockTag): string
    {
        $outbound = $this->outbound instanceof XrayRoutingOutbound
            ? $this->outbound
            : XrayRoutingOutbound::from((string) $this->outbound);

        return match ($outbound) {
            XrayRoutingOutbound::Direct => $directTag,
            XrayRoutingOutbound::Proxy => $proxyTag,
            XrayRoutingOutbound::Blocked => $blockTag,
        };
    }
}
