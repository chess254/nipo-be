<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Mail\OrderReceipt;
use App\Models\Event;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\Payout;
use App\Models\Refund;
use App\Models\User;
use App\Services\LedgerService;
use App\Services\PayoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LedgerHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function paidOrder(Event $event, $tier, User $buyer, int $quantity = 1): Order
    {
        Sanctum::actingAs($buyer);
        $this->postJson('/api/orders', [
            'event_id' => $event->id, 'tier_id' => $tier->id, 'quantity' => $quantity,
            'provider' => 'mpesa', 'phone' => '+254712345678',
        ])->assertCreated();
        $order = Order::latest('id')->first();
        $this->postJson("/api/orders/{$order->id}/confirm", ['outcome' => 'success'])->assertOk();

        return $order->fresh();
    }

    private function makeFixture(): array
    {
        $host = User::factory()->host()->create();
        $buyer = User::factory()->create();
        $event = Event::factory()->for($host, 'host')->create(['currency' => 'KES']);
        $tier = $event->tiers()->create(['name' => 'GA', 'price' => 10000, 'perks' => [], 'sort_order' => 0]);

        return [$host, $buyer, $event, $tier];
    }

    public function test_sale_entry_cannot_be_double_posted(): void
    {
        [$host, $buyer, $event, $tier] = $this->makeFixture();
        $order = $this->paidOrder($event, $tier, $buyer);

        // Second post against the same order+type is rejected.
        try {
            app(LedgerService::class)->recordSale($order->fresh('event'), $buyer);
            $this->fail('Expected double-post to be rejected');
        } catch (ApiException $e) {
            $this->assertStringContainsString('already posted', $e->getMessage());
        }

        $this->assertSame(1, JournalEntry::where('type', 'sale')->count());
    }

    public function test_posted_entries_and_lines_are_immutable(): void
    {
        [$host, $buyer, $event, $tier] = $this->makeFixture();
        $order = $this->paidOrder($event, $tier, $buyer);
        $entry = JournalEntry::where('type', 'sale')->firstOrFail();
        $line = $entry->lines->first();

        $this->expectException(\LogicException::class);
        $line->update(['memo' => 'tampered']);
    }

    public function test_reverse_creates_mirror_entry_and_voids_original(): void
    {
        [$host, $buyer, $event, $tier] = $this->makeFixture();
        $order = $this->paidOrder($event, $tier, $buyer);
        $entry = JournalEntry::where('type', 'sale')->firstOrFail();
        $debitsBefore = $entry->lines->sum('debit');

        $admin = User::factory()->admin()->create();
        $reversal = app(LedgerService::class)->reverse($entry->fresh(), $admin, 'test reversal');

        $this->assertSame('reversal', $reversal->type);
        // Mirror entry has swapped sides
        $this->assertEqualsWithDelta(
            (float) $entry->lines->sum('debit'),
            (float) $reversal->lines->sum('credit'),
            0.01
        );
        // Original + reversal net to zero on the collections account
        $this->assertEqualsWithDelta(0.0, app(LedgerService::class)->balance('1000', $event->id, 'KES'), 0.01);
    }

    public function test_period_lock_rejects_backdated_entries(): void
    {
        config(['accounting.locked_through' => '2020-01-31']);
        [$host, $buyer, $event, $tier] = $this->makeFixture();
        $order = $this->paidOrder($event, $tier, $buyer);

        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        $this->postJson('/api/admin/journal-entries', [
            'entry_date' => '2020-01-15',
            'memo' => 'Backdated adjustment',
            'lines' => [
                ['account_code' => '1000', 'side' => 'debit', 'amount' => 100],
                ['account_code' => '2000', 'side' => 'credit', 'amount' => 100],
            ],
        ])->assertUnprocessable();

        // Current-period entry still works
        $this->postJson('/api/admin/journal-entries', [
            'memo' => 'Current adjustment',
            'lines' => [
                ['account_code' => '1000', 'side' => 'debit', 'amount' => 100],
                ['account_code' => '2000', 'side' => 'credit', 'amount' => 100],
            ],
        ])->assertCreated();
    }

    public function test_reports_group_by_currency(): void
    {
        $host = User::factory()->host()->create();
        $buyer = User::factory()->create();
        $kes = Event::factory()->for($host, 'host')->create(['currency' => 'KES']);
        $usd = Event::factory()->for($host, 'host')->create(['currency' => 'USD']);
        $kesTier = $kes->tiers()->create(['name' => 'GA', 'price' => 1000, 'perks' => [], 'sort_order' => 0]);
        $usdTier = $usd->tiers()->create(['name' => 'GA', 'price' => 50, 'perks' => [], 'sort_order' => 0]);

        $this->paidOrder($kes, $kesTier, $buyer);
        $this->paidOrder($usd, $usdTier, $buyer);

        Sanctum::actingAs(User::factory()->admin()->create());
        $res = $this->getJson('/api/admin/reports/trial-balance/by-currency')->assertOk();
        $this->assertArrayHasKey('KES', $res->json('data'));
        $this->assertArrayHasKey('USD', $res->json('data'));

        $pl = $this->getJson('/api/admin/reports/income-statement/by-currency')->assertOk();
        $this->assertArrayHasKey('KES', $pl->json('data'));
        $this->assertArrayHasKey('USD', $pl->json('data'));
    }

    public function test_ledger_entries_filter_by_type_and_session(): void
    {
        [$host, $buyer, $event, $tier] = $this->makeFixture();
        $order = $this->paidOrder($event, $tier, $buyer);

        Sanctum::actingAs($host);
        $res = $this->getJson("/api/events/{$event->id}/ledger?type=sale")->assertOk();
        $this->assertCount(1, $res->json('data'));
        $this->assertSame('sale', $res->json('data.0.type'));
        $this->assertSame($order->session_id, $res->json('data.0.lines.0.session_id'));

        $this->getJson("/api/events/{$event->id}/ledger?type=payout")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_partial_refunds_accumulate(): void
    {
        Mail::fake();
        [$host, $buyer, $event, $tier] = $this->makeFixture();
        $order = $this->paidOrder($event, $tier, $buyer); // total 10000

        Sanctum::actingAs($host);
        $this->postJson("/api/orders/{$order->id}/refund", ['amount' => 4000, 'reason' => 'partial'])
            ->assertOk()
            ->assertJsonPath('order.status', 'paid')
            ->assertJsonPath('order.refunded_amount', 4000);

        $this->postJson("/api/orders/{$order->id}/refund", ['amount' => 6000])
            ->assertOk()
            ->assertJsonPath('order.status', 'refunded');

        $this->assertSame(2, Refund::count());
        $this->assertSame(2, JournalEntry::where('type', 'refund')->count());

        // Over-refunding is rejected
        $this->postJson("/api/orders/{$order->id}/refund", ['amount' => 100])
            ->assertUnprocessable();
    }

    public function test_chargeback_is_admin_only(): void
    {
        [$host, $buyer, $event, $tier] = $this->makeFixture();
        $order = $this->paidOrder($event, $tier, $buyer);

        Sanctum::actingAs($host);
        $this->postJson("/api/orders/{$order->id}/chargeback")->assertForbidden();

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->postJson("/api/orders/{$order->id}/chargeback", ['reason' => 'fraud'])
            ->assertOk()
            ->assertJsonPath('order.status', 'refunded');

        $this->assertSame(Refund::KIND_CHARGEBACK, Refund::first()->kind);
        $this->assertSame(1, JournalEntry::where('type', 'chargeback')->count());
    }

    public function test_payout_destination_and_hold_period(): void
    {
        [$host, $buyer, $event, $tier] = $this->makeFixture();
        $this->paidOrder($event, $tier, $buyer);

        Sanctum::actingAs($host);
        $res = $this->postJson("/api/events/{$event->id}/payouts", [
            'amount' => 5000,
            'destination' => ' till 123456 ',
        ])->assertCreated();

        $payout = Payout::latest('id')->first();
        $this->assertSame('till 123456', $payout->destination);
        $this->assertNotNull($payout->settle_after);
        $res->assertJsonPath('data.destination', 'till 123456');
        $res->assertJsonPath('data.settle_after', $payout->settle_after->toIso8601String());
    }

    public function test_auto_settle_pays_due_balances(): void
    {
        Mail::fake();
        [$host, $buyer, $event, $tier] = $this->makeFixture();
        $this->paidOrder($event, $tier, $buyer);

        // Event in the past + zero hold → immediately settleable
        $event->update(['starts_at' => now()->subDays(30)]);
        $event->sessions()->update(['starts_at' => now()->subDays(30)]);
        config(['accounting.payout_hold_days' => 0]);

        $settled = app(PayoutService::class)->settleDue();
        $this->assertSame(1, $settled);

        $payout = Payout::latest('id')->first();
        $this->assertSame('paid', $payout->status);
        $this->assertNotNull($payout->journal_entry_id);
        $this->assertSame('Auto-settled', $payout->note);
    }

    public function test_credit_note_and_invoice_number(): void
    {
        [$host, $buyer, $event, $tier] = $this->makeFixture();
        $order = $this->paidOrder($event, $tier, $buyer);
        $this->assertNotNull($order->fresh()->invoice_number);
        $this->assertStringStartsWith('INV-', $order->invoice_number);

        Sanctum::actingAs($host);
        $this->postJson("/api/orders/{$order->id}/refund")->assertOk();

        $res = $this->get("/api/orders/{$order->id}/credit-note")->assertOk();
        $this->assertStringContainsString('Credit note', $res->getContent());
    }

    public function test_statement_accepts_date_range(): void
    {
        [$host, $buyer, $event, $tier] = $this->makeFixture();
        $this->paidOrder($event, $tier, $buyer);

        Sanctum::actingAs($host);
        $res = $this->get("/api/events/{$event->id}/statement?from=2020-01-01&to=2020-12-31");
        $res->assertOk();
        $this->assertStringContainsString('Period:', $res->getContent());
    }

    public function test_aged_payables_report(): void
    {
        [$host, $buyer, $event, $tier] = $this->makeFixture();
        $this->paidOrder($event, $tier, $buyer);

        Sanctum::actingAs(User::factory()->admin()->create());
        $res = $this->getJson('/api/admin/reports/aged-payables')->assertOk();
        $this->assertArrayHasKey('pending_payouts', $res->json());
        $this->assertArrayHasKey('unpaid_event_balances', $res->json());
        $this->assertCount(1, $res->json('unpaid_event_balances'));
        $this->assertEqualsWithDelta(9500.0, $res->json('unpaid_event_balances.0.payable'), 0.01);
    }

    public function test_trial_balance_csv_export(): void
    {
        [$host, $buyer, $event, $tier] = $this->makeFixture();
        $this->paidOrder($event, $tier, $buyer);

        Sanctum::actingAs(User::factory()->admin()->create());
        $res = $this->get('/api/admin/reports/trial-balance.csv');
        $res->assertOk();
        $content = $res->streamedContent();
        $this->assertStringContainsString('code,account,type', $content);
        $this->assertStringContainsString('Commission Revenue', $content);
    }

    public function test_receipt_email_sent_on_payment(): void
    {
        Mail::fake();
        [$host, $buyer, $event, $tier] = $this->makeFixture();
        $buyer->update(['email' => 'fan@example.com']);
        $this->paidOrder($event, $tier, $buyer);

        Mail::assertSent(OrderReceipt::class);
    }

    public function test_gross_sales_in_accounts_endpoint(): void
    {
        [$host, $buyer, $event, $tier] = $this->makeFixture();
        $this->paidOrder($event, $tier, $buyer);
        $this->paidOrder($event, $tier, $buyer, 2);

        Sanctum::actingAs($host);
        $res = $this->getJson("/api/events/{$event->id}/accounts")->assertOk();
        $this->assertEqualsWithDelta(30000.0, $res->json('gross_sales'), 0.01);
        $this->assertEqualsWithDelta(30000.0, $res->json('net_sales'), 0.01);
    }

    public function test_admin_can_update_accounting_settings(): void
    {
        $admin = User::factory()->admin()->create();
        $host = User::factory()->host()->create();

        Sanctum::actingAs($admin);
        $res = $this->getJson('/api/admin/settings')->assertOk();
        $this->assertNotEmpty($res->json('data'));

        $this->putJson('/api/admin/settings', [
            'commission_percent' => 7.5,
            'payout_hold_days' => 14,
            'company_kra_pin' => 'P051234567X',
        ])->assertOk();

        // New sales use the updated commission
        [, $buyer, $event, $tier] = $this->makeFixture();
        $this->paidOrder($event, $tier, $buyer); // 10000 @ 7.5% = 750 commission

        $entry = JournalEntry::where('type', 'sale')->firstOrFail();
        $commissionLine = $entry->lines->first(
            fn ($l) => $l->account?->code === '4000'
        );
        // 750 commission − 16% VAT (120) = 630 net
        $this->assertEqualsWithDelta(630.0, (float) $commissionLine->credit, 0.01);

        // Non-admin cannot read or write settings
        Sanctum::actingAs($host);
        $this->getJson('/api/admin/settings')->assertForbidden();
        $this->putJson('/api/admin/settings', ['commission_percent' => 99])
            ->assertForbidden();
    }

    public function test_session_scoped_ledger_lines(): void
    {
        [$host, $buyer, $event, $tier] = $this->makeFixture();
        // Give the tier an explicit session
        $session = $event->sessions()->create([
            'label' => 'Day 2', 'starts_at' => now()->addDays(2), 'sort_order' => 1,
        ]);
        $tier->update(['session_id' => $session->id]);

        $order = $this->paidOrder($event, $tier, $buyer);

        $entry = JournalEntry::where('type', 'sale')->firstOrFail();
        $this->assertTrue($entry->lines->every(fn ($l) => $l->session_id === $session->id));

        Sanctum::actingAs($host);
        $this->getJson("/api/events/{$event->id}/ledger?session_id={$session->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->getJson("/api/events/{$event->id}/ledger?session_id=999999")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }
}
