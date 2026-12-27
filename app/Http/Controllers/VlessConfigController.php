<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\DTOs\Subscription\SubscriptionBuildResult;
use App\Http\Requests\VlessConfig\StoreVlessConfigRequest;
use App\Http\Requests\VlessConfig\UpdateVlessConfigRequest;
use App\Http\Resources\UserResource;
use App\Http\Resources\VlessConfigResource;
use App\Models\Server;
use App\Models\ConfigGroup;
use App\Models\User;
use App\Models\UserToken;
use App\Models\VlessConfig;
use App\Models\XrayRouting;
use App\Services\Crud\VlessConfigCrudService;
use App\Services\ExternalSubscriptions\VlessExternalSubscriptionAccessService;
use App\Services\SubscriptionMetadataService;
use App\Services\Subscriptions\UserSubscriptionService;
use App\Services\Geodata\IncyGeodataCompatibility;
use App\Services\Geodata\IncyGeodataHeader;
use App\Services\UserConnectedDeviceService;
use App\Services\VlessDeepLinkService;
use App\Services\XuiConfigServiceFactory;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
use Symfony\Component\HttpFoundation\Response;

class VlessConfigController extends Controller
{
    public function __construct(
        private readonly VlessConfigCrudService $vlessConfigService,
        private readonly UserConnectedDeviceService $connectedDevices,
    ) {}

    public function index(Request $request)
    {
        $users = User::query()
            ->with(['vlessConfigs.user', 'vlessConfigs.configGroups'])
            ->withWhereHas('vlessConfigs', function ($query) {
                $query
                    ->orderBy('server_id')
                    ->orderBy('name');
            })
            ->orderByDesc('deleted_at')
            ->orderBy('created_at')
            ->get();

        return $this->inertia('Configs/VlessIndex', [
            'users' => $users->map(fn (User $user) => [
                'id' => $user->id,
                'full_name' => $user->full_name,
                'is_active' => $user->is_active,
                'edit_url' => route('users.edit', $user),
                'configs' => VlessConfigResource::collection($user->vlessConfigs)->toArray($request),
            ])->values(),
            'tabs' => [
                ['label' => 'WireGuard', 'href' => route('configs.index'), 'active' => false],
                ['label' => 'VLESS', 'href' => route('vless-configs.index'), 'active' => true],
            ],
        ]);
    }

    public function create(Request $request)
    {
        $users = User::query()
            ->where('users.is_active', true)
            ->get();

        return $this->inertia('Configs/VlessForm', [
            'mode' => 'create',
            'submit_url' => route('vless-configs.store'),
            'config' => null,
            'users' => UserResource::collection($users->loadMissing('latestSubscription'))->toArray($request),
            'available_inbounds' => $this->getAvailableInbounds(),
            'groups' => $this->configGroupOptions(),
        ]);
    }

    public function store(StoreVlessConfigRequest $request)
    {
        try {
            $this->vlessConfigService->assign($request->toDto());
        } catch (RuntimeException $exception) {
            return redirect()->back()
                ->with('error', $exception->getMessage());
        }

        return redirect()->route('vless-configs.index')
            ->with('success', 'Конфиги успешно созданы');
    }

    public function edit(Request $request, VlessConfig $vlessConfig)
    {
        $config = $vlessConfig;
        $users = User::query()
            ->where('users.is_active', true)
            ->get();

        return $this->inertia('Configs/VlessForm', [
            'mode' => 'edit',
            'submit_url' => route('vless-configs.update', $config),
            'config' => (new VlessConfigResource($config))->toArray($request),
            'users' => UserResource::collection($users->loadMissing('latestSubscription'))->toArray($request),
            'available_inbounds' => [],
            'groups' => $this->configGroupOptions(),
        ]);
    }

    public function update(UpdateVlessConfigRequest $request, VlessConfig $vlessConfig)
    {
        $this->vlessConfigService->update($vlessConfig, $request->toDto());

        return redirect()->route('vless-configs.index')
            ->with('success', 'Конфиг успешно обновлён');
    }

    public function destroy(VlessConfig $vlessConfig)
    {
        $this->vlessConfigService->unassign($vlessConfig);

        return redirect()->back()
            ->with('success', 'Конфиг отвязан от пользователя');
    }

    public function enable(VlessConfig $vlessConfig)
    {
        try {
            $this->vlessConfigService->enable($vlessConfig);
        } catch (RuntimeException) {
            return redirect()->route('vless-configs.index')
                ->with('error', 'Ошибка при включении конфига');
        }

        return redirect()->back()
            ->with('success', 'Конфиг успешно включён');
    }

    public function disable(VlessConfig $vlessConfig)
    {
        try {
            $this->vlessConfigService->disable($vlessConfig);
        } catch (RuntimeException) {
            return redirect()->route('vless-configs.index')
                ->with('error', 'Ошибка при отключении конфига');
        }

        return redirect()->back()
            ->with('success', 'Конфиг успешно отключён');
    }

    public function qrCode(Request $request, UserToken $userToken, VlessConfig $config)
    {
        if (! $userToken->validateToken($request->password)) {
            abort(404);
        }

        try {
            return QrCode::size(600)->generate($config->getLink());
        } catch (Exception $exception) {
            report($exception);
            abort(500);
        }
    }

    public function download(Request $request, UserToken $userToken, VlessConfig $config)
    {
        if (! $userToken->validateToken($request->password)) {
            abort(404);
        }

        try {
            return response()->download(
                $config->path,
                preg_replace('/[^a-zA-Z0-9]/', '', $config->name).'.conf'
            );
        } catch (Exception $exception) {
            report($exception);
            abort(500);
        }
    }

    public function connect(
        Request $request,
        SubscriptionMetadataService $metadataService,
        UserSubscriptionService $subscriptionService
    ) {
        $user = $this->resolveUserFromConnectionRequest($request);

        if (! $user) {
            return null;
        }

        $this->connectedDevices->recordConnection($user, $request);

        Log::info('connect.req', [
            'user_id' => (int) $user->id,
            'tg' => (string) $user->telegram_id,
            'format' => (string) $request->query('format', ''),
        ]);

        $subscription = $subscriptionService->build($user, $request->query('format'));

        Log::info('connect.res', [
            'user_id' => (int) $user->id,
            'bytes' => strlen($subscription->content),
            'ext' => $subscription->fileExtension,
        ]);

        $response = $this->subscriptionResponse($request, $user, $subscription, $metadataService);
        $response->header(
            'Announce',
            'Вы используете старую версию подписки. Новую версию можно найти в боте: '.config('services.telegram.incy_links.bot'),
        );

        return $response;
    }

    public function connectV2(
        Request $request,
        SubscriptionMetadataService $metadataService,
        UserSubscriptionService $subscriptionService,
    ): Response
    {
        $user = User::query()
            ->where('uuid', $request->string('token')->toString())
            ->first();

        if (! $user) {
            abort(404);
        }

        $request->setUserResolver(static fn (): User => $user);

        Log::info('connect-v2.request', [
            'user_id' => (int) $user->id,
            'query' => $request->query(),
            'user_agent' => (string) $request->userAgent(),
        ]);

        $this->connectedDevices->recordConnection($user, $request);
        $app = mb_strtolower($request->string('app')->toString());
        $userAgent = mb_strtolower((string) $request->userAgent());

        if ($app === '' && str_contains($userAgent, 'v2raytun')) {
            $app = 'v2raytun';
        }

        if ($app === '' && str_contains($userAgent, 'happ')) {
            $app = 'happ';
        }

        if (IncyGeodataCompatibility::isIncy($request)) {
            $app = 'incy';
        }

        $subscription = $subscriptionService->buildConnectV2($user, $app !== '' ? $app : null);

        Log::info('connect-v2.res', [
            'user_id' => (int) $user->id,
            'bytes' => strlen($subscription->content),
            'ext' => $subscription->fileExtension,
        ]);

        return $this->subscriptionResponse(
            $request,
            $user,
            $subscription,
            $metadataService,
            'Oksana VPN v2',
            false,
        );
    }

    private function subscriptionResponse(
        Request $request,
        User $user,
        SubscriptionBuildResult $subscription,
        SubscriptionMetadataService $metadataService,
        string $profileTitle = 'Oksana VPN',
        bool $hideClientSettings = true,
    ): Response {
        $subscription = app(IncyGeodataCompatibility::class)->adapt($subscription, $request, $user);
        $response = response($subscription->content);

        foreach ($metadataService->buildHeaders(
            $user,
            $subscription->fileExtension,
            $subscription->contentType,
            $profileTitle,
            true,
            false,
            true,
            '1',
        ) as $name => $value) {
            $response->header($name, $value);
        }

        foreach ([
            'Support-Url' => config('services.telegram.incy_links.bot'),
            'Profile-Web-Page-Url' => config('services.vless.profile_web_page_url'),
            'Announce-Url' => config('services.telegram.incy_links.chat'),
        ] as $name => $value) {
            $response->header($name, (string) $value);
        }

        $userAgent = mb_strtolower((string) $request->userAgent());
        $app = mb_strtolower($request->string('app')->toString());
        $effectiveClient = $app !== '' ? $app : $userAgent;
        if ($hideClientSettings && str_contains($effectiveClient, 'incy')) {
            $response->header('Hide-Url', 'true');
            $response->header('Hide-Proxy', 'true');
        }

        if ($hideClientSettings && str_contains($effectiveClient, 'happ')) {
            $response->header('Hide-Settings', '1');
        }

        if ($request->boolean('deep_link')) {
            $response->header('Announce', 'Откройте ссылку в браузере, а не внутри приложения.');
        }

        return IncyGeodataHeader::apply($response, $subscription->incyRouting);
    }

    /** @return array<int, array{id:int, name:string}> */
    private function configGroupOptions(): array
    {
        return ConfigGroup::query()->ordered()->get(['id', 'name'])->map(fn (ConfigGroup $group): array => [
            'id' => (int) $group->id,
            'name' => (string) $group->name,
        ])->all();
    }

    public function connectJson(
        Request $request,
        SubscriptionMetadataService $metadataService,
        UserSubscriptionService $subscriptionService
    ) {
        $user = $this->resolveUserFromConnectionRequest($request);

        if (! $user) {
            return null;
        }

        $subscription = $subscriptionService->buildJsonProfile($user);
        $subscription = app(IncyGeodataCompatibility::class)->adapt($subscription, $request, $user);
        $content = $request->boolean('base64')
            ? base64_encode($subscription->content)
            : $subscription->content;

        $response = response($content);

        foreach ($metadataService->buildHeaders(
            $user,
            $subscription->fileExtension,
            $subscription->contentType,
            'Oksana VPN JSON',
            true,
            true,
            true,
            '1',
        ) as $name => $value) {
            $response->header($name, $value);
        }

        return IncyGeodataHeader::apply($response, $subscription->incyRouting);
    }

    public function connectWhiteList(
        Request $request,
        SubscriptionMetadataService $metadataService,
        UserSubscriptionService $subscriptionService,
        VlessExternalSubscriptionAccessService $externalSubscriptions
    ) {
        $user = $this->resolveUserFromConnectionRequest($request);

        if (! $user) {
            return null;
        }

        $this->connectedDevices->recordConnection($user, $request);

        $nodes = $externalSubscriptions->getNamedNodesForUser($user);

        if (! $user->hasActiveAccess()) {
            $nodes = [
                ...$subscriptionService->getExpiredPlaceholderNodes(),
                ...$nodes,
            ];
        }

        $subscription = $subscriptionService->buildFromNodes(
            $nodes,
            $request->query('format', 'json'),
            XrayRouting::SUBSCRIPTION_CONNECT_WL,
        );

        $subscription = app(IncyGeodataCompatibility::class)->adapt($subscription, $request, $user);
        $response = response($subscription->content);

        foreach ($metadataService->buildHeaders(
            $user,
            $subscription->fileExtension,
            $subscription->contentType,
            'Oksana VPN - Белые списки',
            false,
            false,
            false,
            '1',
        ) as $name => $value) {
            $response->header($name, $value);
        }

        return IncyGeodataHeader::apply($response, $subscription->incyRouting);
    }

    public function connectRaw(Request $request, UserSubscriptionService $subscriptionService)
    {
        $user = $this->resolveUserFromConnectionRequest($request);

        if (! $user) {
            return null;
        }

        return response()->json($subscriptionService->buildDebug($user));
    }

    public function connectWhiteListRaw(
        Request $request,
        VlessExternalSubscriptionAccessService $externalSubscriptions
    ) {
        $user = $this->resolveUserFromConnectionRequest($request);

        if (! $user) {
            return null;
        }

        return response()->json($externalSubscriptions->buildDebug($user));
    }

    public function deepLink(Request $request, string $client, VlessDeepLinkService $deepLinkService)
    {
        $user = $this->resolveUserFromConnectionRequest($request);

        if (! $user) {
            abort(404);
        }

        $redirectUrl = $deepLinkService->resolveRedirectUrl($client, $deepLinkService->getConnectUrl($user, $client));

        if ($redirectUrl === null) {
            abort(404);
        }

        return redirect()->away($redirectUrl);
    }

    private function isAndroidChrome(string $userAgent): bool
    {
        return str_contains($userAgent, 'android')
            && str_contains($userAgent, 'chrome');
    }

    private function buildAndroidIntentUrl(string $redirectUrl): string
    {
        return 'intent://'.mb_substr($redirectUrl, mb_strlen('happ://'))
            .'#Intent;scheme=happ;package=com.happproxy;end';
    }

    public function deepLinkV2(
        Request $request,
        string $client,
        VlessDeepLinkService $deepLinkService,
        SubscriptionMetadataService $metadataService,
        UserSubscriptionService $subscriptionService,
    ): Response {
        $user = User::query()->where('uuid', $request->string('token')->toString())->first();

        if (! $user) {
            abort(404);
        }

        $userAgent = mb_strtolower((string) $request->userAgent());
        if ($client !== 'happ' && str_contains($userAgent, $client)) {
            $request->merge(['deep_link' => true]);

            return $this->connectV2($request, $metadataService, $subscriptionService);
        }

        $redirectUrl = $deepLinkService->resolveConnectV2RedirectUrl(
            $client,
            $deepLinkService->getConnectV2Url($user, $client),
        );

        if ($redirectUrl === null) {
            abort(404);
        }

        if ($client === 'happ' && $this->isAndroidChrome($userAgent)) {
            return response()->view('deep-link', [
                'intentUrl' => $this->buildAndroidIntentUrl($redirectUrl),
                'redirectUrl' => $redirectUrl,
            ]);
        }

        return redirect()->away($redirectUrl);
    }

    public function deepLinkWhiteList(
        Request $request,
        string $client,
        VlessDeepLinkService $deepLinkService
    ) {
        $user = $this->resolveUserFromConnectionRequest($request);

        if (! $user) {
            abort(404);
        }

        $redirectUrl = $deepLinkService->resolveRedirectUrl(
            $client,
            $deepLinkService->getConnectUrlForRoute($user, 'vless.connect-wl', $client)
        );

        if ($redirectUrl === null) {
            abort(404);
        }

        return redirect()->away($redirectUrl);
    }

    private function resolveUserFromConnectionRequest(Request $request): ?User
    {
        $credentials = $this->resolveConnectionCredentials($request);

        if ($credentials === null) {
            return null;
        }

        return User::query()
            ->whereTelegramId($credentials['tg'])
            ->find($credentials['i']);
    }

    /**
     * @return array{tg: string, i: int}|null
     */
    private function resolveConnectionCredentials(Request $request): ?array
    {
        try {
            if ($request->filled('token')) {
                $payload = Crypt::decrypt($request->string('token')->toString());

                if (! is_array($payload)) {
                    return null;
                }

                $telegramId = (string) ($payload['tg'] ?? '');
                $userId = (int) ($payload['i'] ?? 0);
            } else {
                $telegramId = (string) Crypt::decrypt($request->tg);
                $userId = (int) Crypt::decrypt($request->i);
            }
        } catch (Exception $exception) {
            report($exception);

            return null;
        }

        if ($telegramId === '' || $userId <= 0) {
            return null;
        }

        return [
            'tg' => $telegramId,
            'i' => $userId,
        ];
    }

    private function getAvailableInbounds(): array
    {
        return Server::query()
            ->vless()
            ->where('is_active', true)
            ->where('is_ready', true)
            ->orderBy('name')
            ->get()
            ->flatMap(function (Server $server) {
                try {
                    $inbounds = XuiConfigServiceFactory::make($server->getPanelApiVersion(), $server)->getAllVlessInbounds();
                } catch (Exception $exception) {
                    report($exception);

                    return [];
                }

                return collect($inbounds)
                    ->map(function (array $inbound) use ($server) {
                        $parts = [
                            strtoupper((string) ($inbound['type'] ?? 'unknown')),
                            strtoupper((string) ($inbound['security'] ?? 'none')),
                            'port '.$inbound['port'],
                        ];

                        if (! empty($inbound['host'])) {
                            $parts[] = 'host '.$inbound['host'];
                        }

                        if (! empty($inbound['path'])) {
                            $parts[] = 'path '.$inbound['path'];
                        }

                        if (! empty($inbound['service_name'])) {
                            $parts[] = 'service '.$inbound['service_name'];
                        }

                        return [
                            'server_id' => $server->id,
                            'server_name' => $server->name,
                            'server_code' => $server->code,
                            'inbound_id' => $inbound['id'],
                            'type' => $inbound['type'],
                            'security' => $inbound['security'],
                            'label' => $server->code.': '.implode(', ', array_filter($parts)),
                        ];
                    })
                    ->values()
                    ->all();
            })
            ->values()
            ->all();
    }
}
