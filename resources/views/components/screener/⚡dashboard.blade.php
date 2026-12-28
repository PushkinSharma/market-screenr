<?php

use App\Jobs\ComputeScreenerScoresJob;
use App\Jobs\RunBootstrapSyncJob;
use App\Jobs\SyncIndiaFundamentalsJob;
use App\Models\ScreenerPreset;
use App\Models\ScreenerScore;
use App\Services\FundamentalsSyncService;
use App\Services\ScreenerEngine;
use App\Services\ScreenerSyncOrchestrator;
use App\Services\SyncStatusService;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('components.layouts.app', ['title' => 'India Screener'])] class extends Component
{
    use WithPagination;

    public string $market = 'IN';
    public bool $mtfOnly = false;
    public string $search = '';
    public string $sortBy = 'final_score';
    public string $sortDir = 'desc';
    public ?int $presetId = null;

    public string $activeLens = 'all';
    public ?string $maxPe = null;
    public ?string $minRoce = null;
    public ?string $maxValuationPct = null;
    public ?string $minFiiChange = null;
    public ?string $minPctBelowAth = null;
    public ?string $minRsRating = null;
    public string $setupStage = '';
    public bool $hasCatalystsOnly = false;
    public bool $excludeHeld = false;
    public string $sector = '';
    public bool $hasFundamentalsOnly = false;

    public int $syncLimit = 20;
    public bool $syncRefreshMtf = false;
    public bool $syncIncludeUs = false;
    public bool $syncDrawerOpen = false;
    public ?string $syncMessage = null;
    public string $syncMessageType = 'info';

    public function mount(): void
    {
        $this->presetId = ScreenerPreset::defaultPreset()->id;
        $this->syncLimit = config('market_screenr.sync.bootstrap_company_limit');
    }

    public function updatedSearch(): void { $this->resetPage(); }
    public function updatedMtfOnly(): void { $this->resetPage(); }
    public function updatedMarket(): void { $this->resetPage(); }
    public function updatedPresetId(): void { $this->resetPage(); }
    public function updatedMaxPe(): void { $this->resetPage(); }
    public function updatedMinRoce(): void { $this->resetPage(); }
    public function updatedMaxValuationPct(): void { $this->resetPage(); }
    public function updatedMinFiiChange(): void { $this->resetPage(); }
    public function updatedMinPctBelowAth(): void { $this->resetPage(); }
    public function updatedMinRsRating(): void { $this->resetPage(); }
    public function updatedSetupStage(): void { $this->resetPage(); }
    public function updatedHasCatalystsOnly(): void { $this->resetPage(); }
    public function updatedExcludeHeld(): void { $this->resetPage(); }
    public function updatedSector(): void { $this->resetPage(); }
    public function updatedHasFundamentalsOnly(): void { $this->resetPage(); }

    public function clearFilters(): void
    {
        $this->activeLens = 'all';
        $this->maxPe = null;
        $this->minRoce = null;
        $this->maxValuationPct = null;
        $this->minFiiChange = null;
        $this->minPctBelowAth = null;
        $this->minRsRating = null;
        $this->setupStage = '';
        $this->hasCatalystsOnly = false;
        $this->excludeHeld = false;
        $this->sector = '';
        $this->search = '';
        $this->hasFundamentalsOnly = false;
        $this->mtfOnly = false;
        $this->resetPage();
    }

    public function applyQuickFilter(string $preset): void
    {
        $this->clearFilters();
        $this->activeLens = $preset;

        if ($preset === 'cheap_quality') {
            $this->maxPe = '25';
            $this->minRoce = '15';
            $this->hasFundamentalsOnly = true;
        } elseif ($preset === 'with_roce') {
            $this->hasFundamentalsOnly = true;
        } elseif ($preset === 'stage2_breakout') {
            $this->setupStage = 'stage2_breakout';
        } elseif ($preset === 'pullback_support') {
            $this->setupStage = 'pullback_at_support';
        } elseif ($preset === 'rs_leaders') {
            $this->minRsRating = '75';
        } elseif ($preset === 'catalysts') {
            $this->hasCatalystsOnly = true;
        } elseif ($preset === 'new_ideas') {
            $this->excludeHeld = true;
            $this->minRsRating = '65';
        }

        $this->resetPage();
    }

    public function sort(string $column): void
    {
        $allowed = [
            'final_score', 'rank', 'symbol', 'current_pe', 'valuation_percentile',
            'pct_below_ath', 'roce', 'distance_from_dma_200_pct', 'fii_holding_change_qoq',
            'rs_composite_score', 'rs_rating', 'forensic_score', 'rsi_14',
            'sector', 'valuation_score', 'correction_score', 'momentum_score',
        ];

        if (! in_array($column, $allowed, true)) {
            return;
        }

        if ($this->sortBy === $column) {
            $this->sortDir = $this->sortDir === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortBy = $column;
            $this->sortDir = in_array($column, ['current_pe', 'valuation_percentile', 'rank', 'symbol'], true)
                ? 'asc'
                : 'desc';
        }

        $this->resetPage();
    }

    public function sortIndicator(string $column): string
    {
        if ($this->sortBy !== $column) {
            return '';
        }

        return $this->sortDir === 'desc' ? ' ↓' : ' ↑';
    }

    public function queueBootstrapSync(): void
    {
        $this->syncLimit = max(1, min(100, $this->syncLimit));
        RunBootstrapSyncJob::dispatch(limit: $this->syncLimit, refreshMtf: $this->syncRefreshMtf, includeUs: $this->syncIncludeUs);
        $this->syncMessageType = 'success';
        $this->syncMessage = "Bootstrap queued (limit {$this->syncLimit}).";
    }

    public function computeScoresNow(): void
    {
        try {
            $engine = app(ScreenerEngine::class);
            $total = 0;
            foreach (ScreenerPreset::query()->get() as $preset) {
                $total += $engine->computeRanksAndScores($preset);
            }
            $this->syncMessageType = 'success';
            $this->syncMessage = "Recomputed scores across {$total} rows.";
        } catch (\Throwable $e) {
            $this->syncMessageType = 'error';
            $this->syncMessage = 'Score compute failed: '.$e->getMessage();
        }
    }

    public function syncIndiaFundamentalsNow(): void
    {
        $this->syncLimit = max(1, min(100, $this->syncLimit));
        try {
            (new SyncIndiaFundamentalsJob(limit: $this->syncLimit))->handle(app(FundamentalsSyncService::class));
            $this->computeScoresNow();
            $this->syncMessageType = 'success';
            $this->syncMessage = "Synced India fundamentals (limit {$this->syncLimit}) and updated scores.";
        } catch (\Throwable $e) {
            $this->syncMessageType = 'error';
            $this->syncMessage = 'Sync failed: '.$e->getMessage();
        }
    }

    private function baseScoreQuery(ScreenerPreset $preset, ?string $latestDate): \Illuminate\Database\Eloquent\Builder
    {
        $query = ScreenerScore::query()
            ->where('screener_preset_id', $preset->id)
            ->whereHas('company', function ($q) {
                $q->where('is_active', true);
                if ($this->market !== 'ALL') {
                    $q->where('market', $this->market);
                }
                if ($this->search) {
                    $q->where(function ($sq) {
                        $sq->where('symbol', 'like', "%{$this->search}%")
                            ->orWhere('name', 'like', "%{$this->search}%");
                    });
                }
                if ($this->sector !== '') {
                    $q->where('sector', $this->sector);
                }
                if ($this->excludeHeld) {
                    $held = app(\App\Services\Analysis\MomentumScannerService::class)->heldSymbols();
                    if (! empty($held)) {
                        $q->whereNotIn('symbol', $held);
                    }
                }
            });

        $metricFilters = $this->hasFundamentalsOnly
            || ($this->maxPe !== null && $this->maxPe !== '')
            || ($this->minRoce !== null && $this->minRoce !== '')
            || ($this->maxValuationPct !== null && $this->maxValuationPct !== '')
            || ($this->minFiiChange !== null && $this->minFiiChange !== '')
            || ($this->minPctBelowAth !== null && $this->minPctBelowAth !== '')
            || ($this->minRsRating !== null && $this->minRsRating !== '')
            || $this->setupStage !== '';

        if ($metricFilters) {
            $query->whereHas('company.latestMetric', function ($q) {
                if ($this->hasFundamentalsOnly) {
                    $q->whereNotNull('roce');
                }
                if ($this->maxPe !== null && $this->maxPe !== '') {
                    $q->where('current_pe', '<=', (float) $this->maxPe);
                }
                if ($this->minRoce !== null && $this->minRoce !== '') {
                    $q->where('roce', '>=', (float) $this->minRoce);
                }
                if ($this->maxValuationPct !== null && $this->maxValuationPct !== '') {
                    $q->where('valuation_percentile', '<=', (float) $this->maxValuationPct);
                }
                if ($this->minFiiChange !== null && $this->minFiiChange !== '') {
                    $q->where('fii_holding_change_qoq', '>=', (float) $this->minFiiChange);
                }
                if ($this->minPctBelowAth !== null && $this->minPctBelowAth !== '') {
                    $q->where('pct_below_ath', '>=', (float) $this->minPctBelowAth);
                }
                if ($this->minRsRating !== null && $this->minRsRating !== '') {
                    $q->where('rs_rating', '>=', (float) $this->minRsRating);
                }
                if ($this->setupStage !== '') {
                    $q->where('setup_stage', $this->setupStage);
                }
            });
        }

        if ($this->hasCatalystsOnly) {
            $query->whereHas('company.intel', function ($q) {
                $q->where('intel_type', 'announcement')
                    ->where('published_at', '>=', now()->subDays(30)->toDateString());
            });
        }

        if ($latestDate) {
            $query->where('computed_at', $latestDate);
        }

        return $query;
    }

    public function with(): array
    {
        $preset = ScreenerPreset::query()->find($this->presetId) ?? ScreenerPreset::defaultPreset();
        $latestDate = ScreenerScore::query()->where('screener_preset_id', $preset->id)->max('computed_at');

        $baseQuery = $this->baseScoreQuery($preset, $latestDate);
        $query = clone $baseQuery;
        if ($this->mtfOnly) {
            $query->whereHas('company', fn ($q) => $q->where('is_mtf_eligible', true));
        }

        $metricSorts = [
            'current_pe', 'valuation_percentile', 'pct_below_ath', 'roce',
            'distance_from_dma_200_pct', 'fii_holding_change_qoq',
            'rs_composite_score', 'rs_rating', 'forensic_score', 'rsi_14',
        ];
        $companySorts = ['symbol', 'sector'];
        $scoreSorts = ['final_score', 'rank', 'valuation_score', 'correction_score', 'momentum_score'];

        $query->with([
            'company.latestMetric',
            'company.intel' => fn ($q) => $q->where('intel_type', 'announcement')->latest('published_at')->limit(1),
        ]);

        if (in_array($this->sortBy, $metricSorts, true)) {
            $query->join('companies', 'companies.id', '=', 'screener_scores.company_id')
                ->join('company_metrics', function ($join) {
                    $join->on('company_metrics.company_id', '=', 'companies.id')
                        ->whereRaw('company_metrics.id = (select max(cm2.id) from company_metrics cm2 where cm2.company_id = companies.id)');
                })
                ->orderBy('company_metrics.'.$this->sortBy, $this->sortDir)
                ->select('screener_scores.*');
        } elseif (in_array($this->sortBy, $companySorts, true)) {
            $query->join('companies', 'companies.id', '=', 'screener_scores.company_id')
                ->orderBy('companies.'.$this->sortBy, $this->sortDir)
                ->select('screener_scores.*');
        } elseif (in_array($this->sortBy, $scoreSorts, true)) {
            $query->orderBy($this->sortBy, $this->sortDir);
        } else {
            $query->orderByDesc('final_score');
        }

        $scoredTotal = (clone $baseQuery)
            ->when($this->mtfOnly, fn ($q) => $q->whereHas('company', fn ($c) => $c->where('is_mtf_eligible', true)))
            ->count();

        $scores = $query->paginate(25);

        $sectors = \App\Models\Company::query()
            ->where('market', 'IN')
            ->where('is_active', true)
            ->whereNotNull('sector')
            ->where('sector', '!=', '')
            ->whereHas('screenerScores')
            ->distinct()
            ->orderBy('sector')
            ->pluck('sector');

        return [
            'scores' => $scores,
            'scoredTotal' => $scoredTotal,
            'preset' => $preset,
            'presets' => ScreenerPreset::query()->orderBy('name')->get(),
            'latestDate' => $latestDate,
            'syncStatus' => app(SyncStatusService::class)->dashboardStats(),
            'sectors' => $sectors,
        ];
    }
};
?>

<div class="space-y-6">
    {{-- Page Masthead --}}
    <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-4">
        <div>
            <h1>India Stock Screener</h1>
            <p class="text-[14px] mt-1" style="color: var(--ink-secondary);">
                Ranked by relative strength vs Nifty 500, Stage-2 setups, valuation &amp; forensic quality
                @if($latestDate)
                    · Updated {{ \Carbon\Carbon::parse($latestDate)->format('M j, Y') }}
                @endif
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2.5">
            <select wire:model.live="presetId" class="desk-input h-9 text-[13px]" aria-label="Scoring preset">
                @foreach($presets as $p)
                    <option value="{{ $p->id }}">{{ $p->name }}</option>
                @endforeach
            </select>
            <a href="{{ route('preset') }}" class="desk-btn-secondary">Weights</a>
            <button type="button" wire:click="$toggle('syncDrawerOpen')" class="desk-btn-secondary">
                <span>Data pipeline</span>
                <span class="num" style="color: var(--ink-muted);">({{ $syncStatus['companies']['with_metrics_latest'] }})</span>
            </button>
        </div>
    </div>

    {{-- Collapsible Data Pipeline Panel (hidden by default so table owns above-the-fold) --}}
    @if($syncDrawerOpen)
        <section class="desk-panel p-5 space-y-4">
            <div class="flex items-center justify-between gap-4">
                <div>
                    <h2>Data pipeline &amp; manual sync</h2>
                    <p class="text-[13px] mt-0.5" style="color: var(--ink-secondary);">
                        {{ $syncStatus['companies']['total'] }} companies tracked · {{ $syncStatus['companies']['with_metrics_latest'] }} with latest metrics
                    </p>
                </div>
                <button type="button" wire:click="$set('syncDrawerOpen', false)" class="text-lg px-2" style="color: var(--ink-muted);" aria-label="Close pipeline">×</button>
            </div>

            @if($syncMessage)
                <div
                    class="rounded-lg px-3.5 py-2.5 text-[13px] flex items-center justify-between border"
                    style="background-color: {{ $syncMessageType === 'error' ? 'var(--negative-bg)' : 'var(--positive-bg)' }}; border-color: var(--border-subtle); color: {{ $syncMessageType === 'error' ? 'var(--negative)' : 'var(--positive)' }};"
                >
                    <span>{{ $syncMessage }}</span>
                    <button type="button" wire:click="$set('syncMessage', null)">×</button>
                </div>
            @endif

            <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-2.5 text-[13px]">
                @foreach($syncStatus['syncs'] as $sync)
                    <div class="rounded-lg px-3 py-2.5 border" style="background-color: var(--bg-canvas); border-color: var(--border-subtle);">
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-medium truncate">{{ $sync['label'] }}</span>
                            <span
                                class="w-2 h-2 rounded-full shrink-0"
                                style="background-color: {{ $sync['status'] === 'success' ? 'var(--positive)' : ($sync['status'] === 'partial' ? 'var(--warning)' : 'var(--border-strong)') }};"
                                title="{{ $sync['status'] }}"
                            ></span>
                        </div>
                        <div class="mt-1 text-[13px]" style="color: var(--ink-muted);">
                            {{ $sync['finished_at'] ? $sync['finished_at']->diffForHumans() : 'Not run yet' }}
                        </div>
                    </div>
                @endforeach
            </div>

            <div class="flex flex-wrap items-center gap-3 pt-2 border-t" style="border-color: var(--border-subtle);">
                <label class="flex items-center gap-2 text-[13px]" style="color: var(--ink-secondary);">
                    <span>Batch limit</span>
                    <input type="number" min="1" max="100" wire:model="syncLimit" class="desk-input w-20 h-9" />
                </label>
                <button type="button" wire:click="syncIndiaFundamentalsNow" wire:loading.attr="disabled" class="desk-btn-primary">
                    <span wire:loading.remove wire:target="syncIndiaFundamentalsNow">Sync India fundamentals</span>
                    <span wire:loading wire:target="syncIndiaFundamentalsNow">Syncing…</span>
                </button>
                <button type="button" wire:click="computeScoresNow" wire:loading.attr="disabled" class="desk-btn-secondary">Recompute ranks</button>
                <button type="button" wire:click="queueBootstrapSync" wire:loading.attr="disabled" class="desk-btn-secondary">Queue bootstrap</button>
            </div>
        </section>
    @endif

    {{-- Connected Screening Lenses + Clean Filter Toolbar --}}
    <div class="space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="segmented overflow-x-auto max-w-full">
                @foreach([
                    'all' => 'All stocks',
                    'new_ideas' => 'New ideas (not held)',
                    'stage2_breakout' => 'Stage-2 breakouts',
                    'pullback_support' => 'Pullback at support',
                    'rs_leaders' => 'RS leaders (75+)',
                    'catalysts' => '30d catalysts',
                    'with_roce' => 'With ROCE',
                    'cheap_quality' => 'Cheap + quality',
                ] as $key => $label)
                    <button
                        type="button"
                        wire:click="applyQuickFilter('{{ $key }}')"
                        @class(['segmented-item', 'is-active' => $activeLens === $key])
                    >{{ $label }}</button>
                @endforeach
            </div>

            <div class="text-[13px] num" style="color: var(--ink-secondary);">
                {{ $scoredTotal }} {{ $scoredTotal === 1 ? 'stock' : 'stocks' }} shown
            </div>
        </div>

        <div class="desk-panel p-3 flex flex-wrap xl:flex-nowrap items-center gap-2.5">
            <input
                wire:model.live.debounce.250ms="search"
                type="text"
                placeholder="Filter symbol or company…"
                class="desk-input flex-1 min-w-[170px]"
            />
            <select wire:model.live="sector" class="desk-input w-[150px]" aria-label="Sector">
                <option value="">All sectors</option>
                @foreach($sectors as $s)
                    <option value="{{ $s }}">{{ $s }}</option>
                @endforeach
            </select>
            <select wire:model.live="setupStage" class="desk-input w-[150px]" aria-label="Setup stage">
                <option value="">All setups</option>
                <option value="stage2_breakout">Stage-2 breakout</option>
                <option value="pullback_at_support">Pullback at support</option>
                <option value="stage2_uptrend">Stage-2 uptrend</option>
                <option value="base_building">Base building</option>
                <option value="downtrend">Downtrend</option>
            </select>
            <input wire:model.live.debounce.300ms="maxPe" type="number" step="0.5" placeholder="Max P/E" class="desk-input w-[96px]" />
            <input wire:model.live.debounce.300ms="minRoce" type="number" step="1" placeholder="Min ROCE" class="desk-input w-[108px]" />
            <input wire:model.live.debounce.300ms="minRsRating" type="number" step="5" placeholder="Min RS" class="desk-input w-[88px]" />
            <label class="flex items-center gap-1.5 text-[13px] cursor-pointer select-none whitespace-nowrap px-1" style="color: var(--ink-secondary);">
                <input type="checkbox" wire:model.live.boolean="hasFundamentalsOnly" class="rounded accent-[#0F5132]">
                ROCE only
            </label>
            <button type="button" wire:click="clearFilters" class="text-[13px] font-medium px-1.5 whitespace-nowrap hover:underline" style="color: var(--ink-secondary);">
                Reset
            </button>
        </div>
    </div>

    {{-- Full-Width Institutional Screener Table --}}
    <div class="desk-panel overflow-hidden">
        <div class="overflow-x-auto">
            <table class="desk-table">
                <thead>
                    <tr>
                        <th class="text-left cursor-pointer" wire:click="sort('rank')">#{{ $this->sortIndicator('rank') }}</th>
                        <th class="text-left cursor-pointer" wire:click="sort('symbol')">Stock{{ $this->sortIndicator('symbol') }}</th>
                        <th class="text-left cursor-pointer" wire:click="sort('sector')">Sector{{ $this->sortIndicator('sector') }}</th>
                        <th class="text-right cursor-pointer" wire:click="sort('final_score')">Score{{ $this->sortIndicator('final_score') }}</th>
                        <th class="text-right cursor-pointer" wire:click="sort('rs_composite_score')">RS vs N500{{ $this->sortIndicator('rs_composite_score') }}</th>
                        <th class="text-left">Setup &amp; catalyst</th>
                        <th class="text-right cursor-pointer" wire:click="sort('rsi_14')">RSI(14){{ $this->sortIndicator('rsi_14') }}</th>
                        <th class="text-right cursor-pointer" wire:click="sort('distance_from_dma_200_pct')">200 DMA{{ $this->sortIndicator('distance_from_dma_200_pct') }}</th>
                        <th class="text-right cursor-pointer" wire:click="sort('current_pe')">P/E{{ $this->sortIndicator('current_pe') }}</th>
                        <th class="text-right cursor-pointer" wire:click="sort('roce')">ROCE{{ $this->sortIndicator('roce') }}</th>
                        <th class="text-right cursor-pointer" wire:click="sort('forensic_score')">Audit /10{{ $this->sortIndicator('forensic_score') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($scores as $score)
                        @php
                            $m = $score->company->latestMetric;
                            $latestCat = $score->company->intel->first();
                        @endphp
                        <tr class="cursor-pointer" onclick="window.location='{{ route('company', $score->company) }}'">
                            <td class="num" style="color: var(--ink-muted);">{{ $score->rank }}</td>
                            <td>
                                <div class="font-medium" style="color: var(--ink-primary);">{{ $score->company->symbol }}</div>
                                @if($score->company->name && $score->company->name !== $score->company->symbol)
                                    <div class="text-[13px] truncate max-w-[200px]" style="color: var(--ink-muted);">{{ $score->company->name }}</div>
                                @endif
                            </td>
                            <td class="text-[13px] max-w-[125px] truncate" style="color: var(--ink-secondary);" title="{{ $score->company->sector }}">
                                {{ $score->company->sector ?: '—' }}
                            </td>
                            <td class="text-right num">
                                <div class="inline-flex items-center gap-2 justify-end">
                                    <div class="w-12 h-1.5 rounded-full overflow-hidden hidden sm:block" style="background-color: var(--bg-subtle);">
                                        <div class="h-full rounded-full" style="width: {{ min(100, max(0, $score->final_score)) }}%; background-color: {{ $score->final_score >= 65 ? 'var(--accent-primary)' : ($score->final_score >= 45 ? 'var(--warning)' : '#9CA3AF') }};"></div>
                                    </div>
                                    <span class="font-medium w-7 text-right">{{ number_format($score->final_score, 0) }}</span>
                                </div>
                            </td>
                            <td class="text-right num">
                                @if($m?->rs_composite_score !== null)
                                    <div class="font-medium" style="color: {{ $m->rs_composite_score >= 0 ? 'var(--positive)' : 'var(--negative)' }};">
                                        {{ $m->rs_composite_score >= 0 ? '+' : '' }}{{ number_format($m->rs_composite_score, 1) }}%
                                    </div>
                                    @if($m->rs_rating !== null)
                                        <div class="text-[13px]" style="color: var(--ink-muted);">RS {{ number_format($m->rs_rating, 0) }}</div>
                                    @endif
                                @else
                                    <span style="color: var(--ink-muted);">—</span>
                                @endif
                            </td>
                            <td>
                                @if($m?->setup_stage && $m->setup_stage !== 'none')
                                    @php
                                        [$fg, $bg] = match($m->setup_stage) {
                                            'stage2_breakout' => ['var(--positive)', 'var(--positive-bg)'],
                                            'pullback_at_support' => ['var(--info)', 'var(--info-bg)'],
                                            'stage2_uptrend' => ['var(--accent-primary)', 'var(--accent-soft)'],
                                            'base_building' => ['var(--warning)', 'var(--warning-bg)'],
                                            default => ['var(--negative)', 'var(--negative-bg)'],
                                        };
                                    @endphp
                                    <span class="inline-block px-2 py-0.5 rounded text-[13px] font-medium" style="color: {{ $fg }}; background-color: {{ $bg }};" title="{{ $m->setup_notes }}">
                                        {{ $m->setupLabel() }}
                                    </span>
                                @else
                                    <span style="color: var(--ink-muted);">—</span>
                                @endif
                                @if($latestCat)
                                    <div class="text-[13px] truncate max-w-[170px] mt-0.5" style="color: var(--ink-secondary);" title="{{ $latestCat->title }}">
                                        {{ $latestCat->title }}
                                    </div>
                                @endif
                            </td>
                            <td class="text-right num">
                                @if($m?->rsi_14 !== null)
                                    <span style="color: {{ $m->rsi_14 >= 70 ? 'var(--warning)' : ($m->rsi_14 <= 32 ? 'var(--positive)' : 'var(--ink-primary)') }};">
                                        {{ number_format($m->rsi_14, 1) }}
                                    </span>
                                @else
                                    <span style="color: var(--ink-muted);">—</span>
                                @endif
                            </td>
                            <td class="text-right num">
                                @if($m?->distance_from_dma_200_pct !== null)
                                    <span style="color: {{ $m->distance_from_dma_200_pct >= 0 ? 'var(--positive)' : 'var(--negative)' }};">
                                        {{ $m->distance_from_dma_200_pct >= 0 ? '+' : '' }}{{ number_format($m->distance_from_dma_200_pct, 1) }}%
                                    </span>
                                @else
                                    <span style="color: var(--ink-muted);">—</span>
                                @endif
                            </td>
                            <td class="text-right num">
                                {{ $m?->current_pe ? number_format($m->current_pe, 1) : '—' }}
                            </td>
                            <td class="text-right num">
                                {{ $m?->roce ? number_format($m->roce, 1).'%' : '—' }}
                            </td>
                            <td class="text-right num">
                                @if($m?->forensic_score !== null)
                                    <span class="font-medium" style="color: {{ $m->forensic_score >= 7.5 ? 'var(--positive)' : ($m->forensic_score >= 5.5 ? 'var(--warning)' : 'var(--negative)') }};">
                                        {{ number_format($m->forensic_score, 1) }}
                                    </span>
                                @else
                                    <span style="color: var(--ink-muted);">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="11" class="py-12 text-center" style="color: var(--ink-muted);">
                                No stocks match the current filters.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div>{{ $scores->links() }}</div>
</div>
