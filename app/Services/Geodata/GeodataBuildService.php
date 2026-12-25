<?php

declare(strict_types=1);

namespace App\Services\Geodata;

use App\Models\XrayGeodataBuilder;
use App\Models\XrayGeodataVersion;
use App\Repositories\GeodataBuilderRepository;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

final class GeodataBuildService
{
    public function __construct(
        private readonly GeodataCompiler $compiler,
        private readonly GeodataBuildFiles $files,
        private readonly GeodataBuilderRepository $repository,
    ) {}

    public function build(XrayGeodataBuilder $builder): XrayGeodataVersion
    {
        $lock = Cache::lock('xray-geodata-builder:'.$builder->id, 900);
        if (! $lock->get()) {
            throw new RuntimeException('Сборка уже выполняется.');
        }
        try {
            $result = $this->compiler->compile($builder->sources, $builder->categories);
            $manifest = $result['manifest'];
            $version = hash('sha256', json_encode($manifest['files'], JSON_THROW_ON_ERROR));
            $manifest['version'] = $version;
            $manifest['definition'] = ['sources' => $builder->sources, 'categories' => $builder->categories];
            $this->files->build((int) $builder->id, $version, $result['files'], $manifest);

            return $this->repository->recordVersion($builder, $version, $manifest);
        } catch (Throwable $exception) {
            $message = $exception instanceof RuntimeException
                ? $exception->getMessage() : 'Не удалось собрать геоданные.';
            $this->repository->recordError($builder, $message);
            if (! $exception instanceof RuntimeException) {
                report($exception);
            }

            throw new RuntimeException($message, 0, $exception);
        } finally {
            $lock->release();
        }
    }

    public function publish(XrayGeodataBuilder $builder, XrayGeodataVersion $record): void
    {
        $lock = Cache::lock('xray-geodata-builder:'.$builder->id, 900);
        if (! $lock->get()) {
            throw new RuntimeException('Дождитесь окончания сборки.');
        }
        try {
            if ((int) $record->builder_id !== (int) $builder->id) {
                throw new RuntimeException('Версия относится к другому набору.');
            }
            $this->files->verifyVersion($record);
            $assets = $this->publicationAssets($builder, $record);
            $this->repository->publish($builder, $record, $assets);
        } finally {
            $lock->release();
        }
    }

    private function publicationAssets(XrayGeodataBuilder $builder, XrayGeodataVersion $record): array
    {
        $assets = [];
        foreach ($record->manifest['files'] as $file => $metadata) {
            $url = rtrim((string) config('app.url'), '/').route('xray-geodata.download', [
                'xrayGeodataBuilder' => $builder->id, 'version' => $record->version, 'file' => $file,
            ], false);
            $assets[] = ['file' => $file, 'url' => $url, 'sha256' => $metadata['sha256']];
        }

        return $assets;
    }
}
