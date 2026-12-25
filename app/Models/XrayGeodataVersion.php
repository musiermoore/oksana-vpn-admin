<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class XrayGeodataVersion extends Model
{
    protected $fillable = ['version', 'manifest', 'published_at'];

    protected function casts(): array
    {
        return ['manifest' => 'array', 'published_at' => 'datetime'];
    }

    public function builder(): BelongsTo
    {
        return $this->belongsTo(XrayGeodataBuilder::class, 'builder_id');
    }
}
