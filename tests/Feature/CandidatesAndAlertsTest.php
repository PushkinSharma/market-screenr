<?php

namespace Tests\Feature;

use App\Models\CandidateBrief;
use App\Models\Company;
use App\Models\CompanyMetric;
use App\Models\CorporateEvent;
use App\Services\Analysis\ActionAlertsService;
use App\Services\Analysis\DisciplineGateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CandidatesAndAlertsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['market_screenr.family.enabled' => false]);
    }

    public function test_candidates_page_renders_plain_english_briefs_and_buy_zone_math(): void
    {
        $company = Company::query()->create([
            'symbol' => 'ACMEIND',
            'exchange' => 'NSE',
            'market' => 'IN',
            'name' => 'Acme Industrial Ltd',
            'sector' => 'Capital Goods',
            'is_active' => true,
        ]);

        CompanyMetric::query()->create([
            'company_id' => $company->id,
            'as_of_date' => today()->toDateString(),
            'current_price' => 1000.0,
            'dma_50' => 950.0,
            'dma_200' => 880.0,
            'rsi_14' => 58.0,
            'rs_rating' => 92.0,
            'forensic_score' => 9.0,
            'setup_stage' => 'pullback_at_support',
        ]);

        CandidateBrief::query()->create([
            'company_id' => $company->id,
            'symbol' => 'ACMEIND',
            'verdict' => 'enter',
            'conviction' => 'high',
            'opinion_summary' => 'Yes — start a ₹1.5L position while price sits calmly inside the buy zone.',
            'business_summary' => 'Builds power transformers and switchgear for state grids and solar parks.',
            'why_now' => 'Order book doubled this year and new plant starts shipping next month.',
            'key_risk' => 'Copper price swings could squeeze margins by 1–2%.',
            'buy_zone_low' => 980.0,
            'buy_zone_high' => 1020.0,
            'stop_loss' => 940.0,
            'target_price' => 1180.0,
            'suggested_allocation_pct' => 15.0,
            'horizon' => '6–12 months',
            'next_event_date' => today()->addDays(6)->toDateString(),
            'next_event_label' => 'Q3 Earnings Release',
            'is_active' => true,
        ]);

        $this->get('/candidates')
            ->assertOk()
            ->assertSee('Candidate Shortlist')
            ->assertSee('Acme Industrial Ltd')
            ->assertSee('Enter Now')
            ->assertSee('Passes all 5 rules')
            ->assertSee('3.0 : 1')
            ->assertSee('Builds power transformers and switchgear')
            ->assertSee('150,000')
            ->assertSee('150 shares');
    }

    public function test_discipline_gate_blocks_chasing_and_computes_fixed_risk_sizing(): void
    {
        $gates = app(DisciplineGateService::class);

        // 1. Clean pullback with 3:1 R:R passes all 5 rules and caps cleanly at 15% position limit
        $pass = $gates->evaluate([
            'live_price' => 1000,
            'stop_loss' => 940,
            'target_price' => 1180,
            'dma_50' => 950,
            'dma_200' => 880,
            'rsi_14' => 56,
            'forensic_score' => 9.0,
            'verdict' => 'enter',
            'budget_inr' => 1000000,
            'max_risk_pct' => 1.0,
        ]);

        $this->assertTrue($pass['passes_all']);
        $this->assertSame('ready', $pass['gate_status']);
        $this->assertSame(3.0, $pass['rr_ratio']);
        $this->assertSame(150, $pass['risk_sized_qty']); // capped at 15% (₹1.5L) vs 166 raw risk shares
        $this->assertSame(9000.0, $pass['actual_rupee_risk']);

        // 2. Extended stock (+11% above 50-DMA, 1.9:1 R:R) fails anti-chase & R:R and gives exact limit price
        $extended = $gates->evaluate([
            'live_price' => 2403,
            'stop_loss' => 2163,
            'target_price' => 2850,
            'dma_50' => 2163,
            'dma_200' => 1950,
            'rsi_14' => 58,
            'forensic_score' => 10.0,
            'verdict' => 'enter',
            'budget_inr' => 1000000,
            'max_risk_pct' => 1.0,
        ]);

        $this->assertFalse($extended['passes_all']);
        $this->assertSame('wait_pullback', $extended['gate_status']);
        $this->assertLessThan(2403, $extended['disciplined_entry_max']);
        $this->assertSame(41, $extended['risk_sized_qty']); // ₹10,000 / ₹240 risk = 41 shares (~₹98.5k)

        // 3. Stock below 200-DMA is strictly blocked
        $downtrend = $gates->evaluate([
            'live_price' => 450,
            'stop_loss' => 420,
            'target_price' => 560,
            'dma_50' => 440,
            'dma_200' => 500,
            'rsi_14' => 50,
            'forensic_score' => 8.0,
            'verdict' => 'enter',
            'budget_inr' => 1000000,
        ]);

        $this->assertFalse($downtrend['passes_all']);
        $this->assertSame('blocked', $downtrend['gate_status']);
    }

    public function test_alerts_page_enforces_14_day_window_and_snooze(): void
    {
        $company = Company::query()->create([
            'symbol' => 'DEMOIND',
            'exchange' => 'NSE',
            'market' => 'IN',
            'name' => 'Demo Industries',
            'sector' => 'Banking',
            'is_active' => true,
        ]);

        CompanyMetric::query()->create([
            'company_id' => $company->id,
            'as_of_date' => today()->toDateString(),
            'current_price' => 500.0,
            'dma_50' => 480.0,
            'dma_200' => 440.0,
            'rsi_14' => 55.0,
            'forensic_score' => 9.0,
        ]);

        CandidateBrief::query()->create([
            'company_id' => $company->id,
            'symbol' => 'DEMOIND',
            'verdict' => 'enter',
            'conviction' => 'high',
            'opinion_summary' => 'Enter near ₹500 on clean breakout.',
            'business_summary' => 'Retail bank expanding SME lending.',
            'why_now' => 'Profit up 22% with falling NPAs.',
            'key_risk' => 'Deposit cost competition.',
            'buy_zone_low' => 490.0,
            'buy_zone_high' => 510.0,
            'stop_loss' => 475.0,
            'target_price' => 580.0,
            'suggested_allocation_pct' => 10.0,
            'is_active' => true,
        ]);

        $nearEvent = CorporateEvent::query()->create([
            'company_id' => $company->id,
            'symbol' => 'DEMOIND',
            'event_type' => 'earnings',
            'event_date' => today()->addDays(5)->toDateString(),
            'title' => 'Near Q3 Earnings Inside 14 Days',
            'what_to_watch' => 'Check margin trend.',
            'source' => 'nse_calendar',
        ]);

        CorporateEvent::query()->create([
            'company_id' => $company->id,
            'symbol' => 'DEMOIND',
            'event_type' => 'dividend',
            'event_date' => today()->addDays(40)->toDateString(),
            'title' => 'Far Future Event Outside Window',
            'source' => 'nse_calendar',
        ]);

        $this->get('/alerts')
            ->assertOk()
            ->assertSee('Next 14 Days')
            ->assertSee('Near Q3 Earnings Inside 14 Days')
            ->assertDontSee('Far Future Event Outside Window')
            ->assertSee('Enter near ₹500 on clean breakout.');

        // Snoozing hides the event cleanly for 7 days
        $alerts = app(ActionAlertsService::class);
        $alerts->snoozeAlert("event-{$nearEvent->id}", 7);

        $boardAfterSnooze = $alerts->forWindow(14, false);
        $this->assertCount(0, $boardAfterSnooze['upcoming_events']);
        $this->assertSame(1, $boardAfterSnooze['snoozed_count']);

        $alerts->clearSnoozes();
        $boardRestored = $alerts->forWindow(14, false);
        $this->assertCount(1, $boardRestored['upcoming_events']);
    }

    public function test_agy_save_candidate_and_event_commands_are_sqlite_idempotent(): void
    {
        Company::query()->create([
            'symbol' => 'TESTCO',
            'exchange' => 'NSE',
            'market' => 'IN',
            'name' => 'Test Corp',
            'sector' => 'Tech',
            'is_active' => true,
        ]);

        $eventDate = today()->addDays(8)->toDateString();

        // Run twice to ensure SQLite date upsert never throws UniqueConstraintViolationException
        for ($i = 0; $i < 2; $i++) {
            $this->artisan('agy:save-candidate', [
                'symbol' => 'TESTCO',
                '--verdict' => 'enter',
                '--conviction' => 'high',
                '--opinion' => 'Buy cleanly inside range.',
                '--business' => 'Makes industrial automation software.',
                '--why-now' => 'Strong order wins in FY27.',
                '--risk' => 'Client concentration.',
                '--buy-low' => 100,
                '--buy-high' => 110,
                '--stop' => 95,
                '--alloc-pct' => 10,
                '--event-date' => $eventDate,
                '--event-label' => 'Q3 Results',
            ])->assertExitCode(0);

            $this->artisan('agy:save-event', [
                'symbol' => 'TESTCO',
                '--date' => $eventDate,
                '--type' => 'earnings',
                '--title' => 'Q3 Results Updated',
                '--watch' => 'Watch operating margins.',
            ])->assertExitCode(0);
        }

        $this->assertSame(1, CandidateBrief::query()->where('symbol', 'TESTCO')->count());
        $this->assertSame(1, CorporateEvent::query()->where('symbol', 'TESTCO')->where('event_type', 'earnings')->count());
        $this->assertSame('Q3 Results Updated', CorporateEvent::query()->where('symbol', 'TESTCO')->first()?->title);
    }

    public function test_refresh_local_data_recomputes_metrics_from_stored_prices(): void
    {
        $company = Company::query()->create([
            'symbol' => 'REFRSH',
            'exchange' => 'NSE',
            'market' => 'IN',
            'name' => 'Refresh Test Ltd',
            'sector' => 'Tech',
            'is_active' => true,
        ]);

        CandidateBrief::query()->create([
            'company_id' => $company->id,
            'symbol' => 'REFRSH',
            'verdict' => 'enter',
            'conviction' => 'high',
            'opinion_summary' => 'Test candidate.',
            'business_summary' => 'Test business.',
            'why_now' => 'Test catalyst.',
            'key_risk' => 'Test risk.',
            'buy_zone_low' => 100.0,
            'buy_zone_high' => 110.0,
            'stop_loss' => 95.0,
            'target_price' => 130.0,
            'suggested_allocation_pct' => 10.0,
            'is_active' => true,
        ]);

        $this->mock(\App\Services\MarketData\BenchmarkSyncService::class, function ($mock) {
            $mock->shouldReceive('sync')->once()->andReturn([]);
            $mock->shouldReceive('series')->once()->andReturn(collect());
        });
        $this->mock(\App\Services\MarketData\YahooFinanceClient::class, function ($mock) use ($company) {
            $mock->shouldReceive('syncPriceHistoryBatch')
                ->once()
                ->andReturn([$company->id => 5]);
        });
        $this->mock(\App\Services\MetricCalculator::class, function ($mock) use ($company) {
            $mock->shouldReceive('recomputeFromStoredPrices')
                ->once()
                ->with(\Mockery::on(fn ($c) => $c->id === $company->id), \Mockery::any())
                ->andReturn(new CompanyMetric);
        });
        $this->mock(\App\Services\MarketData\EventCalendarClient::class, function ($mock) {
            $mock->shouldReceive('syncUpcoming')->once()->andReturn(2);
        });
        $this->mock(\App\Services\MarketData\ShareNewsClient::class, function ($mock) {
            $mock->shouldReceive('syncForCompanies')->once()->andReturn(3);
        });

        $result = app(ActionAlertsService::class)->refreshLocalData();

        $this->assertSame([
            'prices_updated' => 1,
            'events_synced' => 2,
            'news_stored' => 3,
        ], $result);
    }

    public function test_sqlite_bulk_upsert_preserves_datetime_keys_without_duplicates(): void
    {
        $company = Company::query()->create([
            'symbol' => 'BULKCO',
            'exchange' => 'NSE',
            'market' => 'IN',
            'name' => 'Bulk Upsert Ltd',
            'is_active' => true,
        ]);

        // Seed an existing row with legacy "Y-m-d 00:00:00" format
        \Illuminate\Support\Facades\DB::table('price_histories')->insert([
            'company_id' => $company->id,
            'trade_date' => '2026-12-30 00:00:00',
            'open' => 100,
            'high' => 105,
            'low' => 98,
            'close' => 102,
            'volume' => 1000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $count = \App\Support\SqliteDateUpsert::bulkUpsertByDate(
            \App\Models\PriceHistory::class,
            ['company_id' => $company->id],
            [
                ['trade_date' => '2026-12-30', 'open' => 100, 'high' => 106, 'low' => 98, 'close' => 104, 'volume' => 1500],
                ['trade_date' => '2026-12-31', 'open' => 104, 'high' => 110, 'low' => 103, 'close' => 109, 'volume' => 2000],
            ],
            'trade_date',
            ['open', 'high', 'low', 'close', 'volume'],
        );

        $this->assertSame(2, $count);
        $this->assertSame(2, \App\Models\PriceHistory::query()->where('company_id', $company->id)->count());
        $this->assertSame(104.0, (float) \App\Models\PriceHistory::query()->where('company_id', $company->id)->whereDate('trade_date', '2026-12-30')->value('close'));
    }

    public function test_yahoo_batch_sync_uses_incremental_5d_range_when_deep_history_exists(): void
    {
        $deep = Company::query()->create([
            'symbol' => 'DEEPCO',
            'exchange' => 'NSE',
            'market' => 'IN',
            'name' => 'Deep History Ltd',
            'is_active' => true,
        ]);
        $fresh = Company::query()->create([
            'symbol' => 'NEWCO',
            'exchange' => 'NSE',
            'market' => 'IN',
            'name' => 'Fresh Listing Ltd',
            'is_active' => true,
        ]);

        // Seed 260 recent daily bars for DEEPCO
        $rows = [];
        $now = now()->toDateTimeString();
        for ($i = 0; $i < 260; $i++) {
            $rows[] = [
                'company_id' => $deep->id,
                'trade_date' => today()->subDays($i + 1)->toDateString(),
                'open' => 100,
                'high' => 101,
                'low' => 99,
                'close' => 100,
                'volume' => 1000,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            \Illuminate\Support\Facades\DB::table('price_histories')->insert($chunk);
        }

        $requestedRanges = [];
        \Illuminate\Support\Facades\Http::fake(function ($request) use (&$requestedRanges) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
            $requestedRanges[$request->url()] = $q['range'] ?? null;

            return \Illuminate\Support\Facades\Http::response([
                'chart' => [
                    'result' => [[
                        'timestamp' => [today()->timestamp],
                        'indicators' => ['quote' => [[
                            'open' => [105.0],
                            'high' => [106.0],
                            'low' => [104.0],
                            'close' => [105.5],
                            'volume' => [5000],
                        ]]],
                    ]],
                ],
            ], 200);
        });

        app(\App\Services\MarketData\YahooFinanceClient::class)->syncPriceHistoryBatch(collect([$deep, $fresh]), 2);

        $deepRange = null;
        $freshRange = null;
        foreach ($requestedRanges as $url => $range) {
            if (str_contains($url, 'DEEPCO.NS')) {
                $deepRange = $range;
            }
            if (str_contains($url, 'NEWCO.NS')) {
                $freshRange = $range;
            }
        }

        $this->assertSame('5d', $deepRange);
        $this->assertSame('2y', $freshRange);
    }
}
