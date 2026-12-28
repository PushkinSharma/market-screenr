<?php

namespace App\Services\Technicals;

class StageSetupDetector
{
    /**
     * Classify Stage-2 Breakout, Pullback-at-Support, Uptrend, Base Building, or Downtrend.
     *
     * @param  array<string, mixed>  $metrics  Merged drawdown + technical indicator array
     * @return array{setup_stage: string, setup_notes: string}
     */
    public function detect(array $metrics): array
    {
        $price = $this->f($metrics['current_price'] ?? null);
        $dma20 = $this->f($metrics['dma_20'] ?? null);
        $dma50 = $this->f($metrics['dma_50'] ?? null);
        $dma100 = $this->f($metrics['dma_100'] ?? null);
        $dma200 = $this->f($metrics['dma_200'] ?? null);
        $slope200 = $this->f($metrics['dma_200_slope_20d'] ?? null);
        $w52High = $this->f($metrics['week_52_high'] ?? null);
        $w52Low = $this->f($metrics['week_52_low'] ?? null);
        $rsi = $this->f($metrics['rsi_14'] ?? null);
        $volSpike = $this->f($metrics['volume_spike_ratio'] ?? null);
        $volDryup = $this->f($metrics['volume_dryup_ratio'] ?? null);
        $delivery = $this->f($metrics['delivery_pct'] ?? null);
        $rs6m = $this->f($metrics['rs_nifty500_6m'] ?? $metrics['rs_nifty500_3m'] ?? $metrics['rs_composite_score'] ?? null);
        $macdCurl = $metrics['macd_curl'] ?? null;
        $prior20High = $this->f($metrics['_prior_20_high'] ?? null);

        if ($price === null || $dma50 === null) {
            return ['setup_stage' => 'none', 'setup_notes' => 'Insufficient price history'];
        }

        $isStage2Stack = $dma200 !== null
            && $price > $dma50
            && $dma50 > $dma200
            && ($dma100 === null || $dma50 >= $dma100 * 0.98)
            && ($slope200 === null || $slope200 >= 0.0);

        $positiveRs = $rs6m === null || $rs6m > 0.0;
        $near52High = $w52High !== null && $w52High > 0 && $price >= $w52High * 0.85;
        $above52Low = $w52Low !== null && $w52Low > 0 && $price >= $w52Low * 1.25;

        // 1. Stage-2 Breakout (Minervini / Weinstein trend template + expansion)
        $breakingOut = $prior20High !== null && $price >= $prior20High * 0.995;
        $volumeExpansion = ($volSpike !== null && $volSpike >= 1.4) || ($delivery !== null && $delivery >= 50.0);

        if ($isStage2Stack && $positiveRs && $near52High && $above52Low && $breakingOut && $volumeExpansion) {
            $parts = ['Stage-2 breakout above 20D high'];
            if ($volSpike !== null) {
                $parts[] = sprintf('vol %.1fx', $volSpike);
            }
            if ($rs6m !== null) {
                $parts[] = sprintf('RS %+.1f%% vs N500', $rs6m);
            }

            return [
                'setup_stage' => 'stage2_breakout',
                'setup_notes' => implode(' · ', $parts),
            ];
        }

        // 2. Pullback-at-Support inside an intact Stage-2 uptrend
        $uptrendIntact = $dma200 !== null
            && $dma50 > $dma200
            && ($slope200 === null || $slope200 >= -0.5)
            && $positiveRs;

        $nearDma20 = $dma20 !== null && $dma20 > 0
            && (($price - $dma20) / $dma20) * 100 >= -3.0
            && (($price - $dma20) / $dma20) * 100 <= 4.0;
        $nearDma50 = $dma50 > 0
            && (($price - $dma50) / $dma50) * 100 >= -3.0
            && (($price - $dma50) / $dma50) * 100 <= 4.0;

        $quietVolume = $volDryup !== null && $volDryup <= 0.78;
        $healthyRsi = $rsi === null || ($rsi >= 35.0 && $rsi <= 60.0);

        if ($uptrendIntact && ($nearDma20 || $nearDma50) && $quietVolume && $healthyRsi) {
            $anchor = $nearDma50 ? '50-DMA' : '20-DMA';
            $parts = ["Pullback to {$anchor} support", sprintf('vol dry-up %.2fx', $volDryup)];
            if ($rsi !== null) {
                $parts[] = sprintf('RSI %.0f', $rsi);
            }
            if ($macdCurl === 'bullish_curl') {
                $parts[] = 'MACD curling up';
            }

            return [
                'setup_stage' => 'pullback_at_support',
                'setup_notes' => implode(' · ', $parts),
            ];
        }

        // 3. Intact Stage-2 Uptrend
        if ($isStage2Stack) {
            $note = 'Above 50 & 200 DMA';
            if ($rs6m !== null) {
                $note .= sprintf(' · RS %+.1f%% vs N500', $rs6m);
            }

            return ['setup_stage' => 'stage2_uptrend', 'setup_notes' => $note];
        }

        // 4. Base Building / Reclaiming 50-DMA near 200-DMA
        if ($dma200 !== null && $price >= $dma50 && $price >= $dma200 * 0.90 && $price <= $dma200 * 1.06) {
            return [
                'setup_stage' => 'base_building',
                'setup_notes' => 'Reclaiming 50-DMA near 200-DMA base',
            ];
        }

        // 5. Downtrend
        if ($dma200 !== null && $price < $dma200 && $dma50 < $dma200) {
            return [
                'setup_stage' => 'downtrend',
                'setup_notes' => 'Below declining 50 & 200 DMA',
            ];
        }

        return [
            'setup_stage' => 'none',
            'setup_notes' => $price >= $dma50 ? 'Above 50-DMA' : 'Below 50-DMA',
        ];
    }

    private function f(mixed $val): ?float
    {
        return is_numeric($val) ? (float) $val : null;
    }
}
