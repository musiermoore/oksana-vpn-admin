<?php

declare(strict_types=1);

namespace App\Http\Requests\Subscription\Concerns;

use App\Models\SubscriptionType;
use App\Models\SubscriptionTypeItem;
use App\Models\User;
use App\Services\Subscriptions\StaticFreeXrayProfiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;

trait ValidatesStaticSubscriptionSources
{
    private function validateProfileFormats(Validator $validator, array $items): void
    {
        $profiles = collect($items)->filter(fn ($item): bool => is_array($item)
            && ($item['source_type'] ?? null) === SubscriptionTypeItem::SOURCE_XRAY_CUSTOM_CONFIG
            && (bool) ($item['is_enabled'] ?? true) && isset($item['source_id']) && is_numeric($item['source_id']));
        $formats = DB::table('xray_custom_configs')->whereIn('id', $profiles->pluck('source_id')->all())
            ->pluck('output_format', 'id');

        foreach ($profiles as $index => $item) {
            if ($formats->get($item['source_id']) !== $this->input('format')) {
                $validator->errors()->add("items.{$index}.source_type", 'Формат конфигурации должен совпадать с форматом подписки.');
            }
        }
    }

    private function validateFreeSourceAccount(Validator $validator): void
    {
        if (! $this->filled('free_source_user_id')) {
            return;
        }

        if ($this->boolean('requires_user_token') || $this->input('kind') !== SubscriptionType::KIND_CONNECT_FREE
            || $this->input('format') !== SubscriptionType::FORMAT_JSON
            || ! User::query()->freeSourceAccounts()->whereKey($this->integer('free_source_user_id'))->exists()) {
            $validator->errors()->add('free_source_user_id', 'Выберите действующую служебную учётную запись Free без пользовательских токенов.');
        }
    }

    private function addStaticSourceErrors(Validator $validator, mixed $items): void
    {
        if (! is_array($items)) {
            return;
        }

        $externalIds = [];
        $freeOverrides = [];
        $customIds = [];

        foreach ($items as $index => $item) {
            if (! is_array($item) || ! isset($item['source_type'], $item['source_id']) || ! (bool) ($item['is_enabled'] ?? true)) {
                continue;
            }

            if ($item['source_type'] === SubscriptionTypeItem::SOURCE_XRAY_CUSTOM_CONFIG
                && $this->input('kind') === SubscriptionType::KIND_CONNECT_FREE
                && $this->input('format') === SubscriptionType::FORMAT_JSON) {
                if ((bool) ($item['is_free'] ?? false)) {
                    $customIds[$index] = (int) $item['source_id'];
                } else {
                    $validator->errors()->add("items.{$index}.is_free", 'Отметьте источник Free для публичной выдачи.');
                }

                continue;
            }

            if ($item['source_type'] !== SubscriptionTypeItem::SOURCE_EXTERNAL_SUBSCRIPTION) {
                $validator->errors()->add("items.{$index}.source_type", 'Статическая ссылка может содержать только бесплатные внешние подписки.');
                continue;
            }

            $externalIds[$index] = (int) $item['source_id'];
            $freeOverrides[$index] = (bool) ($item['is_free'] ?? false);
        }

        $this->validateStaticXraySources($validator, $customIds);

        if ($externalIds === [] && $customIds === []) {
            $validator->errors()->add('items', 'Добавьте хотя бы один бесплатный источник, допустимый для статической выдачи.');
        }

        if ($externalIds === []) {

            return;
        }

        $sourceFreeFlags = DB::table('vless_external_subscriptions')
            ->whereIn('id', array_values($externalIds))
            ->pluck('is_free', 'id');

        foreach ($externalIds as $index => $sourceId) {
            if ($sourceFreeFlags->has($sourceId) && ($sourceFreeFlags->get($sourceId) || $freeOverrides[$index])) {
                continue;
            }

            $validator->errors()->add("items.{$index}.source_id", 'Статическая ссылка может содержать только бесплатные внешние подписки.');
        }
    }

    /** @param array<int, int> $customIds */
    private function validateStaticXraySources(Validator $validator, array $customIds): void
    {
        if ($customIds === []) {
            return;
        }

        $sourceId = $this->integer('free_source_user_id');
        $source = $sourceId > 0 ? User::query()->freeSourceAccounts()->find($sourceId) : null;

        if ($sourceId > 0 && $source === null) {
            return;
        }

        if ($sourceId === 0 && ! User::query()->where('is_health_check_user', true)->exists()) {
            $validator->errors()->add('items', 'Для Xray в статическом Free нужен системный пользователь проверки доступности.');

            return;
        }

        $profiles = app(StaticFreeXrayProfiles::class);
        $checks = $profiles->checkConfigs(array_values($customIds), source: $source);
        foreach ($customIds as $index => $id) {
            if (! $checks->has($id) || $checks[$id]['reason'] !== null) {
                $validator->errors()->add("items.{$index}.source_id", $profiles->errorMessage($checks[$id]['reason'] ?? null));
            }
        }
    }
}
