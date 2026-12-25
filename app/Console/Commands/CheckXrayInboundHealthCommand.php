<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\InboundHealthCheckScheduler;
use Illuminate\Console\Command;

final class CheckXrayInboundHealthCommand extends Command
{
    protected $signature = 'xray-inbounds:check-health';

    protected $description = 'Queue health checks for assembled subscriptions';

    public function handle(InboundHealthCheckScheduler $scheduler): int
    {
        $subscriptionCount = $scheduler->dispatch();

        $this->info(sprintf('Queued checks for %d active subscription types.', $subscriptionCount));

        return self::SUCCESS;
    }
}
