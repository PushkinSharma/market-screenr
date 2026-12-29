<?php

namespace App\Console\Commands;

use App\Services\MarketData\EventCalendarClient;
use Illuminate\Console\Command;

class SyncEventsCommand extends Command
{
    protected $signature = 'screener:sync-events';

    protected $description = 'Sync upcoming NSE board meetings, quarterly earnings, and candidate catalysts into /alerts';

    public function handle(EventCalendarClient $client): int
    {
        $count = $client->syncUpcoming();
        $this->info("Synced {$count} upcoming corporate events into /alerts.");

        return self::SUCCESS;
    }
}
