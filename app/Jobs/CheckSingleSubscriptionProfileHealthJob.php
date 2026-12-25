<?php

declare(strict_types=1);

namespace App\Jobs;

use App\DTOs\Subscription\NormalizedNode;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class CheckSingleSubscriptionProfileHealthJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 80;

    public int $uniqueFor = 1800;

    /** @param array<string,mixed>|NormalizedNode $subject */
    public function __construct(
        public readonly string $flow,
        public readonly string $profileKey,
        public readonly string $profileName,
        public readonly string $mode,
        public readonly array|NormalizedNode $subject,
    ) {
        $this->onQueue('slow');
    }

    public function uniqueId(): string
    {
        return $this->flow.':'.$this->profileKey;
    }

    public function handle(): void
    {
        // Ignore queued standalone source probes from the previous release.
        \Illuminate\Support\Facades\Log::debug('Discarded obsolete standalone subscription health probe', ['flow' => $this->flow]);
    }
}
