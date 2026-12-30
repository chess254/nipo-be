<?php

namespace App\Support;

use App\Models\Account;

/**
 * Canonical platform chart of accounts. Every journal line also carries
 * event_id, so per-event books are filtered views of these accounts —
 * no duplicate per-event account rows needed.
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
            ['code' => '1200', 'name' => 'Customer Funds Held', 'type' => 'liability',
                'description' => 'Paid orders not yet settled to hosts (clearing).'],
            ['code' => '2000', 'name' => 'Platform Equity', 'type' => 'equity',
                'description' => 'Owner equity / retained earnings.'],
            ['code' => '2300', 'name' => 'VAT Payable', 'type' => 'liability',
                'description' => 'VAT collected on platform commission, remitted to KRA.'],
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
