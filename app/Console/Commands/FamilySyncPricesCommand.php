<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Family\FamilyHolding;
use App\Services\Family\FamilyDatabaseManager;
use App\Services\MarketData\BenchmarkSyncService;
use App\Services\MetricCalculator;
use Illuminate\Console\Command;

class FamilySyncPricesCommand extends Command
{
    protected $signature = 'family:sync-prices {--skip-benchmark : Do not refresh Nifty 500 benchmark first}';

    protected $description = 'Fast Yahoo-only 2y price + technical indicator sync for all held family symbols';

    public function handle(
        FamilyDatabaseManager $db,
        BenchmarkSyncService $benchmarks,
        MetricCalculator $calculator,
    ): int {
        $db->ensureReady();

        if (! $this->option('skip-benchmark')) {
            $bench = $benchmarks->sync();
            $this->info("Benchmark synced: {$bench['symbol']} ({$bench['bars']} bars)");
        }

        $benchSeries = $benchmarks->series();
        $symbols = FamilyHolding::query()->distinct()->pluck('symbol');

        if ($symbols->isEmpty()) {
            $this->warn('No family holdings found. Run `php artisan family:import` first.');

            return self::SUCCESS;
        }

        $companies = Company::query()
            ->where('market', 'IN')
            ->whereIn('symbol', $symbols)
            ->orderBy('symbol')
            ->get();

        $this->info("Syncing 2y prices & technicals for {$companies->count()} unique family symbols...");
        $ok = 0;

        foreach ($companies as $company) {
            try {
                $metric = $calculator->syncYahooAndCompute($company, $benchSeries);
                $price = $metric->current_price !== null ? number_format((float) $metric->current_price, 2) : '—';
                $rsi = $metric->rsi_14 !== null ? number_format((float) $metric->rsi_14, 1) : '—';
                $this->line(sprintf('  ✓ %-12s ₹%-9s RSI=%-5s stop=%s', $company->symbol, $price, $rsi, $metric->trailing_stop_signal ?? '—'));
                $ok++;
            } catch (\Throwable $e) {
                $this->warn("  ✗ {$company->symbol}: {$e->getMessage()}");
            }
        }

        $this->info("Synced {$ok}/{$companies->count()} symbols.");

        return self::SUCCESS;
    }
}
