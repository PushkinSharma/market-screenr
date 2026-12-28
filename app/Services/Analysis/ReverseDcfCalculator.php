<?php

namespace App\Services\Analysis;

use App\Models\Company;
use App\Models\CompanyMetric;

class ReverseDcfCalculator
{
    /**
     * Compute deterministic Reverse-DCF implied growth rate (FCF model for corporates,
     * Justified P/B Residual Income model for Banks / NBFCs / BFSI).
     *
     * @return array<string, mixed>
     */
    public function calculate(
        Company $company,
        ?CompanyMetric $metric = null,
        float $waccPct = 12.0,
        float $terminalGrowthPct = 5.0,
        int $years = 10,
    ): array {
        $m = $metric ?? $company->latestMetric;
        if (! $m) {
            return ['model' => null, 'implied_cagr' => null, 'verdict' => 'Insufficient Data'];
        }

        if ($this->isBfsi($company)) {
            return $this->justifiedPbModel($m, max(8.0, $waccPct + 0.5), min(8.0, $terminalGrowthPct + 1.0));
        }

        return $this->fcfReverseDcf($m, $waccPct, $terminalGrowthPct, $years);
    }

    public function isBfsi(Company $company): bool
    {
        $hay = strtolower(($company->sector ?? '').' '.($company->industry ?? ''));

        foreach (['bank', 'nbfc', 'financial', 'finance', 'bfsi', 'insurance', 'housing finance', 'microfinance'] as $kw) {
            if (str_contains($hay, $kw)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Banks & NBFCs: P/B = (ROE - g) / (Ke - g)  =>  Implied ROE = P/B * (Ke - g) + g
     *
     * @return array<string, mixed>
     */
    private function justifiedPbModel(CompanyMetric $m, float $costOfEquityPct, float $terminalGrowthPct): array
    {
        $pb = $m->current_pb !== null ? (float) $m->current_pb : null;
        $roe = $m->roe !== null ? (float) $m->roe : null;

        if ($pb === null || $pb <= 0 || $costOfEquityPct <= $terminalGrowthPct) {
            return [
                'model' => 'justified_pb',
                'implied_cagr' => null,
                'implied_roe_pct' => null,
                'verdict' => 'Missing P/B for Bank Model',
                'assumptions' => ['ke_pct' => $costOfEquityPct, 'terminal_g_pct' => $terminalGrowthPct],
            ];
        }

        $ke = $costOfEquityPct / 100.0;
        $g = $terminalGrowthPct / 100.0;
        $impliedRoe = round(($pb * ($ke - $g) + $g) * 100.0, 2);
        $gap = $roe !== null ? round($impliedRoe - $roe, 2) : null;

        $verdict = match (true) {
            $gap === null => 'Implied ROE Computed',
            $gap <= -2.0 => 'Under-priced Expectations',
            $gap <= 2.5 => 'Fairly Priced',
            default => 'Priced for Perfection',
        };

        $sensitivity = [];
        foreach ([$costOfEquityPct - 1.0, $costOfEquityPct, $costOfEquityPct + 1.0] as $k) {
            if ($k <= $terminalGrowthPct) {
                continue;
            }
            $sensitivity[] = [
                'rate_label' => sprintf('Ke %.1f%%', $k),
                'implied_pct' => round(($pb * (($k / 100.0) - $g) + $g) * 100.0, 2),
            ];
        }

        return [
            'model' => 'justified_pb',
            'implied_cagr' => $impliedRoe, // stored in reverse_dcf_implied_cagr for unified sorting
            'implied_roe_pct' => $impliedRoe,
            'trailing_roe_pct' => $roe,
            'expectations_gap_pct' => $gap,
            'verdict' => $verdict,
            'base_source' => sprintf('P/B %.2fx (BFSI Justified P/B)', $pb),
            'assumptions' => [
                'wacc_pct' => $costOfEquityPct,
                'terminal_g_pct' => $terminalGrowthPct,
            ],
            'sensitivity' => $sensitivity,
        ];
    }

    /**
     * Standard 10-year DCF solving for implied FCF CAGR that equates PV(FCFs + TV) to EV.
     *
     * @return array<string, mixed>
     */
    private function fcfReverseDcf(CompanyMetric $m, float $waccPct, float $terminalGrowthPct, int $years): array
    {
        $marketCap = $m->market_cap !== null ? (float) $m->market_cap : null;
        if ($marketCap === null || $marketCap <= 0) {
            return [
                'model' => 'fcf',
                'implied_cagr' => null,
                'verdict' => 'Missing Market Cap',
                'assumptions' => ['wacc_pct' => $waccPct, 'terminal_g_pct' => $terminalGrowthPct, 'years' => $years],
            ];
        }

        $netDebt = $m->net_debt !== null ? (float) $m->net_debt : 0.0;
        // Clamp EV >= 50% of market cap so ultra-cash-rich names remain economically sensible
        $ev = max($marketCap * 0.50, $marketCap + $netDebt);

        // Select base FCF transparently with fallbacks
        $baseFcf = null;
        $baseSource = null;

        if ($m->fcf !== null && (float) $m->fcf > 0) {
            $baseFcf = (float) $m->fcf;
            $baseSource = 'Latest FCF (CFO − CapEx)';
        } elseif ($m->cfo_ttm !== null && (float) $m->cfo_ttm > 0) {
            $baseFcf = round((float) $m->cfo_ttm * 0.65, 2);
            $baseSource = 'Normalized 65% of CFO (CapEx-heavy fallback)';
        } elseif ($m->current_pe !== null && (float) $m->current_pe > 0) {
            $pat = $marketCap / (float) $m->current_pe;
            $baseFcf = round($pat * 0.70, 2);
            $baseSource = 'Estimated 70% of TTM PAT (FCF unavailable)';
        }

        if ($baseFcf === null || $baseFcf <= 0) {
            return [
                'model' => 'fcf',
                'implied_cagr' => null,
                'enterprise_value_cr' => round($ev, 2),
                'base_fcf_cr' => $m->fcf !== null ? (float) $m->fcf : null,
                'base_source' => 'Negative / Unavailable FCF',
                'verdict' => 'Negative FCF / Speculative',
                'assumptions' => ['wacc_pct' => $waccPct, 'terminal_g_pct' => $terminalGrowthPct, 'years' => $years],
                'sensitivity' => [],
            ];
        }

        $implied = $this->solveImpliedGrowth($ev, $baseFcf, $waccPct / 100.0, $terminalGrowthPct / 100.0, $years);
        $histGrowth = $m->profit_cagr_3y ?? $m->revenue_cagr_3y;
        $gap = ($implied !== null && $histGrowth !== null)
            ? round($implied - (float) $histGrowth, 2)
            : null;

        $verdict = match (true) {
            $implied === null => 'Out of Bounds (>65% CAGR)',
            $implied <= 10.0 => 'Under-priced Expectations',
            $implied <= 18.0 => 'Reasonable Expectations',
            $implied <= 26.0 => 'Demanding Growth Priced In',
            default => 'Priced for Perfection',
        };

        $sensitivity = [];
        foreach ([$waccPct - 1.0, $waccPct, $waccPct + 1.0] as $w) {
            if ($w <= $terminalGrowthPct + 0.5) {
                continue;
            }
            $sensitivity[] = [
                'rate_label' => sprintf('WACC %.1f%%', $w),
                'implied_pct' => $this->solveImpliedGrowth($ev, $baseFcf, $w / 100.0, $terminalGrowthPct / 100.0, $years),
            ];
        }

        return [
            'model' => 'fcf',
            'implied_cagr' => $implied,
            'enterprise_value_cr' => round($ev, 2),
            'base_fcf_cr' => round($baseFcf, 2),
            'fcf_yield_pct' => round(($baseFcf / $ev) * 100.0, 2),
            'historical_cagr_3y' => $histGrowth !== null ? (float) $histGrowth : null,
            'expectations_gap_pct' => $gap,
            'base_source' => $baseSource,
            'verdict' => $verdict,
            'assumptions' => [
                'wacc_pct' => $waccPct,
                'terminal_g_pct' => $terminalGrowthPct,
                'years' => $years,
            ],
            'sensitivity' => $sensitivity,
        ];
    }

    private function solveImpliedGrowth(float $targetEv, float $baseFcf, float $wacc, float $terminalG, int $years): ?float
    {
        if ($wacc <= $terminalG) {
            return null;
        }

        $lo = -0.25;
        $hi = 0.70;

        if ($this->presentValue($baseFcf, $hi, $wacc, $terminalG, $years) < $targetEv) {
            return null;
        }
        if ($this->presentValue($baseFcf, $lo, $wacc, $terminalG, $years) > $targetEv) {
            return round($lo * 100.0, 2);
        }

        for ($iter = 0; $iter < 60; $iter++) {
            $mid = ($lo + $hi) / 2.0;
            $pv = $this->presentValue($baseFcf, $mid, $wacc, $terminalG, $years);
            if ($pv < $targetEv) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }

        return round((($lo + $hi) / 2.0) * 100.0, 2);
    }

    private function presentValue(float $baseFcf, float $growth, float $wacc, float $terminalG, int $years): float
    {
        $pv = 0.0;
        $fcf = $baseFcf;

        for ($t = 1; $t <= $years; $t++) {
            $fcf *= (1.0 + $growth);
            $pv += $fcf / pow(1.0 + $wacc, $t);
        }

        $terminalVal = ($fcf * (1.0 + $terminalG)) / ($wacc - $terminalG);
        $pv += $terminalVal / pow(1.0 + $wacc, $years);

        return $pv;
    }
}
