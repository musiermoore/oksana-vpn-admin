<?php

declare(strict_types=1);

namespace App\Services\Subscriptions;

use App\DTOs\Subscription\SubscriptionBuildResult;
use App\Models\User;
use App\Models\XrayCustomConfig;
use App\Services\Subscriptions\Builders\ConnectJsonBuilder;
use App\Services\Subscriptions\Builders\UriBuilder;
use App\Services\ExternalSubscriptions\VlessExternalSubscriptionSyncService;

class XrayCustomConfigService
{
    public function __construct(
        private readonly UserSubscriptionService $subscriptions,
        private readonly ConnectJsonBuilder $builder,
    ) {}

    /** @return list<\App\DTOs\Subscription\NormalizedNode> */
    public function uriNodes(User $user, XrayCustomConfig $config): array
    {
        return (new ConfigurationSourceSelector)->uriNodes(
            $this->subscriptions->buildNamedNodes($user, VlessExternalSubscriptionSyncService::PURPOSE_CUSTOM),
            $config,
        );
    }

    public function build(User $user, XrayCustomConfig $config, ?string $client = null, bool $includeConfigGroup = false): SubscriptionBuildResult
    {
        $config->loadMissing(['dnsSettings', 'geodata', 'clientGeodata', 'outboundGroups.fallbackGroup', 'siteRoutings']);

        if ($config->output_format === 'uri') {
            return (new UriBuilder)->build($this->uriNodes($user, $config));
        }

        return $this->builder->buildForCustomConfig(
            $this->subscriptions->buildNamedNodes($user, VlessExternalSubscriptionSyncService::PURPOSE_CUSTOM),
            $config,
            $client,
            includeConfigGroup: $includeConfigGroup,
        );
    }
}
