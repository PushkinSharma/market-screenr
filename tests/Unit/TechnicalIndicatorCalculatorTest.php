<?php

namespace Tests\Unit;

use App\Models\BenchmarkPrice;
use App\Models\PriceHistory;
use App\Services\Technicals\StageSetupDetector;
use App\Services\Technicals\TechnicalIndicatorCalculator;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Tests\TestCase;

class TechnicalIndicatorCalculatorTest extends TestCase
{
    public function test_wilder_rsi_and_macd_curl_behave_accurately(): void
    {
        $calc = new TechnicalIndicatorCalculator;

        // Strictly rising prices -> Wilder RSI approaches 100
        $rising = array_map(fn ($i) => 100.0 + $i * 2.0, range(0, 30));
        $this->assertSame(100.0, $calc->wilderRsi($rising, 14));

        // Strictly falling prices -> Wilder RSI approaches 0
        $falling = array_map(fn ($i) => 200.0 - $i * 2.0, range(0, 30));
        $this->assertSame(0.0, $calc->wilderRsi($falling, 14));

        // Down-leg followed by 5-bar rebound -> MACD bullish curl
        $rebound = [];
        for ($i = 0; $i < 45; $i++) {
            $rebound[] = 200.0 - $i * 1.2;
        }
        for ($i = 1; $i <= 6; $i++) {
            $rebound[] = end($rebound) + 2.5;
        }
        $macd = $calc->macd($rebound);
        $this->assertNotNull($macd['line']);
        $this->assertSame('bullish_curl', $macd['curl']);
    }

    public function test_short_ipo_series_under_200_bars_still_computes_50dma_rsi_macd_and_stop(): void
    {
        $calc = new TechnicalIndicatorCalculator;
        $start = Carbon::parse('2026-09-01');
        $prices = new Collection;

        // 65 bars: steady climb then sharp drop below 50-DMA on final 2 sessions
        for ($i = 0; $i < 65; $i++) {
            $close = $i < 63 ? 100.0 + ($i * 0.5) : 95.0;
            $prices->push(new PriceHistory([
                'trade_date' => $start->copy()->addDays($i),
                'open' => $close,
                'high' => $close + 1,
                'low' => $close - 1,
                'close' => $close,
                'volume' => 100000,
            ]));
        }

        $res = $calc->calculate($prices);

        $this->assertNotNull($res['dma_20']);
        $this->assertNotNull($res['dma_50']);
        $this->assertNull($res['dma_200']);
        $this->assertNotNull($res['rsi_14']);
        $this->assertNotNull($res['macd_line']);
        $this->assertSame('breached', $res['trailing_stop_signal']);
        $this->assertSame(2, $res['consecutive_closes_below_dma_50']);
    }

    public function test_true_relative_strength_vs_benchmark_and_stage2_detection(): void
    {
        $calc = new TechnicalIndicatorCalculator;
        $detector = new StageSetupDetector;

        $start = Carbon::parse('2025-10-01');
        $prices = new Collection;
        $bench = new Collection;

        // 260 bars: stock doubles (+100%) while Nifty 500 rises +15%, final bar breaks 20D high on 2.2x vol
        for ($i = 0; $i < 260; $i++) {
            $date = $start->copy()->addDays($i);
            $stockClose = 100.0 * pow(2.0, $i / 259);
            if ($i === 259) {
                $stockClose *= 1.04; // breakout bar
            }
            $benchClose = 20000.0 * pow(1.15, $i / 259);

            $prices->push(new PriceHistory([
                'trade_date' => $date,
                'open' => $stockClose * 0.99,
                'high' => $stockClose * 1.005,
                'low' => $stockClose * 0.985,
                'close' => $stockClose,
                'volume' => $i === 259 ? 250000 : 100000,
            ]));

            // Skip every 25th benchmark bar to test nearest-prior-date holiday alignment
            if ($i % 25 !== 10) {
                $bench->push(new BenchmarkPrice([
                    'symbol' => '^CRSLDX',
                    'trade_date' => $date,
                    'close' => $benchClose,
                ]));
            }
        }

        $tech = $calc->calculate($prices, $bench);

        $this->assertGreaterThan(15.0, $tech['rs_nifty500_3m']);
        $this->assertGreaterThan(30.0, $tech['rs_nifty500_6m']);
        $this->assertGreaterThan(60.0, $tech['rs_nifty500_12m']);
        $this->assertGreaterThan(35.0, $tech['rs_composite_score']);
        $this->assertSame('safe', $tech['trailing_stop_signal']);

        $merged = array_merge($tech, [
            'current_price' => (float) $prices->last()->close,
            'week_52_high' => (float) $prices->max('high'),
            'week_52_low' => (float) $prices->min('low'),
        ]);
        $setup = $detector->detect($merged);
        $this->assertSame('stage2_breakout', $setup['setup_stage']);

        // Now verify pullback-at-support detection
        $pullback = $detector->detect([
            'current_price' => 152.0,
            'dma_20' => 150.0,
            'dma_50' => 144.0,
            'dma_100' => 135.0,
            'dma_200' => 122.0,
            'dma_200_slope_20d' => 1.8,
            'week_52_high' => 170.0,
            'week_52_low' => 95.0,
            'rsi_14' => 48.0,
            'volume_spike_ratio' => 0.65,
            'volume_dryup_ratio' => 0.62,
            'rs_nifty500_6m' => 14.2,
            'macd_curl' => 'bullish_curl',
            '_prior_20_high' => 168.0,
        ]);
        $this->assertSame('pullback_at_support', $pullback['setup_stage']);
    }
}
