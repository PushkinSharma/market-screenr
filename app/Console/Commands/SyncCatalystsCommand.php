<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Family\FamilyHolding;
use App\Services\Family\FamilyDatabaseManager;
use App\Services\MarketData\CorporateCatalystClient;
use Illuminate\Console\Command;

class SyncCatalystsCommand extends Command
{
    protected $signature = 'screener:sync-catalysts
        {symbol? : Single NSE symbol}
        {--family-only : Sync only symbols held in the private family portfolio}
        {--limit=40 : Max companies when running batch sync}
        {--days=30 : Lookback window in days}';

    protected $description = 'Fetch free BSE/NSE corporate announcements & catalysts into company_intels';

    public function handle(CorporateCatalystClient $catalysts, FamilyDatabaseManager $familyDb): int
    {
        $days = max(1, (int) $this->option('days'));
        $symbol = $this->argument('symbol');

        if ($symbol) {
            $companies = Company::query()
                ->where('market', 'IN')
                ->where('symbol', strtoupper((string) $symbol))
                ->get();
        } elseif ($this->option('family-only')) {
            $familyDb->ensureReady();
            $symbols = FamilyHolding::query()->distinct()->pluck('symbol');
            $companies = Company::query()->where('market', 'IN')->whereIn('symbol', $symbols)->get();
        } else {
            $companies = Company::query()
                ->where('market', 'IN')
                ->where('is_active', true)
                ->whereHas('latestMetric')
                ->orderByDesc('fundamentals_synced_at')
                ->limit((int) $this->option('limit'))
                ->get();
        }

        $totalStored = 0;
        foreach ($companies as $company) {
            $count = $catalysts->syncForCompany($company, $days);
            if ($count > 0) {
                $this->line("  + {$company->symbol}: {$count} new filings");
            }
            $totalStored += $count;
        }

        $this->info("Catalyst sync complete across {$companies->count()} companies ({$totalStored} new announcements).");

        return self::SUCCESS;
    }
}
