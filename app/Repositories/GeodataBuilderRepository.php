<?php

declare(strict_types=1);

namespace App\Repositories;

use App\DTOs\Geodata\GeodataBuilderData;
use App\Models\XrayGeodataBuilder;
use App\Models\XrayGeodataVersion;
use App\Models\XrayRoutingGeodata;
use Illuminate\Support\Facades\DB;

final class GeodataBuilderRepository
{
    public function save(GeodataBuilderData $data, ?XrayGeodataBuilder $builder = null): XrayGeodataBuilder
    {
        $builder ??= new XrayGeodataBuilder;
        $builder->fill($data->attributes())->save();

        return $builder;
    }

    public function recordVersion(XrayGeodataBuilder $builder, string $version, array $manifest): XrayGeodataVersion
    {
        return DB::transaction(function () use ($builder, $version, $manifest): XrayGeodataVersion {
            $record = $builder->versions()->firstOrCreate(['version' => $version], ['manifest' => $manifest]);
            $builder->forceFill(['last_built_at' => now(), 'last_error' => null])->save();

            return $record;
        });
    }

    public function recordError(XrayGeodataBuilder $builder, string $message): void
    {
        $builder->forceFill(['last_error' => mb_substr($message, 0, 1500)])->save();
    }

    public function publish(XrayGeodataBuilder $builder, XrayGeodataVersion $version, array $assets): XrayRoutingGeodata
    {
        return DB::transaction(function () use ($builder, $version, $assets): XrayRoutingGeodata {
            $source = $builder->geodata()->first() ?? new XrayRoutingGeodata(['is_active' => true]);
            $urls = array_column($assets, 'url', 'file');
            $source->fill([
                'name' => $builder->name,
                'description' => $builder->description,
                'geoip_url' => $urls['geoip.dat'] ?? null,
                'geosite_url' => $urls['geosite.dat'] ?? null,
                'assets' => $assets,
                'last_updated' => now()->toIso8601String(),
            ])->save();
            $version->forceFill(['published_at' => $version->published_at ?? now()])->save();
            $builder->forceFill(['geodata_id' => $source->id, 'published_version' => $version->version])->save();

            return $source;
        });
    }
}
