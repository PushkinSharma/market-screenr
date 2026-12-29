<?php

namespace App\Services\Analysis;

/**
 * 2027 Momentum Discipline & Risk:Reward Gate Engine.
 * Enforces five non-negotiable mechanical rules for the Momentum / Alpha Lab sleeve:
 *  1. Above 200-DMA (never buy downtrends)
 *  2. Anti-Chase Gate (<= maxExtensionPct above 50-DMA & RSI <= maxRsi)
 *  3. Minimum Risk:Reward ratio (>= minRrRatio to target vs stop)
 *  4. Cash-flow quality floor (Forensic Audit >= 7.0/10 when available)
 *  5. Fixed-risk position sizing (maxRiskPct of budget lost at stop, capped at maxPositionPct)
 */
class DisciplineGateService
{
    public const DEFAULT_MAX_RISK_PCT = 1.0;

    public const DEFAULT_MAX_POSITION_PCT = 15.0;

    public const DEFAULT_MAX_EXTENSION_50DMA_PCT = 8.0;

    public const DEFAULT_MAX_RSI = 68.0;

    public const DEFAULT_MIN_RR_RATIO = 2.5;

    public const DEFAULT_MIN_FORENSIC_SCORE = 7.0;

    /**
     * Evaluate a momentum candidate against the 5-point discipline rulebook and compute fixed-risk sizing.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function evaluate(array $input): array
    {
        $live = isset($input['live_price']) && $input['live_price'] > 0 ? (float) $input['live_price'] : null;
        $stop = isset($input['stop_loss']) && $input['stop_loss'] > 0 ? (float) $input['stop_loss'] : null;
        $target = isset($input['target_price']) && $input['target_price'] > 0 ? (float) $input['target_price'] : null;
        $dma50 = isset($input['dma_50']) && $input['dma_50'] > 0 ? (float) $input['dma_50'] : null;
        $dma200 = isset($input['dma_200']) && $input['dma_200'] > 0 ? (float) $input['dma_200'] : null;
        $rsi = isset($input['rsi_14']) && is_numeric($input['rsi_14']) ? (float) $input['rsi_14'] : null;
        $forensic = isset($input['forensic_score']) && is_numeric($input['forensic_score']) ? (float) $input['forensic_score'] : null;
        $verdict = (string) ($input['verdict'] ?? 'watch');

        $budget = max(50000.0, (float) ($input['budget_inr'] ?? 1000000.0));
        $maxRiskPct = max(0.25, min(5.0, (float) ($input['max_risk_pct'] ?? self::DEFAULT_MAX_RISK_PCT)));
        $maxPosPct = max(5.0, min(30.0, (float) ($input['max_position_pct'] ?? self::DEFAULT_MAX_POSITION_PCT)));
        $maxExt50 = (float) ($input['max_extension_50dma_pct'] ?? self::DEFAULT_MAX_EXTENSION_50DMA_PCT);
        $maxRsi = (float) ($input['max_rsi'] ?? self::DEFAULT_MAX_RSI);
        $minRr = (float) ($input['min_rr_ratio'] ?? self::DEFAULT_MIN_RR_RATIO);
        $minAudit = (float) ($input['min_forensic_score'] ?? self::DEFAULT_MIN_FORENSIC_SCORE);

        $dist50Pct = ($live !== null && $dma50 !== null)
            ? round((($live - $dma50) / $dma50) * 100.0, 1)
            : null;
        $dist200Pct = ($live !== null && $dma200 !== null)
            ? round((($live - $dma200) / $dma200) * 100.0, 1)
            : null;

        // Risk & Reward calculations
        $riskPerShare = ($live !== null && $stop !== null && $live > $stop) ? ($live - $stop) : null;
        $rewardPerShare = ($live !== null && $target !== null && $target > $live) ? ($target - $live) : null;
        $downsideRiskPct = ($live !== null && $riskPerShare !== null)
            ? round(($riskPerShare / $live) * 100.0, 1)
            : null;
        $upsidePct = ($live !== null && $rewardPerShare !== null)
            ? round(($rewardPerShare / $live) * 100.0, 1)
            : null;
        $rrRatio = ($riskPerShare !== null && $riskPerShare > 0 && $rewardPerShare !== null)
            ? round($rewardPerShare / $riskPerShare, 2)
            : null;

        // Exact disciplined entry ceiling where BOTH Anti-Chase AND Min R:R hold
        $maxPriceForRr = ($target !== null && $stop !== null && $target > $stop)
            ? round(($target + ($minRr * $stop)) / (1.0 + $minRr), 0)
            : null;
        $maxPriceForAntiChase = $dma50 !== null
            ? round($dma50 * (1.0 + ($maxExt50 / 100.0)), 0)
            : null;

        $disciplinedEntryMax = match (true) {
            $maxPriceForRr !== null && $maxPriceForAntiChase !== null => min($maxPriceForRr, $maxPriceForAntiChase),
            $maxPriceForRr !== null => $maxPriceForRr,
            $maxPriceForAntiChase !== null => $maxPriceForAntiChase,
            default => null,
        };

        // Fixed-Risk Position Sizing: Shares = Max ₹ Risk ÷ (Entry - Stop), capped at Max Position %
        $maxLossBudgetInr = round($budget * ($maxRiskPct / 100.0), 0);
        $maxPositionInr = round($budget * ($maxPosPct / 100.0), 0);

        $sizedQty = null;
        $sizedAmountInr = null;
        $sizedAllocPct = null;
        $actualRupeeRisk = null;
        $actualBudgetRiskPct = null;
        $cappedByPositionLimit = false;

        if ($verdict !== 'avoid' && $live !== null && $riskPerShare !== null && $riskPerShare > 0) {
            $rawRiskQty = (int) floor($maxLossBudgetInr / $riskPerShare);
            $capPosQty = (int) floor($maxPositionInr / $live);
            $cappedByPositionLimit = $rawRiskQty > $capPosQty;
            $sizedQty = max(0, min($rawRiskQty, $capPosQty));

            if ($sizedQty > 0) {
                $sizedAmountInr = round($sizedQty * $live, 0);
                $sizedAllocPct = round(($sizedAmountInr / $budget) * 100.0, 1);
                $actualRupeeRisk = round($sizedQty * $riskPerShare, 0);
                $actualBudgetRiskPct = round(($actualRupeeRisk / $budget) * 100.0, 2);
            }
        }

        // 5 Non-Negotiable Mechanical Gates
        $above200 = $live !== null && ($dma200 === null || $live >= $dma200);
        $notExtended = $live !== null
            && ($dist50Pct === null || $dist50Pct <= $maxExt50)
            && ($rsi === null || $rsi <= $maxRsi);
        $rrPass = $rrRatio !== null && $rrRatio >= $minRr;
        $auditPass = $forensic === null || $forensic >= $minAudit;
        $stopValid = $live !== null && $stop !== null && $live > $stop;
        $riskPass = $stopValid && ($actualBudgetRiskPct === null || $actualBudgetRiskPct <= ($maxRiskPct + 0.05));

        $checks = [
            'above_200dma' => [
                'label' => 'Above 200-DMA',
                'pass' => $above200,
                'detail' => $dist200Pct !== null
                    ? sprintf('%+.1f%% vs 200d', $dist200Pct)
                    : 'Trend ok (<200d history)',
            ],
            'not_extended' => [
                'label' => 'Not chasing',
                'pass' => $notExtended,
                'detail' => $dist50Pct !== null
                    ? sprintf('%+.1f%% vs 50d%s', $dist50Pct, $rsi !== null ? ' · RSI '.round($rsi) : '')
                    : 'Within range',
            ],
            'rr_pass' => [
                'label' => sprintf('R:R ≥ %.1f:1', $minRr),
                'pass' => $rrPass,
                'detail' => $rrRatio !== null ? sprintf('%.1f : 1', $rrRatio) : 'Set target & stop',
            ],
            'audit_pass' => [
                'label' => 'Clean cash flow',
                'pass' => $auditPass,
                'detail' => $forensic !== null ? sprintf('%.1f/10', $forensic) : 'Pending audit',
            ],
            'risk_capped' => [
                'label' => sprintf('Risk ≤ %.1f%%', $maxRiskPct),
                'pass' => $riskPass,
                'detail' => $actualRupeeRisk !== null
                    ? sprintf('₹%s (%.2f%%)', number_format($actualRupeeRisk), (float) $actualBudgetRiskPct)
                    : ($stopValid ? 'Within cap' : 'Below stop'),
            ],
        ];

        $failedReasons = [];
        if (! $above200) {
            $failedReasons[] = 'Below 200-DMA (no downtrend buys)';
        }
        if (! $notExtended) {
            if ($dist50Pct !== null && $dist50Pct > $maxExt50) {
                $failedReasons[] = sprintf('Extended +%.1f%% above 50-DMA (max +%.0f%%)', $dist50Pct, $maxExt50);
            }
            if ($rsi !== null && $rsi > $maxRsi) {
                $failedReasons[] = sprintf('Overbought RSI %.0f (max %.0f)', $rsi, $maxRsi);
            }
        }
        if (! $rrPass) {
            $failedReasons[] = $rrRatio !== null
                ? sprintf('R:R is %.1f:1 (needs ≥ %.1f:1)', $rrRatio, $minRr)
                : 'Missing target or valid stop-loss';
        }
        if (! $auditPass) {
            $failedReasons[] = sprintf('Cash-flow audit %.1f/10 (min %.0f/10)', (float) $forensic, $minAudit);
        }
        if (! $stopValid) {
            $failedReasons[] = 'Price at or below stop-loss';
        }

        $passesAll = $verdict !== 'avoid'
            && $above200
            && $notExtended
            && $rrPass
            && $auditPass
            && $riskPass;

        $gateStatus = match (true) {
            $verdict === 'avoid' || ! $above200 || ! $auditPass || ! $stopValid => 'blocked',
            $passesAll => 'ready',
            default => 'wait_pullback',
        };

        return [
            'passes_all' => $passesAll,
            'gate_status' => $gateStatus,
            'passed_count' => count(array_filter($checks, fn ($c) => $c['pass'])),
            'total_checks' => count($checks),
            'checks' => $checks,
            'failed_reasons' => $failedReasons,
            'rr_ratio' => $rrRatio,
            'downside_risk_pct' => $downsideRiskPct,
            'upside_pct' => $upsidePct,
            'dist_50dma_pct' => $dist50Pct,
            'dist_200dma_pct' => $dist200Pct,
            'disciplined_entry_max' => $disciplinedEntryMax,
            'max_loss_budget_inr' => $maxLossBudgetInr,
            'max_position_inr' => $maxPositionInr,
            'risk_sized_qty' => $sizedQty,
            'risk_sized_amount_inr' => $sizedAmountInr,
            'risk_sized_alloc_pct' => $sizedAllocPct,
            'actual_rupee_risk' => $actualRupeeRisk,
            'actual_budget_risk_pct' => $actualBudgetRiskPct,
            'capped_by_position_limit' => $cappedByPositionLimit,
        ];
    }
}
