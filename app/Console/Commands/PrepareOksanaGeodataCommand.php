<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\XrayGeodataBuilder;
use App\Services\Geodata\GeodataBuildService;
use App\Services\Geodata\OksanaGeodataPreset;
use Illuminate\Console\Command;
use RuntimeException;

final class PrepareOksanaGeodataCommand extends Command
{
    protected $signature = 'geodata:prepare-oksana {--without-build : Only create the draft definition}';
    protected $description = 'Prepare the reusable Oksana Universal geodata draft without publishing';

    public function handle(GeodataBuildService $service): int
    {
        $preset = OksanaGeodataPreset::definition();
        $builder = XrayGeodataBuilder::query()->firstOrCreate(['name' => $preset['name']], $preset);
        $this->info('Draft #'.$builder->id.': '.$builder->name);
        if (! $builder->wasRecentlyCreated) {
            $this->info('Existing settings retained.');
        }
        if ($this->option('without-build')) {
            return self::SUCCESS;
        }
        try {
            $version = $service->build($builder);
            $this->info('Validated draft '.$version->version);

            return self::SUCCESS;
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
