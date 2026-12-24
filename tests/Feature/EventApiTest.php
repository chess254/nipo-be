<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EventApiTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Sunset Sessions',
            'city' => 'Nairobi',
            'neighborhood' => 'Westlands',
            'genre' => 'Music',
            'description' => 'An evening of live bands.',
            'venue' => 'The Rusty Nail',
            'address' => '1 Riverside Dr',
            'doors_open' => '5:00 PM',
            'age_limit' => '18+',
            'theme' => 'pattern-teal',
            'currency' => 'KES',
            'starts_at' => now()->addMonth()->toIso8601String(),
            'tiers' => [
                ['name' => 'General Admission', 'price' => 1500, 'perks' => ['Entry']],
                ['name' => 'VIP', 'price' => 5000, 'perks' => ['Lounge access']],
            ],
        ], $overrides);
    }

    public function test_index_lists_events_with_tiers(): void
    {
        $event = Event::factory()->create();
        $event->tiers()->create(['name' => 'GA', 'price' => 1000, 'perks' => [], 'sort_order' => 0]);

        $this->getJson('/api/events')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $event->id)
            ->assertJsonPath('data.0.tiers.0.name', 'GA');
    }

    public function test_index_filters_by_city_genre_and_query(): void
    {
        Event::factory()->create(['city' => 'Nairobi', 'genre' => 'Music', 'title' => 'Amapiano Night']);
        Event::factory()->create(['city' => 'Mombasa', 'genre' => 'Sports', 'title' => 'Beach Cup']);

        $this->getJson('/api/events?city=Nairobi')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.city', 'Nairobi');

        $this->getJson('/api/events?genre=Sports')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.genre', 'Sports');

        $this->getJson('/api/events?q=Beach')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Beach Cup');
    }

    public function test_show_returns_event_with_host_profile(): void
    {
        $host = User::factory()->host()->create(['venue_name' => 'The Sundowner Deck']);
        $event = Event::factory()->for($host, 'host')->create();
        $event->tiers()->create(['name' => 'GA', 'price' => 1000, 'perks' => [], 'sort_order' => 0]);

        $this->getJson("/api/events/{$event->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $event->id)
            ->assertJsonPath('data.host.venue_name', 'The Sundowner Deck')
            ->assertJsonCount(1, 'data.tiers');
    }

    public function test_show_missing_event_returns_404(): void
    {
        $this->getJson('/api/events/9999')->assertNotFound();
    }

    public function test_store_requires_authentication(): void
    {
        $this->postJson('/api/events', $this->validPayload())->assertUnauthorized();
    }

    public function test_store_forbids_attendees(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/events', $this->validPayload())
            ->assertForbidden()
            ->assertJsonPath('message', 'Only host accounts can create events.');
    }

    public function test_host_can_create_event_with_tiers(): void
    {
        $host = User::factory()->host()->create();
        Sanctum::actingAs($host);

        $this->postJson('/api/events', $this->validPayload())
            ->assertCreated()
            ->assertJsonPath('data.title', 'Sunset Sessions')
            ->assertJsonPath('data.host_id', $host->id)
            ->assertJsonCount(2, 'data.tiers');

        $this->assertDatabaseHas('events', ['title' => 'Sunset Sessions', 'host_id' => $host->id]);
        $this->assertDatabaseCount('ticket_tiers', 2);
    }

    public function test_store_validates_required_fields(): void
    {
        Sanctum::actingAs(User::factory()->host()->create());

        $this->postJson('/api/events', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['title', 'city', 'venue', 'starts_at', 'tiers']);
    }

    public function test_update_replaces_event_and_tiers(): void
    {
        $host = User::factory()->host()->create();
        $event = Event::factory()->for($host, 'host')->create(['title' => 'Old Title']);
        $event->tiers()->create(['name' => 'Old Tier', 'price' => 100, 'perks' => [], 'sort_order' => 0]);
        Sanctum::actingAs($host);

        $this->putJson("/api/events/{$event->id}", $this->validPayload([
            'title' => 'New Title',
            'tiers' => [['name' => 'New Tier', 'price' => 2000]],
        ]))->assertOk()->assertJsonPath('data.title', 'New Title');

        $this->assertDatabaseMissing('ticket_tiers', ['name' => 'Old Tier']);
        $this->assertDatabaseHas('ticket_tiers', ['name' => 'New Tier']);
    }

    public function test_update_forbids_non_owner_host(): void
    {
        $owner = User::factory()->host()->create();
        $other = User::factory()->host()->create();
        $event = Event::factory()->for($owner, 'host')->create();
        Sanctum::actingAs($other);

        $this->putJson("/api/events/{$event->id}", $this->validPayload())
            ->assertForbidden();
    }

    public function test_destroy_deletes_event_and_cascades(): void
    {
        $host = User::factory()->host()->create();
        $event = Event::factory()->for($host, 'host')->create();
        $event->tiers()->create(['name' => 'GA', 'price' => 100, 'perks' => [], 'sort_order' => 0]);
        Sanctum::actingAs($host);

        $this->deleteJson("/api/events/{$event->id}")->assertOk();

        $this->assertDatabaseMissing('events', ['id' => $event->id]);
        $this->assertDatabaseMissing('ticket_tiers', ['event_id' => $event->id]);
    }

    public function test_mine_returns_only_own_events(): void
    {
        $host = User::factory()->host()->create();
        $other = User::factory()->host()->create();
        Event::factory()->for($host, 'host')->count(2)->create();
        Event::factory()->for($other, 'host')->create();
        Sanctum::actingAs($host);

        $this->getJson('/api/events/mine')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }
}
