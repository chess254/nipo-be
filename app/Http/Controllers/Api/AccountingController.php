<?php

namespace App\Http\Controllers\Api;

use App\Dto\JournalEntryData;
use App\Http\Controllers\Api\Concerns\AuthorizesEventBooks;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreExpenseRequest;
use App\Http\Requests\Api\StoreJournalEntryRequest;
use App\Http\Resources\JournalEntryResource;
use App\Models\Event;
use App\Services\AccountingService;
use App\Services\LedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AccountingController extends Controller
{
    use AuthorizesEventBooks;

    public function __construct(
        private readonly AccountingService $accounting,
        private readonly LedgerService $ledger,
    ) {}

    /** Chart of accounts with balances scoped to this event. */
    public function index(Request $request, Event $event): JsonResponse
    {
        $this->guardBooks($request, $event);

        $rows = $this->accounting->trialBalance($event->id, $event->currency);

        return response()->json([
            'data' => $rows->map(fn ($r) => [
                'code' => $r['account']->code,
                'name' => $r['account']->name,
                'type' => $r['account']->type,
                'debit_total' => $r['debit'],
                'credit_total' => $r['credit'],
                'balance' => $r['balance'],
            ])->values(),
            'currency' => $event->currency,
            'host_payable' => $this->ledger->balance('1100', $event->id, $event->currency),
        ]);
    }

    /** Paginated journal entries for the event. */
    public function ledger(Request $request, Event $event)
    {
        $this->guardBooks($request, $event);

        return JournalEntryResource::collection(
            $this->accounting->ledgerEntries($event->id, $event->currency)
        );
    }

    public function trialBalance(Request $request, Event $event): JsonResponse
    {
        $this->guardBooks($request, $event);

        return response()->json([
            'data' => $this->accounting->trialBalance($event->id, $event->currency)->values(),
            'currency' => $event->currency,
        ]);
    }

    public function incomeStatement(Request $request, Event $event): JsonResponse
    {
        $this->guardBooks($request, $event);

        return response()->json($this->accounting->incomeStatement($event->id, $event->currency));
    }

    /**
     * Printable settlement statement for the event — ?format=pdf
     * downloads a PDF, otherwise HTML with a print button.
     */
    public function statement(Request $request, Event $event)
    {
        $this->guardBooks($request, $event);
        $event->loadMissing('host');

        $accounts = $this->accounting->trialBalance($event->id, $event->currency)->values();

        $gross = (float) $event->orders()
            ->whereIn('status', ['paid', 'refunded'])
            ->sum('total');
        $refunded = (float) $event->orders()
            ->where('status', 'refunded')
            ->sum('total');

        $view = view('documents.statement', [
            'event' => $event,
            'accounts' => $accounts,
            'summary' => [
                'gross' => $gross - $refunded,
                'commission' => $this->ledger->balance('4000', $event->id, $event->currency),
                'host_payable' => $this->ledger->balance('1100', $event->id, $event->currency),
            ],
            'commissionPercent' => (float) config('accounting.commission_percent'),
            'payouts' => $event->payouts()->latest()->get(),
        ]);

        if ($request->query('format') === 'pdf') {
            return \Barryvdh\DomPDF\Facade\Pdf::loadHTML($view->render())
                ->setPaper('a4')
                ->download("statement-{$event->id}.pdf");
        }

        return $view;
    }

    /** Host records an event expense — reduces their payable balance. */
    public function storeExpense(StoreExpenseRequest $request, Event $event): JsonResponse
    {
        $user = $this->guardBooks($request, $event);

        $entry = $this->ledger->recordExpense(
            $event,
            (float) $request->validated('amount'),
            $request->validated('description'),
            $user,
        );

        return JournalEntryResource::make($entry)->response()->setStatusCode(201);
    }

    /** Platform-wide trial balance — admin only. */
    public function platformTrialBalance(Request $request): JsonResponse
    {
        $this->guardAdmin($request);

        $eventId = $request->integer('event_id') ?: null;
        $currency = $request->query('currency');

        return response()->json([
            'data' => $this->accounting->trialBalance($eventId, $currency)->values(),
        ]);
    }

    /** Platform-wide income statement — admin only. */
    public function platformIncomeStatement(Request $request): JsonResponse
    {
        $this->guardAdmin($request);

        $eventId = $request->integer('event_id') ?: null;

        return response()->json(
            $this->accounting->incomeStatement($eventId, $request->query('currency'))
        );
    }

    /** Admin posts a manual journal entry (adjustments, corrections). */
    public function storeJournalEntry(StoreJournalEntryRequest $request): JsonResponse
    {
        $user = $this->guardAdmin($request);
        $data = JournalEntryData::fromArray($request->validated());
        $event = $data->eventId ? Event::findOrFail($data->eventId) : null;

        $entry = $this->ledger->post(
            $data->lines,
            $data->memo,
            $event,
            null,
            $user,
            $data->entryDate,
            $data->currency,
        );

        return JournalEntryResource::make($entry)->response()->setStatusCode(201);
    }
}
