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
    public string $sleeve = 'garp_catalyst';
    public string $status = 'open';
    public string $entryDate = '';
    public string $entryPrice = '';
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
            $this->symbol = $prefillSymbol;
            $company = Company::query()->with('latestMetric')->where('symbol', $prefillSymbol)->first();
            if ($company?->latestMetric) {
                if ($company->latestMetric->current_price) {
                    $this->entryPrice = (string) round((float) $company->latestMetric->current_price, 2);
                }
                if ($company->latestMetric->dma_50) {
                    $this->stopLossPrice = (string) round((float) $company->latestMetric->dma_50, 2);
                } elseif ($company->latestMetric->current_price) {
                    $this->stopLossPrice = (string) round((float) $company->latestMetric->current_price * 0.90, 2);
                }
            }
        }
    }

    public function addExperiment(AlphaLedgerService $ledger): void
    {
        if (! $this->memberId || trim($this->symbol) === '' || ! is_numeric($this->entryPrice) || ! is_numeric($this->qty)) {
            $this->flashType = 'error';
            $this->flashMessage = 'Enter member, symbol, entry price, and quantity.';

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

        $this->symbol = '';
        $this->entryPrice = '';
        $this->qty = '';
        $this->stopLossPrice = '';
        $this->targetPrice = '';
        $this->catalyst = '';
        $this->thesis = '';
        $this->showAddForm = false;
        $this->flashType = 'success';
        $this->flashMessage = "Logged {$exp->symbol} into Alpha Lab 2027 (anchored to {$exp->benchmark_symbol}).";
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
        } elseif ($this->statusFilter === 'watchlist') {
            $rows = $rows->where('status', 'watchlist')->values();
        }

        return ['data' => $data, 'rows' => $rows];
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
                {{ $showAddForm ? 'Hide entry form' : 'Log new pick' }}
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

    {{-- 2027 Alpha Goal Scoreboard --}}
    @php $sb = $data['scoreboard']; @endphp
    <section class="desk-panel overflow-hidden">
        <div class="p-6 space-y-4">
            <div class="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <div class="text-[13px]" style="color: var(--ink-secondary);">Cumulative net alpha vs Nifty 500</div>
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
                <div class="text-[13px]" style="color: var(--ink-muted);">Active capital deployed</div>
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

    {{-- Collapsible Log New Pick Form --}}
    @if($showAddForm)
        <section class="desk-panel p-6 space-y-4">
            <h2>Log Tactical 2027 Experiment</h2>
            <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-6 gap-3.5 text-[13px]">
                <label class="space-y-1">
                    <span style="color: var(--ink-secondary);">PAN member</span>
                    <select wire:model="memberId" class="desk-input w-full">
                        @foreach($data['members'] as $m)
                            <option value="{{ $m->id }}">{{ $m->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="space-y-1">
                    <span style="color: var(--ink-secondary);">Symbol (NSE)</span>
                    <input type="text" wire:model="symbol" placeholder="e.g. RELIANCE" class="desk-input w-full uppercase" />
                </label>
                <label class="space-y-1">
                    <span style="color: var(--ink-secondary);">Alpha sleeve</span>
                    <select wire:model="sleeve" class="desk-input w-full">
                        <option value="garp_catalyst">GARP catalyst</option>
                        <option value="stage2_momentum">Stage-2 momentum</option>
                        <option value="pullback_support">Pullback at support</option>
                        <option value="special_situation">Special situation</option>
                    </select>
                </label>
                <label class="space-y-1">
                    <span style="color: var(--ink-secondary);">Entry date</span>
                    <input type="date" wire:model="entryDate" class="desk-input w-full" />
                </label>
                <label class="space-y-1">
                    <span style="color: var(--ink-secondary);">Entry price (₹)</span>
                    <input type="number" step="any" wire:model="entryPrice" class="desk-input w-full" />
                </label>
                <label class="space-y-1">
                    <span style="color: var(--ink-secondary);">Quantity</span>
                    <input type="number" step="any" wire:model="qty" class="desk-input w-full" />
                </label>
                <label class="space-y-1">
                    <span style="color: var(--ink-secondary);">Initial stop-loss (₹)</span>
                    <input type="number" step="any" wire:model="stopLossPrice" class="desk-input w-full" />
                </label>
                <label class="space-y-1">
                    <span style="color: var(--ink-secondary);">Trailing stop rule</span>
                    <select wire:model="trailingStopMode" class="desk-input w-full">
                        <option value="dma_50">Trail 50-DMA</option>
                        <option value="dma_20">Trail 20-DMA</option>
                        <option value="fixed">Fixed stop</option>
                    </select>
                </label>
                <label class="space-y-1">
                    <span style="color: var(--ink-secondary);">Target price (₹)</span>
                    <input type="number" step="any" wire:model="targetPrice" class="desk-input w-full" />
                </label>
                <label class="space-y-1">
                    <span style="color: var(--ink-secondary);">Broker</span>
                    <select wire:model="broker" class="desk-input w-full">
                        <option value="zerodha">Zerodha (₹0)</option>
                        <option value="groww">Groww (₹0)</option>
                        <option value="dhan">Dhan (₹0)</option>
                        <option value="full_service">Full-service broker</option>
                    </select>
                </label>
                <label class="space-y-1 col-span-2">
                    <span style="color: var(--ink-secondary);">Catalyst &amp; thesis</span>
                    <input type="text" wire:model="thesis" placeholder="e.g. EU FTA 0% duty + Q3 margin expansion" class="desk-input w-full" />
                </label>
            </div>
            <div class="flex justify-end gap-2.5 pt-2 border-t" style="border-color: var(--border-subtle);">
                <button type="button" wire:click="$set('showAddForm', false)" class="desk-btn-secondary">Cancel</button>
                <button type="button" wire:click="addExperiment" class="desk-btn-primary">Save experiment</button>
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
                    'open' => 'Open ('.$sb['open_count'].')',
                    'closed' => 'Closed ('.$sb['closed_count'].')',
                    'watchlist' => 'Watchlist ('.$sb['watchlist_count'].')',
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
                            <th class="text-left">Pick &amp; sleeve</th>
                            <th class="text-right">Capital</th>
                            <th class="text-right">Entry → live</th>
                            <th class="text-right">Stock vs N500</th>
                            <th class="text-right">Net alpha (₹)</th>
                            <th class="text-right">Effective stop / R</th>
                            <th class="text-left">Thesis</th>
                            <th class="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($rows as $row)
                            <tr>
                                <td>
                                    <div class="flex items-center gap-2">
                                        @if($row['company_id'])
                                            <a href="{{ route('company', $row['company_id']) }}" class="font-medium hover:underline" style="color: var(--ink-primary);">{{ $row['symbol'] }}</a>
                                        @else
                                            <span class="font-medium">{{ $row['symbol'] }}</span>
                                        @endif
                                        <span class="text-[13px] px-2 py-0.5 rounded whitespace-nowrap" style="background-color: var(--bg-subtle); color: var(--ink-secondary);">{{ str_replace('_', ' ', $row['sleeve']) }}</span>
                                    </div>
                                    <div class="text-[13px]" style="color: var(--ink-muted);">{{ $row['member_name'] }} · {{ $row['entry_date'] }} · {{ $row['broker'] }}</div>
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
                                    @if(! $row['is_closed'])
                                        <button type="button" wire:click="openCloseModal({{ $row['id'] }})" class="font-medium hover:underline" style="color: var(--accent-primary);">Close</button>
                                    @else
                                        <span class="capitalize" style="color: var(--ink-muted);">{{ str_replace('_', ' ', $row['status']) }}</span>
                                    @endif
                                    <button type="button" wire:click="deleteExperiment({{ $row['id'] }})" style="color: var(--ink-muted);">Remove</button>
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
