<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\XrayProbeFailure;
use App\Services\Subscriptions\XrayProfileGeodataAssetResolver;
use App\Services\Subscriptions\XrayJsonProfileNormalizer;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\Process;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

final class XrayTunnelProbeRunner
{
    public function __construct(
        private readonly XrayJsonProfileNormalizer $profileNormalizer,
        private readonly XrayProfileGeodataAssetResolver $profileGeodataAssets,
    ) {}

    /** @param array<string, mixed> $profile @return array{status: string, results: array<string, mixed>, error: ?string} */
    public function runProfile(array $profile, int $targetTimeoutSeconds = 12, ?array $tests = null): array
    {
        $proxyPort = $this->allocateLocalPort();
        $originalInbound = collect($profile['inbounds'] ?? [])->first(
            fn (array $inbound): bool => ($inbound['protocol'] ?? null) === 'socks',
        ) ?? [];
        // Preserve the SOCKS inbound tag and sniffing used by the published routing rules.
        $profile['inbounds'] = [[
            'listen' => '127.0.0.1',
            'port' => $proxyPort,
            'protocol' => 'socks',
            'settings' => ['auth' => 'noauth', 'udp' => false],
            'tag' => $originalInbound['tag'] ?? 'inbound-health-socks',
            ...(isset($originalInbound['sniffing']) ? ['sniffing' => $originalInbound['sniffing']] : []),
        ]];
        $accessPath = tempnam(sys_get_temp_dir(), 'health-access-');
        if ($accessPath === false) {
            throw new RuntimeException('Не удалось создать журнал маршрутизации.');
        }

        $profile['log'] = ['access' => $accessPath, 'loglevel' => 'warning'];
        $configPath = null;
        try {
            $preparedAssets = $this->prepareAssets($profile);
            $profile = $this->profileNormalizer->normalizeProfile($profile);
            $configPath = $this->writeConfig($profile, $proxyPort);
            return $this->probeTargets(
                $configPath, $proxyPort, $targetTimeoutSeconds,
                $this->profileGeodataAssets->hasVerifiedAssets($profile, $preparedAssets),
                $tests ?? SubscriptionHealthTests::DEFAULTS, $accessPath, $profile['outbounds'],
            );
        } finally {
            if ($configPath !== null) {
                @unlink($configPath);
            }
            @unlink($accessPath);
        }
    }

    /** @param array<string, mixed> $profile */
    private function writeConfig(array $profile, int $proxyPort): string
    {
        $profile['inbounds'][0]['port'] = $proxyPort;
        $temporaryPath = tempnam(sys_get_temp_dir(), 'inbound-health-xray-');

        if ($temporaryPath === false) {
            throw new RuntimeException('Не удалось создать временный файл конфигурации Xray.');
        }

        $path = $temporaryPath.'.json';

        if (! rename($temporaryPath, $path)) {
            @unlink($temporaryPath);
            throw new RuntimeException('Не удалось задать временному файлу формат JSON.');
        }

        if (file_put_contents($path, json_encode($profile, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) === false) {
            @unlink($path);
            throw new RuntimeException('Не удалось записать временный файл конфигурации Xray.');
        }

        return $path;
    }

    /** @return array{status: string, results: array<string, mixed>, error: ?string} */
    private function probeTargets(
        string $configPath,
        int $proxyPort,
        int $targetTimeoutSeconds,
        bool $useManagedAssetDirectory,
        array $tests,
        string $accessPath,
        array $outbounds,
    ): array
    {
        $binary = $this->binary();
        $validation = new Process([$binary, 'run', '-test', '-format=json', '-c', $configPath]);
        $this->configureAssetDirectory($validation, $useManagedAssetDirectory);
        $validation->setTimeout(15);
        try {
            $validation->run();
        } catch (ProcessTimedOutException $exception) {
            throw new XrayProbeFailure('Истекло время проверки конфигурации Xray.', previous: $exception);
        }

        if (! $validation->isSuccessful()) {
            throw XrayProbeFailure::rejected($validation->getErrorOutput().$validation->getOutput());
        }

        $process = new Process([$binary, 'run', '-format=json', '-c', $configPath]);
        $this->configureAssetDirectory($process, $useManagedAssetDirectory);
        $process->setTimeout(90);
        $process->start();

        try {
            $this->waitForProxy($process, $proxyPort);
            $results = [];
            foreach ($tests as $index => $test) {
                if (! $process->isRunning()) {
                    throw new XrayProbeFailure('Xray завершил работу во время проверки.');
                }
                $result = $this->probeTarget($test['url'], $proxyPort, $targetTimeoutSeconds, $accessPath);
                $results[$index.' '.$test['name']] = SubscriptionHealthExpectation::evaluate($test, $result, $outbounds);
            }

            return SubscriptionHealthExpectation::summarize($results);
        } finally {
            $process->stop(1);
        }
    }

    private function waitForProxy(Process $process, int $proxyPort): void
    {
        for ($attempt = 0; $attempt < 30; $attempt++) {
            if (! $process->isRunning()) {
                throw new XrayProbeFailure('Xray завершил работу до запуска локального прокси.');
            }

            $socket = @fsockopen('127.0.0.1', $proxyPort, $errorCode, $errorMessage, 0.2);

            if (is_resource($socket)) {
                fclose($socket);

                return;
            }

            usleep(100_000);
        }

        throw new XrayProbeFailure('Xray не запустил локальный прокси SOCKS.');
    }

    /** @return array<string, mixed> */
    private function probeTarget(string $url, int $proxyPort, int $timeoutSeconds, string $accessPath): array
    {
        if (! SubscriptionHealthTests::isPublicDestination($url)) {
            return ['status' => null, 'error' => 'Публичный адрес сайта не подтверждён.', 'invalid' => true];
        }

        clearstatcache(true, $accessPath);
        $offset = filesize($accessPath) ?: 0;
        try {
            $response = Http::timeout($timeoutSeconds)->withOptions([
                'proxy' => 'socks5h://127.0.0.1:'.$proxyPort,
                'allow_redirects' => false,
                'sink' => '/dev/null',
            ])->get($url);
            $result = ['status' => $response->status()];
        } catch (ConnectionException $exception) {
            Log::debug('Subscription health test connection failed', ['exception' => $exception::class]);
            $result = ['status' => null, 'error' => 'HTTP-соединение не установлено.'];
        }

        $host = (string) parse_url($url, PHP_URL_HOST);
        $log = file_get_contents($accessPath, false, null, $offset) ?: '';

        return $result + ['outbound' => SubscriptionHealthExpectation::outboundForHost($log, $host)];
    }

    private function allocateLocalPort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);

        if ($socket === false) {
            throw new RuntimeException('Не удалось выделить локальный порт SOCKS: '.$errorMessage);
        }

        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr((string) $address, strrpos((string) $address, ':') + 1);
    }

    private function prepareAssets(array $profile): array
    {
        try {
            return $this->profileGeodataAssets->prepareProfile($profile);
        } catch (RuntimeException $exception) {
            if (preg_match('/^(?:Failed to download routing|Routing) (geoip|geosite)\.dat/i', $exception->getMessage(), $matches) === 1) {
                throw new XrayProbeFailure('Не удалось получить '.$matches[1].'.dat. Проверьте ссылку и доступность набора геоданных.', previous: $exception);
            }

            throw $exception;
        }
    }

    private function configureAssetDirectory(Process $process, bool $useManagedAssetDirectory): void
    {
        if ($useManagedAssetDirectory) {
            $process->setEnv(['XRAY_LOCATION_ASSET' => storage_path('app/xray-geodata')]);
        }
    }

    private function binary(): string
    {
        return trim((string) config('services.inbound_health.xray_binary', 'xray'));
    }
}
