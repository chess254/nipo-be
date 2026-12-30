<?php

namespace Tests\Feature;

use App\Models\Band;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Order;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CheckInTest extends TestCase
{
    use RefreshDatabase;

    private function makeFixture(int $quantity = 2): array
    {
        $host = User::factory()->host()->create();
        $buyer = User::factory()->create();
        $event = Event::factory()->for($host, 'host')->create(['currency' => 'KES']);
        $tier = $event->tiers()->create(['name' => 'GA', 'price' => 1000, 'perks' => [], 'sort_order' => 0]);

        Sanctum::actingAs($buyer);
        $this->postJson('/api/orders', [
            'event_id' => $event->id, 'tier_id' => $tier->id, 'quantity' => $quantity,
            'provider' => 'mpesa', 'phone' => '+254712345678',
        ])->assertCreated();
        $order = Order::latest('id')->first();
        $this->postJson("/api/orders/{$order->id}/confirm", ['outcome' => 'success'])->assertOk();

        return [$host, $buyer, $event, $order->fresh(), $tier];
    }

    private function ticketsFor(Order $order): Collection
    {
        return Ticket::where('order_id', $order->id)->orderBy('id')->get();
    }

    private function scanAs(User $host, Event $event, string $url, array $payload = [])
    {
        Sanctum::actingAs($host);

        return $this->postJson("/api/events/{$event->id}/{$url}", $payload);
    }

    public function test_paid_order_issues_one_ticket_per_unit(): void
    {
        [, , $event, $order] = $this->makeFixture(3);

        $this->assertSame(3, Ticket::where('order_id', $order->id)->count());
        $this->assertSame(3, Ticket::where('order_id', $order->id)
            ->where('status', Ticket::STATUS_VALID)->count());
    }

    public function test_failed_payment_issues_no_tickets(): void
    {
        $host = User::factory()->host()->create();
        $buyer = User::factory()->create();
        $event = Event::factory()->for($host, 'host')->create();
        $tier = $event->tiers()->create(['name' => 'GA', 'price' => 100, 'perks' => [], 'sort_order' => 0]);

        Sanctum::actingAs($buyer);
        $this->postJson('/api/orders', [
            'event_id' => $event->id, 'tier_id' => $tier->id, 'quantity' => 1,
            'provider' => 'mpesa', 'phone' => '+254700000000',
        ]);
        $order = Order::latest('id')->first();
        $this->postJson("/api/orders/{$order->id}/confirm", ['outcome' => 'failure'])->assertOk();

        $this->assertSame(0, Ticket::where('order_id', $order->id)->count());
    }

    public function test_ticket_scan_admits_and_stamps_first_checkin(): void
    {
        [$host, , $event, $order] = $this->makeFixture(1);
        $ticket = $this->ticketsFor($order)->first();

        $response = $this->scanAs($host, $event, 'checkin', [
            'ticket_code' => $ticket->ticket_code, 'gate' => 'Gate A',
        ]);

        $response->assertOk()
            ->assertJsonPath('check_in.result', 'admitted')
            ->assertJsonPath('check_in.via', 'ticket')
            ->assertJsonPath('check_in.gate', 'Gate A');

        $this->assertNotNull($ticket->fresh()->checked_in_at);
        $this->assertSame(1, CheckIn::where('ticket_id', $ticket->id)
            ->where('result', 'admitted')->count());
    }

    public function test_rapid_rescan_is_rejected_as_duplicate(): void
    {
        [$host, , $event, $order] = $this->makeFixture(1);
        $ticket = $this->ticketsFor($order)->first();

        $this->scanAs($host, $event, 'checkin', ['ticket_code' => $ticket->ticket_code])->assertOk();

        $this->scanAs($host, $event, 'checkin', ['ticket_code' => $ticket->ticket_code])
            ->assertOk()
            ->assertJsonPath('check_in.result', 'rejected')
            ->assertJsonPath('check_in.reject_reason', 'duplicate_scan');

        // Rejected scans are logged too.
        $this->assertSame(1, CheckIn::where('ticket_id', $ticket->id)
            ->where('result', 'rejected')->count());
    }

    public function test_later_scan_counts_as_reentry(): void
    {
        [$host, , $event, $order] = $this->makeFixture(1);
        $ticket = $this->ticketsFor($order)->first();

        $this->scanAs($host, $event, 'checkin', ['ticket_code' => $ticket->ticket_code])->assertOk();

        $this->travel(2)->minutes();

        $this->scanAs($host, $event, 'checkin', ['ticket_code' => $ticket->ticket_code])
            ->assertOk()
            ->assertJsonPath('check_in.result', 'admitted');

        $this->assertSame(2, CheckIn::where('ticket_id', $ticket->id)
            ->where('result', 'admitted')->count());
    }

    public function test_unknown_and_foreign_event_codes_are_rejected(): void
    {
        [$host, , $event, $order] = $this->makeFixture(1);
        [, , $otherEvent] = $this->makeFixture(1);
        $ticket = $this->ticketsFor($order)->first();

        $this->scanAs($host, $event, 'checkin', ['ticket_code' => 'TKT-NOPE12345'])
            ->assertOk()->assertJsonPath('check_in.reject_reason', 'not_found');

        // Ticket from another event scanned at this event's gate.
        $this->scanAs($host, $event, 'checkin', ['ticket_code' => $ticket->ticket_code])
            ->assertOk()->assertJsonPath('check_in.result', 'admitted');

        $otherHost = $otherEvent->host;
        $this->scanAs($otherHost, $otherEvent, 'checkin', ['ticket_code' => $ticket->ticket_code])
            ->assertOk()
            ->assertJsonPath('check_in.reject_reason', 'wrong_event');
    }

    public function test_voided_ticket_is_rejected(): void
    {
        [$host, , $event, $order] = $this->makeFixture(1);
        $ticket = $this->ticketsFor($order)->first();
        $ticket->update(['status' => Ticket::STATUS_VOID]);

        $this->scanAs($host, $event, 'checkin', ['ticket_code' => $ticket->ticket_code])
            ->assertOk()->assertJsonPath('check_in.reject_reason', 'void');
    }

    public function test_attendee_and_unrelated_host_cannot_scan(): void
    {
        [$host, $buyer, $event, $order] = $this->makeFixture(1);
        $ticket = $this->ticketsFor($order)->first();
        $stranger = User::factory()->host()->create();

        Sanctum::actingAs($buyer);
        $this->postJson("/api/events/{$event->id}/checkin", ['ticket_code' => $ticket->ticket_code])
            ->assertForbidden();

        Sanctum::actingAs($stranger);
        $this->postJson("/api/events/{$event->id}/checkin", ['ticket_code' => $ticket->ticket_code])
            ->assertForbidden();
    }

    public function test_band_pool_generation_and_listing(): void
    {
        [$host, , $event] = $this->makeFixture(1);

        $this->scanAs($host, $event, 'bands/generate', [
            'count' => 5, 'color' => 'red',
        ])->assertCreated()->assertJsonPath('created', 5);

        $this->assertSame(5, Band::where('event_id', $event->id)
            ->where('status', Band::STATUS_UNASSIGNED)->count());
        $this->assertSame('red', Band::where('event_id', $event->id)->first()->color);
        $this->assertStringStartsWith('NIPB-', Band::first()->code);
    }

    public function test_band_lifecycle_bind_scan_deactivate(): void
    {
        [$host, , $event, $order] = $this->makeFixture(1);
        $ticket = $this->ticketsFor($order)->first();

        // Admit via ticket first.
        $this->scanAs($host, $event, 'checkin', ['ticket_code' => $ticket->ticket_code])->assertOk();

        // Generate + bind a band.
        $this->scanAs($host, $event, 'bands/generate', ['count' => 1])->assertCreated();
        $band = Band::firstOrFail();

        $this->scanAs($host, $event, 'tickets/band', ['ticket_code' => $ticket->ticket_code, 'band_code' => $band->code])
            ->assertCreated()
            ->assertJsonPath('band.status', 'active')
            ->assertJsonPath('band.ticket_code', $ticket->ticket_code);

        // Re-entry via band works.
        $this->travel(2)->minutes();
        $this->scanAs($host, $event, 'checkin/band', ['band_code' => $band->code])
            ->assertOk()
            ->assertJsonPath('check_in.result', 'admitted')
            ->assertJsonPath('check_in.via', 'band');

        // Deactivate → re-entry now rejected.
        $this->scanAs($host, $event, "bands/{$band->id}/deactivate")->assertOk();
        $this->travel(2)->minutes();
        $this->scanAs($host, $event, 'checkin/band', ['band_code' => $band->code])
            ->assertOk()
            ->assertJsonPath('check_in.reject_reason', 'band_inactive');
    }

    public function test_unassigned_and_foreign_bands_are_rejected(): void
    {
        [$host, , $event, $order] = $this->makeFixture(1);
        [, , $otherEvent] = $this->makeFixture(1);
        $ticket = $this->ticketsFor($order)->first();

        $this->scanAs($host, $event, 'bands/generate', ['count' => 1])->assertCreated();
        $band = Band::firstOrFail();

        // Unassigned band can't get anyone in.
        $this->scanAs($host, $event, 'checkin/band', ['band_code' => $band->code])
            ->assertOk()->assertJsonPath('check_in.reject_reason', 'band_unassigned');

        // Bind it, then try scanning it at a different event.
        $this->scanAs($host, $event, 'checkin', ['ticket_code' => $ticket->ticket_code])->assertOk();
        $this->scanAs($host, $event, 'tickets/band', ['ticket_code' => $ticket->ticket_code, 'band_code' => $band->code])->assertCreated();

        $otherHost = $otherEvent->host;
        $this->scanAs($otherHost, $otherEvent, 'checkin/band', ['band_code' => $band->code])
            ->assertOk()->assertJsonPath('check_in.reject_reason', 'not_found');
    }

    public function test_bound_band_cannot_be_rebound(): void
    {
        [$host, , $event, $order] = $this->makeFixture(2);
        $tickets = $this->ticketsFor($order);

        $this->scanAs($host, $event, 'bands/generate', ['count' => 1])->assertCreated();
        $band = Band::firstOrFail();

        $this->scanAs($host, $event, 'checkin', ['ticket_code' => $tickets[0]->ticket_code])->assertOk();
        $this->scanAs($host, $event, 'tickets/band', ['ticket_code' => $tickets[0]->ticket_code, 'band_code' => $band->code])->assertCreated();

        // Second bind attempt on the same band → 422.
        $this->scanAs($host, $event, 'checkin', ['ticket_code' => $tickets[1]->ticket_code])->assertOk();
        $this->scanAs($host, $event, 'tickets/band', ['ticket_code' => $tickets[1]->ticket_code, 'band_code' => $band->code])
            ->assertUnprocessable();
    }

    public function test_full_refund_voids_tickets_and_bands(): void
    {
        [$host, , $event, $order] = $this->makeFixture(1);
        $ticket = $this->ticketsFor($order)->first();

        $this->scanAs($host, $event, 'checkin', ['ticket_code' => $ticket->ticket_code])->assertOk();
        $this->scanAs($host, $event, 'bands/generate', ['count' => 1])->assertCreated();
        $band = Band::firstOrFail();
        $this->scanAs($host, $event, 'tickets/band', ['ticket_code' => $ticket->ticket_code, 'band_code' => $band->code])->assertCreated();

        // Host refunds the order fully.
        Sanctum::actingAs($host);
        $this->postJson("/api/orders/{$order->id}/refund", [
            'amount' => (float) $order->total, 'reason' => 'event cancelled',
        ])->assertOk();

        $this->assertSame(Ticket::STATUS_VOID, $ticket->fresh()->status);
        $this->assertSame(Band::STATUS_VOID, $band->fresh()->status);

        // Neither credential gets anyone back in.
        $this->scanAs($host, $event, 'checkin', ['ticket_code' => $ticket->ticket_code])
            ->assertOk()->assertJsonPath('check_in.reject_reason', 'void');
        $this->travel(2)->minutes();
        $this->scanAs($host, $event, 'checkin/band', ['band_code' => $band->code])
            ->assertOk()->assertJsonPath('check_in.reject_reason', 'band_inactive');
    }

    public function test_attendance_report_counts_unique_attendees_and_reentries(): void
    {
        [$host, , $event, $order] = $this->makeFixture(2);
        $tickets = $this->ticketsFor($order);

        // Ticket 1: in, out, back in. Ticket 2: in once.
        $this->scanAs($host, $event, 'checkin', ['ticket_code' => $tickets[0]->ticket_code])->assertOk();
        $this->travel(2)->minutes();
        $this->scanAs($host, $event, 'checkin', ['ticket_code' => $tickets[0]->ticket_code])->assertOk();
        $this->scanAs($host, $event, 'checkin', ['ticket_code' => $tickets[1]->ticket_code])->assertOk();

        Sanctum::actingAs($host);
        $response = $this->getJson("/api/events/{$event->id}/attendance")->assertOk();

        $response->assertJsonPath('attendance.tickets_issued', 2)
            ->assertJsonPath('attendance.unique_attendees', 2)
            ->assertJsonPath('attendance.admitted_scans', 3)
            ->assertJsonPath('attendance.re_entries', 1)
            ->assertJsonPath('attendance.rejected_scans', 0);
    }

    public function test_order_tickets_endpoint_returns_qr_per_ticket(): void
    {
        [$host, $buyer, $event, $order] = $this->makeFixture(2);

        Sanctum::actingAs($buyer);
        $response = $this->getJson("/api/events/{$event->id}/tickets/{$order->id}/list")->assertOk();

        $this->assertCount(2, $response->json('data'));
        $this->assertStringStartsWith('data:image/svg+xml', $response->json('data.0.qr'));
        $this->assertNotSame(
            $response->json('data.0.ticket_code'),
            $response->json('data.1.ticket_code')
        );

        // Another attendee can't list someone else's tickets.
        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/events/{$event->id}/tickets/{$order->id}/list")->assertForbidden();
    }

    public function test_band_generate_rejects_foreign_session(): void
    {
        [$host, , $event] = $this->makeFixture(1);
        $otherEvent = Event::factory()->for(User::factory()->host()->create(), 'host')->create();
        $foreignSession = $otherEvent->sessions()->create([
            'label' => 'Day 1', 'starts_at' => now(), 'ends_at' => now()->addHours(5), 'sort_order' => 0,
        ]);

        $this->scanAs($host, $event, 'bands/generate', [
            'count' => 1, 'session_id' => $foreignSession->id,
        ])->assertUnprocessable();
    }
}
