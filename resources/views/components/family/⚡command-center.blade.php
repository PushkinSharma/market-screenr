<?php

use App\Models\CandidateBrief;
use App\Models\Company;
use App\Models\CompanyMetric;
use App\Models\Family\AlphaExperiment;
use App\Models\Family\FamilyHolding;
use App\Services\Family\FamilyImportService;
use App\Services\Family\FamilyPortfolioService;
use App\Services\Family\RiskRadarService;
use App\Services\MarketData\BenchmarkSyncService;
use App\Services\MetricCalculator;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('components.layouts.app', ['title' => 'Portfolio & Risk Radar'])] class extends Component
{
    public string $activeMember = 'combined';
    public string $alertFilter = 'critical';
    public string $exposureTab = 'stocks';
    public string $holdingFilter = 'all';
    public string $search = '';

    public ?string $flashMessage = null;
    public string $flashType = 'success';

    // Inline quick-edit modal
    public ?int $editingHoldingId = null;
    public ?string $editSymbol = null;
    public ?string $editQty = null;
    public ?string $editLtQty = null;
    public ?string $editAvgPrice = null;
    public ?string $editEstValue = null;
    public string $editStatus = 'core';
    public string $editNotes = '';

    public function selectMember(string $slug): void
    {
        $this->activeMember = $slug;
    }

    public function openEdit(int $holdingId): void
    {
        $holding = FamilyHolding::query()->find($holdingId);
        if (! $holding) {
            return;
        }

        $this->editingHoldingId = $holding->id;
        $this->editSymbol = $holding->symbol;
        $this->editQty = $holding->qty !== null ? (string) $holding->qty : '';
        $this->editLtQty = $holding->lt_qty !== null ? (string) $holding->lt_qty : '';
        $this->editAvgPrice = $holding->avg_price !== null ? (string) $holding->avg_price : '';
        $this->editEstValue = $holding->est_value_inr !== null ? (string) $holding->est_value_inr : '';
        $this->editStatus = $holding->status;
        $this->editNotes = (string) ($holding->notes ?? '');
    }

    public function closeEdit(): void
    {
        $this->editingHoldingId = null;
    }

    public function saveHoldingEdit(): void
    {
        if (! $this->editingHoldingId) {
            return;
        }

        $holding = FamilyHolding::query()->find($this->editingHoldingId);
        if (! $holding) {
            return;
        }

        $qty = $this->editQty !== '' && $this->editQty !== null ? (float) $this->editQty : null;
        $ltQty = $this->editLtQty !== '' && $this->editLtQty !== null ? (float) $this->editLtQty : null;
        $avgPrice = $this->editAvgPrice !== '' && $this->editAvgPrice !== null ? (float) $this->editAvgPrice : null;
        $estValue = $this->editEstValue !== '' && $this->editEstValue !== null ? (float) $this->editEstValue : null;

        $mode = match (true) {
            $qty !== null && $avgPrice !== null => 'exact',
            $qty !== null => 'qty_only',
            default => 'estimated_corpus',
        };

        $holding->update([
            'qty' => $qty,
            'lt_qty' => $ltQty,
            'avg_price' => $avgPrice,
            'est_value_inr' => $estValue,
            'valuation_mode' => $mode,
            'status' => trim($this->editStatus) ?: 'core',
            'notes' => trim($this->editNotes) ?: null,
        ]);

        $this->editingHoldingId = null;
        $this->flashType = 'success';
        $this->flashMessage = "Updated {$holding->symbol} in private local vault.";
    }

    public function syncLivePrices(BenchmarkSyncService $benchmarks, MetricCalculator $calculator): void
    {
        try {
            $bench = $benchmarks->sync();
            $benchSeries = $benchmarks->series();
            $symbols = FamilyHolding::query()->distinct()->pluck('symbol');

            if (Schema::hasTable('candidate_briefs')) {
                $symbols = $symbols->merge(CandidateBrief::query()->where('is_active', true)->pluck('symbol'));
            }
            if (Schema::connection('family')->hasTable('alpha_experiments')) {
                $symbols = $symbols->merge(AlphaExperiment::query()->whereNotIn('status', ['closed', 'stopped_out'])->pluck('symbol'));
            }

            $companies = Company::query()
                ->where('market', 'IN')
                ->whereIn('symbol', $symbols->map(fn ($s) => strtoupper((string) $s))->unique())
                ->get();

            $synced = 0;
            foreach ($companies as $company) {
                $calculator->syncYahooAndCompute($company, $benchSeries);
                $synced++;
            }

            $this->flashType = 'success';
            $this->flashMessage = "Synced live prices & technicals for {$synced} portfolio, Alpha Lab & candidate symbols ({$bench['symbol']}).";
        } catch (\Throwable $e) {
            $this->flashType = 'error';
            $this->flashMessage = 'Price sync failed: '.$e->getMessage();
        }
    }

    public function exportBackup(FamilyImportService $importer): void
    {
        try {
            $path = $importer->exportHoldings();
            $this->flashType = 'success';
            $this->flashMessage = 'Saved private JSON backup to '.basename($path).' inside storage/app/private/family/.';
        } catch (\Throwable $e) {
            $this->flashType = 'error';
            $this->flashMessage = 'Export failed: '.$e->getMessage();
        }
    }

    public function with(FamilyPortfolioService $portfolio, RiskRadarService $radar): array
    {
        $scope = $this->activeMember === 'combined' ? null : $this->activeMember;
        $snapshot = $portfolio->snapshot($scope);
        $alerts = $radar->evaluate($snapshot);

        // Fallback to all alerts if critical bucket is empty (e.g. clean demo portfolio)
        $effectiveAlertFilter = ($this->alertFilter === 'critical' && empty($alerts['critical']))
            ? 'all'
            : $this->alertFilter;

        $filteredAlerts = match ($effectiveAlertFilter) {
            'critical' => $alerts['critical'],
            'warning' => $alerts['warning'],
            'opportunity' => $alerts['opportunity'],
            default => $alerts['all'],
        };

        $companyIdsBySymbol = collect($snapshot['all_holdings'])
            ->filter(fn ($h) => ! empty($h['company_id']))
            ->pluck('company_id', 'symbol')
            ->all();

        $holdings = collect($snapshot['holdings'])->filter(function (array $h) {
            if ($this->search !== '') {
                $needle = strtolower($this->search);
                $hay = strtolower($h['symbol'].' '.$h['normalized_sector'].' '.$h['member_name'].' '.$h['status']);
                if (! str_contains($hay, $needle)) {
                    return false;
                }
            }

            $status = strtolower((string) $h['status']);

            return match ($this->holdingFilter) {
                'probation' => str_contains($status, 'probation') || str_contains($status, 'frozen'),
                'trim' => str_contains($status, 'trim') || str_contains($status, 'exit'),
                'stop_alert' => in_array($h['trailing_stop_signal'], ['breached', 'watch'], true),
                'opportunity' => $h['macd_curl'] === 'bullish_curl' || $h['setup_stage'] === 'pullback_at_support' || ($h['rsi_14'] !== null && $h['rsi_14'] <= 35),
                default => true,
            };
        })->values();

        $scopedMembers = $scope && isset($snapshot['members'][$scope])
            ? [$snapshot['members'][$scope]]
            : array_values($snapshot['members']);

        $mutualFunds = collect($scopedMembers)->flatMap(function (array $ms) {
            return $ms['mutual_funds']->map(fn ($mf) => [
                'member_name' => $ms['member']->name,
                'name' => $mf->name,
                'amc' => $mf->amc,
                'plan' => $mf->plan,
                'value_inr' => $mf->value_inr,
                'gain_inr' => $mf->gain_inr,
                'sip_inr' => $mf->sip_inr,
                'action' => $mf->action,
            ]);
        })->sortByDesc('value_inr')->values();

        $lastSyncedAt = CompanyMetric::query()
            ->whereIn('company_id', array_values($companyIdsBySymbol))
            ->max('updated_at');

        return [
            'snapshot' => $snapshot,
            'alerts' => $alerts,
            'effectiveAlertFilter' => $effectiveAlertFilter,
            'filteredAlerts' => $filteredAlerts,
            'companyIdsBySymbol' => $companyIdsBySymbol,
            'holdings' => $holdings,
            'mutualFunds' => $mutualFunds,
            'lastSyncedLabel' => $lastSyncedAt
                ? \Carbon\Carbon::parse($lastSyncedAt)->timezone('Asia/Kolkata')->format('M j, g:i A').' IST'
                : null,
        ];
    }

    public function formatStatus(string $status): string
    {
        $clean = str_replace('_', ' ', trim($status));
        $clean = preg_replace('/\bpct\b/i', '%', $clean) ?? $clean;

        return ucfirst($clean);
    }

    public function formatInr(?float $amount): string
    {
        if ($amount === null) {
            return '—';
        }
        $sign = $amount < 0 ? '-' : '';
        $abs = abs($amount);
        if ($abs >= 10000000) {
            return $sign.'₹'.number_format($abs / 10000000, 2).' Cr';
        }
        if ($abs >= 100000) {
            return $sign.'₹'.number_format($abs / 100000, 2).' L';
        }

        return $sign.'₹'.number_format($abs, 0);
    }
};
?>

<div class="space-y-7">
    {{-- Page Masthead --}}
    @php
        $isSingleScope = ($snapshot['active_scope'] ?? 'combined') !== 'combined';
        $scopeLabel = $snapshot['active_scope_label'] ?? 'Combined 3-PAN';
    @endphp
    <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-4">
        <div>
            <h1>{{ $isSingleScope ? $scopeLabel.' · Portfolio & Radar' : 'Portfolio & Risk Radar' }}</h1>
            <p class="text-[14px] mt-1" style="color: var(--ink-secondary);">
                @if($snapshot['is_demo'])
                    DEMO FIXTURE · Generic sample 3-PAN data — import your private holdings JSON into gitignored storage.
                @elseif($isSingleScope && ! empty($snapshot['active_member_mandate']))
                    {{ $snapshot['active_member_mandate'] }}
                @else
                    Private local vault · Unified 3-PAN valuation, concentration radar &amp; daily technical monitoring
                @endif
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2.5">
            @if($lastSyncedLabel)
                <span class="text-[12px] num" style="color: var(--ink-muted);">Prices: {{ $lastSyncedLabel }}</span>
            @endif
            <button type="button" wire:click="exportBackup" class="desk-btn-secondary">Export JSON</button>
            <button type="button" wire:click="syncLivePrices" wire:loading.attr="disabled" class="desk-btn-primary">
                <span wire:loading.remove wire:target="syncLivePrices">Sync live prices</span>
                <span wire:loading wire:target="syncLivePrices">Syncing live quotes…</span>
            </button>
        </div>
    </div>

    @if($flashMessage)
        <div
            class="rounded-lg px-4 py-3 text-[14px] flex items-center justify-between border"
            style="background-color: {{ $flashType === 'error' ? 'var(--negative-bg)' : 'var(--positive-bg)' }}; border-color: var(--border-subtle); color: {{ $flashType === 'error' ? 'var(--negative)' : 'var(--positive)' }};"
        >
            <span>{{ $flashMessage }}</span>
            <button type="button" wire:click="$set('flashMessage', null)" class="text-lg leading-none">×</button>
        </div>
    @endif

    {{-- Connected Member Scope Selector --}}
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="segmented overflow-x-auto max-w-full">
            <button
                type="button"
                wire:click="selectMember('combined')"
                @class(['segmented-item', 'is-active' => $activeMember === 'combined'])
            >
                Combined 3-PAN
                <span class="ml-1.5 num" style="color: var(--ink-muted);">{{ $this->formatInr($snapshot['totals']['combined_family_total_inr']) }}</span>
            </button>

            @foreach($snapshot['members'] as $slug => $ms)
                <button
                    type="button"
                    wire:click="selectMember('{{ $slug }}')"
                    @class(['segmented-item', 'is-active' => $activeMember === $slug])
                >
                    {{ $ms['member']->name }}
                    <span class="ml-1.5 num" style="color: var(--ink-muted);">{{ $this->formatInr($ms['total_value_inr']) }}</span>
                </button>
            @endforeach
        </div>
    </div>

    {{-- Unified Executive Net-Worth Strip (Single crisp surface, 1px vertical hairlines) --}}
    @php $t = $snapshot['totals']; @endphp
    <section class="desk-panel grid grid-cols-2 lg:grid-cols-5 desk-divide-lg-x">
        <div class="p-5">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Total liquid equity</div>
            <div class="text-[26px] font-medium num tracking-tight mt-1" style="font-family: var(--font-display);">
                {{ $this->formatInr($t['total_value_inr']) }}
            </div>
            <div class="text-[13px] num mt-1" style="color: var(--ink-muted);">
                Direct {{ $this->formatInr($t['direct_value_inr']) }} · MF {{ $this->formatInr($t['mf_value_inr']) }}
            </div>
        </div>

        <div class="p-5">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Tracked unrealized P&amp;L</div>
            <div class="text-[26px] font-medium num tracking-tight mt-1" style="font-family: var(--font-display); color: {{ $t['unrealized_pnl_inr'] >= 0 ? 'var(--positive)' : 'var(--negative)' }};">
                {{ $t['unrealized_pnl_inr'] >= 0 ? '+' : '' }}{{ $this->formatInr($t['unrealized_pnl_inr']) }}
            </div>
            <div class="text-[13px] mt-1" style="color: var(--ink-muted);">Exact-cost equities &amp; MFs</div>
        </div>

        <div class="p-5">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Today's change</div>
            <div class="text-[26px] font-medium num tracking-tight mt-1" style="font-family: var(--font-display); color: {{ $t['day_change_inr'] >= 0 ? 'var(--positive)' : 'var(--negative)' }};">
                {{ $t['day_change_inr'] >= 0 ? '+' : '' }}{{ $this->formatInr($t['day_change_inr']) }}
            </div>
            <div class="text-[13px] mt-1" style="color: var(--ink-muted);">Direct equity mark-to-market</div>
        </div>

        <div class="p-5">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Cash &amp; US equity</div>
            <div class="text-[26px] font-medium num tracking-tight mt-1" style="font-family: var(--font-display);">
                {{ $this->formatInr($t['deployable_cash_inr'] + $t['us_equity_inr']) }}
            </div>
            <div class="text-[13px] num mt-1" style="color: var(--ink-muted);">
                Cash {{ $this->formatInr($t['deployable_cash_inr']) }} · US {{ $this->formatInr($t['us_equity_inr']) }}
            </div>
        </div>

        <div class="p-5 col-span-2 lg:col-span-1">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Active radar alerts</div>
            <div class="flex items-baseline gap-2.5 mt-1.5 num whitespace-nowrap">
                <span class="text-[20px] font-medium" style="color: var(--negative);">{{ count($alerts['critical']) }}<span class="text-[13px] font-normal ml-0.5" style="color: var(--ink-muted);">crit</span></span>
                <span class="text-[20px] font-medium" style="color: var(--warning);">{{ count($alerts['warning']) }}<span class="text-[13px] font-normal ml-0.5" style="color: var(--ink-muted);">warn</span></span>
                <span class="text-[20px] font-medium" style="color: var(--positive);">{{ count($alerts['opportunity']) }}<span class="text-[13px] font-normal ml-0.5" style="color: var(--ink-muted);">opp</span></span>
            </div>
            <div class="text-[13px] num mt-1" style="color: var(--ink-muted);">SIP {{ $this->formatInr($t['monthly_sip_inr']) }}/mo</div>
        </div>
    </section>

    {{-- Asymmetric Executive Split: Risk Radar (left) + Concentration Matrix (right) --}}
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
        {{-- Risk Radar Feed --}}
        <section class="desk-panel lg:col-span-7 flex flex-col overflow-hidden">
            <div class="px-5 py-4 border-b flex flex-wrap items-center justify-between gap-3" style="border-color: var(--border-subtle);">
                <div>
                    <h2>Risk Radar · {{ $scopeLabel }}</h2>
                    <p class="text-[13px] mt-0.5" style="color: var(--ink-muted);">
                        {{ $isSingleScope ? "Alerts scoped exclusively to {$scopeLabel}'s holdings, MFs & triggers" : 'Combined 3-PAN concentration limits, probation kill-switches, 50-DMA stops & momentum curls' }}
                    </p>
                </div>
                <div class="segmented">
                    @foreach([
                        'critical' => 'Critical ('.count($alerts['critical']).')',
                        'warning' => 'Watch ('.count($alerts['warning']).')',
                        'opportunity' => 'Setups ('.count($alerts['opportunity']).')',
                        'all' => 'All ('.count($alerts['all']).')',
                    ] as $k => $lbl)
                        <button
                            type="button"
                            wire:click="$set('alertFilter', '{{ $k }}')"
                            @class(['segmented-item', 'is-active' => $effectiveAlertFilter === $k])
                        >{{ $lbl }}</button>
                    @endforeach
                </div>
            </div>

            <div class="desk-divide-y max-h-[380px] overflow-y-auto">
                @forelse($filteredAlerts as $alert)
                    @php
                        $barColor = match($alert['severity']) {
                            'critical' => 'var(--negative)',
                            'warning' => 'var(--warning)',
                            default => 'var(--positive)',
                        };
                        $cid = $companyIdsBySymbol[$alert['symbol']] ?? null;
                    @endphp
                    <div class="px-5 py-3.5 flex items-start gap-3.5 hover:bg-[#F8F8F6] transition-colors">
                        <span class="w-1 self-stretch rounded-full shrink-0 mt-0.5" style="background-color: {{ $barColor }};"></span>
                        <div class="min-w-0 flex-1 space-y-0.5">
                            <div class="flex items-center justify-between gap-2">
                                <div class="flex items-center gap-2 min-w-0">
                                    @if($cid)
                                        <a href="{{ route('company', $cid) }}" class="text-[14px] font-medium hover:underline" style="color: var(--ink-primary);">{{ $alert['symbol'] }}</a>
                                    @else
                                        <span class="text-[14px] font-medium" style="color: var(--ink-primary);">{{ $alert['symbol'] }}</span>
                                    @endif
                                    <span class="text-[13px]" style="color: {{ $barColor }};">{{ $alert['category'] }}</span>
                                </div>
                            </div>
                            <p class="text-[14px]" style="color: var(--ink-primary);">{{ $alert['message'] }}</p>
                            <p class="text-[13px]" style="color: var(--ink-secondary);">{{ $alert['action'] }}</p>
                        </div>
                    </div>
                @empty
                    <div class="px-5 py-10 text-center text-[14px]" style="color: var(--ink-muted);">No alerts in this bucket.</div>
                @endforelse
            </div>
        </section>

        {{-- Concentration & Exposure Matrix --}}
        <section class="desk-panel lg:col-span-5 flex flex-col overflow-hidden">
            <div class="px-5 py-4 border-b flex flex-wrap items-center justify-between gap-2" style="border-color: var(--border-subtle);">
                <h2>{{ $isSingleScope ? 'Exposure · '.$scopeLabel : 'Concentration Matrix' }}</h2>
                <div class="segmented">
                    @foreach(['stocks' => 'Stocks', 'sectors' => 'Sectors', 'groups' => 'Groups', 'amc' => 'MF AMCs'] as $tabKey => $tabLbl)
                        <button
                            type="button"
                            wire:click="$set('exposureTab', '{{ $tabKey }}')"
                            @class(['segmented-item', 'is-active' => $exposureTab === $tabKey])
                        >{{ $tabLbl }}</button>
                    @endforeach
                </div>
            </div>

            <div class="p-5 space-y-3.5 flex-1">
                @if($exposureTab === 'stocks')
                    @foreach($snapshot['combined_stocks']->take(8) as $st)
                        <div class="space-y-1.5">
                            <div class="flex items-baseline justify-between gap-2 text-[14px]">
                                <div class="min-w-0 truncate">
                                    @if($st['company_id'])
                                        <a href="{{ route('company', $st['company_id']) }}" class="font-medium hover:underline" style="color: var(--ink-primary);">{{ $st['symbol'] }}</a>
                                    @else
                                        <span class="font-medium">{{ $st['symbol'] }}</span>
                                    @endif
                                    <span class="text-[13px] ml-1.5" style="color: var(--ink-muted);">
                                        {{ $isSingleScope ? $st['sector'] : count($st['owners']).' PAN' }}
                                    </span>
                                </div>
                                <div class="num shrink-0 font-medium" style="color: {{ $st['family_weight_pct'] >= 20 ? 'var(--negative)' : ($st['family_weight_pct'] >= 10 ? 'var(--warning)' : 'var(--ink-primary)') }};">
                                    {{ $this->formatInr($st['total_value_inr']) }}
                                    <span class="ml-1 text-[13px]" style="color: var(--ink-secondary);">{{ number_format($st['family_weight_pct'], 1) }}%</span>
                                </div>
                            </div>
                            <div class="w-full h-1.5 rounded-full overflow-hidden" style="background-color: var(--bg-subtle);">
                                <div
                                    class="h-full rounded-full"
                                    style="width: {{ min(100, $st['family_weight_pct']) }}%; background-color: {{ $st['family_weight_pct'] >= 20 ? 'var(--negative)' : ($st['family_weight_pct'] >= 10 ? 'var(--warning)' : 'var(--accent-primary)') }};"
                                ></div>
                            </div>
                        </div>
                    @endforeach
                @elseif($exposureTab === 'sectors')
                    @foreach($snapshot['sector_allocation']->take(8) as $sec)
                        <div class="space-y-1.5">
                            <div class="flex items-baseline justify-between gap-2 text-[14px]">
                                <span class="font-medium truncate">{{ $sec['label'] }}</span>
                                <span class="num shrink-0" style="color: var(--ink-secondary);">{{ $this->formatInr($sec['value_inr']) }} · {{ number_format($sec['weight_pct'], 1) }}%</span>
                            </div>
                            <div class="w-full h-1.5 rounded-full overflow-hidden" style="background-color: var(--bg-subtle);">
                                <div class="h-full rounded-full" style="width: {{ min(100, $sec['weight_pct']) }}%; background-color: var(--accent-primary);"></div>
                            </div>
                        </div>
                    @endforeach
                @elseif($exposureTab === 'groups')
                    @forelse($snapshot['group_exposure']->take(8) as $grp)
                        <div class="space-y-1.5">
                            <div class="flex items-baseline justify-between gap-2 text-[14px]">
                                <span class="font-medium truncate">{{ $grp['label'] }}</span>
                                <span class="num shrink-0" style="color: var(--ink-secondary);">{{ $this->formatInr($grp['value_inr']) }} · {{ number_format($grp['weight_pct'], 1) }}%</span>
                            </div>
                            <div class="text-[13px] truncate" style="color: var(--ink-muted);">{{ implode(', ', $grp['symbols']) }}</div>
                        </div>
                    @empty
                        <p class="text-[14px]" style="color: var(--ink-muted);">No overlapping corporate groups detected.</p>
                    @endforelse
                @else
                    @forelse($snapshot['amc_exposure'] as $amc)
                        <div class="space-y-1.5">
                            <div class="flex items-baseline justify-between gap-2 text-[14px]">
                                <span class="font-medium">{{ $amc['amc'] }}</span>
                                <span class="num" style="color: {{ $amc['mf_share_pct'] >= 40 ? 'var(--warning)' : 'var(--ink-secondary)' }};">
                                    {{ $this->formatInr($amc['value_inr']) }} · {{ number_format($amc['mf_share_pct'], 0) }}%
                                </span>
                            </div>
                            <div class="w-full h-1.5 rounded-full overflow-hidden" style="background-color: var(--bg-subtle);">
                                <div class="h-full rounded-full" style="width: {{ min(100, $amc['mf_share_pct']) }}%; background-color: {{ $amc['mf_share_pct'] >= 40 ? 'var(--warning)' : 'var(--accent-primary)' }};"></div>
                            </div>
                        </div>
                    @empty
                        <p class="text-[14px]" style="color: var(--ink-muted);">No mutual funds tracked.</p>
                    @endforelse
                @endif
            </div>
        </section>
    </div>

    {{-- Full-Width Direct Holdings & Live Technicals Ledger --}}
    <section class="space-y-3.5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3 flex-wrap">
                <h2>Direct Equity Holdings</h2>
                <div class="segmented overflow-x-auto max-w-full">
                    @foreach([
                        'all' => 'All ('.$snapshot['holdings']->count().')',
                        'probation' => 'Probation & frozen',
                        'trim' => 'Trim plan',
                        'stop_alert' => '50-DMA stops',
                        'opportunity' => 'MACD / support',
                    ] as $k => $lbl)
                        <button
                            type="button"
                            wire:click="$set('holdingFilter', '{{ $k }}')"
                            @class(['segmented-item', 'is-active' => $holdingFilter === $k])
                        >{{ $lbl }}</button>
                    @endforeach
                </div>
            </div>

            <input
                type="text"
                wire:model.live.debounce.250ms="search"
                placeholder="Filter symbol, sector, PAN…"
                class="desk-input w-64"
            />
        </div>

        <div class="desk-panel overflow-hidden">
            <div class="overflow-x-auto">
                <table class="desk-table">
                    <thead>
                        <tr>
                            <th class="text-left">Stock &amp; owner</th>
                            <th class="text-right">Value &amp; weight</th>
                            <th class="text-right">Live ₹ / avg</th>
                            <th class="text-right">Unrealized P&amp;L</th>
                            <th class="text-right">RSI(14)</th>
                            <th class="text-left">MACD</th>
                            <th class="text-right">vs 50-DMA</th>
                            <th class="text-right">vs 200-DMA</th>
                            <th class="text-right">Vol dry-up</th>
                            <th class="text-left">Guardrail</th>
                            <th class="text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($holdings as $h)
                            <tr>
                                <td>
                                    <div class="flex items-center gap-2">
                                        @if($h['company_id'])
                                            <a href="{{ route('company', $h['company_id']) }}" class="font-medium hover:underline" style="color: var(--ink-primary);">
                                                {{ $h['symbol'] }}
                                            </a>
                                        @else
                                            <span class="font-medium">{{ $h['symbol'] }}</span>
                                        @endif
                                        @if($h['is_estimated'])
                                            <span class="text-[12px] px-1.5 py-0.5 rounded" style="background-color: var(--warning-bg); color: var(--warning);" title="Estimated corpus — click Edit to enter exact demat qty & avg price">Est</span>
                                        @endif
                                    </div>
                                    <div class="text-[13px]" style="color: var(--ink-muted);">{{ $h['member_name'] }} · {{ $h['normalized_sector'] }}</div>
                                </td>

                                <td class="text-right num">
                                    <div class="font-medium">{{ $this->formatInr($h['market_value_inr']) }}</div>
                                    <div class="text-[13px]" style="color: var(--ink-muted);">
                                        {{ $isSingleScope ? number_format($h['member_weight_pct'], 1).'% book' : number_format($h['family_weight_pct'], 1).'% fam' }}
                                    </div>
                                </td>

                                <td class="text-right num">
                                    <div>{{ $h['live_price'] !== null ? '₹'.number_format($h['live_price'], 2) : '—' }}</div>
                                    <div class="text-[13px]" style="color: var(--ink-muted);">
                                        @if($h['avg_price'] !== null)
                                            Avg ₹{{ number_format($h['avg_price'], 1) }} ({{ number_format((float) $h['qty'], 0) }})
                                        @elseif($h['qty'] !== null)
                                            Qty {{ number_format($h['qty'], 0) }}
                                        @else
                                            Est corpus
                                        @endif
                                    </div>
                                </td>

                                <td class="text-right num">
                                    @if($h['unrealized_pnl_inr'] !== null)
                                        <div class="font-medium" style="color: {{ $h['unrealized_pnl_inr'] >= 0 ? 'var(--positive)' : 'var(--negative)' }};">
                                            {{ $h['unrealized_pnl_inr'] >= 0 ? '+' : '' }}{{ $this->formatInr($h['unrealized_pnl_inr']) }}
                                        </div>
                                        <div class="text-[13px]" style="color: {{ ($h['unrealized_pnl_pct'] ?? 0) >= 0 ? 'var(--positive)' : 'var(--negative)' }};">
                                            {{ ($h['unrealized_pnl_pct'] ?? 0) >= 0 ? '+' : '' }}{{ number_format((float) $h['unrealized_pnl_pct'], 1) }}%
                                        </div>
                                    @else
                                        <span style="color: var(--ink-muted);">—</span>
                                    @endif
                                </td>

                                <td class="text-right num">
                                    @if($h['rsi_14'] !== null)
                                        <span class="font-medium" style="color: {{ $h['rsi_14'] >= 70 ? 'var(--warning)' : ($h['rsi_14'] <= 32 ? 'var(--positive)' : 'var(--ink-primary)') }};">
                                            {{ number_format($h['rsi_14'], 1) }}
                                        </span>
                                    @else
                                        <span style="color: var(--ink-muted);">—</span>
                                    @endif
                                </td>

                                <td>
                                    @if($h['macd_curl'] === 'bullish_curl')
                                        <span class="text-[13px] font-medium" style="color: var(--positive);">Bullish curl</span>
                                    @elseif($h['macd_curl'] === 'bearish_curl')
                                        <span class="text-[13px] font-medium" style="color: var(--negative);">Bearish curl</span>
                                    @else
                                        <span class="text-[13px]" style="color: var(--ink-muted);">Neutral</span>
                                    @endif
                                </td>

                                <td class="text-right num">
                                    @if($h['distance_from_dma_50_pct'] !== null)
                                        @php
                                            [$fg50, $bg50] = match($h['trailing_stop_signal']) {
                                                'breached' => ['var(--negative)', 'var(--negative-bg)'],
                                                'watch' => ['var(--warning)', 'var(--warning-bg)'],
                                                default => ['var(--positive)', 'transparent'],
                                            };
                                        @endphp
                                        <span class="inline-block px-2 py-0.5 rounded font-medium text-[13px]" style="color: {{ $fg50 }}; background-color: {{ $bg50 }};">
                                            {{ $h['distance_from_dma_50_pct'] >= 0 ? '+' : '' }}{{ number_format($h['distance_from_dma_50_pct'], 1) }}%
                                        </span>
                                    @else
                                        <span style="color: var(--ink-muted);">—</span>
                                    @endif
                                </td>

                                <td class="text-right num">
                                    @if($h['distance_from_dma_200_pct'] !== null)
                                        <span style="color: {{ $h['distance_from_dma_200_pct'] >= 0 ? 'var(--positive)' : 'var(--negative)' }};">
                                            {{ $h['distance_from_dma_200_pct'] >= 0 ? '+' : '' }}{{ number_format($h['distance_from_dma_200_pct'], 1) }}%
                                        </span>
                                    @else
                                        <span style="color: var(--ink-muted);">—</span>
                                    @endif
                                </td>

                                <td class="text-right num">
                                    @if($h['volume_dryup_ratio'] !== null)
                                        <span style="color: {{ $h['volume_dryup_ratio'] <= 0.72 ? 'var(--accent-primary)' : 'var(--ink-secondary)' }}; font-weight: {{ $h['volume_dryup_ratio'] <= 0.72 ? '500' : '400' }};">
                                            {{ number_format($h['volume_dryup_ratio'], 2) }}x
                                        </span>
                                    @else
                                        <span style="color: var(--ink-muted);">—</span>
                                    @endif
                                </td>

                                <td>
                                    @php
                                        $stLower = strtolower($h['status']);
                                        [$sFg, $sBg] = match(true) {
                                            str_contains($stLower, 'probation') => ['var(--negative)', 'var(--negative-bg)'],
                                            str_contains($stLower, 'trim') || str_contains($stLower, 'exit') || str_contains($stLower, 'frozen') => ['var(--warning)', 'var(--warning-bg)'],
                                            str_contains($stLower, 'garp') || str_contains($stLower, 'star') => ['var(--positive)', 'var(--positive-bg)'],
                                            default => ['var(--ink-secondary)', 'var(--bg-subtle)'],
                                        };
                                    @endphp
                                    <span class="inline-block px-2 py-0.5 rounded text-[13px] whitespace-nowrap" style="color: {{ $sFg }}; background-color: {{ $sBg }};">
                                        {{ $this->formatStatus($h['status']) }}
                                    </span>
                                </td>

                                <td class="text-right">
                                    <button type="button" wire:click="openEdit({{ $h['id'] }})" class="text-[13px] font-medium hover:underline" style="color: var(--accent-primary);">
                                        Edit
                                    </button>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="11" class="py-10 text-center" style="color: var(--ink-muted);">No matching holdings.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    {{-- Mutual Funds & Regular -> Direct Hygiene --}}
    @if($mutualFunds->isNotEmpty())
        <section class="space-y-3">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2>Mutual Funds &amp; Direct Plan Hygiene</h2>
                <span class="text-[13px] font-medium num" style="color: var(--warning);">
                    Estimated Regular-plan fee drag: {{ $this->formatInr($t['estimated_annual_regular_ter_drag_inr']) }}/yr
                </span>
            </div>

            <div class="desk-panel overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="desk-table">
                        <thead>
                            <tr>
                                <th class="text-left">Fund &amp; owner</th>
                                <th class="text-left">AMC</th>
                                <th class="text-left">Plan</th>
                                <th class="text-right">Value</th>
                                <th class="text-right">Unrealized gain</th>
                                <th class="text-right">Monthly SIP</th>
                                <th class="text-left">Planned action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($mutualFunds as $mf)
                                <tr>
                                    <td>
                                        <div class="font-medium">{{ $mf['name'] }}</div>
                                        <div class="text-[13px]" style="color: var(--ink-muted);">{{ $mf['member_name'] }}</div>
                                    </td>
                                    <td style="color: var(--ink-secondary);">{{ $mf['amc'] }}</td>
                                    <td>
                                        <span class="inline-block px-2 py-0.5 rounded text-[13px] font-medium capitalize"
                                            style="color: {{ $mf['plan'] === 'regular' ? 'var(--warning)' : 'var(--positive)' }}; background-color: {{ $mf['plan'] === 'regular' ? 'var(--warning-bg)' : 'var(--positive-bg)' }};">
                                            {{ $mf['plan'] }}
                                        </span>
                                    </td>
                                    <td class="text-right num font-medium">{{ $this->formatInr($mf['value_inr']) }}</td>
                                    <td class="text-right num" style="color: {{ $mf['gain_inr'] >= 0 ? 'var(--positive)' : 'var(--negative)' }};">
                                        {{ $mf['gain_inr'] != 0 ? ($mf['gain_inr'] > 0 ? '+' : '').$this->formatInr($mf['gain_inr']) : '—' }}
                                    </td>
                                    <td class="text-right num">{{ $mf['sip_inr'] > 0 ? '₹'.number_format($mf['sip_inr']) : 'Stopped' }}</td>
                                    <td class="text-[13px]" style="color: var(--ink-secondary);">{{ str_replace('_', ' ', (string) $mf['action']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
    @endif

    {{-- Inline Quick-Edit Modal --}}
    @if($editingHoldingId)
        <div class="fixed inset-0 z-50 bg-black/35 backdrop-blur-[2px] flex items-center justify-center p-4">
            <div class="desk-panel shadow-2xl max-w-md w-full p-6 space-y-5">
                <div class="flex items-center justify-between">
                    <h2>Edit {{ $editSymbol }}</h2>
                    <button type="button" wire:click="closeEdit" class="text-xl px-1" style="color: var(--ink-muted);">×</button>
                </div>

                <div class="grid grid-cols-2 gap-3.5 text-[13px]">
                    <label class="space-y-1">
                        <span style="color: var(--ink-secondary);">Exact quantity</span>
                        <input type="number" step="any" wire:model="editQty" class="desk-input w-full" />
                    </label>
                    <label class="space-y-1">
                        <span style="color: var(--ink-secondary);">LT eligible quantity</span>
                        <input type="number" step="any" wire:model="editLtQty" class="desk-input w-full" />
                    </label>
                    <label class="space-y-1">
                        <span style="color: var(--ink-secondary);">Average buy price (₹)</span>
                        <input type="number" step="any" wire:model="editAvgPrice" class="desk-input w-full" />
                    </label>
                    <label class="space-y-1">
                        <span style="color: var(--ink-secondary);">Est. corpus value (₹)</span>
                        <input type="number" step="any" wire:model="editEstValue" class="desk-input w-full" />
                    </label>
                </div>

                <label class="block space-y-1 text-[13px]">
                    <span style="color: var(--ink-secondary);">Guardrail status</span>
                    <input type="text" wire:model="editStatus" class="desk-input w-full" />
                </label>

                <label class="block space-y-1 text-[13px]">
                    <span style="color: var(--ink-secondary);">Private notes</span>
                    <textarea wire:model="editNotes" rows="2" class="desk-textarea w-full"></textarea>
                </label>

                <div class="flex justify-end gap-2.5 pt-2 border-t" style="border-color: var(--border-subtle);">
                    <button type="button" wire:click="closeEdit" class="desk-btn-secondary">Cancel</button>
                    <button type="button" wire:click="saveHoldingEdit" class="desk-btn-primary">Save changes</button>
                </div>
            </div>
        </div>
    @endif
</div>
