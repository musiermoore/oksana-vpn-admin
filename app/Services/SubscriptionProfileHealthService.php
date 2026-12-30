<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\CheckAssembledSubscriptionProfileJob;
use App\Models\SubscriptionProfileHealthCheck;
use App\Models\SubscriptionType;
use App\Models\User;
use App\Models\VlessExternalSubscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class SubscriptionProfileHealthService
{
    public function __construct(
        private readonly HealthCheckUserService $healthCheckUser,
        private readonly AssembledSubscriptionProfiles $profiles,
    ) {}

    public function check(): void
    {
        $user = $this->healthCheckUser->get();
        $types = SubscriptionType::query()->active()->with('items')->get();
        SubscriptionProfileHealthCheck::query()->where('flow', 'like', 'subscription:%')
            ->whereNotIn('flow', $types->map(fn (SubscriptionType $type): string => 'subscription:'.$type->id))->delete();

        foreach ($types as $type) {
            $this->checkType($type, $user);
        }
    }

    private function checkType(SubscriptionType $type, User $user): void
    {
        $flow = 'subscription:'.$type->id;
        $token = (string) Str::uuid();

        if (! in_array($type->format, [SubscriptionType::FORMAT_JSON, SubscriptionType::FORMAT_URI], true)) {
            $this->recordIssue($flow, 'flow-error', 'Неподдерживаемый формат', 'unsupported', 'Проверка этого формата подписки пока не поддерживается.');
            return;
        }

        try {
            $profiles = $this->profiles->build($type, $user);
        } catch (Throwable $exception) {
            report($exception);
            $this->recordIssue($flow, 'flow-error', 'Ошибка формирования подписки', 'unhealthy', 'Не удалось сформировать подписку.');
            return;
        }

        if ($profiles === []) {
            $this->recordIssue($flow, 'no-profiles', 'Нет профилей', 'unknown', 'Подписка не выдаёт ни одной конфигурации.');
            return;
        }

        $enabledSourceIds = VlessExternalSubscription::query()
            ->where('is_active', true)
            ->where('health_check_enabled', true)
            ->pluck('id')->all();
        $profiles = array_values(array_filter($profiles, fn (array $profile): bool =>
            array_diff($profile['external_subscription_ids'], $enabledSourceIds) === []
        ));

        if ($profiles === []) {
            $this->recordIssue($flow, 'no-profiles', 'Проверки отключены', 'unknown', 'Health Checker отключён для источников всех профилей.');
            return;
        }

        DB::transaction(function () use ($profiles, $type, $flow, $token): void {
            SubscriptionProfileHealthCheck::query()->where('flow', $flow)
                ->whereNotIn('profile_key', array_column($profiles, 'key'))->delete();

            $previous = SubscriptionProfileHealthCheck::query()->where('flow', $flow)->get()->keyBy('profile_key');
            $now = now();
            $rows = array_map(function (array $profile) use ($flow, $token, $previous, $now, $type): array {
                $tests = SubscriptionHealthTests::forProfile($type, $profile['key']);
                $fingerprint = hash('sha256', serialize([$profile['subject'], $tests]));
                $old = $previous->get($profile['key']);
                $unchanged = $old?->profile_fingerprint === $fingerprint && $old?->checked_at !== null;
                return [
                    'flow' => $flow, 'profile_key' => $profile['key'],
                    'name' => Str::limit($profile['name'], 255, ''), 'group_name' => Str::limit($profile['group'], 255, ''),
                    'profile_fingerprint' => $fingerprint, 'run_token' => $token,
                    'status' => $unchanged ? $old->status : 'pending',
                    'checked_at' => $unchanged ? $old->checked_at : null,
                    'results' => json_encode($unchanged ? $old->results : [], JSON_THROW_ON_ERROR),
                    'error' => $unchanged ? $old->error : null,
                    'created_at' => $now, 'updated_at' => $now,
                ];
            }, $profiles);
            SubscriptionProfileHealthCheck::query()->upsert($rows, ['flow', 'profile_key'], [
                'name', 'group_name', 'profile_fingerprint', 'run_token', 'status', 'checked_at', 'results', 'error', 'updated_at',
            ]);

            foreach ($profiles as $profile) {
                CheckAssembledSubscriptionProfileJob::dispatch(
                    $type->id, $profile['key'], $token, $profile['mode'], $profile['subject'],
                    SubscriptionHealthTests::forProfile($type, $profile['key']),
                    $profile['external_subscription_ids'],
                )->afterCommit();
            }
        });
    }

    private function recordIssue(string $flow, string $key, string $name, string $status, string $error): void
    {
        DB::transaction(function () use ($flow, $key, $name, $status, $error): void {
            SubscriptionProfileHealthCheck::query()->where('flow', $flow)->where('profile_key', '!=', $key)->delete();
            SubscriptionProfileHealthCheck::query()->updateOrCreate(['flow' => $flow, 'profile_key' => $key], [
                'name' => $name, 'group_name' => $name, 'run_token' => null,
                'status' => $status, 'results' => [], 'error' => $error, 'checked_at' => now(),
            ]);
        });
    }
}
