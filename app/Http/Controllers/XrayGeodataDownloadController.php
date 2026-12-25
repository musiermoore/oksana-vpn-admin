<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\XrayGeodataBuilder;
use App\Services\Geodata\GeodataBuildFiles;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class XrayGeodataDownloadController extends Controller
{
    public function __invoke(XrayGeodataBuilder $xrayGeodataBuilder, string $version, string $file, GeodataBuildFiles $files): BinaryFileResponse
    {
        $record = $xrayGeodataBuilder->versions()->where('version', $version)->whereNotNull('published_at')->firstOrFail();
        $path = $files->assetPath($record, $file);
        abort_if($path === null, 404);

        return response()->file($path, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'ETag' => '"'.$record->manifest['files'][$file]['sha256'].'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
