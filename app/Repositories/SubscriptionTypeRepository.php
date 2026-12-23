<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\SubscriptionType;
use App\Models\User;
use App\Models\XrayCustomConfigUser;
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

    public function delete(SubscriptionType $type): void
    {
        $type->delete();
    }
}
