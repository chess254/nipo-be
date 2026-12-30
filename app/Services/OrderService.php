<?php

namespace App\Services;

use App\Dto\OrderData;
use App\Enums\OrderStatus;
use App\Enums\PaymentProvider;
use App\Exceptions\ApiException;
use App\Mail\OrderReceipt;
use App\Models\Event;
use App\Models\Order;
use App\Models\Refund;
use App\Models\TicketTier;
use App\Models\User;
use App\Repositories\OrderRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class OrderService
{
    public function __construct(
        private readonly OrderRepository $orders,
        private readonly LedgerService $ledger,
        private readonly CheckInService $checkIns,
        private readonly MpesaService $mpesa,
    ) {}

    /**
     * Creates a pending order that reserves its tickets until payment
     * settles or the reserve window expires.
     */
    public function place(OrderData $data, User $buyer): Order
    {
        return DB::transaction(function () use ($data, $buyer) {
            // Row locks serialize concurrent purchases of the same tier —
            // the availability check below can't be raced past capacity.
            $tier = TicketTier::lockForUpdate()->findOrFail($data->tierId);
            $event = Event::lockForUpdate()->findOrFail($tier->event_id);

            if ($tier->event_id !== $data->eventId) {
                throw ApiException::unprocessable('Tier does not belong to this event.');
            }

            $this->assertAvailable($tier, $event, $data->quantity);
            $this->assertNoDuplicatePending($buyer->id, $data->tierId);

            $names = array_values(array_filter(
                array_map('trim', $data->attendeeNames),
                fn ($n) => $n !== ''
            ));
            if ($names !== [] && count($names) !== $data->quantity) {
                throw ApiException::unprocessable(
                    'Provide exactly one attendee name per ticket.'
                );
            }

            $order = $this->orders->create([
                'user_id' => $buyer->id,
                'order_code' => $this->generateOrderCode(),
                'checkout_request_id' => 'ws_CO_'.strtoupper(Str::random(12)),
                'event_id' => $data->eventId,
                'session_id' => $tier->session_id,
                'ticket_tier_id' => $data->tierId,
                'quantity' => $data->quantity,
                'unit_price' => $tier->price,
                'total' => $tier->price * $data->quantity,
                'currency' => $event->currency,
                'provider' => PaymentProvider::from($data->provider),
                'phone' => $data->phone,
                'attendee_names' => $names === [] ? null : $names,
                'status' => OrderStatus::Pending,
                'purchased_at' => now(),
            ]);

            // Live M-Pesa: fire the STK push now — the webhook settles
            // the order when the customer approves. Dev/sandbox without
            // credentials keeps the simulated confirm flow.
            if ($order->provider === PaymentProvider::Mpesa && $this->mpesa->isConfigured()) {
                $this->mpesa->stkPush($order);
            }

            return $order;
        });
    }

    /**
     * Resolves a pending order after the payment attempt completes.
     * In production this is driven by the provider callback; the
     * confirm endpoint simulates it for development.
     */
    public function confirmPayment(Order $order, User $actor, bool $success): Order
    {
        if ($order->user_id !== $actor->id) {
            throw ApiException::forbidden('You can only confirm your own orders.');
        }

        $settled = DB::transaction(function () use ($order, $actor, $success) {
            if ($success) {
                $order->invoice_number ??= $this->generateInvoiceNumber($order);
                $order->save();
                $order->markAsPaid();
                $this->ledger->recordSale($order->fresh('event'), $actor);
                $this->checkIns->issueTickets($order);
            } else {
                $order->markAsFailed();
            }

            return $order->fresh(['event', 'tier', 'session', 'user']);
        });

        // Receipt email goes out after the transaction commits.
        if ($settled->status === OrderStatus::Paid && $settled->user?->email) {
            Mail::to($settled->user->email)
                ->send(new OrderReceipt($settled));
        }

        return $settled->fresh(['event', 'tier', 'session']);
    }

    /**
     * Refunds a paid order (full or partial) — event host or platform
     * admin only. Each refund is a first-class Refund row with its own
     * ledger entry, so partial refunds can accumulate safely.
     */
    public function refund(
        Order $order,
        User $actor,
        ?float $amount = null,
        ?string $reason = null,
        string $kind = Refund::KIND_REFUND,
    ): Order {
        $order->loadMissing('event.host');
        $isHost = $order->event?->host_id === $actor->id;
        $isAdmin = $actor->isAdmin();

        if ($kind === Refund::KIND_CHARGEBACK && ! $isAdmin) {
            throw ApiException::forbidden('Only an admin can record a chargeback.');
        }
        if (! $isHost && ! $isAdmin) {
            throw ApiException::forbidden('Only the event host or an admin can refund orders.');
        }

        return DB::transaction(function () use ($order, $actor, $amount, $reason, $kind) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            $amount ??= $order->refundableAmount();

            if ($amount <= 0 || $amount > $order->refundableAmount() + 0.001) {
                throw ApiException::unprocessable(
                    "Refund amount must be between 0 and {$order->refundableAmount()}."
                );
            }

            $refund = Refund::create([
                'order_id' => $order->id,
                'kind' => $kind,
                'amount' => round($amount, 2),
                'currency' => $order->currency,
                'reason' => $reason,
                'created_by' => $actor->id,
            ]);

            $entry = $this->ledger->recordRefund($refund->load('order.event', 'order.session'), $actor);
            $refund->update(['journal_entry_id' => $entry->id]);

            $order->applyRefund((float) $refund->amount);

            // Fully refunded orders kill their tickets and wristbands.
            if ($order->status === OrderStatus::Refunded) {
                $this->checkIns->voidForOrder($order);
            }

            return $order->fresh(['event', 'tier', 'session', 'refunds']);
        });
    }

    /**
     * Committed = paid orders + pending orders still inside their
     * reserve window. Failed/expired/refunded orders release stock.
     */
    private function committedForTier(int $tierId): int
    {
        $paid = Order::where('ticket_tier_id', $tierId)
            ->where('status', OrderStatus::Paid)
            ->sum('quantity');

        $reserving = Order::where('ticket_tier_id', $tierId)
            ->reserving()
            ->sum('quantity');

        return (int) $paid + (int) $reserving;
    }

    private function committedForEvent(int $eventId): int
    {
        $paid = Order::where('event_id', $eventId)
            ->where('status', OrderStatus::Paid)
            ->sum('quantity');

        $reserving = Order::where('event_id', $eventId)
            ->reserving()
            ->sum('quantity');

        return (int) $paid + (int) $reserving;
    }

    private function assertAvailable(TicketTier $tier, $event, int $quantity): void
    {
        if ($tier->capacity !== null) {
            $available = $tier->capacity - $this->committedForTier($tier->id);
            if ($quantity > $available) {
                throw ApiException::unprocessable(
                    $available <= 0
                        ? "\"{$tier->name}\" is sold out."
                        : "Only {$available} \"{$tier->name}\" ticket(s) left."
                );
            }
        }

        if ($event->capacity !== null) {
            $available = $event->capacity - $this->committedForEvent($event->id);
            if ($quantity > $available) {
                throw ApiException::unprocessable(
                    $available <= 0
                        ? 'This event is sold out.'
                        : "Only {$available} ticket(s) left for this event."
                );
            }
        }
    }

    private function assertNoDuplicatePending(int $userId, int $tierId): void
    {
        $hasPending = Order::query()
            ->where('user_id', $userId)
            ->where('ticket_tier_id', $tierId)
            ->reserving()
            ->exists();

        if ($hasPending) {
            throw ApiException::unprocessable(
                'You already have a pending order for this ticket.'
            );
        }
    }

    /** Fiscal invoice number, e.g. INV-202612-000042. */
    private function generateInvoiceNumber(Order $order): string
    {
        return 'INV-'.now()->format('Ym').'-'.str_pad((string) $order->id, 6, '0', STR_PAD_LEFT);
    }

    private function generateOrderCode(): string
    {
        do {
            $code = '#NPO-'.random_int(1000, 9999);
        } while (Order::where('order_code', $code)->exists());

        return $code;
    }
}
