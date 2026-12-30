<?php

namespace App\Dto;

final readonly class TicketTierData
{
    /**
     * @param  string[]  $perks
     */
    public function __construct(
        public string $name,
        public int $price,
        public ?int $capacity = null,
        /** Index into EventData::$sessions; null = all-days pass. */
        public ?int $sessionIndex = null,
        public array $perks = [],
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            name: $data['name'],
            price: (int) $data['price'],
            capacity: isset($data['capacity']) ? (int) $data['capacity'] : null,
            sessionIndex: isset($data['session_index']) ? (int) $data['session_index'] : null,
            perks: $data['perks'] ?? [],
        );
    }
}
