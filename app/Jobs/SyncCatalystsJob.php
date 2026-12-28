<?php

namespace App\Jobs;

use App\Models\Company;
use App\Services\MarketData\CorporateCatalystClient;
use App\Services\SyncRunRecorder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncCatalystsJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 180;

    public function __construct(public int $limit = 40, public int $days = 30) {}

    public function handle(CorporateCatalystClient $catalysts): void
    {
        $recorder = new SyncRunRecorder('bse_nse_catalysts', 'IN');

        $companies = Company::query()
            ->where('market', 'IN')
            ->where('is_active', true)
            ->whereHas('latestMetric')
            ->orderByDesc('fundamentals_synced_at')
            ->limit($this->limit)
            ->get();

        $stored = 0;
        foreach ($companies as $company) {
            $stored += $catalysts->syncForCompany($company, $this->days);
        }

        $recorder->finish(
            'success',
            $companies->count(),
            $stored,
            "Scanned {$companies->count()} companies, stored {$stored} new BSE/NSE announcements.",
        );
    }
}
