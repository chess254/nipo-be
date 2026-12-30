<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TicketTierResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        // Availability aggregates are eager-loaded via withAvailability();
        // null capacity means unlimited.
        $committed = ($this->paid_qty ?? 0) + ($this->reserving_qty ?? 0);
        $hasCounts = array_key_exists('paid_qty', $this->getAttributes());

        return [
            'id' => $this->id,
            'name' => $this->name,
            'price' => $this->price,
            'capacity' => $this->capacity,
            'session_id' => $this->session_id,
            // null = unlimited (or counts not loaded)
            'available' => $this->capacity === null || ! $hasCounts
                ? null
                : max(0, $this->capacity - $committed),
            'perks' => $this->perks ?? [],
        ];
    }
}
