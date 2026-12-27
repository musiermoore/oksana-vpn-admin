<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\UserSubscription\StoreUserSubscriptionRequest;
use App\Http\Requests\UserSubscription\UpdateUserSubscriptionRequest;
use App\Http\Resources\UserSubscriptionResource;
use App\Models\UserSubscription;
use App\Repositories\UserSubscriptionRepository;
use App\Services\Crud\UserSubscriptionCrudService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

final class UserSubscriptionController extends Controller
{
    public function index(Request $request): Response
    {
        $status = $request->boolean('old') ? 'expired' : $request->input('status', 'active');
        $status = in_array($status, ['active', 'future', 'expired'], true) ? $status : 'active';
        $userId = $request->integer('user_id') ?: null;
        $today = today()->toDateString();

        $query = UserSubscription::query()
            ->with(['user' => fn ($query) => $query->withTrashed()])
            ->when($userId, fn ($query) => $query->where('user_id', $userId));

        match ($status) {
            'expired' => $query->where('end_date', '<', $today)->orderByDesc('end_date')->orderByDesc('id'),
            'future' => $query->where('start_date', '>', $today)->orderBy('start_date')->orderBy('id'),
            default => $query->where('start_date', '<=', $today)->where('end_date', '>=', $today)->orderBy('end_date')->orderBy('id'),
        };

        return $this->inertia('Subscriptions/Index', [
            'filters' => ['status' => $status, 'user_id' => $userId],
            'subscriptions' => UserSubscriptionResource::collection($query->get())->toArray($request),
        ]);
    }

    public function create(Request $request, UserSubscriptionRepository $periods): Response
    {
        abort_unless($request->user()?->is_admin, 403);

        return $this->inertia('Subscriptions/Create', [
            'submit_url' => route('subscriptions.store'),
            'selected_user_id' => $request->integer('user_id') ?: null,
            'users' => $periods->grantableUsers()->map(fn ($user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'telegram' => $user->telegram,
                'end_date' => $user->latestSubscription?->end_date,
            ])->values(),
        ]);
    }

    public function store(StoreUserSubscriptionRequest $request, UserSubscriptionCrudService $service): RedirectResponse
    {
        $subscription = $service->grant($request->toData(), (int) $request->user()->id);

        return redirect()->route('subscriptions.index', [
            'user_id' => $subscription->user_id,
            'status' => $subscription->start_date > today()->toDateString() ? 'future' : 'active',
        ])->with('success', 'Подписка начислена без оплаты.');
    }

    public function edit(UserSubscription $subscription): Response
    {
        $subscription->load(['user' => fn ($query) => $query->withTrashed()]);

        return $this->inertia('Subscriptions/Form', [
            'submit_url' => route('subscriptions.update', $subscription),
            'subscription' => (new UserSubscriptionResource($subscription))->toArray(request()),
        ]);
    }

    public function update(UpdateUserSubscriptionRequest $request, UserSubscription $subscription, UserSubscriptionCrudService $service): RedirectResponse
    {
        $service->update($subscription, $request->toData());

        return redirect()->route('subscriptions.index')->with('success', 'Срок подписки обновлён.');
    }
}
