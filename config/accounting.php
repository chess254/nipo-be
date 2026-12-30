<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Platform commission
    |--------------------------------------------------------------------------
    |
    | Percentage of each ticket sale retained by the platform. The remainder
    | accrues to the event host's payable balance for settlement.
    |
    */

    'commission_percent' => env('NIPO_COMMISSION_PERCENT', 5),

    /*
    |--------------------------------------------------------------------------
    | Payment processing fee
    |--------------------------------------------------------------------------
    |
    | Estimated mobile-money collection cost borne by the platform
    | (M-Pesa ~1.5%). Posted to account 5000 on each sale.
    |
    */

    'processor_fee_percent' => env('NIPO_PROCESSOR_FEE_PERCENT', 1.5),

    /*
    |--------------------------------------------------------------------------
    | VAT on platform fees
    |--------------------------------------------------------------------------
    |
    | Kenya VAT rate applied to commission revenue. Posted to account 2300
    | VAT Payable. Set to 0 to disable.
    |
    */

    'vat_percent' => env('NIPO_VAT_PERCENT', 16),

    /*
    |--------------------------------------------------------------------------
    | Settlement hold period
    |--------------------------------------------------------------------------
    |
    | Days after the event date during which host payouts are blocked
    | (covers refunds/chargebacks). 0 = payable immediately.
    |
    */

    'payout_hold_days' => env('NIPO_PAYOUT_HOLD_DAYS', 7),

    /*
    |--------------------------------------------------------------------------
    | Accounting period lock
    |--------------------------------------------------------------------------
    |
    | Entries dated on or before this date are rejected — set after
    | period close. Null = no lock.
    |
    */

    'locked_through' => env('ACCOUNTING_LOCKED_THROUGH'),

    /*
    |--------------------------------------------------------------------------
    | Company details for fiscal documents
    |--------------------------------------------------------------------------
    */

    'company' => [
        'name' => env('NIPO_COMPANY_NAME', 'Nipo Ltd'),
        'kra_pin' => env('NIPO_COMPANY_KRA_PIN'),
        'address' => env('NIPO_COMPANY_ADDRESS'),
    ],

];
