<?php

namespace App\Http\Controllers\Api;

use App\Enums\OrderStatus;
use App\Exceptions\ApiException;
use App\Http\Controllers\Api\Concerns\AuthorizesEventBooks;
use App\Http\Controllers\Controller;
use App\Models\Band;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Order;
use App\Models\Ticket;
use App\Services\CheckInService;
use App\Support\Qr;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CheckInController extends Controller
{
    use AuthorizesEventBooks;

    public function __construct(private readonly CheckInService $checkIns) {}

    /** Gate scan of a ticket QR code. */
    public function scanTicket(Request $request, Event $event): JsonResponse
    {
        $this->guardBooks($request, $event);

        $data = $request->validate([
            'ticket_code' => ['required', 'string', 'max:40'],
            'device' => ['nullable', 'string', 'max:100'],
            'gate' => ['nullable', 'string', 'max:60'],
        ]);

        $checkIn = $this->checkIns->scanTicket(
            $event, $data['ticket_code'], $request->user(),
            $data['device'] ?? null, $data['gate'] ?? null
        );

        return response()->json(['check_in' => $this->scanPayload($checkIn)]);
    }

    /** Gate scan of a wristband — the re-entry path. */
    public function scanBand(Request $request, Event $event): JsonResponse
    {
        $this->guardBooks($request, $event);

        $data = $request->validate([
            'band_code' => ['required', 'string', 'max:40'],
            'device' => ['nullable', 'string', 'max:100'],
            'gate' => ['nullable', 'string', 'max:60'],
        ]);

        $checkIn = $this->checkIns->scanBand(
            $event, $data['band_code'], $request->user(),
            $data['device'] ?? null, $data['gate'] ?? null
        );

        return response()->json(['check_in' => $this->scanPayload($checkIn)]);
    }

    /** Binds a wristband code to a ticket after first admission. */
    public function bindBand(Request $request, Event $event): JsonResponse
    {
        $this->guardBooks($request, $event);

        $data = $request->validate([
            'ticket_code' => ['required', 'string', 'max:40'],
            'band_code' => ['required', 'string', 'max:40'],
        ]);

        $ticket = Ticket::where('ticket_code', $data['ticket_code'])->first();

        if (! $ticket || $ticket->event_id !== $event->id) {
            throw ApiException::unprocessable('Unknown ticket code for this event.');
        }

        $band = $this->checkIns->bindBand($event, $ticket, $data['band_code'], $request->user());

        return response()->json(['band' => $this->bandPayload($band)], 201);
    }

    /** Generates a batch of unassigned band codes for printing. */
    public function generateBands(Request $request, Event $event): JsonResponse
    {
        $this->guardBooks($request, $event);

        $data = $request->validate([
            'count' => ['required', 'integer', 'min:1', 'max:500'],
            'color' => ['nullable', 'string', 'max:30'],
            'session_id' => ['nullable', 'integer'],
        ]);

        $created = $this->checkIns->generateBandPool(
            $event, $data['count'], $data['color'] ?? null, $data['session_id'] ?? null
        );

        return response()->json(['created' => $created], 201);
    }

    /** Lists the band's pool/status for the event. */
    public function bands(Request $request, Event $event): JsonResponse
    {
        $this->guardBooks($request, $event);

        $status = $request->query('status');

        $bands = Band::where('event_id', $event->id)
            ->when($status, fn ($q) => $q->where('status', $status))
            ->with('ticket:id,ticket_code')
            ->latest()
            ->limit(200)
            ->get()
            ->map(fn (Band $b) => $this->bandPayload($b));

        return response()->json(['data' => $bands]);
    }

    /** Deactivates an issued band (lost/stolen) — kills its re-entry. */
    public function deactivateBand(Request $request, Event $event, Band $band): JsonResponse
    {
        $this->guardBooks($request, $event);

        return response()->json([
            'band' => $this->bandPayload($this->checkIns->deactivateBand($event, $band, $request->user())),
        ]);
    }

    /** Attendance summary — issued vs attended, scans, re-entries. */
    public function attendance(Request $request, Event $event): JsonResponse
    {
        $this->guardBooks($request, $event);

        return response()->json([
            'attendance' => $this->checkIns->attendance($event),
        ]);
    }

    /** Live gate feed — recent scans and rejections. */
    public function checkIns(Request $request, Event $event): JsonResponse
    {
        $this->guardBooks($request, $event);

        return response()->json([
            'data' => $this->checkIns->recentCheckIns($event, 50),
        ]);
    }

    /**
     * Host attendee list — every paid order's buyer + per-ticket
     * check-in counts. ?format=csv streams a spreadsheet.
     */
    public function attendees(Request $request, Event $event)
    {
        $this->guardBooks($request, $event);

        $orders = Order::where('event_id', $event->id)
            ->where('status', OrderStatus::Paid)
            ->with(['user:id,name,email,phone', 'tier:id,name', 'session:id,label'])
            ->orderByDesc('paid_at')
            ->get();

        $checkedIn = CheckIn::where('event_id', $event->id)
            ->where('result', CheckIn::RESULT_ADMITTED)
            ->whereNotNull('order_id')
            ->selectRaw('order_id, count(distinct ticket_id) as attended')
            ->groupBy('order_id')
            ->pluck('attended', 'order_id');

        $rows = $orders->map(fn (Order $o) => [
            'order_code' => $o->order_code,
            'invoice_number' => $o->invoice_number,
            'buyer' => $o->user?->name,
            'email' => $o->user?->email,
            'phone' => $o->phone ?? $o->user?->phone,
            'tier' => $o->tier?->name,
            'session' => $o->session?->label,
            'quantity' => $o->quantity,
            'attendee_names' => implode(', ', array_filter($o->attendee_names ?? [])),
            'total' => (float) $o->total,
            'currency' => $o->currency,
            'paid_at' => $o->paid_at?->toIso8601String(),
            'attended' => (int) ($checkedIn[$o->id] ?? 0),
        ]);

        if ($request->query('format') === 'csv') {
            return $this->attendeesCsv($event, $rows);
        }

        return response()->json(['data' => $rows->values()]);
    }

    /**
     * Attendee's own tickets with scannable QR payloads — one per unit
     * on the order. Buyer, event host, or admin.
     */
    public function orderTickets(Request $request, Event $event, int $order): JsonResponse
    {
        $orderModel = Order::where('event_id', $event->id)->findOrFail($order);
        $user = $request->user();

        $allowed = $orderModel->user_id === $user->id
            || $event->host_id === $user->id
            || $user->isAdmin();

        if (! $allowed) {
            throw ApiException::forbidden('Not your order.');
        }

        $tickets = Ticket::where('order_id', $orderModel->id)
            ->with('session:id,label')
            ->orderBy('id')
            ->get()
            ->map(fn (Ticket $t) => [
                'id' => $t->id,
                'ticket_code' => $t->ticket_code,
                'attendee_name' => $t->attendee_name,
                'status' => $t->status,
                'session' => $t->session?->label,
                'qr' => Qr::svgDataUri($t->ticket_code),
            ]);

        return response()->json(['data' => $tickets]);
    }

    /** @return StreamedResponse */
    private function attendeesCsv(Event $event, $rows)
    {
        $filename = 'attendees-'.$event->id.'-'.now()->format('Ymd').'.csv';

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, [
                'Order', 'Invoice', 'Buyer', 'Email', 'Phone', 'Tier',
                'Session', 'Qty', 'Attendee names', 'Total', 'Currency',
                'Paid at', 'Attended',
            ]);
            foreach ($rows as $r) {
                fputcsv($out, [
                    $r['order_code'], $r['invoice_number'], $r['buyer'],
                    $r['email'], $r['phone'], $r['tier'], $r['session'],
                    $r['quantity'], $r['attendee_names'], $r['total'],
                    $r['currency'], $r['paid_at'], $r['attended'],
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /** @return array<string, mixed> */
    private function scanPayload(CheckIn $checkIn): array
    {
        $checkIn->loadMissing(['ticket.order.user:id,name', 'ticket.order.tier:id,name', 'band:id,code,color']);

        return [
            'id' => $checkIn->id,
            'result' => $checkIn->result,
            'reject_reason' => $checkIn->reject_reason,
            'via' => $checkIn->band_id ? 'band' : 'ticket',
            'attendee' => $checkIn->ticket?->attendee_name
                ?? $checkIn->ticket?->order?->user?->name,
            'tier' => $checkIn->ticket?->order?->tier?->name,
            'ticket_code' => $checkIn->ticket?->ticket_code,
            'band_code' => $checkIn->band?->code,
            'band_color' => $checkIn->band?->color,
            'gate' => $checkIn->gate,
            'device' => $checkIn->device,
            'scanned_at' => $checkIn->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function bandPayload(Band $band): array
    {
        return [
            'id' => $band->id,
            'code' => $band->code,
            'color' => $band->color,
            'status' => $band->status,
            'session_id' => $band->session_id,
            'ticket_code' => $band->ticket?->ticket_code,
            'issued_at' => $band->issued_at?->toIso8601String(),
            'deactivated_at' => $band->deactivated_at?->toIso8601String(),
        ];
    }
}
