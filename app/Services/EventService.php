<?php

namespace App\Services;

use App\Dto\EventData;
use App\Exceptions\ApiException;
use App\Models\Event;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class EventService
{
    /** Hosts only — enforced here so every entry point is covered. */
    public function create(EventData $data, User $host): Event
    {
        $this->requireHost($host);

        return DB::transaction(function () use ($data, $host) {
            $event = Event::create([
                ...$data->toAttributes(),
                'host_id' => $host->id,
                'tag' => 'New Drop',
                'verified' => false,
            ]);

            $this->syncTiers($event, $data);

            return $event;
        });
    }

    public function update(Event $event, EventData $data, User $actor): Event
    {
        $this->requireOwner($event, $actor);

        return DB::transaction(function () use ($event, $data) {
            $event->update($data->toAttributes());
            $event->tiers()->delete();
            $this->syncTiers($event, $data);

            return $event->fresh('tiers');
        });
    }

    public function delete(Event $event, User $actor): void
    {
        $this->requireOwner($event, $actor);

        $event->delete();
    }

    private function requireHost(User $user): void
    {
        if (! $user->isHost()) {
            throw ApiException::forbidden('Only host accounts can create events.');
        }
    }

    private function requireOwner(Event $event, User $actor): void
    {
        if (! $actor->isHost() || $event->host_id !== $actor->id) {
            throw ApiException::forbidden('You can only manage your own events.');
        }
    }

    private function syncTiers(Event $event, EventData $data): void
    {
        foreach ($data->tiers as $i => $tier) {
            $event->tiers()->create([
                'name' => $tier->name,
                'price' => $tier->price,
                'perks' => $tier->perks,
                'sort_order' => $i,
            ]);
        }
    }
}
