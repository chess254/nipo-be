<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Event;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InventoryApiTest extends TestCase
{
    use RefreshDatabase;

    private function createEvent(User $host, array $eventAttrs = [], array $tierAttrs = []): array
    {
        $event = Event::factory()->for($host, 'host')->create(array_merge(
            ['currency' => 'KES'], $eventAttrs
        ));
        $tier = $event->tiers()->create(array_merge([
            'name' => 'GA', 'price' => 1000, 'perks' => [], 'sort_order' => 0,
        ], $tierAttrs));

        return [$event, $tier];
    }

    private function orderPayload(Event $event, $tier, int $qty = 1, array $overrides = []): array
    {
        return array_merge([
            'event_id' => $event->id,
            'tier_id' => $tier->id,
            'quantity' => $qty,
            'provider' => 'mpesa',
            'phone' => '+254712345678',
        ], $overrides);
    }

    private function placeOrder(Event $event, $tier, int $qty = 1): int
    {
        return $this->postJson('/api/orders', $this->orderPayload($event, $tier, $qty))
            ->assertCreated()->json('order.id');
    }

    public function test_pending_orders_count_against_tier_capacity(): void
    {
        $host = User::factory()->host()->create();
        [$event, $tier] = $this->createEvent($host, [], ['capacity' => 3]);

        Sanctum::actingAs(User::factory()->create());
        $this->placeOrder($event, $tier, 2); // reserves 2 of 3

        Sanctum::actingAs(User::factory()->create());
        // Only 1 left — asking for 2 must fail
        $this->postJson('/api/orders', $this->orderPayload($event, $tier, 2))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Only 1 "GA" ticket(s) left.');

        // Asking for exactly 1 succeeds
        $this->placeOrder($event, $tier, 1);
    }

    public function test_sold_out_tier_rejects_orders(): void
    {
        $host = User::factory()->host()->create();
        [$event, $tier] = $this->createEvent($host, [], ['capacity' => 1]);

        Sanctum::actingAs(User::factory()->create());
        $this->placeOrder($event, $tier, 1);

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/orders', $this->orderPayload($event, $tier, 1))
            ->assertUnprocessable()
            ->assertJsonPath('message', '"GA" is sold out.');
    }

    public function test_paid_orders_count_against_capacity(): void
    {
        $host = User::factory()->host()->create();
        [$event, $tier] = $this->createEvent($host, [], ['capacity' => 2]);
        $buyer = User::factory()->create();
        Sanctum::actingAs($buyer);

        $orderId = $this->placeOrder($event, $tier, 2);
        $this->postJson("/api/orders/{$orderId}/confirm", ['outcome' => 'success'])->assertOk();

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/orders', $this->orderPayload($event, $tier, 1))
            ->assertUnprocessable();
    }

    public function test_expired_reserve_releases_stock(): void
    {
        $host = User::factory()->host()->create();
        [$event, $tier] = $this->createEvent($host, [], ['capacity' => 1]);

        Sanctum::actingAs(User::factory()->create());
        $orderId = $this->placeOrder($event, $tier, 1);

        // Age the order past the reserve window and sweep it
        Order::whereKey($orderId)->update(['created_at' => now()->subMinutes(20)]);
        $this->artisan('orders:expire-pending')->assertSuccessful();
        $this->assertSame(OrderStatus::Failed, Order::findOrFail($orderId)->status);

        // Stock is free again
        Sanctum::actingAs(User::factory()->create());
        $this->placeOrder($event, $tier, 1);
    }

    public function test_event_capacity_ceiling_spans_tiers(): void
    {
        $host = User::factory()->host()->create();
        $event = Event::factory()->for($host, 'host')->create(['capacity' => 3]);
        $tierA = $event->tiers()->create(['name' => 'GA', 'price' => 1000, 'perks' => [], 'sort_order' => 0]);
        $tierB = $event->tiers()->create(['name' => 'VIP', 'price' => 5000, 'perks' => [], 'sort_order' => 1]);

        Sanctum::actingAs(User::factory()->create());
        $this->placeOrder($event, $tierA, 2);

        Sanctum::actingAs(User::factory()->create());
        // 1 seat left event-wide — VIP for 2 must fail even though VIP has no tier cap
        $this->postJson('/api/orders', $this->orderPayload($event, $tierB, 2))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Only 1 ticket(s) left for this event.');

        $this->placeOrder($event, $tierB, 1);
    }

    public function test_session_scoped_tier_sets_order_session(): void
    {
        $host = User::factory()->host()->create();
        $event = Event::factory()->for($host, 'host')->create();
        $session = $event->sessions()->create([
            'starts_at' => now()->addWeek(), 'label' => 'Day 1', 'sort_order' => 0,
        ]);
        $tier = $event->tiers()->create([
            'session_id' => $session->id, 'name' => 'Day 1 GA', 'price' => 1000,
            'perks' => [], 'sort_order' => 0,
        ]);

        Sanctum::actingAs(User::factory()->create());
        $orderId = $this->placeOrder($event, $tier, 1);

        $this->assertSame($session->id, Order::findOrFail($orderId)->session_id);
    }

    public function test_unlimited_tier_has_null_capacity_and_available(): void
    {
        $host = User::factory()->host()->create();
        [$event, $tier] = $this->createEvent($host);

        $this->getJson("/api/events/{$event->id}")
            ->assertOk()
            ->assertJsonPath('data.tiers.0.capacity', null)
            ->assertJsonPath('data.tiers.0.available', null);
    }

    public function test_available_reflects_committed_stock(): void
    {
        $host = User::factory()->host()->create();
        [$event, $tier] = $this->createEvent($host, [], ['capacity' => 5]);

        Sanctum::actingAs(User::factory()->create());
        $this->placeOrder($event, $tier, 2);

        $this->getJson("/api/events/{$event->id}")
            ->assertOk()
            ->assertJsonPath('data.tiers.0.available', 3);
    }
}
