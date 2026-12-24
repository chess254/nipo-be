<?php

namespace App\Services;

use App\Dto\OrderData;
use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\TicketTier;
use App\Models\User;
use App\Repositories\OrderRepository;
use Illuminate\Support\Facades\DB;

class OrderService
{
    public function __construct(private readonly OrderRepository $orders) {}

    public function place(OrderData $data, User $buyer): Order
    {
        return DB::transaction(function () use ($data, $buyer) {
            $tier = TicketTier::with('event')->findOrFail($data->tierId);

            if ($tier->event_id !== $data->eventId) {
                throw ApiException::unprocessable('Tier does not belong to this event.');
            }

            return $this->orders->create([
                'user_id' => $buyer->id,
                'order_code' => $this->generateOrderCode(),
                'event_id' => $data->eventId,
                'ticket_tier_id' => $data->tierId,
                'quantity' => $data->quantity,
                'unit_price' => $tier->price,
                'total' => $tier->price * $data->quantity,
                'currency' => $tier->event->currency,
                'provider' => $data->provider,
                'phone' => $data->phone,
                // TODO: integrate real STK push — mark pending until callback confirms
                'status' => 'paid',
                'purchased_at' => now(),
            ]);
        });
    }

    private function generateOrderCode(): string
    {
        do {
            $code = '#NPO-'.random_int(1000, 9999);
        } while (Order::where('order_code', $code)->exists());

        return $code;
    }
}
