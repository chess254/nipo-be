<?php

namespace App\Support;

use App\Models\Account;

/**
 * Canonical platform chart of accounts. Every journal line also carries
 * event_id, so per-event books are filtered views of these accounts —
 * no duplicate per-event account rows needed.
 *
 * ── Plain-English guide ──────────────────────────────────────────────
 * Account codes are the "addresses" money moves between. The first
 * digit is the account family:
 *
 *   1xxx  ASSETS       — value the platform owns (real cash collected)
 *   2xxx  LIABILITIES  — money the platform owes (to hosts, KRA, owners)
 *   4xxx  REVENUE      — money the platform earns (its profit)
 *   5xxx  EXPENSES     — money the platform spends (fees, refunds)
 *
 * Per-account cheat sheet (KES 10,000 ticket sale example):
 *
 *   1000  Mobile Money Collections   The actual cash that landed in
 *         M-Pesa/Airtel. Sale posts Dr 9,850 here (gross minus the
 *         ~1.5% processor fee — the fee never reaches your pocket).
 *
 *   5000  Payment Processing Fees    The ~KES 150 M-Pesa charged you.
 *         An expense: it reduces profit but isn't money you owe anyone.
 *
 *   1100  Host Settlements Payable   KES 9,500 owed to the event
 *         organizer until you pay them out (gross minus your 5%
 *         commission). A liability — it shrinks when a payout is paid.
 *
 *   4000  Commission Revenue         Your profit: 5% of gross, minus
 *         the 16% VAT portion. Sale posts Cr ~KES 420 here.
 *
 *   2300  VAT Payable                ~KES 80 of tax on your commission
 *         that you must remit to KRA. A liability, not profit.
 *
 *   1200  Payouts in Transit          Approved host payouts not yet
 *         confirmed settled out of mobile money. Dr on approval,
 *         Cr on settlement confirmation.
 *
 *   2000  Platform Equity            Owner's stake / retained earnings.
 *
 *   2400  Unearned Commission        Commission billed but not yet
 *         earned — used when revenue_recognition = accrual. Moves to
 *         4000 once the event's last session has ended.
 *
 *   4100  Service Fee Revenue        Future: non-ticket fees (e.g.
 *         featured listing, premium tools).
 *
 *   5100  Refunds & Credits          Money returned to fans.
 *
 *   5200  Event Expenses             Host-reported costs deducted
 *         from their payout (venue deposit, marketing…).
 *
 * Every journal entry must balance: total debits = total credits.
 * "Debit" = money came in / was consumed; "credit" = money is owed /
 * was earned. Posted entries are immutable — corrections are made by
 * posting a mirror-image reversing entry, never by editing.
 * ─────────────────────────────────────────────────────────────────
 */
class ChartOfAccounts
{
    /** @return array<int, array{code: string, name: string, type: string, description: string}> */
    public static function definitions(): array
    {
        return [
            ['code' => '1000', 'name' => 'Mobile Money Collections', 'type' => 'asset',
                'description' => 'Gross ticket revenue collected via M-Pesa / Airtel Money.'],
            ['code' => '1100', 'name' => 'Host Settlements Payable', 'type' => 'liability',
                'description' => 'Net amounts owed to event hosts after commission.'],
            ['code' => '1200', 'name' => 'Payouts in Transit', 'type' => 'liability',
                'description' => 'Approved host payouts not yet confirmed settled out of mobile money.'],
            ['code' => '2000', 'name' => 'Platform Equity', 'type' => 'equity',
                'description' => 'Owner equity / retained earnings.'],
            ['code' => '2300', 'name' => 'VAT Payable', 'type' => 'liability',
                'description' => 'VAT collected on platform commission, remitted to KRA.'],
            ['code' => '2400', 'name' => 'Unearned Commission', 'type' => 'liability',
                'description' => 'Commission deferred until the event occurs (accrual revenue recognition).'],
            ['code' => '4000', 'name' => 'Commission Revenue', 'type' => 'revenue',
                'description' => 'Platform commission earned on ticket sales (ex-VAT).'],
            ['code' => '4100', 'name' => 'Service Fee Revenue', 'type' => 'revenue',
                'description' => 'Other platform service fees.'],
            ['code' => '5000', 'name' => 'Payment Processing Fees', 'type' => 'expense',
                'description' => 'M-Pesa / Airtel / bank charges.'],
            ['code' => '5100', 'name' => 'Refunds & Credits', 'type' => 'expense',
                'description' => 'Ticket refunds issued to customers.'],
            ['code' => '5200', 'name' => 'Event Expenses', 'type' => 'expense',
                'description' => 'Host-reported event costs (venue, marketing, etc.).'],
        ];
    }

    /** Idempotent — safe to call on every posting. */
    public static function ensureSeeded(): void
    {
        foreach (self::definitions() as $def) {
            Account::updateOrCreate(['code' => $def['code']], $def);
        }
    }

    public static function find(string $code): Account
    {
        return Account::where('code', $code)->firstOrFail();
    }
}
