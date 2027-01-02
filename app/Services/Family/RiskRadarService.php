<?php

namespace App\Services\Family;

use App\Models\Family\FamilyRule;

class RiskRadarService
{
    /**
     * Evaluate combined 3-PAN concentration, AMC, probation, price-trigger, and technical alerts.
     *
     * @param  array<string, mixed>  $snapshot  Output of FamilyPortfolioService::snapshot()
     * @return array{critical: array<int, array<string, mixed>>, warning: array<int, array<string, mixed>>, opportunity: array<int, array<string, mixed>>, all: array<int, array<string, mixed>>}
     */
    public function evaluate(array $snapshot): array
    {
        $concentrationCfg = $this->ruleConfig('concentration', [
            'single_stock_family_warn_pct' => 12.0,
            'single_stock_family_critical_pct' => 20.0,
            'single_stock_member_critical_pct' => 25.0,
            'sector_family_warn_pct' => 25.0,
            'group_family_warn_pct' => 20.0,
            'amc_single_manager_warn_pct' => 40.0,
        ]);

        $techCfg = $this->ruleConfig('technicals', [
            'rsi_overbought' => 70.0,
            'rsi_oversold' => 32.0,
            'dma50_watch_pct' => 2.0,
            'vol_dryup_max' => 0.72,
        ]);

        $alerts = [];
        $activeScope = (string) ($snapshot['active_scope'] ?? 'combined');
        $isSingleScope = $activeScope !== 'combined';
        $scopeLabel = (string) ($snapshot['active_scope_label'] ?? 'combined family');
        $scopedHoldings = $isSingleScope
            ? ($snapshot['holdings'] ?? [])
            : ($snapshot['all_holdings'] ?? []);

        // 1. Single-Stock Concentration (Combined 3-PAN or Active Member Scope)
        foreach ($snapshot['combined_stocks'] ?? [] as $stock) {
            $pct = (float) $stock['family_weight_pct'];
            $owners = implode(', ', $stock['owners']);
            $criticalPct = $isSingleScope
                ? (float) $concentrationCfg['single_stock_member_critical_pct']
                : (float) $concentrationCfg['single_stock_family_critical_pct'];
            $warnPct = (float) $concentrationCfg['single_stock_family_warn_pct'];
            $scopeText = $isSingleScope ? "{$scopeLabel}'s book" : "combined family equity (across {$owners})";

            if ($pct >= $criticalPct) {
                $alerts[] = $this->alert(
                    'critical',
                    'Concentration',
                    $stock['symbol'],
                    sprintf('%s is %.1f%% of %s (₹%.2f L)', $stock['symbol'], $pct, $scopeText, $stock['total_value_inr'] / 100000),
                    'Stick to staggered post-April 1 de-risking plan; zero fresh capital.',
                );
            } elseif ($pct >= $warnPct) {
                $alerts[] = $this->alert(
                    'warning',
                    'Concentration',
                    $stock['symbol'],
                    sprintf('%s is %.1f%% of %s (₹%.2f L)', $stock['symbol'], $pct, $scopeText, $stock['total_value_inr'] / 100000),
                    $isSingleScope ? 'Monitor position sizing before adding.' : 'Monitor combined 3-PAN sizing before adding.',
                );
            }
        }

        // 2. Per-Member Single-Stock Concentration (shown in Combined view to spotlight single-PAN skew)
        if (! $isSingleScope) {
            foreach ($scopedHoldings as $h) {
                if (($h['member_weight_pct'] ?? 0) >= (float) $concentrationCfg['single_stock_member_critical_pct']) {
                    $alerts[] = $this->alert(
                        'critical',
                        'Member Concentration',
                        $h['symbol'],
                        sprintf('%s is %.1f%% of %s\'s book (₹%.2f L)', $h['symbol'], $h['member_weight_pct'], $h['member_name'], $h['market_value_inr'] / 100000),
                        'Schedule staggered trim inside FY27-28 / FY28-29 tax budget.',
                    );
                }
            }
        }

        // 3. Sector & Corporate-Group Concentration (scoped to active PAN or combined)
        foreach ($snapshot['sector_allocation'] ?? [] as $sec) {
            if (($sec['weight_pct'] ?? 0) >= (float) $concentrationCfg['sector_family_warn_pct']) {
                $alerts[] = $this->alert(
                    'warning',
                    'Sector Exposure',
                    $sec['label'],
                    sprintf('%s represents %.1f%% of %s (%s)', $sec['label'], $sec['weight_pct'], $isSingleScope ? "{$scopeLabel}'s book" : 'scoped equity', implode(', ', array_slice($sec['symbols'], 0, 5))),
                    'Balance fresh inflows toward underweight compounder sectors.',
                );
            }
        }

        foreach ($snapshot['group_exposure'] ?? [] as $grp) {
            if (($grp['weight_pct'] ?? 0) >= (float) $concentrationCfg['group_family_warn_pct']) {
                $alerts[] = $this->alert(
                    'warning',
                    'Corporate Group',
                    $grp['label'],
                    sprintf('%s exposure is %.1f%% of %s (₹%.2f L · %s)', $grp['label'], $grp['weight_pct'], $isSingleScope ? "{$scopeLabel}'s book" : 'family book', $grp['value_inr'] / 100000, implode(', ', $grp['symbols'])),
                    'Cap single corporate-group exposure before adding.',
                );
            }
        }

        // 4. AMC Single-Manager Concentration & Regular-Plan MF Fee Drag (scoped)
        foreach ($snapshot['amc_exposure'] ?? [] as $amc) {
            if (($amc['mf_share_pct'] ?? 0) >= (float) $concentrationCfg['amc_single_manager_warn_pct']) {
                $alerts[] = $this->alert(
                    'warning',
                    'AMC / Manager Risk',
                    $amc['amc'],
                    sprintf('%s holds %.1f%% of %s MF corpus (₹%.2f L, ₹%s/mo SIP)', $amc['amc'], $amc['mf_share_pct'], $isSingleScope ? "{$scopeLabel}'s" : 'family', $amc['value_inr'] / 100000, number_format($amc['sip_inr'])),
                    'Keep existing corpus compounding; redirect ongoing SIPs to diversified Direct funds on MFCentral.',
                );
            }
        }

        $regularMf = (float) ($snapshot['totals']['regular_mf_value_inr'] ?? 0);
        if ($regularMf > 0) {
            $drag = round($regularMf * 0.0085);
            $alerts[] = $this->alert(
                'warning',
                'Regular MF Leakage',
                'REGULAR-MF',
                sprintf('₹%.2f L still sits in Regular MF plans (~₹%s/yr estimated commission drag)', $regularMf / 100000, number_format($drag)),
                'Keep Regular SIPs paused; migrate in tax-free ₹1.25L/PAN LTCG batches starting April 1, 2027.',
            );
        }

        // 5. Technical Alerts: 50-DMA Stop-Loss, RSI, MACD Curl, Volume Dry-Up Pullbacks (scoped holdings only)
        $seenTech = [];
        foreach ($scopedHoldings as $h) {
            $sym = $h['symbol'];
            if (isset($seenTech[$sym])) {
                continue;
            }
            $seenTech[$sym] = true;

            $status = strtolower((string) $h['status']);
            $isProbation = str_contains($status, 'probation');
            $isFrozen = str_contains($status, 'frozen');

            if ($isProbation) {
                $alerts[] = $this->alert(
                    'critical',
                    'Probation Kill-Switch',
                    $sym,
                    sprintf('%s is on strict probation (%s) — zero averaging down allowed.', $sym, $h['status']),
                    'Audit Q3/Q4 margins & CFO/EBITDA on the Forensic Memo page before taking any action.',
                );
            }

            if ($h['trailing_stop_signal'] === 'breached') {
                $days = $h['consecutive_closes_below_dma_50'] ?? 1;
                $alerts[] = $this->alert(
                    $isProbation ? 'critical' : 'warning',
                    '50-DMA Trailing Stop',
                    $sym,
                    sprintf('%s closed %.1f%% below 50-DMA (₹%.2f vs ₹%.2f · %dd below)', $sym, abs((float) $h['distance_from_dma_50_pct']), (float) $h['live_price'], (float) $h['dma_50'], $days),
                    $isFrozen ? 'Position frozen; review thesis only on quarterly earnings.' : 'Check volume & forensic memo before respecting trailing 50-DMA stop.',
                );
            } elseif ($h['trailing_stop_signal'] === 'watch') {
                $alerts[] = $this->alert(
                    'warning',
                    '50-DMA Watch',
                    $sym,
                    sprintf('%s is testing 50-DMA support (+%.1f%% above ₹%.2f)', $sym, (float) $h['distance_from_dma_50_pct'], (float) $h['dma_50']),
                    'Watch for volume dry-up bounce vs high-volume breakdown.',
                );
            }

            if ($h['rsi_14'] !== null && $h['rsi_14'] >= (float) $techCfg['rsi_overbought']) {
                $alerts[] = $this->alert(
                    'warning',
                    'RSI Overbought',
                    $sym,
                    sprintf('%s Wilder RSI(14) is %.1f (overbought > %.0f)', $sym, $h['rsi_14'], (float) $techCfg['rsi_overbought']),
                    'Avoid chasing fresh buys; wait for 20-DMA retest or trim excess.',
                );
            } elseif ($h['rsi_14'] !== null && $h['rsi_14'] <= (float) $techCfg['rsi_oversold']) {
                $alerts[] = $this->alert(
                    'opportunity',
                    'RSI Oversold',
                    $sym,
                    sprintf('%s Wilder RSI(14) is %.1f (oversold ≤ %.0f)', $sym, $h['rsi_14'], (float) $techCfg['rsi_oversold']),
                    $isProbation || $isFrozen ? 'Probation/frozen lock active — do NOT average down blindly.' : 'Check fundamentals & MACD curl for reversal confirmation.',
                );
            }

            if ($h['macd_curl'] === 'bullish_curl') {
                $alerts[] = $this->alert(
                    'opportunity',
                    'MACD Bullish Curl',
                    $sym,
                    sprintf('%s MACD histogram curling upward (RSI %.0f)', $sym, $h['rsi_14'] ?? 0),
                    'Momentum turning positive — candidate for planned tranche if fundamentals pass.',
                );
            }

            if ($h['setup_stage'] === 'pullback_at_support'
                || ($h['volume_dryup_ratio'] !== null && $h['volume_dryup_ratio'] <= (float) $techCfg['vol_dryup_max'] && ($h['distance_from_dma_50_pct'] ?? -99) > -3 && ($h['distance_from_dma_50_pct'] ?? 99) < 5)) {
                $alerts[] = $this->alert(
                    'opportunity',
                    'Volume Dry-Up Pullback',
                    $sym,
                    sprintf('%s quiet pullback near moving-average support (vol dry-up %.2fx)', $sym, (float) ($h['volume_dryup_ratio'] ?? 0)),
                    'Low-risk Stage-2 add zone if not frozen/probation.',
                );
            }
        }

        // 6. Custom Private Price Triggers (scoped to symbols held in active PAN view)
        $priceMap = collect($scopedHoldings)->keyBy('symbol');
        $triggers = FamilyRule::query()->where('rule_type', 'price_trigger')->where('is_active', true)->get();

        foreach ($triggers as $rule) {
            $cfg = $rule->config ?? [];
            $sym = strtoupper((string) ($cfg['symbol'] ?? $rule->target));
            $targetPrice = isset($cfg['price']) ? (float) $cfg['price'] : null;
            $direction = (string) ($cfg['direction'] ?? 'above');
            $live = $priceMap->get($sym)['live_price'] ?? null;

            if ($targetPrice === null || $live === null) {
                continue;
            }

            $hit = $direction === 'below' ? $live <= $targetPrice : $live >= $targetPrice;
            if ($hit) {
                $alerts[] = $this->alert(
                    'opportunity',
                    'Price Trigger Hit',
                    $sym,
                    sprintf('%s live ₹%.2f crossed %s trigger ₹%.2f', $sym, $live, $direction, $targetPrice),
                    (string) ($cfg['action'] ?? $rule->title),
                );
            }
        }

        return [
            'critical' => array_values(array_filter($alerts, fn ($a) => $a['severity'] === 'critical')),
            'warning' => array_values(array_filter($alerts, fn ($a) => $a['severity'] === 'warning')),
            'opportunity' => array_values(array_filter($alerts, fn ($a) => $a['severity'] === 'opportunity')),
            'all' => $alerts,
        ];
    }

    /**
     * @param  array<string, mixed>  $defaults
     * @return array<string, mixed>
     */
    private function ruleConfig(string $ruleType, array $defaults): array
    {
        $rule = FamilyRule::query()
            ->where('scope', 'global')
            ->where('rule_type', $ruleType)
            ->where('is_active', true)
            ->first();

        return array_merge($defaults, $rule?->config ?? []);
    }

    /**
     * @return array{severity: string, category: string, symbol: string, message: string, action: string}
     */
    private function alert(string $severity, string $category, string $symbol, string $message, string $action): array
    {
        return [
            'severity' => $severity,
            'category' => $category,
            'symbol' => $symbol,
            'message' => $message,
            'action' => $action,
        ];
    }
}
