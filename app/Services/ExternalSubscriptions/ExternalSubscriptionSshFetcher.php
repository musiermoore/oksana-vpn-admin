<?php

declare(strict_types=1);

namespace App\Services\ExternalSubscriptions;

use App\Models\Server;
use App\Services\ServerConsole\ServerSshConnection;
use GuzzleHttp\Psr7\Message;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Response;
use phpseclib4\Net\SSH2;
use Throwable;

class ExternalSubscriptionSshFetcher
{
    private const MAX_BYTES = 16 * 1024 * 1024;

    public function __construct(private readonly ServerSshConnection $connection) {}

    public function get(Server $server, string $url, bool $followRedirects = true, int $timeout = 20): Response
    {
        $deadline = microtime(true) + max(5, min(30, $timeout));
        $ssh = null;
        try {
            $ssh = $this->connection->connect($server, min(15, $this->remaining($deadline)));
            $ssh->disablePTY();
            $ssh->enableQuietMode();

            return $this->fetch($ssh, new Uri($url), $followRedirects, $deadline);
        } catch (ExternalSubscriptionFetchException $exception) {
            throw $exception;
        } catch (Throwable) {
            // No raw command, URL, credentials or SSH stdout in the error message.
            throw new ExternalSubscriptionFetchException('Не удалось получить подписку через выбранный SSH-сервер. Проверьте доступ и наличие curl.');
        } finally {
            $ssh?->disconnect();
        }
    }

    private function fetch(SSH2 $ssh, Uri $uri, bool $followRedirects, float $deadline): Response
    {
        for ($hop = 0; $hop <= 5; $hop++) {
            $response = $this->fetchOnce($ssh, $uri, $deadline);
            if (! $followRedirects || ! in_array($response->status(), [301, 302, 303, 307, 308], true)) {
                return $response;
            }
            $location = trim((string) $response->header('Location'));
            if ($location === '') {
                return $response;
            }
            $uri = UriResolver::resolve($uri, new Uri($location));
        }

        throw new ExternalSubscriptionFetchException('Слишком много перенаправлений в подписке.');
    }

    private function fetchOnce(SSH2 $ssh, Uri $uri, float $deadline): Response
    {
        $host = $this->validatedHost($uri);
        $port = $uri->getPort() ?? 443;
        $ip = $this->resolvePublicAddress($ssh, $host, $deadline);
        $args = ['curl', '--disable', '--silent', '--show-error', '--compressed', '--include', '--http1.1', '--globoff', '--noproxy', '*', '--proto', '=https', '--connect-timeout', '8', '--max-time', (string) $this->remaining($deadline), '--max-filesize', (string) self::MAX_BYTES];
        if (! filter_var($host, FILTER_VALIDATE_IP)) {
            $address = str_contains($ip, ':') ? '['.$ip.']' : $ip;
            array_push($args, '--resolve', $host.':'.$port.':'.$address);
        }
        foreach (ExternalSubscriptionPullHeaders::HEADERS + ['Connection' => 'keep-alive', 'Accept-Encoding' => 'gzip, deflate, br'] as $name => $value) {
            array_push($args, '--header', $name.': '.$value);
        }
        array_push($args, '--url', (string) $uri->withFragment(''));
        $raw = $this->execute($ssh, $args, $deadline, self::MAX_BYTES + 65536);

        return new Response(Message::parseResponse($raw));
    }

    private function validatedHost(Uri $uri): string
    {
        $host = trim($uri->getHost(), '[]');
        if ($uri->getScheme() !== 'https' || $uri->getUserInfo() !== '' || $host === '') {
            throw new ExternalSubscriptionFetchException('Через SSH можно загружать только HTTPS-адреса без встроенных учётных данных.');
        }
        if (! filter_var($host, FILTER_VALIDATE_IP) && (! str_contains($host, '.') || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))) {
            throw new ExternalSubscriptionFetchException('Некорректный публичный адрес внешней подписки.');
        }

        return $host;
    }

    private function resolvePublicAddress(SSH2 $ssh, string $host, float $deadline): string
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $this->requirePublicAddress($host);
        }
        $result = $this->execute($ssh, ['getent', 'ahosts', $host], $deadline, 65536);
        $addresses = [];
        foreach (preg_split('/\R/', trim($result)) ?: [] as $line) {
            $address = preg_split('/\s+/', trim($line))[0] ?? '';
            if ($address !== '') {
                $addresses[] = $this->requirePublicAddress($address);
            }
        }

        return $addresses[0] ?? throw new ExternalSubscriptionFetchException('На SSH-сервере не удалось разрешить адрес подписки.');
    }

    private function requirePublicAddress(string $address): string
    {
        if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
            throw new ExternalSubscriptionFetchException('Загрузка через SSH разрешена только с публичных IP-адресов.');
        }

        return $address;
    }

    private function remaining(float $deadline): int
    {
        $seconds = (int) ceil($deadline - microtime(true));
        if ($seconds <= 0) {
            throw new ExternalSubscriptionFetchException('Превышено время загрузки подписки через SSH.');
        }

        return $seconds;
    }

    /** @param list<string> $args */
    private function execute(SSH2 $ssh, array $args, float $deadline, int $maxBytes): string
    {
        $ssh->setTimeout($this->remaining($deadline));
        $output = '';
        $exceeded = false;
        $ssh->exec(implode(' ', array_map(escapeshellarg(...), $args)), function (string $chunk) use (&$output, &$exceeded, $maxBytes): bool {
            if (strlen($output) + strlen($chunk) > $maxBytes) {
                $exceeded = true;

                return true;
            }
            $output .= $chunk;

            return false;
        });
        if ($exceeded || $ssh->isTimeout() || $ssh->getExitStatus() !== 0) {
            throw new ExternalSubscriptionFetchException('Ошибка или превышение лимита при загрузке подписки через SSH-сервер.');
        }

        return $output;
    }
}
