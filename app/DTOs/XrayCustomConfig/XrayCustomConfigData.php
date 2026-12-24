<?php

declare(strict_types=1);

namespace App\DTOs\XrayCustomConfig;

use App\DTOs\Data;

class XrayCustomConfigData extends Data
{
    /**
     * @param  array<int, int>  $xray_inbound_ids
     * @param  array<int, int>  $external_subscription_config_ids
     * @param  array<int, int>  $external_subscription_ids
     * @param  array<int, int>  $proxy_ids
     * @param  array<int, int>  $site_routing_ids
     * @param  array<string, mixed>  $base_settings
     * @param  array<int, array<string, mixed>>  $outbound_groups
     * @param  array<int, int>  $user_ids
     */
    public function __construct(
        public string $name,
        public string $slug,
        public ?string $description,
        public ?int $dns_settings_id,
        public ?int $geodata_id,
        /** @var array<string, int|null> */
        public array $geodata_by_client,
        public array $xray_inbound_ids,
        public array $external_subscription_config_ids,
        public array $external_subscription_ids,
        public array $proxy_ids,
        public array $site_routing_ids,
        public array $base_settings,
        public array $outbound_groups,
        public array $user_ids,
        public bool $is_active,
        public bool $is_public,
        public bool $is_free,
        public int $sort_order,
        public ?int $group_id = null,
        public ?string $subtitle = null,
        public string $configuration_type = 'custom',
        public string $output_format = 'json',
        public bool $preserve_source_json = false,
        public bool $include_in_legacy = true,
        /** @var list<string> */
        public array $protocols = [],
        public string $external_mode = 'per_node',
    ) {}
}
