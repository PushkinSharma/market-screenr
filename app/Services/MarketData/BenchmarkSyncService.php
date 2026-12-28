<?php

namespace App\Services\MarketData;

use App\Models\BenchmarkPrice;
use App\Support\SqliteDateUpsert;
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
    public function sync(?string $symbol = null, int $years = 2): array
    {
        $target = $symbol ?: $this->primarySymbol();
        $bars = $this->yahoo->fetchRawHistory($target, $years);

        if (empty($bars) && $target !== $this->fallbackSymbol()) {
            $target = $this->fallbackSymbol();
            $bars = $this->yahoo->fetchRawHistory($target, $years);
        }

        $count = 0;
        foreach ($bars as $bar) {
            if ($bar['close'] === null) {
                continue;
            }

            SqliteDateUpsert::updateOrCreate(
                BenchmarkPrice::class,
                ['symbol' => $target, 'trade_date' => $bar['date']],
                [
                    'open' => $bar['open'],
                    'high' => $bar['high'],
                    'low' => $bar['low'],
                    'close' => $bar['close'],
                    'volume' => $bar['volume'],
                ],
                'trade_date',
            );
            $count++;
        }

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
}
