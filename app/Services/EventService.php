<?php

namespace App\Services;

use App\Dto\EventData;
use App\Dto\SessionData;
use App\Exceptions\ApiException;
use App\Models\Event;
use App\Models\EventSession;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class EventService
{
    /** Hosts only — enforced here so every entry point is covered. */
    public function create(EventData $data, User $host): Event
    {
        $this->requireHost($host);

        return DB::transaction(function () use ($data, $host) {
            $event = Event::create([
                ...$this->attributes($data),
                'host_id' => $host->id,
                'tag' => 'New Drop',
                'verified' => false,
            ]);

            $sessions = $this->syncSessions($event, $data);
            $this->syncTiers($event, $data, $sessions);

            return $event;
        });
    }

    public function update(Event $event, EventData $data, User $actor): Event
    {
        $this->requireOwner($event, $actor);

        return DB::transaction(function () use ($event, $data) {
            $event->update($this->attributes($data));
            // Recreate sessions + tiers atomically. orders.session_id is
            // nullOnDelete, so sold sessions unlink rather than block edits.
            $event->sessions()->delete();
            $sessions = $this->syncSessions($event, $data);
            $event->tiers()->delete();
            $this->syncTiers($event, $data, $sessions);

            return $event->fresh(['tiers', 'sessions']);
        });
    }

    public function delete(Event $event, User $actor): void
    {
        $this->requireOwner($event, $actor);

        $event->delete();
    }

    /** @return array<string, mixed> */
    private function attributes(EventData $data): array
    {
        $attributes = $data->toAttributes();

        // When explicit sessions are given, the event starts at the
        // earliest session — starts_at becomes a derived sort key.
        if ($data->sessions !== []) {
            $attributes['starts_at'] = collect($data->sessions)
                ->map(fn ($s) => $s->startsAt)
                ->min();
        }

        return $attributes;
    }

    /**
     * @return Collection<int, EventSession> Created sessions in payload order.
     */
    private function syncSessions(Event $event, EventData $data): Collection
    {
        // No explicit sessions → single all-days session mirroring starts_at
        $sessions = $data->sessions !== []
            ? collect($data->sessions)
            : collect([new SessionData(startsAt: $data->startsAt, label: 'All days')]);

        return $sessions->values()->map(function ($session, int $i) use ($event) {
            return $event->sessions()->create([
                'starts_at' => $session->startsAt,
                'label' => $session->label,
                'sort_order' => $session->sortOrder ?: $i,
            ]);
        });
    }

    /** @param  Collection<int, EventSession>  $sessions */
    private function syncTiers(Event $event, EventData $data, Collection $sessions): void
    {
        foreach ($data->tiers as $i => $tier) {
            $sessionId = null;
            if ($tier->sessionIndex !== null) {
                $session = $sessions->get($tier->sessionIndex);
                if (! $session) {
                    throw ApiException::unprocessable(
                        "Tier \"{$tier->name}\" references a session that doesn't exist."
                    );
                }
                $sessionId = $session->id;
            }

            $event->tiers()->create([
                'session_id' => $sessionId,
                'name' => $tier->name,
                'price' => $tier->price,
                'capacity' => $tier->capacity,
                'perks' => $tier->perks,
                'sort_order' => $i,
            ]);
        }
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
}
