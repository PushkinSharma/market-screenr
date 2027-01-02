<?php

use App\Models\CandidateBrief;
use App\Models\Company;
use App\Models\CompanyMetric;
use App\Models\Family\FamilyMember;
use App\Services\Analysis\CandidateShortlistService;
use App\Services\Analysis\DisciplineGateService;
use App\Services\Family\AlphaLedgerService;
use App\Services\MarketData\BenchmarkSyncService;
use App\Services\MetricCalculator;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('components.layouts.app')] #[Title('Candidate Shortlist')] class extends Component {
    public float $tacticalBudgetInr = 1000000;
    public float $maxRiskPct = 1.0;
    public string $verdictFilter = 'all';
    public bool $excludeHeld = true;
    public bool $actionableOnly = false;
    public bool $passingRulesOnly = false;

    // 1-click "Enter in Alpha Lab" modal state
    public bool $showEntryModal = false;
    public string $entrySymbol = '';
    public string $entryName = '';
    public ?int $entryMemberId = null;
    public float $entryPrice = 0;
    public int $entryQty = 1;
    public ?float $entryStopLoss = null;
    public ?float $entryTarget = null;
    public string $entryThesis = '';
    public string $entryCatalyst = '';
    public string $entryStatus = 'open';
    public string $entryBroker = 'zerodha';
    /** @var array<int, string> */
    public array $entryGateWarnings = [];
    public ?float $entryDisciplinedMax = null;
    public string $flashMessage = '';

    public function mount(): void
    {
        if (config('market_screenr.family.enabled') && Schema::connection('family')->hasTable('family_members')) {
            $this->entryMemberId = FamilyMember::query()->orderBy('id')->value('id');
        }
    }

    public function setVerdict(string $verdict): void
    {
        $this->verdictFilter = $verdict;
    }

    public function refreshCandidatePrices(BenchmarkSyncService $benchmarks, MetricCalculator $calculator): void
    {
        try {
            $benchmarks->sync();
            $benchSeries = $benchmarks->series();
            $symbols = CandidateBrief::query()->where('is_active', true)->pluck('symbol');
            $companies = Company::query()->where('market', 'IN')->whereIn('symbol', $symbols)->get();

            $synced = 0;
            foreach ($companies as $company) {
                $calculator->syncYahooAndCompute($company, $benchSeries);
                $synced++;
            }

            $this->flashMessage = "Refreshed live prices & discipline gates for {$synced} shortlisted candidates.";
        } catch (\Throwable $e) {
            $this->flashMessage = 'Price refresh failed: '.$e->getMessage();
        }
    }

    public function openEntryModal(int $briefId, DisciplineGateService $gates): void
    {
        $brief = CandidateBrief::query()->with('company.latestMetric')->find($briefId);
        if (! $brief) {
            return;
        }

        $m = $brief->company?->latestMetric;
        $livePrice = $m?->current_price !== null
            ? (float) $m->current_price
            : (float) ($brief->buy_zone_high ?? $brief->buy_zone_low ?? 0);
        $stopLoss = $brief->stop_loss ?? ($m?->dma_50 ? round((float) $m->dma_50, 2) : null);

        $gate = $gates->evaluate([
            'live_price' => $livePrice,
            'stop_loss' => $stopLoss,
            'target_price' => $brief->target_price,
            'dma_50' => $m?->dma_50,
            'dma_200' => $m?->dma_200,
            'rsi_14' => $m?->rsi_14,
            'forensic_score' => $m?->forensic_score,
            'verdict' => $brief->verdict,
            'budget_inr' => (float) $this->tacticalBudgetInr,
            'max_risk_pct' => (float) $this->maxRiskPct,
        ]);

        $defaultEntryPrice = round($livePrice, 2);
        $defaultQty = $gate['risk_sized_qty'] ?: ($defaultEntryPrice > 0 ? max(1, (int) floor(100000 / $defaultEntryPrice)) : 1);

        $this->entrySymbol = strtoupper($brief->symbol);
        $this->entryName = $brief->company?->name ?: $brief->symbol;
        $this->entryPrice = $defaultEntryPrice;
        $this->entryQty = $defaultQty;
        $this->entryStopLoss = $stopLoss;
        $this->entryTarget = $brief->target_price;
        $this->entryThesis = $brief->opinion_summary;
        $this->entryCatalyst = $brief->next_event_label ?: mb_substr($brief->why_now, 0, 140);
        $this->entryStatus = 'paper';
        $this->entryGateWarnings = $gate['failed_reasons'];
        $this->entryDisciplinedMax = $gate['disciplined_entry_max'];
        $this->showEntryModal = true;
    }

    public function saveAlphaEntry(AlphaLedgerService $ledger): void
    {
        if (! config('market_screenr.family.enabled') || ! $this->entryMemberId) {
            return;
        }

        $this->validate([
            'entrySymbol' => 'required|string|max:32',
            'entryPrice' => 'required|numeric|min:0.01',
            'entryQty' => 'required|integer|min:1',
        ]);

        $sleeve = ! empty($this->entryGateWarnings) ? 'chased_breakout' : 'stage2_momentum';

        $ledger->createExperiment([
            'family_member_id' => $this->entryMemberId,
            'symbol' => $this->entrySymbol,
            'sleeve' => $sleeve,
            'status' => $this->entryStatus,
            'entry_date' => today()->toDateString(),
            'entry_price' => $this->entryPrice,
            'qty' => $this->entryQty,
            'broker' => $this->entryBroker,
            'thesis' => $this->entryThesis,
            'catalyst' => $this->entryCatalyst,
            'stop_loss_price' => $this->entryStopLoss,
            'trailing_stop_mode' => 'dma_50',
            'target_price' => $this->entryTarget,
        ]);

        $this->showEntryModal = false;
        $this->flashMessage = sprintf(
            'Logged %s (%d shares @ ₹%s) into Alpha Lab as %s.',
            $this->entrySymbol,
            $this->entryQty,
            number_format($this->entryPrice, 1),
            $this->entryStatus === 'open' ? 'a Real Trade' : 'a Paper / What-If Experiment',
        );
    }

    public function with(CandidateShortlistService $shortlist): array
    {
        $members = collect();
        if (config('market_screenr.family.enabled') && Schema::connection('family')->hasTable('family_members')) {
            $members = FamilyMember::query()->orderBy('id')->get();
        }

        $candIds = CandidateBrief::query()->where('is_active', true)->pluck('company_id')->filter()->all();
        $lastSyncedAt = ! empty($candIds)
            ? CompanyMetric::query()->whereIn('company_id', $candIds)->max('updated_at')
            : null;

        return [
            'data' => $shortlist->snapshot(
                tacticalBudgetInr: (float) $this->tacticalBudgetInr,
                excludeHeld: $this->excludeHeld,
                verdictFilter: $this->verdictFilter,
                actionableOnly: $this->actionableOnly,
                maxRiskPct: (float) $this->maxRiskPct,
                passingRulesOnly: $this->passingRulesOnly,
            ),
            'familyEnabled' => (bool) config('market_screenr.family.enabled'),
            'members' => $members,
            'lastSyncedLabel' => $lastSyncedAt
                ? \Carbon\Carbon::parse($lastSyncedAt)->timezone('Asia/Kolkata')->format('M j, g:i A').' IST'
                : null,
        ];
    }
}; ?>

<div class="space-y-6">
    {{-- Page Header & Fixed-Risk Budget Controls --}}
    <div class="flex flex-col xl:flex-row xl:items-end justify-between gap-4">
        <div class="space-y-1 min-w-0">
            <h1>Candidate Shortlist</h1>
            <p class="text-[14px]" style="color: var(--ink-secondary);">
                Bucket B (2027 Momentum Sleeve): plain-English business opinions gated by anti-chase, 2.5:1 R:R, and fixed-risk sizing.
            </p>
        </div>

        <div class="flex flex-wrap sm:flex-nowrap items-center gap-2.5 shrink-0">
            <label class="flex items-center gap-2 px-3 h-9 rounded-lg border bg-white" style="border-color: var(--border-subtle);">
                <span class="text-[13px] whitespace-nowrap" style="color: var(--ink-secondary);">Budget</span>
                <span class="text-[13px] font-medium" style="color: var(--ink-muted);">₹</span>
                <input
                    type="number"
                    step="50000"
                    min="50000"
                    wire:model.live.debounce.300ms="tacticalBudgetInr"
                    class="w-24 text-[14px] font-medium num bg-transparent outline-none text-right"
                    style="color: var(--ink-primary);"
                    aria-label="Momentum Budget in INR"
                />
            </label>

            <label class="flex items-center gap-2 px-3 h-9 rounded-lg border bg-white" style="border-color: var(--border-subtle);" title="Maximum % of momentum budget allowed to be lost if stop-loss hits">
                <span class="text-[13px] whitespace-nowrap" style="color: var(--ink-secondary);">Max risk / trade</span>
                <select wire:model.live="maxRiskPct" class="text-[14px] font-medium num bg-transparent outline-none cursor-pointer" style="color: var(--ink-primary);">
                    <option value="0.5">0.5%</option>
                    <option value="1">1.0%</option>
                    <option value="1.5">1.5%</option>
                    <option value="2">2.0%</option>
                </select>
            </label>

            <button
                type="button"
                wire:click="refreshCandidatePrices"
                wire:loading.attr="disabled"
                wire:target="refreshCandidatePrices"
                class="desk-btn-primary whitespace-nowrap"
            >
                <span wire:loading.remove wire:target="refreshCandidatePrices">Refresh prices</span>
                <span wire:loading wire:target="refreshCandidatePrices">Refreshing…</span>
            </button>
        </div>
    </div>
    @if($lastSyncedLabel)
        <div class="-mt-4 text-[12px] num" style="color: var(--ink-muted);">
            Candidate prices last synced: {{ $lastSyncedLabel }}
        </div>
    @endif

    @if($flashMessage !== '')
        <div class="px-4 py-3 rounded-lg border flex items-center justify-between gap-3 text-[14px]" style="background-color: var(--positive-bg); border-color: #B7E4CE; color: var(--positive);">
            <span>{{ $flashMessage }}</span>
            <div class="flex items-center gap-3">
                <a href="{{ route('family.alpha-lab') }}" class="underline font-medium">Open Alpha Lab</a>
                <button type="button" wire:click="$set('flashMessage', '')" class="text-[13px] opacity-75 hover:opacity-100 cursor-pointer">Dismiss</button>
            </div>
        </div>
    @endif

    {{-- Calm 4-Metric Summary Strip --}}
    <section class="desk-panel grid grid-cols-2 lg:grid-cols-4 desk-divide-lg-x">
        <div class="p-4 sm:p-5">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Pass All 5 Rules Today</div>
            <div class="mt-1 text-[26px] font-medium num leading-tight" style="color: var(--positive);">
                {{ $data['counts']['passes_rules'] }}
            </div>
            <div class="mt-1 text-[13px]" style="color: var(--ink-muted);">
                {{ $data['counts']['actionable_now'] }} ready inside buy zone
            </div>
        </div>

        <div class="p-4 sm:p-5">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Wait for Pullback</div>
            <div class="mt-1 text-[26px] font-medium num leading-tight" style="color: var(--warning);">
                {{ max(0, ($data['counts']['enter'] + $data['counts']['buy_on_dip']) - $data['counts']['actionable_now']) }}
            </div>
            <div class="mt-1 text-[13px]" style="color: var(--ink-muted);">
                Good business · anti-chase gated
            </div>
        </div>

        <div class="p-4 sm:p-5">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Max Risk Per Trade</div>
            <div class="mt-1 text-[26px] font-medium num leading-tight" style="color: var(--ink-primary);">
                ₹{{ number_format($data['max_loss_per_trade_inr'], 0) }}
            </div>
            <div class="mt-1 text-[13px] num" style="color: var(--ink-muted);">
                {{ number_format($data['max_risk_pct'], 1) }}% of ₹{{ number_format($data['budget_inr'] / 100000, 1) }} L · 15% pos cap
            </div>
        </div>

        <div class="p-4 sm:p-5">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Market Weather</div>
            <div class="mt-1 text-[17px] font-medium leading-snug" style="color: var(--ink-primary);">
                {{ $data['breadth']['regime'] }}
            </div>
            <div class="mt-1 text-[13px] num" style="color: var(--ink-muted);">
                {{ number_format($data['breadth']['pct_above_50dma'], 0) }}% of NSE leaders trending up
            </div>
        </div>
    </section>

    {{-- Filter Bar --}}
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div class="segmented overflow-x-auto max-w-full">
            <button type="button" wire:click="setVerdict('all')" class="segmented-item {{ $verdictFilter === 'all' ? 'is-active' : '' }}">
                All ({{ $data['counts']['all'] }})
            </button>
            <button type="button" wire:click="setVerdict('enter')" class="segmented-item {{ $verdictFilter === 'enter' ? 'is-active' : '' }}">
                Enter Now ({{ $data['counts']['enter'] }})
            </button>
            <button type="button" wire:click="setVerdict('buy_on_dip')" class="segmented-item {{ $verdictFilter === 'buy_on_dip' ? 'is-active' : '' }}">
                Buy on Dip ({{ $data['counts']['buy_on_dip'] }})
            </button>
            <button type="button" wire:click="setVerdict('watch')" class="segmented-item {{ $verdictFilter === 'watch' ? 'is-active' : '' }}">
                Watch ({{ $data['counts']['watch'] }})
            </button>
            <button type="button" wire:click="setVerdict('avoid')" class="segmented-item {{ $verdictFilter === 'avoid' ? 'is-active' : '' }}">
                Pass ({{ $data['counts']['avoid'] }})
            </button>
        </div>

        <div class="flex flex-wrap items-center gap-4 text-[13px]" style="color: var(--ink-secondary);">
            <label class="inline-flex items-center gap-2 cursor-pointer">
                <input type="checkbox" wire:model.live="passingRulesOnly" class="rounded accent-[#0F5132]" />
                <span>Passes all 5 rules</span>
            </label>
            <label class="inline-flex items-center gap-2 cursor-pointer">
                <input type="checkbox" wire:model.live="actionableOnly" class="rounded accent-[#0F5132]" />
                <span>Ready now only</span>
            </label>
            <label class="inline-flex items-center gap-2 cursor-pointer">
                <input type="checkbox" wire:model.live="excludeHeld" class="rounded accent-[#0F5132]" />
                <span>Hide already held</span>
            </label>
        </div>
    </div>

    {{-- Plain-English Candidate Cards --}}
    @if($data['items']->isEmpty())
        <div class="desk-panel p-8 text-center space-y-2">
            <h2>No candidates match this filter</h2>
            <p class="text-[14px] max-w-lg mx-auto" style="color: var(--ink-secondary);">
                That is discipline working as intended — never force entries when stocks are extended or below 2.5:1 R:R. Uncheck a filter above to see upcoming limit-order dip levels.
            </p>
        </div>
    @else
        <div class="space-y-5">
            @foreach($data['items'] as $c)
                @php
                    $verdictStyle = match ($c['verdict']) {
                        'enter' => ['bg' => 'var(--positive-bg)', 'fg' => 'var(--positive)', 'bar' => 'var(--positive)'],
                        'buy_on_dip' => ['bg' => 'var(--warning-bg)', 'fg' => 'var(--warning)', 'bar' => 'var(--warning)'],
                        'avoid' => ['bg' => 'var(--negative-bg)', 'fg' => 'var(--negative)', 'bar' => 'var(--negative)'],
                        default => ['bg' => 'var(--bg-subtle)', 'fg' => 'var(--ink-secondary)', 'bar' => 'var(--border-strong)'],
                    };

                    $zoneColor = match ($c['zone_status']) {
                        'in_zone' => 'var(--positive)',
                        'below_stop', 'blocked', 'avoid' => 'var(--negative)',
                        default => 'var(--warning)',
                    };
                @endphp

                <article
                    id="cand-{{ $c['symbol'] }}"
                    class="desk-panel overflow-hidden"
                    x-data="{ showNumbers: false }"
                >
                    {{-- Card Header --}}
                    <div class="p-5 sm:p-6 flex flex-col md:flex-row md:items-start justify-between gap-4 border-b" style="border-color: var(--border-subtle);">
                        <div class="space-y-1 min-w-0">
                            <div class="flex flex-wrap items-center gap-2.5">
                                <h2 class="text-[19px] font-medium tracking-tight" style="color: var(--ink-primary);">
                                    {{ $c['name'] }}
                                </h2>
                                <span class="text-[13px] font-medium px-2 py-0.5 rounded" style="background-color: var(--bg-subtle); color: var(--ink-secondary);">
                                    {{ $c['symbol'] }}
                                </span>
                                @if($c['in_alpha_lab'])
                                    <span class="text-[13px] font-medium px-2 py-0.5 rounded" style="background-color: var(--info-bg); color: var(--info);">
                                        In Alpha Lab
                                    </span>
                                @elseif($c['is_held'])
                                    <span class="text-[13px] font-medium px-2 py-0.5 rounded" style="background-color: var(--bg-subtle); color: var(--ink-secondary);">
                                        Held in Family
                                    </span>
                                @endif
                            </div>
                            <p class="text-[13px]" style="color: var(--ink-secondary);">
                                {{ $c['sector'] }}
                                @if($c['sector_story'])
                                    <span class="mx-1.5" style="color: var(--border-strong);">·</span>
                                    <span>{{ $c['sector_story'] }}</span>
                                @endif
                            </p>
                        </div>

                        <div class="flex flex-wrap items-center gap-4 shrink-0">
                            <div class="text-left md:text-right">
                                <div class="text-[20px] font-medium num leading-tight" style="color: var(--ink-primary);">
                                    {{ $c['live_price'] !== null ? '₹'.number_format($c['live_price'], 1) : '—' }}
                                </div>
                                <div class="text-[13px] font-medium" style="color: {{ $zoneColor }};">
                                    {{ $c['zone_label'] }}
                                </div>
                            </div>

                            <div class="flex flex-col items-start md:items-end gap-1">
                                <span
                                    class="px-3 py-1 rounded-md text-[13px] font-medium"
                                    style="background-color: {{ $verdictStyle['bg'] }}; color: {{ $verdictStyle['fg'] }};"
                                >
                                    {{ $c['verdict_label'] }}
                                </span>
                                <span class="text-[12px]" style="color: var(--ink-muted);">
                                    {{ ucfirst($c['conviction']) }} conviction · {{ $c['reviewed_at'] }}
                                </span>
                            </div>
                        </div>
                    </div>

                    {{-- Bottom-Line Plain-English Opinion --}}
                    <div class="px-5 sm:px-6 py-3.5 border-b flex items-start gap-3" style="background-color: #FAFBF9; border-color: var(--border-subtle); border-left: 3px solid {{ $verdictStyle['bar'] }};">
                        <div class="text-[15px] leading-relaxed" style="color: var(--ink-primary);">
                            <span class="font-medium" style="color: {{ $verdictStyle['fg'] }};">Bottom line:</span>
                            {{ $c['opinion_summary'] }}
                        </div>
                    </div>

                    {{-- 3-Column Plain-English Business & Operations Breakdown --}}
                    <div class="grid grid-cols-1 lg:grid-cols-3 desk-divide-lg-x border-b" style="border-color: var(--border-subtle);">
                        <div class="p-5 sm:p-6 space-y-1.5">
                            <div class="text-[13px] font-medium" style="color: var(--ink-secondary);">What the business does</div>
                            <p class="text-[14px] leading-relaxed" style="color: var(--ink-primary);">
                                {{ $c['business_summary'] }}
                            </p>
                        </div>

                        <div class="p-5 sm:p-6 space-y-1.5">
                            <div class="text-[13px] font-medium" style="color: var(--positive);">Why right now (2027 catalyst)</div>
                            <p class="text-[14px] leading-relaxed" style="color: var(--ink-primary);">
                                {{ $c['why_now'] }}
                            </p>
                        </div>

                        <div class="p-5 sm:p-6 space-y-1.5">
                            <div class="text-[13px] font-medium" style="color: var(--negative);">What could go wrong</div>
                            <p class="text-[14px] leading-relaxed" style="color: var(--ink-primary);">
                                {{ $c['key_risk'] }}
                            </p>
                        </div>
                    </div>

                    {{-- 5-Point Discipline Rulebook Gate Strip --}}
                    <div class="px-5 sm:px-6 py-3 border-b flex flex-col lg:flex-row lg:items-center justify-between gap-2.5 text-[12px]" style="background-color: #FAFBF9; border-color: var(--border-subtle);">
                        <div class="flex flex-wrap items-center gap-x-4 gap-y-1.5">
                            <span class="font-medium" style="color: var(--ink-secondary);">Rulebook ({{ $c['gate']['passed_count'] }}/{{ $c['gate']['total_checks'] }}):</span>
                            @foreach($c['gate']['checks'] as $chk)
                                <span class="inline-flex items-center gap-1 num" style="color: {{ $chk['pass'] ? 'var(--positive)' : 'var(--negative)' }};" title="{{ $chk['detail'] }}">
                                    <span>{{ $chk['pass'] ? '✓' : '✕' }}</span>
                                    <span class="font-medium">{{ $chk['label'] }}</span>
                                    <span style="color: var(--ink-muted);">({{ $chk['detail'] }})</span>
                                </span>
                            @endforeach
                        </div>

                        @if(! $c['passes_all_gates'] && $c['verdict'] !== 'avoid' && $c['disciplined_entry_max'] && $c['live_price'] && $c['disciplined_entry_max'] < $c['live_price'])
                            <div class="font-medium num shrink-0" style="color: var(--warning);">
                                Disciplined limit entry: ≤ ₹{{ number_format($c['disciplined_entry_max'], 0) }}
                            </div>
                        @endif
                    </div>

                    {{-- Concrete Execution & Fixed-Risk Sizing Strip --}}
                    <div class="px-5 sm:px-6 py-4 flex flex-col xl:flex-row xl:items-center justify-between gap-4" style="background-color: var(--bg-surface);">
                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 sm:gap-6 flex-1">
                            <div>
                                <div class="text-[12px]" style="color: var(--ink-muted);">Risk-sized investment</div>
                                @if($c['verdict'] === 'avoid')
                                    <div class="mt-0.5 text-[15px] font-medium" style="color: var(--ink-secondary);">₹0 (Pass)</div>
                                @elseif($c['suggested_amount_inr'])
                                    <div class="mt-0.5 text-[15px] font-medium num" style="color: var(--ink-primary);">
                                        ₹{{ number_format($c['suggested_amount_inr'], 0) }}
                                    </div>
                                    <div class="text-[12px] num whitespace-nowrap" style="color: var(--ink-secondary);">
                                        {{ $c['suggested_allocation_pct'] ? number_format($c['suggested_allocation_pct'], 0).'%' : '' }}{{ $c['suggested_qty'] ? ' · '.$c['suggested_qty'].' shares' : '' }}
                                    </div>
                                @else
                                    <div class="mt-0.5 text-[15px]" style="color: var(--ink-secondary);">Wait for setup</div>
                                @endif
                            </div>

                            <div>
                                <div class="text-[12px]" style="color: var(--ink-muted);">Risk : Reward</div>
                                <div class="mt-0.5 text-[15px] font-medium num" style="color: {{ ($c['rr_ratio'] ?? 0) >= 2.5 ? 'var(--positive)' : (($c['rr_ratio'] ?? 0) >= 1.8 ? 'var(--warning)' : 'var(--negative)') }};">
                                    {{ $c['rr_ratio'] !== null ? number_format($c['rr_ratio'], 1).' : 1' : '—' }}
                                </div>
                                <div class="text-[12px] num whitespace-nowrap" style="color: var(--ink-secondary);">
                                    @if($c['target_price'])
                                        Target ₹{{ number_format($c['target_price'], 0) }}{{ $c['upside_pct'] ? ' (+'.number_format($c['upside_pct'], 0).'%)' : '' }}
                                    @else
                                        {{ $c['horizon'] }}
                                    @endif
                                </div>
                            </div>

                            <div>
                                <div class="text-[12px]" style="color: var(--ink-muted);">Exit / stop-loss</div>
                                <div class="mt-0.5 text-[15px] font-medium num" style="color: var(--negative);">
                                    {{ $c['stop_loss'] ? '₹'.number_format($c['stop_loss'], 0) : '—' }}
                                </div>
                                <div class="text-[12px] num whitespace-nowrap" style="color: var(--ink-secondary);">
                                    @if($c['downside_risk_pct'] !== null)
                                        -{{ number_format($c['downside_risk_pct'], 1) }}%{{ $c['rupee_at_risk'] ? ' · ₹'.number_format($c['rupee_at_risk']).' risk' : '' }}
                                    @else
                                        50-day trend stop
                                    @endif
                                </div>
                            </div>

                            <div>
                                <div class="text-[12px]" style="color: var(--ink-muted);">Next event to watch</div>
                                <div class="mt-0.5 text-[14px] font-medium" style="color: var(--ink-primary);">
                                    {{ $c['next_event_date'] ?: 'No date set' }}
                                </div>
                                <div class="text-[12px] truncate" style="color: var(--ink-secondary);" title="{{ $c['next_event_label'] }}">
                                    {{ $c['next_event_label'] ?: 'Watch quarterly results' }}
                                </div>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center gap-2.5 shrink-0">
                            <button
                                type="button"
                                x-on:click="showNumbers = !showNumbers"
                                class="desk-btn-secondary"
                            >
                                <span x-text="showNumbers ? 'Hide numbers' : 'Key numbers'"></span>
                            </button>

                            @if($c['company_id'])
                                <a href="{{ route('company', $c['company_id']) }}" class="desk-btn-secondary">
                                    Deep dive
                                </a>
                            @endif

                            @if($familyEnabled && $c['verdict'] !== 'avoid' && ! $c['in_alpha_lab'])
                                <button
                                    type="button"
                                    wire:click="openEntryModal({{ $c['id'] }})"
                                    class="{{ $c['is_actionable_now'] ? 'desk-btn-primary' : 'desk-btn-secondary' }}"
                                >
                                    {{ $c['is_actionable_now'] ? 'Log in Alpha Lab' : 'Paper Test (What-If)' }}
                                </button>
                            @endif
                        </div>
                    </div>

                    {{-- Collapsible Jargon-Free Key Numbers Drawer (Hidden by default) --}}
                    <div
                        x-show="showNumbers"
                        x-cloak
                        class="px-5 sm:px-6 py-3.5 border-t grid grid-cols-2 sm:grid-cols-6 gap-4 text-[13px]"
                        style="background-color: #FAFBF9; border-color: var(--border-subtle);"
                    >
                        <div>
                            <div style="color: var(--ink-muted);">P/E ratio</div>
                            <div class="font-medium num mt-0.5">{{ $c['metrics']['pe'] !== null ? number_format($c['metrics']['pe'], 1).'x' : '—' }}</div>
                        </div>
                        <div>
                            <div style="color: var(--ink-muted);">Capital return (ROCE)</div>
                            <div class="font-medium num mt-0.5">{{ $c['metrics']['roce'] !== null ? number_format($c['metrics']['roce'], 1).'%' : '—' }}</div>
                        </div>
                        <div>
                            <div style="color: var(--ink-muted);">Cash-flow audit</div>
                            <div class="font-medium num mt-0.5">{{ $c['metrics']['forensic_score'] !== null ? number_format($c['metrics']['forensic_score'], 1).' / 10' : 'Pending' }}</div>
                        </div>
                        <div>
                            <div style="color: var(--ink-muted);">50-day average</div>
                            <div class="font-medium num mt-0.5">{{ $c['metrics']['dma_50'] !== null ? '₹'.number_format($c['metrics']['dma_50'], 0) : '—' }}</div>
                        </div>
                        <div>
                            <div style="color: var(--ink-muted);">200-day average</div>
                            <div class="font-medium num mt-0.5">{{ $c['metrics']['dma_200'] !== null ? '₹'.number_format($c['metrics']['dma_200'], 0) : '—' }}</div>
                        </div>
                        <div>
                            <div style="color: var(--ink-muted);">Chart pattern</div>
                            <div class="font-medium mt-0.5">{{ $c['metrics']['setup_label'] }}</div>
                        </div>
                    </div>
                </article>
            @endforeach
        </div>
    @endif

    {{-- Other Quant Leads Waiting for Antigravity Plain-English Review --}}
    @if($data['unreviewed_leads']->isNotEmpty())
        <section class="desk-panel overflow-hidden">
            <div class="px-5 py-4 border-b flex flex-col sm:flex-row sm:items-center justify-between gap-2" style="border-color: var(--border-subtle);">
                <div>
                    <h2>Next on deck from the scanner</h2>
                    <p class="text-[13px] mt-0.5" style="color: var(--ink-secondary);">
                        Strong uptrending stocks not yet reviewed into plain-English cards. Ask Antigravity to review any of these anytime.
                    </p>
                </div>
                <a href="{{ route('momentum') }}" class="text-[13px] font-medium hover:underline" style="color: var(--accent-primary);">
                    Open full scanner
                </a>
            </div>
            <div class="overflow-x-auto">
                <table class="desk-table">
                    <thead>
                        <tr>
                            <th class="text-left">Stock</th>
                            <th class="text-left">Sector</th>
                            <th class="text-right">Price</th>
                            <th class="text-left">Trend</th>
                            <th class="text-right">Cash-Flow Audit</th>
                            <th class="text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($data['unreviewed_leads'] as $lead)
                            <tr>
                                <td>
                                    <a href="{{ route('company', $lead['id']) }}" class="font-medium hover:underline" style="color: var(--ink-primary);">
                                        {{ $lead['symbol'] }}
                                    </a>
                                    @if($lead['name'] !== $lead['symbol'])
                                        <span class="ml-1.5 text-[13px]" style="color: var(--ink-secondary);">{{ $lead['name'] }}</span>
                                    @endif
                                </td>
                                <td style="color: var(--ink-secondary);">{{ $lead['sector'] }}</td>
                                <td class="text-right num font-medium">₹{{ number_format((float) $lead['price'], 1) }}</td>
                                <td style="color: var(--ink-secondary);">{{ $lead['setup_label'] }}</td>
                                <td class="text-right num">
                                    {{ $lead['forensic_score'] !== null ? number_format((float) $lead['forensic_score'], 1).'/10' : 'Pending' }}
                                </td>
                                <td class="text-right">
                                    <a href="{{ route('company', $lead['id']) }}" class="text-[13px] font-medium hover:underline" style="color: var(--accent-primary);">
                                        Inspect
                                    </a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    {{-- 1-Click Log Entry into Alpha Lab Modal (With Pre-Trade Rulebook Guard) --}}
    @if($showEntryModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/35 backdrop-blur-[2px]">
            <div class="w-full max-w-lg desk-panel shadow-2xl overflow-hidden">
                <div class="px-5 py-4 border-b flex items-center justify-between" style="border-color: var(--border-subtle);">
                    <div>
                        <h2>Log {{ $entrySymbol }} in Alpha Lab</h2>
                        <p class="text-[13px]" style="color: var(--ink-secondary);">{{ $entryName }}</p>
                    </div>
                    <button type="button" wire:click="$set('showEntryModal', false)" class="text-xl px-2 cursor-pointer" style="color: var(--ink-muted);">×</button>
                </div>

                <form wire:submit="saveAlphaEntry" class="p-5 space-y-4">
                    @if(! empty($entryGateWarnings))
                        <div class="px-3.5 py-3 rounded-lg text-[13px] space-y-1" style="background-color: var(--warning-bg); color: var(--warning);">
                            <div class="font-medium">Anti-Chase / R:R Guard Active</div>
                            <div>{{ implode(' · ', $entryGateWarnings) }}</div>
                            <div>Pre-set as a <strong>Paper Trade (What-If)</strong> tagged as <em>Chased Breakout</em> so you can test what would happen without risking real money.</div>
                        </div>
                    @else
                        <div class="px-3.5 py-2.5 rounded-lg text-[13px] font-medium" style="background-color: var(--positive-bg); color: var(--positive);">
                            ✓ Passes all 5 momentum discipline rules at current price.
                        </div>
                    @endif

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block text-[13px] mb-1" style="color: var(--ink-secondary);">Account / PAN</label>
                            <select wire:model="entryMemberId" class="desk-input w-full">
                                @foreach($members as $m)
                                    <option value="{{ $m->id }}">{{ $m->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block text-[13px] mb-1" style="color: var(--ink-secondary);">Mode</label>
                            <select wire:model="entryStatus" class="desk-input w-full">
                                <option value="paper">Paper Trade (What-If — no real money)</option>
                                <option value="open">Real Trade (Actually bought)</option>
                            </select>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block text-[13px] mb-1" style="color: var(--ink-secondary);">Entry price (₹)</label>
                            <input type="number" step="0.05" wire:model.live="entryPrice" class="desk-input w-full num" />
                        </div>
                        <div>
                            <label class="block text-[13px] mb-1" style="color: var(--ink-secondary);">Shares</label>
                            <input type="number" min="1" wire:model.live="entryQty" class="desk-input w-full num" />
                        </div>
                        <div>
                            <label class="block text-[13px] mb-1" style="color: var(--ink-secondary);">Stop-loss (₹)</label>
                            <input type="number" step="0.05" wire:model.live="entryStopLoss" class="desk-input w-full num" />
                        </div>
                    </div>

                    @php
                        $modalInvested = (float) $entryPrice * (int) $entryQty;
                        $modalRisk = ($entryStopLoss && $entryPrice > $entryStopLoss)
                            ? ((float) $entryPrice - (float) $entryStopLoss) * (int) $entryQty
                            : 0;
                    @endphp
                    <div class="px-3.5 py-2.5 rounded-lg text-[13px] flex items-center justify-between num" style="background-color: var(--bg-subtle); color: var(--ink-primary);">
                        <span>Investment: <strong class="font-medium">₹{{ number_format($modalInvested, 0) }}</strong></span>
                        <span>Max risk @ stop: <strong class="font-medium" style="color: var(--negative);">₹{{ number_format($modalRisk, 0) }}</strong></span>
                    </div>

                    <div>
                        <label class="block text-[13px] mb-1" style="color: var(--ink-secondary);">Why you are entering (plain English)</label>
                        <textarea rows="2" wire:model="entryThesis" class="desk-textarea w-full"></textarea>
                    </div>

                    <div class="flex items-center justify-end gap-2.5 pt-2">
                        <button type="button" wire:click="$set('showEntryModal', false)" class="desk-btn-secondary">Cancel</button>
                        <button type="submit" class="desk-btn-primary">Save to Alpha Lab</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
