<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\SubscriptionType;
use App\Models\SubscriptionTypeItem;
use App\Models\User;
use App\Models\XrayCustomConfig;
use App\Models\XrayCustomConfigUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

final class SubscriptionTypeRepository
{
    /** @return Collection<int, SubscriptionType> */
    public function ordered(): Collection
    {
        return SubscriptionType::query()
            ->with('items')
            ->orderBy('is_system', 'desc')
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    public function create(array $attributes): SubscriptionType
    {
        return SubscriptionType::query()->create($attributes);
    }

    public function update(SubscriptionType $type, array $attributes): SubscriptionType
    {
        $type->update($attributes);

        return $type->refresh();
    }

    /** @param array<int, array{source_type:string,source_id:int,sort_order:int,is_free:bool,is_enabled:bool}> $items */
    public function replaceItems(SubscriptionType $type, array $items): void
    {
        $type->items()->delete();
        $type->items()->createMany($items);
    }

    /** @param list<int> $configIds */
    public function assignCustomConfigsToSourceUser(array $configIds, ?int $sourceUserId = null): bool
    {
        $configIds = XrayCustomConfig::query()
            ->whereIn('id', $configIds)
            ->whereDoesntHave('geodataTestGrant')
            ->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if ($configIds === []) {
            return true;
        }

        $userId = $sourceUserId === null
            ? User::query()->where('is_health_check_user', true)->value('id')
            : User::query()->freeSourceAccounts()->whereKey($sourceUserId)->value('id');

        if ($userId === null) {
            return false;
        }

        $rows = array_map(fn (int $configId): array => [
            'xray_custom_config_id' => $configId,
            'user_id' => (int) $userId,
        ], $configIds);

        XrayCustomConfigUser::query()->upsert($rows, ['xray_custom_config_id', 'user_id'], ['xray_custom_config_id']);

        return true;
    }

    /** @return list<int> */
    public function requiredPublicSourceUserIds(XrayCustomConfig $config): array
    {
        if (! $config->is_active || ! $config->is_public || ! $config->is_free) {
            return [];
        }

        $sourceIds = SubscriptionType::query()->active()
            ->where('kind', SubscriptionType::KIND_CONNECT_FREE)
            ->where('format', SubscriptionType::FORMAT_JSON)
            ->where('requires_user_token', false)
            ->whereHas('items', fn (Builder $items) => $items
                ->where('source_type', SubscriptionTypeItem::SOURCE_XRAY_CUSTOM_CONFIG)
                ->where('source_id', $config->id)
                ->where('is_enabled', true)
                ->where('is_free', true))
            ->pluck('free_source_user_id');

        $ids = User::query()->freeSourceAccounts()->whereKey($sourceIds->filter()->unique()->values()->all())->pluck('id');
        if ($sourceIds->containsStrict(null)) {
            $healthId = User::query()->where('is_health_check_user', true)->value('id');
            if ($healthId !== null) {
                $ids->push($healthId);
            }
        }

        return $ids->map(fn ($id): int => (int) $id)->all();
    }

    public function delete(SubscriptionType $type): void
    {
        $type->delete();
    }
}
