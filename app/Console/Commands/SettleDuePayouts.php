<?php

namespace App\Console\Commands;

use App\Services\PayoutService;
use Illuminate\Console\Command;

class SettleDuePayouts extends Command
{
    protected $signature = 'payouts:settle-due';

    protected $description = 'Auto-settle host payable balances whose settlement hold period has elapsed';

    public function handle(PayoutService $payouts): int
    {
        $settled = $payouts->settleDue();

        $this->info("Settled {$settled} payout(s).");

        return self::SUCCESS;
    }
}
