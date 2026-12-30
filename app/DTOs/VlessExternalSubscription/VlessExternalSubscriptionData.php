<?php

declare(strict_types=1);

namespace App\DTOs\VlessExternalSubscription;

use App\DTOs\Data;
use App\Enums\ExternalSubscriptionGeodataSource;

class VlessExternalSubscriptionData extends Data
{
    public function __construct(
        public string $name,
        public ?string $description,
        public string $type,
        public string $sourceFormat,
        public string $sourceUrl,
        public ?string $filterPattern,
        public ?string $exceptPattern,
        public ?string $connectNamePrefix,
        public bool $includeInMainSubscription,
        public bool $includeInWhitelist,
        public bool $includeInConnectV2,
        public bool $isFree,
        public bool $isActive,
        public bool $isReady,
        public ?int $geodataId = null,
        public ?int $groupId = null,
        public ?string $subtitle = null,
        public string $geodataSource = ExternalSubscriptionGeodataSource::Source->value,
        public ?int $fetchServerId = null,
        public bool $healthCheckEnabled = false,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toModelAttributes(): array
    {
        return [
            'name' => $this->name,
            'description' => $this->description,
            'subtitle' => $this->subtitle,
            'type' => $this->type,
            'source_format' => $this->sourceFormat,
            'source_url' => $this->sourceUrl,
            'fetch_server_id' => $this->fetchServerId,
            'filter_pattern' => $this->filterPattern,
            'except_pattern' => $this->exceptPattern,
            'connect_name_prefix' => $this->connectNamePrefix,
            'geodata_id' => $this->geodataId,
            'geodata_source' => $this->geodataSource,
            'include_in_main_subscription' => $this->includeInMainSubscription,
            'include_in_whitelist' => $this->includeInWhitelist,
            'include_in_connect_v2' => $this->includeInConnectV2,
            'is_free' => $this->isFree,
            'is_active' => $this->isActive,
            'is_ready' => $this->isReady,
            'health_check_enabled' => $this->healthCheckEnabled,
        ];
    }
}
