<?php

namespace App\Console\Commands;

use App\Models\CandidateBrief;
use App\Models\Company;
use App\Models\Family\AlphaExperiment;
use App\Models\Family\FamilyHolding;
use App\Services\Family\FamilyDatabaseManager;
use App\Services\MarketData\BenchmarkSyncService;
use App\Services\MarketData\YahooFinanceClient;
use App\Services\MetricCalculator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class FamilySyncPricesCommand extends Command
{
    protected $signature = 'family:sync-prices {--skip-benchmark : Do not refresh Nifty 500 benchmark first}';

    protected $description = 'Fast Yahoo-only 2y price + technical indicator sync for all held family, Alpha Lab, and candidate symbols';

    public function handle(
        FamilyDatabaseManager $db,
        BenchmarkSyncService $benchmarks,
        YahooFinanceClient $yahoo,
        MetricCalculator $calculator,
    ): int {
        $db->ensureReady();

        if (! $this->option('skip-benchmark')) {
            $bench = $benchmarks->sync();
            $this->info("Benchmark synced: {$bench['symbol']} ({$bench['bars']} bars)");
        }

        $benchSeries = $benchmarks->series();
        $symbols = FamilyHolding::query()->distinct()->pluck('symbol');

        if (Schema::hasTable('candidate_briefs')) {
            $symbols = $symbols->merge(
                CandidateBrief::query()->where('is_active', true)->pluck('symbol')
            );
        }

        if (Schema::connection('family')->hasTable('alpha_experiments')) {
            $symbols = $symbols->merge(
                AlphaExperiment::query()->whereNotIn('status', ['closed', 'stopped_out'])->pluck('symbol')
            );
        }

        $symbols = $symbols->map(fn ($s) => strtoupper((string) $s))->unique()->values();

        if ($symbols->isEmpty()) {
            $this->warn('No family, Alpha Lab, or candidate symbols found. Run `php artisan family:import` first.');

            return self::SUCCESS;
        }

        $companies = Company::query()
            ->where('market', 'IN')
            ->whereIn('symbol', $symbols)
            ->orderBy('symbol')
            ->get();

        $this->info("Syncing 2y prices & technicals for {$companies->count()} unique portfolio, Alpha Lab & candidate symbols...");
        $yahoo->syncPriceHistoryBatch($companies, (int) config('market_screenr.sync.price_history_years', 2));
        $ok = 0;

        foreach ($companies as $company) {
            try {
                $metric = $calculator->recomputeFromStoredPrices($company, $benchSeries);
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
