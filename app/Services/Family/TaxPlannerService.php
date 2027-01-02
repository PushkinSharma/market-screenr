<?php

namespace App\Services\Family;

use App\Models\Family\FamilyMember;
use App\Models\Family\FamilyRealizedGain;
use App\Models\Family\FamilyRotationTranche;
use App\Models\Family\FamilyRule;
use App\Models\Family\FamilyTaxLot;
use Carbon\Carbon;

class TaxPlannerService
{
    public function __construct(
        private FamilyImportService $importer,
    ) {}

    public function financialYearForDate(Carbon $date): string
    {
        $startYear = $date->month >= 4 ? $date->year : $date->year - 1;
        $endShort = substr((string) ($startYear + 1), -2);

        return sprintf('FY%s-%s', substr((string) $startYear, -2), $endShort);
    }

    /**
     * Build complete 3-PAN Tax & Rotation Planner state for a selected financial year.
     *
     * @return array<string, mixed>
     */
    public function dashboard(string $selectedFy = 'FY27-28'): array
    {
        $this->importer->ensureDemoSeededIfEmpty();

        $exemptionPerPan = (float) config('market_screenr.family.tax.sec_112a_exemption_inr', 125000);
        $ltcgRate = (float) config('market_screenr.family.tax.ltcg_rate_with_cess', 0.13);
        $stcgRate = (float) config('market_screenr.family.tax.stcg_rate_with_cess', 0.208);

        $members = FamilyMember::query()
            ->with(['holdings', 'mutualFunds', 'realizedGains', 'rotationTranches'])
            ->orderBy('id')
            ->get();

        $locks = FamilyRule::query()
            ->where('rule_type', 'tax_lock')
            ->where('is_active', true)
            ->get()
            ->keyBy('target');

        $panMeters = [];
        $fy26LockAlerts = [];

        foreach ($members as $member) {
            // FY26-27 status (Sec 112 non-equity + Sec 112A equity + Sec 70 STCL offset interaction)
            $fy26Gains = $member->realizedGains->where('financial_year', 'FY26-27');
            $sec112NonEq = (float) $fy26Gains->where('asset_class', 'sec_112_non_equity')->sum('realized_gain_inr');
            $sec112aEqFy26 = (float) $fy26Gains->where('asset_class', 'sec_112a_equity')->sum('realized_gain_inr');
            $stcgEqFy26 = (float) $fy26Gains->where('asset_class', 'stcg_equity')->sum('realized_gain_inr');

            // Under Sec 70, both Sec 112A LTCL and equity STCL can offset Sec 112 LTCG
            $netTaxableSec112 = max(0.0, $sec112NonEq + min(0.0, $sec112aEqFy26) + min(0.0, $stcgEqFy26));
            $lockRule = $locks->get($member->slug);

            if ($lockRule) {
                $cfg = $lockRule->config ?? [];
                $lockUntil = (string) ($cfg['lock_until'] ?? '2027-03-31');
                $fy26LockAlerts[] = [
                    'member_slug' => $member->slug,
                    'member_name' => $member->name,
                    'lock_until' => $lockUntil,
                    'days_remaining' => max(0, (int) today()->diffInDays(Carbon::parse($lockUntil), false)),
                    'sec_112_etf_ltcg_inr' => $sec112NonEq,
                    'sec_112a_ltcl_inr' => $sec112aEqFy26 + min(0.0, $stcgEqFy26),
                    'net_taxable_sec112_inr' => $netTaxableSec112,
                    'est_sec112_tax_inr' => round($netTaxableSec112 * $ltcgRate, 0),
                    'reason' => (string) ($cfg['reason'] ?? 'FY26-27 equity LTCG lock active'),
                ];
            }

            // Selected FY meter
            $fyRealized = $member->realizedGains->where('financial_year', $selectedFy);
            $realized112a = (float) $fyRealized->where('asset_class', 'sec_112a_equity')->sum('realized_gain_inr');
            $realizedStcg = (float) $fyRealized->where('asset_class', 'stcg_equity')->sum('realized_gain_inr');
            $realizedSec112 = (float) $fyRealized->where('asset_class', 'sec_112_non_equity')->sum('realized_gain_inr');

            $fyTranches = $member->rotationTranches
                ->where('financial_year', $selectedFy)
                ->whereIn('status', ['planned', 'ready']);

            $planned112a = (float) $fyTranches->where('tax_bucket', 'sec_112a_equity')->sum('estimated_gain_inr');
            $plannedStcg = (float) $fyTranches->where('tax_bucket', 'stcg_equity')->sum('estimated_gain_inr');

            $total112a = $realized112a + $planned112a;
            $totalStcg = $realizedStcg + $plannedStcg;

            // Sec 70 set-off: apply LTCL to Sec 112 LTCG; apply STCL to Sec 112 first, then leftover STCL to Sec 112A
            $stclPool = abs(min(0.0, $totalStcg));
            $sec112AfterLtcl = max(0.0, $realizedSec112 + min(0.0, $total112a));
            $stclUsedOnSec112 = min($stclPool, $sec112AfterLtcl);
            $taxableSec112Selected = max(0.0, $sec112AfterLtcl - $stclUsedOnSec112);

            $remainingStcl = max(0.0, $stclPool - $stclUsedOnSec112);
            $net112aAfterStcl = $total112a > 0 ? max(0.0, $total112a - $remainingStcl) : $total112a;

            $taxable112a = max(0.0, $net112aAfterStcl - $exemptionPerPan);
            $exemptionUsed = max(0.0, min($exemptionPerPan, max(0.0, $net112aAfterStcl)));
            $exemptionRemaining = max(0.0, $exemptionPerPan - $exemptionUsed);

            $taxableStcg = max(0.0, $totalStcg);

            $estTax = round(($taxable112a * $ltcgRate) + ($taxableSec112Selected * $ltcgRate) + ($taxableStcg * $stcgRate), 0);

            $panMeters[$member->slug] = [
                'member' => $member,
                'exemption_limit_inr' => $exemptionPerPan,
                'realized_112a_inr' => round($realized112a, 2),
                'planned_112a_inr' => round($planned112a, 2),
                'total_112a_inr' => round($total112a, 2),
                'exemption_used_inr' => round($exemptionUsed, 2),
                'exemption_remaining_inr' => round($exemptionRemaining, 2),
                'utilization_pct' => $exemptionPerPan > 0 ? round(min(100, ($exemptionUsed / $exemptionPerPan) * 100), 1) : 0,
                'taxable_112a_inr' => round($taxable112a, 2),
                'taxable_stcg_inr' => round($taxableStcg, 2),
                'estimated_tax_inr' => $estTax,
                'has_active_lock' => $lockRule !== null && $selectedFy === ($lockRule->config['financial_year'] ?? 'FY26-27'),
            ];
        }

        // Tranches list + brokerage comparison
        $tranches = FamilyRotationTranche::query()
            ->with('member')
            ->orderByRaw("CASE status WHEN 'ready' THEN 1 WHEN 'planned' THEN 2 WHEN 'deferred' THEN 3 ELSE 4 END")
            ->orderBy('planned_date')
            ->get();

        $equityTurnover = (float) $tranches
            ->whereIn('action_type', ['trim_equity', 'exit_equity'])
            ->whereIn('status', ['planned', 'ready'])
            ->sum('planned_amount_inr');

        $fullServiceCost = round($equityTurnover * ((float) config('market_screenr.family.tax.full_service_brokerage_pct', 0.50) / 100), 0);
        $negotiatedCost = round($equityTurnover * ((float) config('market_screenr.family.tax.negotiated_brokerage_pct', 0.10) / 100), 0);

        // Upcoming ST -> LT vesting schedule (lots vesting in the next 14 months)
        $upcomingLots = FamilyTaxLot::query()
            ->with(['holding.member'])
            ->whereDate('vests_lt_on', '>=', today()->toDateString())
            ->orderBy('vests_lt_on')
            ->get()
            ->map(function (FamilyTaxLot $lot) {
                return [
                    'id' => $lot->id,
                    'member_name' => $lot->holding?->member?->name ?? 'Member',
                    'symbol' => $lot->holding?->symbol ?? '—',
                    'qty' => $lot->qty,
                    'buy_price' => $lot->buy_price,
                    'buy_date' => $lot->buy_date?->format('Y-m-d'),
                    'vests_lt_on' => $lot->vests_lt_on?->format('Y-m-d'),
                    'vest_month' => $lot->vests_lt_on?->format('M Y') ?? '—',
                    'days_to_lt' => $lot->vests_lt_on ? max(0, (int) today()->diffInDays($lot->vests_lt_on, false)) : 0,
                    'is_estimated' => $lot->is_estimated,
                    'notes' => $lot->notes,
                ];
            });

        $combinedExemption = $exemptionPerPan * max(1, $members->count());
        $combinedUsed = (float) collect($panMeters)->sum('exemption_used_inr');
        $combinedRemaining = (float) collect($panMeters)->sum('exemption_remaining_inr');
        $combinedTax = (float) collect($panMeters)->sum('estimated_tax_inr');

        return [
            'selected_fy' => $selectedFy,
            'fy26_locks' => $fy26LockAlerts,
            'pan_meters' => $panMeters,
            'combined' => [
                'pan_count' => $members->count(),
                'exemption_limit_inr' => $combinedExemption,
                'exemption_used_inr' => round($combinedUsed, 2),
                'exemption_remaining_inr' => round($combinedRemaining, 2),
                'estimated_tax_inr' => round($combinedTax, 0),
                'planned_equity_turnover_inr' => round($equityTurnover, 2),
                'brokerage_full_service_inr' => $fullServiceCost,
                'brokerage_negotiated_inr' => $negotiatedCost,
                'brokerage_savings_vs_full_inr' => max(0, $fullServiceCost - $negotiatedCost),
            ],
            'tranches' => $tranches,
            'upcoming_lots' => $upcomingLots,
            'members' => $members,
        ];
    }

    /**
     * Simulate tax bill, FY lock compliance, and brokerage savings for a hypothetical sale/switch.
     *
     * @return array<string, mixed>
     */
    public function simulateTranche(
        int $memberId,
        float $sellAmountInr,
        float $estimatedGainInr,
        string $plannedDate,
        string $taxBucket = 'sec_112a_equity',
        float $brokerSlabPct = 0.0,
    ): array {
        $member = FamilyMember::query()->with(['realizedGains', 'rotationTranches'])->findOrFail($memberId);
        $date = Carbon::parse($plannedDate);
        $fy = $this->financialYearForDate($date);

        $exemptionLimit = (float) config('market_screenr.family.tax.sec_112a_exemption_inr', 125000);
        $ltcgRate = (float) config('market_screenr.family.tax.ltcg_rate_with_cess', 0.13);
        $stcgRate = (float) config('market_screenr.family.tax.stcg_rate_with_cess', 0.208);

        // Check active FY lock
        $lock = FamilyRule::query()
            ->where('scope', 'member')
            ->where('target', $member->slug)
            ->where('rule_type', 'tax_lock')
            ->where('is_active', true)
            ->first();

        $lockViolated = false;
        $lockMessage = null;
        if ($lock && $taxBucket === 'sec_112a_equity' && $estimatedGainInr > 0) {
            $lockUntil = isset($lock->config['lock_until']) ? Carbon::parse((string) $lock->config['lock_until']) : null;
            if ($lockUntil && $date->lessThanOrEqualTo($lockUntil)) {
                $lockViolated = true;
                $wastedOffsetTax = round(min($estimatedGainInr, abs((float) ($member->tax_profile['sec_112a_equity_ltcl_est_inr'] ?? 0))) * $ltcgRate, 0);
                $lockMessage = sprintf(
                    'FY LOCK VIOLATION: %s is locked against equity/MF LTCG until %s (%s). Executing early wastes ~₹%s in Sec 112 ETF tax offset — defer to April 1, 2027.',
                    $member->name,
                    $lockUntil->format('M j, Y'),
                    (string) ($lock->config['reason'] ?? 'Preserve LTCL offset'),
                    number_format($wastedOffsetTax),
                );
            }
        }

        // Existing Sec 112A usage in target FY
        $existing112a = (float) $member->realizedGains
            ->where('financial_year', $fy)
            ->where('asset_class', 'sec_112a_equity')
            ->sum('realized_gain_inr')
            + (float) $member->rotationTranches
                ->where('financial_year', $fy)
                ->where('tax_bucket', 'sec_112a_equity')
                ->whereIn('status', ['planned', 'ready'])
                ->sum('estimated_gain_inr');

        $taxBefore = $this->sec112aTax($existing112a, $exemptionLimit, $ltcgRate);
        $incrementalTax = 0.0;

        if ($taxBucket === 'sec_112a_equity') {
            $taxAfter = $this->sec112aTax($existing112a + $estimatedGainInr, $exemptionLimit, $ltcgRate);
            $incrementalTax = max(0.0, $taxAfter - $taxBefore);
        } elseif ($taxBucket === 'stcg_equity') {
            $incrementalTax = max(0.0, $estimatedGainInr) * $stcgRate;
        }

        $remainingExemptionAfter = $taxBucket === 'sec_112a_equity'
            ? max(0.0, $exemptionLimit - max(0.0, $existing112a + $estimatedGainInr))
            : max(0.0, $exemptionLimit - max(0.0, $existing112a));

        $brokerageChosen = round($sellAmountInr * ($brokerSlabPct / 100.0), 0);
        $brokerageFullService = round($sellAmountInr * 0.005, 0);

        return [
            'financial_year' => $fy,
            'lock_violated' => $lockViolated,
            'lock_message' => $lockMessage,
            'existing_112a_inr' => round($existing112a, 2),
            'incremental_tax_inr' => round($incrementalTax, 0),
            'remaining_exemption_after_inr' => round($remainingExemptionAfter, 2),
            'brokerage_chosen_inr' => $brokerageChosen,
            'brokerage_full_service_inr' => $brokerageFullService,
            'brokerage_savings_inr' => max(0, $brokerageFullService - $brokerageChosen),
        ];
    }

    public function markTrancheExecuted(FamilyRotationTranche $tranche, ?float $actualGainInr = null): void
    {
        $gain = $actualGainInr ?? (float) $tranche->estimated_gain_inr;

        $tranche->update([
            'status' => 'executed',
            'executed_at' => now(),
            'actual_gain_inr' => $gain,
        ]);

        if ($tranche->tax_bucket !== 'exempt_sip' && $gain != 0.0) {
            FamilyRealizedGain::query()->create([
                'family_member_id' => $tranche->family_member_id,
                'financial_year' => $tranche->financial_year,
                'asset_class' => $tranche->tax_bucket === 'stcg_equity' ? 'stcg_equity' : 'sec_112a_equity',
                'symbol_or_fund' => $tranche->source_name,
                'realized_gain_inr' => $gain,
                'trade_date' => today()->toDateString(),
                'notes' => "Executed tranche #{$tranche->id} ({$tranche->action_type})",
            ]);
        }
    }

    private function sec112aTax(float $netGain, float $exemption, float $rate): float
    {
        return max(0.0, $netGain - $exemption) * $rate;
    }
}
