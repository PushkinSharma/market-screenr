<?php

use App\Models\Company;
use App\Models\Family\AlphaExperiment;
use App\Services\Family\AlphaLedgerService;
use App\Services\Family\FamilyDatabaseManager;
use App\Services\Family\FamilyImportService;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('components.layouts.app', ['title' => 'Alpha Lab 2027'])] class extends Component
{
    public string $statusFilter = 'all';
    public bool $showAddForm = false;

    public ?int $memberId = null;
    public string $symbol = '';
    public string $sleeve = 'stage2_momentum';
    public string $status = 'paper';
    public string $entryDate = '';
    public string $entryPrice = '';
    public string $capitalInr = '100000';
    public string $qty = '';
    public string $broker = 'zerodha';
    public string $stopLossPrice = '';
    public string $trailingStopMode = 'dma_50';
    public string $targetPrice = '';
    public string $catalyst = '';
    public string $thesis = '';

    public ?int $closingId = null;
    public string $closeSymbol = '';
    public string $closePrice = '';
    public string $closeDate = '';
    public string $closeStatus = 'closed';
    public string $closeReason = 'Target hit / thesis played out';
    public string $closeCosts = '0';
    public string $closePostMortem = '';

    public ?string $flashMessage = null;
    public string $flashType = 'success';

    public function mount(AlphaLedgerService $ledger): void
    {
        $data = $ledger->dashboard();
        $this->memberId = $data['members']->first()?->id;
        $this->entryDate = today()->toDateString();
        $this->closeDate = today()->toDateString();

        $prefillSymbol = strtoupper(trim((string) request()->query('symbol', '')));
        if ($prefillSymbol !== '') {
            $this->showAddForm = true;
            $this->statusFilter = 'paper';
            $this->status = 'paper';
            $this->symbol = $prefillSymbol;
            $this->capitalInr = '100000';
            $company = Company::query()->with('latestMetric')->where('symbol', $prefillSymbol)->first();
            if ($company?->latestMetric) {
                $m = $company->latestMetric;
                $price = $m->current_price ? (float) $m->current_price : null;
                $dist50 = $m->distance_from_dma_50_pct !== null ? (float) $m->distance_from_dma_50_pct : null;
                $rsi = $m->rsi_14 !== null ? (float) $m->rsi_14 : null;

                // Automatically label extended stocks (> +8% above 50-DMA or RSI > 68) as Chased Breakout
                $this->sleeve = (($dist50 !== null && $dist50 > 8.0) || ($rsi !== null && $rsi > 68.0))
                    ? 'chased_breakout'
                    : 'stage2_momentum';

                if ($price !== null && $price > 0) {
                    $this->entryPrice = (string) round($price, 2);
                    $this->qty = (string) max(1, (int) floor(100000 / $price));
                }
                if ($m->dma_50) {
                    $this->stopLossPrice = (string) round((float) $m->dma_50, 2);
                } elseif ($price !== null) {
                    $this->stopLossPrice = (string) round($price * 0.90, 2);
                }
            }
        }
    }

    public function updatedCapitalInr(): void
    {
        if (is_numeric($this->capitalInr) && (float) $this->capitalInr > 0 && is_numeric($this->entryPrice) && (float) $this->entryPrice > 0) {
            $this->qty = (string) max(1, (int) floor((float) $this->capitalInr / (float) $this->entryPrice));
        }
    }

    public function updatedEntryPrice(): void
    {
        if (is_numeric($this->capitalInr) && (float) $this->capitalInr > 0 && is_numeric($this->entryPrice) && (float) $this->entryPrice > 0) {
            $this->qty = (string) max(1, (int) floor((float) $this->capitalInr / (float) $this->entryPrice));
        }
    }

    public function updatedQty(): void
    {
        if (is_numeric($this->qty) && (float) $this->qty > 0 && is_numeric($this->entryPrice) && (float) $this->entryPrice > 0) {
            $this->capitalInr = (string) round((float) $this->qty * (float) $this->entryPrice, 0);
        }
    }

    public function addExperiment(AlphaLedgerService $ledger): void
    {
        $missing = [];
        if (! $this->memberId) {
            $missing[] = 'PAN member';
        }
        if (trim($this->symbol) === '') {
            $missing[] = 'Symbol';
        }
        if (! is_numeric($this->entryPrice) || (float) $this->entryPrice <= 0) {
            $missing[] = 'Entry price';
        }

        // Derive quantity cleanly from Hypothetical Capital if quantity was left blank
        if ((trim((string) $this->qty) === '' || ! is_numeric($this->qty)) && is_numeric($this->capitalInr) && (float) $this->capitalInr > 0 && is_numeric($this->entryPrice) && (float) $this->entryPrice > 0) {
            $this->qty = (string) max(1, (int) floor((float) $this->capitalInr / (float) $this->entryPrice));
        }

        if (! is_numeric($this->qty) || (float) $this->qty <= 0) {
            $missing[] = 'Hypothetical capital or Quantity';
        }

        if (! empty($missing)) {
            $this->flashType = 'error';
            $this->flashMessage = 'Please fill in: '.implode(', ', $missing).'.';

            return;
        }

        $exp = $ledger->createExperiment([
            'family_member_id' => $this->memberId,
            'symbol' => $this->symbol,
            'sleeve' => $this->sleeve,
            'status' => $this->status,
            'entry_date' => $this->entryDate ?: today()->toDateString(),
            'entry_price' => (float) $this->entryPrice,
            'qty' => (float) $this->qty,
            'broker' => $this->broker,
            'stop_loss_price' => $this->stopLossPrice,
            'trailing_stop_mode' => $this->trailingStopMode,
            'target_price' => $this->targetPrice,
            'catalyst' => trim($this->catalyst) ?: null,
            'thesis' => trim($this->thesis) ?: null,
        ]);

        $savedAsPaper = in_array($exp->status, ['paper', 'watchlist'], true);
        $this->statusFilter = $savedAsPaper ? 'paper' : 'open';

        $this->symbol = '';
        $this->entryPrice = '';
        $this->capitalInr = '100000';
        $this->qty = '';
        $this->stopLossPrice = '';
        $this->targetPrice = '';
        $this->catalyst = '';
        $this->thesis = '';
        $this->showAddForm = false;
        $this->flashType = 'success';
        $this->flashMessage = $savedAsPaper
            ? "Started Paper / What-If test for {$exp->symbol} (₹".number_format((float) $exp->capital_deployed_inr, 0).' hypothetical — tracked live vs Nifty 500).'
            : "Logged real trade for {$exp->symbol} into Alpha Lab 2027 (anchored to {$exp->benchmark_symbol}).";
    }

    public function convertPaperToReal(int $id): void
    {
        $exp = AlphaExperiment::query()->find($id);
        if (! $exp) {
            return;
        }

        $exp->update(['status' => 'open']);
        $this->statusFilter = 'open';
        $this->flashType = 'success';
        $this->flashMessage = "Converted {$exp->symbol} from Paper Test to a Real Open Trade.";
    }

    public function openCloseModal(int $id): void
    {
        $exp = AlphaExperiment::query()->find($id);
        if (! $exp) {
            return;
        }

        $this->closingId = $exp->id;
        $this->closeSymbol = $exp->symbol;
        $live = Company::query()->with('latestMetric')->where('symbol', $exp->symbol)->first()?->latestMetric?->current_price;
        $this->closePrice = (string) round((float) ($live ?? $exp->entry_price), 2);
        $this->closeDate = today()->toDateString();
        $this->closeStatus = 'closed';
        $this->closeReason = 'Target hit / thesis played out';
        $this->closeCosts = '0';
        $this->closePostMortem = '';
    }

    public function confirmClose(AlphaLedgerService $ledger): void
    {
        if (! $this->closingId || ! is_numeric($this->closePrice)) {
            return;
        }

        $exp = AlphaExperiment::query()->find($this->closingId);
        if (! $exp) {
            return;
        }

        $ledger->closeExperiment(
            experiment: $exp,
            exitPrice: (float) $this->closePrice,
            exitDate: $this->closeDate ?: today()->toDateString(),
            reason: trim($this->closeReason) ?: 'Closed',
            brokerageAndTaxesInr: is_numeric($this->closeCosts) ? (float) $this->closeCosts : 0.0,
            status: $this->closeStatus,
            postMortem: trim($this->closePostMortem) ?: null,
        );

        $this->closingId = null;
        $this->flashType = 'success';
        $this->flashMessage = "Closed {$exp->symbol} and locked realized net alpha vs Nifty 500.";
    }

    public function deleteExperiment(int $id): void
    {
        AlphaExperiment::query()->whereKey($id)->delete();
    }

    public function seedRecentCohort(FamilyDatabaseManager $db, FamilyImportService $importer): void
    {
        $path = $db->hasPrivateHoldingsFile() ? $db->privateHoldingsPath() : $db->demoHoldingsPath();
        $importer->import($path, null, copyToPrivate: false, seedAlphaCohort: true);
        $this->flashType = 'success';
        $this->flashMessage = 'Seeded recent GARP and satellite holdings into Alpha Lab 2027.';
    }

    public function with(AlphaLedgerService $ledger): array
    {
        $data = $ledger->dashboard();
        $rows = $data['rows'];

        if ($this->statusFilter === 'open') {
            $rows = $rows->whereIn('status', ['open', 'partial_exit'])->values();
        } elseif ($this->statusFilter === 'closed') {
            $rows = $rows->whereIn('status', ['closed', 'stopped_out'])->values();
        } elseif ($this->statusFilter === 'paper') {
            $rows = $rows->where('is_paper', true)->values();
        }

        return ['data' => $data, 'rows' => $rows];
    }

    public function sleeveLabel(string $sleeve): string
    {
        return match ($sleeve) {
            'chased_breakout' => 'Chased breakout',
            'stage2_momentum' => 'Disciplined momentum',
            'pullback_support' => 'Pullback @ support',
            'garp_catalyst' => 'GARP catalyst',
            'special_situation' => 'Special situation',
            default => str_replace('_', ' ', $sleeve),
        };
    }

    public function formatInr(?float $amount): string
    {
        if ($amount === null) { return '—'; }
        $sign = $amount < 0 ? '-' : '';
        $abs = abs($amount);
        if ($abs >= 10000000) { return $sign.'₹'.number_format($abs / 10000000, 2).' Cr'; }
        if ($abs >= 100000) { return $sign.'₹'.number_format($abs / 100000, 2).' L'; }

        return $sign.'₹'.number_format($abs, 0);
    }
};
?>

<div class="space-y-7">
    {{-- Masthead --}}
    <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-4">
        <div>
            <h1>2027 Alpha Lab</h1>
            <p class="text-[14px] mt-1" style="color: var(--ink-secondary);">
                Tactical GARP, catalyst &amp; Stage-2 momentum experiments measured net of costs against Nifty 500 ({{ $data['goal']['benchmark_symbol'] }})
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2.5">
            <button type="button" wire:click="seedRecentCohort" class="desk-btn-secondary">Seed recent cohort</button>
            <button type="button" wire:click="$toggle('showAddForm')" class="desk-btn-primary">
                {{ $showAddForm ? 'Hide entry form' : '+ Log Paper / Real Trade' }}
            </button>
        </div>
    </div>

    @if($flashMessage)
        <div
            class="rounded-lg px-4 py-3 text-[14px] flex items-center justify-between border"
            style="background-color: {{ $flashType === 'error' ? 'var(--negative-bg)' : 'var(--positive-bg)' }}; border-color: var(--border-subtle); color: {{ $flashType === 'error' ? 'var(--negative)' : 'var(--positive)' }};"
        >
            <span>{{ $flashMessage }}</span>
            <button type="button" wire:click="$set('flashMessage', null)">×</button>
        </div>
    @endif

    {{-- 2027 Real-Money Alpha Goal Scoreboard --}}
    @php
        $sb = $data['scoreboard'];
        $psb = $data['paper_scoreboard'];
    @endphp
    <section class="desk-panel overflow-hidden">
        <div class="p-6 space-y-4">
            <div class="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <div class="text-[13px]" style="color: var(--ink-secondary);">Real trades · Cumulative net alpha vs Nifty 500</div>
                    <div class="flex items-baseline gap-3 mt-1">
                        <span class="text-[30px] font-medium num tracking-tight" style="font-family: var(--font-display); color: {{ $sb['total_net_alpha_inr'] >= 0 ? 'var(--positive)' : 'var(--negative)' }};">
                            {{ $sb['total_net_alpha_inr'] >= 0 ? '+' : '' }}{{ $this->formatInr($sb['total_net_alpha_inr']) }}
                        </span>
                        <span class="text-[14px] num" style="color: var(--ink-muted);">
                            of {{ $this->formatInr($sb['target_min_inr']) }} – {{ $this->formatInr($sb['target_stretch_inr']) }} target
                        </span>
                    </div>
                </div>
                <div class="text-right text-[13px] num" style="color: var(--ink-secondary);">
                    <div>Nifty 500 live: <strong style="color: var(--ink-primary);">{{ $data['benchmark_latest'] ? number_format($data['benchmark_latest'], 1) : 'Not synced' }}</strong></div>
                    <div style="color: var(--ink-muted);">{{ $sb['progress_min_pct'] }}% of base target</div>
                </div>
            </div>

            <div class="w-full h-2.5 rounded-full overflow-hidden" style="background-color: var(--bg-subtle);">
                <div class="h-full rounded-full" style="width: {{ max(1, $sb['progress_min_pct']) }}%; background-color: var(--accent-primary);"></div>
            </div>
        </div>

        <div class="grid grid-cols-2 lg:grid-cols-5 border-t desk-divide-lg-x" style="border-color: var(--border-subtle); background-color: #FAFBF9;">
            <div class="p-4">
                <div class="text-[13px]" style="color: var(--ink-muted);">Realized / open alpha</div>
                <div class="text-[16px] font-medium num mt-0.5">{{ $this->formatInr($sb['realized_alpha_inr']) }} / {{ $this->formatInr($sb['open_alpha_inr']) }}</div>
            </div>
            <div class="p-4">
                <div class="text-[13px]" style="color: var(--ink-muted);">Total gross P&amp;L</div>
                <div class="text-[16px] font-medium num mt-0.5" style="color: {{ $sb['total_gross_pnl_inr'] >= 0 ? 'var(--positive)' : 'var(--negative)' }};">
                    {{ $sb['total_gross_pnl_inr'] >= 0 ? '+' : '' }}{{ $this->formatInr($sb['total_gross_pnl_inr']) }}
                </div>
            </div>
            <div class="p-4">
                <div class="text-[13px]" style="color: var(--ink-muted);">Active real capital</div>
                <div class="text-[16px] font-medium num mt-0.5">{{ $this->formatInr($sb['active_capital_inr']) }}</div>
            </div>
            <div class="p-4">
                <div class="text-[13px]" style="color: var(--ink-muted);">Hit rate &amp; avg alpha</div>
                <div class="text-[16px] font-medium num mt-0.5">
                    {{ $sb['win_rate_pct'] !== null ? $sb['win_rate_pct'].'%' : '—' }}
                    @if($sb['avg_alpha_pct'] !== null)
                        <span class="text-[13px]" style="color: {{ $sb['avg_alpha_pct'] >= 0 ? 'var(--positive)' : 'var(--negative)' }};">({{ $sb['avg_alpha_pct'] >= 0 ? '+' : '' }}{{ $sb['avg_alpha_pct'] }}%)</span>
                    @endif
                </div>
            </div>
            <div class="p-4 col-span-2 lg:col-span-1">
                <div class="text-[13px]" style="color: var(--ink-muted);">Trailing stop alerts</div>
                <div class="text-[16px] font-medium num mt-0.5" style="color: {{ $sb['stop_alerts_count'] > 0 ? 'var(--negative)' : 'var(--positive)' }};">
                    {{ $sb['stop_alerts_count'] }} active
                </div>
            </div>
        </div>
    </section>

    {{-- Paper Trade / "What-If" Lab Scoreboard (Strictly isolated from Real Money) --}}
    @if($psb['count'] > 0 || $statusFilter === 'paper')
        <section class="desk-panel overflow-hidden">
            <div class="px-5 py-4 border-b flex flex-wrap items-center justify-between gap-2" style="border-color: var(--border-subtle); background-color: #FAFBF9;">
                <div>
                    <h2>Paper Trade &amp; "What-If" Lab</h2>
                    <p class="text-[13px] mt-0.5" style="color: var(--ink-secondary);">
                        Hypothetical capital tests tracked live vs. Nifty 500 — zero real money, kept separate from your family portfolio.
                    </p>
                </div>
                <span class="text-[13px] num font-medium" style="color: var(--info);">{{ $psb['count'] }} paper test(s)</span>
            </div>

            <div class="grid grid-cols-2 lg:grid-cols-4 desk-divide-lg-x">
                <div class="p-4">
                    <div class="text-[13px]" style="color: var(--ink-muted);">Hypothetical capital tested</div>
                    <div class="text-[18px] font-medium num mt-0.5">{{ $this->formatInr($psb['capital_tested_inr']) }}</div>
                </div>
                <div class="p-4">
                    <div class="text-[13px]" style="color: var(--ink-muted);">What would have happened (P&amp;L)</div>
                    <div class="text-[18px] font-medium num mt-0.5" style="color: {{ $psb['gross_pnl_inr'] >= 0 ? 'var(--positive)' : 'var(--negative)' }};">
                        {{ $psb['gross_pnl_inr'] >= 0 ? '+' : '' }}{{ $this->formatInr($psb['gross_pnl_inr']) }}
                        @if($psb['gross_return_pct'] !== null)
                            <span class="text-[13px]">({{ $psb['gross_return_pct'] >= 0 ? '+' : '' }}{{ $psb['gross_return_pct'] }}%)</span>
                        @endif
                    </div>
                </div>
                <div class="p-4">
                    <div class="text-[13px]" style="color: var(--ink-muted);">Paper alpha vs Nifty 500</div>
                    <div class="text-[18px] font-medium num mt-0.5" style="color: {{ $psb['net_alpha_inr'] >= 0 ? 'var(--positive)' : 'var(--negative)' }};">
                        {{ $psb['net_alpha_inr'] >= 0 ? '+' : '' }}{{ $this->formatInr($psb['net_alpha_inr']) }}
                    </div>
                </div>
                <div class="p-4">
                    <div class="text-[13px]" style="color: var(--ink-muted);">Chased vs Disciplined tests</div>
                    <div class="text-[13px] num mt-1 space-y-0.5">
                        <div style="color: var(--warning);">
                            Chased ({{ $psb['chased']['count'] }}):
                            <strong class="font-medium">{{ $psb['chased']['count'] > 0 ? ($psb['chased']['gross_pnl_inr'] >= 0 ? '+' : '').$this->formatInr($psb['chased']['gross_pnl_inr']) : '—' }}</strong>
                        </div>
                        <div style="color: var(--positive);">
                            Disciplined ({{ $psb['disciplined']['count'] }}):
                            <strong class="font-medium">{{ $psb['disciplined']['count'] > 0 ? ($psb['disciplined']['gross_pnl_inr'] >= 0 ? '+' : '').$this->formatInr($psb['disciplined']['gross_pnl_inr']) : '—' }}</strong>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    @endif

    {{-- Collapsible Log New Pick Form --}}
    @if($showAddForm)
        <section class="desk-panel p-6 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2>{{ $status === 'paper' ? 'Start Paper Trade ("What-If" Experiment)' : 'Log Real Alpha Lab Trade' }}</h2>
                    <p class="text-[13px] mt-0.5" style="color: var(--ink-secondary);">
                        Type any hypothetical rupee amount (e.g. ₹1,00,000) — shares calculate automatically and track live against Nifty 500.
                    </p>
                </div>
                <span class="px-2.5 py-1 rounded text-[12px] font-medium" style="background-color: {{ $status === 'paper' ? 'var(--info-bg)' : 'var(--positive-bg)' }}; color: {{ $status === 'paper' ? 'var(--info)' : 'var(--positive)' }};">
                    {{ $status === 'paper' ? 'Paper test · ₹0 real money' : 'Real demat position' }}
                </span>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-6 gap-3.5 text-[13px]">
                <label class="space-y-1 col-span-2">
                    <span style="color: var(--ink-secondary);">Mode</span>
                    <select wire:model.live="status" class="desk-input w-full">
                        <option value="paper">Paper Trade (What-If — no real money)</option>
                        <option value="open">Real Trade (Actually bought in demat)</option>
                    </select>
                </label>
                <label class="space-y-1">
                    <span style="color: var(--ink-secondary);">Symbol (NSE)</span>
                    <input type="text" wire:model="symbol" placeholder="e.g. FINEORG" class="desk-input w-full uppercase" />
                </label>
                <label class="space-y-1 col-span-2">
                    <span style="color: var(--ink-secondary);">Experiment style</span>
                    <select wire:model="sleeve" class="desk-input w-full">
                        <option value="chased_breakout">Chased breakout (testing FOMO)</option>
                        <option value="stage2_momentum">Disciplined momentum (5/5 rules)</option>
                        <option value="pullback_support">Pullback at support</option>
                        <option value="garp_catalyst">GARP / Fundamental catalyst</option>
                    </select>
                </label>
                <label class="space-y-1">
                    <span style="color: var(--ink-secondary);">PAN / Bucket</span>
                    <select wire:model="memberId" class="desk-input w-full">
                        @foreach($data['members'] as $m)
                            <option value="{{ $m->id }}">{{ $m->name }}</option>
                        @endforeach
                    </select>
                </label>

                <label class="space-y-1">
                    <span style="color: var(--ink-secondary);">{{ $status === 'paper' ? 'Hypothetical capital (₹)' : 'Capital deployed (₹)' }}</span>
                    <input type="number" step="10000" wire:model.live.debounce.250ms="capitalInr" placeholder="100000" class="desk-input w-full num" />
                </label>
                <label class="space-y-1">
                    <span style="color: var(--ink-secondary);">Entry price (₹)</span>
                    <input type="number" step="any" wire:model.live.debounce.250ms="entryPrice" class="desk-input w-full num" />
                </label>
                <label class="space-y-1">
                    <span style="color: var(--ink-secondary);">Quantity (auto)</span>
                    <input type="number" step="any" wire:model.live.debounce.250ms="qty" placeholder="Auto" class="desk-input w-full num" />
                </label>
                <label class="space-y-1">
                    <span style="color: var(--ink-secondary);">Stop-loss (₹)</span>
                    <input type="number" step="any" wire:model="stopLossPrice" class="desk-input w-full num" />
                </label>
                <label class="space-y-1">
                    <span style="color: var(--ink-secondary);">Trailing rule</span>
                    <select wire:model="trailingStopMode" class="desk-input w-full">
                        <option value="dma_50">Trail 50-DMA</option>
                        <option value="dma_20">Trail 20-DMA</option>
                        <option value="fixed">Fixed stop</option>
                    </select>
                </label>
                <label class="space-y-1">
                    <span style="color: var(--ink-secondary);">Entry date</span>
                    <input type="date" wire:model="entryDate" class="desk-input w-full" />
                </label>

                <label class="space-y-1 col-span-2">
                    <span style="color: var(--ink-secondary);">Target price (₹ · optional)</span>
                    <input type="number" step="any" wire:model="targetPrice" class="desk-input w-full num" />
                </label>
                <label class="space-y-1 col-span-4">
                    <span style="color: var(--ink-secondary);">Hypothesis / notes</span>
                    <input type="text" wire:model="thesis" placeholder="e.g. Testing what happens if I chase FINEORG at RSI 82 vs waiting for dip" class="desk-input w-full" />
                </label>
            </div>
            <div class="flex justify-end gap-2.5 pt-2 border-t" style="border-color: var(--border-subtle);">
                <button type="button" wire:click="$set('showAddForm', false)" class="desk-btn-secondary">Cancel</button>
                <button type="button" wire:click="addExperiment" class="desk-btn-primary">
                    {{ $status === 'paper' ? 'Save Paper Experiment' : 'Save Real Trade' }}
                </button>
            </div>
        </section>
    @endif

    {{-- Experiment Ledger --}}
    <section class="space-y-3.5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2>Experiment Ledger</h2>
            <div class="segmented">
                @foreach([
                    'all' => 'All ('.$data['rows']->count().')',
                    'open' => 'Real Trades ('.$sb['open_count'].')',
                    'paper' => 'Paper / What-If ('.$psb['count'].')',
                    'closed' => 'Closed ('.$sb['closed_count'].')',
                ] as $k => $lbl)
                    <button type="button" wire:click="$set('statusFilter', '{{ $k }}')" @class(['segmented-item', 'is-active' => $statusFilter === $k])>{{ $lbl }}</button>
                @endforeach
            </div>
        </div>

        <div class="desk-panel overflow-hidden">
            <div class="overflow-x-auto">
                <table class="desk-table">
                    <thead>
                        <tr>
                            <th class="text-left">Pick &amp; style</th>
                            <th class="text-right">Capital</th>
                            <th class="text-right">Entry → live</th>
                            <th class="text-right">Stock vs N500</th>
                            <th class="text-right">Net alpha (₹)</th>
                            <th class="text-right">Effective stop / R</th>
                            <th class="text-left">Hypothesis</th>
                            <th class="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($rows as $row)
                            <tr>
                                <td>
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        @if($row['company_id'])
                                            <a href="{{ route('company', $row['company_id']) }}" class="font-medium hover:underline" style="color: var(--ink-primary);">{{ $row['symbol'] }}</a>
                                        @else
                                            <span class="font-medium">{{ $row['symbol'] }}</span>
                                        @endif
                                        @if($row['is_paper'])
                                            <span class="text-[12px] px-1.5 py-0.5 rounded font-medium whitespace-nowrap" style="background-color: var(--info-bg); color: var(--info);">Paper</span>
                                        @endif
                                        <span class="text-[12px] px-2 py-0.5 rounded whitespace-nowrap" style="background-color: {{ $row['sleeve'] === 'chased_breakout' ? 'var(--warning-bg)' : 'var(--bg-subtle)' }}; color: {{ $row['sleeve'] === 'chased_breakout' ? 'var(--warning)' : 'var(--ink-secondary)' }};">{{ $this->sleeveLabel($row['sleeve']) }}</span>
                                    </div>
                                    <div class="text-[13px]" style="color: var(--ink-muted);">{{ $row['member_name'] }} · {{ $row['entry_date'] }}{{ $row['is_paper'] ? ' · What-If' : ' · '.$row['broker'] }}</div>
                                </td>
                                <td class="text-right num">
                                    <div class="font-medium">{{ $this->formatInr($row['capital_deployed_inr']) }}</div>
                                    <div class="text-[13px]" style="color: var(--ink-muted);">{{ number_format($row['qty'], 0) }} sh</div>
                                </td>
                                <td class="text-right num whitespace-nowrap">
                                    <div>₹{{ number_format($row['entry_price'], 0) }} → ₹{{ number_format($row['effective_price'], 0) }}</div>
                                    <div class="text-[13px]" style="color: {{ $row['gross_pnl_inr'] >= 0 ? 'var(--positive)' : 'var(--negative)' }};">
                                        {{ $row['gross_pnl_inr'] >= 0 ? '+' : '' }}{{ $this->formatInr($row['gross_pnl_inr']) }}
                                    </div>
                                </td>
                                <td class="text-right num">
                                    <div class="font-medium" style="color: {{ $row['stock_return_pct'] >= 0 ? 'var(--positive)' : 'var(--negative)' }};">
                                        {{ $row['stock_return_pct'] >= 0 ? '+' : '' }}{{ number_format($row['stock_return_pct'], 1) }}%
                                    </div>
                                    <div class="text-[13px]" style="color: var(--ink-muted);">N500 {{ $row['benchmark_return_pct'] >= 0 ? '+' : '' }}{{ number_format($row['benchmark_return_pct'], 1) }}%</div>
                                </td>
                                <td class="text-right num">
                                    <div class="font-medium" style="color: {{ $row['net_alpha_inr'] >= 0 ? 'var(--positive)' : 'var(--negative)' }};">
                                        {{ $row['net_alpha_inr'] >= 0 ? '+' : '' }}{{ $this->formatInr($row['net_alpha_inr']) }}
                                    </div>
                                    <div class="text-[13px]" style="color: {{ $row['alpha_pct'] >= 0 ? 'var(--positive)' : 'var(--negative)' }};">
                                        α {{ $row['alpha_pct'] >= 0 ? '+' : '' }}{{ number_format($row['alpha_pct'], 1) }}%
                                    </div>
                                </td>
                                <td class="text-right num">
                                    @if($row['effective_stop_price'])
                                        @php
                                            [$stFg, $stBg] = match($row['stop_alert']) {
                                                'breached' => ['var(--negative)', 'var(--negative-bg)'],
                                                'near' => ['var(--warning)', 'var(--warning-bg)'],
                                                default => ['var(--ink-primary)', 'transparent'],
                                            };
                                        @endphp
                                        <span class="px-2 py-0.5 rounded font-medium text-[13px]" style="color: {{ $stFg }}; background-color: {{ $stBg }};">₹{{ number_format($row['effective_stop_price'], 1) }}</span>
                                    @else
                                        <span style="color: var(--ink-muted);">—</span>
                                    @endif
                                    @if($row['r_multiple'] !== null)
                                        <div class="text-[13px]" style="color: var(--ink-muted);">{{ number_format($row['r_multiple'], 1) }}R</div>
                                    @endif
                                </td>
                                <td class="text-[13px] max-w-[220px] truncate" style="color: var(--ink-secondary);" title="{{ $row['thesis'] }}">
                                    {{ $row['thesis'] ?: '—' }}
                                </td>
                                <td class="text-right space-x-3 text-[13px] whitespace-nowrap">
                                    @if($row['is_paper'])
                                        <button type="button" wire:click="convertPaperToReal({{ $row['id'] }})" class="font-medium hover:underline cursor-pointer" style="color: var(--info);" title="Convert this paper test into a real demat trade">Make Real</button>
                                    @endif
                                    @if(! $row['is_closed'])
                                        <button type="button" wire:click="openCloseModal({{ $row['id'] }})" class="font-medium hover:underline cursor-pointer" style="color: var(--accent-primary);">Close</button>
                                    @else
                                        <span class="capitalize" style="color: var(--ink-muted);">{{ str_replace('_', ' ', $row['status']) }}</span>
                                    @endif
                                    <button type="button" wire:click="deleteExperiment({{ $row['id'] }})" class="cursor-pointer" style="color: var(--ink-muted);">Remove</button>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="8" class="py-10 text-center" style="color: var(--ink-muted);">
                                    No 2027 Alpha Lab picks logged yet. Click <strong>Log new pick</strong> or <strong>Seed recent cohort</strong>.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    {{-- Close Experiment Modal --}}
    @if($closingId)
        <div class="fixed inset-0 z-50 bg-black/35 backdrop-blur-[2px] flex items-center justify-center p-4">
            <div class="desk-panel shadow-2xl max-w-md w-full p-6 space-y-5">
                <div class="flex items-center justify-between">
                    <h2>Close {{ $closeSymbol }}</h2>
                    <button type="button" wire:click="$set('closingId', null)" class="text-xl px-1" style="color: var(--ink-muted);">×</button>
                </div>
                <div class="grid grid-cols-2 gap-3.5 text-[13px]">
                    <label class="space-y-1">
                        <span style="color: var(--ink-secondary);">Exit price (₹)</span>
                        <input type="number" step="any" wire:model="closePrice" class="desk-input w-full" />
                    </label>
                    <label class="space-y-1">
                        <span style="color: var(--ink-secondary);">Exit date</span>
                        <input type="date" wire:model="closeDate" class="desk-input w-full" />
                    </label>
                    <label class="space-y-1">
                        <span style="color: var(--ink-secondary);">Outcome</span>
                        <select wire:model="closeStatus" class="desk-input w-full">
                            <option value="closed">Closed (target / thesis)</option>
                            <option value="stopped_out">Stopped out (50-DMA / SL)</option>
                        </select>
                    </label>
                    <label class="space-y-1">
                        <span style="color: var(--ink-secondary);">Brokerage &amp; taxes (₹)</span>
                        <input type="number" step="any" wire:model="closeCosts" class="desk-input w-full" />
                    </label>
                </div>
                <label class="block space-y-1 text-[13px]">
                    <span style="color: var(--ink-secondary);">Exit reason</span>
                    <input type="text" wire:model="closeReason" class="desk-input w-full" />
                </label>
                <label class="block space-y-1 text-[13px]">
                    <span style="color: var(--ink-secondary);">Post-mortem notes</span>
                    <textarea wire:model="closePostMortem" rows="2" class="desk-textarea w-full"></textarea>
                </label>
                <div class="flex justify-end gap-2.5 pt-2 border-t" style="border-color: var(--border-subtle);">
                    <button type="button" wire:click="$set('closingId', null)" class="desk-btn-secondary">Cancel</button>
                    <button type="button" wire:click="confirmClose" class="desk-btn-primary">Confirm close</button>
                </div>
            </div>
        </div>
    @endif
</div>
