<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SessionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'starts_at' => $this->starts_at?->toIso8601String(),
            'date' => $this->starts_at?->format('D, j M'),
            'time' => $this->starts_at?->format('g:i A'),
            'label' => $this->label,
            'sort_order' => $this->sort_order,
        ];
    }
}
