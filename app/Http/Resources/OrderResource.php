<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_code' => $this->order_code,
            'status' => $this->status?->value,
            'quantity' => $this->quantity,
            'unit_price' => $this->unit_price,
            'total' => $this->total,
            'currency' => $this->currency,
            'provider' => $this->provider?->value,
            'phone' => $this->phone,
            'purchased_at' => $this->purchased_at?->toIso8601String(),
            'paid_at' => $this->paid_at?->toIso8601String(),
            'tier' => $this->whenLoaded('tier', fn () => [
                'id' => $this->tier->id,
                'name' => $this->tier->name,
            ]),
            'event' => $this->whenLoaded('event', fn () => [
                'id' => $this->event->id,
                'title' => $this->event->title,
                'city' => $this->event->city,
                'neighborhood' => $this->event->neighborhood,
                'theme' => $this->event->theme,
                'currency' => $this->event->currency,
                'date' => $this->event->starts_at?->format('D, d M • g:i A'),
            ]),
        ];
    }
}
