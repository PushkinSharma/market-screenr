<?php

namespace App\Services\Analysis;

use App\Models\Company;
use Illuminate\Support\Collection;

/**
 * Computes institutional sector rotation & market breadth across all synced India stocks.
 * Separates Leading, Upcoming (inflecting 3M acceleration), Weakening, and Lagging themes.
 */
class SectorRotationService
{
    /**
     * @return array{sectors: Collection<int, array<string, mixed>>, market_breadth: array<string, mixed>}
     */
    public function analyze(): array
    {
        $companies = Company::query()
            ->with('latestMetric')
            ->where('market', 'IN')
            ->where('is_active', true)
            ->whereHas('latestMetric', fn ($q) => $q->whereNotNull('current_price'))
            ->get();

        $totalWith50 = 0;
        $above50 = 0;
        $totalWith200 = 0;
        $above200 = 0;
        $breakoutsTotal = 0;
        $pullbacksTotal = 0;

        $enriched = $companies->map(function (Company $c) use (
            &$totalWith50, &$above50, &$totalWith200, &$above200, &$breakoutsTotal, &$pullbacksTotal
        ) {
            $m = $c->latestMetric;
            $above50Flag = $m?->distance_from_dma_50_pct !== null ? ((float) $m->distance_from_dma_50_pct > 0) : null;
            $above200Flag = $m?->distance_from_dma_200_pct !== null ? ((float) $m->distance_from_dma_200_pct > 0) : null;

            if ($above50Flag !== null) {
                $totalWith50++;
                if ($above50Flag) {
                    $above50++;
                }
            }
            if ($above200Flag !== null) {
                $totalWith200++;
                if ($above200Flag) {
                    $above200++;
                }
            }
            if ($m?->setup_stage === 'stage2_breakout') {
                $breakoutsTotal++;
            } elseif ($m?->setup_stage === 'pullback_at_support') {
                $pullbacksTotal++;
            }

            return [
                'company' => $c,
                'sector' => $this->canonicalSector($c->sector),
                'rs_3m' => $m?->rs_nifty500_3m !== null ? (float) $m->rs_nifty500_3m : null,
                'rs_6m' => $m?->rs_nifty500_6m !== null ? (float) $m->rs_nifty500_6m : null,
                'rs_composite' => $m?->rs_composite_score !== null ? (float) $m->rs_composite_score : null,
                'rs_rating' => $m?->rs_rating !== null ? (float) $m->rs_rating : null,
                'above_50' => $above50Flag,
                'above_200' => $above200Flag,
                'setup_stage' => $m?->setup_stage,
                'rsi_14' => $m?->rsi_14 !== null ? (float) $m->rsi_14 : null,
                'macd_curl' => $m?->macd_curl,
            ];
        });

        $sectors = $enriched
            ->filter(fn ($row) => $row['sector'] !== 'Unclassified')
            ->groupBy('sector')
            ->filter(fn (Collection $g) => $g->count() >= 2)
            ->map(function (Collection $g, string $sector) {
                $rs3mVals = $g->pluck('rs_3m')->filter(fn ($v) => $v !== null);
                $rs6mVals = $g->pluck('rs_6m')->filter(fn ($v) => $v !== null);
                $rsCompVals = $g->pluck('rs_composite')->filter(fn ($v) => $v !== null);

                $avgRs3m = $rs3mVals->isNotEmpty() ? round((float) $rs3mVals->avg(), 2) : null;
                $avgRs6m = $rs6mVals->isNotEmpty() ? round((float) $rs6mVals->avg(), 2) : null;
                $avgComp = $rsCompVals->isNotEmpty() ? round((float) $rsCompVals->avg(), 2) : null;

                // RS acceleration: positive when 3M outperformance is stronger than annualized half-6M pace
                $acceleration = ($avgRs3m !== null && $avgRs6m !== null)
                    ? round($avgRs3m - ($avgRs6m * 0.5), 2)
                    : $avgRs3m;

                $with50 = $g->filter(fn ($r) => $r['above_50'] !== null);
                $pctAbove50 = $with50->isNotEmpty()
                    ? round(($with50->where('above_50', true)->count() / $with50->count()) * 100, 0)
                    : 0.0;

                $with200 = $g->filter(fn ($r) => $r['above_200'] !== null);
                $pctAbove200 = $with200->isNotEmpty()
                    ? round(($with200->where('above_200', true)->count() / $with200->count()) * 100, 0)
                    : 0.0;

                $breakouts = $g->where('setup_stage', 'stage2_breakout')->count();
                $pullbacks = $g->where('setup_stage', 'pullback_at_support')->count();
                $uptrends = $g->whereIn('setup_stage', ['stage2_breakout', 'pullback_at_support', 'stage2_uptrend'])->count();
                $bullCurls = $g->where('macd_curl', 'bullish_curl')->count();

                // Quadrant classification (breadth leads price: strong >50-DMA breadth turning up flags Upcoming themes)
                $quadrant = match (true) {
                    ($avgRs3m ?? -99) > 2.0 && ($avgRs6m ?? -99) > 2.0 && $pctAbove50 >= 55 => 'leading',
                    (($avgRs3m ?? -99) > 1.0 && ($acceleration ?? -99) > 1.5)
                        || ($pctAbove50 >= 65 && ($avgRs3m ?? -99) >= -1.0 && ($avgRs6m ?? 99) <= 2.0) => 'upcoming',
                    ($avgRs6m ?? -99) > 2.0 && ($avgRs3m ?? 0) <= 1.0 => 'weakening',
                    default => 'lagging',
                };

                $leaders = $g
                    ->sortByDesc(fn ($r) => $r['rs_composite'] ?? -999)
                    ->take(3)
                    ->map(fn ($r) => [
                        'id' => $r['company']->id,
                        'symbol' => $r['company']->symbol,
                        'rs' => $r['rs_composite'],
                        'setup' => $r['setup_stage'],
                    ])
                    ->values()
                    ->all();

                return [
                    'sector' => $sector,
                    'count' => $g->count(),
                    'quadrant' => $quadrant,
                    'avg_rs_3m' => $avgRs3m,
                    'avg_rs_6m' => $avgRs6m,
                    'avg_rs_composite' => $avgComp,
                    'rs_acceleration' => $acceleration,
                    'pct_above_50dma' => $pctAbove50,
                    'pct_above_200dma' => $pctAbove200,
                    'breakouts' => $breakouts,
                    'pullbacks' => $pullbacks,
                    'uptrends' => $uptrends,
                    'bull_curls' => $bullCurls,
                    'leaders' => $leaders,
                ];
            })
            ->sortByDesc(fn ($s) => ($s['avg_rs_3m'] ?? -999) + (($s['rs_acceleration'] ?? 0) * 0.5))
            ->values();

        return [
            'sectors' => $sectors,
            'market_breadth' => [
                'universe_count' => $companies->count(),
                'pct_above_50dma' => $totalWith50 > 0 ? round(($above50 / $totalWith50) * 100, 1) : 0.0,
                'pct_above_200dma' => $totalWith200 > 0 ? round(($above200 / $totalWith200) * 100, 1) : 0.0,
                'breakouts_count' => $breakoutsTotal,
                'pullbacks_count' => $pullbacksTotal,
                'regime' => $this->breadthRegime($totalWith50 > 0 ? ($above50 / $totalWith50) * 100 : 50),
            ],
        ];
    }

    private function breadthRegime(float $pctAbove50): string
    {
        return match (true) {
            $pctAbove50 >= 65 => 'Risk-On Uptrend',
            $pctAbove50 >= 45 => 'Selective Stock-Pickers Market',
            $pctAbove50 >= 28 => 'Choppy / Defensive Rotation',
            default => 'Risk-Off / Cash Protection',
        };
    }

    private function canonicalSector(?string $raw): string
    {
        if (! $raw || trim($raw) === '') {
            return 'Unclassified';
        }

        $lower = strtolower(trim($raw));

        return match (true) {
            str_contains($lower, 'bank') => 'Banking',
            str_contains($lower, 'capital market') || str_contains($lower, 'exchange') || str_contains($lower, 'broking') || str_contains($lower, 'asset management') => 'Capital Markets',
            str_contains($lower, 'finance') || str_contains($lower, 'nbfc') || str_contains($lower, 'bfsi') || str_contains($lower, 'insurance') => 'Financials & NBFC',
            str_contains($lower, 'pharma') || str_contains($lower, 'healthcare') || str_contains($lower, 'hospital') || str_contains($lower, 'diagnostic') => 'Pharma & Healthcare',
            str_contains($lower, 'defence') || str_contains($lower, 'aerospace') => 'Defence & Aerospace',
            str_contains($lower, 'electrical') || str_contains($lower, 'cable') || str_contains($lower, 'capital good') || str_contains($lower, 'industrial') || str_contains($lower, 'engineering') => 'Cap Goods & T&D',
            str_contains($lower, 'power') || str_contains($lower, 'renewable') || str_contains($lower, 'utility') => 'Power & Renewables',
            str_contains($lower, 'auto') => 'Auto & Ancillaries',
            str_contains($lower, 'chemical') || str_contains($lower, 'fertilizer') || str_contains($lower, 'agro') => 'Chemicals & Materials',
            str_contains($lower, 'textile') || str_contains($lower, 'apparel') => 'Textiles & Apparel',
            str_contains($lower, 'it') || str_contains($lower, 'software') || str_contains($lower, 'tech') => 'IT & Digital',
            str_contains($lower, 'metal') || str_contains($lower, 'mining') || str_contains($lower, 'steel') || str_contains($lower, 'aluminium') => 'Metals & Mining',
            str_contains($lower, 'realty') || str_contains($lower, 'real estate') || str_contains($lower, 'construction') || str_contains($lower, 'infra') || str_contains($lower, 'cement') => 'Infra, Cement & Realty',
            str_contains($lower, 'consumer') || str_contains($lower, 'fmcg') || str_contains($lower, 'retail') || str_contains($lower, 'hotel') || str_contains($lower, 'leisure') => 'Consumer & Hotels',
            str_contains($lower, 'oil') || str_contains($lower, 'gas') || str_contains($lower, 'energy') || str_contains($lower, 'petro') => 'Oil, Gas & Energy',
            str_contains($lower, 'telecom') => 'Telecom',
            default => $raw,
        };
    }
}
