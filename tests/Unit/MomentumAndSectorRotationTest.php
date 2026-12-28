<?php

namespace Tests\Unit;

use App\Models\Company;
use App\Models\CompanyMetric;
use App\Services\Analysis\MomentumScannerService;
use App\Services\Analysis\SectorRotationService;
use App\Services\Family\FamilyDatabaseManager;
use App\Services\Family\FamilyImportService;
use App\Services\MarketData\ShareNewsClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MomentumAndSectorRotationTest extends TestCase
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

    public function test_sector_rotation_classifies_leading_upcoming_and_lagging_sectors(): void
    {
        // Leading sector: Defence (strong 3M & 6M RS, >50-DMA)
        foreach (['BEL', 'HAL'] as $sym) {
            $c = Company::query()->create(['symbol' => $sym, 'exchange' => 'NSE', 'market' => 'IN', 'name' => $sym, 'sector' => 'Defence & Aerospace', 'is_active' => true]);
            CompanyMetric::query()->create([
                'company_id' => $c->id, 'as_of_date' => today(), 'current_price' => 500,
                'distance_from_dma_50_pct' => 8.0, 'distance_from_dma_200_pct' => 22.0,
                'rs_nifty500_3m' => 14.0, 'rs_nifty500_6m' => 26.0, 'rs_composite_score' => 19.0, 'rs_rating' => 92,
                'setup_stage' => 'stage2_breakout',
            ]);
        }

        // Upcoming / accelerating sector: Textiles (flat 6M RS, accelerating 3M RS)
        foreach (['KPRMILL', 'GOKEX'] as $sym) {
            $c = Company::query()->create(['symbol' => $sym, 'exchange' => 'NSE', 'market' => 'IN', 'name' => $sym, 'sector' => 'Textiles & Apparel', 'is_active' => true]);
            CompanyMetric::query()->create([
                'company_id' => $c->id, 'as_of_date' => today(), 'current_price' => 1200,
                'distance_from_dma_50_pct' => 3.5, 'distance_from_dma_200_pct' => 6.0,
                'rs_nifty500_3m' => 9.5, 'rs_nifty500_6m' => 1.5, 'rs_composite_score' => 6.0, 'rs_rating' => 76,
                'setup_stage' => 'pullback_at_support', 'macd_curl' => 'bullish_curl',
            ]);
        }

        $res = app(SectorRotationService::class)->analyze();
        $byName = $res['sectors']->keyBy('sector');

        $this->assertSame('leading', $byName['Defence & Aerospace']['quadrant']);
        $this->assertSame('upcoming', $byName['Textiles & Apparel']['quadrant']);
        $this->assertGreaterThan(0, $res['market_breadth']['breakouts_count']);
        $this->assertGreaterThan(0, $res['market_breadth']['pullbacks_count']);

        // MomentumScannerService excludes held demo stocks when excludeHeld=true
        $snap = app(MomentumScannerService::class)->snapshot(excludeHeld: true);
        $this->assertContains('BEL', $snap['breakouts']->pluck('symbol')->all());
        $this->assertContains('KPRMILL', $snap['pullbacks']->pluck('symbol')->all());
        $this->assertNotContains('HDFCBANK', $snap['all_candidates']->pluck('symbol')->all());
    }

    public function test_share_news_rss_parser_and_headline_classifier(): void
    {
        $client = new ShareNewsClient;
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0"><channel>
  <item>
    <title>Jubilant Ingrevia bags Rs 7,000 crore long-term global contract - Economic Times</title>
    <link>https://example.com/news/1</link>
    <pubDate>Mon, 28 Dec 2026 08:30:00 GMT</pubDate>
    <source>Economic Times</source>
  </item>
  <item>
    <title>Stock slumps 9% after SEBI penalty order - Moneycontrol</title>
    <link>https://example.com/news/2</link>
    <pubDate>Sun, 27 Dec 2026 11:00:00 GMT</pubDate>
    <source>Moneycontrol</source>
  </item>
</channel></rss>
XML;

        $items = $client->parseRssXml($xml, 5);
        $this->assertCount(2, $items);
        $this->assertSame('Jubilant Ingrevia bags Rs 7,000 crore long-term global contract', $items[0]['title']);
        $this->assertSame('Economic Times', $items[0]['source']);
        $this->assertSame('positive', $client->classifyHeadline($items[0]['title'])['sentiment']);
        $this->assertSame('order_win', $client->classifyHeadline($items[0]['title'])['category']);
        $this->assertSame('negative', $client->classifyHeadline($items[1]['title'])['sentiment']);
    }

    public function test_agy_save_memo_persists_into_company_intels(): void
    {
        $company = Company::query()->where('symbol', 'HDFCBANK')->firstOrFail();
        $tmp = tempnam(sys_get_temp_dir(), 'agy-memo-');
        file_put_contents($tmp, "## Executive Verdict\nHigh-Conviction Add on CD ratio normalization.\n");

        $this->artisan('agy:save-memo', [
            'symbol' => 'HDFCBANK',
            '--file' => $tmp,
            '--sentiment' => 'positive',
        ])->assertSuccessful();

        @unlink($tmp);

        $this->assertDatabaseHas('company_intels', [
            'company_id' => $company->id,
            'intel_type' => 'forensic_memo',
            'sentiment' => 'positive',
        ]);
    }
}
