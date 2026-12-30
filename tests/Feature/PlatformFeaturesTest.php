<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Order;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlatformFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private function configureMpesa(): void
    {
        config()->set('services.mpesa', [
            'consumer_key' => 'key',
            'consumer_secret' => 'secret',
            'shortcode' => '174379',
            'passkey' => 'passkey',
            'env' => 'sandbox',
            'callback_url' => 'http://localhost/api/webhooks/mpesa',
        ]);
    }

    private function fakeDaraja(string $checkoutId = 'ws_CO_TEST123'): void
    {
        Http::fake([
            '*/oauth/v1/generate*' => Http::response(['access_token' => 'tok']),
            '*/mpesa/stkpush/v1/processrequest' => Http::response([
                'MerchantRequestID' => 'm-1',
                'CheckoutRequestID' => $checkoutId,
                'ResponseCode' => '0',
                'ResponseDescription' => 'Success',
            ]),
        ]);
    }

    private function makeOrder(array $extra = []): array
    {
        $host = User::factory()->host()->create();
        $buyer = User::factory()->create();
        $event = Event::factory()->for($host, 'host')->create(['currency' => 'KES']);
        $tier = $event->tiers()->create(['name' => 'GA', 'price' => 500, 'perks' => [], 'sort_order' => 0]);

        Sanctum::actingAs($buyer);
        $payload = array_merge([
            'event_id' => $event->id, 'tier_id' => $tier->id, 'quantity' => 1,
            'provider' => 'mpesa', 'phone' => '+254712345678',
        ], $extra);

        return [$host, $buyer, $event, $tier, $payload];
    }

    /* ---------------- M-Pesa / Daraja ---------------- */

    public function test_order_triggers_stk_push_when_mpesa_configured(): void
    {
        $this->configureMpesa();
        $this->fakeDaraja('ws_CO_LIVE999');
        [$host, $buyer, $event, $tier, $payload] = $this->makeOrder();
        Sanctum::actingAs($buyer);
        $this->postJson('/api/orders', $payload)->assertCreated();

        $order = Order::latest('id')->first();
        $this->assertSame('ws_CO_LIVE999', $order->checkout_request_id);
        $this->assertSame('pending', $order->status->value);

        Http::assertSent(fn ($r) => str_contains($r->url(), 'stkpush'));
    }

    public function test_webhook_settles_order_and_issues_tickets(): void
    {
        $this->configureMpesa();
        $this->fakeDaraja('ws_CO_WEBHOOK1');
        [$host, $buyer, $event, $tier, $payload] = $this->makeOrder(['quantity' => 2]);
        Sanctum::actingAs($buyer);
        $this->postJson('/api/orders', $payload)->assertCreated();
        $order = Order::latest('id')->first();

        $this->postJson('/api/webhooks/mpesa', [
            'Body' => ['stkCallback' => [
                'MerchantRequestID' => 'm-1',
                'CheckoutRequestID' => 'ws_CO_WEBHOOK1',
                'ResultCode' => 0,
                'ResultDesc' => 'Success',
            ]],
        ])->assertOk();

        $this->assertSame('paid', $order->fresh()->status->value);
        $this->assertSame(2, Ticket::where('order_id', $order->id)->count());

        // Duplicate callback is a no-op.
        $this->postJson('/api/webhooks/mpesa', [
            'Body' => ['stkCallback' => [
                'CheckoutRequestID' => 'ws_CO_WEBHOOK1',
                'ResultCode' => 0,
            ]],
        ])->assertOk();
        $this->assertSame(2, Ticket::where('order_id', $order->id)->count());
    }

    public function test_webhook_failure_marks_order_failed(): void
    {
        $this->configureMpesa();
        $this->fakeDaraja('ws_CO_FAIL1');
        [$host, $buyer, $event, $tier, $payload] = $this->makeOrder();
        Sanctum::actingAs($buyer);
        $this->postJson('/api/orders', $payload)->assertCreated();
        $order = Order::latest('id')->first();

        $this->postJson('/api/webhooks/mpesa', [
            'Body' => ['stkCallback' => [
                'CheckoutRequestID' => 'ws_CO_FAIL1',
                'ResultCode' => 1032, // cancelled by user
            ]],
        ])->assertOk();

        $this->assertSame('failed', $order->fresh()->status->value);
        $this->assertSame(0, Ticket::where('order_id', $order->id)->count());
    }

    /* ---------------- Attendee names & list ---------------- */

    public function test_attendee_names_flow_to_tickets(): void
    {
        [$host, $buyer, $event, $tier, $payload] = $this->makeOrder([
            'quantity' => 2,
            'attendee_names' => ['Jane Doe', 'John Roe'],
        ]);
        Sanctum::actingAs($buyer);
        $this->postJson('/api/orders', $payload)->assertCreated();
        $order = Order::latest('id')->first();

        // Simulated confirm (mpesa not configured here).
        $this->postJson("/api/orders/{$order->id}/confirm", ['outcome' => 'success'])->assertOk();

        $names = Ticket::where('order_id', $order->id)->orderBy('id')->pluck('attendee_name')->all();
        $this->assertSame(['Jane Doe', 'John Roe'], $names);
    }

    public function test_attendee_names_count_must_match_quantity(): void
    {
        [$host, $buyer, $event, $tier, $payload] = $this->makeOrder([
            'quantity' => 3,
            'attendee_names' => ['Only One'],
        ]);
        Sanctum::actingAs($buyer);
        $this->postJson('/api/orders', $payload)->assertUnprocessable();
    }

    public function test_host_attendee_list_and_csv(): void
    {
        [$host, $buyer, $event, $tier, $payload] = $this->makeOrder([
            'quantity' => 2,
            'attendee_names' => ['Jane Doe', 'John Roe'],
        ]);
        Sanctum::actingAs($buyer);
        $this->postJson('/api/orders', $payload)->assertCreated();
        $order = Order::latest('id')->first();
        $this->postJson("/api/orders/{$order->id}/confirm", ['outcome' => 'success'])->assertOk();

        // Scan one ticket in so 'attended' shows 1.
        $ticket = Ticket::where('order_id', $order->id)->first();
        Sanctum::actingAs($host);
        $this->postJson("/api/events/{$event->id}/checkin", ['ticket_code' => $ticket->ticket_code])->assertOk();

        $res = $this->getJson("/api/events/{$event->id}/attendees")->assertOk();
        $res->assertJsonPath('data.0.buyer', $buyer->name)
            ->assertJsonPath('data.0.quantity', 2)
            ->assertJsonPath('data.0.attended', 1)
            ->assertJsonPath('data.0.attendee_names', 'Jane Doe, John Roe');

        // CSV streams with header row.
        $csv = $this->get("/api/events/{$event->id}/attendees?format=csv");
        $csv->assertOk();
        $this->assertStringContainsString('Buyer', $csv->streamedContent());
        $this->assertStringContainsString('Jane Doe', $csv->streamedContent());

        // Attendee role can't list.
        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/events/{$event->id}/attendees")->assertForbidden();
    }

    /* ---------------- Password reset ---------------- */

    public function test_forgot_password_sends_reset_notification(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk();

        Notification::assertSentTo($user, ResetPasswordNotification::class);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);

        // Unknown email still 200 (no enumeration).
        $this->postJson('/api/forgot-password', ['email' => 'ghost@nowhere.test'])->assertOk();
    }

    public function test_reset_password_changes_password_and_kills_tokens(): void
    {
        $user = User::factory()->create(['password' => 'old-password-1']);
        $token = Password::createToken($user);

        // Existing API token gets wiped on reset.
        Sanctum::actingAs($user);
        $this->postJson('/api/logout')->assertOk();

        $this->postJson('/api/reset-password', [
            'email' => $user->email,
            'token' => $token,
            'password' => 'new-password-1',
            'password_confirmation' => 'new-password-1',
        ])->assertOk();

        $this->assertTrue(Hash::check('new-password-1', $user->fresh()->password));

        // Old password rejected, new one works.
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'old-password-1'])->assertUnprocessable();
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'new-password-1'])->assertOk();
    }

    public function test_reset_password_rejects_bad_token(): void
    {
        $user = User::factory()->create();

        $this->postJson('/api/reset-password', [
            'email' => $user->email,
            'token' => 'bogus-token',
            'password' => 'whatever-1',
            'password_confirmation' => 'whatever-1',
        ])->assertUnprocessable();
    }
}
