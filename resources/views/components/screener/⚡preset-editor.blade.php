<?php

use App\Enums\ScoreComponent;
use App\Jobs\ComputeScreenerScoresJob;
use App\Models\ScreenerPreset;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('components.layouts.app', ['title' => 'Score Weights'])] class extends Component
{
    public ?int $presetId = null;
    public string $name = 'India Default';
    public string $market = 'IN';
    public bool $mtfOnly = false;

    /** @var array<string, int> */
    public array $weights = [];

    public function mount(): void
    {
        $this->loadPreset(ScreenerPreset::defaultPreset());
    }

    public function loadPreset(ScreenerPreset $preset): void
    {
        $this->presetId = $preset->id;
        $this->name = $preset->name;
        $this->market = $preset->market;
        $this->mtfOnly = $preset->mtf_only;
        $this->weights = $preset->weights ?? config('market_screenr.default_weights');
    }

    public function save(): void
    {
        $total = array_sum($this->weights);
        if ($total !== 100) {
            $this->addError('weights', "Weights must total 100% (currently {$total}%).");

            return;
        }

        $preset = ScreenerPreset::query()->updateOrCreate(
            ['id' => $this->presetId],
            [
                'name' => $this->name,
                'market' => $this->market,
                'mtf_only' => $this->mtfOnly,
                'weights' => $this->weights,
                'is_default' => true,
            ],
        );

        $this->presetId = $preset->id;
        ComputeScreenerScoresJob::dispatch();
        session()->flash('saved', 'Weights saved and rank recomputation queued.');
    }

    public function with(): array
    {
        return [
            'components' => ScoreComponent::cases(),
            'weightTotal' => array_sum($this->weights),
        ];
    }
};
?>

<div class="max-w-3xl space-y-6">
    <div>
        <h1>Score Weights</h1>
        <p class="text-[14px] mt-1" style="color: var(--ink-secondary);">
            Tune how each factor contributes to relative rankings across your synced universe. Weights must sum to 100%.
        </p>
    </div>

    @if(session('saved'))
        <div class="rounded-lg px-4 py-3 text-[14px] border" style="background-color: var(--positive-bg); border-color: var(--border-subtle); color: var(--positive);">
            {{ session('saved') }}
        </div>
    @endif

    @error('weights')
        <div class="rounded-lg px-4 py-3 text-[14px] border" style="background-color: var(--negative-bg); border-color: var(--border-subtle); color: var(--negative);">
            {{ $message }}
        </div>
    @enderror

    <div class="desk-panel p-6 space-y-6">
        <label class="block space-y-1.5">
            <span class="text-[13px] font-medium" style="color: var(--ink-secondary);">Preset name</span>
            <input wire:model="name" class="desk-input w-full" />
        </label>

        <div class="desk-divide-y">
            @foreach($components as $component)
                <div class="py-4 first:pt-0 last:pb-0 space-y-2">
                    <div class="flex items-center justify-between">
                        <label class="text-[14px] font-medium" style="color: var(--ink-primary);">{{ $component->label() }}</label>
                        <span class="text-[14px] font-medium num" style="color: var(--accent-primary);">{{ $weights[$component->value] ?? 0 }}%</span>
                    </div>
                    <input
                        type="range"
                        min="0"
                        max="50"
                        step="5"
                        wire:model.live="weights.{{ $component->value }}"
                        class="w-full accent-[#0F5132]"
                    />
                    <p class="text-[13px]" style="color: var(--ink-muted);">
                        Inputs: {{ implode(', ', array_keys($component->metrics())) }}
                    </p>
                </div>
            @endforeach
        </div>

        <div class="flex items-center justify-between pt-4 border-t" style="border-color: var(--border-subtle);">
            <div class="text-[14px] font-medium num" style="color: {{ $weightTotal === 100 ? 'var(--positive)' : 'var(--warning)' }};">
                Total: {{ $weightTotal }}%
            </div>
            <button type="button" wire:click="save" class="desk-btn-primary">Save &amp; recompute ranks</button>
        </div>
    </div>
</div>
