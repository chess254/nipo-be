<?php

namespace App\Dto;

final readonly class OrderData
{
    public function __construct(
        public int $eventId,
        public int $tierId,
        public int $quantity,
        public string $provider,
        public string $phone,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            eventId: (int) $data['event_id'],
            tierId: (int) $data['tier_id'],
            quantity: (int) $data['quantity'],
            provider: $data['provider'],
            phone: $data['phone'],
        );
    }
}
