<?php

namespace App\Dto;

final readonly class RegisterData
{
    public function __construct(
        public string $name,
        public string $email,
        public ?string $phone,
        public string $password,
        public string $role,
        public ?string $bio,
        public ?string $venueName,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            name: $data['name'],
            email: $data['email'],
            phone: $data['phone'] ?? null,
            password: $data['password'],
            role: $data['role'] ?? 'attendee',
            bio: $data['bio'] ?? null,
            venueName: $data['venue_name'] ?? null,
        );
    }
}
