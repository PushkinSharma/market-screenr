<?php

namespace App\Providers;

use App\Models\BenchmarkPrice;
use App\Models\CandidateBrief;
use App\Models\Company;
use App\Models\CompanyMetric;
use App\Models\Family\AlphaExperiment;
use App\Models\Family\FamilyRule;
use App\Services\Analysis\ActionAlertsService;
use App\Services\Family\FamilyDatabaseManager;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        View::composer('components.layouts.app', function ($view): void {
            $navSearch = [];
            $navBenchmark = null;
            $navScreenerCount = 0;
            $navCandidatesEnterCount = 0;
            $navAlertsCount = 0;
            $navFamily = [
                'enabled' => (bool) config('market_screenr.family.enabled'),
                'is_demo' => false,
                'open_alpha' => 0,
                'has_tax_lock' => false,
                'probation_links' => [],
            ];

            try {
                if (Schema::hasTable('companies')) {
                    $companies = Company::query()
                        ->where('is_active', true)
                        ->orderBy('symbol')
                        ->get(['id', 'symbol', 'name', 'sector']);

                    $navSearch = $companies->map(fn (Company $c) => [
                        'id' => $c->id,
                        'symbol' => $c->symbol,
                        'name' => $c->name,
                        'sector' => $c->sector ?: '',
                        'url' => route('company', $c),
                    ])->values()->all();

                    if (Schema::hasTable('company_metrics')) {
                        $navScreenerCount = (int) CompanyMetric::query()
                            ->selectRaw('count(distinct company_id) as agg')
                            ->value('agg');
                    }

                    if (Schema::hasTable('candidate_briefs')) {
                        $navCandidatesEnterCount = CandidateBrief::query()
                            ->where('is_active', true)
                            ->whereIn('verdict', ['enter', 'buy_on_dip'])
                            ->count();
                    }

                    if (Schema::hasTable('corporate_events')) {
                        $navAlertsCount = app(ActionAlertsService::class)->sidebarBadgeCount();
                    }
                }

                if (Schema::hasTable('benchmark_prices')) {
                    $sym = config('market_screenr.benchmark.symbol', '^CRSLDX');
                    $recent = BenchmarkPrice::query()
                        ->where('symbol', $sym)
                        ->orderByDesc('trade_date')
                        ->limit(2)
                        ->get(['close', 'trade_date']);

                    if ($recent->isEmpty()) {
                        $recent = BenchmarkPrice::query()
                            ->orderByDesc('trade_date')
                            ->limit(2)
                            ->get(['close', 'trade_date']);
                    }

                    if ($recent->isNotEmpty() && $recent[0]->close !== null) {
                        $curr = (float) $recent[0]->close;
                        $prev = isset($recent[1]) && $recent[1]->close !== null ? (float) $recent[1]->close : null;
                        $chgPct = ($prev && $prev > 0) ? round((($curr - $prev) / $prev) * 100, 2) : null;

                        $navBenchmark = [
                            'label' => config('market_screenr.benchmark.label', 'Nifty 500'),
                            'close' => $curr,
                            'change_pct' => $chgPct,
                            'as_of' => $recent[0]->trade_date?->format('M j'),
                        ];
                    }
                }

                if ($navFamily['enabled'] && Schema::connection('family')->hasTable('family_rules')) {
                    $navFamily['is_demo'] = app(FamilyDatabaseManager::class)->isUsingDemoData();
                    $navFamily['open_alpha'] = AlphaExperiment::query()
                        ->whereIn('status', ['open', 'partial_exit'])
                        ->count();
                    $navFamily['has_tax_lock'] = FamilyRule::query()
                        ->where('rule_type', 'tax_lock')
                        ->where('is_active', true)
                        ->exists();

                    $probSymbols = FamilyRule::query()
                        ->where('rule_type', 'probation')
                        ->where('is_active', true)
                        ->pluck('target')
                        ->unique()
                        ->take(5);

                    if ($probSymbols->isNotEmpty() && Schema::hasTable('companies')) {
                        $navFamily['probation_links'] = Company::query()
                            ->where('market', 'IN')
                            ->whereIn('symbol', $probSymbols)
                            ->orderBy('symbol')
                            ->get(['id', 'symbol'])
                            ->map(fn (Company $c) => [
                                'symbol' => $c->symbol,
                                'url' => route('company', $c),
                            ])
                            ->all();
                    }
                }
            } catch (\Throwable) {
                // Keep layout resilient before initial migrations run
            }

            $view->with([
                'navSearch' => $navSearch,
                'navBenchmark' => $navBenchmark,
                'navScreenerCount' => $navScreenerCount,
                'navCandidatesEnterCount' => $navCandidatesEnterCount,
                'navAlertsCount' => $navAlertsCount,
                'navFamily' => $navFamily,
            ]);
        });
    }
}
