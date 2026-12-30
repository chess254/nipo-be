<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Console\Command;

class ExpirePendingOrders extends Command
{
    protected $signature = 'orders:expire-pending {--minutes= : Minutes a pending order may sit before expiring (defaults to the reserve TTL)}';

    protected $description = 'Mark stale pending orders as failed so buyers can retry payment';

    public function handle(): int
    {
        $minutes = (int) ($this->option('minutes') ?? Order::RESERVE_TTL_MINUTES);
        $cutoff = now()->subMinutes($minutes);

        $expired = 0;

        Order::query()
            ->where('status', OrderStatus::Pending)
            ->where('created_at', '<', $cutoff)
            ->each(function (Order $order) use (&$expired) {
                // Guarded transition — skips any order settled mid-run
                if ($order->isPending()) {
                    $order->markAsFailed();
                    $expired++;
                }
            });

        $this->info("Expired {$expired} pending order(s) older than {$minutes} minutes.");

        return self::SUCCESS;
    }
}
