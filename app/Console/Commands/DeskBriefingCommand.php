<?php

namespace App\Console\Commands;

use App\Services\Analysis\MomentumScannerService;
use App\Services\Family\FamilyPortfolioService;
use App\Services\Family\RiskRadarService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;

class DeskBriefingCommand extends Command
{
    protected $signature = 'desk:briefing {--notify : Send a native macOS Notification Center summary alert}';

    protected $description = 'Daily momentum, sector rotation & family office alert digest (with optional macOS desktop notification)';

    public function handle(
        MomentumScannerService $scanner,
        FamilyPortfolioService $portfolio,
        RiskRadarService $radar,
    ): int {
        $mom = $scanner->snapshot(excludeHeld: true);
        $b = $mom['breadth'];

        $this->info('=== Market Screenr Daily Desk Briefing ('.today()->format('D, M j, Y').') ===');
        $this->line(sprintf(
            'Breadth: %s | %.0f%% > 50-DMA | %.0f%% > 200-DMA | %d Breakouts · %d Pullbacks',
            $b['regime'],
            $b['pct_above_50dma'],
            $b['pct_above_200dma'],
            $mom['breakouts']->count(),
            $mom['pullbacks']->count(),
        ));

        if ($mom['upcoming_sectors']->isNotEmpty()) {
            $this->newLine();
            $this->info('Upcoming / Accelerating Sectors:');
            foreach ($mom['upcoming_sectors']->take(4) as $sec) {
                $this->line(sprintf('  • %-22s 3M RS %+.1f%% | %.0f%% > 50-DMA | Leaders: %s', $sec['sector'], (float) $sec['avg_rs_3m'], (float) $sec['pct_above_50dma'], implode(', ', array_column($sec['leaders'], 'symbol'))));
            }
        }

        if ($mom['breakouts']->isNotEmpty() || $mom['pullbacks']->isNotEmpty()) {
            $this->newLine();
            $this->info('Top Non-Held Momentum Setups:');
            foreach ($mom['breakouts']->merge($mom['pullbacks'])->unique('id')->sortByDesc('readiness')->take(6) as $row) {
                $this->line(sprintf(
                    '  • %-12s %-18s ₹%-8.1f RS %+5.1f%% (R%.0f) RSI %-4.1f %s',
                    $row['symbol'],
                    $row['setup_label'],
                    (float) $row['price'],
                    (float) ($row['rs_composite'] ?? 0),
                    (float) ($row['rs_rating'] ?? 0),
                    (float) ($row['rsi_14'] ?? 0),
                    $row['macd_curl'] === 'bullish_curl' ? '[MACD ▲]' : '',
                ));
            }
        }

        $criticalCount = 0;
        if (config('market_screenr.family.enabled')) {
            try {
                $fam = $portfolio->snapshot();
                $alerts = $radar->evaluate($fam);
                $criticalCount = count($alerts['critical']);

                $this->newLine();
                $this->info("Family Office Risk Radar ({$criticalCount} critical · ".count($alerts['opportunity']).' opportunities):');
                foreach (array_slice($alerts['critical'], 0, 5) as $al) {
                    $this->warn("  ! [{$al['symbol']}] {$al['message']}");
                }
                foreach (array_slice($alerts['opportunity'], 0, 4) as $al) {
                    $this->line("  + [{$al['symbol']}] {$al['message']}");
                }
            } catch (\Throwable) {
            }
        }

        if ($this->option('notify') && PHP_OS_FAMILY === 'Darwin') {
            $summary = sprintf(
                '%d breakouts, %d pullbacks, %d upcoming sectors · %d critical portfolio alerts',
                $mom['breakouts']->count(),
                $mom['pullbacks']->count(),
                $mom['upcoming_sectors']->count(),
                $criticalCount,
            );
            $escaped = str_replace('"', '\\"', $summary);
            Process::run(['osascript', '-e', "display notification \"{$escaped}\" with title \"Market Screenr Desk\""]);
        }

        return self::SUCCESS;
    }
}
