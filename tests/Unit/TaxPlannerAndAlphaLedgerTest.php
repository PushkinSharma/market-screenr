<?php

namespace Tests\Unit;

use App\Models\BenchmarkPrice;
use App\Models\Company;
use App\Models\CompanyMetric;
use App\Models\Family\FamilyMember;
use App\Models\Family\FamilyRotationTranche;
use App\Services\Family\AlphaLedgerService;
use App\Services\Family\FamilyDatabaseManager;
use App\Services\Family\FamilyImportService;
use App\Services\Family\FamilyPortfolioService;
use App\Services\Family\RiskRadarService;
use App\Services\Family\TaxPlannerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaxPlannerAndAlphaLedgerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(FamilyDatabaseManager::class)->migrate();
        app(FamilyImportService::class)->import(
            database_path('fixtures/family_demo_holdings.json'),
            database_path('fixtures/family_demo_rules.json'),
            copyToPrivate: false,
        );
    }

    public function test_family_portfolio_and_risk_radar_flag_concentration_and_stops(): void
    {
        $reliance = Company::query()->where('symbol', 'RELIANCE')->firstOrFail();
        CompanyMetric::query()->create([
            'company_id' => $reliance->id,
            'as_of_date' => today(),
            'current_price' => 1700.0, // > 1650 demo price trigger!
            'dma_50' => 1750.0,
            'distance_from_dma_50_pct' => -2.86,
            'consecutive_closes_below_dma_50' => 3,
            'trailing_stop_signal' => 'breached',
            'rsi_14' => 74.5,
        ]);

        $snapshot = app(FamilyPortfolioService::class)->snapshot();
        $alerts = app(RiskRadarService::class)->evaluate($snapshot);

        $this->assertTrue($snapshot['is_demo']);
        $this->assertGreaterThan(0, $snapshot['totals']['combined_family_total_inr']);

        $categories = collect($alerts['all'])->pluck('category')->all();
        $this->assertContains('50-DMA Trailing Stop', $categories);
        $this->assertContains('RSI Overbought', $categories);
        $this->assertContains('Price Trigger Hit', $categories);
        $this->assertContains('Regular MF Leakage', $categories);
    }

    public function test_tax_planner_enforces_fy26_27_lock_and_computes_fy27_28_exemption(): void
    {
        $planner = app(TaxPlannerService::class);
        $memberA = FamilyMember::query()->where('slug', 'member_a')->firstOrFail();

        // Attempt to book equity LTCG before March 31, 2027 -> MUST trigger hard lock violation!
        $locked = $planner->simulateTranche(
            memberId: $memberA->id,
            sellAmountInr: 200000,
            estimatedGainInr: 60000,
            plannedDate: '2027-02-15',
            taxBucket: 'sec_112a_equity',
            brokerSlabPct: 0.0,
        );
        $this->assertTrue($locked['lock_violated']);
        $this->assertSame('FY26-27', $locked['financial_year']);

        // Defer to April 1, 2027 (FY27-28): demo MF already plans 85k gain -> +40k fits cleanly in Rs 1.25L -> Rs 0 tax!
        $aprZeroTax = $planner->simulateTranche(
            memberId: $memberA->id,
            sellAmountInr: 150000,
            estimatedGainInr: 40000,
            plannedDate: '2027-04-01',
            taxBucket: 'sec_112a_equity',
            brokerSlabPct: 0.10,
        );
        $this->assertFalse($aprZeroTax['lock_violated']);
        $this->assertSame('FY27-28', $aprZeroTax['financial_year']);
        $this->assertSame(0.0, $aprZeroTax['incremental_tax_inr']);
        $this->assertSame(0.0, $aprZeroTax['remaining_exemption_after_inr']);
        $this->assertSame(600.0, $aprZeroTax['brokerage_savings_inr']); // 0.50% (750) - 0.10% (150)

        // Adding Rs 1,00,000 more above exhausted exemption -> 13% = Rs 13,000 tax
        $aboveLimit = $planner->simulateTranche(
            memberId: $memberA->id,
            sellAmountInr: 500000,
            estimatedGainInr: 140000,
            plannedDate: '2027-04-05',
            taxBucket: 'sec_112a_equity',
            brokerSlabPct: 0.0,
        );
        $this->assertSame(13000.0, $aboveLimit['incremental_tax_inr']);

        // Executing a tranche records realized gain
        $tranche = FamilyRotationTranche::query()->where('family_member_id', $memberA->id)->firstOrFail();
        $planner->markTrancheExecuted($tranche, 82000);
        $this->assertSame('executed', $tranche->fresh()->status);
        $this->assertDatabaseHas('family_realized_gains', [
            'family_member_id' => $memberA->id,
            'financial_year' => $tranche->financial_year,
            'realized_gain_inr' => 82000,
        ], 'family');
    }

    public function test_alpha_ledger_computes_exact_net_alpha_vs_nifty_500_and_trailing_stop(): void
    {
        BenchmarkPrice::query()->create(['symbol' => '^CRSLDX', 'trade_date' => '2026-12-15', 'close' => 22000]);
        BenchmarkPrice::query()->create(['symbol' => '^CRSLDX', 'trade_date' => '2026-12-28', 'close' => 23100]); // +5.0%

        $memberA = FamilyMember::query()->where('slug', 'member_a')->firstOrFail();
        $ledger = app(AlphaLedgerService::class);

        $exp = $ledger->createExperiment([
            'family_member_id' => $memberA->id,
            'symbol' => 'TESTALPHA',
            'sleeve' => 'garp_catalyst',
            'entry_date' => '2026-12-15',
            'entry_price' => 500.0,
            'qty' => 200, // Rs 1,00,000 deployed
            'stop_loss_price' => 450.0,
            'trailing_stop_mode' => 'dma_50',
            'brokerage_and_taxes_inr' => 500.0,
        ]);

        // Stock rises to Rs 600 (+20% = +Rs 20,000 gross); Nifty 500 rose +5% (Rs 5,000 equiv); costs Rs 500 -> Net Alpha = +Rs 14,500
        $company = Company::query()->where('symbol', 'TESTALPHA')->firstOrFail();
        CompanyMetric::query()->create([
            'company_id' => $company->id,
            'as_of_date' => today(),
            'current_price' => 600.0,
            'dma_50' => 540.0, // higher than initial 450 stop -> ratchets effective stop up to 540
        ]);

        $dash = $ledger->dashboard();
        $row = $dash['rows']->firstWhere('id', $exp->id);

        $this->assertSame(20.0, $row['stock_return_pct']);
        $this->assertSame(5.0, $row['benchmark_return_pct']);
        $this->assertSame(15.0, $row['alpha_pct']);
        $this->assertSame(14500.0, $row['net_alpha_inr']);
        $this->assertSame(540.0, $row['effective_stop_price']);
        $this->assertSame(2.0, $row['r_multiple']);
        $this->assertSame(14500.0, $dash['scoreboard']['total_net_alpha_inr']);
    }
}
