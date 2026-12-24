<?php

declare(strict_types=1);

namespace App\Services\Crud;

use App\DTOs\Subscription\SubscriptionTypeData;
use App\Models\SubscriptionType;
use App\Models\SubscriptionTypeItem;
use Illuminate\Validation\ValidationException;
use App\Repositories\SubscriptionTypeRepository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class SubscriptionTypeCrudService
{
    public function __construct(private readonly SubscriptionTypeRepository $types) {}

    /** @return Collection<int, SubscriptionType> */
    public function ordered(): Collection
    {
        return $this->types->ordered();
    }

    public function create(SubscriptionTypeData $data): SubscriptionType
    {
        return DB::transaction(function () use ($data): SubscriptionType {
            $type = $this->types->create($data->toModelAttributes());
            $this->saveItems($type, $data->items);

            return $type->load('items');
        });
    }

    public function update(SubscriptionType $type, SubscriptionTypeData $data): SubscriptionType
    {
        return DB::transaction(function () use ($type, $data): SubscriptionType {
            $this->types->update($type, $data->toModelAttributes());
            $this->saveItems($type, $data->items);

            return $type->load('items');
        });
    }

    public function delete(SubscriptionType $type): void
    {
        if ($type->is_system) {
            throw new RuntimeException('Системный тип подписки нельзя удалить.');
        }

        $this->types->delete($type);
    }

    /** @param array<int, array{source_type:string,source_id:int,sort_order:int,is_free?:bool,is_enabled?:bool}> $items */
    private function saveItems(SubscriptionType $type, array $items): void
    {
        $items = $this->normalizeItems($items);
        $customIds = collect($items)->where('is_enabled', true)
            ->where('source_type', SubscriptionTypeItem::SOURCE_XRAY_CUSTOM_CONFIG)->pluck('source_id')->all();

        if ($type->format === SubscriptionType::FORMAT_JSON && $customIds !== [] && ! $this->types->assignCustomConfigsToSourceUser($customIds, $type->free_source_user_id)) {
            throw ValidationException::withMessages([
                'items' => 'Для включения пользовательских конфигураций нужен действующий служебный аккаунт.',
            ]);
        }

        $this->types->replaceItems($type, $items);
    }

    /** @param array<int, array{source_type:string,source_id:int,sort_order:int,is_free?:bool,is_enabled?:bool}> $items
     *  @return array<int, array{source_type:string,source_id:int,sort_order:int,is_free:bool,is_enabled:bool}>
     */
    private function normalizeItems(array $items): array
    {
        $seen = [];

        return collect($items)
            ->map(function (array $item, int $index) use (&$seen): array {
                $sourceType = (string) $item['source_type'];
                $sourceId = (int) $item['source_id'];
                $key = $sourceType.':'.$sourceId;

                if (isset($seen[$key])) {
                    throw new RuntimeException('Источник добавлен в тип подписки больше одного раза.');
                }

                $seen[$key] = true;

                return [
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'sort_order' => (int) ($item['sort_order'] ?? $index),
                    'is_free' => (bool) ($item['is_free'] ?? false),
                    'is_enabled' => (bool) ($item['is_enabled'] ?? true),
                ];
            })
            ->values()
            ->all();
    }
}
