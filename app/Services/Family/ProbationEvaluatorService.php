<?php

namespace App\Services\Family;

use App\Models\Company;
use App\Models\CompanyMetric;
use App\Models\Family\FamilyHolding;
use App\Models\Family\FamilyRule;
use Illuminate\Support\Facades\Schema;

class ProbationEvaluatorService
{
    /**
     * Evaluate local private probation / kill-switch / freeze rules for a stock.
     * Returns empty when Family Office is disabled or no rule applies.
     *
     * @return array<string, mixed>|null
     */
    public function evaluate(Company $company, ?CompanyMetric $metric = null): ?array
    {
        if (! config('market_screenr.family.enabled')) {
            return null;
        }

        try {
            if (! Schema::connection('family')->hasTable('family_rules')) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        $symbol = strtoupper($company->symbol);
        $rules = FamilyRule::query()
            ->where('scope', 'symbol')
            ->where('target', $symbol)
            ->whereIn('rule_type', ['probation', 'freeze'])
            ->where('is_active', true)
            ->get();

        $holdings = FamilyHolding::query()
            ->with('member')
            ->where('symbol', $symbol)
            ->get();

        if ($rules->isEmpty() && ! $holdings->contains(fn ($h) => str_contains(strtolower($h->status), 'probation') || str_contains(strtolower($h->status), 'frozen'))) {
            return null;
        }

        $m = $metric ?? $company->latestMetric;
        $checks = [];
        $zeroAveraging = false;
        $deadline = null;
        $titles = [];

        foreach ($rules as $rule) {
            $titles[] = $rule->title;
            $cfg = $rule->config ?? [];

            if (! empty($cfg['zero_averaging_down'])) {
                $zeroAveraging = true;
            }
            if (! empty($cfg['deadline'])) {
                $deadline = (string) $cfg['deadline'];
            }

            if (isset($cfg['min_opm_pct'])) {
                $minOpm = (float) $cfg['min_opm_pct'];
                $actual = $m?->opm_latest_pct !== null ? (float) $m->opm_latest_pct : null;
                $checks[] = [
                    'rule' => "OPM ≥ {$minOpm}%",
                    'status' => $actual === null ? 'VERIFY_IN_CONCALL' : ($actual < $minOpm ? 'TRIGGERED' : 'PASS'),
                    'detail' => $actual !== null ? sprintf('Latest OPM %.1f%%', $actual) : 'OPM not synced yet',
                ];
            }

            if (isset($cfg['min_cfo_to_ebitda_pct'])) {
                $minRatio = (float) $cfg['min_cfo_to_ebitda_pct'];
                $actual = $m?->cfo_to_ebitda_3y !== null ? (float) $m->cfo_to_ebitda_3y : null;
                $checks[] = [
                    'rule' => "3Y CFO/EBITDA ≥ {$minRatio}%",
                    'status' => $actual === null ? 'VERIFY_IN_CONCALL' : ($actual < $minRatio ? 'TRIGGERED' : 'PASS'),
                    'detail' => $actual !== null ? sprintf('3Y CFO/EBITDA %.1f%%', $actual) : 'Cash-flow ratio not synced yet',
                ];
            }

            if (isset($cfg['max_pe'])) {
                $maxPe = (float) $cfg['max_pe'];
                $actual = $m?->current_pe !== null ? (float) $m->current_pe : null;
                $checks[] = [
                    'rule' => "P/E ≤ {$maxPe}x",
                    'status' => $actual === null ? 'VERIFY_IN_CONCALL' : ($actual > $maxPe ? 'WATCH' : 'PASS'),
                    'detail' => $actual !== null ? sprintf('Current P/E %.1fx', $actual) : 'P/E unavailable',
                ];
            }

            foreach ($cfg['qualitative_checks'] ?? [] as $qCheck) {
                $checks[] = [
                    'rule' => (string) $qCheck,
                    'status' => 'VERIFY_IN_CONCALL',
                    'detail' => 'Verify against latest quarterly results / concall transcript',
                ];
            }
        }

        if ($m?->trailing_stop_signal === 'breached') {
            $checks[] = [
                'rule' => '50-DMA Trailing Stop',
                'status' => 'TRIGGERED',
                'detail' => sprintf('Closed %.1f%% below 50-DMA (₹%.2f)', abs((float) $m->distance_from_dma_50_pct), (float) $m->dma_50),
            ];
        }

        $triggeredCount = count(array_filter($checks, fn ($c) => $c['status'] === 'TRIGGERED'));

        return [
            'symbol' => $symbol,
            'titles' => $titles ?: ["{$symbol} Probation / Freeze Guardrail"],
            'owners' => $holdings->map(fn ($h) => ($h->member?->name ?? 'Member')." ({$h->status})")->values()->all(),
            'zero_averaging_down' => $zeroAveraging || $holdings->contains(fn ($h) => str_contains(strtolower($h->status), 'frozen') || str_contains(strtolower($h->status), 'probation')),
            'deadline' => $deadline,
            'overall_status' => $triggeredCount > 0 ? 'KILL_SWITCH_TRIGGERED' : 'ON_PROBATION',
            'checks' => $checks,
        ];
    }
}
