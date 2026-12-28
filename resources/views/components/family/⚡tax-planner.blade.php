<?php

use App\Models\Family\FamilyHolding;
use App\Models\Family\FamilyRotationTranche;
use App\Models\Family\FamilyTaxLot;
use App\Services\Family\TaxPlannerService;
use Carbon\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('components.layouts.app', ['title' => "3-PAN Tax & Apr '27 Planner"])] class extends Component
{
    public string $selectedFy = 'FY27-28';
    public string $trancheMemberFilter = 'all';

    public ?int $simMemberId = null;
    public string $simActionType = 'trim_equity';
    public string $simSourceName = '';
    public string $simTargetName = 'Direct Plan / Core Compounders';
    public string $simPlannedDate = '2027-04-01';
    public string $simSellAmount = '500000';
    public string $simEstimatedGain = '120000';
    public string $simTaxBucket = 'sec_112a_equity';
    public string $simBrokerSlab = '0.10';
    public string $simTriggerPrice = '';
    public string $simNotes = '';

    public ?int $lotHoldingId = null;
    public string $lotBuyDate = '';
    public string $lotQty = '';
    public string $lotBuyPrice = '';
    public string $lotBroker = 'zerodha';

    public ?string $flashMessage = null;
    public string $flashType = 'success';

    public function mount(TaxPlannerService $planner): void
    {
        $data = $planner->dashboard($this->selectedFy);
        $this->simMemberId = $data['members']->first()?->id;
        $this->lotBuyDate = today()->toDateString();
    }

    public function saveSimulatedTranche(TaxPlannerService $planner): void
    {
        if (! $this->simMemberId || trim($this->simSourceName) === '') {
            $this->flashType = 'error';
            $this->flashMessage = 'Select a PAN member and enter a stock or mutual fund name.';

            return;
        }

        $date = Carbon::parse($this->simPlannedDate ?: '2027-04-01');
        $fy = $planner->financialYearForDate($date);

        FamilyRotationTranche::query()->create([
            'family_member_id' => $this->simMemberId,
            'financial_year' => $fy,
            'planned_date' => $date->toDateString(),
            'action_type' => $this->simActionType,
            'source_name' => trim($this->simSourceName),
            'target_name' => trim($this->simTargetName) ?: null,
            'planned_amount_inr' => (float) $this->simSellAmount,
            'trigger_price' => $this->simTriggerPrice !== '' ? (float) $this->simTriggerPrice : null,
            'estimated_gain_inr' => (float) $this->simEstimatedGain,
            'tax_bucket' => $this->simTaxBucket,
            'broker_slab_pct' => (float) $this->simBrokerSlab,
            'status' => 'planned',
            'notes' => trim($this->simNotes) ?: null,
        ]);

        $this->simSourceName = '';
        $this->simTriggerPrice = '';
        $this->simNotes = '';
        $this->flashType = 'success';
        $this->flashMessage = "Added rotation tranche to {$fy} playbook.";
    }

    public function markExecuted(int $trancheId, TaxPlannerService $planner): void
    {
        $tranche = FamilyRotationTranche::query()->find($trancheId);
        if (! $tranche) {
            return;
        }

        $planner->markTrancheExecuted($tranche);
        $this->flashType = 'success';
        $this->flashMessage = "Marked {$tranche->source_name} executed and recorded realized gain in {$tranche->financial_year}.";
    }

    public function deferTranche(int $trancheId): void
    {
        $tranche = FamilyRotationTranche::query()->find($trancheId);
        if (! $tranche) {
            return;
        }

        $nextFy = $tranche->financial_year === 'FY27-28' ? 'FY28-29' : 'FY27-28';
        $tranche->update([
            'financial_year' => $nextFy,
            'planned_date' => $nextFy === 'FY28-29' ? '2028-04-03' : '2027-04-01',
            'status' => 'deferred',
        ]);

        $this->flashType = 'success';
        $this->flashMessage = "Deferred {$tranche->source_name} to {$nextFy}.";
    }

    public function deleteTranche(int $trancheId): void
    {
        FamilyRotationTranche::query()->whereKey($trancheId)->delete();
    }

    public function addTaxLot(): void
    {
        if (! $this->lotHoldingId || ! is_numeric($this->lotQty) || ! is_numeric($this->lotBuyPrice)) {
            $this->flashType = 'error';
            $this->flashMessage = 'Select a holding and enter valid quantity and buy price.';

            return;
        }

        $buyDate = Carbon::parse($this->lotBuyDate ?: today()->toDateString());
        FamilyTaxLot::query()->create([
            'family_holding_id' => $this->lotHoldingId,
            'buy_date' => $buyDate->toDateString(),
            'qty' => (float) $this->lotQty,
            'buy_price' => (float) $this->lotBuyPrice,
            'vests_lt_on' => $buyDate->copy()->addDays(365)->toDateString(),
            'source_broker' => $this->lotBroker,
            'is_estimated' => false,
        ]);

        $this->lotQty = '';
        $this->lotBuyPrice = '';
        $this->flashType = 'success';
        $this->flashMessage = 'Saved purchase lot (LT vesting auto-computed at +365 days).';
    }

    public function with(TaxPlannerService $planner): array
    {
        $data = $planner->dashboard($this->selectedFy);

        $simulation = null;
        if ($this->simMemberId && is_numeric($this->simSellAmount) && is_numeric($this->simEstimatedGain) && $this->simPlannedDate !== '') {
            try {
                $simulation = $planner->simulateTranche(
                    memberId: $this->simMemberId,
                    sellAmountInr: (float) $this->simSellAmount,
                    estimatedGainInr: (float) $this->simEstimatedGain,
                    plannedDate: $this->simPlannedDate,
                    taxBucket: $this->simTaxBucket,
                    brokerSlabPct: (float) $this->simBrokerSlab,
                );
            } catch (\Throwable) {
            }
        }

        $tranches = $data['tranches'];
        if ($this->trancheMemberFilter !== 'all') {
            $tranches = $tranches->filter(fn ($t) => $t->member?->slug === $this->trancheMemberFilter)->values();
        }

        return [
            'data' => $data,
            'simulation' => $simulation,
            'tranches' => $tranches,
            'allHoldings' => FamilyHolding::query()->with('member')->orderBy('symbol')->get(),
        ];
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
            <h1>3-PAN Tax &amp; April 2027 Rotation Planner</h1>
            <p class="text-[14px] mt-1" style="color: var(--ink-secondary);">
                FY26–27 hard lock enforcement, ₹3.75L/yr tax-free LTCG capacity, staggered trims &amp; LT vesting calendar
            </p>
        </div>
        <div class="segmented">
            @foreach(['FY26-27', 'FY27-28', 'FY28-29'] as $fy)
                <button type="button" wire:click="$set('selectedFy', '{{ $fy }}')" @class(['segmented-item num', 'is-active' => $selectedFy === $fy])>{{ $fy }}</button>
            @endforeach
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

    {{-- FY26-27 Hard Tax Lock Callout --}}
    @foreach($data['fy26_locks'] as $lock)
        <section class="desk-panel border-l-4 p-5 space-y-1.5" style="border-left-color: var(--negative); background-color: var(--negative-bg);">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 style="color: var(--negative);">FY26–27 Hard Tax Lock · {{ $lock['member_name'] }}</h2>
                <span class="text-[13px] font-medium num" style="color: var(--negative);">{{ $lock['days_remaining'] }} days until {{ $lock['lock_until'] }}</span>
            </div>
            <p class="text-[14px]" style="color: var(--ink-primary);">{{ $lock['reason'] }}</p>
            <p class="text-[13px] num" style="color: var(--ink-secondary);">
                Sec 112 ETF LTCG: <strong style="color: var(--ink-primary);">{{ $this->formatInr($lock['sec_112_etf_ltcg_inr']) }}</strong>
                · Equity LTCL offset: <strong style="color: var(--positive);">{{ $this->formatInr($lock['sec_112a_ltcl_inr']) }}</strong>
                · Net taxable Sec 112: <strong style="color: var(--warning);">{{ $this->formatInr($lock['net_taxable_sec112_inr']) }}</strong> (~{{ $this->formatInr($lock['est_sec112_tax_inr']) }} tax)
            </p>
        </section>
    @endforeach

    {{-- Unified Tax & Brokerage Summary Strip --}}
    @php $c = $data['combined']; @endphp
    <section class="desk-panel grid grid-cols-2 lg:grid-cols-4 desk-divide-lg-x">
        <div class="p-5">
            <div class="text-[13px]" style="color: var(--ink-secondary);">{{ $selectedFy }} tax-free LTCG capacity</div>
            <div class="text-[26px] font-medium num mt-1" style="font-family: var(--font-display); color: var(--positive);">{{ $this->formatInr($c['exemption_limit_inr']) }}</div>
            <div class="text-[13px] num mt-1" style="color: var(--ink-muted);">₹1.25L × {{ $c['pan_count'] }} PANs (Sec 112A)</div>
        </div>
        <div class="p-5">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Tax-free room remaining</div>
            <div class="text-[26px] font-medium num mt-1" style="font-family: var(--font-display);">{{ $this->formatInr($c['exemption_remaining_inr']) }}</div>
            <div class="text-[13px] num mt-1" style="color: var(--ink-muted);">Used or planned: {{ $this->formatInr($c['exemption_used_inr']) }}</div>
        </div>
        <div class="p-5">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Estimated {{ $selectedFy }} tax</div>
            <div class="text-[26px] font-medium num mt-1" style="font-family: var(--font-display); color: {{ $c['estimated_tax_inr'] > 0 ? 'var(--warning)' : 'var(--positive)' }};">{{ $this->formatInr($c['estimated_tax_inr']) }}</div>
            <div class="text-[13px] mt-1" style="color: var(--ink-muted);">13% LTCG above limit · 20.8% STCG</div>
        </div>
        <div class="p-5">
            <div class="text-[13px]" style="color: var(--ink-secondary);">Brokerage saved (≤0.10% vs 0.50%)</div>
            <div class="text-[26px] font-medium num mt-1" style="font-family: var(--font-display); color: var(--positive);">{{ $this->formatInr($c['brokerage_savings_vs_full_inr']) }}</div>
            <div class="text-[13px] num mt-1" style="color: var(--ink-muted);">On {{ $this->formatInr($c['planned_equity_turnover_inr']) }} equity trims</div>
        </div>
    </section>

    {{-- Per-PAN Meters --}}
    <section class="desk-panel grid grid-cols-1 md:grid-cols-3 desk-divide-md-x">
        @foreach($data['pan_meters'] as $slug => $meter)
            <div class="p-5 space-y-2.5">
                <div class="flex items-center justify-between text-[14px]">
                    <span class="font-medium">{{ $meter['member']->name }}</span>
                    @if($meter['has_active_lock'])
                        <span class="text-[13px] font-medium" style="color: var(--negative);">Locked</span>
                    @else
                        <span class="text-[13px] font-medium num" style="color: var(--positive);">{{ $this->formatInr($meter['exemption_remaining_inr']) }} free</span>
                    @endif
                </div>
                <div class="w-full h-2 rounded-full overflow-hidden" style="background-color: var(--bg-subtle);">
                    <div class="h-full rounded-full" style="width: {{ $meter['utilization_pct'] }}%; background-color: {{ $meter['taxable_112a_inr'] > 0 ? 'var(--warning)' : 'var(--accent-primary)' }};"></div>
                </div>
                <div class="flex justify-between text-[13px] num" style="color: var(--ink-muted);">
                    <span>Realized {{ $this->formatInr($meter['realized_112a_inr']) }}</span>
                    <span>Planned {{ $this->formatInr($meter['planned_112a_inr']) }}</span>
                    <span>Tax {{ $this->formatInr($meter['estimated_tax_inr']) }}</span>
                </div>
            </div>
        @endforeach
    </section>

    {{-- Interactive What-If Tranche Simulator --}}
    <section class="desk-panel p-6 space-y-4">
        <div>
            <h2>Tranche &amp; Tax Simulator</h2>
            <p class="text-[13px] mt-0.5" style="color: var(--ink-muted);">Verify lock rules, incremental tax bill &amp; brokerage drag before scheduling a sale or MF switch</p>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5 text-[13px]">
            <label class="space-y-1">
                <span style="color: var(--ink-secondary);">PAN member</span>
                <select wire:model.live="simMemberId" class="desk-input w-full">
                    @foreach($data['members'] as $m)
                        <option value="{{ $m->id }}">{{ $m->name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="space-y-1">
                <span style="color: var(--ink-secondary);">Action type</span>
                <select wire:model.live="simActionType" class="desk-input w-full">
                    <option value="trim_equity">Trim equity</option>
                    <option value="exit_equity">Full equity exit</option>
                    <option value="switch_mf_regular_to_direct">Regular → Direct MF switch</option>
                    <option value="redirect_sip">Redirect ongoing SIP</option>
                </select>
            </label>
            <label class="space-y-1">
                <span style="color: var(--ink-secondary);">Source stock or MF</span>
                <input type="text" wire:model="simSourceName" placeholder="e.g. RELIANCE or Large Cap Regular Fund" class="desk-input w-full" />
            </label>
            <label class="space-y-1">
                <span style="color: var(--ink-secondary);">Target reinvestment</span>
                <input type="text" wire:model="simTargetName" class="desk-input w-full" />
            </label>
            <label class="space-y-1">
                <span style="color: var(--ink-secondary);">Planned execution date</span>
                <input type="date" wire:model.live="simPlannedDate" class="desk-input w-full" />
            </label>
            <label class="space-y-1">
                <span style="color: var(--ink-secondary);">Sale / switch value (₹)</span>
                <input type="number" wire:model.live="simSellAmount" class="desk-input w-full" />
            </label>
            <label class="space-y-1">
                <span style="color: var(--ink-secondary);">Estimated gain (₹)</span>
                <input type="number" wire:model.live="simEstimatedGain" class="desk-input w-full" />
            </label>
            <div class="grid grid-cols-2 gap-2">
                <label class="space-y-1">
                    <span style="color: var(--ink-secondary);">Tax bucket</span>
                    <select wire:model.live="simTaxBucket" class="desk-input w-full text-[13px]">
                        <option value="sec_112a_equity">112A LTCG</option>
                        <option value="stcg_equity">111A STCG</option>
                        <option value="exempt_sip">SIP</option>
                    </select>
                </label>
                <label class="space-y-1">
                    <span style="color: var(--ink-secondary);">Broker slab</span>
                    <select wire:model.live="simBrokerSlab" class="desk-input w-full text-[13px]">
                        <option value="0.00">0.00%</option>
                        <option value="0.10">0.10%</option>
                        <option value="0.50">0.50%</option>
                    </select>
                </label>
            </div>
        </div>

        @if($simulation)
            <div
                class="rounded-lg p-4 border text-[14px] space-y-2"
                style="background-color: {{ $simulation['lock_violated'] ? 'var(--negative-bg)' : 'var(--bg-canvas)' }}; border-color: {{ $simulation['lock_violated'] ? 'var(--negative)' : 'var(--border-subtle)' }};"
            >
                @if($simulation['lock_violated'])
                    <div class="font-medium" style="color: var(--negative);">{{ $simulation['lock_message'] }}</div>
                @endif
                <div class="flex flex-wrap items-center justify-between gap-4 num">
                    <div class="flex flex-wrap gap-5 text-[14px]">
                        <span>FY <strong>{{ $simulation['financial_year'] }}</strong></span>
                        <span>Tax <strong style="color: {{ $simulation['incremental_tax_inr'] > 0 ? 'var(--warning)' : 'var(--positive)' }};">{{ $this->formatInr($simulation['incremental_tax_inr']) }}</strong></span>
                        <span>Exemption left <strong style="color: var(--positive);">{{ $this->formatInr($simulation['remaining_exemption_after_inr']) }}</strong></span>
                        <span>Brokerage <strong>₹{{ number_format($simulation['brokerage_chosen_inr']) }}</strong> <span style="color: var(--positive);">(saves ₹{{ number_format($simulation['brokerage_savings_inr']) }})</span></span>
                    </div>
                    <button type="button" wire:click="saveSimulatedTranche" @disabled($simulation['lock_violated']) class="desk-btn-primary">
                        Save to playbook
                    </button>
                </div>
            </div>
        @endif
    </section>

    {{-- Staggered Rotation Playbook --}}
    <section class="space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2>April 2027 &amp; Multi-FY Rotation Playbook</h2>
            <select wire:model.live="trancheMemberFilter" class="desk-input h-9 text-[13px]">
                <option value="all">All 3 PANs</option>
                @foreach($data['members'] as $m)
                    <option value="{{ $m->slug }}">{{ $m->name }}</option>
                @endforeach
            </select>
        </div>

        <div class="desk-panel overflow-hidden">
            <div class="overflow-x-auto">
                <table class="desk-table">
                    <thead>
                        <tr>
                            <th class="text-left">FY &amp; date</th>
                            <th class="text-left">PAN &amp; action</th>
                            <th class="text-left">Source → target</th>
                            <th class="text-right">Amount</th>
                            <th class="text-right">Est. gain</th>
                            <th class="text-left">Status</th>
                            <th class="text-right">Controls</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($tranches as $tr)
                            <tr>
                                <td class="num">
                                    <div class="font-medium">{{ $tr->financial_year }}</div>
                                    <div class="text-[13px]" style="color: var(--ink-muted);">{{ $tr->planned_date?->format('M j, Y') }}</div>
                                </td>
                                <td>
                                    <div class="font-medium">{{ $tr->member?->name }}</div>
                                    <div class="text-[13px]" style="color: var(--ink-muted);">{{ str_replace('_', ' ', $tr->action_type) }}</div>
                                </td>
                                <td>
                                    <div class="font-medium">{{ $tr->source_name }}</div>
                                    <div class="text-[13px]" style="color: var(--ink-muted);">→ {{ $tr->target_name ?: 'Rebalance pool' }}</div>
                                </td>
                                <td class="text-right num font-medium">{{ $this->formatInr($tr->planned_amount_inr) }}</td>
                                <td class="text-right num" style="color: {{ $tr->estimated_gain_inr > 0 ? 'var(--warning)' : 'var(--ink-muted)' }};">
                                    {{ $tr->estimated_gain_inr != 0 ? $this->formatInr($tr->estimated_gain_inr) : '—' }}
                                </td>
                                <td>
                                    @php
                                        [$tFg, $tBg] = match($tr->status) {
                                            'executed' => ['var(--positive)', 'var(--positive-bg)'],
                                            'ready' => ['var(--info)', 'var(--info-bg)'],
                                            'deferred' => ['var(--warning)', 'var(--warning-bg)'],
                                            default => ['var(--ink-secondary)', 'var(--bg-subtle)'],
                                        };
                                    @endphp
                                    <span class="px-2 py-0.5 rounded text-[13px] font-medium capitalize" style="color: {{ $tFg }}; background-color: {{ $tBg }};">{{ $tr->status }}</span>
                                </td>
                                <td class="text-right space-x-3 text-[13px] whitespace-nowrap">
                                    @if($tr->status !== 'executed')
                                        <button type="button" wire:click="markExecuted({{ $tr->id }})" class="font-medium hover:underline" style="color: var(--accent-primary);">Execute</button>
                                        <button type="button" wire:click="deferTranche({{ $tr->id }})" class="hover:underline" style="color: var(--warning);">Defer</button>
                                    @endif
                                    <button type="button" wire:click="deleteTranche({{ $tr->id }})" style="color: var(--ink-muted);">Remove</button>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="py-8 text-center" style="color: var(--ink-muted);">No rotation tranches scheduled yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    {{-- LT Vesting Calendar --}}
    <section class="desk-panel p-6 space-y-4">
        <div>
            <h2>LT Vesting Calendar</h2>
            <p class="text-[13px] mt-0.5" style="color: var(--ink-muted);">Exact ST purchase lots crossing the 365-day threshold into 12.5% Sec 112A LTCG eligibility</p>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-5 gap-2.5">
            <select wire:model="lotHoldingId" class="desk-input">
                <option value="">Select holding…</option>
                @foreach($allHoldings as $hl)
                    <option value="{{ $hl->id }}">{{ $hl->symbol }} ({{ $hl->member?->name }})</option>
                @endforeach
            </select>
            <input type="date" wire:model="lotBuyDate" class="desk-input" />
            <input type="number" step="any" wire:model="lotQty" placeholder="Quantity" class="desk-input" />
            <input type="number" step="any" wire:model="lotBuyPrice" placeholder="Buy price (₹)" class="desk-input" />
            <button type="button" wire:click="addTaxLot" class="desk-btn-primary h-[38px]">Add exact lot</button>
        </div>

        <div class="desk-divide-y max-h-72 overflow-y-auto text-[14px]">
            @forelse($data['upcoming_lots'] as $lot)
                <div class="py-2.5 flex items-center justify-between gap-4">
                    <div>
                        <span class="font-medium">{{ $lot['symbol'] }}</span>
                        <span class="ml-2 num text-[13px]" style="color: var(--ink-secondary);">{{ number_format($lot['qty'], 0) }} sh @ ₹{{ number_format($lot['buy_price'], 1) }}</span>
                        <span class="ml-2 text-[13px]" style="color: var(--ink-muted);">{{ $lot['member_name'] }} · Bought {{ $lot['buy_date'] }}</span>
                    </div>
                    <div class="num text-right shrink-0">
                        <span class="font-medium" style="color: var(--positive);">{{ $lot['vests_lt_on'] }}</span>
                        <span class="ml-2 text-[13px]" style="color: var(--ink-muted);">in {{ $lot['days_to_lt'] }}d</span>
                    </div>
                </div>
            @empty
                <div class="py-6 text-center text-[14px]" style="color: var(--ink-muted);">All tracked lots are already LT-vested.</div>
            @endforelse
        </div>
    </section>
</div>
