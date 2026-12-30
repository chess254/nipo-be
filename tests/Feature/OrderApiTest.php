<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Event;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderApiTest extends TestCase
{
    use RefreshDatabase;

    private function createEventWithTier(User $host): array
    {
        $event = Event::factory()->for($host, 'host')->create(['currency' => 'KES']);
        $tier = $event->tiers()->create(['name' => 'GA', 'price' => 12000, 'perks' => [], 'sort_order' => 0]);

        return [$event, $tier];
    }

    /** @return array<string, mixed> */
    private function orderPayload(Event $event, $tier, array $overrides = []): array
    {
        return array_merge([
            'event_id' => $event->id,
            'tier_id' => $tier->id,
            'quantity' => 2,
            'provider' => 'mpesa',
            'phone' => '+254712345678',
        ], $overrides);
    }

    public function test_store_requires_authentication(): void
    {
        $host = User::factory()->host()->create();
        [$event, $tier] = $this->createEventWithTier($host);

        $this->postJson('/api/orders', $this->orderPayload($event, $tier))
            ->assertUnauthorized();
    }

    public function test_store_creates_pending_order_with_server_totals(): void
    {
        $host = User::factory()->host()->create();
        $buyer = User::factory()->create();
        [$event, $tier] = $this->createEventWithTier($host);
        Sanctum::actingAs($buyer);

        $this->postJson('/api/orders', $this->orderPayload($event, $tier))
            ->assertCreated()
            ->assertJsonPath('order.status', 'pending')
            ->assertJsonPath('order.total', 24000)
            ->assertJsonPath('order.unit_price', 12000)
            ->assertJsonPath('order.provider', 'mpesa')
            ->assertJsonStructure(['order' => ['id', 'order_code']]);

        $this->assertDatabaseHas('orders', [
            'user_id' => $buyer->id,
            'status' => 'pending',
        ]);
    }

    public function test_store_rejects_tier_from_another_event(): void
    {
        $host = User::factory()->host()->create();
        [$eventA] = $this->createEventWithTier($host);
        [, $tierB] = $this->createEventWithTier($host);
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/orders', $this->orderPayload($eventA, $tierB))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Tier does not belong to this event.');
    }

    public function test_store_validates_provider(): void
    {
        $host = User::factory()->host()->create();
        [$event, $tier] = $this->createEventWithTier($host);
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/orders', $this->orderPayload($event, $tier, ['provider' => 'paypal']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('provider');
    }

    public function test_duplicate_pending_order_is_rejected(): void
    {
        $host = User::factory()->host()->create();
        [$event, $tier] = $this->createEventWithTier($host);
        $buyer = User::factory()->create();
        Sanctum::actingAs($buyer);

        $this->postJson('/api/orders', $this->orderPayload($event, $tier))->assertCreated();

        $this->postJson('/api/orders', $this->orderPayload($event, $tier))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'You already have a pending order for this ticket.');
    }

    public function test_confirm_success_marks_order_paid(): void
    {
        $host = User::factory()->host()->create();
        [$event, $tier] = $this->createEventWithTier($host);
        $buyer = User::factory()->create();
        Sanctum::actingAs($buyer);

        $orderId = $this->postJson('/api/orders', $this->orderPayload($event, $tier))
            ->assertCreated()->json('order.id');

        $this->postJson("/api/orders/{$orderId}/confirm", ['outcome' => 'success'])
            ->assertOk()
            ->assertJsonPath('order.status', 'paid');

        $order = Order::findOrFail($orderId);
        $this->assertSame(OrderStatus::Paid, $order->status);
        $this->assertNotNull($order->paid_at);
        $this->assertNotNull($order->checkout_request_id);
    }

    public function test_confirm_failure_marks_order_failed(): void
    {
        $host = User::factory()->host()->create();
        [$event, $tier] = $this->createEventWithTier($host);
        $buyer = User::factory()->create();
        Sanctum::actingAs($buyer);

        $orderId = $this->postJson('/api/orders', $this->orderPayload($event, $tier))
            ->json('order.id');

        $this->postJson("/api/orders/{$orderId}/confirm", ['outcome' => 'failure'])
            ->assertOk()
            ->assertJsonPath('order.status', 'failed');

        $this->assertNull(Order::findOrFail($orderId)->paid_at);
    }

    public function test_confirm_rejects_settled_orders(): void
    {
        $host = User::factory()->host()->create();
        [$event, $tier] = $this->createEventWithTier($host);
        $buyer = User::factory()->create();
        Sanctum::actingAs($buyer);

        $orderId = $this->postJson('/api/orders', $this->orderPayload($event, $tier))
            ->json('order.id');

        $this->postJson("/api/orders/{$orderId}/confirm", ['outcome' => 'success'])->assertOk();

        $response = $this->postJson("/api/orders/{$orderId}/confirm", ['outcome' => 'failure'])
            ->assertUnprocessable();

        $this->assertStringContainsString('already paid', $response->json('message'));
    }

    public function test_confirm_forbids_other_users_orders(): void
    {
        $host = User::factory()->host()->create();
        [$event, $tier] = $this->createEventWithTier($host);
        $buyer = User::factory()->create();
        $other = User::factory()->create();

        $order = Order::create([
            'user_id' => $buyer->id,
            'order_code' => '#NPO-TEST',
            'checkout_request_id' => 'ws_CO_TEST',
            'event_id' => $event->id,
            'ticket_tier_id' => $tier->id,
            'quantity' => 1,
            'unit_price' => 12000,
            'total' => 12000,
            'currency' => 'KES',
            'provider' => 'mpesa',
            'phone' => '+254700000000',
            'status' => OrderStatus::Pending,
            'purchased_at' => now(),
        ]);

        Sanctum::actingAs($other);

        $this->postJson("/api/orders/{$order->id}/confirm", ['outcome' => 'success'])
            ->assertForbidden()
            ->assertJsonPath('message', 'You can only confirm your own orders.');
    }

    public function test_index_returns_only_own_orders(): void
    {
        $host = User::factory()->host()->create();
        [$event, $tier] = $this->createEventWithTier($host);
        $buyer = User::factory()->create();
        $other = User::factory()->create();
        Sanctum::actingAs($buyer);

        $this->postJson('/api/orders', $this->orderPayload($event, $tier, ['quantity' => 1]))->assertCreated();

        Sanctum::actingAs($other);
        $this->postJson('/api/orders', $this->orderPayload($event, $tier, ['quantity' => 1]))->assertCreated();

        Sanctum::actingAs($buyer);
        $this->getJson('/api/orders')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.quantity', 1);
    }
}
