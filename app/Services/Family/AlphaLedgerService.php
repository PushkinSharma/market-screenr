<?php

namespace App\Services\Family;

use App\Models\Company;
use App\Models\Family\AlphaExperiment;
use App\Models\Family\FamilyMember;
use App\Models\Family\FamilyRule;
use App\Services\MarketData\BenchmarkSyncService;
use Illuminate\Support\Collection;

class AlphaLedgerService
{
    public function __construct(
        private FamilyImportService $importer,
        private BenchmarkSyncService $benchmarks,
    ) {}

    /**
     * Compute live net alpha vs Nifty 500 across all 2027 Alpha Lab experiments.
     *
     * @return array<string, mixed>
     */
    public function dashboard(): array
    {
        $this->importer->ensureDemoSeededIfEmpty();

        $goalRule = FamilyRule::query()
            ->where('scope', 'global')
            ->where('rule_type', 'alpha_goal')
            ->where('is_active', true)
            ->first();

        $goalCfg = array_merge([
            'year' => 2027,
            'target_min_inr' => 300000,
            'target_stretch_inr' => 500000,
            'benchmark_symbol' => config('market_screenr.benchmark.symbol', '^CRSLDX'),
        ], $goalRule?->config ?? []);

        $experiments = AlphaExperiment::query()
            ->with('member')
            ->orderByRaw("CASE status WHEN 'open' THEN 1 WHEN 'partial_exit' THEN 2 WHEN 'paper' THEN 3 WHEN 'watchlist' THEN 4 ELSE 5 END")
            ->orderByDesc('entry_date')
            ->get();

        $symbols = $experiments->pluck('symbol')->unique()->values();
        $companies = Company::query()
            ->with('latestMetric')
            ->where('market', 'IN')
            ->whereIn('symbol', $symbols)
            ->get()
            ->keyBy('symbol');

        $latestBench = $this->benchmarks->latestClose($goalCfg['benchmark_symbol']);

        $rows = $experiments->map(function (AlphaExperiment $exp) use ($companies, $latestBench) {
            $company = $companies->get($exp->symbol);
            $metric = $company?->latestMetric;
            $isClosed = in_array($exp->status, ['closed', 'stopped_out'], true);
            $isPaper = in_array($exp->status, ['paper', 'watchlist'], true);

            $livePrice = $metric?->current_price !== null ? (float) $metric->current_price : null;
            $effectivePrice = $isClosed && $exp->exit_price !== null
                ? (float) $exp->exit_price
                : ($livePrice ?? (float) $exp->entry_price);

            $entryPrice = (float) $exp->entry_price;
            $capital = (float) $exp->capital_deployed_inr;
            $stockReturnPct = $entryPrice > 0 ? round((($effectivePrice - $entryPrice) / $entryPrice) * 100, 2) : 0.0;

            $benchEntry = $exp->benchmark_entry_price
                ?: ($exp->entry_date ? $this->benchmarks->closeOnOrBefore($exp->entry_date->toDateString(), $exp->benchmark_symbol) : null);
            $benchExitOrLive = $isClosed && $exp->exit_date
                ? ($this->benchmarks->closeOnOrBefore($exp->exit_date->toDateString(), $exp->benchmark_symbol) ?? $latestBench)
                : $latestBench;

            $benchReturnPct = ($benchEntry !== null && $benchEntry > 0 && $benchExitOrLive !== null)
                ? round((($benchExitOrLive - $benchEntry) / $benchEntry) * 100, 2)
                : 0.0;

            $alphaPct = round($stockReturnPct - $benchReturnPct, 2);
            $grossPnlInr = round(($effectivePrice - $entryPrice) * (float) $exp->qty, 2);
            $benchEquivPnlInr = round($capital * ($benchReturnPct / 100.0), 2);
            $netAlphaInr = round(($grossPnlInr - $benchEquivPnlInr) - (float) $exp->brokerage_and_taxes_inr, 2);

            // Dynamic trailing stop price
            $effectiveStop = $exp->stop_loss_price;
            if (! $isClosed) {
                if ($exp->trailing_stop_mode === 'dma_50' && $metric?->dma_50 !== null) {
                    $dma50 = (float) $metric->dma_50;
                    $effectiveStop = $effectiveStop !== null ? max($effectiveStop, $dma50) : $dma50;
                } elseif ($exp->trailing_stop_mode === 'dma_20' && $metric?->dma_20 !== null) {
                    $dma20 = (float) $metric->dma_20;
                    $effectiveStop = $effectiveStop !== null ? max($effectiveStop, $dma20) : $dma20;
                }
            }

            $stopAlert = 'ok';
            $stopDistancePct = null;
            if (! $isClosed && $effectiveStop !== null && $effectiveStop > 0) {
                $stopDistancePct = round((($effectivePrice - $effectiveStop) / $effectiveStop) * 100, 2);
                if ($effectivePrice <= $effectiveStop) {
                    $stopAlert = 'breached';
                } elseif ($stopDistancePct <= 3.0) {
                    $stopAlert = 'near';
                }
            }

            $rMultiple = null;
            if ($exp->stop_loss_price !== null && $entryPrice > $exp->stop_loss_price) {
                $riskPerShare = $entryPrice - (float) $exp->stop_loss_price;
                $rMultiple = round(($effectivePrice - $entryPrice) / $riskPerShare, 2);
            }

            return [
                'experiment' => $exp,
                'id' => $exp->id,
                'company_id' => $company?->id,
                'member_name' => $exp->member?->name ?? 'Member',
                'member_slug' => $exp->member?->slug ?? '',
                'symbol' => $exp->symbol,
                'sleeve' => $exp->sleeve,
                'status' => $exp->status,
                'is_closed' => $isClosed,
                'is_paper' => $isPaper,
                'entry_date' => $exp->entry_date?->format('Y-m-d'),
                'entry_price' => $entryPrice,
                'effective_price' => $effectivePrice,
                'qty' => (float) $exp->qty,
                'capital_deployed_inr' => $capital,
                'stock_return_pct' => $stockReturnPct,
                'benchmark_return_pct' => $benchReturnPct,
                'alpha_pct' => $alphaPct,
                'gross_pnl_inr' => $grossPnlInr,
                'net_alpha_inr' => $netAlphaInr,
                'effective_stop_price' => $effectiveStop !== null ? round($effectiveStop, 2) : null,
                'stop_distance_pct' => $stopDistancePct,
                'stop_alert' => $stopAlert,
                'r_multiple' => $rMultiple,
                'rsi_14' => $metric?->rsi_14 !== null ? (float) $metric->rsi_14 : null,
                'thesis' => $exp->thesis,
                'catalyst' => $exp->catalyst,
                'broker' => $exp->broker,
            ];
        });

        $paperRows = $rows->where('is_paper', true)->values();
        $activeAndClosed = $rows->where('is_paper', false);
        $openRows = $rows->whereIn('status', ['open', 'partial_exit']);
        $closedRows = $rows->whereIn('status', ['closed', 'stopped_out']);

        $totalNetAlpha = round((float) $activeAndClosed->sum('net_alpha_inr'), 2);
        $realizedAlpha = round((float) $closedRows->sum('net_alpha_inr'), 2);
        $openAlpha = round((float) $openRows->sum('net_alpha_inr'), 2);
        $totalGrossPnl = round((float) $activeAndClosed->sum('gross_pnl_inr'), 2);
        $activeCapital = round((float) $openRows->sum('capital_deployed_inr'), 2);

        $winners = $activeAndClosed->filter(fn ($r) => $r['net_alpha_inr'] > 0)->count();
        $winRatePct = $activeAndClosed->count() > 0
            ? round(($winners / $activeAndClosed->count()) * 100, 1)
            : null;
        $avgAlphaPct = $activeAndClosed->count() > 0
            ? round((float) $activeAndClosed->avg('alpha_pct'), 2)
            : null;

        // Dedicated Paper / "What-If" Scoreboard (kept strictly separate from real deployed money)
        $paperCapital = round((float) $paperRows->sum('capital_deployed_inr'), 2);
        $paperGrossPnl = round((float) $paperRows->sum('gross_pnl_inr'), 2);
        $paperNetAlpha = round((float) $paperRows->sum('net_alpha_inr'), 2);
        $paperReturnPct = $paperCapital > 0 ? round(($paperGrossPnl / $paperCapital) * 100, 2) : null;
        $paperAvgAlpha = $paperRows->count() > 0 ? round((float) $paperRows->avg('alpha_pct'), 2) : null;
        $paperWinners = $paperRows->filter(fn ($r) => $r['net_alpha_inr'] > 0)->count();
        $paperWinRate = $paperRows->count() > 0 ? round(($paperWinners / $paperRows->count()) * 100, 1) : null;

        $paperChased = $paperRows->where('sleeve', 'chased_breakout');
        $paperDisciplined = $paperRows->where('sleeve', '!=', 'chased_breakout');

        $summarizeBucket = fn (Collection $g) => [
            'count' => $g->count(),
            'capital_inr' => round((float) $g->sum('capital_deployed_inr'), 2),
            'gross_pnl_inr' => round((float) $g->sum('gross_pnl_inr'), 2),
            'net_alpha_inr' => round((float) $g->sum('net_alpha_inr'), 2),
            'avg_return_pct' => $g->count() > 0 ? round((float) $g->avg('stock_return_pct'), 2) : null,
            'avg_alpha_pct' => $g->count() > 0 ? round((float) $g->avg('alpha_pct'), 2) : null,
        ];

        $paperScoreboard = [
            'count' => $paperRows->count(),
            'capital_tested_inr' => $paperCapital,
            'gross_pnl_inr' => $paperGrossPnl,
            'gross_return_pct' => $paperReturnPct,
            'net_alpha_inr' => $paperNetAlpha,
            'avg_alpha_pct' => $paperAvgAlpha,
            'win_rate_pct' => $paperWinRate,
            'stopped_count' => $paperRows->where('stop_alert', 'breached')->count(),
            'chased' => $summarizeBucket($paperChased),
            'disciplined' => $summarizeBucket($paperDisciplined),
        ];

        $targetMin = (float) $goalCfg['target_min_inr'];
        $targetStretch = (float) $goalCfg['target_stretch_inr'];
        $progressMinPct = $targetMin > 0 ? round(max(0, min(100, ($totalNetAlpha / $targetMin) * 100)), 1) : 0.0;

        $bySleeve = $activeAndClosed->groupBy('sleeve')->map(fn (Collection $g, string $sleeve) => [
            'sleeve' => $sleeve,
            'count' => $g->count(),
            'capital_inr' => round((float) $g->sum('capital_deployed_inr'), 2),
            'net_alpha_inr' => round((float) $g->sum('net_alpha_inr'), 2),
            'avg_alpha_pct' => round((float) $g->avg('alpha_pct'), 2),
        ])->values();

        return [
            'goal' => $goalCfg,
            'benchmark_latest' => $latestBench,
            'scoreboard' => [
                'total_net_alpha_inr' => $totalNetAlpha,
                'realized_alpha_inr' => $realizedAlpha,
                'open_alpha_inr' => $openAlpha,
                'total_gross_pnl_inr' => $totalGrossPnl,
                'active_capital_inr' => $activeCapital,
                'open_count' => $openRows->count(),
                'closed_count' => $closedRows->count(),
                'paper_count' => $paperRows->count(),
                'watchlist_count' => $paperRows->count(),
                'win_rate_pct' => $winRatePct,
                'avg_alpha_pct' => $avgAlphaPct,
                'progress_min_pct' => $progressMinPct,
                'target_min_inr' => $targetMin,
                'target_stretch_inr' => $targetStretch,
                'stop_alerts_count' => $openRows->whereIn('stop_alert', ['breached', 'near'])->count(),
            ],
            'paper_scoreboard' => $paperScoreboard,
            'by_sleeve' => $bySleeve,
            'rows' => $rows,
            'members' => FamilyMember::query()->orderBy('id')->get(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createExperiment(array $data): AlphaExperiment
    {
        $symbol = strtoupper(trim((string) $data['symbol']));
        $entryDate = (string) ($data['entry_date'] ?: today()->toDateString());
        $entryPrice = (float) $data['entry_price'];
        $qty = (float) $data['qty'];
        $benchSymbol = (string) ($data['benchmark_symbol'] ?? config('market_screenr.benchmark.symbol', '^CRSLDX'));
        $benchEntry = $this->benchmarks->closeOnOrBefore($entryDate, $benchSymbol);

        // Ensure symbol exists in main companies table for live pricing
        Company::query()->firstOrCreate(
            ['symbol' => $symbol, 'exchange' => 'NSE'],
            [
                'market' => 'IN',
                'name' => $symbol,
                'yahoo_symbol' => "{$symbol}.NS",
                'is_active' => true,
            ],
        );

        return AlphaExperiment::query()->create([
            'family_member_id' => (int) $data['family_member_id'],
            'symbol' => $symbol,
            'sleeve' => (string) ($data['sleeve'] ?? 'garp_catalyst'),
            'status' => (string) ($data['status'] ?? 'open'),
            'entry_date' => $entryDate,
            'entry_price' => $entryPrice,
            'qty' => $qty,
            'capital_deployed_inr' => round($entryPrice * $qty, 2),
            'broker' => (string) ($data['broker'] ?? 'zerodha'),
            'benchmark_symbol' => $benchSymbol,
            'benchmark_entry_price' => $benchEntry,
            'thesis' => $data['thesis'] ?? null,
            'catalyst' => $data['catalyst'] ?? null,
            'stop_loss_price' => isset($data['stop_loss_price']) && $data['stop_loss_price'] !== '' ? (float) $data['stop_loss_price'] : null,
            'trailing_stop_mode' => (string) ($data['trailing_stop_mode'] ?? 'dma_50'),
            'target_price' => isset($data['target_price']) && $data['target_price'] !== '' ? (float) $data['target_price'] : null,
            'brokerage_and_taxes_inr' => (float) ($data['brokerage_and_taxes_inr'] ?? 0),
        ]);
    }

    public function closeExperiment(
        AlphaExperiment $experiment,
        float $exitPrice,
        string $exitDate,
        string $reason,
        float $brokerageAndTaxesInr = 0.0,
        string $status = 'closed',
        ?string $postMortem = null,
    ): AlphaExperiment {
        $experiment->update([
            'status' => $status,
            'exit_date' => $exitDate,
            'exit_price' => $exitPrice,
            'exit_reason' => $reason,
            'brokerage_and_taxes_inr' => $experiment->brokerage_and_taxes_inr + $brokerageAndTaxesInr,
            'post_mortem_notes' => $postMortem ?: $experiment->post_mortem_notes,
        ]);

        return $experiment->fresh();
    }
}
