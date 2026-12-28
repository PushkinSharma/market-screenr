<?php

namespace App\Jobs;

use App\Services\MarketData\BenchmarkSyncService;
use App\Services\SyncRunRecorder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncBenchmarkJob implements ShouldQueue
{
    use Queueable;

    public function handle(BenchmarkSyncService $benchmarks): void
    {
        $recorder = new SyncRunRecorder('benchmark_nifty500', 'IN');

        try {
            $res = $benchmarks->sync();
            $recorder->finish(
                $res['bars'] > 0 ? 'success' : 'failed',
                $res['bars'],
                $res['bars'],
                "Synced {$res['symbol']} ({$res['bars']} bars).",
            );
        } catch (\Throwable $e) {
            $recorder->finish('failed', 0, 0, $e->getMessage());
            throw $e;
        }
    }
}
