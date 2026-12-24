<?php

namespace App\Http\Controllers\Api;

use App\Dto\OrderData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreOrderRequest;
use App\Http\Resources\OrderResource;
use App\Repositories\OrderRepository;
use App\Services\OrderService;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function __construct(
        private readonly OrderRepository $orders,
        private readonly OrderService $orderService,
    ) {}

    public function index(Request $request)
    {
        return OrderResource::collection(
            $this->orders->paginateForUser(
                $request->user()->id,
                $request->integer('per_page', 24),
            )
        );
    }

    public function store(StoreOrderRequest $request)
    {
        $order = $this->orderService->place(
            OrderData::fromArray($request->validated()),
            $request->user(),
        );

        return response()->json([
            'order' => [
                'id' => $order->id,
                'order_code' => $order->order_code,
                'status' => $order->status,
                'quantity' => $order->quantity,
                'unit_price' => $order->unit_price,
                'total' => $order->total,
                'currency' => $order->currency,
                'provider' => $order->provider,
                'tier' => $order->tier?->name,
                'event' => $order->event?->title,
            ],
        ], 201);
    }
}
