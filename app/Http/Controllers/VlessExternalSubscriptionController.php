<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\ExternalSubscriptionSourceFormat;
use App\Http\Requests\VlessExternalSubscription\StoreVlessExternalSubscriptionRequest;
use App\Http\Requests\VlessExternalSubscription\UpdateVlessExternalSubscriptionRequest;
use App\Http\Resources\VlessExternalSubscriptionResource;
use App\Jobs\SyncVlessExternalSubscriptionJob;
use App\Models\ConfigGroup;
use App\Models\Server;
use App\Models\VlessExternalSubscription;
use App\Models\XrayRoutingGeodata;
use App\Services\ConfigGroupAssignmentService;
use App\Services\ExternalSubscriptions\ExternalSubscriptionNotModified;
use App\Services\ExternalSubscriptions\ExternalSubscriptionFetchException;
use App\Services\ExternalSubscriptions\VlessExternalSubscriptionSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Inertia\Response;
use RuntimeException;

class VlessExternalSubscriptionController extends Controller
{
    public function __construct(
        private readonly VlessExternalSubscriptionSyncService $syncService,
        private readonly ConfigGroupAssignmentService $configGroupAssignment,
    ) {}

    public function index(Request $request)
    {
        $subscriptions = VlessExternalSubscription::query()
            ->withCount('configs')
            ->with('configGroups')
            ->ordered()
            ->get();

        return $this->inertia('VlessExternalSubscriptions/Index', [
            'subscriptions' => VlessExternalSubscriptionResource::collection($subscriptions)->toArray($request),
        ]);
    }

    public function create(Request $request): Response|JsonResponse
    {
        $props = [
            'mode' => 'create',
            'method' => 'post',
            'submit_url' => route('vless-external-subscriptions.store'),
            'preview_url' => route('vless-external-subscriptions.preview'),
            'subscription' => null,
            'types' => $this->types(),
            'source_formats' => $this->sourceFormats(),
            'fetch_servers' => $this->fetchServers(),
            'geodata' => $this->geodataOptions(),
            'groups' => $this->groupOptions(),
        ];

        return $request->wantsJson()
            ? response()->json($props)
            : $this->inertia('VlessExternalSubscriptions/Form', $props);
    }

    public function store(StoreVlessExternalSubscriptionRequest $request): RedirectResponse|JsonResponse
    {
        $data = $request->toDto();
        $subscription = VlessExternalSubscription::query()->create([
            ...$data->toModelAttributes(),
            'sort_order' => (($maxSortOrder = VlessExternalSubscription::query()->max('sort_order')) !== null)
                ? ((int) $maxSortOrder + 1)
                : 0,
        ]);

        try {
            $this->configGroupAssignment->assign($subscription, $data->groupId);
            $this->syncService->sync($subscription);
        } catch (RuntimeException $exception) {
            $this->syncService->failSync($subscription, $exception->getMessage());
        }

        if ($request->wantsJson()) {
            return response()->json([
                'id' => (int) $subscription->id,
                'name' => (string) $subscription->name,
                'syncError' => match (true) {
                    filled($subscription->last_sync_error) => 'Внешняя подписка создана, но не удалось синхронизировать конфиги. Проверьте источник.',
                    ! $subscription->configs()->exists() => 'Внешняя подписка создана, но не содержит конфигов. Проверьте источник или фильтры.',
                    default => null,
                },
            ], 201);
        }

        return redirect()->route('vless-external-subscriptions.edit', $subscription)
            ->with('success', 'Внешняя подписка создана.');
    }

    public function edit(Request $request, VlessExternalSubscription $vlessExternalSubscription)
    {
        $vlessExternalSubscription->load(['configs', 'configGroups']);

        return $this->inertia('VlessExternalSubscriptions/Form', [
            'mode' => 'edit',
            'method' => 'patch',
            'submit_url' => route('vless-external-subscriptions.update', $vlessExternalSubscription),
            'preview_url' => route('vless-external-subscriptions.preview'),
            'subscription' => (new VlessExternalSubscriptionResource($vlessExternalSubscription))->toArray($request),
            'types' => $this->types(),
            'source_formats' => $this->sourceFormats(),
            'fetch_servers' => $this->fetchServers(),
            'geodata' => $this->geodataOptions(),
            'groups' => $this->groupOptions(),
        ]);
    }

    public function update(
        UpdateVlessExternalSubscriptionRequest $request,
        VlessExternalSubscription $vlessExternalSubscription
    ): RedirectResponse {
        $data = $request->toDto();
        $vlessExternalSubscription->update($data->toModelAttributes());
        $this->configGroupAssignment->assign($vlessExternalSubscription, $data->groupId);

        try {
            $this->syncService->sync($vlessExternalSubscription);
        } catch (RuntimeException $exception) {
            $this->syncService->failSync($vlessExternalSubscription, $exception->getMessage());
        }

        return redirect()->back()->with('success', 'Внешняя подписка обновлена.');
    }

    public function destroy(VlessExternalSubscription $vlessExternalSubscription): RedirectResponse
    {
        $vlessExternalSubscription->delete();

        return redirect()->route('vless-external-subscriptions.index')
            ->with('success', 'Внешняя подписка удалена.');
    }

    public function preview(StoreVlessExternalSubscriptionRequest $request): JsonResponse
    {
        try {
            return response()->json($this->syncService->preview($request->toDto()->toModelAttributes()));
        } catch (ExternalSubscriptionNotModified|ExternalSubscriptionFetchException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function sync(VlessExternalSubscription $vlessExternalSubscription): RedirectResponse
    {
        Bus::dispatch(new SyncVlessExternalSubscriptionJob($vlessExternalSubscription->id));

        return redirect()->back()->with('success', 'Синхронизация поставлена в очередь.');
    }

    /**
     * @return array<int, array{value:string, label:string}>
     */
    private function types(): array
    {
        return [
            ['value' => VlessExternalSubscription::TYPE_SUBSCRIPTION, 'label' => 'Подписка'],
            ['value' => VlessExternalSubscription::TYPE_DIRECT, 'label' => 'Прямая ссылка'],
        ];
    }

    /**
     * @return array<int, array{value:string, label:string}>
     */
    private function sourceFormats(): array
    {
        return [
            ['value' => ExternalSubscriptionSourceFormat::Direct->value, 'label' => ExternalSubscriptionSourceFormat::Direct->label()],
            ['value' => ExternalSubscriptionSourceFormat::Incy->value, 'label' => ExternalSubscriptionSourceFormat::Incy->label()],
        ];
    }

    /** @return array<int, array{value:int, label:string}> */
    private function fetchServers(): array
    {
        return Server::query()->where(function ($query): void {
            $query->whereNotNull('ssh_private_key')->where('ssh_private_key', '<>', '')
                ->orWhere(fn ($query) => $query->whereNotNull('ssh_password')->where('ssh_password', '<>', ''));
        })->orderBy('name')->get(['id', 'name'])->map(fn (Server $server): array => [
            'value' => (int) $server->id,
            'label' => (string) $server->name,
        ])->all();
    }

    /** @return array<int, array{id:int, name:string}> */
    private function geodataOptions(): array
    {
        return XrayRoutingGeodata::query()
            ->active()
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (XrayRoutingGeodata $geodata): array => [
                'id' => (int) $geodata->id,
                'name' => (string) $geodata->name,
            ])
            ->all();
    }

    /** @return array<int, array{id:int, name:string}> */
    private function groupOptions(): array
    {
        return ConfigGroup::query()->ordered()->get(['id', 'name'])->map(fn (ConfigGroup $group): array => [
            'id' => (int) $group->id,
            'name' => (string) $group->name,
        ])->all();
    }
}
