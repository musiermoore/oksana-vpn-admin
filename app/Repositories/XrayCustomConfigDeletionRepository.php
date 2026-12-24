<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\SubscriptionTypeItem;
use App\Models\XrayCustomConfig;

final class XrayCustomConfigDeletionRepository
{
    public function lockForDeletion(int $id): XrayCustomConfig
    {
        return XrayCustomConfig::query()->lockForUpdate()->findOrFail($id);
    }

    public function usedInSubscriptions(XrayCustomConfig $config): bool
    {
        return SubscriptionTypeItem::query()
            ->where('source_type', SubscriptionTypeItem::SOURCE_XRAY_CUSTOM_CONFIG)
            ->where('source_id', $config->id)
            ->exists();
    }

    public function hasUserAssignments(XrayCustomConfig $config): bool
    {
        return $config->userAssignments()->exists();
    }

    public function delete(XrayCustomConfig $config): void
    {
        // Polymorphic group links have no foreign key to the profile; other owned links cascade.
        $config->configGroups()->detach();
        $config->delete();
    }
}
