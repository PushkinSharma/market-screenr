<?php

use App\Models\Company;
use App\Models\CompanyIntel;
use App\Models\MetricHistory;
use App\Models\PriceHistory;
use App\Models\ScreenerPreset;
use App\Models\ScreenerScore;
use App\Services\Analysis\ForensicAuditService;
use App\Services\Analysis\ReverseDcfCalculator;
use App\Services\Family\ProbationEvaluatorService;
use App\Services\Llm\StockBriefingService;
use App\Services\MarketData\CorporateCatalystClient;
use App\Services\MarketData\ShareNewsClient;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('components.layouts.app')] class extends Component
{
    public Company $company;

    public string $preferences = 'Audit Reverse-DCF implied growth vs business moat, verify CFO/EBITDA cash conversion, pull latest quarterly results/concall commentary, and grade any probation kill-switch triggers.';
    public float $waccPct = 12.0;
    public float $terminalGrowthPct = 5.0;
    public bool $includePrivateProbation = false;

    public ?string $briefing = null;
    public ?string $briefingError = null;
    public ?string $briefingModel = null;
    public ?string $briefingDate = null;
    public bool $briefingGrounded = false;
    public bool $briefingTruncated = false;
    public bool $briefingLoading = false;
    public bool $showPayload = false;
    public string $payloadPreview = '';
    public ?string $catalystMessage = null;

    public function mount(Company $company, StockBriefingService $briefings): void
    {
        $this->company = $company->load('latestMetric');
        $this->includePrivateProbation = (bool) config('market_screenr.family.enabled');

        $savedMemo = CompanyIntel::query()
            ->where('company_id', $this->company->id)
            ->where('intel_type', 'forensic_memo')
            ->latest('id')
            ->first();

        if ($savedMemo && filled($savedMemo->ai_summary)) {
            $this->briefing = $savedMemo->ai_summary;
            $this->briefingModel = $savedMemo->metadata['model'] ?? null;
            $this->briefingGrounded = (bool) ($savedMemo->metadata['grounded'] ?? false);
            $this->briefingTruncated = (bool) ($savedMemo->metadata['truncated'] ?? false);
            $this->briefingDate = $savedMemo->published_at?->format('M j, Y');
        }

        $this->refreshPayloadPreview($briefings);
    }

    public function updatedWaccPct(StockBriefingService $briefings): void { $this->refreshPayloadPreview($briefings); }
    public function updatedTerminalGrowthPct(StockBriefingService $briefings): void { $this->refreshPayloadPreview($briefings); }
    public function updatedIncludePrivateProbation(StockBriefingService $briefings): void { $this->refreshPayloadPreview($briefings); }

    public function syncCatalystsNow(
        CorporateCatalystClient $catalysts,
        ShareNewsClient $shareNews,
        StockBriefingService $briefings,
    ): void {
        $filingsCount = $catalysts->syncForCompany($this->company, (int) config('market_screenr.catalysts.lookback_days', 30));
        $newsCount = $shareNews->syncForCompany($this->company, 14, 6);
        $this->catalystMessage = ($filingsCount + $newsCount) > 0
            ? "Synced {$filingsCount} BSE/NSE filings and {$newsCount} share news articles."
            : 'Exchange filings and share news are already up to date.';
        $this->refreshPayloadPreview($briefings);
    }

    public function loadSavedMemo(int $intelId): void
    {
        $memo = CompanyIntel::query()
            ->where('company_id', $this->company->id)
            ->where('intel_type', 'forensic_memo')
            ->find($intelId);

        if (! $memo) {
            return;
        }

        $this->briefing = $memo->ai_summary;
        $this->briefingModel = $memo->metadata['model'] ?? null;
        $this->briefingGrounded = (bool) ($memo->metadata['grounded'] ?? false);
        $this->briefingTruncated = (bool) ($memo->metadata['truncated'] ?? false);
        $this->briefingDate = $memo->published_at?->format('M j, Y');
    }

    public function runBriefing(StockBriefingService $briefings): void
    {
        $this->briefing = null;
        $this->briefingError = null;
        $this->briefingTruncated = false;
        $this->briefingLoading = true;
        $this->refreshPayloadPreview($briefings);

        try {
            if (! $briefings->enabled()) {
                throw new \RuntimeException('Set GEMINI_API_KEY in .env (free key from Google AI Studio), then run php artisan config:clear');
            }

            $result = $briefings->brief(
                $this->company,
                $this->preferences,
                $this->includePrivateProbation,
                $this->waccPct,
                $this->terminalGrowthPct,
            );
            $this->briefing = $result['text'];
            $this->briefingModel = $result['model'];
            $this->briefingGrounded = $result['grounded'];
            $this->briefingTruncated = (bool) ($result['truncated'] ?? false);
            $this->briefingDate = today()->format('M j, Y');
        } catch (\Throwable $e) {
            $this->briefingError = $e->getMessage();
        } finally {
            $this->briefingLoading = false;
        }
    }

    public function togglePayload(): void
    {
        $this->showPayload = ! $this->showPayload;
    }

    private function refreshPayloadPreview(StockBriefingService $briefings): void
    {
        $this->payloadPreview = json_encode(
            $briefings->buildContext($this->company, $this->includePrivateProbation, $this->waccPct, $this->terminalGrowthPct),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        ) ?: '';
    }

    public function with(
        ReverseDcfCalculator $dcfCalc,
        ForensicAuditService $forensicAudit,
        ProbationEvaluatorService $probationService,
    ): array {
        $roceHistory = MetricHistory::query()
            ->where('company_id', $this->company->id)
            ->where('metric_key', 'roce')
            ->orderBy('period_date')
            ->get(['period_date', 'value']);

        $prices = PriceHistory::query()
            ->where('company_id', $this->company->id)
            ->orderBy('trade_date')
            ->get(['trade_date', 'close']);

        $latestScore = $this->company->screenerScores()->latest('computed_at')->first();
        $nav = $this->neighborCompanies($latestScore);
        $m = $this->company->latestMetric;

        return [
            'metric' => $m,
            'latestScore' => $latestScore,
            'prevCompany' => $nav['prev'],
            'nextCompany' => $nav['next'],
            'llmEnabled' => filled(config('market_screenr.gemini.api_key')),
            'familyEnabled' => (bool) config('market_screenr.family.enabled'),
            'reverseDcf' => $dcfCalc->calculate($this->company, $m, $this->waccPct, $this->terminalGrowthPct),
            'forensic' => $forensicAudit->audit($this->company, $m),
            'probation' => $probationService->evaluate($this->company, $m),
            'announcements' => CompanyIntel::query()
                ->where('company_id', $this->company->id)
                ->whereIn('intel_type', ['news', 'announcement'])
                ->latest('published_at')
                ->latest('id')
                ->limit(14)
                ->get()
                ->filter(fn (CompanyIntel $i) => ($i->metadata['category'] ?? '') !== 'compliance_noise')
                ->values(),
            'savedMemos' => CompanyIntel::query()
                ->where('company_id', $this->company->id)
                ->where('intel_type', 'forensic_memo')
                ->latest('id')
                ->limit(5)
                ->get(),
            'priceChart' => $this->buildPriceChartWithDmas($prices),
            'roceChart' => [
                'labels' => $roceHistory->pluck('period_date')->map(fn ($d) => $d->format('Y'))->toArray(),
                'values' => $roceHistory->pluck('value')->map(fn ($v) => round((float) $v, 2))->toArray(),
            ],
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, PriceHistory>  $prices
     * @return array{labels: array<int, string>, close: array<int, float>, dma50: array<int, ?float>, dma200: array<int, ?float>}
     */
    private function buildPriceChartWithDmas($prices): array
    {
        $closes = $prices->pluck('close')->map(fn ($v) => round((float) $v, 2))->values()->all();
        $labels = $prices->pluck('trade_date')->map(fn ($d) => $d->format('Y-m-d'))->values()->all();
        $n = count($closes);

        $dma50 = [];
        $dma200 = [];
        $sum50 = 0.0;
        $sum200 = 0.0;

        for ($i = 0; $i < $n; $i++) {
            $sum50 += $closes[$i];
            if ($i >= 50) { $sum50 -= $closes[$i - 50]; }
            $dma50[] = $i >= 49 ? round($sum50 / 50, 2) : null;

            $sum200 += $closes[$i];
            if ($i >= 200) { $sum200 -= $closes[$i - 200]; }
            $dma200[] = $i >= 199 ? round($sum200 / 200, 2) : null;
        }

        if ($n > 260) {
            $offset = $n - 260;
            $labels = array_slice($labels, $offset);
            $closes = array_slice($closes, $offset);
            $dma50 = array_slice($dma50, $offset);
            $dma200 = array_slice($dma200, $offset);
        }

        return ['labels' => $labels, 'close' => $closes, 'dma50' => $dma50, 'dma200' => $dma200];
    }

    /**
     * @return array{prev: ?Company, next: ?Company}
     */
    private function neighborCompanies(?ScreenerScore $latestScore): array
    {
        $preset = ScreenerPreset::defaultPreset();
        $date = $latestScore?->computed_at
            ?? ScreenerScore::query()->where('screener_preset_id', $preset->id)->max('computed_at');

        if (! $date) {
            return ['prev' => null, 'next' => null];
        }

        $ordered = ScreenerScore::query()
            ->where('screener_preset_id', $preset->id)
            ->where('computed_at', $date)
            ->whereHas('company', fn ($q) => $q->where('market', 'IN')->where('is_active', true))
            ->orderBy('rank')
            ->with('company')
            ->get();

        $index = $ordered->search(fn (ScreenerScore $s) => $s->company_id === $this->company->id);
        if ($index === false) {
            return ['prev' => null, 'next' => null];
        }

        return [
            'prev' => $index > 0 ? $ordered[$index - 1]->company : null,
            'next' => $index < $ordered->count() - 1 ? $ordered[$index + 1]->company : null,
        ];
    }
};
?>

<div class="space-y-7" x-data x-on:keydown.window.left="window.__msPrev && (window.location = window.__msPrev)" x-on:keydown.window.right="window.__msNext && (window.location = window.__msNext)">
    @php $m = $metric; @endphp
    <script>
        window.__msPrev = @json($prevCompany ? route('company', $prevCompany) : null);
        window.__msNext = @json($nextCompany ? route('company', $nextCompany) : null);
    </script>

    {{-- Header --}}
    <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-4">
        <div>
            <div class="flex items-center gap-3 flex-wrap">
                <h1>{{ $company->symbol }}</h1>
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
                    <span class="px-2.5 py-0.5 rounded text-[13px] font-medium" style="color: {{ $fg }}; background-color: {{ $bg }};">{{ $m->setupLabel() }}</span>
                @endif
            </div>
            <p class="text-[14px] mt-1" style="color: var(--ink-secondary);">
                {{ $company->name }} · {{ $company->sector ?: 'Unclassified' }}
                @if($company->bse_code) · BSE {{ $company->bse_code }} @endif
                · Use ← / → keys for prev/next ranked stock
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if($prevCompany)
                <a href="{{ route('company', $prevCompany) }}" class="desk-btn-secondary">← {{ $prevCompany->symbol }}</a>
            @endif
            @if($nextCompany)
                <a href="{{ route('company', $nextCompany) }}" class="desk-btn-secondary">{{ $nextCompany->symbol }} →</a>
            @endif
            @if($familyEnabled && \Illuminate\Support\Facades\Route::has('family.alpha-lab'))
                <a href="{{ route('family.alpha-lab', ['symbol' => $company->symbol]) }}" class="desk-btn-primary">Track in Alpha Lab</a>
            @endif
        </div>
    </div>

    {{-- Unified Executive Summary Strip --}}
    <section class="desk-panel grid grid-cols-2 lg:grid-cols-5 desk-divide-lg-x">
        <div class="p-4 sm:p-5">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Live price</div>
            <div class="text-[24px] font-medium num mt-1" style="font-family: var(--font-display);">
                {{ $m?->current_price !== null ? '₹'.number_format((float) $m->current_price, 2) : '—' }}
            </div>
            <div class="text-[13px] num mt-0.5" style="color: var(--ink-muted);">
                {{ $m?->pct_below_ath !== null ? number_format($m->pct_below_ath, 1).'% below high' : 'No range data' }}
            </div>
        </div>
        <div class="p-4 sm:p-5">
            <div class="text-[13px]" style="color: var(--ink-secondary);">RS vs Nifty 500</div>
            <div class="text-[24px] font-medium num mt-1" style="font-family: var(--font-display); color: {{ ($m?->rs_composite_score ?? 0) >= 0 ? 'var(--positive)' : 'var(--negative)' }};">
                @if($m?->rs_composite_score !== null)
                    {{ $m->rs_composite_score >= 0 ? '+' : '' }}{{ number_format($m->rs_composite_score, 1) }}%
                @else — @endif
            </div>
            <div class="text-[13px] num mt-0.5" style="color: var(--ink-muted);">
                {{ $m?->rs_rating !== null ? 'RS Rating '.number_format($m->rs_rating, 0).'/99' : 'Sync benchmark' }}
            </div>
        </div>
        <div class="p-4 sm:p-5">
            <div class="text-[13px]" style="color: var(--ink-secondary);">
                {{ ($reverseDcf['model'] ?? '') === 'justified_pb' ? 'Implied ROE' : 'Reverse-DCF CAGR' }}
            </div>
            <div class="text-[24px] font-medium num mt-1" style="font-family: var(--font-display); color: var(--accent-primary);">
                {{ isset($reverseDcf['implied_cagr']) && $reverseDcf['implied_cagr'] !== null ? number_format($reverseDcf['implied_cagr'], 1).'%' : '—' }}
            </div>
            <div class="text-[13px] mt-0.5 truncate" style="color: var(--ink-muted);">{{ $reverseDcf['verdict'] ?? '—' }}</div>
        </div>
        <div class="p-4 sm:p-5">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Forensic audit</div>
            <div class="text-[24px] font-medium num mt-1" style="font-family: var(--font-display); color: {{ $forensic['verdict'] === 'Clean' ? 'var(--positive)' : ($forensic['verdict'] === 'Watch' ? 'var(--warning)' : 'var(--negative)') }};">
                {{ number_format($forensic['score'], 1) }}/10
            </div>
            <div class="text-[13px] mt-0.5" style="color: var(--ink-muted);">{{ $forensic['verdict'] }}</div>
        </div>
        <div class="p-4 sm:p-5 col-span-2 lg:col-span-1">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Screener rank</div>
            <div class="text-[24px] font-medium num mt-1" style="font-family: var(--font-display);">
                {{ $latestScore ? number_format($latestScore->final_score, 0).'/100' : '—' }}
            </div>
            <div class="text-[13px] num mt-0.5" style="color: var(--ink-muted);">
                {{ $latestScore ? 'Rank #'.$latestScore->rank : 'Unranked' }}
            </div>
        </div>
    </section>

    {{-- Probation / Kill-Switch Banner (Local Private Vault Only) --}}
    @if($probation)
        @php $isTriggered = $probation['overall_status'] === 'KILL_SWITCH_TRIGGERED'; @endphp
        <section
            class="desk-panel overflow-hidden border-l-4 p-5 space-y-3"
            style="border-left-color: {{ $isTriggered ? 'var(--negative)' : 'var(--warning)' }}; background-color: {{ $isTriggered ? 'var(--negative-bg)' : 'var(--warning-bg)' }};"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 style="color: {{ $isTriggered ? 'var(--negative)' : 'var(--warning)' }};">{{ implode(' · ', $probation['titles']) }}</h2>
                    <p class="text-[13px] mt-0.5" style="color: var(--ink-secondary);">
                        {{ implode(' · ', $probation['owners']) }}
                        @if($probation['zero_averaging_down']) · Zero averaging down enforced @endif
                        @if($probation['deadline']) · Review deadline {{ $probation['deadline'] }} @endif
                    </p>
                </div>
            </div>
            @if(! empty($probation['checks']))
                <div class="desk-divide-y rounded-lg border bg-white" style="border-color: var(--border-subtle);">
                    @foreach($probation['checks'] as $chk)
                        <div class="px-4 py-2.5 flex items-center justify-between gap-3 text-[13px]">
                            <div>
                                <span class="font-medium" style="color: var(--ink-primary);">{{ $chk['rule'] }}</span>
                                <span class="ml-2" style="color: var(--ink-secondary);">{{ $chk['detail'] }}</span>
                            </div>
                            <span class="font-medium shrink-0" style="color: {{ $chk['status'] === 'TRIGGERED' ? 'var(--negative)' : ($chk['status'] === 'PASS' ? 'var(--positive)' : 'var(--warning)') }};">
                                {{ str_replace('_', ' ', ucfirst(strtolower($chk['status']))) }}
                            </span>
                        </div>
                    @endforeach
                </div>
            @endif
        </section>
    @endif

    {{-- Price + 50/200-DMA Chart --}}
    @if(count($priceChart['close']) > 1)
        <section class="desk-panel p-6">
            <div class="flex flex-wrap items-baseline justify-between gap-2 mb-4">
                <div>
                    <h2>Price &amp; Moving Average Structure</h2>
                    <p class="text-[13px] mt-0.5" style="color: var(--ink-muted);">{{ $m?->setup_notes ?: '260-session daily close with 50-DMA & 200-DMA' }}</p>
                </div>
                <div class="flex items-center gap-4 text-[13px] num" style="color: var(--ink-secondary);">
                    <span class="flex items-center gap-1.5"><span class="w-2.5 h-0.5 inline-block" style="background-color: #0F5132;"></span>Close</span>
                    <span class="flex items-center gap-1.5"><span class="w-2.5 h-0.5 inline-block" style="background-color: #D97706;"></span>50 DMA {{ $m?->dma_50 ? '₹'.number_format($m->dma_50, 0) : '' }}</span>
                    <span class="flex items-center gap-1.5"><span class="w-2.5 h-0.5 inline-block" style="background-color: #2563EB;"></span>200 DMA {{ $m?->dma_200 ? '₹'.number_format($m->dma_200, 0) : '' }}</span>
                </div>
            </div>
            <div
                wire:ignore
                x-data="{
                    init() {
                        if (typeof ApexCharts === 'undefined') return;
                        new ApexCharts(this.$refs.price, {
                            chart: { type: 'line', height: 300, background: 'transparent', foreColor: '#525866', toolbar: { show: false }, zoom: { enabled: true }, animations: { enabled: false }, fontFamily: 'Inter, sans-serif' },
                            series: [
                                { name: 'Close', data: @js($priceChart['close']) },
                                { name: '50 DMA', data: @js($priceChart['dma50']) },
                                { name: '200 DMA', data: @js($priceChart['dma200']) },
                            ],
                            xaxis: { categories: @js($priceChart['labels']), labels: { show: false }, axisBorder: { color: '#E3E4DF' }, axisTicks: { show: false } },
                            yaxis: { labels: { formatter: (v) => v ? '₹' + v.toFixed(0) : '' } },
                            stroke: { curve: 'straight', width: [2.2, 1.6, 1.6], dashArray: [0, 0, 5] },
                            colors: ['#0F5132', '#D97706', '#2563EB'],
                            grid: { borderColor: '#ECEEE9', strokeDashArray: 3 },
                            legend: { show: false },
                            dataLabels: { enabled: false },
                            tooltip: { shared: true, theme: 'light' },
                        }).render();
                    }
                }"
            >
                <div x-ref="price" class="h-[300px]"></div>
            </div>
        </section>
    @endif

    {{-- Reverse-DCF Lab + Forensic Cash-Flow Audit --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <section class="desk-panel p-6 space-y-5">
            <div class="flex items-start justify-between gap-2">
                <div>
                    <h2>Reverse-DCF Reality Check</h2>
                    <p class="text-[13px] mt-0.5" style="color: var(--ink-muted);">{{ $reverseDcf['base_source'] ?? 'Deterministic expectations engine' }}</p>
                </div>
                <span class="text-[13px] font-medium px-2.5 py-0.5 rounded shrink-0"
                    style="background-color: var(--accent-soft); color: var(--accent-primary);">
                    {{ $reverseDcf['verdict'] ?? '—' }}
                </span>
            </div>

            <div class="grid grid-cols-2 gap-4 py-3 border-y" style="border-color: var(--border-subtle);">
                <div>
                    <div class="text-[13px]" style="color: var(--ink-secondary);">
                        {{ ($reverseDcf['model'] ?? '') === 'justified_pb' ? 'Implied sustainable ROE' : 'Implied 10Y FCF CAGR' }}
                    </div>
                    <div class="text-[28px] font-medium num mt-0.5" style="font-family: var(--font-display); color: var(--accent-primary);">
                        {{ isset($reverseDcf['implied_cagr']) && $reverseDcf['implied_cagr'] !== null ? number_format($reverseDcf['implied_cagr'], 1).'%' : '—' }}
                    </div>
                </div>
                <div>
                    <div class="text-[13px]" style="color: var(--ink-secondary);">Expectations gap vs 3Y</div>
                    <div class="text-[22px] font-medium num mt-1.5" style="color: {{ ($reverseDcf['expectations_gap_pct'] ?? 0) <= 2 ? 'var(--positive)' : 'var(--warning)' }};">
                        @if(isset($reverseDcf['expectations_gap_pct']) && $reverseDcf['expectations_gap_pct'] !== null)
                            {{ $reverseDcf['expectations_gap_pct'] > 0 ? '+' : '' }}{{ number_format($reverseDcf['expectations_gap_pct'], 1) }}%
                        @else — @endif
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-5 text-[13px]">
                <label class="space-y-1.5">
                    <div class="flex justify-between" style="color: var(--ink-secondary);">
                        <span>{{ ($reverseDcf['model'] ?? '') === 'justified_pb' ? 'Base hurdle rate' : 'WACC' }}</span>
                        <span class="font-medium num" style="color: var(--ink-primary);">{{ number_format($waccPct, 1) }}%</span>
                    </div>
                    <input type="range" min="9" max="16" step="0.5" wire:model.live="waccPct" class="w-full accent-[#0F5132]" />
                </label>
                <label class="space-y-1.5">
                    <div class="flex justify-between" style="color: var(--ink-secondary);">
                        <span>Terminal growth (g)</span>
                        <span class="font-medium num" style="color: var(--ink-primary);">{{ number_format($terminalGrowthPct, 1) }}%</span>
                    </div>
                    <input type="range" min="3" max="7" step="0.5" wire:model.live="terminalGrowthPct" class="w-full accent-[#0F5132]" />
                </label>
            </div>

            @if(! empty($reverseDcf['sensitivity']))
                <div class="grid grid-cols-3 desk-divide-x rounded-lg border text-center py-2.5 text-[13px]" style="border-color: var(--border-subtle); background-color: var(--bg-canvas);">
                    @foreach($reverseDcf['sensitivity'] as $row)
                        <div>
                            <div style="color: var(--ink-muted);">{{ $row['rate_label'] }}</div>
                            <div class="font-medium num mt-0.5" style="color: var(--ink-primary);">
                                {{ $row['implied_pct'] !== null ? number_format($row['implied_pct'], 1).'%' : '>65%' }}
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </section>

        <section class="desk-panel p-6 space-y-5">
            <div class="flex items-start justify-between gap-2">
                <div>
                    <h2>Forensic Cash-Flow Audit</h2>
                    <p class="text-[13px] mt-0.5" style="color: var(--ink-muted);">Cash conversion, receivables quality, margins &amp; leverage</p>
                </div>
                <span class="text-[13px] font-medium px-2.5 py-0.5 rounded num"
                    style="background-color: {{ $forensic['verdict'] === 'Clean' ? 'var(--positive-bg)' : ($forensic['verdict'] === 'Watch' ? 'var(--warning-bg)' : 'var(--negative-bg)') }}; color: {{ $forensic['verdict'] === 'Clean' ? 'var(--positive)' : ($forensic['verdict'] === 'Watch' ? 'var(--warning)' : 'var(--negative)') }};">
                    {{ number_format($forensic['score'], 1) }}/10 · {{ $forensic['verdict'] }}
                </span>
            </div>

            <div class="grid grid-cols-3 desk-divide-x py-3 border-y text-[13px]" style="border-color: var(--border-subtle);">
                <div class="pr-3">
                    <div style="color: var(--ink-muted);">3Y CFO / EBITDA</div>
                    <div class="text-[18px] font-medium num mt-0.5" style="color: {{ ($m?->cfo_to_ebitda_3y ?? 100) < 60 ? 'var(--negative)' : 'var(--ink-primary)' }};">
                        {{ $m?->cfo_to_ebitda_3y !== null ? number_format($m->cfo_to_ebitda_3y, 0).'%' : '—' }}
                    </div>
                </div>
                <div class="px-3">
                    <div style="color: var(--ink-muted);">3Y CFO / PAT</div>
                    <div class="text-[18px] font-medium num mt-0.5" style="color: {{ ($m?->cfo_to_pat_3y ?? 100) < 70 ? 'var(--negative)' : 'var(--ink-primary)' }};">
                        {{ $m?->cfo_to_pat_3y !== null ? number_format($m->cfo_to_pat_3y, 0).'%' : '—' }}
                    </div>
                </div>
                <div class="pl-3">
                    <div style="color: var(--ink-muted);">Debtor days / OPM Δ</div>
                    <div class="text-[18px] font-medium num mt-0.5">
                        {{ $m?->debtor_days !== null ? number_format($m->debtor_days, 0).'d' : '—' }}
                        @if($m?->opm_yoy_bps !== null)
                            <span class="text-[13px]" style="color: {{ $m->opm_yoy_bps >= 0 ? 'var(--positive)' : 'var(--negative)' }};">
                                {{ $m->opm_yoy_bps >= 0 ? '+' : '' }}{{ number_format($m->opm_yoy_bps, 0) }}bps
                            </span>
                        @endif
                    </div>
                </div>
            </div>

            <div class="desk-divide-y max-h-52 overflow-y-auto text-[13px]">
                @forelse($forensic['flags'] as $flag)
                    <div class="py-2.5 flex items-start gap-2.5">
                        <span class="w-1.5 h-1.5 rounded-full mt-1.5 shrink-0" style="background-color: {{ $flag['severity'] === 'red' ? 'var(--negative)' : ($flag['severity'] === 'amber' ? 'var(--warning)' : 'var(--positive)') }};"></span>
                        <div>
                            <span class="font-medium" style="color: var(--ink-primary);">{{ $flag['check'] }}:</span>
                            <span style="color: var(--ink-secondary);">{{ $flag['detail'] }}</span>
                        </div>
                    </div>
                @empty
                    <p class="py-4" style="color: var(--ink-muted);">Run Screener.in fundamentals sync (`php artisan screener:sync {{ $company->symbol }}`) to populate cash-flow &amp; receivables ratios.</p>
                @endforelse
            </div>
        </section>
    </div>

    {{-- Clean Key-Value Financial & Technical Ledger (Zero Card-in-Card Cages) --}}
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <section class="desk-panel p-5">
            <h2 class="mb-3">Valuation &amp; Quality</h2>
            <dl class="desk-divide-y text-[14px]">
                @foreach([
                    ['P/E ratio', $m?->current_pe ? number_format($m->current_pe, 1).'x' : '—'],
                    ['P/B ratio', $m?->current_pb ? number_format($m->current_pb, 2).'x' : '—'],
                    ['EV / EBITDA', $m?->current_ev_ebitda ? number_format($m->current_ev_ebitda, 1).'x' : '—'],
                    ['Market cap (Cr)', $m?->market_cap ? '₹'.number_format($m->market_cap, 0) : '—'],
                    ['Net debt (Cr)', $m?->net_debt !== null ? '₹'.number_format($m->net_debt, 0) : '—'],
                    ['Latest FCF (Cr)', $m?->fcf !== null ? '₹'.number_format($m->fcf, 0) : '—'],
                ] as [$k, $v])
                    <div class="py-2 flex justify-between"><dt style="color: var(--ink-secondary);">{{ $k }}</dt><dd class="num font-medium">{{ $v }}</dd></div>
                @endforeach
            </dl>
        </section>

        <section class="desk-panel p-5">
            <h2 class="mb-3">Fundamentals &amp; Flows</h2>
            <dl class="desk-divide-y text-[14px]">
                @foreach([
                    ['ROCE / ROE', ($m?->roce ? number_format($m->roce, 1).'%' : '—').' / '.($m?->roe ? number_format($m->roe, 1).'%' : '—')],
                    ['3Y Revenue / Profit CAGR', ($m?->revenue_cagr_3y !== null ? number_format($m->revenue_cagr_3y, 1).'%' : '—').' / '.($m?->profit_cagr_3y !== null ? number_format($m->profit_cagr_3y, 1).'%' : '—')],
                    ['Debt / Equity', $m?->debt_to_equity !== null ? number_format($m->debt_to_equity, 2).'x' : '—'],
                    ['Interest coverage', $m?->interest_coverage !== null ? number_format($m->interest_coverage, 1).'x' : '—'],
                    ['Promoter holding', $m?->promoter_holding !== null ? number_format($m->promoter_holding, 1).'%' : '—'],
                    ['FII / DII QoQ change', ($m?->fii_holding_change_qoq !== null ? sprintf('%+.2f%%', $m->fii_holding_change_qoq) : '—').' / '.($m?->dii_holding_change_qoq !== null ? sprintf('%+.2f%%', $m->dii_holding_change_qoq) : '—')],
                ] as [$k, $v])
                    <div class="py-2 flex justify-between"><dt style="color: var(--ink-secondary);">{{ $k }}</dt><dd class="num font-medium">{{ $v }}</dd></div>
                @endforeach
            </dl>
        </section>

        <section class="desk-panel p-5">
            <h2 class="mb-3">Technicals &amp; Relative Strength</h2>
            <dl class="desk-divide-y text-[14px]">
                @foreach([
                    ['Wilder RSI(14)', $m?->rsi_14 !== null ? number_format($m->rsi_14, 1) : '—'],
                    ['MACD curl', $m?->macd_curl ? str_replace('_', ' ', ucfirst($m->macd_curl)) : '—'],
                    ['50-DMA trailing stop', $m?->trailing_stop_signal ? ucfirst($m->trailing_stop_signal).' ('.($m->distance_from_dma_50_pct !== null ? sprintf('%+.1f%%', $m->distance_from_dma_50_pct) : '—').')' : '—'],
                    ['RS vs N500 (3M / 6M / 12M)', ($m?->rs_nifty500_3m !== null ? sprintf('%+.0f%%', $m->rs_nifty500_3m) : '—').' / '.($m?->rs_nifty500_6m !== null ? sprintf('%+.0f%%', $m->rs_nifty500_6m) : '—').' / '.($m?->rs_nifty500_12m !== null ? sprintf('%+.0f%%', $m->rs_nifty500_12m) : '—')],
                    ['Volume dry-up (5D / 20D)', $m?->volume_dryup_ratio !== null ? number_format($m->volume_dryup_ratio, 2).'x' : '—'],
                    ['52W range', ($m?->week_52_low ? '₹'.number_format($m->week_52_low, 0) : '—').' – '.($m?->week_52_high ? '₹'.number_format($m->week_52_high, 0) : '—')],
                ] as [$k, $v])
                    <div class="py-2 flex justify-between"><dt style="color: var(--ink-secondary);">{{ $k }}</dt><dd class="num font-medium">{{ $v }}</dd></div>
                @endforeach
            </dl>
        </section>
    </div>

    {{-- BSE / NSE Corporate Catalysts Timeline --}}
    <section class="desk-panel overflow-hidden">
        <div class="px-6 py-4 border-b flex flex-wrap items-center justify-between gap-2" style="border-color: var(--border-subtle);">
            <div>
                <h2>Share News &amp; Corporate Catalysts</h2>
                <p class="text-[13px] mt-0.5" style="color: var(--ink-muted);">Live Google News RSS + material BSE/NSE filings (routine compliance noise hidden)</p>
            </div>
            <button type="button" wire:click="syncCatalystsNow" wire:loading.attr="disabled" class="desk-btn-secondary">
                <span wire:loading.remove wire:target="syncCatalystsNow">Refresh news &amp; filings</span>
                <span wire:loading wire:target="syncCatalystsNow">Fetching…</span>
            </button>
        </div>

        @if($catalystMessage)
            <div class="px-6 py-2.5 text-[13px] border-b" style="background-color: var(--positive-bg); border-color: var(--border-subtle); color: var(--positive);">{{ $catalystMessage }}</div>
        @endif

        <div class="desk-divide-y">
            @forelse($announcements as $item)
                @php
                    $cat = $item->metadata['category'] ?? 'routine';
                    [$cFg, $cBg] = match($cat) {
                        'order_win', 'capex_expansion', 'mna_pe' => ['var(--positive)', 'var(--positive-bg)'],
                        'legal_regulatory' => ['var(--negative)', 'var(--negative-bg)'],
                        'results', 'concall_ppt' => ['var(--info)', 'var(--info-bg)'],
                        default => ['var(--ink-secondary)', 'var(--bg-subtle)'],
                    };
                @endphp
                <div class="px-6 py-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-[14px]">
                    <div class="flex items-center gap-3 min-w-0">
                        <span class="text-[13px] num shrink-0" style="color: var(--ink-muted);">{{ $item->published_at?->format('M j, Y') }}</span>
                        <span class="text-[13px] px-2 py-0.5 rounded shrink-0 capitalize" style="color: {{ $cFg }}; background-color: {{ $cBg }};">{{ str_replace('_', ' ', $cat) }}</span>
                        <span class="truncate" style="color: var(--ink-primary);">{{ $item->title }}</span>
                    </div>
                    @php
                        $linkUrl = $item->metadata['url'] ?? $item->metadata['pdf_url'] ?? null;
                        $linkLabel = $item->intel_type === 'news' ? ($item->metadata['source'] ?? 'Read').' ↗' : 'Filing PDF ↗';
                    @endphp
                    @if($linkUrl)
                        <a href="{{ $linkUrl }}" target="_blank" rel="noopener" class="text-[13px] font-medium shrink-0 hover:underline" style="color: var(--accent-primary);">
                            {{ $linkLabel }}
                        </a>
                    @endif
                </div>
            @empty
                <div class="px-6 py-8 text-center text-[14px]" style="color: var(--ink-muted);">
                    No exchange filings stored yet. Click <strong>Refresh exchange filings</strong> above.
                </div>
            @endforelse
        </div>
    </section>

    {{-- Persisted Institutional Forensic Memo (Gemini Flash) --}}
    <section class="desk-panel p-6 space-y-5">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2>Institutional Forensic Memo</h2>
                <p class="text-[13px] mt-0.5" style="color: var(--ink-muted);">
                    Synthesizes deterministic Reverse-DCF, Forensic Audit flags, quarterly margins &amp; web-grounded concalls. Saved locally.
                </p>
            </div>
            @if($savedMemos->count() > 1)
                <div class="segmented">
                    @foreach($savedMemos as $mItem)
                        <button type="button" wire:click="loadSavedMemo({{ $mItem->id }})" class="segmented-item">{{ $mItem->published_at?->format('M j') }}</button>
                    @endforeach
                </div>
            @endif
        </div>

        <label class="block space-y-1.5">
            <span class="text-[13px] font-medium" style="color: var(--ink-secondary);">Research mandate &amp; focus questions</span>
            <textarea wire:model="preferences" rows="2" class="desk-textarea w-full"></textarea>
        </label>

        <div class="flex flex-wrap items-center gap-3">
            <button type="button" wire:click="runBriefing" wire:loading.attr="disabled" class="desk-btn-primary">
                <span wire:loading.remove wire:target="runBriefing">{{ $briefing ? 'Regenerate forensic memo' : 'Generate institutional memo' }}</span>
                <span wire:loading wire:target="runBriefing">Auditing with Gemini + Search…</span>
            </button>
            <button type="button" wire:click="togglePayload" class="desk-btn-secondary">
                {{ $showPayload ? 'Hide JSON packet' : 'Inspect JSON packet' }}
            </button>
            @if($familyEnabled)
                <label class="flex items-center gap-2 text-[13px] cursor-pointer" style="color: var(--ink-secondary);">
                    <input type="checkbox" wire:model.live="includePrivateProbation" class="rounded accent-[#0F5132]">
                    Include private probation rules
                </label>
            @endif
            @if(! $llmEnabled)
                <span class="text-[13px]" style="color: var(--warning);">Set GEMINI_API_KEY in .env to enable</span>
            @elseif($briefingModel)
                <span class="text-[13px]" style="color: var(--ink-muted);">
                    {{ $briefingModel }} @if($briefingDate) · {{ $briefingDate }} @endif @if($briefingGrounded) · web-grounded @endif
                </span>
            @endif
        </div>

        @if($showPayload)
            <pre class="rounded-lg border p-4 text-[12px] overflow-x-auto max-h-72" style="background-color: var(--bg-canvas); border-color: var(--border-subtle); color: var(--ink-secondary);">{{ $payloadPreview }}</pre>
        @endif

        @if($briefingError)
            <div class="rounded-lg border px-4 py-3 text-[14px]" style="background-color: var(--negative-bg); border-color: var(--border-subtle); color: var(--negative);">{{ $briefingError }}</div>
        @endif

        @if($briefing)
            <div class="pt-4 border-t" style="border-color: var(--border-subtle);">
                <div class="briefing-md">
                    {!! \Illuminate\Support\Str::markdown($briefing, [
                        'html_input' => 'strip',
                        'allow_unsafe_links' => false,
                    ]) !!}
                </div>
            </div>
        @endif
    </section>
</div>
