<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\SubscriptionHealthOverview;
use App\Services\HealthCheckSummaryImageRenderer;
use App\Services\InboundHealthCheckSettings;
use Illuminate\Support\Facades\Log;
use Throwable;
use App\Services\TelegramDevChatService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class SendSubscriptionHealthSummaryJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 30;
    public int $uniqueFor = 120;

    public function __construct(public bool $includeStaleResults = false) {}

    public function uniqueId(): string
    {
        return 'subscription-health-failure-summary'.($this->includeStaleResults ? '-manual' : '');
    }

    public function handle(TelegramDevChatService $devChat, SubscriptionHealthOverview $overview, InboundHealthCheckSettings $settings, HealthCheckSummaryImageRenderer $renderer): void
    {
        if (! $this->includeStaleResults && ! $settings->enabled()) {
            return;
        }

        try {
            $images = $renderer->render($overview->summarySections(! $this->includeStaleResults), $this->includeStaleResults);
        } catch (Throwable $exception) {
            // A missing font or image library must not suppress the monitoring summary.
            Log::warning('Unable to render subscription health summary', ['exception' => $exception::class]);
            foreach ($overview->telegramMessages(! $this->includeStaleResults) as $message) {
                $devChat->send($message, 'HTML');
            }
            return;
        }

        foreach ($images as $index => $image) {
            $caption = 'Состояние подписок'.(count($images) > 1 ? ' ('.($index + 1).'/'.count($images).')' : '');
            $devChat->sendPhoto($image, $caption);
        }
    }
}
