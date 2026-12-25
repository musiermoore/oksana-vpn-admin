<?php

declare(strict_types=1);

namespace App\Services\Geodata;

use App\Models\XrayGeodataVersion;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

final class GeodataBuildFiles
{
    public function directory(int $id, string $version): string
    {
        if (! preg_match('/^[a-f0-9]{64}$/D', $version)) {
            throw new RuntimeException('Некорректная версия.');
        }

        return rtrim((string) config('geodata.storage_path'), '/').'/'.$id.'/'.$version;
    }

    public function build(int $id, string $version, array $files, array $manifest): void
    {
        $directory = $this->directory($id, $version);
        if (is_dir($directory)) {
            $this->verifyFiles($directory, $manifest);

            return;
        }
        File::ensureDirectoryExists(dirname($directory));
        $stage = $directory.'.tmp-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($stage, 0700);
        try {
            foreach ($files as $name => $bytes) {
                if (file_put_contents($stage.'/'.$name, $bytes, LOCK_EX) !== strlen($bytes)) {
                    throw new RuntimeException('Не удалось записать DAT-файл.');
                }
            }
            $this->verifyFiles($stage, $manifest);
            $this->verifyXray($stage, $manifest['categories']);
            File::put($stage.'/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            if (! rename($stage, $directory)) {
                throw new RuntimeException('Не удалось сохранить проверенную версию.');
            }
        } finally {
            if (is_dir($stage)) {
                File::deleteDirectory($stage);
            }
        }
    }

    public function verifyVersion(XrayGeodataVersion $record): void
    {
        $this->verifyFiles($this->directory((int) $record->builder_id, $record->version), $record->manifest);
    }

    public function assetPath(XrayGeodataVersion $record, string $filename): ?string
    {
        if (! in_array($filename, ['geosite.dat', 'geoip.dat'], true) || ! isset($record->manifest['files'][$filename])) {
            return null;
        }
        $path = $this->directory((int) $record->builder_id, $record->version).'/'.$filename;

        return is_file($path) && hash_equals($record->manifest['files'][$filename]['sha256'], (string) hash_file('sha256', $path))
            ? $path : null;
    }

    private function verifyFiles(string $directory, array $manifest): void
    {
        foreach ($manifest['files'] as $name => $metadata) {
            $path = $directory.'/'.$name;
            if (! is_file($path) || filesize($path) !== $metadata['bytes']
                || ! hash_equals($metadata['sha256'], (string) hash_file('sha256', $path))) {
                throw new RuntimeException('Файл версии повреждён или отсутствует: '.$name);
            }
        }
    }

    private function verifyXray(string $directory, array $categories): void
    {
        $rules = [];
        foreach ($categories as $kind => $entries) {
            foreach (array_keys($entries) as $name) {
                $rules[] = ['type' => 'field', $kind === 'geosite' ? 'domain' : 'ip' => [$kind.':'.$name], 'outboundTag' => 'direct'];
            }
        }
        $path = $directory.'/verify.json';
        File::put($path, json_encode([
            'log' => ['loglevel' => 'warning'],
            'outbounds' => [['protocol' => 'freedom', 'tag' => 'direct']],
            'routing' => ['rules' => $rules],
        ], JSON_THROW_ON_ERROR));
        $process = new Process([(string) config('geodata.xray_binary'), 'run', '-test', '-config', $path], null, ['XRAY_LOCATION_ASSET' => $directory, 'xray_location_asset' => $directory], null, 120);
        $process->run();
        File::delete($path);
        if (! $process->isSuccessful()) {
            $message = trim($process->getErrorOutput().' '.$process->getOutput());
            throw new RuntimeException('Xray отклонил геоданные: '.mb_substr(str_replace($directory, '[временный каталог]', $message), 0, 850));
        }
    }
}
