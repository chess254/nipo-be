<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Exceptions\ApiException;
use App\Models\Band;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Order;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CheckInService
{
    /** Scans of the same ticket inside this window are treated as accidental re-scans. */
    public const RESCAN_SECONDS = 60;

    public const REJECT_NOT_FOUND = 'not_found';

    public const REJECT_WRONG_EVENT = 'wrong_event';

    public const REJECT_UNPAID = 'unpaid';

    public const REJECT_VOID = 'void';

    public const REJECT_DUPLICATE = 'duplicate_scan';

    public const REJECT_BAND_INACTIVE = 'band_inactive';

    public const REJECT_BAND_UNASSIGNED = 'band_unassigned';

    /**
     * Issues one Ticket row per unit sold. Called inside the payment
     * transaction so tickets exist the moment money is confirmed.
     */
    public function issueTickets(Order $order): void
    {
        $names = $order->attendee_names ?? [];

        for ($i = 0; $i < $order->quantity; $i++) {
            Ticket::create([
                'order_id' => $order->id,
                'event_id' => $order->event_id,
                'session_id' => $order->session_id,
                'ticket_code' => $this->generateTicketCode(),
                'attendee_name' => $names[$i] ?? null,
                'status' => Ticket::STATUS_VALID,
            ]);
        }
    }

    /**
     * Gate scan of a ticket QR. Admits the holder and logs the scan;
     * a rapid repeat scan of the same ticket is rejected as an
     * accidental double-scan, later scans count as re-entry.
     */
    public function scanTicket(Event $event, string $code, User $actor, ?string $device = null, ?string $gate = null): CheckIn
    {
        $ticket = Ticket::where('ticket_code', $code)->first();

        if (! $ticket) {
            return $this->logRejection($event, null, null, null, self::REJECT_NOT_FOUND, $actor, $device, $gate);
        }

        return DB::transaction(function () use ($ticket, $event, $actor, $device, $gate) {
            $ticket = Ticket::lockForUpdate()->findOrFail($ticket->id);
            $reason = $this->ticketRejectionReason($ticket, $event);

            if ($reason === null && $this->isRescan($ticket)) {
                $reason = self::REJECT_DUPLICATE;
            }

            if ($reason !== null) {
                return $this->logRejection($event, $ticket, null, $ticket->order_id, $reason, $actor, $device, $gate);
            }

            $checkIn = $this->logAdmission($event, $ticket, null, $actor, $device, $gate);
            $ticket->markCheckedIn($actor);

            return $checkIn;
        });
    }

    /**
     * Binds a pre-printed wristband code to a ticket after first
     * admission. The band then becomes the re-entry credential.
     */
    public function bindBand(Event $event, Ticket $ticket, string $code, User $actor): Band
    {
        return DB::transaction(function () use ($event, $ticket, $code, $actor) {
            $band = Band::where('code', $code)->lockForUpdate()->first();

            if (! $band || $band->event_id !== $event->id) {
                throw ApiException::unprocessable('Unknown band code for this event.');
            }

            if ($ticket->event_id !== $event->id) {
                throw ApiException::unprocessable('Ticket does not belong to this event.');
            }

            $band->activateFor($ticket, $actor);

            return $band->fresh();
        });
    }

    /**
     * Gate scan of a wristband. The band must be active and bound to a
     * valid ticket — this is the re-entry path and never consumes a
     * ticket scan.
     */
    public function scanBand(Event $event, string $code, User $actor, ?string $device = null, ?string $gate = null): CheckIn
    {
        $band = Band::where('code', $code)->first();

        if (! $band || $band->event_id !== $event->id) {
            return $this->logRejection($event, null, null, null, self::REJECT_NOT_FOUND, $actor, $device, $gate);
        }

        return DB::transaction(function () use ($band, $event, $actor, $device, $gate) {
            $band = Band::lockForUpdate()->findOrFail($band->id);

            if ($band->status !== Band::STATUS_ACTIVE || ! $band->ticket_id) {
                return $this->logRejection(
                    $event, null, $band, null,
                    $band->status === Band::STATUS_UNASSIGNED
                        ? self::REJECT_BAND_UNASSIGNED
                        : self::REJECT_BAND_INACTIVE,
                    $actor, $device, $gate
                );
            }

            $ticket = Ticket::lockForUpdate()->findOrFail($band->ticket_id);
            $reason = $this->ticketRejectionReason($ticket, $event);

            if ($reason === null && $this->isRescan($ticket)) {
                $reason = self::REJECT_DUPLICATE;
            }

            if ($reason !== null) {
                return $this->logRejection($event, $ticket, $band, $ticket->order_id, $reason, $actor, $device, $gate);
            }

            $checkIn = $this->logAdmission($event, $ticket, $band, $actor, $device, $gate);
            $ticket->markCheckedIn($actor);

            return $checkIn;
        });
    }

    /** Deactivates an issued band (lost/stolen) — kills re-entry on it. */
    public function deactivateBand(Event $event, Band $band, User $actor): Band
    {
        if ($band->event_id !== $event->id) {
            throw ApiException::unprocessable('Band does not belong to this event.');
        }

        $band->deactivate($actor);

        return $band->fresh();
    }

    /** Generates a pool of unassigned wristband codes for printing. */
    public function generateBandPool(Event $event, int $count, ?string $color = null, ?int $sessionId = null): int
    {
        if ($sessionId !== null && ! $event->sessions()->whereKey($sessionId)->exists()) {
            throw ApiException::unprocessable('Session does not belong to this event.');
        }

        $created = 0;
        for ($i = 0; $i < $count; $i++) {
            Band::create([
                'code' => $this->generateBandCode(),
                'event_id' => $event->id,
                'session_id' => $sessionId,
                'color' => $color,
                'status' => Band::STATUS_UNASSIGNED,
            ]);
            $created++;
        }

        return $created;
    }

    /** Voids all tickets + bands when an order is fully refunded. */
    public function voidForOrder(Order $order): void
    {
        $ticketIds = Ticket::where('order_id', $order->id)->pluck('id');

        Ticket::whereIn('id', $ticketIds)
            ->where('status', Ticket::STATUS_VALID)
            ->update(['status' => Ticket::STATUS_VOID]);

        Band::whereIn('ticket_id', $ticketIds)
            ->where('status', Band::STATUS_ACTIVE)
            ->update([
                'status' => Band::STATUS_VOID,
                'deactivated_at' => now(),
            ]);
    }

    /**
     * Attendance summary for the host: paid tickets issued, unique
     * attendees (tickets with >=1 admission), total scans, re-entries,
     * and a per-session breakdown.
     *
     * @return array<string, mixed>
     */
    public function attendance(Event $event): array
    {
        $tickets = Ticket::where('event_id', $event->id);

        $admittedTicketIds = CheckIn::where('event_id', $event->id)
            ->where('result', CheckIn::RESULT_ADMITTED)
            ->whereNotNull('ticket_id')
            ->distinct()
            ->pluck('ticket_id');

        $scans = CheckIn::where('event_id', $event->id)->count();
        $admittedScans = CheckIn::where('event_id', $event->id)
            ->where('result', CheckIn::RESULT_ADMITTED)
            ->count();
        $rejectedScans = $scans - $admittedScans;

        $bySession = Ticket::where('event_id', $event->id)
            ->selectRaw('session_id, count(*) as issued')
            ->selectRaw(
                'sum(case when status = ? then 1 else 0 end) as voided',
                [Ticket::STATUS_VOID]
            )
            ->groupBy('session_id')
            ->get()
            ->map(function ($row) use ($event, $admittedTicketIds) {
                $sessionAdmitted = CheckIn::where('event_id', $event->id)
                    ->where('result', CheckIn::RESULT_ADMITTED)
                    ->where('session_id', $row->session_id)
                    ->whereIn('ticket_id', $admittedTicketIds)
                    ->distinct()
                    ->count('ticket_id');

                return [
                    'session_id' => $row->session_id,
                    'issued' => (int) $row->issued,
                    'voided' => (int) $row->voided,
                    'attended' => $sessionAdmitted,
                ];
            })->values();

        return [
            'tickets_issued' => (clone $tickets)->count(),
            'tickets_valid' => (clone $tickets)->where('status', Ticket::STATUS_VALID)->count(),
            'tickets_void' => (clone $tickets)->where('status', Ticket::STATUS_VOID)->count(),
            'unique_attendees' => $admittedTicketIds->count(),
            'total_scans' => $scans,
            'admitted_scans' => $admittedScans,
            'rejected_scans' => $rejectedScans,
            're_entries' => max(0, $admittedScans - $admittedTicketIds->count()),
            'by_session' => $bySession,
        ];
    }

    /** Recent gate activity for the host's live view. */
    public function recentCheckIns(Event $event, int $limit = 25)
    {
        return CheckIn::where('event_id', $event->id)
            ->with(['ticket.order.user:id,name', 'ticket:id,attendee_name', 'band:id,code,color'])
            ->latest()
            ->limit($limit)
            ->get()
            ->map(fn (CheckIn $c) => [
                'id' => $c->id,
                'result' => $c->result,
                'reject_reason' => $c->reject_reason,
                'via' => $c->band_id ? 'band' : 'ticket',
                'attendee' => $c->ticket?->attendee_name ?? $c->ticket?->order?->user?->name,
                'ticket_code' => $c->ticket?->ticket_code,
                'band_code' => $c->band?->code,
                'band_color' => $c->band?->color,
                'gate' => $c->gate,
                'device' => $c->device,
                'scanned_at' => $c->created_at?->toIso8601String(),
            ]);
    }

    private function ticketRejectionReason(Ticket $ticket, Event $event): ?string
    {
        if ($ticket->event_id !== $event->id) {
            return self::REJECT_WRONG_EVENT;
        }
        if ($ticket->status !== Ticket::STATUS_VALID) {
            return self::REJECT_VOID;
        }
        if ($ticket->order?->status !== OrderStatus::Paid) {
            return self::REJECT_UNPAID;
        }

        return null;
    }

    /** True when the same ticket was admitted within the rescan window. */
    private function isRescan(Ticket $ticket): bool
    {
        return CheckIn::where('ticket_id', $ticket->id)
            ->where('result', CheckIn::RESULT_ADMITTED)
            ->where('created_at', '>=', now()->subSeconds(self::RESCAN_SECONDS))
            ->exists();
    }

    private function logAdmission(Event $event, Ticket $ticket, ?Band $band, User $actor, ?string $device, ?string $gate): CheckIn
    {
        return CheckIn::create([
            'event_id' => $event->id,
            'ticket_id' => $ticket->id,
            'band_id' => $band?->id,
            'order_id' => $ticket->order_id,
            'session_id' => $ticket->session_id,
            'result' => CheckIn::RESULT_ADMITTED,
            'scanned_by' => $actor->id,
            'device' => $device,
            'gate' => $gate,
        ]);
    }

    private function logRejection(Event $event, ?Ticket $ticket, ?Band $band, ?int $orderId, string $reason, User $actor, ?string $device, ?string $gate): CheckIn
    {
        return CheckIn::create([
            'event_id' => $event->id,
            'ticket_id' => $ticket?->id,
            'band_id' => $band?->id,
            'order_id' => $orderId ?? $ticket?->order_id ?? $band?->ticket?->order_id,
            'session_id' => $ticket?->session_id ?? $band?->session_id,
            'result' => CheckIn::RESULT_REJECTED,
            'reject_reason' => $reason,
            'scanned_by' => $actor->id,
            'device' => $device,
            'gate' => $gate,
        ]);
    }

    private function generateTicketCode(): string
    {
        do {
            $code = 'TKT-'.strtoupper(Str::random(10));
        } while (Ticket::where('ticket_code', $code)->exists());

        return $code;
    }

    private function generateBandCode(): string
    {
        do {
            $code = 'NIPB-'.strtoupper(Str::random(10));
        } while (Band::where('code', $code)->exists());

        return $code;
    }
}
