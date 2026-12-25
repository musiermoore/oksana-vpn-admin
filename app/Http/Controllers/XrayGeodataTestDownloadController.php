<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\XrayGeodataTestGrant;
use App\Services\Geodata\GeodataBuildFiles;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class XrayGeodataTestDownloadController extends Controller
{
    public function __invoke(XrayGeodataTestGrant $grant, string $file, GeodataBuildFiles $files): BinaryFileResponse
    {
        $profile = $grant->profile;
        abort_unless($grant->expires_at->isFuture()
            && $profile?->is_active
            && ! $profile->is_public
            && ! $profile->is_free
            && ! $profile->include_in_legacy
            && (int) $profile->geodata_id === (int) $grant->resource_id
            && $profile->userAssignments()->pluck('user_id')->map(fn ($id): int => (int) $id)->all() === [(int) $grant->user_id], 403);

        $record = $grant->version;
        $path = $record === null ? null : $files->assetPath($record, $file);
        abort_if($path === null, 404);

        return response()->file($path, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
