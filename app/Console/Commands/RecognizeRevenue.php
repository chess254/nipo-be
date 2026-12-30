<?php

namespace App\Console\Commands;

use App\Models\Event;
use App\Services\LedgerService;
use Illuminate\Console\Command;

class RecognizeRevenue extends Command
{
    protected $signature = 'accounting:recognize-revenue {--event= : Only recognize for a single event id}';

    protected $description = 'Move deferred commission (2400) into earned revenue (4000) for ended events';

    public function handle(LedgerService $ledger): int
    {
        $query = Event::query()->orderBy('id');

        if ($id = $this->option('event')) {
            $query->whereKey($id);
        }

        $recognized = 0;

        $query->chunkById(50, function ($events) use ($ledger, &$recognized) {
            foreach ($events as $event) {
                if ($ledger->recognizeRevenue($event)) {
                    $recognized++;
                }
            }
        });

        $this->info("Recognized revenue for {$recognized} event(s).");

        return self::SUCCESS;
    }
}
