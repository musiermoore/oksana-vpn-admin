<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\User;
use App\Models\UserSubscription;
use Illuminate\Database\Eloquent\Collection;

final class UserSubscriptionRepository
{
    public function grantableUsers(): Collection
    {
        return User::query()
            ->where('is_active', true)
            ->where('is_free_source_user', false)
            ->whereNull('is_health_check_user')
            ->with('latestSubscription')
            ->orderBy('name')
            ->get();
    }

    public function latestEndDate(User $user): ?string
    {
        return $user->subscriptions()->max('end_date');
    }

    public function createGrant(User $user, string $startDate, string $endDate, int $adminId): UserSubscription
    {
        return $user->subscriptions()->create([
            'start_date' => $startDate,
            'end_date' => $endDate,
            'price' => 0,
            'source' => 'admin',
            'meta' => ['granted_by_user_id' => $adminId],
        ]);
    }

    public function datesConflict(UserSubscription $subscription, string $startDate, string $endDate): bool
    {
        return UserSubscription::query()
            ->where('user_id', $subscription->user_id)
            ->whereKeyNot($subscription->getKey())
            ->where('start_date', '<=', $endDate)
            ->where('end_date', '>=', $startDate)
            ->exists();
    }

    public function updateDates(UserSubscription $subscription, string $startDate, string $endDate): void
    {
        $subscription->update(['start_date' => $startDate, 'end_date' => $endDate]);
    }
}
