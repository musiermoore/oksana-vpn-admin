<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

class XrayCustomConfig extends Model
{
    public const TYPES = ['inbound', 'custom', 'proxy', 'external_subscription'];

    public const EXTERNAL_MODES = ['per_node', 'combined'];

    public const FORMATS = ['json', 'uri'];

    protected $attributes = [
        'configuration_type' => 'custom',
        'output_format' => 'json',
        'preserve_source_json' => false,
        'include_in_legacy' => true,
        'external_mode' => 'per_node',
        'protocols' => '[]',
    ];

    public const ROUTING_TARGETED = 'targeted';

    public const ROUTING_GROUPED = 'grouped';

    public const ROUTING_EXPLICIT = 'explicit';

    protected $fillable = [
        'name', 'slug', 'description', 'subtitle', 'dns_settings_id', 'geodata_id',
        'xray_inbound_ids', 'external_subscription_config_ids', 'external_subscription_ids', 'proxy_ids',
        'base_settings', 'is_active', 'is_public', 'is_free', 'sort_order',
        'configuration_type', 'output_format', 'preserve_source_json', 'include_in_legacy', 'external_mode', 'protocols',
    ];

    protected function casts(): array
    {
        return [
            'xray_inbound_ids' => 'array',
            'external_subscription_config_ids' => 'array',
            'external_subscription_ids' => 'array',
            'proxy_ids' => 'array',
            'base_settings' => 'array',
            'protocols' => 'array',
            'preserve_source_json' => 'boolean',
            'include_in_legacy' => 'boolean',
            'is_active' => 'boolean',
            'is_public' => 'boolean',
            'is_free' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function dnsSettings(): BelongsTo
    {
        return $this->belongsTo(XrayRoutingDnsSettings::class, 'dns_settings_id');
    }

    public function geodata(): BelongsTo
    {
        return $this->belongsTo(XrayRoutingGeodata::class, 'geodata_id');
    }

    public function geodataTestGrant(): HasOne
    {
        return $this->hasOne(XrayGeodataTestGrant::class, 'profile_id');
    }

    public function userAssignments(): HasMany
    {
        return $this->hasMany(XrayCustomConfigUser::class);
    }

    public function configGroups(): MorphToMany
    {
        return $this->morphToMany(ConfigGroup::class, 'groupable', 'config_group_items');
    }

    public function clientGeodata(): HasMany
    {
        return $this->hasMany(XrayCustomConfigGeodata::class)->with('geodata');
    }

    public function outboundGroups(): HasMany
    {
        return $this->hasMany(XrayCustomConfigOutboundGroup::class)->orderBy('sort_order')->orderBy('id');
    }

    public function siteRoutings(): BelongsToMany
    {
        return $this->belongsToMany(XrayRouting::class, 'xray_custom_config_routing')
            ->withPivot('mode', 'sort_order')
            ->orderByPivot('sort_order');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }
}
