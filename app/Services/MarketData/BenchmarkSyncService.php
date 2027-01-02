<?php

namespace App\Services\MarketData;

use App\Models\BenchmarkPrice;
use App\Support\SqliteDateUpsert;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class BenchmarkSyncService
{
    public function __construct(
        private YahooFinanceClient $yahoo,
    ) {}

    public function primarySymbol(): string
    {
        return (string) config('market_screenr.benchmark.symbol', '^CRSLDX');
    }

    public function fallbackSymbol(): string
    {
        return (string) config('market_screenr.benchmark.fallback_symbol', '^NSEI');
    }

    /**
     * Sync Nifty 500 (^CRSLDX) daily bars from Yahoo Finance (falls back to ^NSEI).
     *
     * @return array{symbol: string, bars: int}
     */
    public function sync(?string $symbol = null, int $years = 2, bool $incremental = true): array
    {
        $target = $symbol ?: $this->primarySymbol();
        $range = $this->resolveSyncRange($target, $years, $incremental);
        $bars = $this->yahoo->fetchRawHistoryByRange($target, $range);

        if (empty($bars) && $target !== $this->fallbackSymbol()) {
            $target = $this->fallbackSymbol();
            $fallbackRange = $this->resolveSyncRange($target, $years, $incremental);
            $bars = $this->yahoo->fetchRawHistoryByRange($target, $fallbackRange);
        }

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

        $count = SqliteDateUpsert::bulkUpsertByDate(
            BenchmarkPrice::class,
            ['symbol' => $target],
            $rows,
            'trade_date',
            ['open', 'high', 'low', 'close', 'volume'],
        );

        return ['symbol' => $target, 'bars' => $count];
    }

    /**
     * @return Collection<int, BenchmarkPrice>
     */
    public function series(?string $symbol = null): Collection
    {
        $target = $symbol ?: $this->primarySymbol();

        $series = BenchmarkPrice::query()
            ->where('symbol', $target)
            ->orderBy('trade_date')
            ->get();

        if ($series->isEmpty() && $target !== $this->fallbackSymbol()) {
            return BenchmarkPrice::query()
                ->where('symbol', $this->fallbackSymbol())
                ->orderBy('trade_date')
                ->get();
        }

        return $series;
    }

    public function latestClose(?string $symbol = null): ?float
    {
        $row = $this->series($symbol)->last();

        return $row?->close !== null ? (float) $row->close : null;
    }

    public function closeOnOrBefore(string $date, ?string $symbol = null): ?float
    {
        $target = $symbol ?: $this->primarySymbol();

        $row = BenchmarkPrice::query()
            ->where('symbol', $target)
            ->whereDate('trade_date', '<=', $date)
            ->orderByDesc('trade_date')
            ->first();

        if (! $row && $target !== $this->fallbackSymbol()) {
            $row = BenchmarkPrice::query()
                ->where('symbol', $this->fallbackSymbol())
                ->whereDate('trade_date', '<=', $date)
                ->orderByDesc('trade_date')
                ->first();
        }

        return $row?->close !== null ? (float) $row->close : null;
    }

    private function resolveSyncRange(string $symbol, int $years, bool $incremental): string
    {
        $defaultRange = match (true) {
            $years >= 10 => '10y',
            $years >= 5 => '5y',
            $years >= 2 => '2y',
            default => '1y',
        };

        if (! $incremental) {
            return $defaultRange;
        }

        $stats = BenchmarkPrice::query()
            ->where('symbol', $symbol)
            ->selectRaw('COUNT(*) as bar_count, MAX(trade_date) as last_date')
            ->first();

        if ($stats && (int) $stats->bar_count >= 250 && $stats->last_date) {
            $ageDays = (int) Carbon::parse((string) $stats->last_date)->startOfDay()->diffInDays(today(), false);
            if ($ageDays <= 5) {
                return '5d';
            }
            if ($ageDays <= 25) {
                return '1mo';
            }
        }

        return $defaultRange;
    }
}
