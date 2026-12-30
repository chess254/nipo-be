<?php

namespace Database\Factories;

use App\Models\Event;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Event>
 */
class EventFactory extends Factory
{
    protected $model = Event::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'host_id' => User::factory(),
            'title' => fake()->sentence(4),
            'city' => fake()->randomElement(['Nairobi', 'Mombasa', 'Kisumu']),
            'neighborhood' => fake()->streetAddress(),
            'genre' => 'Music',
            'description' => fake()->paragraph(),
            'venue' => fake()->company(),
            'address' => fake()->address(),
            'doors_open' => '6:00 PM',
            'age_limit' => '18+',
            'lineup' => [],
            'theme' => 'pattern-coral',
            'tag' => 'New Drop',
            'verified' => false,
            'currency' => 'KES',
            'starts_at' => now()->addMonth(),
        ];
    }
}
