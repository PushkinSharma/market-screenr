<?php

namespace App\Services\Analysis;

use App\Models\Company;
use App\Models\CompanyMetric;

class ForensicAuditService
{
    public function __construct(
        private ReverseDcfCalculator $dcf,
    ) {}

    /**
     * Deterministic cash-flow & accounting quality audit (0-10 score + structured flags).
     *
     * @return array{score: float, verdict: string, flags: array<int, array{severity: string, check: string, detail: string}>}
     */
    public function audit(Company $company, ?CompanyMetric $metric = null): array
    {
        $m = $metric ?? $company->latestMetric;
        if (! $m) {
            return ['score' => 5.0, 'verdict' => 'Unverified', 'flags' => []];
        }

        $isBfsi = $this->dcf->isBfsi($company);
        $score = 10.0;
        $flags = [];

        // 1. 3Y Cumulative CFO / EBITDA (core forensic check for non-BFSI)
        if (! $isBfsi && $m->cfo_to_ebitda_3y !== null) {
            $ratio = (float) $m->cfo_to_ebitda_3y;
            if ($ratio < 55.0) {
                $score -= 2.5;
                $flags[] = $this->flag('red', 'CFO / EBITDA Conversion', sprintf('3Y CFO/EBITDA is %.1f%% (< 55%%) — weak cash conversion or working-capital bloat.', $ratio));
            } elseif ($ratio < 70.0) {
                $score -= 1.0;
                $flags[] = $this->flag('amber', 'CFO / EBITDA Conversion', sprintf('3Y CFO/EBITDA is %.1f%% (below ideal 70%%+ benchmark).', $ratio));
            } else {
                $flags[] = $this->flag('clean', 'CFO / EBITDA Conversion', sprintf('Strong 3Y CFO/EBITDA conversion at %.1f%%.', $ratio));
            }
        }

        // 2. 3Y Cumulative CFO / PAT (earnings quality)
        if (! $isBfsi && $m->cfo_to_pat_3y !== null) {
            $ratio = (float) $m->cfo_to_pat_3y;
            if ($ratio < 70.0) {
                $score -= 2.0;
                $flags[] = $this->flag('red', 'CFO / PAT Earnings Quality', sprintf('3Y CFO/PAT is %.1f%% (< 70%%) — reported profits not converting to cash.', $ratio));
            } else {
                $flags[] = $this->flag('clean', 'CFO / PAT Earnings Quality', sprintf('Healthy 3Y CFO/PAT at %.1f%%.', $ratio));
            }
        }

        // 3. Operating Margin YoY Compression
        if ($m->opm_yoy_bps !== null) {
            $bps = (float) $m->opm_yoy_bps;
            if ($bps <= -300) {
                $score -= 2.0;
                $flags[] = $this->flag('red', 'Margin Compression', sprintf('OPM compressed %.0f bps YoY (latest %.1f%%).', abs($bps), (float) ($m->opm_latest_pct ?? 0)));
            } elseif ($bps <= -150) {
                $score -= 1.0;
                $flags[] = $this->flag('amber', 'Margin Pressure', sprintf('OPM softened %.0f bps YoY (latest %.1f%%).', abs($bps), (float) ($m->opm_latest_pct ?? 0)));
            } elseif ($bps >= 100) {
                $flags[] = $this->flag('clean', 'Margin Expansion', sprintf('OPM expanded +%.0f bps YoY to %.1f%%.', $bps, (float) ($m->opm_latest_pct ?? 0)));
            }
        }

        // 4. Debtor Days / Working Capital Stretch
        if (! $isBfsi && $m->debtor_days !== null) {
            $days = (float) $m->debtor_days;
            if ($days > 120) {
                $score -= 1.5;
                $flags[] = $this->flag('red', 'Receivables Bloat', sprintf('Debtor days at %.0f days (> 120d) — check revenue recognition / collection risk.', $days));
            } elseif ($days > 85) {
                $score -= 0.5;
                $flags[] = $this->flag('amber', 'Elevated Receivables', sprintf('Debtor days at %.0f days.', $days));
            }
        }

        // 5. Leverage & Interest Coverage (non-BFSI)
        if (! $isBfsi) {
            if ($m->interest_coverage !== null && (float) $m->interest_coverage < 3.0) {
                $score -= 2.0;
                $flags[] = $this->flag('red', 'Weak Interest Coverage', sprintf('Interest coverage is %.1fx (< 3.0x) in a 6%% repo environment.', (float) $m->interest_coverage));
            }
            if ($m->debt_to_equity !== null && (float) $m->debt_to_equity > 1.2) {
                $score -= 1.0;
                $flags[] = $this->flag('amber', 'Elevated Leverage', sprintf('Debt/Equity is %.2fx.', (float) $m->debt_to_equity));
            }
        }

        // 6. Capital Efficiency (ROCE / ROE)
        if (! $isBfsi && $m->roce !== null) {
            if ((float) $m->roce < 10.0) {
                $score -= 1.5;
                $flags[] = $this->flag('amber', 'Sub-Cost-of-Capital ROCE', sprintf('ROCE is %.1f%% (< 10%%).', (float) $m->roce));
            } elseif ((float) $m->roce >= 20.0) {
                $flags[] = $this->flag('clean', 'High Capital Efficiency', sprintf('ROCE is %.1f%% (strong moat indicator).', (float) $m->roce));
            }
        } elseif ($isBfsi && $m->roe !== null) {
            if ((float) $m->roe < 11.0) {
                $score -= 1.5;
                $flags[] = $this->flag('amber', 'Sub-Hurdle Bank ROE', sprintf('ROE is %.1f%% (< 11%%).', (float) $m->roe));
            } elseif ((float) $m->roe >= 15.0) {
                $flags[] = $this->flag('clean', 'Strong Franchise ROE', sprintf('BFSI ROE is %.1f%%.', (float) $m->roe));
            }
        }

        // 7. Expectations / Reverse-DCF Stretch
        if ($m->reverse_dcf_implied_cagr !== null && ! $isBfsi) {
            $implied = (float) $m->reverse_dcf_implied_cagr;
            if ($implied > 26.0) {
                $score -= 1.0;
                $flags[] = $this->flag('amber', 'Priced for Perfection', sprintf('Reverse-DCF implies %.1f%% 10Y FCF CAGR — narrow margin of safety.', $implied));
            }
        }

        // 8. Institutional Outflow Signal
        if ($m->fii_holding_change_qoq !== null && (float) $m->fii_holding_change_qoq <= -1.5) {
            $score -= 0.5;
            $flags[] = $this->flag('amber', 'Heavy FII Selling', sprintf('FII stake dropped %.2f%% QoQ.', (float) $m->fii_holding_change_qoq));
        }

        $score = round(max(0.0, min(10.0, $score)), 1);
        $redCount = count(array_filter($flags, fn ($f) => $f['severity'] === 'red'));

        $verdict = match (true) {
            $redCount >= 2 || $score < 5.5 => 'Red Flag',
            $redCount === 1 || $score < 7.5 => 'Watch',
            default => 'Clean',
        };

        return [
            'score' => $score,
            'verdict' => $verdict,
            'flags' => $flags,
        ];
    }

    /**
     * @return array{severity: string, check: string, detail: string}
     */
    private function flag(string $severity, string $check, string $detail): array
    {
        return compact('severity', 'check', 'detail');
    }
}
