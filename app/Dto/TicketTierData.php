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
        public array $perks = [],
    ) {}

    /** @param  array{name: string, price: int, perks?: string[]}  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            name: $data['name'],
            price: (int) $data['price'],
            perks: $data['perks'] ?? [],
        );
    }
}
