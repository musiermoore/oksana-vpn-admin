<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SubscriptionType extends Model
{
    public const KIND_CONNECT = 'connect';

    public const KIND_CONNECT_V2 = 'connect_v2';

    public const KIND_CONNECT_FREE = 'connect_free';

    public const FORMAT_URI = 'uri';

    public const FORMAT_CLASH = 'clash';

    public const FORMAT_SING_BOX = 'sing-box';

    public const FORMAT_JSON = 'json';

    public const KINDS = [
        self::KIND_CONNECT,
        self::KIND_CONNECT_V2,
        self::KIND_CONNECT_FREE,
    ];

    public const FORMATS = [
        self::FORMAT_URI,
        self::FORMAT_CLASH,
        self::FORMAT_SING_BOX,
        self::FORMAT_JSON,
    ];

    protected $fillable = [
        'name',
        'slug',
        'kind',
        'format',
        'is_active',
        'requires_user_token',
        'free_source_user_id',
        'show_expired_placeholder',
        'health_tests',
        'health_overrides',
        'response_headers',
        'incy_geodata_id',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'health_tests' => 'array',
            'health_overrides' => 'array',
            'response_headers' => 'array',
            'requires_user_token' => 'boolean',
            'show_expired_placeholder' => 'boolean',
            'is_system' => 'boolean',
            'free_source_user_id' => 'integer',
            'incy_geodata_id' => 'integer',
        ];
    }

    public function incyGeodata(): BelongsTo
    {
        return $this->belongsTo(XrayRoutingGeodata::class, 'incy_geodata_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SubscriptionTypeItem::class)
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('name')->orderBy('id');
    }
}
