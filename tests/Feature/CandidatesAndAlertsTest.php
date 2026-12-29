<?php

namespace Tests\Feature;

use App\Models\CandidateBrief;
use App\Models\Company;
use App\Models\CompanyMetric;
use App\Models\CorporateEvent;
use App\Services\Analysis\ActionAlertsService;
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
            'dma_50' => 940.0,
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
            ->assertSee('In buy zone now')
            ->assertSee('Builds power transformers and switchgear')
            ->assertSee('150,000')
            ->assertSee('150 shares');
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
            'dma_50' => 475.0,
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
}
