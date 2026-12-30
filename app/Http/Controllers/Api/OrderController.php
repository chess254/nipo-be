<?php

namespace App\Http\Controllers\Api;

use App\Dto\OrderData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ConfirmPaymentRequest;
use App\Http\Requests\Api\StoreOrderRequest;
use App\Http\Resources\OrderResource;
use App\Models\Order;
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

        return response()->json(['order' => $this->orderPayload($order)], 201);
    }

    /**
     * Simulates the provider payment callback. In production this
     * endpoint is replaced by a provider webhook keyed on
     * checkout_request_id.
     */
    public function confirm(ConfirmPaymentRequest $request, Order $order)
    {
        $settled = $this->orderService->confirmPayment(
            $order,
            $request->user(),
            $request->validated('outcome') === 'success',
        );

        return response()->json(['order' => $this->orderPayload($settled)]);
    }

    /** Host or admin refunds a paid order — reverses ledger entries. */
    public function refund(Request $request, Order $order)
    {
        return response()->json([
            'order' => $this->orderPayload(
                $this->orderService->refund($order, $request->user())
            ),
        ]);
    }

    /**
     * Printable receipt — ?format=pdf downloads a PDF, otherwise HTML
     * with a print button. Visible to the buyer, event host, or admin.
     */
    public function receipt(Request $request, Order $order)
    {
        $order->loadMissing(['event', 'tier', 'session', 'user']);
        $user = $request->user();

        $allowed = $order->user_id === $user->id
            || $order->event?->host_id === $user->id
            || $user->isAdmin();

        if (! $allowed) {
            abort(403);
        }

        $view = view('documents.receipt', ['order' => $order]);

        if ($request->query('format') === 'pdf') {
            return \Barryvdh\DomPDF\Facade\Pdf::loadHTML($view->render())
                ->setPaper('a4')
                ->download("receipt-{$order->order_code}.pdf");
        }

        return $view;
    }

    /** @return array<string, mixed> */
    private function orderPayload(Order $order): array
    {
        $order->loadMissing(['event', 'tier', 'session']);

        return [
            'id' => $order->id,
            'order_code' => $order->order_code,
            'status' => $order->status->value,
            'quantity' => $order->quantity,
            'unit_price' => $order->unit_price,
            'total' => $order->total,
            'currency' => $order->currency,
            'provider' => $order->provider->value,
            'tier' => $order->tier?->name,
            'event' => $order->event?->title,
            'session' => $order->session ? [
                'id' => $order->session->id,
                'label' => $order->session->label,
                'date' => $order->session->starts_at?->format('D, j M'),
            ] : null,
            'reserved_until' => $order->isPending()
                ? $order->created_at->addMinutes(\App\Models\Order::RESERVE_TTL_MINUTES)->toIso8601String()
                : null,
        ];
    }
}
