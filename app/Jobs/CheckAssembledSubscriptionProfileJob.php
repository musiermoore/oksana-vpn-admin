<?php

declare(strict_types=1);

namespace App\Jobs;

use App\DTOs\Subscription\NormalizedNode;
use App\Exceptions\XrayProbeFailure;
use App\Models\SubscriptionProfileHealthCheck;
use App\Models\SubscriptionType;
use App\Models\VlessExternalSubscription;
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

    // Old queued jobs have no provenance and must not connect after this update.
    /** @var list<int>|null */
    public ?array $externalSubscriptionIds = null;

    public function __construct(
        public readonly int $typeId,
        public readonly string $profileKey,
        public readonly string $token,
        public readonly string $mode,
        public readonly array|NormalizedNode $subject,
        public readonly array $tests,
        ?array $externalSubscriptionIds = null,
    ) {
        $this->externalSubscriptionIds = $externalSubscriptionIds;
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

        if (! $this->sourcesEnabled()) {
            $this->current()->delete();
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

    private function sourcesEnabled(): bool
    {
        if ($this->externalSubscriptionIds === null) {
            return false;
        }

        if ($this->externalSubscriptionIds === []) {
            return true;
        }

        return VlessExternalSubscription::query()
            ->whereIn('id', $this->externalSubscriptionIds)
            ->where('is_active', true)
            ->where('health_check_enabled', true)
            ->count() === count($this->externalSubscriptionIds);
    }

    public function failed(?Throwable $exception): void
    {
        $this->current()->update(['status' => 'unhealthy', 'error' => 'Проверка завершилась с ошибкой или по тайм-ауту.', 'checked_at' => now()]);
    }
}
