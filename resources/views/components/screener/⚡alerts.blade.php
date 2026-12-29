<?php

use App\Models\Company;
use App\Models\CorporateEvent;
use App\Services\Analysis\ActionAlertsService;
use App\Support\SqliteDateUpsert;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('components.layouts.app')] #[Title('Next 14 Days Alerts')] class extends Component {
    public int $windowDays = 14;
    public bool $showSnoozed = false;
    public bool $showAddEvent = false;
    public string $refreshStatus = '';

    // Add upcoming event / result reminder form
    public string $eventSymbol = '';
    public string $eventDate = '';
    public string $eventType = 'earnings';
    public string $eventTitle = '';
    public string $eventWatch = '';

    public function mount(): void
    {
        $this->eventDate = today()->addDays(5)->toDateString();
    }

    public function setWindow(int $days): void
    {
        $this->windowDays = in_array($days, [14, 30], true) ? $days : 14;
    }

    public function refreshNow(ActionAlertsService $alerts): void
    {
        $res = $alerts->refreshLocalData();
        $this->refreshStatus = sprintf(
            'Refreshed just now: %d prices updated, %d calendar events synced, %d fresh headlines.',
            $res['prices_updated'],
            $res['events_synced'],
            $res['news_stored'],
        );
    }

    public function snooze(string $key, ActionAlertsService $alerts): void
    {
        $alerts->snoozeAlert($key, 7);
    }

    public function restoreSnoozed(ActionAlertsService $alerts): void
    {
        $alerts->clearSnoozes();
        $this->showSnoozed = false;
    }

    public function addEvent(): void
    {
        $this->validate([
            'eventSymbol' => 'required|string|max:32',
            'eventDate' => 'required|date',
            'eventType' => 'required|in:earnings,board_meeting,dividend,capex,review,custom',
            'eventTitle' => 'required|string|max:240',
            'eventWatch' => 'nullable|string|max:600',
        ]);

        $sym = strtoupper(trim($this->eventSymbol));
        $company = Company::query()->where('market', 'IN')->where('symbol', $sym)->first();

        SqliteDateUpsert::updateOrCreate(
            CorporateEvent::class,
            [
                'symbol' => $sym,
                'event_type' => $this->eventType,
                'event_date' => $this->eventDate,
            ],
            [
                'company_id' => $company?->id,
                'title' => trim($this->eventTitle),
                'what_to_watch' => trim($this->eventWatch) ?: null,
                'source' => 'manual',
            ],
            'event_date',
        );

        $this->eventSymbol = '';
        $this->eventTitle = '';
        $this->eventWatch = '';
        $this->showAddEvent = false;
        $this->refreshStatus = "Saved {$sym} event for {$this->eventDate}.";
    }

    public function deleteEvent(int $id): void
    {
        CorporateEvent::query()->whereKey($id)->delete();
    }

    public function with(ActionAlertsService $alerts): array
    {
        return [
            'board' => $alerts->forWindow($this->windowDays, $this->showSnoozed),
        ];
    }
}; ?>

<div class="space-y-6">
    {{-- Page Header --}}
    <div class="flex flex-col lg:flex-row lg:items-end justify-between gap-4">
        <div class="space-y-1">
            <h1>Next {{ $board['window_days'] }} Days</h1>
            <p class="text-[14px]" style="color: var(--ink-secondary);">
                Only trims, upcoming results, buy signals, and tax checkpoints between {{ $board['window_start'] }} and {{ $board['window_end'] }}.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2.5">
            <div class="segmented">
                <button type="button" wire:click="setWindow(14)" class="segmented-item {{ $windowDays === 14 ? 'is-active' : '' }}">
                    14 Days
                </button>
                <button type="button" wire:click="setWindow(30)" class="segmented-item {{ $windowDays === 30 ? 'is-active' : '' }}">
                    30 Days
                </button>
            </div>

            <button
                type="button"
                wire:click="$toggle('showAddEvent')"
                class="desk-btn-secondary"
            >
                + Add Result / Date
            </button>

            <button
                type="button"
                wire:click="refreshNow"
                wire:loading.attr="disabled"
                wire:target="refreshNow"
                class="desk-btn-primary"
            >
                <span wire:loading.remove wire:target="refreshNow">Refresh Local Data</span>
                <span wire:loading wire:target="refreshNow">Refreshing prices &amp; events…</span>
            </button>
        </div>
    </div>

    @if($refreshStatus !== '')
        <div class="px-4 py-3 rounded-lg border flex items-center justify-between gap-3 text-[13px]" style="background-color: var(--positive-bg); border-color: #B7E4CE; color: var(--positive);">
            <span>{{ $refreshStatus }}</span>
            <button type="button" wire:click="$set('refreshStatus', '')" class="opacity-75 hover:opacity-100 cursor-pointer">Dismiss</button>
        </div>
    @endif

    {{-- Optional Add Event Drawer --}}
    @if($showAddEvent)
        <form wire:submit="addEvent" class="desk-panel p-5 space-y-4">
            <div class="flex items-center justify-between">
                <h2>Add an upcoming result date or reminder</h2>
                <button type="button" wire:click="$set('showAddEvent', false)" class="text-[13px] cursor-pointer" style="color: var(--ink-muted);">Close</button>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-4 gap-3">
                <div>
                    <label class="block text-[13px] mb-1" style="color: var(--ink-secondary);">Stock symbol</label>
                    <input type="text" wire:model="eventSymbol" placeholder="e.g. HDFCBANK" class="desk-input w-full uppercase" />
                </div>
                <div>
                    <label class="block text-[13px] mb-1" style="color: var(--ink-secondary);">Date</label>
                    <input type="date" wire:model="eventDate" class="desk-input w-full" />
                </div>
                <div>
                    <label class="block text-[13px] mb-1" style="color: var(--ink-secondary);">Type</label>
                    <select wire:model="eventType" class="desk-input w-full">
                        <option value="earnings">Quarterly Results</option>
                        <option value="review">Probation Review</option>
                        <option value="board_meeting">Board Meeting</option>
                        <option value="capex">Capex / Catalyst</option>
                        <option value="dividend">Dividend / Action</option>
                        <option value="custom">Custom Reminder</option>
                    </select>
                </div>
                <div>
                    <label class="block text-[13px] mb-1" style="color: var(--ink-secondary);">Headline</label>
                    <input type="text" wire:model="eventTitle" placeholder="Q3 FY27 Earnings Release" class="desk-input w-full" />
                </div>
            </div>
            <div>
                <label class="block text-[13px] mb-1" style="color: var(--ink-secondary);">What to look for (plain English)</label>
                <input type="text" wire:model="eventWatch" placeholder="Check margin trend, order book commentary, and cash conversion." class="desk-input w-full" />
            </div>
            <div class="flex justify-end gap-2">
                <button type="button" wire:click="$set('showAddEvent', false)" class="desk-btn-secondary">Cancel</button>
                <button type="submit" class="desk-btn-primary">Save Event</button>
            </div>
        </form>
    @endif

    {{-- Calm 4-Bucket Summary Strip --}}
    <section class="desk-panel grid grid-cols-2 lg:grid-cols-4 desk-divide-lg-x">
        <a href="#sec-trims" class="p-4 sm:p-5 hover:bg-[#F8F8F6] transition-colors">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Trims &amp; Stop-Losses</div>
            <div class="mt-1 text-[26px] font-medium num leading-tight" style="color: {{ $board['counts']['trims_and_stops'] > 0 ? 'var(--negative)' : 'var(--ink-primary)' }};">
                {{ $board['counts']['trims_and_stops'] }}
            </div>
            <div class="mt-1 text-[13px]" style="color: var(--ink-muted);">Action or guardrail needed</div>
        </a>

        <a href="#sec-events" class="p-4 sm:p-5 hover:bg-[#F8F8F6] transition-colors">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Upcoming Results &amp; Dates</div>
            <div class="mt-1 text-[26px] font-medium num leading-tight" style="color: var(--info);">
                {{ $board['counts']['upcoming_events'] }}
            </div>
            <div class="mt-1 text-[13px]" style="color: var(--ink-muted);">Inside next {{ $board['window_days'] }} days</div>
        </a>

        <a href="#sec-buys" class="p-4 sm:p-5 hover:bg-[#F8F8F6] transition-colors">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Momentum Buy Signals</div>
            <div class="mt-1 text-[26px] font-medium num leading-tight" style="color: var(--positive);">
                {{ $board['counts']['momentum_buys'] }}
            </div>
            <div class="mt-1 text-[13px]" style="color: var(--ink-muted);">In or near buy zone now</div>
        </a>

        <a href="#sec-tax" class="p-4 sm:p-5 hover:bg-[#F8F8F6] transition-colors">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Tax &amp; Material News</div>
            <div class="mt-1 text-[26px] font-medium num leading-tight" style="color: var(--ink-primary);">
                {{ $board['counts']['tax_and_checkpoints'] + $board['counts']['recent_news'] }}
            </div>
            <div class="mt-1 text-[13px]" style="color: var(--ink-muted);">
                @if($board['snoozed_count'] > 0)
                    {{ $board['snoozed_count'] }} snoozed
                @else
                    {{ $board['has_fy_lock'] ? 'Tax lock active' : 'No tax lock active' }}
                @endif
            </div>
        </a>
    </section>

    {{-- Snoozed Restore Notice --}}
    @if($board['snoozed_count'] > 0)
        <div class="flex items-center justify-end gap-3 text-[13px]" style="color: var(--ink-secondary);">
            <span>{{ $board['snoozed_count'] }} alert(s) snoozed for 7 days.</span>
            <button type="button" wire:click="restoreSnoozed" class="underline cursor-pointer" style="color: var(--accent-primary);">
                Restore all
            </button>
        </div>
    @endif

    {{-- 1. TRIMS, STOP-LOSSES & PRICE TRIGGERS --}}
    <section id="sec-trims" class="desk-panel overflow-hidden">
        <div class="px-5 py-4 border-b flex items-center justify-between gap-3" style="border-color: var(--border-subtle);">
            <div>
                <h2>Trims, Stop-Losses &amp; Price Triggers</h2>
                <p class="text-[13px] mt-0.5" style="color: var(--ink-secondary);">
                    Held or Alpha Lab positions needing protection, review, or trigger execution right now.
                </p>
            </div>
            <span class="text-[13px] num" style="color: var(--ink-muted);">{{ count($board['trims_and_stops']) }} active</span>
        </div>

        @if(empty($board['trims_and_stops']))
            <div class="px-5 py-6 text-[14px]" style="color: var(--ink-secondary);">
                All clear — no fresh stop-loss breaches or price triggers right now.
            </div>
        @else
            <div class="desk-divide-y">
                @foreach($board['trims_and_stops'] as $al)
                    @php
                        $isHigh = $al['urgency'] === 'high';
                    @endphp
                    <div class="p-5 flex flex-col md:flex-row md:items-start justify-between gap-4">
                        <div class="space-y-1.5 min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <span
                                    class="px-2 py-0.5 rounded text-[12px] font-medium"
                                    style="background-color: {{ $isHigh ? 'var(--negative-bg)' : 'var(--warning-bg)' }}; color: {{ $isHigh ? 'var(--negative)' : 'var(--warning)' }};"
                                >
                                    {{ $al['badge'] }}
                                </span>
                                <span class="font-medium text-[15px]" style="color: var(--ink-primary);">{{ $al['symbol'] }}</span>
                            </div>
                            <p class="text-[14px] font-medium" style="color: var(--ink-primary);">{{ $al['headline'] }}</p>
                            <p class="text-[14px]" style="color: var(--ink-secondary);">
                                <span class="font-medium" style="color: var(--ink-primary);">What to do:</span> {{ $al['action'] }}
                            </p>
                            @if($al['tax_note'])
                                <p class="text-[13px] px-3 py-1.5 rounded-md inline-block mt-1" style="background-color: var(--warning-bg); color: var(--warning);">
                                    {{ $al['tax_note'] }}
                                </p>
                            @endif
                        </div>

                        <div class="flex items-center gap-2 shrink-0">
                            <a href="{{ $al['link'] }}" class="desk-btn-secondary">{{ $al['link_label'] }}</a>
                            <button
                                type="button"
                                wire:click="snooze('{{ $al['key'] }}')"
                                class="text-[13px] px-2.5 h-9 rounded-lg hover:bg-black/[0.04] cursor-pointer"
                                style="color: var(--ink-muted);"
                                title="Hide this alert for 7 days"
                            >
                                Snooze 7d
                            </button>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </section>

    {{-- 2. UPCOMING RESULTS & CORPORATE EVENTS (NEXT 14 DAYS) --}}
    <section id="sec-events" class="desk-panel overflow-hidden">
        <div class="px-5 py-4 border-b flex items-center justify-between gap-3" style="border-color: var(--border-subtle);">
            <div>
                <h2>Upcoming Results &amp; Corporate Dates</h2>
                <p class="text-[13px] mt-0.5" style="color: var(--ink-secondary);">
                    Quarterly earnings, board meetings, and probation checkpoints falling between {{ $board['window_start'] }} and {{ $board['window_end'] }}.
                </p>
            </div>
            <span class="text-[13px] num" style="color: var(--ink-muted);">{{ $board['upcoming_events']->count() }} scheduled</span>
        </div>

        @if($board['upcoming_events']->isEmpty())
            <div class="px-5 py-6 text-[14px]" style="color: var(--ink-secondary);">
                No earnings or board meetings scheduled in the next {{ $board['window_days'] }} days. Click <strong>Refresh Local Data</strong> to pull NSE's calendar or <strong>+ Add Result / Date</strong> to add a date manually.
            </div>
        @else
            <div class="desk-divide-y">
                @foreach($board['upcoming_events'] as $ev)
                    @php
                        $relStyle = match ($ev['relation']) {
                            'Probation' => ['bg' => 'var(--negative-bg)', 'fg' => 'var(--negative)'],
                            'Held', 'Alpha Lab' => ['bg' => 'var(--accent-soft)', 'fg' => 'var(--accent-primary)'],
                            'Candidate' => ['bg' => 'var(--info-bg)', 'fg' => 'var(--info)'],
                            default => ['bg' => 'var(--bg-subtle)', 'fg' => 'var(--ink-secondary)'],
                        };
                    @endphp
                    <div class="p-5 flex flex-col md:flex-row md:items-start justify-between gap-4">
                        <div class="flex flex-col sm:flex-row sm:items-start gap-4 min-w-0">
                            <div class="sm:w-32 shrink-0">
                                <div class="text-[14px] font-medium num" style="color: var(--ink-primary);">{{ $ev['event_date'] }}</div>
                                <div class="text-[13px] font-medium" style="color: {{ $ev['days_away'] <= 3 ? 'var(--warning)' : 'var(--ink-muted)' }};">
                                    {{ $ev['when_label'] }}
                                </div>
                            </div>

                            <div class="space-y-1 min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <a href="{{ $ev['link'] }}" class="font-medium text-[15px] hover:underline" style="color: var(--ink-primary);">
                                        {{ $ev['symbol'] }}
                                    </a>
                                    <span class="px-2 py-0.5 rounded text-[12px] font-medium" style="background-color: {{ $relStyle['bg'] }}; color: {{ $relStyle['fg'] }};">
                                        {{ $ev['relation'] }}
                                    </span>
                                    <span class="text-[13px]" style="color: var(--ink-muted);">{{ $ev['type_label'] }}</span>
                                </div>
                                <p class="text-[14px]" style="color: var(--ink-primary);">{{ $ev['title'] }}</p>
                                <p class="text-[13px]" style="color: var(--ink-secondary);">
                                    <span class="font-medium" style="color: var(--ink-primary);">What to check:</span> {{ $ev['what_to_watch'] }}
                                </p>
                            </div>
                        </div>

                        <div class="flex items-center gap-2 shrink-0">
                            <a href="{{ $ev['link'] }}" class="desk-btn-secondary">{{ $ev['link_label'] ?? 'Open stock' }}</a>
                            <button
                                type="button"
                                wire:click="snooze('{{ $ev['key'] }}')"
                                class="text-[13px] px-2.5 h-9 rounded-lg hover:bg-black/[0.04] cursor-pointer"
                                style="color: var(--ink-muted);"
                            >
                                Snooze
                            </button>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </section>

    {{-- 3. MOMENTUM BUY SIGNALS (2027 EXERCISE) --}}
    <section id="sec-buys" class="desk-panel overflow-hidden">
        <div class="px-5 py-4 border-b flex items-center justify-between gap-3" style="border-color: var(--border-subtle);">
            <div>
                <h2>Momentum Buy Signals (Active Now)</h2>
                <p class="text-[13px] mt-0.5" style="color: var(--ink-secondary);">
                    Shortlisted candidates currently inside or right next to their buy zone for your 2027 momentum sleeve.
                </p>
            </div>
            <a href="{{ route('candidates') }}" class="text-[13px] font-medium hover:underline" style="color: var(--accent-primary);">
                All candidates
            </a>
        </div>

        @if(empty($board['momentum_buys']))
            <div class="px-5 py-6 text-[14px]" style="color: var(--ink-secondary);">
                No shortlisted candidates are inside their buy zone today. Check <a href="{{ route('candidates') }}" class="underline" style="color: var(--accent-primary);">Candidate Shortlist</a> for upcoming dip levels.
            </div>
        @else
            <div class="desk-divide-y">
                @foreach($board['momentum_buys'] as $buy)
                    <div class="p-5 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
                        <div class="space-y-1 min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-2.5">
                                <span class="px-2.5 py-0.5 rounded text-[12px] font-medium" style="background-color: {{ $buy['is_researched'] ? 'var(--positive-bg)' : 'var(--info-bg)' }}; color: {{ $buy['is_researched'] ? 'var(--positive)' : 'var(--info)' }};">
                                    {{ $buy['verdict_label'] }}
                                </span>
                                <span class="font-medium text-[15px]" style="color: var(--ink-primary);">{{ $buy['symbol'] }}</span>
                                <span class="text-[13px]" style="color: var(--ink-secondary);">{{ $buy['sector'] }}</span>
                                <span class="text-[13px] font-medium num" style="color: var(--positive);">· {{ $buy['zone_label'] }}</span>
                            </div>
                            <p class="text-[14px]" style="color: var(--ink-primary);">{{ $buy['opinion'] }}</p>
                            <div class="flex flex-wrap items-center gap-4 text-[13px] num pt-0.5" style="color: var(--ink-secondary);">
                                <span>Live: <strong class="font-medium" style="color: var(--ink-primary);">₹{{ number_format((float) $buy['live_price'], 1) }}</strong></span>
                                @if($buy['buy_zone_low'] && $buy['buy_zone_high'])
                                    <span>Buy zone: ₹{{ number_format($buy['buy_zone_low'], 0) }}–₹{{ number_format($buy['buy_zone_high'], 0) }}</span>
                                @endif
                                @if($buy['stop_loss'])
                                    <span>Stop: ₹{{ number_format($buy['stop_loss'], 0) }}</span>
                                @endif
                                @if($buy['suggested_amount_inr'])
                                    <span>Suggested size: <strong class="font-medium" style="color: var(--ink-primary);">₹{{ number_format($buy['suggested_amount_inr'], 0) }}</strong>{{ $buy['suggested_qty'] ? ' (~'.$buy['suggested_qty'].' sh)' : '' }}</span>
                                @endif
                            </div>
                        </div>

                        <div class="flex items-center gap-2 shrink-0">
                            <a href="{{ $buy['link'] }}" class="desk-btn-primary">
                                {{ $buy['is_researched'] ? 'Review & Enter' : 'Inspect Stock' }}
                            </a>
                            <button
                                type="button"
                                wire:click="snooze('{{ $buy['key'] }}')"
                                class="text-[13px] px-2.5 h-9 rounded-lg hover:bg-black/[0.04] cursor-pointer"
                                style="color: var(--ink-muted);"
                            >
                                Snooze
                            </button>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </section>

    {{-- 4. TAX CHECKPOINTS & RECENT MATERIAL NEWS --}}
    <section id="sec-tax" class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <div class="desk-panel overflow-hidden">
            <div class="px-5 py-4 border-b" style="border-color: var(--border-subtle);">
                <h2>Tax &amp; Vesting Checkpoints ({{ $board['window_days'] }}d)</h2>
            </div>
            @if(empty($board['tax_and_checkpoints']))
                <div class="px-5 py-6 text-[14px]" style="color: var(--ink-secondary);">
                    No tax lots vesting or rotation tranches due in the next {{ $board['window_days'] }} days.
                    @if($board['has_fy_lock'])
                        <span class="block mt-1 text-[13px]" style="color: var(--ink-muted);">
                            Reminder: Equity realized-gain tax lock stays active through {{ $board['fy_lock_until'] }}.
                        </span>
                    @endif
                </div>
            @else
                <div class="desk-divide-y">
                    @foreach($board['tax_and_checkpoints'] as $chk)
                        <div class="p-4 sm:p-5 space-y-1.5">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-[12px] font-medium px-2 py-0.5 rounded" style="background-color: var(--bg-subtle); color: var(--ink-secondary);">
                                    {{ $chk['category'] }}
                                </span>
                                <span class="text-[13px] num" style="color: var(--ink-muted);">{{ $chk['date_label'] }}</span>
                            </div>
                            <p class="text-[14px] font-medium" style="color: var(--ink-primary);">{{ $chk['headline'] }}</p>
                            <p class="text-[13px]" style="color: var(--ink-secondary);">{{ $chk['action'] }}</p>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>

        <div class="desk-panel overflow-hidden">
            <div class="px-5 py-4 border-b" style="border-color: var(--border-subtle);">
                <h2>Material News on Held &amp; Shortlisted Stocks (7d)</h2>
            </div>
            @if($board['recent_news']->isEmpty())
                <div class="px-5 py-6 text-[14px]" style="color: var(--ink-secondary);">
                    No material headlines in the last 7 days for your held or shortlisted stocks.
                </div>
            @else
                <div class="desk-divide-y">
                    @foreach($board['recent_news'] as $n)
                        <div class="p-4 sm:p-5 space-y-1">
                            <div class="flex items-center justify-between gap-2 text-[13px]">
                                <div class="flex items-center gap-2">
                                    <a href="{{ route('company', $n['company_id']) }}" class="font-medium hover:underline" style="color: var(--ink-primary);">
                                        {{ $n['symbol'] }}
                                    </a>
                                    <span class="px-1.5 py-0.5 rounded text-[12px]" style="background-color: var(--bg-subtle); color: var(--ink-secondary);">
                                        {{ $n['relation'] }}
                                    </span>
                                </div>
                                <span style="color: var(--ink-muted);">{{ $n['source'] }} · {{ $n['date'] }}</span>
                            </div>
                            @if($n['url'])
                                <a href="{{ $n['url'] }}" target="_blank" rel="noopener" class="block text-[14px] hover:underline" style="color: var(--ink-primary);">
                                    {{ $n['title'] }}
                                </a>
                            @else
                                <p class="text-[14px]" style="color: var(--ink-primary);">{{ $n['title'] }}</p>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </section>
</div>
