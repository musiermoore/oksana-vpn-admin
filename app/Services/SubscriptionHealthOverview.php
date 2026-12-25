<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\HealthCheck\UpdateSubscriptionHealthTestsData;
use App\Models\SubscriptionProfileHealthCheck;
use App\Models\SubscriptionType;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SubscriptionHealthOverview
{
    public function subscriptions(bool $freshOnly = false): array
    {
        $types = SubscriptionType::query()->active()->ordered()->get();
        $flows = $types->map(fn (SubscriptionType $type): string => 'subscription:'.$type->id);
        $rows = SubscriptionProfileHealthCheck::query()->whereIn('flow', $flows)->orderBy('group_name')->orderBy('name')->get()->groupBy('flow');

        return $types->map(function (SubscriptionType $type) use ($rows, $freshOnly): array {
            $profiles = $rows->get('subscription:'.$type->id, collect())->map(
                function (SubscriptionProfileHealthCheck $row) use ($freshOnly): array {
                    $stale = $freshOnly && ($row->checked_at === null || $row->checked_at->lt(now()->subMinutes(30)));
                    return [
                        'key' => $row->profile_key, 'name' => $row->name,
                        'group' => $row->group_name ?? $row->name,
                        'status' => $stale && $row->status !== 'pending' ? 'unknown' : $row->status,
                        'results' => $row->results ?? [], 'error' => $row->error,
                        'checked_at' => $row->checked_at?->toIso8601String(),
                    ];
                },
            )->values();
            $issue = $profiles->first(fn (array $row): bool => in_array($row['key'], ['flow-error', 'no-profiles'], true));
            return [
                'id' => $type->id, 'name' => $type->name, 'slug' => $type->slug,
                'tests' => $type->health_tests ?? SubscriptionHealthTests::DEFAULTS,
                'overrides' => $type->health_overrides ?? [],
                'issue' => $issue,
                'profiles' => $profiles->reject(fn (array $row): bool => in_array($row['key'], ['flow-error', 'no-profiles'], true))->values()->all(),
            ];
        })->all();
    }

    public function save(SubscriptionType $type, UpdateSubscriptionHealthTestsData $data): void
    {
        DB::transaction(function () use ($type, $data): void {
            $type = SubscriptionType::query()->lockForUpdate()->findOrFail($type->id);
            $flow = 'subscription:'.$type->id;
            $rows = SubscriptionProfileHealthCheck::query()->where('flow', $flow);
            if ($data->profileKey === null) {
                $type->health_tests = $data->inherit ? null : $data->tests;
            } else {
                $rows->where('profile_key', $data->profileKey);
                $overrides = $type->health_overrides ?? [];
                if ($data->inherit) {
                    unset($overrides[$data->profileKey]);
                } elseif ($rows->exists()) {
                    $overrides[$data->profileKey] = $data->tests;
                } else {
                    throw ValidationException::withMessages(['profile_key' => 'Профиль больше не входит в подписку.']);
                }
                $type->health_overrides = $overrides;
            }
            $type->save();
            $rows->update(['run_token' => null, 'status' => 'unknown', 'results' => null, 'checked_at' => null, 'error' => null]);
        });
    }

    /** @return list<array{name:string,healthy:int,total:int,rows:array}> */
    public function summarySections(bool $freshOnly): array
    {
        return array_map(function (array $subscription): array {
            $profiles = collect($subscription['profiles']);
            $rows = [];
            if ($subscription['issue'] !== null || $profiles->isEmpty()) {
                $rows[] = [
                    'name' => $subscription['issue']['error'] ?? 'Нет результатов проверки',
                    'status' => 'warning', 'healthy' => null, 'total' => null,
                ];
            }
            foreach ($profiles->groupBy('group') as $group => $members) {
                $healthy = $members->where('status', 'healthy')->count();
                if ($healthy === $members->count()) {
                    continue;
                }
                $rows[] = [
                    'name' => $group, 'healthy' => $healthy, 'total' => $members->count(),
                    'status' => $members->where('status', 'unhealthy')->count() === $members->count() ? 'unhealthy' : 'warning',
                ];
            }

            return [
                'name' => $subscription['name'], 'healthy' => $profiles->where('status', 'healthy')->count(),
                'total' => $profiles->count(), 'rows' => $rows,
            ];
        }, $this->subscriptions($freshOnly));
    }

    /** @return list<string> HTML messages under Telegram's size limit */
    public function telegramMessages(bool $freshOnly): array
    {
        $messages = [];
        foreach ($this->summarySections($freshOnly) as $subscription) {
            $header = '<b>Подписка '.e($subscription['name']).'</b> '.$subscription['healthy'].'/'.$subscription['total'];
            $lines = [$header];
            foreach ($subscription['rows'] as $row) {
                $emoji = $row['status'] === 'unhealthy' ? '❌' : '⚠️';
                $count = $row['total'] === null ? '' : ' - '.$row['healthy'].'/'.$row['total'];
                $lines[] = $emoji.' '.e($row['name']).$count;
            }
            $messages = [...$messages, ...$this->splitLines($lines, $header)];
        }

        return $messages === [] ? ['Нет активных подписок для проверки.'] : $messages;
    }

    private function splitLines(array $lines, string $header): array
    {
        $messages = [];
        $message = '';
        foreach ($lines as $line) {
            if ($message !== '' && mb_strlen($message."\n".$line) > 3500) {
                $messages[] = $message;
                $message = $header;
            }
            $message .= ($message === '' ? '' : "\n").$line;
        }
        if ($message !== '') {
            $messages[] = $message;
        }

        return $messages;
    }
}
