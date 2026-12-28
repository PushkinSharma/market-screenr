<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\Analysis\MomentumScannerService;
use App\Services\MarketData\ShareNewsClient;
use Illuminate\Console\Command;

class SyncNewsCommand extends Command
{
    protected $signature = 'screener:sync-news
        {symbol? : Single NSE symbol}
        {--family-only : Sync only symbols held in the private family vault}
        {--top-momentum=25 : Sync top N momentum leaders when no symbol/family flag given}
        {--days=14 : Lookback window in days}';

    protected $description = 'Fetch free live share news headlines (Google News India RSS) into company_intels';

    public function handle(MomentumScannerService $scanner, ShareNewsClient $newsClient): int
    {
        $days = max(1, (int) $this->option('days'));
        $symbol = $this->argument('symbol');

        if ($symbol) {
            $companies = Company::query()->where('market', 'IN')->where('symbol', strtoupper((string) $symbol))->get();
        } elseif ($this->option('family-only')) {
            $companies = Company::query()->where('market', 'IN')->whereIn('symbol', $scanner->heldSymbols())->get();
        } else {
            $snap = $scanner->snapshot(excludeHeld: false);
            $syms = $snap['uptrends']->take((int) $this->option('top-momentum'))->pluck('symbol');
            $companies = Company::query()->where('market', 'IN')->whereIn('symbol', $syms)->get();
        }

        $total = 0;
        foreach ($companies as $company) {
            $added = $newsClient->syncForCompany($company, $days, 5);
            if ($added > 0) {
                $this->line("  + {$company->symbol}: {$added} headlines");
            }
            $total += $added;
        }

        $this->info("Share news sync complete across {$companies->count()} companies ({$total} new headlines).");

        return self::SUCCESS;
    }
}
