<?php

namespace App\Services\Family;

use App\Models\Company;
use App\Models\CompanyMetric;
use App\Models\Family\FamilyHolding;
use App\Models\Family\FamilyMember;
use App\Models\Family\FamilyMutualFund;
use App\Models\PriceHistory;
use Illuminate\Support\Collection;

class FamilyPortfolioService
{
    public function __construct(
        private FamilyDatabaseManager $db,
        private FamilyImportService $importer,
    ) {}

    /**
     * Build full live 3-PAN + per-member portfolio valuation snapshot.
     *
     * @return array<string, mixed>
     */
    public function snapshot(?string $memberSlug = null): array
    {
        $this->importer->ensureDemoSeededIfEmpty();

        $allMembers = FamilyMember::query()
            ->with(['holdings', 'mutualFunds'])
            ->orderBy('id')
            ->get();

        $symbols = $allMembers
            ->flatMap(fn (FamilyMember $m) => $m->holdings->pluck('symbol'))
            ->unique()
            ->values();

        $companiesBySymbol = Company::query()
            ->with('latestMetric')
            ->where('market', 'IN')
            ->whereIn('symbol', $symbols)
            ->get()
            ->keyBy('symbol');

        $prevCloseByCompanyId = $this->previousCloses($companiesBySymbol);

        $memberSummaries = [];
        $allEnrichedHoldings = collect();

        foreach ($allMembers as $member) {
            $directValue = 0.0;
            $directCost = 0.0;
            $directExactPnl = 0.0;
            $directDayChange = 0.0;
            $memberHoldings = [];

            foreach ($member->holdings as $holding) {
                $company = $companiesBySymbol->get($holding->symbol);
                $metric = $company?->latestMetric;
                $livePrice = $metric?->current_price !== null ? (float) $metric->current_price : null;
                $prevClose = $company ? ($prevCloseByCompanyId[$company->id] ?? null) : null;
                $dayChangePct = ($livePrice !== null && $prevClose !== null && $prevClose > 0)
                    ? round((($livePrice - $prevClose) / $prevClose) * 100, 2)
                    : null;

                $enriched = $this->valueHolding($holding, $company, $metric, $livePrice, $dayChangePct);
                $enriched['member_slug'] = $member->slug;
                $enriched['member_name'] = $member->name;

                $directValue += $enriched['market_value_inr'];
                $directCost += $enriched['cost_basis_inr'] ?? 0.0;
                $directExactPnl += $enriched['unrealized_pnl_inr'] ?? 0.0;
                $directDayChange += $enriched['day_change_inr'] ?? 0.0;

                $memberHoldings[] = $enriched;
                $allEnrichedHoldings->push($enriched);
            }

            $mfValue = (float) $member->mutualFunds->sum('value_inr');
            $mfGain = (float) $member->mutualFunds->sum('gain_inr');
            $regularMfValue = (float) $member->mutualFunds->where('plan', 'regular')->sum('value_inr');
            $directMfValue = (float) $member->mutualFunds->where('plan', 'direct')->sum('value_inr');
            $monthlySip = (float) $member->mutualFunds->sum('sip_inr');

            $totalEquity = $directValue + $mfValue + $member->deployable_cash_inr + $member->us_equity_inr;

            // Compute weight within this member's total portfolio
            foreach ($memberHoldings as &$item) {
                $item['member_weight_pct'] = $totalEquity > 0
                    ? round(($item['market_value_inr'] / $totalEquity) * 100, 2)
                    : 0.0;
            }
            unset($item);

            $memberSummaries[$member->slug] = [
                'member' => $member,
                'direct_value_inr' => round($directValue, 2),
                'direct_cost_inr' => round($directCost, 2),
                'direct_pnl_inr' => round($directExactPnl, 2),
                'direct_pnl_pct' => $directCost > 0 ? round(($directExactPnl / $directCost) * 100, 2) : null,
                'day_change_inr' => round($directDayChange, 2),
                'mf_value_inr' => round($mfValue, 2),
                'mf_gain_inr' => round($mfGain, 2),
                'regular_mf_value_inr' => round($regularMfValue, 2),
                'direct_mf_value_inr' => round($directMfValue, 2),
                'monthly_sip_inr' => round($monthlySip, 2),
                'deployable_cash_inr' => round($member->deployable_cash_inr, 2),
                'us_equity_inr' => round($member->us_equity_inr, 2),
                'total_value_inr' => round($totalEquity, 2),
                'holdings' => collect($memberHoldings)->sortByDesc('market_value_inr')->values(),
                'mutual_funds' => $member->mutualFunds,
            ];
        }

        $combinedTotal = (float) collect($memberSummaries)->sum('total_value_inr');

        // Recompute family-level weight on every holding
        $allEnrichedHoldings = $allEnrichedHoldings->map(function (array $h) use ($combinedTotal, $memberSummaries) {
            $memberTotal = $memberSummaries[$h['member_slug']]['total_value_inr'] ?? 0.0;
            $h['member_weight_pct'] = $memberTotal > 0 ? round(($h['market_value_inr'] / $memberTotal) * 100, 2) : 0.0;
            $h['family_weight_pct'] = $combinedTotal > 0 ? round(($h['market_value_inr'] / $combinedTotal) * 100, 2) : 0.0;

            return $h;
        });

        // Filtered scope (combined or single member)
        $isSingleScope = $memberSlug !== null && isset($memberSummaries[$memberSlug]);
        $scopedHoldings = $isSingleScope
            ? $allEnrichedHoldings->where('member_slug', $memberSlug)->values()
            : $allEnrichedHoldings->values();

        $scopedMembers = $isSingleScope
            ? collect([$memberSummaries[$memberSlug]])
            : collect($memberSummaries)->values();

        $scopedMemberModels = $isSingleScope
            ? $allMembers->where('slug', $memberSlug)->values()
            : $allMembers;

        $scopeTotal = (float) $scopedMembers->sum('total_value_inr');
        $scopeDirect = (float) $scopedMembers->sum('direct_value_inr');
        $scopeMf = (float) $scopedMembers->sum('mf_value_inr');
        $scopeCash = (float) $scopedMembers->sum('deployable_cash_inr');
        $scopeUs = (float) $scopedMembers->sum('us_equity_inr');
        $scopePnl = (float) $scopedMembers->sum('direct_pnl_inr') + (float) $scopedMembers->sum('mf_gain_inr');
        $scopeDayChange = (float) $scopedMembers->sum('day_change_inr');
        $scopeRegularMf = (float) $scopedMembers->sum('regular_mf_value_inr');
        $scopeSip = (float) $scopedMembers->sum('monthly_sip_inr');

        // Scope-aware aggregations: single PAN view shows ONLY that PAN's concentration & exposure
        $stockAgg = $this->aggregateBySymbol($scopedHoldings, $scopeTotal);
        $sectorAgg = $this->aggregateByField($scopedHoldings, 'normalized_sector', $scopeTotal);
        $groupAgg = $this->aggregateByField($scopedHoldings->filter(fn ($h) => filled($h['corporate_group'])), 'corporate_group', $scopeTotal);
        $amcAgg = $this->aggregateMutualFundsByAmc($scopedMemberModels);

        return [
            'is_demo' => $this->db->isUsingDemoData(),
            'active_scope' => $isSingleScope ? $memberSlug : 'combined',
            'active_scope_label' => $isSingleScope ? $memberSummaries[$memberSlug]['member']->name : 'Combined 3-PAN',
            'active_member_mandate' => $isSingleScope ? $memberSummaries[$memberSlug]['member']->mandate : null,
            'totals' => [
                'total_value_inr' => round($scopeTotal, 2),
                'direct_value_inr' => round($scopeDirect, 2),
                'mf_value_inr' => round($scopeMf, 2),
                'regular_mf_value_inr' => round($scopeRegularMf, 2),
                'estimated_annual_regular_ter_drag_inr' => round($scopeRegularMf * 0.0085, 0),
                'deployable_cash_inr' => round($scopeCash, 2),
                'us_equity_inr' => round($scopeUs, 2),
                'unrealized_pnl_inr' => round($scopePnl, 2),
                'day_change_inr' => round($scopeDayChange, 2),
                'monthly_sip_inr' => round($scopeSip, 2),
                'combined_family_total_inr' => round($combinedTotal, 2),
            ],
            'members' => $memberSummaries,
            'holdings' => $scopedHoldings->sortByDesc('market_value_inr')->values(),
            'all_holdings' => $allEnrichedHoldings->sortByDesc('market_value_inr')->values(),
            'combined_stocks' => $stockAgg,
            'sector_allocation' => $sectorAgg,
            'group_exposure' => $groupAgg,
            'amc_exposure' => $amcAgg,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function valueHolding(
        FamilyHolding $holding,
        ?Company $company,
        ?CompanyMetric $metric,
        ?float $livePrice,
        ?float $dayChangePct,
    ): array {
        $qty = $holding->qty;
        $avgPrice = $holding->avg_price;
        $estValue = $holding->est_value_inr;

        $marketValue = 0.0;
        $costBasis = null;
        $pnl = null;
        $pnlPct = null;
        $isEstimated = false;

        if ($qty !== null && $qty > 0 && $livePrice !== null) {
            $marketValue = $qty * $livePrice;
            if ($avgPrice !== null && $avgPrice > 0) {
                $costBasis = $qty * $avgPrice;
                $pnl = $marketValue - $costBasis;
                $pnlPct = round(($pnl / $costBasis) * 100, 2);
            } else {
                $isEstimated = true;
            }
        } elseif ($estValue !== null && $estValue > 0) {
            $marketValue = $estValue;
            $isEstimated = true;
        } elseif ($qty !== null && $avgPrice !== null) {
            $marketValue = $qty * $avgPrice;
            $costBasis = $marketValue;
            $pnl = 0.0;
            $pnlPct = 0.0;
        }

        $dayChangeInr = $dayChangePct !== null
            ? round($marketValue * ($dayChangePct / (100 + $dayChangePct)), 2)
            : null;

        return [
            'id' => $holding->id,
            'company_id' => $company?->id,
            'symbol' => $holding->symbol,
            'yahoo_ticker' => $holding->yahoo_ticker ?: $company?->yahoo_symbol,
            'sector' => $holding->sector ?: $company?->sector ?: 'Other',
            'normalized_sector' => $holding->normalized_sector ?: 'Other',
            'corporate_group' => $holding->corporate_group,
            'qty' => $qty,
            'lt_qty' => $holding->lt_qty,
            'st_qty' => $qty !== null ? max(0.0, $qty - (float) ($holding->lt_qty ?? 0)) : null,
            'avg_price' => $avgPrice,
            'live_price' => $livePrice,
            'day_change_pct' => $dayChangePct,
            'day_change_inr' => $dayChangeInr,
            'market_value_inr' => round($marketValue, 2),
            'cost_basis_inr' => $costBasis !== null ? round($costBasis, 2) : null,
            'unrealized_pnl_inr' => $pnl !== null ? round($pnl, 2) : null,
            'unrealized_pnl_pct' => $pnlPct,
            'valuation_mode' => $holding->valuation_mode,
            'is_estimated' => $isEstimated,
            'status' => $holding->status,
            'notes' => $holding->notes,
            // Technical snapshot from CompanyMetric
            'dma_20' => $metric?->dma_20 !== null ? (float) $metric->dma_20 : null,
            'dma_50' => $metric?->dma_50 !== null ? (float) $metric->dma_50 : null,
            'dma_200' => $metric?->dma_200 !== null ? (float) $metric->dma_200 : null,
            'distance_from_dma_50_pct' => $metric?->distance_from_dma_50_pct !== null ? (float) $metric->distance_from_dma_50_pct : null,
            'distance_from_dma_200_pct' => $metric?->distance_from_dma_200_pct !== null ? (float) $metric->distance_from_dma_200_pct : null,
            'rsi_14' => $metric?->rsi_14 !== null ? (float) $metric->rsi_14 : null,
            'macd_curl' => $metric?->macd_curl,
            'macd_histogram' => $metric?->macd_histogram !== null ? (float) $metric->macd_histogram : null,
            'volume_dryup_ratio' => $metric?->volume_dryup_ratio !== null ? (float) $metric->volume_dryup_ratio : null,
            'consecutive_closes_below_dma_50' => $metric?->consecutive_closes_below_dma_50,
            'trailing_stop_signal' => $metric?->trailing_stop_signal,
            'rs_composite_score' => $metric?->rs_composite_score !== null ? (float) $metric->rs_composite_score : null,
            'setup_stage' => $metric?->setup_stage,
            'forensic_score' => $metric?->forensic_score !== null ? (float) $metric->forensic_score : null,
        ];
    }

    /**
     * @param  Collection<string, Company>  $companiesBySymbol
     * @return array<int, float>
     */
    private function previousCloses(Collection $companiesBySymbol): array
    {
        $ids = $companiesBySymbol->pluck('id')->all();
        if (empty($ids)) {
            return [];
        }

        $recent = PriceHistory::query()
            ->whereIn('company_id', $ids)
            ->orderByDesc('trade_date')
            ->get(['company_id', 'close'])
            ->groupBy('company_id');

        $prev = [];
        foreach ($recent as $companyId => $rows) {
            if ($rows->count() >= 2 && $rows[1]->close !== null) {
                $prev[(int) $companyId] = (float) $rows[1]->close;
            }
        }

        return $prev;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $holdings
     * @return Collection<int, array<string, mixed>>
     */
    private function aggregateBySymbol(Collection $holdings, float $totalPortfolio): Collection
    {
        return $holdings
            ->groupBy('symbol')
            ->map(function (Collection $group, string $symbol) use ($totalPortfolio) {
                $value = (float) $group->sum('market_value_inr');
                $first = $group->first();

                return [
                    'symbol' => $symbol,
                    'company_id' => $first['company_id'],
                    'sector' => $first['normalized_sector'],
                    'corporate_group' => $first['corporate_group'],
                    'owners' => $group->pluck('member_name')->unique()->values()->all(),
                    'owner_slugs' => $group->pluck('member_slug')->unique()->values()->all(),
                    'total_value_inr' => round($value, 2),
                    'family_weight_pct' => $totalPortfolio > 0 ? round(($value / $totalPortfolio) * 100, 2) : 0.0,
                    'live_price' => $first['live_price'],
                    'rsi_14' => $first['rsi_14'],
                    'macd_curl' => $first['macd_curl'],
                    'trailing_stop_signal' => $first['trailing_stop_signal'],
                    'statuses' => $group->pluck('status')->unique()->values()->all(),
                ];
            })
            ->sortByDesc('total_value_inr')
            ->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $holdings
     * @return Collection<int, array<string, mixed>>
     */
    private function aggregateByField(Collection $holdings, string $field, float $denominator): Collection
    {
        return $holdings
            ->groupBy($field)
            ->map(function (Collection $group, string $label) use ($denominator) {
                $value = (float) $group->sum('market_value_inr');

                return [
                    'label' => $label,
                    'value_inr' => round($value, 2),
                    'weight_pct' => $denominator > 0 ? round(($value / $denominator) * 100, 2) : 0.0,
                    'symbols' => $group->pluck('symbol')->unique()->values()->all(),
                ];
            })
            ->sortByDesc('value_inr')
            ->values();
    }

    /**
     * @param  Collection<int, FamilyMember>  $members
     * @return Collection<int, array<string, mixed>>
     */
    private function aggregateMutualFundsByAmc(Collection $members): Collection
    {
        $funds = $members->flatMap(fn (FamilyMember $m) => $m->mutualFunds->map(function (FamilyMutualFund $f) use ($m) {
            return [
                'member_name' => $m->name,
                'member_slug' => $m->slug,
                'amc' => $f->amc ?: 'Other AMC',
                'plan' => $f->plan,
                'value_inr' => $f->value_inr,
                'sip_inr' => $f->sip_inr,
                'fund_manager' => $f->fund_manager,
            ];
        }));

        $totalMf = (float) $funds->sum('value_inr');

        return $funds
            ->groupBy('amc')
            ->map(function (Collection $group, string $amc) use ($totalMf) {
                $value = (float) $group->sum('value_inr');
                $sip = (float) $group->sum('sip_inr');

                return [
                    'amc' => $amc,
                    'value_inr' => round($value, 2),
                    'mf_share_pct' => $totalMf > 0 ? round(($value / $totalMf) * 100, 2) : 0.0,
                    'sip_inr' => round($sip, 2),
                    'plans' => $group->pluck('plan')->unique()->values()->all(),
                    'members' => $group->pluck('member_name')->unique()->values()->all(),
                ];
            })
            ->sortByDesc('value_inr')
            ->values();
    }
}
