<?php

namespace Tests\Feature;

use App\Enums\JournalEntryStatus;
use App\Models\Event;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Order;
use App\Models\Payout;
use App\Models\User;
use App\Services\LedgerService;
use App\Support\ChartOfAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LedgerApiTest extends TestCase
{
    use RefreshDatabase;

    private function createEventWithTier(User $host, int $price = 12000): array
    {
        $event = Event::factory()->for($host, 'host')->create(['currency' => 'KES']);
        $tier = $event->tiers()->create(['name' => 'GA', 'price' => $price, 'perks' => [], 'sort_order' => 0]);

        return [$event, $tier];
    }

    /** Creates a paid order through the real API flow (pending → confirm). */
    private function paidOrder(Event $event, $tier, User $buyer, int $quantity = 2): Order
    {
        Sanctum::actingAs($buyer);
        $this->postJson('/api/orders', [
            'event_id' => $event->id,
            'tier_id' => $tier->id,
            'quantity' => $quantity,
            'provider' => 'mpesa',
            'phone' => '+254712345678',
        ])->assertCreated();

        $order = Order::latest('id')->first();
        $this->postJson("/api/orders/{$order->id}/confirm", ['outcome' => 'success'])->assertOk();

        return $order->fresh();
    }

    private function lineFor(JournalEntry $entry, string $code): ?JournalLine
    {
        return $entry->lines->first(fn ($l) => $l->account?->code === $code);
    }

    public function test_paid_order_posts_balanced_sale_entry(): void
    {
        $host = User::factory()->host()->create();
        $buyer = User::factory()->create();
        [$event, $tier] = $this->createEventWithTier($host);
        $order = $this->paidOrder($event, $tier, $buyer); // 2 × 12000 = 24000, 5% = 1200

        $entry = JournalEntry::where('reference_id', $order->id)->where('reference_type', $order->getMorphClass())->first();
        $this->assertNotNull($entry);
        $this->assertSame(JournalEntryStatus::Posted, $entry->status);
        $this->assertSame($event->id, $entry->event_id);

        $totalDebit = $entry->lines->sum(fn ($l) => (float) $l->debit);
        $totalCredit = $entry->lines->sum(fn ($l) => (float) $l->credit);
        $this->assertEqualsWithDelta($totalDebit, $totalCredit, 0.001);
        // 24000 gross − 1.5% processor fee (360) = 23640 net collections
        $this->assertEquals(23640.0, (float) $this->lineFor($entry, '1000')->debit);
        $this->assertEquals(360.0, (float) $this->lineFor($entry, '5000')->debit);
        $this->assertEquals(22800.0, (float) $this->lineFor($entry, '1100')->credit);
        // Commission 1200 − 16% VAT (192) = 1008 net revenue
        $this->assertEquals(1008.0, (float) $this->lineFor($entry, '4000')->credit);
        $this->assertEquals(192.0, (float) $this->lineFor($entry, '2300')->credit);
        $this->assertSame('sale', $entry->type);
    }

    public function test_failed_payment_posts_no_entry(): void
    {
        $host = User::factory()->host()->create();
        $buyer = User::factory()->create();
        [$event, $tier] = $this->createEventWithTier($host);

        Sanctum::actingAs($buyer);
        $this->postJson('/api/orders', [
            'event_id' => $event->id, 'tier_id' => $tier->id, 'quantity' => 1,
            'provider' => 'mpesa', 'phone' => '+254712345678',
        ])->assertCreated();
        $order = Order::latest('id')->first();
        $this->postJson("/api/orders/{$order->id}/confirm", ['outcome' => 'failure'])->assertOk();

        $this->assertSame(0, JournalEntry::count());
    }

    public function test_refund_reverses_sale_and_requires_host_or_admin(): void
    {
        $host = User::factory()->host()->create();
        $buyer = User::factory()->create();
        $other = User::factory()->host()->create();
        [$event, $tier] = $this->createEventWithTier($host);
        $order = $this->paidOrder($event, $tier, $buyer);

        // Another host cannot refund
        Sanctum::actingAs($other);
        $this->postJson("/api/orders/{$order->id}/refund")->assertForbidden();

        // Owner host can
        Sanctum::actingAs($host);
        $this->postJson("/api/orders/{$order->id}/refund")
            ->assertOk()
            ->assertJsonPath('order.status', 'refunded');

        $this->assertNotNull($order->fresh()->refunded_at);

        $refund = JournalEntry::where('memo', 'like', "Refund {$order->order_code}%")->first();
        $this->assertNotNull($refund);
        $this->assertEquals(24000.0, (float) $this->lineFor($refund, '1000')->credit);
        $this->assertEquals(22800.0, (float) $this->lineFor($refund, '1100')->debit);
        $this->assertEquals(1008.0, (float) $this->lineFor($refund, '4000')->debit);
        $this->assertEquals(192.0, (float) $this->lineFor($refund, '2300')->debit);
        $this->assertSame('refund', $refund->type);
    }

    public function test_expense_reduces_host_payable(): void
    {
        $host = User::factory()->host()->create();
        $buyer = User::factory()->create();
        [$event, $tier] = $this->createEventWithTier($host);
        $this->paidOrder($event, $tier, $buyer); // payable = 22800

        Sanctum::actingAs($host);
        $this->postJson("/api/events/{$event->id}/expenses", [
            'amount' => 5000,
            'description' => 'Venue deposit',
        ])->assertCreated();

        $ledger = app(LedgerService::class);
        $this->assertEqualsWithDelta(17800.0, $ledger->balance('1100', $event->id, 'KES'), 0.01);
        // Expense account carries a credit balance = amount recovered
        $this->assertEqualsWithDelta(-5000.0, $ledger->balance('5200', $event->id, 'KES'), 0.01);
    }

    public function test_payout_lifecycle(): void
    {
        $host = User::factory()->host()->create();
        $admin = User::factory()->admin()->create();
        $buyer = User::factory()->create();
        [$event, $tier] = $this->createEventWithTier($host);
        $this->paidOrder($event, $tier, $buyer); // payable = 22800

        // Over-balance request rejected
        Sanctum::actingAs($host);
        $this->postJson("/api/events/{$event->id}/payouts", ['amount' => 999999])
            ->assertUnprocessable();

        $this->postJson("/api/events/{$event->id}/payouts", ['amount' => 10000])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending');
        $payout = Payout::latest('id')->first();
        $this->assertNotNull($payout->settle_after);

        // Host cannot pay out — admin only
        $this->postJson("/api/payouts/{$payout->id}/pay")->assertForbidden();

        Sanctum::actingAs($admin);
        // Settlement hold period blocks early payout
        $this->postJson("/api/payouts/{$payout->id}/pay")->assertUnprocessable();
        $payout->update(['settle_after' => now()->subDay()]);

        $this->postJson("/api/payouts/{$payout->id}/pay")
            ->assertOk()
            ->assertJsonPath('data.status', 'processing');

        // Payable is already reduced; funds sit in transit (1200).
        $ledger = app(LedgerService::class);
        $this->assertEqualsWithDelta(12800.0, $ledger->balance('1100', $event->id, 'KES'), 0.01);
        $this->assertEqualsWithDelta(10000.0, $ledger->balance('1200', $event->id, 'KES'), 0.01);
        $this->assertNotNull($payout->fresh()->journal_entry_id);

        // Settlement clears transit into collections and marks paid.
        $this->postJson("/api/payouts/{$payout->id}/settle")
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');
        $this->assertEqualsWithDelta(0.0, $ledger->balance('1200', $event->id, 'KES'), 0.01);
        $this->assertNotNull($payout->fresh()->paid_at);
    }

    public function test_trial_balance_and_income_statement(): void
    {
        $host = User::factory()->host()->create();
        $buyer = User::factory()->create();
        [$event, $tier] = $this->createEventWithTier($host);
        $this->paidOrder($event, $tier, $buyer);

        Sanctum::actingAs($host);
        $this->getJson("/api/events/{$event->id}/reports/trial-balance")
            ->assertOk()
            ->assertJsonStructure(['data', 'currency']);

        $pl = $this->getJson("/api/events/{$event->id}/reports/income-statement")->assertOk();
        // Revenue = commission net of VAT (1200 − 192) = 1008;
        // expenses = processor fee 360 → net 648
        $this->assertEqualsWithDelta(1008.0, $pl->json('revenue_total'), 0.01);
        $this->assertEqualsWithDelta(360.0, $pl->json('expense_total'), 0.01);
        $this->assertEqualsWithDelta(648.0, $pl->json('net'), 0.01);
    }

    public function test_accounts_endpoints_require_host_or_admin(): void
    {
        $host = User::factory()->host()->create();
        $other = User::factory()->host()->create();
        $attendee = User::factory()->create();
        [$event] = $this->createEventWithTier($host);

        $this->getJson("/api/events/{$event->id}/accounts")->assertUnauthorized();

        Sanctum::actingAs($attendee);
        $this->getJson("/api/events/{$event->id}/accounts")->assertForbidden();

        Sanctum::actingAs($other);
        $this->getJson("/api/events/{$event->id}/accounts")->assertForbidden();

        Sanctum::actingAs($host);
        $this->getJson("/api/events/{$event->id}/accounts")->assertOk();
        $this->getJson("/api/events/{$event->id}/ledger")->assertOk();
    }

    public function test_receipt_html_and_pdf(): void
    {
        $host = User::factory()->host()->create();
        $buyer = User::factory()->create();
        $stranger = User::factory()->create();
        [$event, $tier] = $this->createEventWithTier($host);
        $order = $this->paidOrder($event, $tier, $buyer);

        Sanctum::actingAs($stranger);
        $this->get("/api/orders/{$order->id}/receipt")->assertForbidden();

        Sanctum::actingAs($buyer);
        $res = $this->get("/api/orders/{$order->id}/receipt")->assertOk();
        $this->assertStringContainsString($order->order_code, $res->getContent());

        $pdf = $this->get("/api/orders/{$order->id}/receipt?format=pdf");
        $this->assertEquals('application/pdf', $pdf->headers->get('content-type'));
    }

    public function test_admin_manual_journal_entry_must_balance(): void
    {
        $admin = User::factory()->admin()->create();
        ChartOfAccounts::ensureSeeded();

        Sanctum::actingAs($admin);

        $this->postJson('/api/admin/journal-entries', [
            'memo' => 'Unbalanced adjustment',
            'lines' => [
                ['account_code' => '1000', 'side' => 'debit', 'amount' => 100],
                ['account_code' => '2000', 'side' => 'credit', 'amount' => 50],
            ],
        ])->assertUnprocessable();

        $this->postJson('/api/admin/journal-entries', [
            'memo' => 'Owner capital injection',
            'lines' => [
                ['account_code' => '1000', 'side' => 'debit', 'amount' => 100000],
                ['account_code' => '2000', 'side' => 'credit', 'amount' => 100000],
            ],
        ])->assertCreated();
    }

    public function test_admin_reports_platform_wide(): void
    {
        $admin = User::factory()->admin()->create();
        $host = User::factory()->host()->create();
        $buyer = User::factory()->create();
        [$event, $tier] = $this->createEventWithTier($host);
        $this->paidOrder($event, $tier, $buyer);

        Sanctum::actingAs($admin);
        $this->getJson('/api/admin/reports/trial-balance')->assertOk();
        $this->getJson('/api/admin/reports/income-statement')->assertOk();
        $this->getJson('/api/payouts')->assertOk();
    }
}
