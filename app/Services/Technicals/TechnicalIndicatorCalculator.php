<?php

namespace App\Services\Technicals;

use App\Models\BenchmarkPrice;
use App\Models\PriceHistory;
use Illuminate\Support\Collection;

class TechnicalIndicatorCalculator
{
    /**
     * Compute technical indicators, moving averages, Wilder RSI(14), MACD(12,26,9),
     * volume dry-up, 50-DMA trailing stop, and true Relative Strength vs benchmark.
     *
     * @param  Collection<int, PriceHistory>  $prices  Ordered oldest -> newest
     * @param  Collection<int, BenchmarkPrice>|null  $benchmarkPrices  Ordered oldest -> newest
     * @return array<string, mixed>
     */
    public function calculate(Collection $prices, ?Collection $benchmarkPrices = null): array
    {
        $valid = $prices->filter(fn ($p) => $p->close !== null && (float) $p->close > 0)->values();
        $count = $valid->count();

        if ($count === 0) {
            return [];
        }

        $closes = $valid->map(fn ($p) => (float) $p->close)->all();
        $highs = $valid->map(fn ($p) => (float) ($p->high ?? $p->close))->all();
        $volumes = $valid->map(fn ($p) => (int) ($p->volume ?? 0))->all();
        $dates = $valid->map(fn ($p) => $p->trade_date instanceof \DateTimeInterface
            ? $p->trade_date->format('Y-m-d')
            : (string) $p->trade_date)->all();

        $latest = $closes[$count - 1];
        $dma20 = $this->sma($closes, 20);
        $dma50 = $this->sma($closes, 50);
        $dma100 = $this->sma($closes, 100);
        $dma200 = $this->sma($closes, 200);

        $distanceFrom50 = ($dma50 !== null && $dma50 > 0)
            ? round((($latest - $dma50) / $dma50) * 100, 2)
            : null;
        $distanceFrom200 = ($dma200 !== null && $dma200 > 0)
            ? round((($latest - $dma200) / $dma200) * 100, 2)
            : null;

        $dma200Slope20d = null;
        if ($count >= 220 && $dma200 !== null) {
            $dma200Earlier = $this->sma(array_slice($closes, 0, $count - 20), 200);
            if ($dma200Earlier !== null && $dma200Earlier > 0) {
                $dma200Slope20d = round((($dma200 - $dma200Earlier) / $dma200Earlier) * 100, 2);
            }
        }

        $rsi14 = $this->wilderRsi($closes, 14);
        $macd = $this->macd($closes, 12, 26, 9);

        $volumeSpike = null;
        $volumeDryup = null;
        if ($count >= 20) {
            $avgVol20 = array_sum(array_slice($volumes, -20)) / 20;
            $avgVol5 = array_sum(array_slice($volumes, -5)) / 5;
            if ($avgVol20 > 0) {
                $volumeSpike = round($volumes[$count - 1] / $avgVol20, 2);
                $volumeDryup = round($avgVol5 / $avgVol20, 2);
            }
        }

        $consecutiveBelow50 = $this->consecutiveClosesBelowSma($closes, 50);
        $trailingStopSignal = $this->trailingStopSignal($latest, $dma50, $distanceFrom50);

        // Raw 52W return kept for backward compatibility
        $rs52w = null;
        if ($count >= 2) {
            $yearIdx = max(0, $count - 252);
            $yearAgo = $closes[$yearIdx];
            if ($yearAgo > 0) {
                $rs52w = round((($latest - $yearAgo) / $yearAgo) * 100, 2);
            }
        }

        $rsBenchmark = $this->relativeStrengthVsBenchmark($dates, $closes, $benchmarkPrices);

        // Latest delivery_pct from NSE archive if present
        $latestDelivery = $valid->last()->delivery_pct;

        $prior20High = $count >= 21 ? max(array_slice($highs, -21, 20)) : null;

        return array_merge([
            'dma_20' => $dma20 !== null ? round($dma20, 4) : null,
            'dma_50' => $dma50 !== null ? round($dma50, 4) : null,
            'dma_100' => $dma100 !== null ? round($dma100, 4) : null,
            'dma_200' => $dma200 !== null ? round($dma200, 4) : null,
            'distance_from_dma_50_pct' => $distanceFrom50,
            'distance_from_dma_200_pct' => $distanceFrom200,
            'dma_200_slope_20d' => $dma200Slope20d,
            'rsi_14' => $rsi14,
            'macd_line' => $macd['line'],
            'macd_signal' => $macd['signal'],
            'macd_histogram' => $macd['histogram'],
            'macd_curl' => $macd['curl'],
            'volume_spike_ratio' => $volumeSpike,
            'volume_dryup_ratio' => $volumeDryup,
            'consecutive_closes_below_dma_50' => $consecutiveBelow50,
            'trailing_stop_signal' => $trailingStopSignal,
            'rs_52w' => $rs52w,
            'delivery_pct' => $latestDelivery !== null ? (float) $latestDelivery : null,
            '_prior_20_high' => $prior20High,
        ], $rsBenchmark);
    }

    /**
     * @param  array<int, float>  $values
     */
    public function sma(array $values, int $period): ?float
    {
        $n = count($values);
        if ($n < $period || $period <= 0) {
            return null;
        }

        return array_sum(array_slice($values, -$period)) / $period;
    }

    /**
     * True Wilder's RSI(14) smoothing.
     *
     * @param  array<int, float>  $closes
     */
    public function wilderRsi(array $closes, int $period = 14): ?float
    {
        $n = count($closes);
        if ($n <= $period) {
            return null;
        }

        $gainSum = 0.0;
        $lossSum = 0.0;

        for ($i = 1; $i <= $period; $i++) {
            $diff = $closes[$i] - $closes[$i - 1];
            if ($diff > 0) {
                $gainSum += $diff;
            } else {
                $lossSum += abs($diff);
            }
        }

        $avgGain = $gainSum / $period;
        $avgLoss = $lossSum / $period;

        for ($i = $period + 1; $i < $n; $i++) {
            $diff = $closes[$i] - $closes[$i - 1];
            $gain = $diff > 0 ? $diff : 0.0;
            $loss = $diff < 0 ? abs($diff) : 0.0;

            $avgGain = (($avgGain * ($period - 1)) + $gain) / $period;
            $avgLoss = (($avgLoss * ($period - 1)) + $loss) / $period;
        }

        if ($avgLoss == 0.0) {
            return $avgGain == 0.0 ? 50.0 : 100.0;
        }

        $rs = $avgGain / $avgLoss;

        return round(100.0 - (100.0 / (1.0 + $rs)), 2);
    }

    /**
     * EMA(12, 26, 9) MACD + Histogram curl detection.
     *
     * @param  array<int, float>  $closes
     * @return array{line: ?float, signal: ?float, histogram: ?float, curl: ?string}
     */
    public function macd(array $closes, int $fast = 12, int $slow = 26, int $signalPeriod = 9): array
    {
        $n = count($closes);
        if ($n < $slow + $signalPeriod) {
            return ['line' => null, 'signal' => null, 'histogram' => null, 'curl' => null];
        }

        $emaFast = $this->emaSeries($closes, $fast);
        $emaSlow = $this->emaSeries($closes, $slow);

        $macdSeries = [];
        for ($i = $slow - 1; $i < $n; $i++) {
            if (isset($emaFast[$i], $emaSlow[$i])) {
                $macdSeries[] = $emaFast[$i] - $emaSlow[$i];
            }
        }

        if (count($macdSeries) < $signalPeriod) {
            return ['line' => null, 'signal' => null, 'histogram' => null, 'curl' => null];
        }

        $signalSeries = $this->emaSeries($macdSeries, $signalPeriod);
        $histSeries = [];
        $mCount = count($macdSeries);

        for ($i = $signalPeriod - 1; $i < $mCount; $i++) {
            $histSeries[] = $macdSeries[$i] - $signalSeries[$i];
        }

        $lastIdx = $mCount - 1;
        $line = round($macdSeries[$lastIdx], 4);
        $signal = round($signalSeries[$lastIdx], 4);
        $hCount = count($histSeries);
        $hist = round($histSeries[$hCount - 1], 4);

        $curl = 'neutral';
        if ($hCount >= 3) {
            $h1 = $histSeries[$hCount - 1];
            $h2 = $histSeries[$hCount - 2];
            $h3 = $histSeries[$hCount - 3];

            if (($h2 <= 0 && $h1 > 0)
                || ($h1 < 0 && $h1 > $h2 && $h2 > $h3)
                || ($line < 0 && $h1 > 0 && $h1 > $h2 && $h2 > $h3)) {
                $curl = 'bullish_curl';
            } elseif (($h2 >= 0 && $h1 < 0)
                || ($h1 > 0 && $h1 < $h2 && $h2 < $h3)
                || ($line > 0 && $h1 < 0 && $h1 < $h2 && $h2 < $h3)) {
                $curl = 'bearish_curl';
            }
        }

        return [
            'line' => $line,
            'signal' => $signal,
            'histogram' => $hist,
            'curl' => $curl,
        ];
    }

    /**
     * @param  array<int, float>  $values
     * @return array<int, float>
     */
    private function emaSeries(array $values, int $period): array
    {
        $n = count($values);
        if ($n < $period) {
            return [];
        }

        $k = 2.0 / ($period + 1);
        $ema = [];
        $ema[$period - 1] = array_sum(array_slice($values, 0, $period)) / $period;

        for ($i = $period; $i < $n; $i++) {
            $ema[$i] = ($values[$i] * $k) + ($ema[$i - 1] * (1.0 - $k));
        }

        return $ema;
    }

    /**
     * @param  array<int, float>  $closes
     */
    private function consecutiveClosesBelowSma(array $closes, int $period): ?int
    {
        $n = count($closes);
        if ($n < $period) {
            return null;
        }

        $streak = 0;
        $maxCheck = min(20, $n - $period + 1);

        for ($offset = 0; $offset < $maxCheck; $offset++) {
            $endIdx = $n - 1 - $offset;
            $window = array_slice($closes, $endIdx - $period + 1, $period);
            $sma = array_sum($window) / $period;

            if ($closes[$endIdx] < $sma) {
                $streak++;
            } else {
                break;
            }
        }

        return $streak;
    }

    private function trailingStopSignal(float $close, ?float $dma50, ?float $distancePct): ?string
    {
        if ($dma50 === null || $distancePct === null) {
            return null;
        }

        if ($close < $dma50) {
            return 'breached';
        }

        if ($distancePct <= 2.0) {
            return 'watch';
        }

        return 'safe';
    }

    /**
     * Geometric relative outperformance vs benchmark (Nifty 500) across 3M/6M/12M.
     *
     * @param  array<int, string>  $dates
     * @param  array<int, float>  $closes
     * @param  Collection<int, BenchmarkPrice>|null  $benchmarkPrices
     * @return array{rs_nifty500_3m: ?float, rs_nifty500_6m: ?float, rs_nifty500_12m: ?float, rs_composite_score: ?float}
     */
    private function relativeStrengthVsBenchmark(array $dates, array $closes, ?Collection $benchmarkPrices): array
    {
        $empty = [
            'rs_nifty500_3m' => null,
            'rs_nifty500_6m' => null,
            'rs_nifty500_12m' => null,
            'rs_composite_score' => null,
        ];

        if ($benchmarkPrices === null || $benchmarkPrices->isEmpty()) {
            return $empty;
        }

        $benchDates = [];
        $benchCloses = [];
        foreach ($benchmarkPrices as $bp) {
            if ($bp->close === null || (float) $bp->close <= 0) {
                continue;
            }
            $benchDates[] = $bp->trade_date instanceof \DateTimeInterface
                ? $bp->trade_date->format('Y-m-d')
                : (string) $bp->trade_date;
            $benchCloses[] = (float) $bp->close;
        }

        if (count($benchDates) < 20) {
            return $empty;
        }

        $n = count($closes);
        $latestDate = $dates[$n - 1];
        $latestClose = $closes[$n - 1];
        $benchLatest = $this->benchmarkCloseOnOrBefore($benchDates, $benchCloses, $latestDate);

        if ($benchLatest === null || $benchLatest <= 0) {
            return $empty;
        }

        $windows = [
            'rs_nifty500_3m' => ['bars' => 63, 'weight' => 0.40],
            'rs_nifty500_6m' => ['bars' => 126, 'weight' => 0.30],
            'rs_nifty500_12m' => ['bars' => 252, 'weight' => 0.30],
        ];

        $result = $empty;
        $weightedSum = 0.0;
        $weightTotal = 0.0;

        foreach ($windows as $key => $cfg) {
            $bars = $cfg['bars'];
            if ($n <= $bars) {
                continue;
            }

            $pastIdx = $n - 1 - $bars;
            $pastClose = $closes[$pastIdx];
            $pastDate = $dates[$pastIdx];
            $benchPast = $this->benchmarkCloseOnOrBefore($benchDates, $benchCloses, $pastDate);

            if ($pastClose <= 0 || $benchPast === null || $benchPast <= 0) {
                continue;
            }

            $stockFactor = $latestClose / $pastClose;
            $benchFactor = $benchLatest / $benchPast;
            $excessPct = round((($stockFactor / $benchFactor) - 1.0) * 100.0, 2);

            $result[$key] = $excessPct;
            $weightedSum += $excessPct * $cfg['weight'];
            $weightTotal += $cfg['weight'];
        }

        if ($weightTotal > 0) {
            $result['rs_composite_score'] = round($weightedSum / $weightTotal, 2);
        }

        return $result;
    }

    /**
     * Binary search for the benchmark close on or immediately before $targetDate.
     *
     * @param  array<int, string>  $dates  Sorted ascending Y-m-d
     * @param  array<int, float>  $closes
     */
    private function benchmarkCloseOnOrBefore(array $dates, array $closes, string $targetDate): ?float
    {
        $lo = 0;
        $hi = count($dates) - 1;
        $best = -1;

        while ($lo <= $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($dates[$mid] <= $targetDate) {
                $best = $mid;
                $lo = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }

        return $best >= 0 ? $closes[$best] : null;
    }
}
