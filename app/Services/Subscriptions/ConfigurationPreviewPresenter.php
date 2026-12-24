<?php

declare(strict_types=1);

namespace App\Services\Subscriptions;

use App\DTOs\Subscription\SubscriptionBuildResult;
use App\Models\XrayCustomConfig;

final class ConfigurationPreviewPresenter
{
    /** @return array<string, mixed> */
    public function present(SubscriptionBuildResult $result, XrayCustomConfig $config): array
    {
        $isUri = $result->fileExtension === 'txt';
        $content = $isUri ? base64_decode($result->content, true) : json_decode($result->content, false, flags: JSON_THROW_ON_ERROR);
        $profiles = $isUri
            ? $this->uriProfiles((string) $content, $config)
            : $this->jsonProfiles(json_decode($result->content, true, flags: JSON_THROW_ON_ERROR));

        return [
            'format' => $isUri ? 'uri' : 'json',
            'content' => $content,
            'profiles' => $profiles,
            'protocols' => collect($profiles)->pluck('protocols')->flatten()->unique()->values()->all(),
            'connection_labels' => collect($profiles)->pluck('connection_labels')->flatten()->unique()->values()->all(),
            'warnings' => $result->warnings,
        ];
    }

    private function uriProfiles(string $content, XrayCustomConfig $config): array
    {
        $parser = new SubscriptionUriParser;
        $category = $config->configGroups->first()?->name;

        return collect(preg_split('/\r\n|\n|\r/', $content) ?: [])->filter()->values()->map(
            fn (string $uri): array => [
                'name' => rawurldecode(explode('#', $uri, 2)[1] ?? $config->name),
                'category' => $category,
                'subtitle' => $config->subtitle,
                'connection_labels' => ConfigurationConnectionLabels::forUri($uri),
                'protocols' => [ConfigurationProtocol::normalize($parser->detectProtocol($uri) === 'unknown'
                    ? (string) strstr($uri, '://', true) : $parser->detectProtocol($uri))],
            ],
        )->all();
    }

    private function jsonProfiles(array $profiles): array
    {
        return collect($profiles)->filter(static fn (mixed $profile): bool => is_array($profile))->values()->map(fn (array $profile): array => [
            'name' => (string) ($profile['remarks'] ?? 'Без названия'),
            'category' => data_get($profile, 'group.name'),
            'subtitle' => $profile['subtitle'] ?? null,
            'protocols' => ConfigurationProtocol::forJsonProfile($profile),
            'connection_labels' => ConfigurationConnectionLabels::forJsonProfile($profile),
        ])->all();
    }
}
