<?php

declare(strict_types=1);

namespace App\Jobs;

use App\DTOs\Subscription\NormalizedNode;
use App\Exceptions\XrayProbeFailure;
use App\Models\SubscriptionProfileHealthCheck;
use App\Models\SubscriptionType;
use App\Services\InboundHealthCheckSettings;
use App\Services\SubscriptionProfileProbe;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

final class CheckAssembledSubscriptionProfileJob implements ShouldQueue, ShouldBeEncrypted
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 80;

    public function __construct(
        public readonly int $typeId,
        public readonly string $profileKey,
        public readonly string $token,
        public readonly string $mode,
        public readonly array|NormalizedNode $subject,
        public readonly array $tests,
    ) {
        $this->onQueue('slow');
    }

    private function current()
    {
        return SubscriptionProfileHealthCheck::query()->where('flow', 'subscription:'.$this->typeId)
            ->where('profile_key', $this->profileKey)->where('run_token', $this->token);
    }

    public function handle(SubscriptionProfileProbe $probe, InboundHealthCheckSettings $settings): void
    {
        if (! $settings->enabled() || ! SubscriptionType::query()->active()->whereKey($this->typeId)->exists()
            || ! $this->current()->exists()) {
            return;
        }

        try {
            $result = $this->mode === 'json-profile'
                ? $probe->checkJsonProfile($this->subject, $this->tests)
                : $probe->checkConnectNode($this->subject, $this->tests);
        } catch (XrayProbeFailure $exception) {
            $result = ['status' => 'unhealthy', 'results' => [], 'error' => $exception->getMessage()];
        } catch (Throwable $exception) {
            report($exception);
            $result = ['status' => 'unhealthy', 'results' => [], 'error' => 'Не удалось запустить проверку профиля.'];
        }

        // A newer run or settings edit may have replaced this result while the probe was running.
        $this->current()->update([
            'status' => $result['status'], 'results' => json_encode($result['results'], JSON_THROW_ON_ERROR),
            'error' => $result['error'], 'checked_at' => now(),
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        $this->current()->update(['status' => 'unhealthy', 'error' => 'Проверка завершилась с ошибкой или по тайм-ауту.', 'checked_at' => now()]);
    }
}
