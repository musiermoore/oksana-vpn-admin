<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\XrayGeodataBuilder;
use App\Services\Geodata\GeodataBuildService;
use Illuminate\Console\Command;
use RuntimeException;

final class BuildGeodataCommand extends Command
{
    protected $signature = 'geodata:build {--id=}';
    protected $description = 'Build and validate opted-in geodata drafts without publishing';

    public function handle(GeodataBuildService $service): int
    {
        $query = XrayGeodataBuilder::query();
        if ($this->option('id')) {
            $query->whereKey((int) $this->option('id'));
        } else {
            $query->where('auto_update', true);
        }
        $failed = false;
        foreach ($query->lazyById() as $builder) {
            try {
                $version = $service->build($builder);
                $this->info($builder->name.': '.substr($version->version, 0, 12));
            } catch (RuntimeException $exception) {
                $failed = true;
                $this->warn($builder->name.': '.$exception->getMessage());
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
