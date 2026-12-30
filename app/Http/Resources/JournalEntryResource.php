<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class JournalEntryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'entry_number' => $this->entry_number,
            'event_id' => $this->event_id,
            'entry_date' => $this->entry_date?->toDateString(),
            'memo' => $this->memo,
            'type' => $this->type ?? 'adjustment',
            'status' => $this->status->value,
            'reference' => $this->whenLoaded('reference', fn () => $this->reference ? [
                'type' => class_basename($this->reference),
                'id' => $this->reference->getKey(),
            ] : null),
            'posted_by' => $this->whenLoaded('postedBy', fn () => $this->postedBy?->name),
            'lines' => JournalLineResource::collection($this->whenLoaded('lines')),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
