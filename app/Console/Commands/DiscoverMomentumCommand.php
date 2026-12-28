<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\Analysis\MomentumScannerService;
use App\Services\FundamentalsSyncService;
use App\Services\MarketData\BenchmarkSyncService;
use App\Services\MarketData\CorporateCatalystClient;
use App\Services\MarketData\ShareNewsClient;
use App\Services\MetricCalculator;
use App\Services\ScreenerEngine;
use Illuminate\Console\Command;

class DiscoverMomentumCommand extends Command
{
    protected $signature = 'screener:discover
        {--limit=220 : Max curated NSE discovery symbols to scan}
        {--enrich-top=15 : Run full Screener.in forensic fundamentals on Top N non-held momentum qualifiers}
        {--news-top=25 : Fetch free Google News RSS for Top N momentum + held symbols}
        {--prices-only : Skip Screener.in fundamentals & news (fast ~60s breadth + RS scan)}
        {--force : Re-fetch Yahoo prices even if already updated today}';

    protected $description = '2-stage Indian momentum discovery: fast 2Y Yahoo RS/Stage-2 scan across ~220 NSE themes, then forensic enrichment + news on top qualifiers';

    /** @var array<string, array<int, string>> */
    private const THEME_SECTORS = [
        'Banking' => ['HDFCBANK', 'ICICIBANK', 'SBIN', 'KOTAKBANK', 'AXISBANK', 'INDUSINDBK', 'BANKBARODA', 'PNB', 'CANBK', 'UNIONBANK', 'INDIANB', 'IDFCFIRSTB', 'FEDERALBNK', 'KARURVYSYA'],
        'Financials & NBFC' => ['BAJFINANCE', 'BAJAJFINSV', 'HDFCLIFE', 'SBILIFE', 'CHOLAFIN', 'SHRIRAMFIN', 'SUNDARMFIN', 'MUTHOOTFIN', 'MANAPPURAM', 'BAJAJHFL', 'LICHSGFIN', 'POONAWALLA', 'SBICARD', 'MFSL', 'RECLTD', 'PFC', 'IRFC', 'JIOFIN'],
        'Capital Markets' => ['BSE', 'CDSL', 'MCX', 'CAMS', 'KFINTECH', 'ANGELONE', 'NUVAMA', '360ONE', 'ANANDRATHI', 'IIFLCAPS', 'HDFCAMC', 'NAM-INDIA', 'MOTILALOFS', 'PAYTM', 'POLICYBZR', 'GROWW'],
        'Defence & Aerospace' => ['BEL', 'HAL', 'MAZDOCK', 'COCHINSHIP', 'GRSE', 'BDL', 'DATAPATTNS', 'PARAS', 'SOLARINDS', 'ASTRAMICRO', 'ZEN', 'BEML'],
        'Power & Renewables' => ['NTPC', 'POWERGRID', 'TATAPOWER', 'TORNTPOWER', 'JSWENERGY', 'NHPC', 'SJVN', 'SUZLON', 'INOXWIND', 'WAAREEENER', 'PREMIERENE', 'KPI', 'ADANIPOWER'],
        'Cap Goods & T&D' => ['LT', 'CGPOWER', 'SIEMENS', 'ABB', 'BHEL', 'POWERINDIA', 'GEVT&D', 'TRIL', 'VOLTAMP', 'APARINDS', 'POLYCAB', 'KEI', 'RRKABEL', 'CUMMINSIND', 'THERMAX', 'TDPS', 'TRANSRAILL', 'SUPREMEPWR', 'DIXON', 'AMBER', 'KAYNES', 'SYRMA', 'PGEL', 'AVALON', 'CYIENTDLM', 'NETWEB', 'SCHAEFFLER', 'TIMKEN', 'SKFINDIA', 'BOSCHLTD', 'ELGIEQUIP', 'KPIL', 'KEC', 'TECHNOE', 'HBLENGINE', 'ELECON', 'ACTIONCONST', 'AIAENG', 'CARBORUNIV', 'RVNL', 'IRCON', 'TITAGARH', 'JWL'],
        'Auto & Ancillaries' => ['MARUTI', 'M&M', 'TATAMOTORS', 'BAJAJ-AUTO', 'HEROMOTOCO', 'EICHERMOT', 'TVSMOTOR', 'MOTHERSON', 'BHARATFORG', 'SONACOMS', 'UNOMINDA', 'ENDURANCE', 'EXIDEIND', 'ARE&M', 'PRICOLLTD', 'SANSERA', 'SUPRAJIT', 'CRAFTSMAN', 'GABRIEL'],
        'Chemicals & Materials' => ['PIDILITIND', 'SRF', 'NAVINFLUOR', 'DEEPAKNTR', 'PIIND', 'AARTIIND', 'JUBLINGREA', 'FINEORG', 'CLEAN', 'FLUOROCHEM', 'ATUL', 'VINATIORGA', 'ALKYLAMINE', 'NEOGEN', 'PCBL'],
        'Pharma & Healthcare' => ['SUNPHARMA', 'CIPLA', 'DRREDDY', 'DIVISLAB', 'APOLLOHOSP', 'LUPIN', 'TORNTPHARM', 'AUROPHARMA', 'AJANTPHARM', 'ABBOTINDIA', 'ALKEM', 'LAURUSLABS', 'SYNGENE', 'NEULANDLAB', 'SUVENPHAR', 'GLENMARK', 'IPCALAB', 'JBCHEPHARM', 'MAXHEALTH', 'FORTIS', 'MEDANTA', 'NARAYANA', 'KIMS', 'YATHARTH', 'RAINBOW', 'LALPATHLAB', 'METROPOLIS'],
        'Textiles & Apparel' => ['KPRMILL', 'PGIL', 'GOKEX', 'PAGEIND', 'TRIDENT', 'WELSPUNLIV', 'VARDHACRLC', 'ARVIND', 'GARFIBRES', 'RAYMOND', 'METROBRAND', 'CAMPUS'],
        'IT & Digital' => ['TCS', 'INFY', 'HCLTECH', 'WIPRO', 'TECHM', 'PERSISTENT', 'COFORGE', 'LTIM', 'MPHASIS', 'OFSS', 'KPITTECH', 'TATAELXSI', 'LTTS', 'CYIENT', 'ZENSARTECH', 'BSOFT', 'SONATSOFTW', 'NEWGEN', 'KRN', 'ETERNAL', 'NYKAA', 'INDIAMART', 'NAUKRI', 'AFFLE', 'MAPMYINDIA', 'CEINSYS'],
        'Metals & Mining' => ['TATASTEEL', 'JSWSTEEL', 'HINDALCO', 'JINDALSTEL', 'VEDL', 'COALINDIA', 'NATIONALUM', 'NMDC', 'GRAVITA', 'CMRGREEN'],
        'Infra, Cement & Realty' => ['ADANIENT', 'ADANIPORTS', 'ULTRACEMCO', 'GRASIM', 'AMBUJACEM', 'SHREECEM', 'DALBHARAT', 'JKCEMENT', 'DLF', 'GODREJPROP', 'OBEROIRLTY', 'PRESTIGE', 'LODHA', 'PHOENIXLTD', 'SOBHA', 'APLAPOLLO', 'ASTRAL', 'SUPREMEIND', 'HAVELLS', 'VOLTAS', 'BLUESTARCO', 'CERA', 'KAJARIACER', 'CEIGALL', 'NCC', 'PNCINFRA', 'GRINFRA', 'HG', 'KNRCON', 'CONCOR', 'DELHIVERY'],
        'Consumer & Hotels' => ['HINDUNILVR', 'ITC', 'NESTLEIND', 'BRITANNIA', 'TATACONSUM', 'TITAN', 'TRENT', 'DMART', 'ASIANPAINT', 'GODREJCP', 'DABUR', 'MARICO', 'COLPAL', 'UNITDSPR', 'RADICO', 'INDIGO', 'INDHOTEL', 'CHALET', 'EIHOTEL', 'LEMONTREE', 'JUBLFOOD', 'DEVYANI', 'KALYANKJIL', 'IRCTC'],
        'Oil, Gas & Energy' => ['RELIANCE', 'ONGC', 'BPCL', 'IOC', 'GAIL', 'PETRONET', 'IGL', 'MGL', 'GSPL', 'OIL'],
        'Telecom' => ['BHARTIARTL', 'IDEA'],
    ];

    public function handle(
        BenchmarkSyncService $benchmarks,
        MetricCalculator $calculator,
        ScreenerEngine $engine,
        MomentumScannerService $scanner,
        FundamentalsSyncService $fundamentals,
        CorporateCatalystClient $catalysts,
        ShareNewsClient $shareNews,
    ): int {
        $limit = max(10, (int) $this->option('limit'));
        $enrichTop = max(0, (int) $this->option('enrich-top'));
        $newsTop = max(0, (int) $this->option('news-top'));
        $force = (bool) $this->option('force');

        $bench = $benchmarks->sync();
        $benchSeries = $benchmarks->series();
        $this->info("1/4 Benchmark synced: {$bench['symbol']} ({$bench['bars']} daily bars)");

        // Ensure curated discovery symbols exist with clean theme sectors
        $sectorMap = $this->symbolToSectorMap();
        $symbols = collect(config('market_screenr.preferred_nse_symbols', []))
            ->map(fn ($s) => strtoupper(trim((string) $s)))
            ->filter()
            ->unique()
            ->take($limit)
            ->values();

        foreach ($symbols as $sym) {
            $existing = Company::query()->where('symbol', $sym)->where('market', 'IN')->first();
            if (! $existing) {
                Company::query()->create([
                    'symbol' => $sym,
                    'exchange' => 'NSE',
                    'market' => 'IN',
                    'name' => $sym,
                    'sector' => $sectorMap[$sym] ?? null,
                    'yahoo_symbol' => "{$sym}.NS",
                    'is_active' => true,
                ]);
            } elseif (! $existing->sector && isset($sectorMap[$sym])) {
                $existing->update(['sector' => $sectorMap[$sym]]);
            }
        }

        // Stage 1: Fast 2Y Yahoo price + RS vs Nifty 500 + Stage-2 scan
        $companies = Company::query()
            ->with('latestMetric')
            ->where('market', 'IN')
            ->where('is_active', true)
            ->whereIn('symbol', $symbols)
            ->orderBy('symbol')
            ->get();

        $this->info("2/4 Scanning 2Y prices, RS vs Nifty 500 & Stage-2 setups across {$companies->count()} NSE stocks...");
        $synced = 0;
        $skipped = 0;

        foreach ($companies as $company) {
            $m = $company->latestMetric;
            $freshToday = ! $force
                && $m
                && $m->as_of_date?->isToday()
                && $m->current_price !== null
                && $m->rs_composite_score !== null;

            if ($freshToday) {
                $skipped++;

                continue;
            }

            try {
                $calculator->syncYahooAndCompute($company, $benchSeries);
                $synced++;
            } catch (\Throwable $e) {
                $this->warn("  skip {$company->symbol}: {$e->getMessage()}");
            }
        }

        $scored = $engine->computeRanksAndScores();
        $this->info("  ✓ Synced {$synced} stocks ({$skipped} already fresh today). Computed ranks & RS Ratings across {$scored} stocks.");

        if ($this->option('prices-only')) {
            return self::SUCCESS;
        }

        // Stage 2: Enrich Top N non-held momentum qualifiers with Screener.in forensic fundamentals + catalysts
        $snap = $scanner->snapshot(excludeHeld: true);
        $topQualifiers = $snap['uptrends']
            ->merge($snap['breakouts'])
            ->merge($snap['pullbacks'])
            ->unique('id')
            ->sortByDesc('readiness')
            ->take($enrichTop)
            ->values();

        if ($enrichTop > 0 && $topQualifiers->isNotEmpty()) {
            $this->info("3/4 Running Screener.in forensic audit & Reverse-DCF on top {$topQualifiers->count()} non-held momentum leaders...");
            foreach ($topQualifiers as $row) {
                /** @var Company $c */
                $c = $row['company'];
                if ($c->fundamentals_synced_at && $c->fundamentals_synced_at->isAfter(now()->subDay()) && ! $force) {
                    continue;
                }
                try {
                    $m = $fundamentals->syncCompany($c);
                    $filings = $catalysts->syncForCompany($c, 30);
                    $this->line(sprintf(
                        '  ✓ %-12s RS=%+5.1f%%  Audit=%4s/10  RevDCF=%5s%%  Filings=+%d',
                        $c->symbol,
                        (float) ($m->rs_composite_score ?? 0),
                        $m->forensic_score !== null ? number_format((float) $m->forensic_score, 1) : '—',
                        $m->reverse_dcf_implied_cagr !== null ? number_format((float) $m->reverse_dcf_implied_cagr, 1) : '—',
                        $filings,
                    ));
                } catch (\Throwable $e) {
                    $this->warn("  ✗ {$c->symbol}: {$e->getMessage()}");
                }
            }
            $engine->computeRanksAndScores();
        }

        // Stage 3: Free Google News RSS for Top momentum candidates + held probation/key names
        if ($newsTop > 0) {
            $newsSymbols = $topQualifiers->pluck('symbol')
                ->merge(collect($scanner->heldSymbols())->take(12))
                ->unique()
                ->take($newsTop);

            $newsCompanies = Company::query()->where('market', 'IN')->whereIn('symbol', $newsSymbols)->get();
            $this->info("4/4 Fetching live share news (Google News RSS) for {$newsCompanies->count()} stocks...");
            $newsStored = 0;
            foreach ($newsCompanies as $nc) {
                $newsStored += $shareNews->syncForCompany($nc, 14, 4);
            }
            $this->info("  ✓ Stored {$newsStored} fresh news headlines.");
        }

        $this->newLine();
        $this->info('Discovery complete. Open /momentum or run `php artisan agy:research-pack` for Antigravity deep-dives.');

        return self::SUCCESS;
    }

    /**
     * @return array<string, string>
     */
    private function symbolToSectorMap(): array
    {
        $map = [];
        foreach (self::THEME_SECTORS as $sector => $list) {
            foreach ($list as $sym) {
                $map[strtoupper($sym)] = $sector;
            }
        }

        return $map;
    }
}
