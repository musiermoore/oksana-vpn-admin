<?php

declare(strict_types=1);

namespace App\Services\Geodata;

use App\Models\User;
use App\Models\XrayGeodataTestGrant;
use App\Models\XrayGeodataVersion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use RuntimeException;

final class ManagedGeodataAssetResolver
{
    public function __construct(private readonly GeodataBuildFiles $files) {}

    public function isManaged(string $url): bool
    {
        $base = rtrim((string) config('app.url'), '/');

        return str_starts_with($url, $base.'/geodata-assets/')
            || str_starts_with($url, $base.'/geodata-test-assets/');
    }

    public function path(string $url, string $file, ?User $user): string
    {
        if (! $this->isManaged($url)) {
            throw new RuntimeException('У профиля нет управляемого набора для '.$file.'.');
        }
        $relative = substr($url, strlen(rtrim((string) config('app.url'), '/')));
        $path = (string) parse_url($relative, PHP_URL_PATH);
        $record = $this->publicVersion($path, $file) ?? $this->privateVersion($relative, $file, $user);
        $asset = $record === null ? null : $this->files->assetPath($record, $file);
        if ($asset === null) {
            throw new RuntimeException('Недоступна проверенная версия '.$file.'.');
        }

        return $asset;
    }

    private function publicVersion(string $path, string $file): ?XrayGeodataVersion
    {
        if (! preg_match('~^/geodata-assets/(\d+)/([a-f0-9]{64})/(geoip\.dat|geosite\.dat)$~D', $path, $matches)
            || $matches[3] !== $file) {
            return null;
        }

        return XrayGeodataVersion::query()->where('builder_id', $matches[1])
            ->where('version', $matches[2])->whereNotNull('published_at')->first();
    }

    private function privateVersion(string $relative, string $file, ?User $user): ?XrayGeodataVersion
    {
        if ($user === null || ! preg_match('~^/geodata-test-assets/(\d+)/(geoip\.dat|geosite\.dat)$~D', (string) parse_url($relative, PHP_URL_PATH), $matches)
            || $matches[2] !== $file || ! URL::hasValidSignature(Request::create($relative), false)) {
            return null;
        }
        $grant = XrayGeodataTestGrant::query()->with(['version', 'profile', 'resource'])->find($matches[1]);
        if ($grant === null || (int) $grant->user_id !== (int) $user->id || ! $grant->expires_at->isFuture()) {
            return null;
        }
        $profile = $grant->profile;
        if (! $profile?->is_active || $profile->is_public || $profile->is_free || $profile->include_in_legacy
            || (int) $profile->geodata_id !== (int) $grant->resource_id
            || $profile->userAssignments()->pluck('user_id')->map(fn ($id): int => (int) $id)->all() !== [(int) $user->id]) {
            return null;
        }
        $expectedUrl = rtrim((string) config('app.url'), '/').$relative;
        if (! in_array(['file' => $file, 'url' => $expectedUrl], array_map(
            fn (array $asset): array => ['file' => $asset['file'], 'url' => $asset['url']],
            $grant->resource?->assets ?? [],
        ), true)) {
            return null;
        }

        return $grant->version;
    }
}
