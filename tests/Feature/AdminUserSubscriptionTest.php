<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Resources\TelegramApp\TelegramAppUserResource;
use App\Http\Resources\UserResource;
use App\Jobs\DispatchDefaultConfigsForUserJob;
use App\Jobs\ReconcileUserAccessStateJob;
use App\Models\User;
use App\Services\SubscriptionMetadataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class AdminUserSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_grants_access_without_charging_and_appends_next_period(): void
    {
        Bus::fake();
        $admin = $this->user('Admin', true);
        $user = $this->user('Recipient');
        $today = today();

        $this->actingAs($admin)->get(route('subscriptions.create', ['user_id' => $user->id]))
            ->assertInertia(fn (Assert $page) => $page->component('Subscriptions/Create')->where('selected_user_id', $user->id));
        $this->actingAs($admin)->post(route('subscriptions.store'), ['user_id' => $user->id, 'days' => 7])->assertRedirect();
        $first = $user->subscriptions()->firstOrFail();
        $this->assertSame($today->toDateString(), $first->start_date);
        $this->assertSame($today->copy()->addDays(6)->toDateString(), $first->end_date);
        $this->assertSame('admin', $first->source);
        $this->assertSame(0.0, $first->price);
        $this->assertSame($admin->id, $first->meta['granted_by_user_id']);
        $this->assertNull($first->transaction_id);
        $this->assertCount(0, $user->transactions()->get());
        $this->assertTrue($user->fresh()->hasActiveSubscription());
        Bus::assertDispatched(DispatchDefaultConfigsForUserJob::class);
        Bus::assertDispatched(ReconcileUserAccessStateJob::class);

        $this->post(route('subscriptions.store'), ['user_id' => $user->id, 'days' => 3])->assertRedirect();
        $second = $user->subscriptions()->orderByDesc('end_date')->firstOrFail();
        $this->assertSame($today->copy()->addDays(7)->toDateString(), $second->start_date);
        $this->assertSame($today->copy()->addDays(9)->toDateString(), $second->end_date);
        $this->assertSame(0.0, $user->fresh()->balance);
        $this->assertSame(0, $user->transactions()->count());
        $this->get(route('subscriptions.index', ['status' => 'future', 'user_id' => $user->id]))
            ->assertInertia(fn (Assert $page) => $page->component('Subscriptions/Index')->has('subscriptions', 1)->where('subscriptions.0.id', $second->id));
    }

    public function test_derived_expiry_ignores_stale_column_and_preserves_response_contract(): void
    {
        $user = $this->user('Stale');
        $user->forceFill(['subscription_expires_at' => today()->addYear()])->save();
        $this->assertNull($user->fresh()->subscriptionExpiry());
        $this->assertFalse($user->fresh()->hasActiveSubscription());
        $end = today()->addDays(5)->endOfDay();
        $user->subscriptions()->create(['start_date' => today()->toDateString(), 'end_date' => $end->toDateString(), 'price' => 0]);
        $fresh = $user->fresh();
        $this->assertSame($end->toAtomString(), (new UserResource($fresh))->resolve()['subscription_expires_at']);
        $this->assertSame($end->toAtomString(), (new TelegramAppUserResource($fresh))->resolve()['subscription_expires_at']);
        $this->assertSame($end->timestamp, app(SubscriptionMetadataService::class)->getExpireTimestamp($fresh));
        $this->assertTrue($fresh->hasActiveSubscription());
    }

    public function test_admin_updates_subscription_dates_and_rejects_overlap(): void
    {
        Bus::fake();
        $admin = $this->user('Admin', true);
        $user = $this->user('Recipient');
        $first = $user->subscriptions()->create(['start_date' => today()->toDateString(), 'end_date' => today()->addDays(5)->toDateString(), 'price' => 10]);
        $user->subscriptions()->create(['start_date' => today()->addDays(7)->toDateString(), 'end_date' => today()->addDays(10)->toDateString(), 'price' => 0]);
        $this->actingAs($admin)->put(route('subscriptions.update', $first), [
            'start_date' => $first->start_date,
            'end_date' => today()->addDays(8)->toDateString(),
        ])->assertSessionHasErrors('end_date');
        $this->assertSame(today()->addDays(5)->toDateString(), $first->fresh()->end_date);
        $this->put(route('subscriptions.update', $first), [
            'start_date' => $first->start_date,
            'end_date' => today()->addDays(6)->toDateString(),
        ])->assertRedirect();
        $this->assertSame(today()->addDays(6)->toDateString(), $first->fresh()->end_date);
        $this->assertSame(10.0, $first->fresh()->price);
        $this->assertSame(today()->addDays(10)->endOfDay()->timestamp, $user->fresh()->subscriptionExpiry()->timestamp);
        Bus::assertDispatched(ReconcileUserAccessStateJob::class);
    }

    public function test_future_period_alone_does_not_grant_active_access(): void
    {
        $user = $this->user('Future');
        $user->subscriptions()->create(['start_date' => today()->addDays(5)->toDateString(), 'end_date' => today()->addDays(10)->toDateString(), 'price' => 0]);
        $this->assertFalse($user->hasActiveSubscription());
        $this->assertSame(today()->addDays(10)->endOfDay()->timestamp, $user->subscriptionExpiry()->timestamp);
    }

    public function test_non_admin_cannot_grant_subscription(): void
    {
        $user = $this->user('Regular');
        $this->actingAs($user)->get(route('subscriptions.create'))->assertForbidden();
        $this->post(route('subscriptions.store'), ['user_id' => $user->id, 'days' => 7])->assertForbidden();
        $this->assertSame(0, $user->subscriptions()->count());
    }

    private function user(string $name, bool $isAdmin = false): User
    {
        return User::query()->create(['name' => $name, 'join_at' => today()->toDateString(), 'is_active' => true, 'is_admin' => $isAdmin]);
    }
}
