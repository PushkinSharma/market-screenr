<?php

use App\Models\CandidateBrief;
use App\Models\Family\FamilyMember;
use App\Services\Analysis\CandidateShortlistService;
use App\Services\Family\AlphaLedgerService;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('components.layouts.app')] #[Title('Candidate Shortlist')] class extends Component {
    public float $tacticalBudgetInr = 1000000;
    public string $verdictFilter = 'all';
    public bool $excludeHeld = true;
    public bool $actionableOnly = false;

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

    public function openEntryModal(int $briefId): void
    {
        $brief = CandidateBrief::query()->with('company.latestMetric')->find($briefId);
        if (! $brief) {
            return;
        }

        $livePrice = $brief->company?->latestMetric?->current_price !== null
            ? (float) $brief->company->latestMetric->current_price
            : (float) ($brief->buy_zone_high ?? $brief->buy_zone_low ?? 0);

        $budget = max(50000.0, (float) $this->tacticalBudgetInr);
        $suggestedAmt = $brief->suggested_amount_inr
            ?? ($brief->suggested_allocation_pct ? round(($budget * ($brief->suggested_allocation_pct / 100.0)) / 1000.0) * 1000.0 : 100000.0);

        $this->entrySymbol = strtoupper($brief->symbol);
        $this->entryName = $brief->company?->name ?: $brief->symbol;
        $this->entryPrice = round($livePrice, 2);
        $this->entryQty = $livePrice > 0 ? max(1, (int) floor($suggestedAmt / $livePrice)) : 1;
        $this->entryStopLoss = $brief->stop_loss ?? ($brief->company?->latestMetric?->dma_50 ? round((float) $brief->company->latestMetric->dma_50, 2) : null);
        $this->entryTarget = $brief->target_price;
        $this->entryThesis = $brief->opinion_summary;
        $this->entryCatalyst = $brief->next_event_label ?: mb_substr($brief->why_now, 0, 140);
        $this->entryStatus = $brief->verdict === 'enter' ? 'open' : 'watchlist';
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

        $ledger->createExperiment([
            'family_member_id' => $this->entryMemberId,
            'symbol' => $this->entrySymbol,
            'sleeve' => 'momentum_2027',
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
            'Added %s (%d shares @ ₹%s) to Alpha Lab as %s.',
            $this->entrySymbol,
            $this->entryQty,
            number_format($this->entryPrice, 1),
            $this->entryStatus === 'open' ? 'an Open Position' : 'Watchlist',
        );
    }

    public function with(CandidateShortlistService $shortlist): array
    {
        $members = collect();
        if (config('market_screenr.family.enabled') && Schema::connection('family')->hasTable('family_members')) {
            $members = FamilyMember::query()->orderBy('id')->get();
        }

        return [
            'data' => $shortlist->snapshot(
                tacticalBudgetInr: (float) $this->tacticalBudgetInr,
                excludeHeld: $this->excludeHeld,
                verdictFilter: $this->verdictFilter,
                actionableOnly: $this->actionableOnly,
            ),
            'familyEnabled' => (bool) config('market_screenr.family.enabled'),
            'members' => $members,
        ];
    }
}; ?>

<div class="space-y-6">
    {{-- Page Header & Tactical Budget Control --}}
    <div class="flex flex-col lg:flex-row lg:items-end justify-between gap-4">
        <div class="space-y-1 min-w-0">
            <h1>Candidate Shortlist</h1>
            <p class="text-[14px]" style="color: var(--ink-secondary);">
                Plain-English business opinions, enter-or-pass verdicts, and exact rupee sizing powered by Antigravity.
            </p>
        </div>

        <div class="flex flex-wrap sm:flex-nowrap items-center gap-2.5 shrink-0">
            <label class="flex items-center gap-2 px-3 h-9 rounded-lg border bg-white" style="border-color: var(--border-subtle);">
                <span class="text-[13px] whitespace-nowrap" style="color: var(--ink-secondary);">2027 Budget</span>
                <span class="text-[13px] font-medium" style="color: var(--ink-muted);">₹</span>
                <input
                    type="number"
                    step="50000"
                    min="50000"
                    wire:model.live.debounce.300ms="tacticalBudgetInr"
                    class="w-24 text-[14px] font-medium num bg-transparent outline-none text-right"
                    style="color: var(--ink-primary);"
                    aria-label="2027 Momentum Budget in INR"
                />
            </label>
            <a href="{{ route('alerts') }}" class="desk-btn-secondary whitespace-nowrap">
                Next 14 Days
            </a>
        </div>
    </div>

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
            <div class="text-[13px]" style="color: var(--ink-secondary);">Ready to Enter Now</div>
            <div class="mt-1 text-[26px] font-medium num leading-tight" style="color: var(--positive);">
                {{ $data['counts']['enter'] }}
            </div>
            <div class="mt-1 text-[13px]" style="color: var(--ink-muted);">
                {{ $data['counts']['actionable_now'] }} inside buy zone today
            </div>
        </div>

        <div class="p-4 sm:p-5">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Buy on Dip</div>
            <div class="mt-1 text-[26px] font-medium num leading-tight" style="color: var(--warning);">
                {{ $data['counts']['buy_on_dip'] }}
            </div>
            <div class="mt-1 text-[13px]" style="color: var(--ink-muted);">
                Good business, wait for pullback
            </div>
        </div>

        <div class="p-4 sm:p-5">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Planned Allocation</div>
            <div class="mt-1 text-[26px] font-medium num leading-tight" style="color: var(--ink-primary);">
                ₹{{ number_format($data['planned_deployment_inr'] / 100000, 2) }} L
            </div>
            <div class="mt-1 text-[13px]" style="color: var(--ink-muted);">
                of ₹{{ number_format($data['budget_inr'] / 100000, 1) }} L tactical budget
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
                <input type="checkbox" wire:model.live="actionableOnly" class="rounded accent-[#0F5132]" />
                <span>In buy zone only</span>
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
                Switch filters above, or ask Antigravity to research fresh stocks from the Momentum Scanner and save plain-English dossiers via <code class="px-1.5 py-0.5 rounded text-[13px]" style="background-color: var(--bg-subtle);">php artisan agy:save-candidate</code>.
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
                        'near_zone' => 'var(--info)',
                        'below_stop', 'avoid' => 'var(--negative)',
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

                    {{-- Concrete Execution & Sizing Strip --}}
                    <div class="px-5 sm:px-6 py-4 flex flex-col xl:flex-row xl:items-center justify-between gap-4" style="background-color: var(--bg-surface);">
                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 sm:gap-6 flex-1">
                            <div>
                                <div class="text-[12px]" style="color: var(--ink-muted);">How much to invest</div>
                                @if($c['verdict'] === 'avoid')
                                    <div class="mt-0.5 text-[15px] font-medium" style="color: var(--ink-secondary);">₹0 (Pass)</div>
                                @elseif($c['suggested_amount_inr'])
                                    <div class="mt-0.5 text-[15px] font-medium num" style="color: var(--ink-primary);">
                                        ₹{{ number_format($c['suggested_amount_inr'], 0) }}
                                    </div>
                                    <div class="text-[12px] num whitespace-nowrap" style="color: var(--ink-secondary);">
                                        {{ $c['suggested_allocation_pct'] ? number_format($c['suggested_allocation_pct'], 0).'%' : '' }}{{ $c['suggested_qty'] ? ' · ~'.$c['suggested_qty'].' shares' : '' }}
                                    </div>
                                @else
                                    <div class="mt-0.5 text-[15px]" style="color: var(--ink-secondary);">Watch only</div>
                                @endif
                            </div>

                            <div>
                                <div class="text-[12px]" style="color: var(--ink-muted);">Ideal buy zone</div>
                                <div class="mt-0.5 text-[15px] font-medium num" style="color: var(--ink-primary);">
                                    @if($c['buy_zone_low'] && $c['buy_zone_high'])
                                        ₹{{ number_format($c['buy_zone_low'], 0) }} – ₹{{ number_format($c['buy_zone_high'], 0) }}
                                    @else
                                        —
                                    @endif
                                </div>
                                <div class="text-[12px]" style="color: var(--ink-secondary);">{{ $c['horizon'] }}</div>
                            </div>

                            <div>
                                <div class="text-[12px]" style="color: var(--ink-muted);">Exit / stop-loss</div>
                                <div class="mt-0.5 text-[15px] font-medium num" style="color: var(--negative);">
                                    {{ $c['stop_loss'] ? '₹'.number_format($c['stop_loss'], 0) : '—' }}
                                </div>
                                <div class="text-[12px] num" style="color: var(--ink-secondary);">
                                    @if($c['downside_risk_pct'] !== null)
                                        -{{ number_format($c['downside_risk_pct'], 1) }}% max risk{{ $c['rupee_at_risk'] ? ' (₹'.number_format($c['rupee_at_risk']).')' : '' }}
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
                                    class="desk-btn-primary"
                                >
                                    Enter in Alpha Lab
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
                            <div style="color: var(--ink-muted);">Market strength rank</div>
                            <div class="font-medium num mt-0.5">{{ $c['metrics']['rs_rating'] !== null ? 'Top '.max(1, 100 - (int) $c['metrics']['rs_rating']).'%' : '—' }}</div>
                        </div>
                        <div>
                            <div style="color: var(--ink-muted);">50-day average</div>
                            <div class="font-medium num mt-0.5">{{ $c['metrics']['dma_50'] !== null ? '₹'.number_format($c['metrics']['dma_50'], 0) : '—' }}</div>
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

    {{-- 1-Click Log Entry into Alpha Lab Modal --}}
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
                            <label class="block text-[13px] mb-1" style="color: var(--ink-secondary);">Track as</label>
                            <select wire:model="entryStatus" class="desk-input w-full">
                                <option value="open">Open Position (Bought)</option>
                                <option value="watchlist">Watchlist (Waiting for fill)</option>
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
                            <input type="number" step="0.05" wire:model="entryStopLoss" class="desk-input w-full num" />
                        </div>
                    </div>

                    <div class="px-3.5 py-2.5 rounded-lg text-[13px] flex items-center justify-between num" style="background-color: var(--bg-subtle); color: var(--ink-primary);">
                        <span>Total investment</span>
                        <span class="font-medium">₹{{ number_format((float) $entryPrice * (int) $entryQty, 0) }}</span>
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
