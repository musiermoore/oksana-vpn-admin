<?php

use App\Console\Commands\AddExtraPayments;
use App\Console\Commands\CalculatePeersTraffic;
use App\Console\Commands\CheckXrayInboundHealthCommand;
use App\Console\Commands\CleanupDailyTrafficCommand;
use App\Console\Commands\CleanupSupportTicketsCommand;
use App\Console\Commands\CreateDefaultConfigsForActiveSubscribersCommand;
use App\Console\Commands\DisableConfigsOfOverdueDebtorsCommand;
use App\Console\Commands\PullVlessConfigs;
use App\Console\Commands\RemoveOldTrafficLogs;
use App\Console\Commands\RenewSubscriptionsCommand;
use App\Console\Commands\SendSubscriptionExpiryRemindersCommand;
use App\Console\Commands\SendPaidInvoicesToTaxCommand;
use App\Console\Commands\SyncGiveawaysCommand;
use App\Console\Commands\SyncVlessExternalSubscriptionsCommand;
use App\Console\Commands\SyncXrayInboundsCommand;
use App\Jobs\ReleaseBlockedConfigsJob;
use App\Jobs\SendSubscriptionHealthSummaryJob;
use App\Jobs\SyncServerOnlineClientsJob;
use App\Jobs\SyncServerUserStatsJob;
use App\Models\Server;

Schedule::command('geodata:build')->dailyAt('04:15')->withoutOverlapping();
Schedule::command(CalculatePeersTraffic::class)->everyMinute();
Schedule::command(RemoveOldTrafficLogs::class)->everyMinute();
Schedule::command(PullVlessConfigs::class)->everyMinute();
Schedule::command(SyncVlessExternalSubscriptionsCommand::class)->everyFifteenMinutes();
Schedule::command(SyncXrayInboundsCommand::class)->everyFiveMinutes();
Schedule::command(CheckXrayInboundHealthCommand::class)->everyFifteenMinutes()->withoutOverlapping();
Schedule::job(new SendSubscriptionHealthSummaryJob)->everyThirtyMinutes()->withoutOverlapping();
Schedule::command(SyncGiveawaysCommand::class)->everyMinute();
Schedule::command(AddExtraPayments::class)->hourly();
Schedule::command(CreateDefaultConfigsForActiveSubscribersCommand::class)->everyFiveMinutes();
Schedule::command(RenewSubscriptionsCommand::class)->everyFiveMinutes();
Schedule::command(SendSubscriptionExpiryRemindersCommand::class)->everyFiveMinutes();
Schedule::command(DisableConfigsOfOverdueDebtorsCommand::class)->everyFiveMinutes();
Schedule::command(SendPaidInvoicesToTaxCommand::class)->dailyAt('06:00')->timezone('UTC');
Schedule::command(CleanupSupportTicketsCommand::class)->hourly();
Schedule::command(CleanupDailyTrafficCommand::class)->dailyAt('00:15');

Schedule::call(function (): void {
    Server::query()
        ->vless()
        ->where('is_ready', true)
        ->whereNotNull(['panel_link', 'panel_username', 'panel_password'])
        ->pluck('id')
        ->each(fn (int $serverId) => SyncServerOnlineClientsJob::dispatch($serverId));
})->everyMinute();

Schedule::call(function (): void {
    Server::query()
        ->vless()
        ->where('is_ready', true)
        ->whereNotNull(['panel_link', 'panel_username', 'panel_password'])
        ->pluck('id')
        ->each(fn (int $serverId) => SyncServerUserStatsJob::dispatch($serverId));
})->everyFiveMinutes();

Schedule::job(new ReleaseBlockedConfigsJob)->everyMinute();
