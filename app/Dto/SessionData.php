<?php

namespace App\Dto;

final readonly class SessionData
{
    public function __construct(
        public string $startsAt,
        public ?string $label = null,
        public int $sortOrder = 0,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            startsAt: $data['starts_at'],
            label: $data['label'] ?? null,
            sortOrder: (int) ($data['sort_order'] ?? 0),
        );
    }
}
