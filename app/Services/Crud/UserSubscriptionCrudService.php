<?php

declare(strict_types=1);

namespace App\Services\Crud;

use App\DTOs\UserSubscription\UserSubscriptionGrantData;
use App\DTOs\UserSubscription\UserSubscriptionUpdateData;
use App\Jobs\DispatchDefaultConfigsForUserJob;
use App\Jobs\ReconcileUserAccessStateJob;
use App\Models\User;
use App\Models\UserSubscription;
use App\Repositories\UserRepository;
use App\Repositories\UserSubscriptionRepository;
use App\Services\SubscriptionService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class UserSubscriptionCrudService
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly UserSubscriptionRepository $periods,
        private readonly SubscriptionService $subscriptions,
    ) {}

    public function grant(UserSubscriptionGrantData $data, int $adminId): UserSubscription
    {
        return DB::transaction(function () use ($data, $adminId): UserSubscription {
            $user = $this->users->lockById($data->userId);

            if ($user === null || ! (bool) $user->getRawOriginal('is_active') || $user->is_free_source_user || $user->is_health_check_user) {
                throw ValidationException::withMessages(['user_id' => 'Выберите обычного активного пользователя.']);
            }

            $latestEndDate = $this->periods->latestEndDate($user);
            $startDate = $latestEndDate === null
                ? today()
                : Carbon::parse($latestEndDate)->addDay()->max(today());
            $endDate = $startDate->copy()->addDays($data->days - 1);

            $subscription = $this->periods->createGrant(
                $user,
                $startDate->toDateString(),
                $endDate->toDateString(),
                $adminId,
            );

            $this->refreshAccess($user);

            return $subscription;
        });
    }

    public function update(UserSubscription $subscription, UserSubscriptionUpdateData $data): void
    {
        DB::transaction(function () use ($subscription, $data): void {
            $user = $this->users->lockById((int) $subscription->user_id);

            if ($user === null) {
                throw ValidationException::withMessages(['end_date' => 'Пользователь не найден или удалён.']);
            }

            if ($this->periods->datesConflict($subscription, $data->startDate, $data->endDate)) {
                throw ValidationException::withMessages(['end_date' => 'Период пересекается с другой подпиской пользователя.']);
            }

            $this->periods->updateDates($subscription, $data->startDate, $data->endDate);
            $this->refreshAccess($user);
        });
    }

    private function refreshAccess(User $user): void
    {
        $this->subscriptions->syncLegacySubscriptionExpiry($user);

        if ($user->hasActiveSubscription()) {
            DispatchDefaultConfigsForUserJob::dispatch($user->id)->afterCommit();
        }

        ReconcileUserAccessStateJob::dispatch($user->id)->afterCommit();
    }
}
