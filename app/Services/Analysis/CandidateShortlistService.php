<?php

namespace App\Services\Analysis;

use App\Models\CandidateBrief;
use App\Models\Company;
use App\Models\Family\AlphaExperiment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Plain-English Candidate Shortlist service.
 * Pairs Antigravity business & operations opinions with live prices, buy-zone status,
 * dynamic rupee sizing, and 1-click Alpha Lab entry.
 */
class CandidateShortlistService
{
    public function __construct(
        private MomentumScannerService $scanner,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function snapshot(
        float $tacticalBudgetInr = 1000000.0,
        bool $excludeHeld = false,
        string $verdictFilter = 'all',
        bool $actionableOnly = false,
    ): array {
        $budget = max(50000.0, $tacticalBudgetInr);
        $held = array_flip($this->scanner->heldSymbols());
        $alphaOpen = array_flip($this->openAlphaSymbols());

        $briefs = CandidateBrief::query()
            ->with([
                'company.latestMetric',
                'company.intel' => fn ($q) => $q->where('intel_type', 'forensic_memo')->latest('published_at')->limit(1),
            ])
            ->where('is_active', true)
            ->orderByRaw("CASE verdict WHEN 'enter' THEN 1 WHEN 'buy_on_dip' THEN 2 WHEN 'watch' THEN 3 ELSE 4 END")
            ->orderByRaw("CASE conviction WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END")
            ->orderByDesc('reviewed_at')
            ->get();

        $allItems = $briefs->map(function (CandidateBrief $brief) use ($budget, $held, $alphaOpen) {
            $company = $brief->company;
            $m = $company?->latestMetric;
            $sym = strtoupper($brief->symbol);

            $livePrice = $m?->current_price !== null ? (float) $m->current_price : null;
            $dma50 = $m?->dma_50 !== null ? (float) $m->dma_50 : null;
            $stopLoss = $brief->stop_loss ?? ($dma50 !== null ? round($dma50, 2) : null);

            $allocPct = $brief->suggested_allocation_pct;
            $suggestedAmount = $brief->suggested_amount_inr;
            if ($suggestedAmount === null && $allocPct !== null && $allocPct > 0) {
                $suggestedAmount = round(($budget * ($allocPct / 100.0)) / 1000.0) * 1000.0;
            }
            if ($allocPct === null && $suggestedAmount !== null && $budget > 0) {
                $allocPct = round(($suggestedAmount / $budget) * 100.0, 1);
            }

            $suggestedQty = ($livePrice !== null && $livePrice > 0 && $suggestedAmount !== null && $suggestedAmount > 0)
                ? max(1, (int) floor($suggestedAmount / $livePrice))
                : null;

            $downsideRiskPct = ($livePrice !== null && $livePrice > 0 && $stopLoss !== null && $stopLoss > 0 && $livePrice > $stopLoss)
                ? round((($livePrice - $stopLoss) / $livePrice) * 100.0, 1)
                : null;

            $rupeeAtRisk = ($suggestedAmount !== null && $downsideRiskPct !== null)
                ? round($suggestedAmount * ($downsideRiskPct / 100.0), 0)
                : null;

            $upsidePct = ($livePrice !== null && $livePrice > 0 && $brief->target_price !== null && $brief->target_price > $livePrice)
                ? round((($brief->target_price - $livePrice) / $livePrice) * 100.0, 1)
                : null;

            $zoneState = $this->evaluateBuyZone($livePrice, $brief->buy_zone_low, $brief->buy_zone_high, $stopLoss, $brief->verdict);

            $daysToEvent = null;
            if ($brief->next_event_date !== null && $brief->next_event_date->gte(today())) {
                $daysToEvent = (int) today()->diffInDays($brief->next_event_date, false);
            }

            return [
                'id' => $brief->id,
                'company_id' => $company?->id,
                'symbol' => $sym,
                'name' => $company?->name ?: $sym,
                'sector' => $company?->sector ?: 'Unclassified',
                'is_held' => isset($held[$sym]),
                'in_alpha_lab' => isset($alphaOpen[$sym]),
                'verdict' => $brief->verdict,
                'verdict_label' => $brief->verdictLabel(),
                'conviction' => $brief->conviction,
                'opinion_summary' => $brief->opinion_summary,
                'business_summary' => $brief->business_summary,
                'why_now' => $brief->why_now,
                'key_risk' => $brief->key_risk,
                'sector_story' => $brief->sector_story,
                'live_price' => $livePrice,
                'buy_zone_low' => $brief->buy_zone_low,
                'buy_zone_high' => $brief->buy_zone_high,
                'stop_loss' => $stopLoss,
                'target_price' => $brief->target_price,
                'suggested_allocation_pct' => $allocPct,
                'suggested_amount_inr' => $suggestedAmount,
                'suggested_qty' => $suggestedQty,
                'downside_risk_pct' => $downsideRiskPct,
                'rupee_at_risk' => $rupeeAtRisk,
                'upside_pct' => $upsidePct,
                'horizon' => $brief->horizon ?: '3–9 months',
                'zone_status' => $zoneState['status'],
                'zone_label' => $zoneState['label'],
                'is_actionable_now' => $zoneState['actionable'],
                'next_event_date' => $brief->next_event_date?->format('M j, Y'),
                'next_event_iso' => $brief->next_event_date?->toDateString(),
                'next_event_label' => $brief->next_event_label,
                'days_to_event' => $daysToEvent,
                'authored_by' => $brief->authored_by,
                'reviewed_at' => $brief->reviewed_at?->format('M j, Y') ?? $brief->updated_at?->format('M j, Y'),
                'has_full_memo' => $company?->intel?->isNotEmpty() ?? false,
                'metrics' => [
                    'pe' => $m?->current_pe !== null ? (float) $m->current_pe : null,
                    'roce' => $m?->roce !== null ? (float) $m->roce : null,
                    'forensic_score' => $m?->forensic_score !== null ? (float) $m->forensic_score : null,
                    'rs_rating' => $m?->rs_rating !== null ? (float) $m->rs_rating : null,
                    'rsi_14' => $m?->rsi_14 !== null ? (float) $m->rsi_14 : null,
                    'dma_50' => $dma50,
                    'setup_label' => $m?->setupLabel() ?? '—',
                ],
            ];
        });

        $counts = [
            'all' => $allItems->count(),
            'enter' => $allItems->where('verdict', 'enter')->count(),
            'buy_on_dip' => $allItems->where('verdict', 'buy_on_dip')->count(),
            'watch' => $allItems->where('verdict', 'watch')->count(),
            'avoid' => $allItems->where('verdict', 'avoid')->count(),
            'actionable_now' => $allItems->where('is_actionable_now', true)->count(),
        ];

        $plannedDeploymentInr = (float) $allItems
            ->whereIn('verdict', ['enter', 'buy_on_dip'])
            ->where('in_alpha_lab', false)
            ->sum('suggested_amount_inr');

        $filtered = $allItems
            ->when($excludeHeld, fn (Collection $c) => $c->where('is_held', false))
            ->when($verdictFilter !== 'all', fn (Collection $c) => $c->where('verdict', $verdictFilter))
            ->when($actionableOnly, fn (Collection $c) => $c->where('is_actionable_now', true))
            ->values();

        // Top unreviewed scanner leads so user knows what else Antigravity can research next
        $reviewedSymbols = $allItems->pluck('symbol')->flip();
        $scannerSnap = $this->scanner->snapshot(excludeHeld: true);
        $unreviewedLeads = $scannerSnap['breakouts']
            ->merge($scannerSnap['pullbacks'])
            ->merge($scannerSnap['uptrends'])
            ->unique('id')
            ->reject(fn ($r) => $reviewedSymbols->has(strtoupper((string) $r['symbol'])))
            ->sortByDesc('readiness')
            ->take(5)
            ->values();

        return [
            'budget_inr' => $budget,
            'counts' => $counts,
            'planned_deployment_inr' => round($plannedDeploymentInr, 0),
            'breadth' => $scannerSnap['breadth'],
            'items' => $filtered,
            'all_items' => $allItems,
            'unreviewed_leads' => $unreviewedLeads,
        ];
    }

    /**
     * @return array{status: string, label: string, actionable: bool}
     */
    private function evaluateBuyZone(?float $live, ?float $low, ?float $high, ?float $stop, string $verdict): array
    {
        if ($verdict === 'avoid') {
            return ['status' => 'avoid', 'label' => 'Skip — thesis rejected', 'actionable' => false];
        }

        if ($live === null || $live <= 0) {
            return ['status' => 'unknown', 'label' => 'Price pending sync', 'actionable' => false];
        }

        if ($stop !== null && $live <= $stop) {
            return ['status' => 'below_stop', 'label' => 'Below stop-loss — wait', 'actionable' => false];
        }

        if ($low !== null && $high !== null && $high > 0) {
            if ($live >= $low * 0.99 && $live <= $high * 1.015) {
                return [
                    'status' => 'in_zone',
                    'label' => 'In buy zone now',
                    'actionable' => in_array($verdict, ['enter', 'buy_on_dip'], true),
                ];
            }

            if ($live > $high * 1.015) {
                $pullbackPct = round((($live - $high) / $live) * 100.0, 1);
                if ($pullbackPct <= 3.0) {
                    return [
                        'status' => 'near_zone',
                        'label' => sprintf('%.1f%% above buy zone', $pullbackPct),
                        'actionable' => $verdict === 'enter',
                    ];
                }

                return [
                    'status' => 'above_zone',
                    'label' => sprintf('Wait for -%.1f%% dip', $pullbackPct),
                    'actionable' => false,
                ];
            }

            return [
                'status' => 'below_zone',
                'label' => 'Below buy zone — recheck thesis',
                'actionable' => false,
            ];
        }

        if ($verdict === 'enter') {
            return ['status' => 'in_zone', 'label' => 'Actionable at market', 'actionable' => true];
        }

        return ['status' => 'watch', 'label' => 'Monitoring setup', 'actionable' => false];
    }

    /**
     * @return array<int, string>
     */
    private function openAlphaSymbols(): array
    {
        if (! config('market_screenr.family.enabled')) {
            return [];
        }

        try {
            if (! Schema::connection('family')->hasTable('alpha_experiments')) {
                return [];
            }

            return AlphaExperiment::query()
                ->whereIn('status', ['open', 'partial_exit'])
                ->pluck('symbol')
                ->map(fn ($s) => strtoupper((string) $s))
                ->unique()
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }
}
