<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PayoutResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event_id' => $this->event_id,
            'event' => $this->whenLoaded('event', fn () => [
                'id' => $this->event->id,
                'title' => $this->event->title,
            ]),
            'amount' => (float) $this->amount,
            'currency' => $this->currency,
            'status' => $this->status,
            'note' => $this->note,
            'destination' => $this->destination,
            'settle_after' => $this->settle_after?->toIso8601String(),
            'journal_entry_id' => $this->journal_entry_id,
            'paid_at' => $this->paid_at?->toIso8601String(),
            'requested_by' => $this->whenLoaded('user', fn () => $this->user?->name),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
