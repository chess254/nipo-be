<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EventResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'host_id' => $this->host_id,
            'title' => $this->title,
            'city' => $this->city,
            'neighborhood' => $this->neighborhood,
            'genre' => $this->genre,
            'date' => $this->starts_at?->format('D, d M • g:i A'),
            'starts_at' => $this->starts_at?->toIso8601String(),
            'currency' => $this->currency,
            'unitPrice' => $this->tiers->min('price') ?? 0,
            'verified' => $this->verified,
            'theme' => $this->theme,
            'tag' => $this->tag,
            'description' => $this->description,
            'venue' => $this->venue,
            'address' => $this->address,
            'doorsOpen' => $this->doors_open,
            'ageLimit' => $this->age_limit,
            'lineup' => $this->lineup ?? [],
            'capacity' => $this->capacity,
            'sessions' => SessionResource::collection($this->whenLoaded('sessions')),
            'host' => $this->whenLoaded('host', fn () => [
                'name' => $this->host->name,
                'venue_name' => $this->host->venue_name,
                'bio' => $this->host->bio,
            ]),
            'tiers' => TicketTierResource::collection($this->whenLoaded('tiers')),
        ];
    }
}
