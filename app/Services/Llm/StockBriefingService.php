<?php

namespace App\Services\Llm;

use App\Models\Company;
use App\Models\CompanyIntel;
use App\Models\MetricHistory;
use App\Models\ScreenerPreset;
use App\Models\ScreenerScore;
use App\Services\Analysis\ForensicAuditService;
use App\Services\Analysis\ReverseDcfCalculator;
use App\Services\Family\ProbationEvaluatorService;

class StockBriefingService
{
    public function __construct(
        private GeminiClient $gemini,
        private ReverseDcfCalculator $reverseDcf,
        private ForensicAuditService $forensicAudit,
        private ProbationEvaluatorService $probation,
    ) {}

    public function enabled(): bool
    {
        return $this->gemini->enabled();
    }

    /**
     * Generate & persist a 1-page institutional forensic memo into company_intels.
     *
     * @return array{text: string, model: string, grounded: bool, truncated: bool, finish_reason: ?string, intel_id: int}
     */
    public function brief(
        Company $company,
        ?string $preferences = null,
        bool $includePrivateProbation = false,
        float $waccPct = 12.0,
        float $terminalGrowthPct = 5.0,
    ): array {
        $context = $this->buildContext($company, $includePrivateProbation, $waccPct, $terminalGrowthPct);
        $result = $this->gemini->analyzeStock($context, $preferences ?: $this->defaultPreferences());

        $intel = CompanyIntel::query()->create([
            'company_id' => $company->id,
            'intel_type' => 'forensic_memo',
            'published_at' => today()->toDateString(),
            'title' => sprintf('%s Institutional Forensic Memo (%s)', $company->symbol, today()->format('M j, Y')),
            'ai_summary' => $result['text'],
            'sentiment' => $this->inferSentiment($result['text']),
            'metadata' => [
                'model' => $result['model'],
                'grounded' => $result['grounded'],
                'truncated' => $result['truncated'],
                'forensic_score' => $context['forensic_audit']['score'] ?? null,
                'reverse_dcf_implied_cagr' => $context['reverse_dcf']['implied_cagr'] ?? null,
                'included_probation' => $includePrivateProbation && ! empty($context['probation_audit']),
            ],
        ]);

        return array_merge($result, ['intel_id' => $intel->id]);
    }

    /**
     * @return array<string, mixed>
     */
    public function buildContext(
        Company $company,
        bool $includePrivateProbation = false,
        float $waccPct = 12.0,
        float $terminalGrowthPct = 5.0,
    ): array {
        $company->loadMissing('latestMetric');
        $m = $company->latestMetric;

        $preset = ScreenerPreset::defaultPreset();
        $score = ScreenerScore::query()
            ->where('company_id', $company->id)
            ->where('screener_preset_id', $preset->id)
            ->latest('computed_at')
            ->first();

        $roceHistory = $this->metricSeries($company->id, 'roce');
        $quarterlyOpm = $this->metricSeries($company->id, 'opm_q');
        $quarterlySales = $this->metricSeries($company->id, 'sales_q');
        $quarterlyPat = $this->metricSeries($company->id, 'pat_q');

        $catalysts = CompanyIntel::query()
            ->where('company_id', $company->id)
            ->where('intel_type', 'announcement')
            ->latest('published_at')
            ->limit(6)
            ->get()
            ->map(fn (CompanyIntel $i) => [
                'date' => $i->published_at?->format('Y-m-d'),
                'category' => $i->metadata['category'] ?? 'routine',
                'title' => $i->title,
                'exchange' => $i->metadata['exchange'] ?? null,
            ])
            ->all();

        $reverseDcf = $this->reverseDcf->calculate($company, $m, $waccPct, $terminalGrowthPct);
        $forensic = $this->forensicAudit->audit($company, $m);
        $probationAudit = $includePrivateProbation ? $this->probation->evaluate($company, $m) : null;

        return array_filter([
            'symbol' => $company->symbol,
            'name' => $company->name,
            'sector' => $company->sector,
            'industry' => $company->industry,
            'market' => $company->market,
            'bse_code' => $company->bse_code,
            'score' => $score ? [
                'final' => (float) $score->final_score,
                'rank' => $score->rank,
                'business_quality' => (float) $score->business_quality_score,
                'valuation' => (float) $score->valuation_score,
                'correction' => (float) $score->correction_score,
                'momentum' => (float) $score->momentum_score,
                'results_quality' => (float) $score->results_quality_score,
                'sector_tailwind' => (float) $score->sector_tailwind_score,
            ] : null,
            'metrics' => $m ? [
                'price' => $m->current_price,
                'pe' => $m->current_pe,
                'pb' => $m->current_pb,
                'ev_ebitda' => $m->current_ev_ebitda,
                'valuation_percentile' => $m->valuation_percentile,
                'roce' => $m->roce,
                'roe' => $m->roe,
                'debt_to_equity' => $m->debt_to_equity,
                'interest_coverage' => $m->interest_coverage,
                'revenue_cagr_3y' => $m->revenue_cagr_3y,
                'profit_cagr_3y' => $m->profit_cagr_3y,
                'market_cap_cr' => $m->market_cap,
                'net_debt_cr' => $m->net_debt,
                'fcf_cr' => $m->fcf,
                'cfo_ttm_cr' => $m->cfo_ttm,
                'ebitda_ttm_cr' => $m->ebitda_ttm,
                'cfo_to_ebitda_3y_pct' => $m->cfo_to_ebitda_3y,
                'cfo_to_pat_3y_pct' => $m->cfo_to_pat_3y,
                'opm_latest_pct' => $m->opm_latest_pct,
                'opm_yoy_bps' => $m->opm_yoy_bps,
                'debtor_days' => $m->debtor_days,
                'working_capital_days' => $m->working_capital_days,
                'promoter_holding' => $m->promoter_holding,
                'fii_holding_change_qoq' => $m->fii_holding_change_qoq,
                'dii_holding_change_qoq' => $m->dii_holding_change_qoq,
            ] : null,
            'technicals' => $m ? [
                'dma_20' => $m->dma_20,
                'dma_50' => $m->dma_50,
                'dma_200' => $m->dma_200,
                'distance_from_dma_50_pct' => $m->distance_from_dma_50_pct,
                'distance_from_dma_200_pct' => $m->distance_from_dma_200_pct,
                'rsi_14' => $m->rsi_14,
                'macd_curl' => $m->macd_curl,
                'volume_dryup_ratio' => $m->volume_dryup_ratio,
                'trailing_stop_signal' => $m->trailing_stop_signal,
                'rs_nifty500_3m' => $m->rs_nifty500_3m,
                'rs_nifty500_6m' => $m->rs_nifty500_6m,
                'rs_nifty500_12m' => $m->rs_nifty500_12m,
                'rs_rating' => $m->rs_rating,
                'setup_stage' => $m->setup_stage,
                'setup_notes' => $m->setup_notes,
            ] : null,
            'reverse_dcf' => $reverseDcf,
            'forensic_audit' => $forensic,
            'probation_audit' => $probationAudit,
            'roce_history' => $roceHistory,
            'quarterly_trend' => [
                'sales' => $quarterlySales,
                'opm_pct' => $quarterlyOpm,
                'net_profit' => $quarterlyPat,
            ],
            'recent_exchange_catalysts' => $catalysts,
            'links' => [
                'screener' => "https://www.screener.in/company/{$company->symbol}/consolidated/",
                'yahoo' => 'https://finance.yahoo.com/quote/'.($company->yahoo_symbol ?: $company->symbol.'.NS'),
            ],
        ], fn ($v) => $v !== null);
    }

    /**
     * @return array<int, array{date: ?string, value: float}>
     */
    private function metricSeries(int $companyId, string $key): array
    {
        return MetricHistory::query()
            ->where('company_id', $companyId)
            ->where('metric_key', $key)
            ->orderBy('period_date')
            ->get(['period_date', 'value'])
            ->map(fn ($row) => [
                'date' => $row->period_date?->format('Y-m-d'),
                'value' => (float) $row->value,
            ])
            ->all();
    }

    private function inferSentiment(string $text): string
    {
        $head = strtolower(mb_substr($text, 0, 500));

        return match (true) {
            str_contains($head, 'high-conviction add') || str_contains($head, 'strong buy') => 'positive',
            str_contains($head, 'avoid') || str_contains($head, 'trim') || str_contains($head, 'triggered') => 'negative',
            default => 'neutral',
        };
    }

    private function defaultPreferences(): string
    {
        return <<<'TXT'
Mandate: GARP + selective Stage-2 momentum for a multi-year Indian family office portfolio.
Verify Q3/Q4 FY27 earnings & concall commentary, audit cash-flow conversion (CFO/EBITDA), reality-check Reverse-DCF implied growth, and grade any probation kill-switch triggers rigorously.
TXT;
    }
}
