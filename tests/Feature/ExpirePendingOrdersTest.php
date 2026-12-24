<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Event;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExpirePendingOrdersTest extends TestCase
{
    use RefreshDatabase;

    private function pendingOrder(array $attributes = []): Order
    {
        $host = User::factory()->host()->create();
        $event = Event::factory()->for($host, 'host')->create();
        $tier = $event->tiers()->create(['name' => 'GA', 'price' => 1000, 'perks' => [], 'sort_order' => 0]);

        return Order::create(array_merge([
            'user_id' => User::factory()->create()->id,
            'order_code' => '#NPO-'.fake()->unique()->numberBetween(1000, 9999),
            'checkout_request_id' => 'ws_CO_'.fake()->uuid(),
            'event_id' => $event->id,
            'ticket_tier_id' => $tier->id,
            'quantity' => 1,
            'unit_price' => 1000,
            'total' => 1000,
            'currency' => 'KES',
            'provider' => 'mpesa',
            'phone' => '+254700000000',
            'status' => OrderStatus::Pending,
            'purchased_at' => now(),
        ], $attributes));
    }

    public function test_expires_stale_pending_orders(): void
    {
        $stale = $this->pendingOrder();
        $stale->created_at = now()->subMinutes(20);
        $stale->save();

        $this->artisan('orders:expire-pending')->assertSuccessful();

        $this->assertSame(OrderStatus::Failed, $stale->fresh()->status);
    }

    public function test_keeps_recent_pending_orders(): void
    {
        $fresh = $this->pendingOrder(); // created just now

        $this->artisan('orders:expire-pending')->assertSuccessful();

        $this->assertSame(OrderStatus::Pending, $fresh->fresh()->status);
    }

    public function test_does_not_touch_settled_orders(): void
    {
        $paid = $this->pendingOrder(['status' => OrderStatus::Paid, 'paid_at' => now()]);
        $paid->created_at = now()->subHour();
        $paid->save();

        $this->artisan('orders:expire-pending')->assertSuccessful();

        $this->assertSame(OrderStatus::Paid, $paid->fresh()->status);
    }

    public function test_respects_custom_minutes_option(): void
    {
        $order = $this->pendingOrder();
        $order->created_at = now()->subMinutes(10);
        $order->save();

        $this->artisan('orders:expire-pending', ['--minutes' => 5])->assertSuccessful();
        $this->assertSame(OrderStatus::Failed, $order->fresh()->status);

        $order2 = $this->pendingOrder();
        $order2->created_at = now()->subMinutes(10);
        $order2->save();

        $this->artisan('orders:expire-pending', ['--minutes' => 60])->assertSuccessful();
        $this->assertSame(OrderStatus::Pending, $order2->fresh()->status);
    }
}
