<?php

namespace App\Http\Controllers\Api;

use App\Dto\JournalEntryData;
use App\Http\Controllers\Api\Concerns\AuthorizesEventBooks;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreExpenseRequest;
use App\Http\Requests\Api\StoreJournalEntryRequest;
use App\Http\Resources\JournalEntryResource;
use App\Models\Event;
use App\Models\JournalEntry;
use App\Services\AccountingService;
use App\Services\LedgerService;
use App\Support\Settings;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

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

        $grossSales = (float) $event->orders()
            ->where('status', 'paid')
            ->sum('total');
        $refunded = (float) $event->orders()
            ->sum('refunded_amount');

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
            'gross_sales' => round($grossSales, 2),
            'refunded_amount' => round($refunded, 2),
            'net_sales' => round($grossSales - $refunded, 2),
        ]);
    }

    /** Paginated journal entries for the event. */
    public function ledger(Request $request, Event $event)
    {
        $this->guardBooks($request, $event);

        return JournalEntryResource::collection(
            $this->accounting->ledgerEntries(
                $event->id,
                $event->currency,
                $request->query('type'),
                $request->integer('session_id') ?: null,
                $request->query('from'),
                $request->query('to'),
            )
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

    /** Trial balance grouped per currency — never sums mixed currencies. */
    public function trialBalanceByCurrency(Request $request, Event $event): JsonResponse
    {
        $this->guardBooks($request, $event);

        return response()->json([
            'data' => collect($this->accounting->trialBalanceByCurrency($event->id))
                ->map(fn ($rows) => $rows->values()->all())
                ->all(),
        ]);
    }

    public function incomeStatement(Request $request, Event $event): JsonResponse
    {
        $this->guardBooks($request, $event);

        return response()->json(
            $this->accounting->incomeStatement(
                $event->id,
                $event->currency,
                $request->integer('session_id') ?: null,
            )
        );
    }

    /** Income statement grouped per currency. */
    public function incomeStatementByCurrency(Request $request, Event $event): JsonResponse
    {
        $this->guardBooks($request, $event);

        return response()->json([
            'data' => $this->accounting->incomeStatementByCurrency($event->id),
        ]);
    }

    /**
     * Printable settlement statement for the event — ?format=pdf
     * downloads a PDF, otherwise HTML with a print button.
     * ?from=&to= restricts orders, payouts, and journal lines.
     */
    public function statement(Request $request, Event $event)
    {
        $this->guardBooks($request, $event);
        $event->loadMissing('host');

        $from = $request->query('from');
        $to = $request->query('to');

        $accounts = $this->accounting->trialBalance($event->id, $event->currency)->values();

        $ordersQuery = $event->orders()
            ->where('status', 'paid')
            ->when($from, fn ($q) => $q->whereDate('paid_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('paid_at', '<=', $to));

        $gross = (clone $ordersQuery)->sum('total');
        $refunded = (float) $event->orders()
            ->when($from, fn ($q) => $q->whereDate('refunded_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('refunded_at', '<=', $to))
            ->sum('refunded_amount');

        $view = view('documents.statement', [
            'event' => $event,
            'accounts' => $accounts,
            'summary' => [
                'gross' => $gross - $refunded,
                'commission' => $this->ledger->balance('4000', $event->id, $event->currency),
                'host_payable' => $this->ledger->balance('1100', $event->id, $event->currency),
            ],
            'commissionPercent' => (float) Settings::get('accounting.commission_percent'),
            'payouts' => $event->payouts()
                ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to))
                ->latest()->get(),
            'from' => $from,
            'to' => $to,
        ]);

        if ($request->query('format') === 'pdf') {
            return Pdf::loadHTML($view->render())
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

    /** Platform-wide trial balance grouped by currency — admin only. */
    public function platformTrialBalanceByCurrency(Request $request): JsonResponse
    {
        $this->guardAdmin($request);

        $eventId = $request->integer('event_id') ?: null;

        return response()->json([
            'data' => collect($this->accounting->trialBalanceByCurrency($eventId))
                ->map(fn ($rows) => $rows->values()->all())
                ->all(),
        ]);
    }

    /** Platform trial balance as CSV download — admin only. */
    public function platformTrialBalanceCsv(Request $request): StreamedResponse
    {
        $this->guardAdmin($request);

        $csv = $this->accounting->trialBalanceCsv($request->integer('event_id') ?: null);

        return Response::streamDownload(function () use ($csv) {
            echo $csv;
        }, 'trial-balance.csv', ['Content-Type' => 'text/csv']);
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

    /** Platform income statement grouped by currency — admin only. */
    public function platformIncomeStatementByCurrency(Request $request): JsonResponse
    {
        $this->guardAdmin($request);

        return response()->json([
            'data' => $this->accounting->incomeStatementByCurrency(
                $request->integer('event_id') ?: null
            ),
        ]);
    }

    /** Aged payables report — admin only. */
    public function agedPayables(Request $request): JsonResponse
    {
        $this->guardAdmin($request);

        return response()->json($this->accounting->agedPayables());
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
            LedgerService::TYPE_ADJUSTMENT,
        );

        return JournalEntryResource::make($entry)->response()->setStatusCode(201);
    }

    /** Editable accounting settings with labels for the admin UI. */
    private const SETTING_DEFS = [
        'accounting.commission_percent' => [
            'label' => 'Commission percent',
            'param' => 'commission_percent',
            'description' => 'Percentage of each ticket sale kept by the platform. The remainder is owed to the host. Applied to new sales only.',
            'type' => 'number', 'min' => 0, 'max' => 100,
        ],
        'accounting.processor_fee_percent' => [
            'label' => 'Processor fee percent',
            'param' => 'processor_fee_percent',
            'description' => 'Estimated mobile-money collection cost (e.g. M-Pesa ~1.5%) borne by the platform. Posted to account 5000.',
            'type' => 'number', 'min' => 0, 'max' => 100,
        ],
        'accounting.vat_percent' => [
            'label' => 'VAT percent',
            'param' => 'vat_percent',
            'description' => 'VAT rate applied to commission revenue (Kenya 16%). Posted to account 2300 VAT Payable. Set 0 to disable.',
            'type' => 'number', 'min' => 0, 'max' => 100,
        ],
        'accounting.vat_inclusive' => [
            'label' => 'VAT treatment',
            'param' => 'vat_inclusive',
            'description' => 'exclusive: VAT is added on top of commission. inclusive: the commission figure already contains VAT — it is backed out instead. Applies to new sales only.',
            'type' => 'select', 'options' => ['exclusive', 'inclusive'],
        ],
        'accounting.revenue_recognition' => [
            'label' => 'Revenue recognition',
            'param' => 'revenue_recognition',
            'description' => 'cash: commission is earned at sale. accrual: commission sits in account 2400 Unearned Commission until the event ends, then moves to revenue via accounting:recognize-revenue.',
            'type' => 'select', 'options' => ['cash', 'accrual'],
        ],
        'accounting.payout_hold_days' => [
            'label' => 'Payout hold days',
            'param' => 'payout_hold_days',
            'description' => 'Days after the event\'s last session before host payouts unlock — covers refunds and chargebacks.',
            'type' => 'integer', 'min' => 0, 'max' => 365,
        ],
        'accounting.company.name' => [
            'label' => 'Company name',
            'param' => 'company_name',
            'description' => 'Legal entity name printed on receipts, invoices, and credit notes.',
            'type' => 'string', 'min' => null, 'max' => 120,
        ],
        'accounting.company.kra_pin' => [
            'label' => 'KRA PIN',
            'param' => 'company_kra_pin',
            'description' => 'Your Kenya Revenue Authority PIN — required on fiscal tax invoices.',
            'type' => 'string', 'min' => null, 'max' => 20,
        ],
        'accounting.company.address' => [
            'label' => 'Company address',
            'param' => 'company_address',
            'description' => 'Registered address shown on fiscal documents.',
            'type' => 'string', 'min' => null, 'max' => 255,
        ],
        'accounting.locked_through' => [
            'label' => 'Period locked through',
            'param' => 'locked_through',
            'description' => 'Accounting period lock — journal entries dated on or before this date are rejected. Leave empty for an open period.',
            'type' => 'date',
        ],
    ];

    /** Current accounting settings — admin only. */
    public function settings(Request $request): JsonResponse
    {
        $this->guardAdmin($request);

        return response()->json([
            'data' => collect(self::SETTING_DEFS)->map(fn ($def, $key) => [
                'key' => $key,
                ...$def,
                'value' => Settings::get($key),
            ])->values(),
        ]);
    }

    /** Update accounting settings — admin only. */
    public function updateSettings(Request $request): JsonResponse
    {
        $this->guardAdmin($request);

        // Request params are dot-free slugs ('commission_percent') mapped
        // back to dotted config keys — Laravel treats dots as nesting.
        $paramToKey = collect(self::SETTING_DEFS)
            ->mapWithKeys(fn ($def, $key) => [$def['param'] => $key])
            ->all();

        $rules = collect(self::SETTING_DEFS)->mapWithKeys(fn ($def) => [
            $def['param'] => [
                $def['type'] === 'select' ? 'string' : ($def['type'] === 'number' ? 'numeric' : ($def['type'] === 'integer' ? 'integer' : ($def['type'] === 'date' ? 'date' : 'string'))),
                'nullable',
                ...(($def['options'] ?? null) ? [Rule::in($def['options'])] : []),
                ...(($def['min'] ?? null) !== null ? ['min:'.$def['min']] : []),
                ...(($def['max'] ?? null) !== null ? ['max:'.$def['max']] : []),
            ],
        ])->all();

        $validated = $request->validate($rules);

        foreach ($validated as $param => $value) {
            $key = $paramToKey[$param] ?? null;
            if ($key) {
                Settings::set($key, $value ?? '');
            }
        }

        return $this->settings($request);
    }

    /** Admin reverses a posted entry via a mirror-image reversing entry. */
    public function reverseJournalEntry(Request $request, int $journalEntry): JsonResponse
    {
        $user = $this->guardAdmin($request);
        $entry = JournalEntry::findOrFail($journalEntry);

        $reversal = $this->ledger->reverse(
            $entry,
            $user,
            $request->validate(['reason' => ['nullable', 'string', 'max:255']])['reason'] ?? null,
        );

        return JournalEntryResource::make($reversal)->response()->setStatusCode(201);
    }
}
