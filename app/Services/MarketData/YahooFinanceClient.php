<?php

namespace App\Services\MarketData;

use App\Models\Company;
use App\Models\PriceHistory;
use App\Support\SqliteDateUpsert;
use Carbon\Carbon;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class YahooFinanceClient
{
    /**
     * Fetch daily OHLCV bars for any raw Yahoo symbol (e.g. RELIANCE.NS, NSE.BO, ^CRSLDX).
     *
     * @return array<int, array{date: string, open: float|null, high: float|null, low: float|null, close: float|null, volume: int|null}>
     */
    public function fetchRawHistory(string $yahooSymbol, int $years = 2): array
    {
        $range = $this->yearsToRange($years);

        return $this->fetchRawHistoryByRange($yahooSymbol, $range);
    }

    /**
     * Fetch daily OHLCV bars for any raw Yahoo symbol using an explicit Yahoo range (e.g. 5d, 1mo, 2y).
     *
     * @return array<int, array{date: string, open: float|null, high: float|null, low: float|null, close: float|null, volume: int|null}>
     */
    public function fetchRawHistoryByRange(string $yahooSymbol, string $range): array
    {
        try {
            $response = Http::connectTimeout(config('market_screenr.http.connect_timeout'))
                ->timeout(config('market_screenr.http.timeout'))
                ->withHeaders(['User-Agent' => config('market_screenr.nse.user_agent')])
                ->get(config('market_screenr.yahoo.base_url').'/'.rawurlencode($yahooSymbol), [
                    'interval' => '1d',
                    'range' => $range,
                ]);

            if ($response->failed()) {
                Log::warning('Yahoo history failed', ['symbol' => $yahooSymbol, 'status' => $response->status()]);

                return [];
            }
        } catch (\Throwable $e) {
            Log::warning('Yahoo history exception', ['symbol' => $yahooSymbol, 'error' => $e->getMessage()]);

            return [];
        }

        return $this->parseChartResponse($response);
    }

    private function yearsToRange(int $years): string
    {
        return match (true) {
            $years >= 10 => '10y',
            $years >= 5 => '5y',
            $years >= 2 => '2y',
            default => '1y',
        };
    }

    /**
     * @return array<int, array{date: string, open: float|null, high: float|null, low: float|null, close: float|null, volume: int|null}>
     */
    public function history(Company $company, int $years = 2): array
    {
        $symbol = $company->yahoo_symbol ?: $this->resolveYahooSymbol($company);
        $bars = $this->fetchRawHistory($symbol, $years);

        // Automatic BSE (.BO) fallback for BSE-only / SME Indian listings when .NS returns empty
        if (empty($bars) && $company->market === 'IN' && str_ends_with($symbol, '.NS')) {
            $bseSymbol = substr($symbol, 0, -3).'.BO';
            $bars = $this->fetchRawHistory($bseSymbol, $years);
            if (! empty($bars)) {
                $company->update(['yahoo_symbol' => $bseSymbol]);
            }
        }

        return $bars;
    }

    /**
     * Lightweight valuation snapshot from Yahoo chart meta (works on Cloud when NSE is blocked).
     *
     * @return array<string, float>
     */
    public function fetchValuationSnapshot(Company $company): array
    {
        $symbol = $company->yahoo_symbol ?: $this->resolveYahooSymbol($company);
        $snapshot = $this->fetchRawValuationSnapshot($symbol);

        if (empty($snapshot) && $company->market === 'IN' && str_ends_with($symbol, '.NS')) {
            $bseSymbol = substr($symbol, 0, -3).'.BO';
            $snapshot = $this->fetchRawValuationSnapshot($bseSymbol);
            if (! empty($snapshot)) {
                $company->update(['yahoo_symbol' => $bseSymbol]);
            }
        }

        return $snapshot;
    }

    /**
     * @return array<string, float>
     */
    private function fetchRawValuationSnapshot(string $symbol): array
    {
        try {
            $response = Http::connectTimeout(config('market_screenr.http.connect_timeout'))
                ->timeout(config('market_screenr.http.timeout'))
                ->withHeaders(['User-Agent' => config('market_screenr.nse.user_agent')])
                ->get(config('market_screenr.yahoo.base_url').'/'.rawurlencode($symbol), [
                    'interval' => '1d',
                    'range' => '5d',
                ]);

            if ($response->failed()) {
                return [];
            }

            $meta = $response->json('chart.result.0.meta', []);

            return array_filter([
                'current_price' => isset($meta['regularMarketPrice']) ? (float) $meta['regularMarketPrice'] : null,
                'current_pe' => isset($meta['trailingPE']) && is_numeric($meta['trailingPE']) ? (float) $meta['trailingPE'] : null,
                'current_pb' => isset($meta['priceToBook']) && is_numeric($meta['priceToBook']) ? (float) $meta['priceToBook'] : null,
                'week_52_high' => isset($meta['fiftyTwoWeekHigh']) ? (float) $meta['fiftyTwoWeekHigh'] : null,
                'week_52_low' => isset($meta['fiftyTwoWeekLow']) ? (float) $meta['fiftyTwoWeekLow'] : null,
            ], fn ($v) => $v !== null);
        } catch (\Throwable $e) {
            Log::warning('Yahoo valuation snapshot failed', ['symbol' => $symbol, 'error' => $e->getMessage()]);

            return [];
        }
    }

    public function syncPriceHistory(Company $company, int $years = 2, bool $incremental = true): int
    {
        $range = $incremental
            ? $this->resolveIncrementalRange($company->id, $years)
            : $this->yearsToRange($years);

        $symbol = $company->yahoo_symbol ?: $this->resolveYahooSymbol($company);
        $bars = $this->fetchRawHistoryByRange($symbol, $range);

        if (empty($bars) && $company->market === 'IN' && str_ends_with($symbol, '.NS')) {
            $bseSymbol = substr($symbol, 0, -3).'.BO';
            $bars = $this->fetchRawHistoryByRange($bseSymbol, $range);
            if (! empty($bars)) {
                $company->update(['yahoo_symbol' => $bseSymbol]);
            }
        }

        return $this->storeBars($company, $bars);
    }

    /**
     * Concurrently fetch OHLCV bars for many companies via Http::pool() and bulk-upsert them.
     * When $incremental is true, stocks that already have >=250 recent bars only fetch 5d/1mo
     * instead of re-downloading 2 full years of history.
     *
     * @param  Collection<int, Company>  $companies
     * @return array<int, int> Map of company_id => bars_upserted
     */
    public function syncPriceHistoryBatch(Collection $companies, int $years = 2, int $concurrency = 10, bool $incremental = true): array
    {
        if ($companies->isEmpty()) {
            return [];
        }

        $defaultRange = $this->yearsToRange($years);
        $rangeByCompanyId = $incremental
            ? $this->resolveIncrementalRangesForBatch($companies->pluck('id')->all(), $defaultRange)
            : [];

        $baseUrl = config('market_screenr.yahoo.base_url');
        $connectTimeout = config('market_screenr.http.connect_timeout');
        $timeout = config('market_screenr.http.timeout');
        $userAgent = config('market_screenr.nse.user_agent');

        $results = [];

        foreach ($companies->chunk(max(1, $concurrency)) as $chunk) {
            $symbolMap = [];
            foreach ($chunk as $company) {
                $symbolMap[$company->id] = $company->yahoo_symbol ?: $this->resolveYahooSymbol($company);
            }

            $responses = Http::pool(function (Pool $pool) use ($chunk, $symbolMap, $rangeByCompanyId, $defaultRange, $baseUrl, $connectTimeout, $timeout, $userAgent) {
                foreach ($chunk as $company) {
                    $sym = $symbolMap[$company->id];
                    $pool->as((string) $company->id)
                        ->connectTimeout($connectTimeout)
                        ->timeout($timeout)
                        ->withHeaders(['User-Agent' => $userAgent])
                        ->get($baseUrl.'/'.rawurlencode($sym), [
                            'interval' => '1d',
                            'range' => $rangeByCompanyId[$company->id] ?? $defaultRange,
                        ]);
                }
            });

            $bseFallback = [];
            foreach ($chunk as $company) {
                $resp = $responses[(string) $company->id] ?? null;
                $bars = $this->parseChartResponse($resp);

                if (empty($bars) && $company->market === 'IN' && str_ends_with($symbolMap[$company->id], '.NS')) {
                    $bseFallback[] = $company;

                    continue;
                }

                $results[$company->id] = $this->storeBars($company, $bars);
            }

            // Pooled BSE (.BO) fallback for any Indian symbols whose .NS ticker returned empty
            if (! empty($bseFallback)) {
                $bseResponses = Http::pool(function (Pool $pool) use ($bseFallback, $symbolMap, $rangeByCompanyId, $defaultRange, $baseUrl, $connectTimeout, $timeout, $userAgent) {
                    foreach ($bseFallback as $company) {
                        $bseSym = substr($symbolMap[$company->id], 0, -3).'.BO';
                        $pool->as((string) $company->id)
                            ->connectTimeout($connectTimeout)
                            ->timeout($timeout)
                            ->withHeaders(['User-Agent' => $userAgent])
                            ->get($baseUrl.'/'.rawurlencode($bseSym), [
                                'interval' => '1d',
                                'range' => $rangeByCompanyId[$company->id] ?? $defaultRange,
                            ]);
                    }
                });

                foreach ($bseFallback as $company) {
                    $resp = $bseResponses[(string) $company->id] ?? null;
                    $bars = $this->parseChartResponse($resp);
                    if (! empty($bars)) {
                        $bseSym = substr($symbolMap[$company->id], 0, -3).'.BO';
                        $company->update(['yahoo_symbol' => $bseSym]);
                    }
                    $results[$company->id] = $this->storeBars($company, $bars);
                }
            }
        }

        return $results;
    }

    private function resolveIncrementalRange(int $companyId, int $years): string
    {
        $defaultRange = $this->yearsToRange($years);
        $map = $this->resolveIncrementalRangesForBatch([$companyId], $defaultRange);

        return $map[$companyId] ?? $defaultRange;
    }

    /**
     * One grouped query determines whether each company already has deep history (>=250 bars)
     * so daily refreshes only request 5d or 1mo instead of re-downloading 2y (~500 bars).
     *
     * @param  array<int, int>  $companyIds
     * @return array<int, string>
     */
    private function resolveIncrementalRangesForBatch(array $companyIds, string $defaultRange): array
    {
        if (empty($companyIds)) {
            return [];
        }

        $stats = PriceHistory::query()
            ->whereIn('company_id', $companyIds)
            ->selectRaw('company_id, COUNT(*) as bar_count, MAX(trade_date) as last_date')
            ->groupBy('company_id')
            ->get();

        $ranges = [];
        $today = today();

        foreach ($stats as $row) {
            $count = (int) $row->bar_count;
            $lastDate = $row->last_date ? Carbon::parse((string) $row->last_date)->startOfDay() : null;

            if ($count >= 250 && $lastDate !== null) {
                $ageDays = (int) $lastDate->diffInDays($today, false);
                if ($ageDays <= 5) {
                    $ranges[(int) $row->company_id] = '5d';

                    continue;
                }
                if ($ageDays <= 25) {
                    $ranges[(int) $row->company_id] = '1mo';

                    continue;
                }
            }

            $ranges[(int) $row->company_id] = $defaultRange;
        }

        return $ranges;
    }

    /**
     * @param  array<int, array{date: string, open: float|null, high: float|null, low: float|null, close: float|null, volume: int|null}>  $bars
     */
    private function storeBars(Company $company, array $bars): int
    {
        $rows = [];
        foreach ($bars as $bar) {
            if ($bar['close'] === null) {
                continue;
            }

            $rows[] = [
                'trade_date' => $bar['date'],
                'open' => $bar['open'],
                'high' => $bar['high'],
                'low' => $bar['low'],
                'close' => $bar['close'],
                'volume' => $bar['volume'],
            ];
        }

        return SqliteDateUpsert::bulkUpsertByDate(
            PriceHistory::class,
            ['company_id' => $company->id],
            $rows,
            'trade_date',
            ['open', 'high', 'low', 'close', 'volume'],
        );
    }

    /**
     * @return array<int, array{date: string, open: float|null, high: float|null, low: float|null, close: float|null, volume: int|null}>
     */
    private function parseChartResponse(mixed $response): array
    {
        if (! $response instanceof Response || $response->failed()) {
            return [];
        }

        $result = $response->json('chart.result.0', []);
        $timestamps = $result['timestamp'] ?? [];
        $quotes = $result['indicators']['quote'][0] ?? [];

        $bars = [];
        foreach ($timestamps as $i => $ts) {
            $bars[] = [
                'date' => Carbon::createFromTimestamp($ts)->toDateString(),
                'open' => $quotes['open'][$i] ?? null,
                'high' => $quotes['high'][$i] ?? null,
                'low' => $quotes['low'][$i] ?? null,
                'close' => $quotes['close'][$i] ?? null,
                'volume' => $quotes['volume'][$i] ?? null,
            ];
        }

        return $bars;
    }

    private function resolveYahooSymbol(Company $company): string
    {
        return match ($company->market) {
            'IN' => "{$company->symbol}.NS",
            default => $company->symbol,
        };
    }
}
