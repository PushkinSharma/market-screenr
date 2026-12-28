<?php

use App\Models\Company;
use App\Services\Analysis\MomentumScannerService;
use App\Services\MarketData\ShareNewsClient;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('components.layouts.app', ['title' => 'Momentum & Sectors'])] class extends Component
{
    public bool $excludeHeld = true;
    public string $sectorQuadrant = 'all';
    public string $candidateTab = 'uptrends';
    public string $selectedSector = '';
    public string $newsFilter = 'all';

    public ?string $flashMessage = null;

    public function refreshNews(MomentumScannerService $scanner, ShareNewsClient $newsClient): void
    {
        $snap = $scanner->snapshot(excludeHeld: false);
        $symbols = collect($snap['uptrends'])->take(10)->pluck('symbol')
            ->merge(collect($scanner->heldSymbols())->take(10))
            ->unique()
            ->values();

        $companies = Company::query()->where('market', 'IN')->whereIn('symbol', $symbols)->get();
        $stored = 0;
        foreach ($companies as $company) {
            $stored += $newsClient->syncForCompany($company, 14, 4);
        }

        $this->flashMessage = $stored > 0
            ? "Fetched {$stored} fresh share news headlines across {$companies->count()} leaders & held stocks."
            : 'Share news feed is already up to date.';
    }

    public function filterBySector(string $sector): void
    {
        $this->selectedSector = $this->selectedSector === $sector ? '' : $sector;
    }

    public function with(MomentumScannerService $scanner): array
    {
        $snap = $scanner->snapshot(
            excludeHeld: $this->excludeHeld,
            sectorFilter: $this->selectedSector !== '' ? $this->selectedSector : null,
        );

        $sectors = match ($this->sectorQuadrant) {
            'leading' => $snap['leading_sectors'],
            'upcoming' => $snap['upcoming_sectors'],
            'weakening' => $snap['sectors']->where('quadrant', 'weakening')->values(),
            default => $snap['sectors'],
        };

        $candidates = match ($this->candidateTab) {
            'breakouts' => $snap['breakouts'],
            'pullbacks' => $snap['pullbacks'],
            'macd' => $snap['macd_curls'],
            'all' => $snap['all_candidates'],
            default => $snap['uptrends'],
        };

        $news = match ($this->newsFilter) {
            'held' => $snap['news_feed']->where('is_held', true)->values(),
            'positive' => $snap['news_feed']->where('sentiment', 'positive')->values(),
            'negative' => $snap['news_feed']->where('sentiment', 'negative')->values(),
            default => $snap['news_feed'],
        };

        return [
            'snap' => $snap,
            'sectors' => $sectors,
            'candidates' => $candidates->take(40),
            'news' => $news,
            'familyEnabled' => (bool) config('market_screenr.family.enabled'),
        ];
    }
};
?>

<div class="space-y-7">
    {{-- Masthead --}}
    <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-4">
        <div>
            <h1>2027 Momentum &amp; Sector Desk</h1>
            <p class="text-[14px] mt-1" style="color: var(--ink-secondary);">
                Upcoming sector rotation, uptrending non-held leaders, Stage-2 breakouts, pullbacks &amp; live share news
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2.5">
            <label class="flex items-center gap-2 px-3 h-9 rounded-lg border text-[13px] cursor-pointer select-none" style="background-color: var(--bg-surface); border-color: var(--border-strong); color: var(--ink-primary);">
                <input type="checkbox" wire:model.live.boolean="excludeHeld" class="rounded accent-[#0F5132]">
                New ideas only (exclude held)
            </label>
            <button type="button" wire:click="refreshNews" wire:loading.attr="disabled" class="desk-btn-primary">
                <span wire:loading.remove wire:target="refreshNews">Refresh share news</span>
                <span wire:loading wire:target="refreshNews">Fetching RSS…</span>
            </button>
        </div>
    </div>

    @if($flashMessage)
        <div class="rounded-lg px-4 py-3 text-[14px] flex items-center justify-between border" style="background-color: var(--positive-bg); border-color: var(--border-subtle); color: var(--positive);">
            <span>{{ $flashMessage }}</span>
            <button type="button" wire:click="$set('flashMessage', null)">×</button>
        </div>
    @endif

    {{-- Market Breadth & Regime Strip --}}
    @php $b = $snap['breadth']; @endphp
    <section class="desk-panel grid grid-cols-2 lg:grid-cols-5 desk-divide-lg-x">
        <div class="p-5">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Market breadth regime</div>
            <div class="text-[20px] font-medium mt-1.5 leading-snug" style="font-family: var(--font-display); color: {{ $b['pct_above_50dma'] >= 50 ? 'var(--positive)' : 'var(--warning)' }};">
                {{ $b['regime'] }}
            </div>
            <div class="text-[13px] num mt-1" style="color: var(--ink-muted);">{{ $b['universe_count'] }} NSE stocks · {{ $snap['new_ideas_count'] }} not held</div>
        </div>
        <div class="p-5">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Stocks above 50-DMA</div>
            <div class="text-[26px] font-medium num mt-1" style="font-family: var(--font-display); color: {{ $b['pct_above_50dma'] >= 50 ? 'var(--positive)' : 'var(--warning)' }};">
                {{ number_format($b['pct_above_50dma'], 0) }}%
            </div>
            <div class="text-[13px] mt-1" style="color: var(--ink-muted);">Medium-term momentum health</div>
        </div>
        <div class="p-5">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Stocks above 200-DMA</div>
            <div class="text-[26px] font-medium num mt-1" style="font-family: var(--font-display);">
                {{ number_format($b['pct_above_200dma'], 0) }}%
            </div>
            <div class="text-[13px] mt-1" style="color: var(--ink-muted);">Primary trend participation</div>
        </div>
        <div class="p-5">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Actionable setups</div>
            <div class="text-[26px] font-medium num mt-1" style="font-family: var(--font-display); color: var(--accent-primary);">
                {{ $snap['breakouts']->count() }} <span class="text-[14px] font-normal" style="color: var(--ink-muted);">brk</span> · {{ $snap['pullbacks']->count() }} <span class="text-[14px] font-normal" style="color: var(--ink-muted);">pb</span>
            </div>
            <div class="text-[13px] mt-1" style="color: var(--ink-muted);">Breakouts &amp; support pullbacks</div>
        </div>
        <div class="p-5 col-span-2 lg:col-span-1">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Leading / upcoming sectors</div>
            <div class="text-[26px] font-medium num mt-1" style="font-family: var(--font-display);">
                {{ $snap['leading_sectors']->count() }} <span class="text-[14px] font-normal" style="color: var(--ink-muted);">lead</span> · {{ $snap['upcoming_sectors']->count() }} <span class="text-[14px] font-normal" style="color: var(--ink-muted);">new</span>
            </div>
            <div class="text-[13px] mt-1" style="color: var(--ink-muted);">3M RS acceleration radar</div>
        </div>
    </section>

    {{-- Asymmetric Executive Split: Sector Rotation (7 cols) + Live Momentum Alerts (5 cols) --}}
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
        {{-- Sector Rotation & Upcoming Themes --}}
        <section class="desk-panel lg:col-span-7 flex flex-col overflow-hidden">
            <div class="px-5 py-4 border-b flex flex-wrap items-center justify-between gap-2" style="border-color: var(--border-subtle);">
                <div>
                    <h2>Sector Rotation &amp; Upcoming Themes</h2>
                    <p class="text-[13px] mt-0.5" style="color: var(--ink-muted);">Click any sector row to filter momentum candidates below</p>
                </div>
                <div class="segmented">
                    @foreach([
                        'all' => 'All',
                        'leading' => 'Leading ('.$snap['leading_sectors']->count().')',
                        'upcoming' => 'Upcoming ('.$snap['upcoming_sectors']->count().')',
                        'weakening' => 'Weakening',
                    ] as $qKey => $qLbl)
                        <button type="button" wire:click="$set('sectorQuadrant', '{{ $qKey }}')" @class(['segmented-item', 'is-active' => $sectorQuadrant === $qKey])>{{ $qLbl }}</button>
                    @endforeach
                </div>
            </div>

            <div class="overflow-x-auto max-h-[410px] overflow-y-auto">
                <table class="desk-table">
                    <thead>
                        <tr>
                            <th class="text-left">Sector</th>
                            <th class="text-left">Phase</th>
                            <th class="text-right">3M RS</th>
                            <th class="text-right">6M RS</th>
                            <th class="text-right">> 50-DMA</th>
                            <th class="text-left">Top leaders</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($sectors as $sec)
                            @php
                                [$qFg, $qBg, $qLabel] = match($sec['quadrant']) {
                                    'leading' => ['var(--positive)', 'var(--positive-bg)', 'Leading'],
                                    'upcoming' => ['var(--info)', 'var(--info-bg)', 'Upcoming'],
                                    'weakening' => ['var(--warning)', 'var(--warning-bg)', 'Weakening'],
                                    default => ['var(--ink-muted)', 'var(--bg-subtle)', 'Lagging'],
                                };
                                $isSelected = $selectedSector === $sec['sector'];
                            @endphp
                            <tr
                                wire:click="filterBySector('{{ addslashes($sec['sector']) }}')"
                                class="cursor-pointer"
                                style="{{ $isSelected ? 'background-color: var(--accent-soft);' : '' }}"
                            >
                                <td>
                                    <div class="font-medium">{{ $sec['sector'] }}</div>
                                    <div class="text-[13px] num" style="color: var(--ink-muted);">{{ $sec['count'] }} stocks · {{ $sec['uptrends'] }} uptrending</div>
                                </td>
                                <td>
                                    <span class="px-2 py-0.5 rounded text-[13px] font-medium whitespace-nowrap" style="color: {{ $qFg }}; background-color: {{ $qBg }};">{{ $qLabel }}</span>
                                </td>
                                <td class="text-right num font-medium" style="color: {{ ($sec['avg_rs_3m'] ?? 0) >= 0 ? 'var(--positive)' : 'var(--negative)' }};">
                                    {{ $sec['avg_rs_3m'] !== null ? sprintf('%+.1f%%', $sec['avg_rs_3m']) : '—' }}
                                </td>
                                <td class="text-right num" style="color: {{ ($sec['avg_rs_6m'] ?? 0) >= 0 ? 'var(--positive)' : 'var(--negative)' }};">
                                    {{ $sec['avg_rs_6m'] !== null ? sprintf('%+.1f%%', $sec['avg_rs_6m']) : '—' }}
                                </td>
                                <td class="text-right num">{{ number_format($sec['pct_above_50dma'], 0) }}%</td>
                                <td>
                                    <div class="flex flex-wrap gap-1.5 text-[13px]">
                                        @foreach($sec['leaders'] as $ldr)
                                            <a
                                                href="{{ route('company', $ldr['id']) }}"
                                                onclick="event.stopPropagation()"
                                                class="font-medium hover:underline"
                                                style="color: var(--accent-primary);"
                                            >{{ $ldr['symbol'] }}</a>
                                        @endforeach
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="py-10 text-center" style="color: var(--ink-muted);">
                                    No sectors in this quadrant yet. Run <code class="px-1.5 py-0.5 rounded bg-[#EFEEEB]">php artisan screener:discover</code> to populate the broader NSE universe.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        {{-- Live Actionable Momentum & News Alerts --}}
        <section class="desk-panel lg:col-span-5 flex flex-col overflow-hidden">
            <div class="px-5 py-4 border-b" style="border-color: var(--border-subtle);">
                <h2>Live Signals &amp; Alerts</h2>
                <p class="text-[13px] mt-0.5" style="color: var(--ink-muted);">Upcoming themes, fresh breakouts, support pullbacks &amp; news triggers</p>
            </div>

            <div class="desk-divide-y max-h-[410px] overflow-y-auto">
                @forelse($snap['alerts'] as $al)
                    @php
                        $bar = match($al['severity']) {
                            'breakout' => 'var(--positive)',
                            'opportunity', 'setup' => 'var(--info)',
                            'risk' => 'var(--negative)',
                            default => 'var(--warning)',
                        };
                    @endphp
                    <div class="px-5 py-3.5 flex items-start gap-3 hover:bg-[#F8F8F6] transition-colors">
                        <span class="w-1 self-stretch rounded-full shrink-0 mt-0.5" style="background-color: {{ $bar }};"></span>
                        <div class="min-w-0 flex-1 space-y-0.5">
                            <div class="flex items-center gap-2 text-[13px]">
                                @if($al['company_id'])
                                    <a href="{{ route('company', $al['company_id']) }}" class="font-medium hover:underline" style="color: var(--ink-primary);">{{ $al['symbol'] }}</a>
                                @else
                                    <span class="font-medium" style="color: var(--ink-primary);">{{ $al['symbol'] }}</span>
                                @endif
                                <span style="color: {{ $bar }};">{{ $al['type'] }}</span>
                            </div>
                            <p class="text-[14px]" style="color: var(--ink-primary);">{{ $al['headline'] }}</p>
                            <p class="text-[13px]" style="color: var(--ink-muted);">{{ $al['detail'] }}</p>
                        </div>
                    </div>
                @empty
                    <div class="px-5 py-10 text-center text-[14px]" style="color: var(--ink-muted);">
                        Sync discovery universe &amp; share news to activate daily momentum signals.
                    </div>
                @endforelse
            </div>
        </section>
    </div>

    {{-- Uptrending & Momentum Candidates Table --}}
    <section class="space-y-3.5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3 flex-wrap">
                <h2>
                    {{ $excludeHeld ? 'New Momentum Candidates (Not Held)' : 'All Momentum Leaders' }}
                    @if($selectedSector !== '')
                        <span class="text-[14px] font-normal ml-1.5" style="color: var(--accent-primary);">
                            · {{ $selectedSector }}
                            <button type="button" wire:click="$set('selectedSector', '')" class="ml-1 underline text-[13px]">Clear</button>
                        </span>
                    @endif
                </h2>
                <div class="segmented overflow-x-auto max-w-full">
                    @foreach([
                        'uptrends' => 'Uptrending ('.$snap['uptrends']->count().')',
                        'breakouts' => 'Breakouts ('.$snap['breakouts']->count().')',
                        'pullbacks' => 'Pullbacks ('.$snap['pullbacks']->count().')',
                        'macd' => 'MACD curl ('.$snap['macd_curls']->count().')',
                        'all' => 'All ('.$snap['all_candidates']->count().')',
                    ] as $tab => $lbl)
                        <button type="button" wire:click="$set('candidateTab', '{{ $tab }}')" @class(['segmented-item', 'is-active' => $candidateTab === $tab])>{{ $lbl }}</button>
                    @endforeach
                </div>
            </div>
        </div>

        <div class="desk-panel overflow-hidden">
            <div class="overflow-x-auto">
                <table class="desk-table">
                    <thead>
                        <tr>
                            <th class="text-left">Stock</th>
                            <th class="text-left">Sector</th>
                            <th class="text-right">Score</th>
                            <th class="text-right">Price / 50-DMA</th>
                            <th class="text-right">RS vs N500</th>
                            <th class="text-right">RSI / MACD</th>
                            <th class="text-left">Setup &amp; news</th>
                            <th class="text-right">Audit / DCF</th>
                            <th class="text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($candidates as $row)
                            <tr class="cursor-pointer" onclick="window.location='{{ route('company', $row['id']) }}'">
                                <td>
                                    <div class="flex items-center gap-1.5">
                                        <span class="font-medium">{{ $row['symbol'] }}</span>
                                        @if($row['is_held'])
                                            <span class="text-[12px] px-1.5 py-0.5 rounded" style="background-color: var(--accent-soft); color: var(--accent-primary);">Held</span>
                                        @endif
                                    </div>
                                    @if($row['name'] !== $row['symbol'])
                                        <div class="text-[13px] truncate max-w-[165px]" style="color: var(--ink-muted);">{{ $row['name'] }}</div>
                                    @endif
                                </td>
                                <td class="text-[13px] max-w-[130px] truncate" style="color: var(--ink-secondary);">{{ $row['sector'] }}</td>
                                <td class="text-right num font-medium" style="color: {{ $row['readiness'] >= 70 ? 'var(--positive)' : 'var(--ink-primary)' }};">
                                    {{ number_format($row['readiness'], 0) }}
                                </td>
                                <td class="text-right num">
                                    <div class="font-medium">₹{{ number_format((float) $row['price'], 1) }}</div>
                                    <div class="text-[13px]" style="color: var(--ink-muted);">
                                        {{ $row['dma_50'] ? '50D ₹'.number_format($row['dma_50'], 0) : '—' }}
                                    </div>
                                </td>
                                <td class="text-right num">
                                    <div class="font-medium" style="color: {{ ($row['rs_composite'] ?? 0) >= 0 ? 'var(--positive)' : 'var(--negative)' }};">
                                        {{ $row['rs_composite'] !== null ? sprintf('%+.1f%%', $row['rs_composite']) : '—' }}
                                    </div>
                                    <div class="text-[13px]" style="color: var(--ink-muted);">
                                        {{ $row['rs_rating'] !== null ? 'RS '.number_format($row['rs_rating'], 0) : '' }}
                                        @if($row['rs_3m'] !== null) · 3M {{ sprintf('%+.0f%%', $row['rs_3m']) }} @endif
                                    </div>
                                </td>
                                <td class="text-right num">
                                    <div>{{ $row['rsi_14'] !== null ? number_format($row['rsi_14'], 1) : '—' }}</div>
                                    <div class="text-[13px]" style="color: {{ $row['macd_curl'] === 'bullish_curl' ? 'var(--positive)' : ($row['macd_curl'] === 'bearish_curl' ? 'var(--negative)' : 'var(--ink-muted)') }};">
                                        {{ $row['macd_curl'] === 'bullish_curl' ? 'Bull curl' : ($row['macd_curl'] === 'bearish_curl' ? 'Bear curl' : 'Neutral') }}
                                    </div>
                                </td>
                                <td>
                                    @php
                                        [$sFg, $sBg] = match($row['setup_stage']) {
                                            'stage2_breakout' => ['var(--positive)', 'var(--positive-bg)'],
                                            'pullback_at_support' => ['var(--info)', 'var(--info-bg)'],
                                            'stage2_uptrend' => ['var(--accent-primary)', 'var(--accent-soft)'],
                                            'base_building' => ['var(--warning)', 'var(--warning-bg)'],
                                            default => ['var(--ink-muted)', 'var(--bg-subtle)'],
                                        };
                                    @endphp
                                    <span class="inline-block px-2 py-0.5 rounded text-[13px] font-medium whitespace-nowrap" style="color: {{ $sFg }}; background-color: {{ $sBg }};">{{ $row['setup_label'] }}</span>
                                    @if($row['latest_catalyst'])
                                        <div class="text-[13px] truncate max-w-[200px] mt-0.5" style="color: var(--ink-secondary);" title="{{ $row['latest_catalyst']['title'] }}">
                                            {{ $row['latest_catalyst']['title'] }}
                                        </div>
                                    @endif
                                </td>
                                <td class="text-right num">
                                    @if($row['forensic_score'] !== null)
                                        <div class="font-medium" style="color: {{ $row['forensic_score'] >= 7.5 ? 'var(--positive)' : ($row['forensic_score'] >= 5.5 ? 'var(--warning)' : 'var(--negative)') }};">{{ number_format($row['forensic_score'], 1) }}/10</div>
                                    @else
                                        <div style="color: var(--ink-muted);">Pending</div>
                                    @endif
                                    <div class="text-[13px]" style="color: var(--ink-muted);">
                                        {{ $row['reverse_dcf_implied_cagr'] !== null ? 'DCF '.number_format($row['reverse_dcf_implied_cagr'], 0).'%' : ($row['pe'] ? 'P/E '.number_format($row['pe'], 0) : '—') }}
                                    </div>
                                </td>
                                <td class="text-right whitespace-nowrap" onclick="event.stopPropagation()">
                                    @if($familyEnabled && \Illuminate\Support\Facades\Route::has('family.alpha-lab'))
                                        <a href="{{ route('family.alpha-lab', ['symbol' => $row['symbol']]) }}" class="text-[13px] font-medium hover:underline" style="color: var(--accent-primary);">Track</a>
                                    @else
                                        <a href="{{ route('company', $row['id']) }}" class="text-[13px] font-medium hover:underline" style="color: var(--accent-primary);">Open</a>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="py-10 text-center" style="color: var(--ink-muted);">No stocks match this momentum lens yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    {{-- Live Share News & Material Filings Stream --}}
    <section class="desk-panel overflow-hidden">
        <div class="px-6 py-4 border-b flex flex-wrap items-center justify-between gap-3" style="border-color: var(--border-subtle);">
            <div>
                <h2>Share News &amp; Material Filings</h2>
                <p class="text-[13px] mt-0.5" style="color: var(--ink-muted);">Google News India RSS + non-noise BSE/NSE exchange catalysts across held &amp; momentum stocks</p>
            </div>
            <div class="segmented">
                @foreach(['all' => 'All news', 'held' => 'Family holdings', 'positive' => 'Positive', 'negative' => 'Risk alerts'] as $nKey => $nLbl)
                    <button type="button" wire:click="$set('newsFilter', '{{ $nKey }}')" @class(['segmented-item', 'is-active' => $newsFilter === $nKey])>{{ $nLbl }}</button>
                @endforeach
            </div>
        </div>

        <div class="desk-divide-y">
            @forelse($news as $item)
                @php
                    $dot = match($item['sentiment']) {
                        'positive' => 'var(--positive)',
                        'negative' => 'var(--negative)',
                        default => 'var(--ink-muted)',
                    };
                @endphp
                <div class="px-6 py-3.5 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-[14px] hover:bg-[#F8F8F6]">
                    <div class="flex items-start sm:items-center gap-3 min-w-0">
                        <span class="w-2 h-2 rounded-full mt-2 sm:mt-0 shrink-0" style="background-color: {{ $dot }};"></span>
                        <a href="{{ route('company', $item['company_id']) }}" class="font-medium shrink-0 hover:underline" style="color: var(--ink-primary);">{{ $item['symbol'] }}</a>
                        @if($item['is_held'])
                            <span class="text-[12px] px-1.5 py-0.5 rounded shrink-0" style="background-color: var(--accent-soft); color: var(--accent-primary);">Held</span>
                        @endif
                        <span class="truncate" style="color: var(--ink-primary);">{{ $item['title'] }}</span>
                    </div>
                    <div class="flex items-center gap-3 text-[13px] shrink-0" style="color: var(--ink-muted);">
                        <span>{{ $item['source'] }} · {{ $item['date'] }}</span>
                        @if($item['url'])
                            <a href="{{ $item['url'] }}" target="_blank" rel="noopener" class="font-medium hover:underline" style="color: var(--accent-primary);">Read ↗</a>
                        @endif
                    </div>
                </div>
            @empty
                <div class="px-6 py-8 text-center text-[14px]" style="color: var(--ink-muted);">
                    No share news synced yet. Click <strong>Refresh share news</strong> above or run <code class="px-1.5 py-0.5 rounded bg-[#EFEEEB]">php artisan screener:sync-news</code>.
                </div>
            @endforelse
        </div>
    </section>
</div>
