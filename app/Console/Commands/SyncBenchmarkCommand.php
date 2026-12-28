<?php

namespace App\Console\Commands;

use App\Services\MarketData\BenchmarkSyncService;
use Illuminate\Console\Command;

class SyncBenchmarkCommand extends Command
{
    protected $signature = 'screener:sync-benchmark {--symbol= : Override benchmark symbol (default ^CRSLDX)} {--years=2}';

    protected $description = 'Sync Nifty 500 (^CRSLDX) daily bars from Yahoo Finance for true Relative Strength & Alpha tracking';

    public function handle(BenchmarkSyncService $benchmarks): int
    {
        $res = $benchmarks->sync(
            $this->option('symbol') ? (string) $this->option('symbol') : null,
            (int) $this->option('years'),
        );

        $this->info("Synced benchmark {$res['symbol']}: {$res['bars']} daily bars.");

        return self::SUCCESS;
    }
}
