<?php

namespace App\Services;

use App\Dto\OrderData;
use App\Enums\OrderStatus;
use App\Enums\PaymentProvider;
use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\TicketTier;
use App\Models\User;
use App\Repositories\OrderRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OrderService
{
    public function __construct(private readonly OrderRepository $orders) {}

    /**
     * Creates a pending order. Payment is settled separately via
     * confirmPayment() once the provider callback (or its simulation)
     * resolves the checkout session.
     */
    public function place(OrderData $data, User $buyer): Order
    {
        return DB::transaction(function () use ($data, $buyer) {
            $tier = TicketTier::with('event')->findOrFail($data->tierId);

            if ($tier->event_id !== $data->eventId) {
                throw ApiException::unprocessable('Tier does not belong to this event.');
            }

            $hasPending = Order::query()
                ->where('user_id', $buyer->id)
                ->where('ticket_tier_id', $data->tierId)
                ->where('status', OrderStatus::Pending)
                ->exists();

            if ($hasPending) {
                throw ApiException::unprocessable(
                    'You already have a pending order for this ticket.'
                );
            }

            return $this->orders->create([
                'user_id' => $buyer->id,
                'order_code' => $this->generateOrderCode(),
                'checkout_request_id' => 'ws_CO_'.strtoupper(Str::random(12)),
                'event_id' => $data->eventId,
                'ticket_tier_id' => $data->tierId,
                'quantity' => $data->quantity,
                'unit_price' => $tier->price,
                'total' => $tier->price * $data->quantity,
                'currency' => $tier->event->currency,
                'provider' => PaymentProvider::from($data->provider),
                'phone' => $data->phone,
                'status' => OrderStatus::Pending,
                'purchased_at' => now(),
            ]);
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

        if ($success) {
            $order->markAsPaid();
        } else {
            $order->markAsFailed();
        }

        return $order->fresh(['event', 'tier']);
    }

    private function generateOrderCode(): string
    {
        do {
            $code = '#NPO-'.random_int(1000, 9999);
        } while (Order::where('order_code', $code)->exists());

        return $code;
    }
}
