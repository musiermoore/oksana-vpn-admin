<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class XrayGeodataTestGrant extends Model
{
    protected $fillable = ['version_id', 'profile_id', 'user_id', 'resource_id', 'expires_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(XrayGeodataVersion::class, 'version_id');
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(XrayCustomConfig::class, 'profile_id');
    }

    public function resource(): BelongsTo
    {
        return $this->belongsTo(XrayRoutingGeodata::class, 'resource_id');
    }
}
