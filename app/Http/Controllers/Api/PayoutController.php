<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\AuthorizesEventBooks;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StorePayoutRequest;
use App\Http\Resources\PayoutResource;
use App\Models\Event;
use App\Models\Payout;
use App\Services\PayoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PayoutController extends Controller
{
    use AuthorizesEventBooks;

    public function __construct(private readonly PayoutService $payouts) {}

    /** Payout history for an event — host owner or admin. */
    public function index(Request $request, Event $event)
    {
        $this->guardBooks($request, $event);

        return PayoutResource::collection(
            Payout::where('event_id', $event->id)
                ->with(['user:id,name', 'event:id,title'])
                ->orderByDesc('id')
                ->paginate(20)
        );
    }

    /** Host requests a settlement payout. */
    public function store(StorePayoutRequest $request, Event $event): JsonResponse
    {
        $user = $this->guardBooks($request, $event);

        $payout = $this->payouts->request(
            $event,
            $user,
            (float) $request->validated('amount'),
            $request->validated('note'),
            $request->validated('destination'),
        );

        return PayoutResource::make($payout->load(['user:id,name', 'event:id,title']))
            ->response()->setStatusCode(201);
    }

    /** Admin: all payout requests across events. */
    public function adminIndex(Request $request)
    {
        $this->guardAdmin($request);

        $status = $request->query('status');

        return PayoutResource::collection(
            Payout::with(['user:id,name', 'event:id,title'])
                ->when(in_array($status, ['pending', 'processing', 'paid', 'rejected'], true),
                    fn ($q) => $q->where('status', $status))
                ->orderByDesc('id')
                ->paginate(25)
        );
    }

    /** Admin approves a payout — moves it into "in transit" (1200). */
    public function pay(Request $request, Payout $payout): JsonResponse
    {
        $admin = $this->guardAdmin($request);

        return PayoutResource::make($this->payouts->pay($payout, $admin))
            ->response();
    }

    /** Admin confirms the disbursement settled — clears 1200 to collections. */
    public function settle(Request $request, Payout $payout): JsonResponse
    {
        $admin = $this->guardAdmin($request);

        return PayoutResource::make($this->payouts->settle($payout, $admin))
            ->response();
    }

    /** Admin rejects a payout request. */
    public function reject(Request $request, Payout $payout): JsonResponse
    {
        $this->guardAdmin($request);

        $note = $request->validate(['note' => ['nullable', 'string', 'max:500']])['note'] ?? null;

        return PayoutResource::make($this->payouts->reject($payout, $request->user(), $note))
            ->response();
    }
}
