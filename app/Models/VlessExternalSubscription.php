<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ExternalSubscriptionGeodataSource;
use App\Enums\ExternalSubscriptionSourceFormat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

class VlessExternalSubscription extends Model
{
    public const TYPE_SUBSCRIPTION = 'subscription';

    public const TYPE_DIRECT = 'direct';

    protected $fillable = [
        'name',
        'sort_order',
        'description',
        'subtitle',
        'type',
        'source_format',
        'source_url',
        'fetch_server_id',
        'filter_pattern',
        'except_pattern',
        'connect_name_prefix',
        'geodata_id',
        'geodata_source',
        'include_in_main_subscription',
        'include_in_whitelist',
        'include_in_connect_v2',
        'is_free',
        'is_active',
        'is_ready',
        'health_check_enabled',
        'last_synced_at',
        'last_sync_error',
    ];

    protected $attributes = [
        'geodata_source' => 'source',
        'health_check_enabled' => false,
    ];

    protected function casts(): array
    {
        return [
            'include_in_main_subscription' => 'boolean',
            'include_in_whitelist' => 'boolean',
            'include_in_connect_v2' => 'boolean',
            'is_free' => 'boolean',
            'is_active' => 'boolean',
            'is_ready' => 'boolean',
            'health_check_enabled' => 'boolean',
            'last_synced_at' => 'datetime',
            'sort_order' => 'integer',
            'fetch_server_id' => 'integer',
            'source_format' => ExternalSubscriptionSourceFormat::class,
            'geodata_source' => ExternalSubscriptionGeodataSource::class,
        ];
    }

    public function configs(): HasMany
    {
        return $this->hasMany(VlessExternalSubscriptionConfig::class)
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function configGroups(): MorphToMany
    {
        return $this->morphToMany(ConfigGroup::class, 'groupable', 'config_group_items');
    }

    public function geodata(): BelongsTo
    {
        return $this->belongsTo(XrayRoutingGeodata::class, 'geodata_id');
    }

    public function scopeOrdered($query)
    {
        return $query
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function scopeVisibleForUser($query, User $user)
    {
        return $user->is_admin
            ? $query
            : $query->where('is_ready', true);
    }

    public function isSubscriptionType(): bool
    {
        return $this->type === self::TYPE_SUBSCRIPTION;
    }

    public function isDirectType(): bool
    {
        return $this->type === self::TYPE_DIRECT;
    }

    public function isIncySourceFormat(): bool
    {
        return $this->source_format instanceof ExternalSubscriptionSourceFormat
            ? $this->source_format->isIncy()
            : (string) $this->source_format === ExternalSubscriptionSourceFormat::Incy->value;
    }
}
