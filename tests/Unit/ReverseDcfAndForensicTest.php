<?php

namespace Tests\Unit;

use App\Models\Company;
use App\Models\CompanyMetric;
use App\Services\Analysis\ForensicAuditService;
use App\Services\Analysis\ReverseDcfCalculator;
use App\Services\MarketData\CorporateCatalystClient;
use App\Services\MarketData\NseClient;
use Tests\TestCase;

class ReverseDcfAndForensicTest extends TestCase
{
    public function test_reverse_dcf_solves_implied_fcf_cagr_and_switches_to_justified_pb_for_banks(): void
    {
        $dcf = new ReverseDcfCalculator;

        // Corporate test: EV = 10,000 Cr, FCF = 400 Cr (4% FCF yield), WACC 12%, g 5% -> reasonable ~11-15% CAGR
        $corp = new Company(['symbol' => 'POLYCAB', 'sector' => 'Capital Goods', 'industry' => 'Cables']);
        $corpMetric = new CompanyMetric([
            'market_cap' => 10000,
            'net_debt' => 0,
            'fcf' => 400,
            'profit_cagr_3y' => 18.0,
        ]);

        $res = $dcf->calculate($corp, $corpMetric, 12.0, 5.0, 10);
        $this->assertSame('fcf', $res['model']);
        $this->assertNotNull($res['implied_cagr']);
        $this->assertGreaterThan(8.0, $res['implied_cagr']);
        $this->assertLessThan(18.0, $res['implied_cagr']);
        $this->assertCount(3, $res['sensitivity']);

        // Bank test: P/B = 2.0, Ke = 12.5%, g = 6.0% -> Implied ROE = 2.0 * (12.5 - 6.0) + 6.0 = 19.0%
        $bank = new Company(['symbol' => 'HDFCBANK', 'sector' => 'Banking', 'industry' => 'Private Sector Bank']);
        $bankMetric = new CompanyMetric([
            'current_pb' => 2.0,
            'roe' => 17.0,
        ]);

        $bankRes = $dcf->calculate($bank, $bankMetric, 12.0, 5.0, 10);
        $this->assertSame('justified_pb', $bankRes['model']);
        $this->assertSame(19.0, $bankRes['implied_roe_pct']);
        $this->assertSame(2.0, $bankRes['expectations_gap_pct']);
    }

    public function test_forensic_audit_flags_poor_cash_conversion_and_margin_compression(): void
    {
        $audit = new ForensicAuditService(new ReverseDcfCalculator);

        $weak = new Company(['symbol' => 'WEAKCO', 'sector' => 'EMS', 'industry' => 'Electronics']);
        $weakMetric = new CompanyMetric([
            'cfo_to_ebitda_3y' => 42.0,
            'cfo_to_pat_3y' => 50.0,
            'opm_latest_pct' => 4.0,
            'opm_yoy_bps' => -380,
            'debtor_days' => 145,
            'interest_coverage' => 2.1,
            'roce' => 7.0,
        ]);

        $res = $audit->audit($weak, $weakMetric);
        $this->assertSame('Red Flag', $res['verdict']);
        $this->assertLessThan(4.0, $res['score']);
        $redFlags = array_filter($res['flags'], fn ($f) => $f['severity'] === 'red');
        $this->assertGreaterThanOrEqual(4, count($redFlags));

        // Clean high-quality compounder
        $clean = new Company(['symbol' => 'CLEANCO', 'sector' => 'Pharma', 'industry' => 'API']);
        $cleanMetric = new CompanyMetric([
            'cfo_to_ebitda_3y' => 92.0,
            'cfo_to_pat_3y' => 105.0,
            'opm_latest_pct' => 28.0,
            'opm_yoy_bps' => 150,
            'debtor_days' => 48,
            'interest_coverage' => 25.0,
            'debt_to_equity' => 0.05,
            'roce' => 24.0,
        ]);
        $cleanRes = $audit->audit($clean, $cleanMetric);
        $this->assertSame('Clean', $cleanRes['verdict']);
        $this->assertSame(10.0, $cleanRes['score']);
    }

    public function test_catalyst_classifier_tags_indian_exchange_filings(): void
    {
        $client = new CorporateCatalystClient(new NseClient);

        $this->assertSame('order_win', $client->classify('Company bagged Rs 7,000 Cr 15-year contract')['category']);
        $this->assertSame('capex_expansion', $client->classify('Commissioning of new plant capacity expansion')['category']);
        $this->assertSame('legal_regulatory', $client->classify('SEBI show cause notice and penalty disclosure')['category']);
        $this->assertSame('concall_ppt', $client->classify('Q3 FY27 Earnings Call Transcript & Investor Presentation')['category']);
    }
}
