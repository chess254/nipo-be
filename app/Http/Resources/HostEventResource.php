<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;

/**
 * Event payload for the host dashboard — adds sales aggregates
 * on top of the public EventResource shape.
 */
class HostEventResource extends EventResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'tickets_sold' => (int) ($this->tickets_sold ?? 0),
            'paid_revenue' => (int) ($this->paid_revenue ?? 0),
        ];
    }
}
