<?php

namespace App\Repositories;

use App\Enums\OrderStatus;
use App\Models\Event;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

class EventRepository
{
    /**
     * @param  array{city?: string, genre?: string, q?: string}  $filters
     */
    public function paginateFiltered(array $filters, int $perPage = 24): LengthAwarePaginator
    {
        return Event::query()
            ->with([
                'tiers' => fn ($q) => $q->withAvailability(),
                'sessions',
            ])
            ->when($filters['city'] ?? null, fn ($q, $city) => $city !== 'All' ? $q->where('city', $city) : $q)
            ->when($filters['genre'] ?? null, fn ($q, $genre) => $genre !== 'All' ? $q->where('genre', $genre) : $q)
            ->when($filters['q'] ?? null, function ($q, $term) {
                $like = '%'.$term.'%';
                $q->where(function ($w) use ($like) {
                    $w->where('title', 'like', $like)
                        ->orWhere('neighborhood', 'like', $like)
                        ->orWhere('city', 'like', $like)
                        ->orWhere('genre', 'like', $like);
                });
            })
            ->orderBy('starts_at')
            ->paginate($perPage);
    }

    /** @return Collection<int, Event> */
    public function listForHost(int $userId): Collection
    {
        return Event::query()
            ->with([
                'tiers' => fn ($q) => $q->withAvailability(),
                'sessions',
            ])
            ->withCount(['orders as tickets_sold' => fn ($q) => $q->where('status', OrderStatus::Paid)])
            ->withSum(['orders as paid_revenue' => fn ($q) => $q->where('status', OrderStatus::Paid)], 'total')
            ->where('host_id', $userId)
            ->orderByDesc('starts_at')
            ->get();
    }
}
