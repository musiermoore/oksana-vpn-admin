<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\Subscription\NormalizedNode;
use App\Models\SubscriptionType;
use App\Models\User;
use App\Services\Subscriptions\SubscriptionTypeBuilderService;
use App\Services\Subscriptions\SubscriptionUriParser;
use RuntimeException;

final class AssembledSubscriptionProfiles
{
    public function __construct(
        private readonly SubscriptionTypeBuilderService $builder,
        private readonly SubscriptionUriParser $parser,
    ) {}

    /** @return list<array{name:string,group:string,key:string,mode:string,subject:array|NormalizedNode,external_subscription_ids:list<int>}> */
    public function build(SubscriptionType $type, User $user): array
    {
        $result = $type->requires_user_token ? $this->builder->build($user, $type) : $this->builder->buildStatic($type);

        $entries = match ($type->format) {
            SubscriptionType::FORMAT_JSON => $this->jsonProfiles($result->content),
            SubscriptionType::FORMAT_URI => $this->uriProfiles($result->content),
            default => throw new RuntimeException('Формат подписки пока не поддерживается проверкой.'),
        };

        if (count($entries) !== count($result->externalSubscriptionIdsByProfile)) {
            throw new RuntimeException('Не удалось определить источники профилей для проверки.');
        }

        $occurrences = [];
        foreach ($entries as $index => &$entry) {
            $entry['external_subscription_ids'] = $result->externalSubscriptionIdsByProfile[$index];
            $identity = $entry['group']."\0".$entry['name'];
            $occurrences[$identity] = ($occurrences[$identity] ?? 0) + 1;
            $entry['key'] = hash('sha256', $identity."\0".$occurrences[$identity]);
        }
        unset($entry);

        return $entries;
    }

    private function jsonProfiles(string $content): array
    {
        $profiles = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($profiles) || ! array_is_list($profiles)) {
            throw new RuntimeException('Подписка не сформировала список JSON-профилей.');
        }

        return array_map(function (mixed $profile, int $index): array {
            if (! is_array($profile) || ! is_array($profile['outbounds'] ?? null)) {
                throw new RuntimeException('Некорректный JSON-профиль в подписке.');
            }
            $name = trim((string) ($profile['remarks'] ?? '')) ?: 'Профиль №'.($index + 1);
            return ['name' => $name, 'group' => $this->group($name, data_get($profile, 'group.name')), 'mode' => 'json-profile', 'subject' => $profile];
        }, $profiles, array_keys($profiles));
    }

    private function uriProfiles(string $content): array
    {
        $decoded = base64_decode($content, true);
        if ($decoded === false) {
            throw new RuntimeException('Подписка не сформировала список URI.');
        }

        $lines = preg_split('/\R/', trim($decoded), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_map(function (string $uri, int $index): array {
            $name = trim(rawurldecode(explode('#', $uri, 2)[1] ?? '')) ?: 'Профиль №'.($index + 1);
            $node = new NormalizedNode(
                id: 'assembled-'.$index, serverName: $name, sortGroupOrder: 0, sortItemOrder: $index,
                protocol: $this->parser->detectProtocol($uri), transport: $this->parser->detectTransport($uri),
                uri: $uri, serverId: 0, configId: 0, sourceType: 'subscription-health', sortServerName: $name,
                meta: ['name' => $name],
            );

            return ['name' => $name, 'group' => $this->group($name), 'mode' => 'connect-node', 'subject' => $node];
        }, $lines, array_keys($lines));
    }

    private function group(string $name, mixed $group = null): string
    {
        return is_string($group) && trim($group) !== '' ? trim($group) : trim(explode(' • ', $name, 2)[0]);
    }
}
