<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\Payout;
use App\Models\User;
use App\Services\LedgerService;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountingDepthTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $host = User::factory()->host()->create();
        $buyer = User::factory()->create();
        $event = Event::factory()->for($host, 'host')->create(['currency' => 'KES']);
        $tier = $event->tiers()->create(['name' => 'GA', 'price' => 10000, 'perks' => [], 'sort_order' => 0]);

        Sanctum::actingAs($buyer);
        $this->postJson('/api/orders', [
            'event_id' => $event->id, 'tier_id' => $tier->id, 'quantity' => 1,
            'provider' => 'mpesa', 'phone' => '+254712345678',
        ])->assertCreated();
        $order = Order::latest('id')->first();
        $this->postJson("/api/orders/{$order->id}/confirm", ['outcome' => 'success'])->assertOk();

        return [$host, $buyer, $event, $order->fresh(), $tier];
    }

    public function test_vat_inclusive_backs_tax_out_of_commission(): void
    {
        [$host, $buyer, $event, $order] = $this->fixture();

        // Exclusive (default): commission 500, VAT 80, net 420.
        $exclusive = app(LedgerService::class)->saleSplit(10000);
        $this->assertEqualsWithDelta(500, $exclusive['commission'] + $exclusive['vat'], 0.01);
        $this->assertEqualsWithDelta(80, $exclusive['vat'], 0.01);
        $this->assertEqualsWithDelta(420, $exclusive['commission'], 0.01);

        Settings::set('accounting.vat_inclusive', 'inclusive');
        $inclusive = app(LedgerService::class)->saleSplit(10000);
        // 500 incl. 16% VAT → vat = 500×16/116 ≈ 68.97, net ≈ 431.03
        $this->assertEqualsWithDelta(68.97, $inclusive['vat'], 0.01);
        $this->assertEqualsWithDelta(431.03, $inclusive['commission'], 0.01);
        $this->assertEqualsWithDelta(500, $inclusive['commission'] + $inclusive['vat'], 0.01);
    }

    public function test_accrual_defers_commission_then_recognizes_it(): void
    {
        Settings::set('accounting.revenue_recognition', 'accrual');
        [$host, $buyer, $event, $order] = $this->fixture();
        $ledger = app(LedgerService::class);

        // Sale credits 2400, not 4000.
        $this->assertEqualsWithDelta(0.0, $ledger->balance('4000', $event->id, 'KES'), 0.01);
        $this->assertEqualsWithDelta(420.0, $ledger->balance('2400', $event->id, 'KES'), 0.01);

        // Recognition moves the deferred balance into revenue.
        $entry = $ledger->recognizeRevenue($event->fresh('sessions'), $host);
        $this->assertNotNull($entry);
        $this->assertSame('revenue_recognition', $entry->type);
        $this->assertEqualsWithDelta(420.0, $ledger->balance('4000', $event->id, 'KES'), 0.01);
        $this->assertEqualsWithDelta(0.0, $ledger->balance('2400', $event->id, 'KES'), 0.01);

        // Second run is a no-op — nothing left deferred.
        $this->assertNull($ledger->recognizeRevenue($event->fresh('sessions'), $host));
    }

    public function test_accrual_refund_reverses_the_deferred_account(): void
    {
        Settings::set('accounting.revenue_recognition', 'accrual');
        [$host, , $event, $order] = $this->fixture();
        $ledger = app(LedgerService::class);

        // Refund before recognition — must debit 2400, not 4000.
        Sanctum::actingAs($host);
        $this->postJson("/api/orders/{$order->id}/refund", [
            'amount' => (float) $order->total, 'reason' => 'cancelled',
        ])->assertOk();

        $refundEntry = JournalEntry::where('type', 'refund')->latest('id')->firstOrFail();
        $commissionLine = $refundEntry->lines
            ->first(fn ($l) => in_array($l->account->code, ['4000', '2400'], true) && (float) $l->debit > 0);

        $this->assertSame('2400', $commissionLine->account->code);
        $this->assertEqualsWithDelta(0.0, $ledger->balance('2400', $event->id, 'KES'), 0.01);
    }

    public function test_recognize_revenue_command_only_touches_events_with_balance(): void
    {
        Settings::set('accounting.revenue_recognition', 'accrual');
        [$host, , $event, $order] = $this->fixture();

        // A second event with no sales — command must skip it.
        $empty = Event::factory()->for(User::factory()->host()->create(), 'host')->create();

        $this->artisan('accounting:recognize-revenue')->assertSuccessful();

        $this->assertEqualsWithDelta(420.0, app(LedgerService::class)->balance('4000', $event->id, 'KES'), 0.01);
        $this->assertEqualsWithDelta(0.0, app(LedgerService::class)->balance('4000', $empty->id, 'KES'), 0.01);
    }

    public function test_payout_processing_settle_posts_two_entries(): void
    {
        [$host, , $event, $order] = $this->fixture();
        $ledger = app(LedgerService::class);

        // Push event into the past so the hold period has elapsed.
        $event->update(['starts_at' => now()->subDays(30)]);
        $event->sessions()->update(['starts_at' => now()->subDays(30)]);

        Sanctum::actingAs($host);
        $this->postJson("/api/events/{$event->id}/payouts", ['amount' => 5000])->assertCreated();
        $payout = Payout::latest('id')->first();

        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);
        $this->postJson("/api/payouts/{$payout->id}/pay")->assertOk();
        $this->assertSame('processing', $payout->fresh()->status);

        // In transit: payable down, 1200 up, collections untouched.
        $this->assertEqualsWithDelta(4500.0, $ledger->balance('1100', $event->id, 'KES'), 0.01);
        $this->assertEqualsWithDelta(5000.0, $ledger->balance('1200', $event->id, 'KES'), 0.01);

        // Can't settle twice / can't pay again.
        $this->postJson("/api/payouts/{$payout->id}/pay")->assertUnprocessable();

        $this->postJson("/api/payouts/{$payout->id}/settle")->assertOk();
        $this->assertSame('paid', $payout->fresh()->status);
        $this->assertEqualsWithDelta(0.0, $ledger->balance('1200', $event->id, 'KES'), 0.01);

        // Two ledger entries reference this payout (approve + settle).
        $this->assertSame(2, JournalEntry::where('reference_type', $payout->getMorphClass())
            ->where('reference_id', $payout->id)->count());
    }

    public function test_settings_endpoint_accepts_new_select_options(): void
    {
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        $this->putJson('/api/admin/settings', [
            'vat_inclusive' => 'inclusive',
            'revenue_recognition' => 'accrual',
        ])->assertOk();

        $this->assertSame('inclusive', Settings::get('accounting.vat_inclusive'));
        $this->assertSame('accrual', Settings::get('accounting.revenue_recognition'));

        // Invalid option rejected.
        $this->putJson('/api/admin/settings', ['revenue_recognition' => 'bogus'])
            ->assertUnprocessable();
    }
}
