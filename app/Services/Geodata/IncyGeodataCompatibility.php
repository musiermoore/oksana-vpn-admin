<?php

declare(strict_types=1);

namespace App\Services\Geodata;

use App\DTOs\Subscription\SubscriptionBuildResult;
use App\Models\User;
use App\Models\XrayRoutingGeodata;
use Illuminate\Http\Request;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/** Produces standalone Xray rules for INCY without changing installed routing profiles. */
final class IncyGeodataCompatibility
{
    private const MAX_DAT_BYTES = 32 * 1024 * 1024;

    private const MAX_RULES = 100000;

    private const MAX_JSON_BYTES = 32 * 1024 * 1024;

    public function __construct(private readonly ManagedGeodataAssetResolver $assets, private readonly GeodataWire $wire, private readonly IncyGeodataHeader $header) {}

    public static function isIncy(Request $request): bool
    {
        $app = strtolower(trim($request->string('app')->toString()));

        return $app === 'incy' || ($app === '' && (
            str_contains(strtolower((string) $request->userAgent()), 'incy')
            || strtolower((string) $request->header('x-client')) === 'incy'
        ));
    }

    public function adapt(SubscriptionBuildResult $result, Request $request, ?User $user = null, ?XrayRoutingGeodata $selection = null): SubscriptionBuildResult
    {
        if (! self::isIncy($request) || ! in_array($result->fileExtension, ['json', 'txt'], true)) {
            return $result;
        }
        try {
            if ($selection !== null) {
                return $this->adaptSelected($result, $request, $user, $selection);
            }
            if ($result->fileExtension !== 'json') {
                return $result;
            }
            $profiles = json_decode($result->content, false, flags: JSON_THROW_ON_ERROR);
            if (! is_array($profiles)) {
                return $result;
            }
            $routing = $this->header->value($profiles, $request, $user);
            if ($routing !== null) {
                return $this->withHeader($result, $routing);
            }
            $changed = false;
            $budget = self::MAX_RULES;
            foreach ($profiles as $profile) {
                $cache = [];
                if ($profile instanceof stdClass && $this->expand($profile, $user, $cache, $budget)) {
                    $changed = true;
                }
            }
            if (! $changed) {
                return $result;
            }
            $content = json_encode($profiles, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (strlen($content) > self::MAX_JSON_BYTES) {
                throw new RuntimeException('Превышен размер совместимой подписки.');
            }

            // Mixed managed sets stay independent. A remaining unambiguous
            // legacy pair can still be downloaded by INCY automatically.
            return $this->withHeader(
                new SubscriptionBuildResult($content, $result->contentType, $result->fileExtension, $result->warnings),
                $this->header->value($profiles, $request, $user),
            );
        } catch (RuntimeException|\JsonException $exception) {
            // Never send a partial expansion: removing a matcher could change the chosen outbound.
            throw new ServiceUnavailableHttpException(null, 'Не удалось подготовить геоданные для INCY.', $exception);
        }
    }

    private function adaptSelected(SubscriptionBuildResult $result, Request $request, ?User $user, XrayRoutingGeodata $selection): SubscriptionBuildResult
    {
        $pair = $this->header->configuredPair($selection);
        if ($pair === null || ($routing = $this->header->forPair($pair, $request, $user)) === null) {
            throw new RuntimeException('Общие геоданные INCY недоступны. Выберите другой набор в подписке.');
        }
        if ($result->fileExtension !== 'json') {
            return $this->withHeader($result, $routing);
        }
        $profiles = json_decode($result->content, false, flags: JSON_THROW_ON_ERROR);
        if (! is_array($profiles)) {
            return $this->withHeader($result, $routing);
        }
        $budget = self::MAX_RULES;
        foreach ($profiles as $profile) {
            if (! $profile instanceof stdClass) {
                continue;
            }
            if ($this->header->matches($profile, $pair)) {
                // The profile and global header agree, so preserve the per-profile
                // asset metadata for clients that provision files from JSON.
                continue;
            }
            $cache = [];
            $this->expand($profile, $user, $cache, $budget);
            // Do not let a scheduled core update restore a different legacy pair.
            unset($profile->geodata);
        }
        $content = json_encode($profiles, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($content) > self::MAX_JSON_BYTES) {
            throw new RuntimeException('Превышен размер совместимой подписки.');
        }

        return new SubscriptionBuildResult($content, $result->contentType, $result->fileExtension, $result->warnings, $routing);
    }

    private function withHeader(SubscriptionBuildResult $result, ?string $routing): SubscriptionBuildResult
    {
        return new SubscriptionBuildResult($result->content, $result->contentType, $result->fileExtension, $result->warnings, $routing);
    }

    private function expand(stdClass $profile, ?User $user, array &$cache, int &$budget): bool
    {
        $urls = [];
        $managed = false;
        $assets = $profile->geodata->assets ?? null;
        if (! is_array($assets)) {
            return false;
        }
        foreach ($assets as $asset) {
            if (! is_string($asset->file ?? null) || ! is_string($asset->url ?? null)) {
                continue;
            }
            $urls[$asset->file][] = $asset->url;
            $managed = $managed || $this->assets->isManaged($asset->url);
        }
        if (! $managed) {
            return false;
        }
        if (! empty($profile->routing->script)) {
            throw new RuntimeException('Маршрутизация со скриптом требует отдельной проверки геоданных.');
        }
        foreach ($profile->routing->rules ?? [] as $rule) {
            if (! $rule instanceof stdClass) {
                throw new RuntimeException('Некорректное правило маршрутизации.');
            }
            $this->expandFields($rule, ['domain' => 'geosite', 'domains' => 'geosite', 'ip' => 'geoip', 'source' => 'geoip', 'sourceIP' => 'geoip', 'localIP' => 'geoip'], $urls, $user, $cache, $budget);
        }
        foreach ($profile->dns->servers ?? [] as $server) {
            if ($server instanceof stdClass) {
                $this->expandFields($server, ['domains' => 'geosite', 'expectIPs' => 'geoip', 'unexpectedIPs' => 'geoip'], $urls, $user, $cache, $budget);
            }
        }
        unset($profile->geodata);
        // Other reference locations (e.g. DNS hosts keys and extension files) need
        // different conversion rules. Do not silently emit an incomplete config.
        $this->assertNoReferences($profile);

        return true;
    }

    private function expandFields(stdClass $object, array $fields, array $urls, ?User $user, array &$cache, int &$budget): void
    {
        foreach ($fields as $field => $kind) {
            $value = $object->{$field} ?? null;
            if (is_string($value)) {
                // Xray's StringList accepts a comma-delimited JSON string.
                $value = explode(',', $value);
            }
            if (! is_array($value)) {
                continue;
            }
            $expanded = [];
            foreach ($value as $rule) {
                if (! is_string($rule)) {
                    throw new RuntimeException('Некорректный список геоправил.');
                }
                if (! str_starts_with($rule, $kind.':')) {
                    $expanded[] = $rule;

                    continue;
                }
                $rules = $this->expandRule($kind, substr($rule, strlen($kind) + 1), $urls, $user, $cache);
                $budget -= count($rules);
                if ($budget < 0) {
                    throw new RuntimeException('Слишком много развёрнутых геоправил.');
                }
                array_push($expanded, ...$rules);
            }
            $object->{$field} = array_values(array_unique($expanded, SORT_STRING));
        }
    }

    /** @return list<string> */
    private function expandRule(string $kind, string $reference, array $urls, ?User $user, array &$cache): array
    {
        if (! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,127}$/D', $reference)) {
            throw new RuntimeException('Фильтры атрибутов и инверсные геоправила пока нельзя развернуть.');
        }
        $file = $kind.'.dat';
        if (count($urls[$file] ?? []) !== 1) {
            throw new RuntimeException('Неоднозначный источник '.$file.'.');
        }
        $url = $urls[$file][0];
        if (! isset($cache[$url])) {
            $path = $this->assets->path($url, $file, $user);
            if (filesize($path) > self::MAX_DAT_BYTES) {
                throw new RuntimeException('Слишком большой DAT-файл.');
            }
            $data = file_get_contents($path, length: self::MAX_DAT_BYTES + 1);
            if ($data === false || strlen($data) > self::MAX_DAT_BYTES) {
                throw new RuntimeException('Не удалось прочитать DAT-файл.');
            }
            $cache[$url] = $this->wire->decode($data);
        }
        $entry = $cache[$url][strtoupper($reference)] ?? null;
        if ($entry === null) {
            throw new RuntimeException('Геокатегория отсутствует в выбранной версии.');
        }

        return $kind === 'geosite' ? $this->wire->domainRules($entry) : $this->wire->cidrRules($entry);
    }

    private function assertNoReferences(mixed $value): void
    {
        if (is_string($value) && preg_match('/^(geosite|geoip|ext|ext-ip|ext-domain):/i', $value)) {
            throw new RuntimeException('Не удалось развернуть ссылку на внешнюю геокатегорию.');
        }
        if (is_array($value) || $value instanceof stdClass) {
            foreach ($value as $key => $child) {
                $this->assertNoReferences($key);
                $this->assertNoReferences($child);
            }
        }
    }
}
