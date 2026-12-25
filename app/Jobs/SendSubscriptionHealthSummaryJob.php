<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\SubscriptionHealthOverview;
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

    public function handle(TelegramDevChatService $devChat, SubscriptionHealthOverview $overview, \App\Services\InboundHealthCheckSettings $settings): void
    {
        if (! $this->includeStaleResults && ! $settings->enabled()) {
            return;
        }

        $messages = $overview->telegramMessages(! $this->includeStaleResults);
        // Combine small subscription blocks rather than sending one notification per subscription.
        $message = '';
        foreach ($messages as $block) {
            if ($message !== '' && mb_strlen($message."\n\n".$block) > 3500) {
                $devChat->send($message, 'HTML');
                $message = '';
            }
            $message .= ($message === '' ? '' : "\n\n").$block;
        }
        if ($message !== '') {
            $devChat->send($message, 'HTML');
        }
    }
}
