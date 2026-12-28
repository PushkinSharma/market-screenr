<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompanyMetric extends Model
{
    protected $fillable = [
        'company_id',
        'as_of_date',
        'current_pe',
        'pe_avg_5y',
        'pe_avg_10y',
        'current_ev_ebitda',
        'ev_ebitda_avg_5y',
        'current_pb',
        'valuation_percentile',
        'current_price',
        'week_52_high',
        'week_52_low',
        'ath_price',
        'atl_price',
        'pct_below_ath',
        'pct_above_atl',
        'drawdown_percentile_10y',
        'revenue_cagr_3y',
        'revenue_cagr_5y',
        'profit_cagr_3y',
        'profit_cagr_5y',
        'roe',
        'roce',
        'debt_to_equity',
        'interest_coverage',
        'fcf',
        'promoter_holding',
        'fii_holding',
        'dii_holding',
        'fii_holding_change_qoq',
        'dii_holding_change_qoq',
        'market_cap',
        'dma_20',
        'dma_50',
        'dma_100',
        'dma_200',
        'distance_from_dma_50_pct',
        'distance_from_dma_200_pct',
        'dma_200_slope_20d',
        'rsi_14',
        'macd_line',
        'macd_signal',
        'macd_histogram',
        'macd_curl',
        'volume_dryup_ratio',
        'consecutive_closes_below_dma_50',
        'trailing_stop_signal',
        'rs_52w',
        'rs_nifty500_3m',
        'rs_nifty500_6m',
        'rs_nifty500_12m',
        'rs_composite_score',
        'rs_rating',
        'setup_stage',
        'setup_notes',
        'volume_spike_ratio',
        'delivery_pct',
        'cfo_ttm',
        'ebitda_ttm',
        'cfo_to_ebitda_3y',
        'cfo_to_pat_3y',
        'net_debt',
        'opm_latest_pct',
        'opm_yoy_bps',
        'debtor_days',
        'working_capital_days',
        'reverse_dcf_implied_cagr',
        'reverse_dcf_model',
        'forensic_score',
        'forensic_flags',
        'rank_business_quality',
        'rank_sector_tailwind',
        'rank_valuation',
        'rank_correction',
        'rank_momentum',
        'rank_results_quality',
    ];

    protected function casts(): array
    {
        return [
            'as_of_date' => 'date',
            'forensic_flags' => 'array',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function isCheap(): ?bool
    {
        if ($this->valuation_percentile === null) {
            return null;
        }

        return $this->valuation_percentile <= 30;
    }

    public function valuationVerdict(): string
    {
        if ($this->valuation_percentile === null) {
            return 'Unknown';
        }

        return match (true) {
            $this->valuation_percentile <= 20 => 'Very Cheap',
            $this->valuation_percentile <= 40 => 'Cheap',
            $this->valuation_percentile <= 60 => 'Fair',
            $this->valuation_percentile <= 80 => 'Expensive',
            default => 'Very Expensive',
        };
    }

    public function setupLabel(): string
    {
        return match ($this->setup_stage) {
            'stage2_breakout' => 'Stage-2 Breakout',
            'pullback_at_support' => 'Pullback @ Support',
            'stage2_uptrend' => 'Stage-2 Uptrend',
            'base_building' => 'Base Building',
            'downtrend' => 'Downtrend',
            default => '—',
        };
    }
}
