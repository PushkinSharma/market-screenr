<?php

namespace App\Services;

use App\Models\BenchmarkPrice;
use App\Models\Company;
use App\Models\CompanyMetric;
use App\Models\MetricHistory;
use App\Models\PriceHistory;
use App\Services\MarketData\BenchmarkSyncService;
use App\Services\MarketData\NseArchiveClient;
use App\Services\MarketData\YahooFinanceClient;
use App\Services\Technicals\StageSetupDetector;
use App\Services\Technicals\TechnicalIndicatorCalculator;
use App\Support\SqliteDateUpsert;
use Illuminate\Support\Collection;

class MetricCalculator
{
    public function __construct(
        private YahooFinanceClient $yahoo,
        private NseArchiveClient $nseArchives,
        private TechnicalIndicatorCalculator $technicals,
        private StageSetupDetector $stageDetector,
        private BenchmarkSyncService $benchmarks,
    ) {}

    public function computeAndStore(Company $company, bool $includeNseArchive = true): CompanyMetric
    {
        if ($includeNseArchive) {
            $this->nseArchives->syncLatestPriceHistory($company);
        }

        $this->yahoo->syncPriceHistory($company, (int) config('market_screenr.sync.price_history_years', 2));

        return $this->recomputeFromStoredPrices($company);
    }

    /**
     * Fast price-only sync (Yahoo 2y history + technical indicators) without Screener.in scraping.
     */
    public function syncYahooAndCompute(Company $company, ?Collection $benchmarkPrices = null): CompanyMetric
    {
        $this->yahoo->syncPriceHistory($company, (int) config('market_screenr.sync.price_history_years', 2));

        return $this->recomputeFromStoredPrices($company, $benchmarkPrices);
    }

    /**
     * Recompute drawdown, technicals, true RS vs Nifty 500, and Stage-2 setup from stored PriceHistory.
     *
     * @param  Collection<int, BenchmarkPrice>|null  $benchmarkPrices
     */
    public function recomputeFromStoredPrices(Company $company, ?Collection $benchmarkPrices = null): CompanyMetric
    {
        $prices = PriceHistory::query()
            ->where('company_id', $company->id)
            ->orderBy('trade_date')
            ->get();

        $benchSeries = $benchmarkPrices ?? $this->benchmarks->series();

        $drawdown = $this->computeDrawdownMetrics($prices);
        $momentum = $this->technicals->calculate($prices, $benchSeries);
        $setup = $this->stageDetector->detect(array_merge($drawdown, $momentum));

        unset($momentum['_prior_20_high']);

        $valuationPercentile = $this->computeValuationPercentile($company);

        $attrs = array_merge($drawdown, $momentum, $setup, [
            'valuation_percentile' => $valuationPercentile,
        ]);

        // Preserve previously synced valuation_percentile if own-history series isn't available yet
        if ($valuationPercentile === null) {
            unset($attrs['valuation_percentile']);
        }

        /** @var CompanyMetric $metric */
        $metric = SqliteDateUpsert::updateOrCreate(
            CompanyMetric::class,
            ['company_id' => $company->id, 'as_of_date' => today()->toDateString()],
            array_filter($attrs, fn ($v) => $v !== null),
            'as_of_date',
        );

        return $metric;
    }

    /**
     * @param  Collection<int, PriceHistory>  $prices
     * @return array<string, float|null>
     */
    private function computeDrawdownMetrics(Collection $prices): array
    {
        if ($prices->isEmpty()) {
            return [];
        }

        $latest = $prices->last();
        $currentPrice = (float) $latest->close;

        $week52 = $prices->where('trade_date', '>=', now()->subYear());
        $week52High = $week52->max('high') ?? $currentPrice;
        $week52Low = $week52->min('low') ?? $currentPrice;

        $ath = (float) $prices->max('high');
        $atl = (float) $prices->min('low');

        $pctBelowAth = $ath > 0 ? round((($ath - $currentPrice) / $ath) * 100, 2) : null;
        $pctAboveAtl = $atl > 0 ? round((($currentPrice - $atl) / $atl) * 100, 2) : null;

        $range = $ath - $atl;
        $drawdownPercentile = $range > 0
            ? round((($currentPrice - $atl) / $range) * 100, 2)
            : null;

        return [
            'current_price' => $currentPrice,
            'week_52_high' => (float) $week52High,
            'week_52_low' => (float) $week52Low,
            'ath_price' => $ath,
            'atl_price' => $atl,
            'pct_below_ath' => $pctBelowAth,
            'pct_above_atl' => $pctAboveAtl,
            'drawdown_percentile_10y' => $drawdownPercentile,
        ];
    }

    /**
     * Own-history P/E percentile: lower = cheaper vs this stock's past.
     */
    private function computeValuationPercentile(Company $company): ?float
    {
        $peHistory = MetricHistory::query()
            ->where('company_id', $company->id)
            ->where('metric_key', 'pe')
            ->whereIn('period_type', ['annual', 'quarterly'])
            ->orderBy('period_date')
            ->pluck('value')
            ->filter(fn ($v) => $v > 0)
            ->values();

        if ($peHistory->count() < 3) {
            return null;
        }

        $currentPe = $company->latestMetric?->current_pe;
        if ($currentPe === null || $currentPe <= 0) {
            return null;
        }

        $below = $peHistory->filter(fn ($v) => $v < $currentPe)->count();

        return round(($below / $peHistory->count()) * 100, 2);
    }

    /**
     * Compute CAGR from a series of values.
     *
     * @param  array<int, float>  $values  oldest to newest
     */
    public static function cagr(array $values, int $years): ?float
    {
        if (count($values) < 2 || $years <= 0) {
            return null;
        }

        $start = reset($values);
        $end = end($values);

        if ($start <= 0 || $end <= 0) {
            return null;
        }

        return (pow($end / $start, 1 / $years) - 1) * 100;
    }
}
