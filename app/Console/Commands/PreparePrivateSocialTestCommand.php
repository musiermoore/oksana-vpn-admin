<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\SubscriptionType;
use App\Models\User;
use App\Models\XrayCustomConfig;
use App\Models\XrayGeodataBuilder;
use App\Services\Geodata\GeodataBuildService;
use App\Services\Geodata\OksanaGeodataPreset;
use App\Services\Geodata\PrivateSocialTestService;
use Illuminate\Console\Command;
use RuntimeException;

final class PreparePrivateSocialTestCommand extends Command
{
    protected $signature = 'geodata:private-social-test {source} {user} {--type=app}';
    protected $description = 'Create one private test profile using signed unpublished geodata for 7 days';

    public function handle(GeodataBuildService $builds, PrivateSocialTestService $tests): int
    {
        try {
            $source = XrayCustomConfig::query()->findOrFail((int) $this->argument('source'));
            $user = User::query()->findOrFail((int) $this->argument('user'));
            $type = SubscriptionType::query()->where('slug', $this->option('type'))->firstOrFail();
            $builder = XrayGeodataBuilder::query()->firstOrCreate(['name' => OksanaGeodataPreset::NAME], OksanaGeodataPreset::definition());
            $version = $builds->build($builder);
            $profile = $tests->create($source, $user, $type, $version);
            $this->info('Created private profile #'.$profile->id.' for user #'.$user->id.'; geodata verification passed. No public release.');

            return self::SUCCESS;
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
