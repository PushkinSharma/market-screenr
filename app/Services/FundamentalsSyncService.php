<?php

namespace App\Services;

use App\Models\Company;
use App\Models\CompanyMetric;
use App\Models\MetricHistory;
use App\Services\Analysis\ForensicAuditService;
use App\Services\Analysis\ReverseDcfCalculator;
use App\Services\MarketData\NseQuoteFundamentalsService;
use App\Services\MarketData\ScreenerIngestService;
use App\Services\MarketData\YahooFinanceClient;
use App\Support\SqliteDateUpsert;
use Illuminate\Support\Collection;

class FundamentalsSyncService
{
    public function __construct(
        private ScreenerIngestService $screener,
        private NseQuoteFundamentalsService $nseQuote,
        private YahooFinanceClient $yahoo,
        private MetricCalculator $calculator,
        private ReverseDcfCalculator $reverseDcf,
        private ForensicAuditService $forensicAudit,
    ) {}

    /**
     * Pre-fetch Screener.in payloads for a batch of Indian companies in a single Python process.
     *
     * @param  Collection<int, Company>  $companies
     * @return array<string, array<string, mixed>>
     */
    public function prefetchScreenerBatch(Collection $companies): array
    {
        $symbols = $companies
            ->where('market', 'IN')
            ->pluck('symbol')
            ->map(fn ($s) => strtoupper((string) $s))
            ->unique()
            ->values()
            ->all();

        return $this->screener->fetchBatch($symbols);
    }

    /**
     * @param  array<string, mixed>|null  $prefetchedScreener  Pre-fetched Screener.in payload (skips per-company Python spawn)
     */
    public function syncCompany(Company $company, ?array $prefetchedScreener = null): CompanyMetric
    {
        if ($company->market === 'IN') {
            $this->nseQuote->applyToCompany($company);
            $this->applyYahooValuationIfMissing($company);

            $screenerData = $prefetchedScreener ?? $this->screener->fetchCompanyData($company);
            if (! empty($screenerData)) {
                $this->applyScreenerData($company, $screenerData);
            }
        } else {
            $this->applyYahooValuationIfMissing($company);
        }

        $metric = $this->calculator->computeAndStore($company);

        // Compute deterministic Reverse-DCF & Forensic Cash-Flow Audit on fresh metric
        $dcf = $this->reverseDcf->calculate($company->fresh(), $metric);
        $metric->fill([
            'reverse_dcf_implied_cagr' => $dcf['implied_cagr'] ?? null,
            'reverse_dcf_model' => $dcf['model'] ?? null,
        ]);

        $audit = $this->forensicAudit->audit($company->fresh(), $metric);
        $metric->fill([
            'forensic_score' => $audit['score'],
            'forensic_flags' => $audit['flags'],
        ]);
        $metric->save();

        $company->update(['fundamentals_synced_at' => now()]);

        return $metric->fresh();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function applyScreenerData(Company $company, array $data): void
    {
        $keyMetrics = $data['key_metrics'] ?? [];
        $ratios = $data['ratios'] ?? [];
        $shareholding = $data['shareholding'] ?? [];
        $forensics = $data['forensics'] ?? [];

        $companyAttrs = array_filter([
            'sector' => is_string($data['sector'] ?? null) ? $data['sector'] : null,
            'industry' => is_string($data['industry'] ?? null) ? $data['industry'] : null,
            'bse_code' => is_string($data['bse_code'] ?? null) ? $data['bse_code'] : null,
        ]);
        if ($companyAttrs !== []) {
            $company->update($companyAttrs);
        }

        $currentPrice = $this->parseFloat($keyMetrics['current_price'] ?? null);
        $bookValue = $this->parseFloat($keyMetrics['book_value'] ?? null);
        $pb = $this->parseFloat($keyMetrics['pb'] ?? null);
        if ($pb === null && $currentPrice !== null && $bookValue !== null && $bookValue > 0) {
            $pb = round($currentPrice / $bookValue, 2);
        }

        $attrs = [
            'current_pe' => $this->parseFloat($keyMetrics['pe'] ?? null),
            'current_pb' => $pb,
            'current_price' => $currentPrice,
            'current_ev_ebitda' => $this->parseFloat($keyMetrics['ev_ebitda'] ?? null),
            'roce' => $this->parseFloat($keyMetrics['roce'] ?? $ratios['roce'] ?? null),
            'roe' => $this->parseFloat($keyMetrics['roe'] ?? $ratios['roe'] ?? null),
            'debt_to_equity' => $this->parseFloat($keyMetrics['debt_to_equity'] ?? null),
            'interest_coverage' => $this->parseFloat($keyMetrics['interest_coverage'] ?? null),
            'fcf' => $this->parseFloat($keyMetrics['fcf'] ?? null),
            'market_cap' => $this->parseFloat($keyMetrics['market_cap'] ?? null),
            'promoter_holding' => $this->parseFloat($shareholding['promoter_pct'] ?? null),
            'fii_holding' => $this->parseFloat($shareholding['fii_pct'] ?? null),
            'dii_holding' => $this->parseFloat($shareholding['dii_pct'] ?? null),
            'fii_holding_change_qoq' => $this->parseFloat($shareholding['fii_change_qoq'] ?? null),
            'dii_holding_change_qoq' => $this->parseFloat($shareholding['dii_change_qoq'] ?? null),
            'revenue_cagr_3y' => $this->parseFloat($data['revenue_cagr_3y'] ?? null),
            'revenue_cagr_5y' => $this->parseFloat($data['revenue_cagr_5y'] ?? null),
            'profit_cagr_3y' => $this->parseFloat($data['profit_cagr_3y'] ?? null),
            'profit_cagr_5y' => $this->parseFloat($data['profit_cagr_5y'] ?? null),
            'pe_avg_5y' => $this->parseFloat($data['pe_avg_5y'] ?? null),
            'pe_avg_10y' => $this->parseFloat($data['pe_avg_10y'] ?? null),
            'cfo_ttm' => $this->parseFloat($forensics['cfo_ttm'] ?? null),
            'ebitda_ttm' => $this->parseFloat($forensics['ebitda_ttm'] ?? null),
            'cfo_to_ebitda_3y' => $this->parseFloat($forensics['cfo_to_ebitda_3y'] ?? null),
            'cfo_to_pat_3y' => $this->parseFloat($forensics['cfo_to_pat_3y'] ?? null),
            'net_debt' => $this->parseFloat($forensics['net_debt'] ?? null),
            'opm_latest_pct' => $this->parseFloat($forensics['opm_latest_pct'] ?? null),
            'opm_yoy_bps' => $this->parseFloat($forensics['opm_yoy_bps'] ?? null),
            'debtor_days' => $this->parseFloat($forensics['debtor_days'] ?? null),
            'working_capital_days' => $this->parseFloat($forensics['working_capital_days'] ?? null),
        ];

        SqliteDateUpsert::updateOrCreate(
            CompanyMetric::class,
            ['company_id' => $company->id, 'as_of_date' => today()->toDateString()],
            array_filter($attrs, fn ($v) => $v !== null),
            'as_of_date',
        );

        $this->storeHistoricalMetrics($company, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function storeHistoricalMetrics(Company $company, array $data): void
    {
        foreach (['pe', 'roce', 'roe', 'ev_ebitda', 'cfo', 'ebitda', 'fcf', 'opm_q', 'sales_q', 'pat_q', 'debtor_days'] as $key) {
            $series = $data['history'][$key] ?? [];
            foreach ($series as $point) {
                if (! isset($point['date'], $point['value'])) {
                    continue;
                }

                try {
                    $periodDate = \Carbon\Carbon::parse($point['date'])->startOfDay();
                } catch (\Throwable) {
                    continue;
                }

                $periodType = $point['type'] ?? 'annual';

                $existing = MetricHistory::query()
                    ->where('company_id', $company->id)
                    ->where('metric_key', $key)
                    ->where('period_type', $periodType)
                    ->whereDate('period_date', $periodDate->toDateString())
                    ->first();

                if ($existing) {
                    $existing->update([
                        'value' => $point['value'],
                        'source' => 'screener.in',
                    ]);
                } else {
                    MetricHistory::query()->create([
                        'company_id' => $company->id,
                        'metric_key' => $key,
                        'period_date' => $periodDate->toDateString(),
                        'period_type' => $periodType,
                        'value' => $point['value'],
                        'source' => 'screener.in',
                    ]);
                }
            }
        }
    }

    private function applyYahooValuationIfMissing(Company $company): void
    {
        $existing = CompanyMetric::query()
            ->where('company_id', $company->id)
            ->whereDate('as_of_date', today()->toDateString())
            ->first();

        if ($existing?->current_pe !== null) {
            return;
        }

        $snapshot = $this->yahoo->fetchValuationSnapshot($company);

        if (empty($snapshot)) {
            return;
        }

        SqliteDateUpsert::updateOrCreate(
            CompanyMetric::class,
            ['company_id' => $company->id, 'as_of_date' => today()->toDateString()],
            $snapshot,
            'as_of_date',
        );
    }

    private function parseFloat(mixed $value): ?float
    {
        if ($value === null || $value === '' || $value === '-') {
            return null;
        }

        $clean = str_replace([',', '%'], '', (string) $value);

        return is_numeric($clean) ? (float) $clean : null;
    }
}
