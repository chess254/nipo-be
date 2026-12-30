<?php

namespace App\Repositories;

use App\Models\Order;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class OrderRepository
{
    public function paginateForUser(int $userId, int $perPage = 24): LengthAwarePaginator
    {
        return Order::query()
            ->with(['event', 'tier', 'session'])
            ->where('user_id', $userId)
            ->latest('purchased_at')
            ->paginate($perPage);
    }

    /** @param  array<string, mixed>  $attributes */
    public function create(array $attributes): Order
    {
        return Order::create($attributes);
    }
}
