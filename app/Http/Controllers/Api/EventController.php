<?php

namespace App\Http\Controllers\Api;

use App\Dto\EventData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreEventRequest;
use App\Http\Resources\EventResource;
use App\Http\Resources\HostEventResource;
use App\Models\Event;
use App\Repositories\EventRepository;
use App\Services\EventService;
use Illuminate\Http\Request;

class EventController extends Controller
{
    public function __construct(
        private readonly EventRepository $events,
        private readonly EventService $eventService,
    ) {}

    public function index(Request $request)
    {
        $events = $this->events->paginateFiltered([
            'city' => $request->query('city'),
            'genre' => $request->query('genre'),
            'q' => $request->query('q'),
        ], $request->integer('per_page', 24));

        return EventResource::collection($events);
    }

    public function mine(Request $request)
    {
        return HostEventResource::collection(
            $this->events->listForHost($request->user()->id)
        );
    }

    public function show(Event $event)
    {
        return new EventResource($event->load([
            'tiers' => fn ($q) => $q->withAvailability(),
            'sessions',
            'host',
        ]));
    }

    public function store(StoreEventRequest $request)
    {
        $event = $this->eventService->create(
            EventData::fromArray($request->validated()),
            $request->user(),
        );

        return (new EventResource($event->load([
            'tiers' => fn ($q) => $q->withAvailability(),
            'sessions',
        ])))->response()->setStatusCode(201);
    }

    public function update(StoreEventRequest $request, Event $event)
    {
        $updated = $this->eventService->update(
            $event,
            EventData::fromArray($request->validated()),
            $request->user(),
        );

        return new EventResource($updated->load([
            'tiers' => fn ($q) => $q->withAvailability(),
            'sessions',
        ]));
    }

    public function destroy(Request $request, Event $event)
    {
        $this->eventService->delete($event, $request->user());

        return response()->json(['message' => 'Event deleted']);
    }
}
