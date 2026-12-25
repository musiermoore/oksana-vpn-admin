<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class XrayGeodataBuilder extends Model
{
    protected $fillable = ['name', 'description', 'sources', 'categories', 'auto_update'];

    protected function casts(): array
    {
        return [
            'sources' => 'array', 'categories' => 'array', 'auto_update' => 'boolean',
            'last_built_at' => 'datetime',
        ];
    }

    public function versions(): HasMany
    {
        return $this->hasMany(XrayGeodataVersion::class, 'builder_id');
    }

    public function geodata(): BelongsTo
    {
        return $this->belongsTo(XrayRoutingGeodata::class, 'geodata_id');
    }
}
