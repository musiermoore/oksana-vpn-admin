<?php

declare(strict_types=1);

use App\Http\Controllers\ApiRequestLogController;
use App\Http\Controllers\AdminTelegramAppApiDocsController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ConfigController;
use App\Http\Controllers\ConfigGroupController;
use App\Http\Controllers\CurrentPaymentController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ExtraPaymentController;
use App\Http\Controllers\GiveawayController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\LimitController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\NonRegularPaymentController;
use App\Http\Controllers\PromoCodeController;
use App\Http\Controllers\ProxyController;
use App\Http\Controllers\ProxyGroupController;
use App\Http\Controllers\ReferralController;
use App\Http\Controllers\ReportsController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\ServerController;
use App\Http\Controllers\ServerConsoleController;
use App\Http\Controllers\ServerCommandTemplateController;
use App\Http\Controllers\SupportTicketController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\TaxDebugController;
use App\Http\Controllers\TaxSettingController;
use App\Http\Controllers\TelegramApp\AuthController as TelegramAppAuthController;
use App\Http\Controllers\TelegramApp\ConnectionController as TelegramAppConnectionController;
use App\Http\Controllers\TelegramApp\DiagnosticController as TelegramAppDiagnosticController;
use App\Http\Controllers\TelegramApp\GiveawayController as TelegramAppGiveawayController;
use App\Http\Controllers\TelegramApp\PageController as TelegramAppPageController;
use App\Http\Controllers\TelegramApp\PaymentController as TelegramAppPaymentController;
use App\Http\Controllers\TelegramApp\ReferralController as TelegramAppReferralController;
use App\Http\Controllers\TelegramApp\SupportTicketController as TelegramAppSupportTicketController;
use App\Http\Controllers\TelegramApp\UserController as TelegramAppUserController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserSubscriptionController;
use App\Http\Controllers\UserTokenController;
use App\Http\Controllers\VlessConfigController;
use App\Http\Controllers\VlessExternalSubscriptionController;
use App\Http\Controllers\WelcomeMessageController;
use App\Http\Controllers\WireGuardController;
use App\Http\Controllers\XrayConfigController;
use App\Http\Controllers\XrayRoutingController;
use App\Http\Controllers\XrayCustomConfigController;
use App\Http\Controllers\XrayCustomConfigDeletionController;
use App\Http\Controllers\InboundSettingsController;
use App\Http\Controllers\XraySiteRoutingController;
use App\Http\Controllers\XrayInboundHealthController;
use App\Http\Controllers\XrayGlobalConfigController;
use App\Http\Controllers\XrayGeodataController;
use App\Http\Controllers\XrayGeodataBuilderController;
use App\Http\Controllers\XrayGeodataDownloadController;
use App\Http\Controllers\XrayGeodataTestDownloadController;
use App\Http\Controllers\XuiDebugController;
use App\Http\Controllers\SubscriptionDebugController;
use App\Http\Controllers\SubscriptionOutputController;
use App\Http\Controllers\SubscriptionTypeController;
use App\Http\Middleware\BasicAuth;
use App\Http\Middleware\TrackApiRequests;
use Illuminate\Support\Facades\Route;

Route::get('subscription-debug', [SubscriptionDebugController::class, 'index'])
    ->name('subscription-debug.index');

Route::get('geodata-assets/{xrayGeodataBuilder}/{version}/{file}', XrayGeodataDownloadController::class)
    ->where('version', '[a-f0-9]{64}')
    ->whereIn('file', ['geosite.dat', 'geoip.dat'])
    ->name('xray-geodata.download');

Route::get('geodata-test-assets/{grant}/{file}', XrayGeodataTestDownloadController::class)
    ->whereIn('file', ['geosite.dat', 'geoip.dat'])
    ->middleware(['signed:relative', 'throttle:60,1'])
    ->name('xray-geodata.test-download');

Route::middleware([BasicAuth::class, 'guest'])->group(function () {
    Route::get('login', [AuthController::class, 'create'])->name('login');
    Route::post('login/code', [AuthController::class, 'sendCode'])->name('login.code');
    Route::post('login', [AuthController::class, 'store'])->name('login.store');
});

Route::middleware('auth')->group(function () {
    Route::get('api-docs/telegram-mini-app', [AdminTelegramAppApiDocsController::class, 'index'])
        ->name('api-docs.telegram-mini-app');
    Route::get('api-docs/telegram-mini-app/openapi.yaml', [AdminTelegramAppApiDocsController::class, 'spec'])
        ->name('api-docs.telegram-mini-app.spec');

    Route::get('/', [DashboardController::class, 'index'])->name('dashboard.index');
    Route::get('traffic', [WireGuardController::class, 'traffic'])->name('wireguard.traffic');
    Route::resource('config-groups', ConfigGroupController::class)
        ->only(['index', 'store', 'update', 'destroy'])
        ->parameters(['config-groups' => 'configGroup']);
    Route::get('api-request-logs', [ApiRequestLogController::class, 'index'])->name('api-request-logs.index');
    Route::get('search', [SearchController::class, 'index'])->name('search.index');
    Route::get('referrals', [ReferralController::class, 'index'])->name('referrals.index');
    Route::get('referrals/{user}', [ReferralController::class, 'show'])->name('referrals.show');
    Route::get('giveaways', [GiveawayController::class, 'index'])->name('giveaways.index');
    Route::get('giveaways/create', [GiveawayController::class, 'create'])->name('giveaways.create');
    Route::post('giveaways', [GiveawayController::class, 'store'])->name('giveaways.store');
    Route::get('giveaways/{giveaway}/edit', [GiveawayController::class, 'edit'])->name('giveaways.edit');
    Route::put('giveaways/{giveaway}', [GiveawayController::class, 'update'])->name('giveaways.update');
    Route::post('giveaways/{giveaway}/activate', [GiveawayController::class, 'activate'])->name('giveaways.activate');
    Route::post('giveaways/{giveaway}/draw', [GiveawayController::class, 'draw'])->name('giveaways.draw');
    Route::post('giveaways/{giveaway}/cancel', [GiveawayController::class, 'cancel'])->name('giveaways.cancel');
    Route::get('reports', [ReportsController::class, 'index'])->name('reports.index');

    Route::resource('tasks', TaskController::class)->except(['show']);
    Route::resource('users', UserController::class);
    Route::post('users/{user}/xray-custom-config-prices', [UserController::class, 'storeXrayCustomConfigPrice'])
        ->name('users.xray-custom-config-prices.store');
    Route::put('users/{user}/xray-custom-config-assignments/{assignment}/prices/{price}', [UserController::class, 'updateXrayCustomConfigPrice'])
        ->name('users.xray-custom-config-prices.update');
    Route::delete('users/{user}/xray-custom-config-assignments/{assignment}', [UserController::class, 'destroyXrayCustomConfigAssignment'])
        ->name('users.xray-custom-config-assignments.destroy');
    Route::resource('subscriptions', UserSubscriptionController::class)->only(['index', 'create', 'store', 'edit', 'update']);
    Route::get('subscription-types', [SubscriptionTypeController::class, 'index'])->name('subscription-types.index');
    Route::get('subscription-types/create', [SubscriptionTypeController::class, 'create'])->name('subscription-types.create');
    Route::post('subscription-types', [SubscriptionTypeController::class, 'store'])->name('subscription-types.store');
    Route::get('subscription-types/users', [SubscriptionTypeController::class, 'searchUsers'])->name('subscription-types.users');
    Route::post('subscription-types/preview', [SubscriptionTypeController::class, 'previewDraft'])->name('subscription-types.preview-draft');
    Route::get('subscription-types/{subscriptionType}/edit', [SubscriptionTypeController::class, 'edit'])->name('subscription-types.edit');
    Route::post('subscription-types/{subscriptionType}/preview', [SubscriptionTypeController::class, 'preview'])->name('subscription-types.preview');
    Route::put('subscription-types/{subscriptionType}', [SubscriptionTypeController::class, 'update'])->name('subscription-types.update');
    Route::delete('subscription-types/{subscriptionType}', [SubscriptionTypeController::class, 'destroy'])->name('subscription-types.destroy');
    Route::get('notifications/create', [NotificationController::class, 'create'])
        ->name('notifications.create');
    Route::post('notifications', [NotificationController::class, 'store'])
        ->name('notifications.store');
    Route::get('messages/welcome', [WelcomeMessageController::class, 'edit'])
        ->name('messages.welcome.edit');
    Route::put('messages/welcome', [WelcomeMessageController::class, 'update'])
        ->name('messages.welcome.update');
    Route::resource('user-tokens', UserTokenController::class)->except(['edit', 'update']);
    Route::resource('configs', ConfigController::class)->except(['show']);
    Route::resource('transactions', TransactionController::class);
    Route::resource('promo-codes', PromoCodeController::class)
        ->middleware('can:manage-promo-codes')
        ->withTrashed(['show']);
    Route::resource('invoices', InvoiceController::class)->only(['index', 'show', 'edit']);
    Route::resource('current-payments', CurrentPaymentController::class);
    Route::get('servers/connect-order', [ServerController::class, 'connectOrder'])
        ->name('servers.connect-order');
    Route::get('servers/{server}/connect-items', [ServerController::class, 'connectItems'])->name('servers.connect-items');
    Route::resource('servers', ServerController::class);
    Route::get('inbound-settings/{inbound}', [InboundSettingsController::class, 'edit'])->name('inbound-settings.edit');
    Route::put('inbound-settings/{inbound}', [InboundSettingsController::class, 'update'])->name('inbound-settings.update');
    Route::get('servers/{server}/console', [ServerConsoleController::class, 'show'])->name('servers.console.show');
    Route::post('servers/{server}/console-sessions', [ServerConsoleController::class, 'start'])->name('servers.console-sessions.store');
    Route::post('server-console-sessions/{sessionUuid}/commands', [ServerConsoleController::class, 'command'])->name('servers.console-sessions.commands');
    Route::post('server-console-sessions/{sessionUuid}/input', [ServerConsoleController::class, 'input'])->middleware('throttle:1200,1')->name('servers.console-sessions.input');
    Route::post('server-console-sessions/{sessionUuid}/resize', [ServerConsoleController::class, 'resize'])->middleware('throttle:60,1')->name('servers.console-sessions.resize');
    Route::delete('server-console-sessions/{sessionUuid}', [ServerConsoleController::class, 'close'])->name('servers.console-sessions.close');
    Route::resource('server-command-templates', ServerCommandTemplateController::class)
        ->except(['show']);
    Route::post('servers/connect-groups/sort', [ServerController::class, 'sortConnectGroups'])
        ->name('servers.sort-connect-groups');
    Route::post('servers/{server}/connect-items/sort', [ServerController::class, 'sortConnectItems'])
        ->name('servers.sort-connect-items');
    Route::post('servers/{server}/enable', [ServerController::class, 'enable'])
        ->name('servers.enable');
    Route::post('servers/{server}/disable', [ServerController::class, 'disable'])
        ->name('servers.disable');
    Route::get('proxies/{proxy}/duplicate', [ProxyController::class, 'duplicate'])->name('proxies.duplicate');
    Route::resource('proxies', ProxyController::class)->except(['show']);
    Route::get('proxy-groups', [ProxyGroupController::class, 'index'])->name('proxy-groups.index');
    Route::post('proxy-groups', [ProxyGroupController::class, 'store'])->name('proxy-groups.store');
    Route::patch('proxy-groups/{proxyGroup}', [ProxyGroupController::class, 'update'])->name('proxy-groups.update');
    Route::delete('proxy-groups/{proxyGroup}', [ProxyGroupController::class, 'destroy'])->name('proxy-groups.destroy');
    Route::get('proxy-groups/{proxyGroup}/configuration-preview', [ProxyGroupController::class, 'preview'])->name('proxy-groups.configuration-preview');
    Route::get('proxy-groups/{proxyGroup}/configuration-run', [ProxyGroupController::class, 'latestRun'])->name('proxy-groups.configuration-run');
    Route::post('proxy-groups/{proxyGroup}/configure', [ProxyGroupController::class, 'apply'])->name('proxy-groups.configure');
    Route::resource('vless-external-subscriptions', VlessExternalSubscriptionController::class)->except(['show']);
    Route::post('vless-external-subscriptions/preview', [VlessExternalSubscriptionController::class, 'preview'])
        ->name('vless-external-subscriptions.preview');
    Route::post('vless-external-subscriptions/{vlessExternalSubscription}/sync', [VlessExternalSubscriptionController::class, 'sync'])
        ->name('vless-external-subscriptions.sync');
    Route::get('xray-routings', [XrayRoutingController::class, 'index'])
        ->name('xray-routings.index');
    Route::get('xray-inbound-health', [XrayInboundHealthController::class, 'index'])
        ->name('xray-inbound-health.index');
    Route::post('xray-inbound-health/run', [XrayInboundHealthController::class, 'run'])
        ->name('xray-inbound-health.run');
    Route::post('xray-inbound-health/telegram-summary', [XrayInboundHealthController::class, 'sendTelegramSummary'])
        ->name('xray-inbound-health.telegram-summary');
    Route::put('xray-inbound-health/subscriptions/{subscriptionType}/tests', [XrayInboundHealthController::class, 'updateTests'])
        ->name('xray-inbound-health.tests');
    Route::put('xray-inbound-health/settings', [XrayInboundHealthController::class, 'updateSettings'])
        ->name('xray-inbound-health.settings');
    Route::get('xray-routings/create', [XrayRoutingController::class, 'create'])
        ->name('xray-routings.create');
    Route::post('xray-routings', [XrayRoutingController::class, 'store'])
        ->name('xray-routings.store');
    Route::post('xray-routings/import', [XrayRoutingController::class, 'import'])
        ->name('xray-routings.import');
    Route::get('xray-routings/{xrayRouting}/edit', [XrayRoutingController::class, 'edit'])
        ->name('xray-routings.edit');
    Route::put('xray-routings/{xrayRouting}', [XrayRoutingController::class, 'update'])
        ->name('xray-routings.update');
    Route::get('xray-global-config', [XrayGlobalConfigController::class, 'edit'])
        ->name('xray-global-config.edit');
    Route::put('xray-global-config', [XrayGlobalConfigController::class, 'update'])
        ->name('xray-global-config.update');
    Route::get('xray-custom-configs', [XrayCustomConfigController::class, 'index'])
        ->name('xray-custom-configs.index');
    Route::get('xray-custom-configs/create', [XrayCustomConfigController::class, 'create'])
        ->name('xray-custom-configs.create');
    Route::post('xray-custom-configs', [XrayCustomConfigController::class, 'store'])
        ->name('xray-custom-configs.store');
    Route::post('xray-custom-configs/{xrayCustomConfig}/duplicate', [XrayCustomConfigController::class, 'duplicate'])
        ->name('xray-custom-configs.duplicate');
    Route::get('xray-custom-configs/{xrayCustomConfig}/edit', [XrayCustomConfigController::class, 'edit'])
        ->name('xray-custom-configs.edit');
    Route::put('xray-custom-configs/{xrayCustomConfig}', [XrayCustomConfigController::class, 'update'])
        ->name('xray-custom-configs.update');
    Route::delete('xray-custom-configs/{xrayCustomConfig}', [XrayCustomConfigDeletionController::class, 'destroy'])
        ->name('xray-custom-configs.destroy');
    Route::post('xray-custom-configs/preview', [XrayCustomConfigController::class, 'previewDraft'])
        ->name('xray-custom-configs.preview-draft');
    Route::post('xray-custom-configs/{xrayCustomConfig}/preview-draft', [XrayCustomConfigController::class, 'previewDraft'])
        ->name('xray-custom-configs.preview-edit-draft');
    Route::post('xray-site-routings', [XraySiteRoutingController::class, 'store'])
        ->name('xray-site-routings.store');
    Route::put('xray-site-routings/{xrayRouting}', [XraySiteRoutingController::class, 'update'])
        ->name('xray-site-routings.update');
    Route::post('xray-custom-configs/{xrayCustomConfig}/preview', [XrayCustomConfigController::class, 'preview'])
        ->name('xray-custom-configs.preview');
    Route::post('xray-dns-settings', [XrayCustomConfigController::class, 'storeDnsSettings'])
        ->name('xray-dns-settings.store');
    Route::put('xray-dns-settings/{xrayRoutingDnsSettings}', [XrayCustomConfigController::class, 'updateDnsSettings'])
        ->name('xray-dns-settings.update');
    Route::get('xray-geodata', [XrayGeodataController::class, 'index'])
        ->name('xray-geodata.index');
    Route::get('xray-geodata/builders/create', [XrayGeodataBuilderController::class, 'create'])->name('xray-geodata.builders.create');
    Route::get('xray-geodata/builders/sources/{sourceKey}', [XrayGeodataBuilderController::class, 'source'])->name('xray-geodata.builders.source');
    Route::post('xray-geodata/builders', [XrayGeodataBuilderController::class, 'store'])->name('xray-geodata.builders.store');
    Route::get('xray-geodata/builders/{xrayGeodataBuilder}/edit', [XrayGeodataBuilderController::class, 'edit'])->name('xray-geodata.builders.edit');
    Route::put('xray-geodata/builders/{xrayGeodataBuilder}', [XrayGeodataBuilderController::class, 'update'])->name('xray-geodata.builders.update');
    Route::post('xray-geodata/builders/{xrayGeodataBuilder}/build', [XrayGeodataBuilderController::class, 'build'])->name('xray-geodata.builders.build');
    Route::post('xray-geodata/builders/{xrayGeodataBuilder}/versions/{version}/publish', [XrayGeodataBuilderController::class, 'publish'])->where('version', '[a-f0-9]{64}')->name('xray-geodata.builders.publish');
    Route::get('xray-geodata/builders/{xrayGeodataBuilder}/versions/{version}', [XrayGeodataBuilderController::class, 'manifest'])->where('version', '[a-f0-9]{64}')->name('xray-geodata.builders.manifest');
    Route::get('xray-geodata/create', [XrayGeodataController::class, 'create'])
        ->name('xray-geodata.create');
    Route::post('xray-geodata', [XrayGeodataController::class, 'store'])
        ->name('xray-geodata.store');
    Route::get('xray-geodata/{xrayRoutingGeodata}/edit', [XrayGeodataController::class, 'edit'])
        ->name('xray-geodata.edit');
    Route::put('xray-geodata/{xrayRoutingGeodata}', [XrayGeodataController::class, 'update'])
        ->name('xray-geodata.update');
    Route::delete('xray-geodata/{xrayRoutingGeodata}', [XrayGeodataController::class, 'destroy'])
        ->name('xray-geodata.destroy');
    Route::resource('limits', LimitController::class)->except(['edit', 'update', 'show']);
    Route::resource('extra-payments', ExtraPaymentController::class)->except(['edit', 'update', 'show']);
    Route::resource('non-regular-payments', NonRegularPaymentController::class)->only(['index', 'create', 'store', 'destroy']);
    Route::get('support-tickets', [SupportTicketController::class, 'index'])->name('support-tickets.index');
    Route::get('support-tickets/{ticketId}', [SupportTicketController::class, 'show'])->name('support-tickets.show');
    Route::post('support-tickets/{ticketId}/reply', [SupportTicketController::class, 'reply'])->name('support-tickets.reply');
    Route::post('support-tickets/{ticketId}/close', [SupportTicketController::class, 'close'])->name('support-tickets.close');
    Route::get('support-tickets/{ticketId}/attachments/{messageId}/{attachmentIndex}/preview', [SupportTicketController::class, 'previewAttachment'])
        ->name('support-tickets.attachments.preview');
    Route::get('support-tickets/{ticketId}/attachments/{messageId}/{attachmentIndex}', [SupportTicketController::class, 'downloadAttachment'])
        ->name('support-tickets.attachments.download');

    Route::get('configs/create-bulk', [ConfigController::class, 'createBulk'])
        ->name('configs.create-bulk');
    Route::post('configs/bulk', [ConfigController::class, 'storeBulk'])
        ->name('configs.store-bulk');
    Route::post('configs/{config}/enable', [ConfigController::class, 'enable'])
        ->name('configs.enable');
    Route::post('configs/{config}/disable', [ConfigController::class, 'disable'])
        ->name('configs.disable');
    Route::get('xray-configs', [XrayConfigController::class, 'index'])->name('xray-configs.index');
    Route::get('xray-configs/create', [XrayConfigController::class, 'create'])->name('xray-configs.create');
    Route::post('xray-configs', [XrayConfigController::class, 'store'])->name('xray-configs.store');
    Route::get('xray-configs/{protocol}/{config}/edit', [XrayConfigController::class, 'edit'])->name('xray-configs.edit');
    Route::put('xray-configs/{protocol}/{config}', [XrayConfigController::class, 'update'])->name('xray-configs.update');
    Route::delete('xray-configs/{protocol}/{config}', [XrayConfigController::class, 'destroy'])->name('xray-configs.destroy');
    Route::post('xray-configs/{protocol}/{config}/enable', [XrayConfigController::class, 'enable'])->name('xray-configs.enable');
    Route::post('xray-configs/{protocol}/{config}/disable', [XrayConfigController::class, 'disable'])->name('xray-configs.disable');

    Route::post('transactions/{transaction}/approve', [TransactionController::class, 'approve'])
        ->name('transactions.approve');
    Route::delete('transactions/{transaction}/decline', [TransactionController::class, 'decline'])
        ->name('transactions.decline');
    Route::get('xui-debug', [XuiDebugController::class, 'index'])->name('xui-debug.index');
    Route::post('xui-debug', [XuiDebugController::class, 'execute'])->name('xui-debug.execute');
    Route::get('tax-debug', [TaxDebugController::class, 'index'])->name('tax-debug.index');
    Route::post('tax-debug', [TaxDebugController::class, 'execute'])->name('tax-debug.execute');
    Route::post('subscription-debug', [SubscriptionDebugController::class, 'store'])
        ->name('subscription-debug.store');
    Route::get('tax-settings', [TaxSettingController::class, 'edit'])->name('tax-settings.edit');
    Route::put('tax-settings', [TaxSettingController::class, 'update'])->name('tax-settings.update');
    Route::post('invoices/send-paid', [InvoiceController::class, 'sendPaid'])->name('invoices.send-paid');
    Route::get('invoices/{invoice}/send', [InvoiceController::class, 'sendPreview'])->name('invoices.send-preview');
    Route::post('invoices/{invoice}/send', [InvoiceController::class, 'send'])->name('invoices.send');
    Route::patch('invoices/{invoice}/tax-status', [InvoiceController::class, 'updateTaxStatus'])->name('invoices.update-tax-status');

    Route::post('logout', [AuthController::class, 'destroy'])->name('logout');
});

Route::get('configs/{userToken:token}', [UserController::class, 'configs'])
    ->name('users.configs');
Route::get('configs/{userToken:token}/{config}/download', [ConfigController::class, 'download'])
    ->name('users.configs.download');
Route::get('configs/{userToken:token}/{config}/qr-code', [ConfigController::class, 'qrCode'])
    ->name('users.configs.qr-code');

Route::get('connect', [VlessConfigController::class, 'connect'])
    ->middleware(TrackApiRequests::class)
    ->name('vless.connect');
Route::get('subscription/{subscriptionType:slug}', [SubscriptionOutputController::class, 'show'])
    ->middleware(TrackApiRequests::class)
    ->name('subscription-types.show');
Route::get('connect-v2', [VlessConfigController::class, 'connectV2'])
    ->middleware(TrackApiRequests::class)
    ->name('vless.connect-v2');
Route::get('connect-json', [VlessConfigController::class, 'connectJson'])
    ->middleware(TrackApiRequests::class)
    ->name('vless.connect-json');
Route::get('connect-custom/{xrayCustomConfig:slug}', [XrayCustomConfigController::class, 'connect'])
    ->middleware(TrackApiRequests::class)
    ->name('vless.custom-connect');
Route::get('connect-wl-version-2', [VlessConfigController::class, 'connectWhiteList'])
    ->middleware(TrackApiRequests::class)
    ->name('vless.connect-wl');
Route::get('connect-raw', [VlessConfigController::class, 'connectRaw'])
    ->middleware(BasicAuth::class)
    ->name('vless.connect-raw');
Route::get('connects-wl-raw', [VlessConfigController::class, 'connectWhiteListRaw'])
    ->middleware(BasicAuth::class)
    ->name('vless.connect-wl-raw');
Route::get('connect/deep-link/{client}', [VlessConfigController::class, 'deepLink'])
    ->middleware(TrackApiRequests::class)
    ->name('vless.deep-link');
Route::get('connect-v2/deep-link/{client}', [VlessConfigController::class, 'deepLinkV2'])
    ->middleware(TrackApiRequests::class)
    ->name('vless.connect-v2-deep-link');
Route::get('connect-wl/deep-link/{client}', [VlessConfigController::class, 'deepLinkWhiteList'])
    ->middleware(TrackApiRequests::class)
    ->name('vless.deep-link-wl');

$telegramAppPublicRoutes = function (): void {
    Route::get('login', [TelegramAppPageController::class, 'login'])->name('login');
    Route::get('register', [TelegramAppPageController::class, 'register'])->name('register');
    Route::get('/', [TelegramAppPageController::class, 'home'])->name('home');
    Route::get('wireguard', [TelegramAppPageController::class, 'wireGuard'])->name('pages.wireguard');
    Route::get('vless', [TelegramAppPageController::class, 'vless'])->name('pages.vless');
    Route::get('vless-wl', [TelegramAppPageController::class, 'vlessWhiteList'])->name('pages.vless-wl');
    Route::get('payments', [TelegramAppPageController::class, 'payments'])->name('pages.payments');
    Route::get('help', [TelegramAppPageController::class, 'help'])->name('pages.help');
    Route::get('chats', [TelegramAppPageController::class, 'chats'])->name('pages.chats');
    Route::get('support', [TelegramAppPageController::class, 'support'])->name('pages.support');
    Route::get('giveaway', [TelegramAppPageController::class, 'giveaway'])->name('pages.giveaway');
    Route::get('referrals', [TelegramAppPageController::class, 'referrals'])->name('pages.referrals');
    Route::get('support/{ticketId}', [TelegramAppPageController::class, 'supportShow'])
        ->whereNumber('ticketId')
        ->name('pages.support.show');
    Route::post('auth/telegram', [TelegramAppAuthController::class, 'authenticate'])
        ->name('auth.telegram');
    Route::post('auth/login', [TelegramAppAuthController::class, 'authenticateWithPassword'])
        ->name('auth.password');
    Route::post('auth/register', [TelegramAppAuthController::class, 'registerWithPassword'])
        ->name('auth.register');
    Route::post('diagnostics/bootstrap', [TelegramAppDiagnosticController::class, 'bootstrap'])
        ->name('diagnostics.bootstrap');
};

$telegramAppAuthenticatedRoutes = function (): void {
        Route::get('me', [TelegramAppUserController::class, 'show'])->name('me');
        Route::get('auth/me', [TelegramAppUserController::class, 'show'])->name('auth.me');
        Route::post('logout', [TelegramAppAuthController::class, 'logout'])->name('logout');
        Route::get('subscription-packages', [TelegramAppUserController::class, 'subscriptionPackages'])
            ->name('subscription-packages');
        Route::post('referrals/claim', [TelegramAppReferralController::class, 'claim'])
            ->name('referrals.claim');
        Route::get('giveaway/current', [TelegramAppGiveawayController::class, 'show'])
            ->name('giveaway.show');
        Route::get('giveaway/summary', [TelegramAppGiveawayController::class, 'summary'])
            ->name('giveaway.summary');
        Route::post('giveaway/participate', [TelegramAppGiveawayController::class, 'participate'])
            ->name('giveaway.participate');
        Route::post('payments/subscriptions', [TelegramAppPaymentController::class, 'purchaseSubscription'])
            ->name('payments.subscriptions');
        Route::post('payments/promo-codes/preview', [TelegramAppPaymentController::class, 'previewPromoCode'])
            ->name('payments.promo-codes.preview');
        Route::post('payments/subscription-codes/activate', [TelegramAppPaymentController::class, 'activateSubscriptionCode'])
            ->name('payments.subscription-codes.activate');
        Route::get('wireguard/configs', [TelegramAppConnectionController::class, 'wireGuardConfigs'])
            ->name('wireguard.configs.index');
        Route::get('wireguard/configs/{configId}/download', [TelegramAppConnectionController::class, 'wireGuardDownload'])
            ->name('wireguard.configs.download');
        Route::get('wireguard/configs/{configId}/qr-code', [TelegramAppConnectionController::class, 'wireGuardQrCode'])
            ->name('wireguard.configs.qr-code');
        Route::post('wireguard/configs/{configId}/send-file', [TelegramAppConnectionController::class, 'wireGuardSendFile'])
            ->name('wireguard.configs.send-file');
        Route::post('wireguard/configs/{configId}/send-qr', [TelegramAppConnectionController::class, 'wireGuardSendQr'])
            ->name('wireguard.configs.send-qr');
        Route::get('vless/link', [TelegramAppConnectionController::class, 'vlessLinks'])
            ->name('vless.link');
        Route::get('vless/qr-code', [TelegramAppConnectionController::class, 'vlessQrCode'])
            ->name('vless.qr-code');
        Route::post('vless/send-qr', [TelegramAppConnectionController::class, 'vlessSendQr'])
            ->name('vless.send-qr');
        Route::get('vless-wl/link', [TelegramAppConnectionController::class, 'vlessWhiteListLinks'])
            ->name('vless-wl.link');
        Route::get('vless-wl/qr-code', [TelegramAppConnectionController::class, 'vlessWhiteListQrCode'])
            ->name('vless-wl.qr-code');
        Route::post('vless-wl/send-qr', [TelegramAppConnectionController::class, 'vlessWhiteListSendQr'])
            ->name('vless-wl.send-qr');

        Route::get('support/tickets', [TelegramAppSupportTicketController::class, 'index'])
            ->name('support.tickets.index');
        Route::get('support/options', [TelegramAppSupportTicketController::class, 'options'])
            ->name('support.options');
        Route::post('support/tickets', [TelegramAppSupportTicketController::class, 'store'])
            ->name('support.tickets.store');
        Route::get('support/tickets/{ticketId}', [TelegramAppSupportTicketController::class, 'show'])
            ->name('support.tickets.show');
        Route::get('support/tickets/{ticketId}/attachments/{messageId}/{attachmentIndex}', [TelegramAppSupportTicketController::class, 'downloadAttachment'])
            ->name('support.tickets.attachments.download');
        Route::post('support/tickets/{ticketId}/messages', [TelegramAppSupportTicketController::class, 'addMessage'])
            ->name('support.tickets.messages.store');
};

foreach ([
    'public' => 'public.app',
    'telegram-app' => 'telegram.app',
] as $prefix => $middleware) {
    Route::prefix($prefix)->name($prefix.'.')->group(function () use (
        $telegramAppPublicRoutes,
        $telegramAppAuthenticatedRoutes,
        $middleware,
    ): void {
        $telegramAppPublicRoutes();

        Route::middleware($middleware)->group($telegramAppAuthenticatedRoutes);
    });
}
