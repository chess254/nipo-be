<?php

namespace App\Dto;

/**
 * Validated payload for creating/updating an event.
 * Built from a StoreEventRequest's validated() array.
 */
final readonly class EventData
{
    /**
     * @param  TicketTierData[]  $tiers
     * @param  SessionData[]  $sessions
     * @param  string[]|null  $lineup
     */
    public function __construct(
        public string $title,
        public string $city,
        public string $neighborhood,
        public string $genre,
        public ?string $description,
        public string $venue,
        public ?string $address,
        public ?string $doorsOpen,
        public ?string $ageLimit,
        public ?array $lineup,
        public string $theme,
        public string $currency,
        public ?int $capacity,
        public string $startsAt,
        public array $tiers,
        public array $sessions = [],
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            title: $data['title'],
            city: $data['city'],
            neighborhood: $data['neighborhood'],
            genre: $data['genre'],
            description: $data['description'] ?? null,
            venue: $data['venue'],
            address: $data['address'] ?? null,
            doorsOpen: $data['doors_open'] ?? null,
            ageLimit: $data['age_limit'] ?? null,
            lineup: $data['lineup'] ?? null,
            theme: $data['theme'],
            currency: $data['currency'],
            capacity: isset($data['capacity']) ? (int) $data['capacity'] : null,
            startsAt: $data['starts_at'],
            tiers: array_map(
                fn (array $t) => TicketTierData::fromArray($t),
                $data['tiers'],
            ),
            sessions: array_map(
                fn (array $s) => SessionData::fromArray($s),
                $data['sessions'] ?? [],
            ),
        );
    }

    /** @return array<string, mixed> Attributes for Event::create/update (snake_case). */
    public function toAttributes(): array
    {
        return [
            'title' => $this->title,
            'city' => $this->city,
            'neighborhood' => $this->neighborhood,
            'genre' => $this->genre,
            'description' => $this->description,
            'venue' => $this->venue,
            'address' => $this->address,
            'doors_open' => $this->doorsOpen,
            'age_limit' => $this->ageLimit,
            'lineup' => $this->lineup,
            'theme' => $this->theme,
            'currency' => $this->currency,
            'capacity' => $this->capacity,
            'starts_at' => $this->startsAt,
        ];
    }
}
