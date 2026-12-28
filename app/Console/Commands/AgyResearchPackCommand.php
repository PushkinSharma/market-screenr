<?php

namespace App\Console\Commands;

use App\Services\Analysis\MomentumScannerService;
use App\Services\Family\FamilyPortfolioService;
use App\Services\Family\RiskRadarService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class AgyResearchPackCommand extends Command
{
    protected $signature = 'agy:research-pack
        {--type=momentum : Packet focus: momentum | probation | morning}
        {--top=12 : Number of top non-held momentum candidates to include}
        {--output= : Optional path to save Markdown packet}';

    protected $description = 'Generate a dense Markdown research packet from local SQLite + private vault for Antigravity deep-dive workflows';

    public function handle(
        MomentumScannerService $scanner,
        FamilyPortfolioService $portfolio,
        RiskRadarService $radar,
    ): int {
        $type = (string) $this->option('type');
        $top = max(3, (int) $this->option('top'));

        $snap = $scanner->snapshot(excludeHeld: true);
        $b = $snap['breadth'];
        $lines = [];

        $lines[] = '# Market Screenr -> Antigravity Research Packet ('.today()->toDateString().')';
        $lines[] = '';
        $lines[] = "## 1. Market Breadth & Regime ({$b['universe_count']} NSE Stocks)";
        $lines[] = sprintf('- **Regime:** %s (%s%% > 50-DMA · %s%% > 200-DMA)', $b['regime'], $b['pct_above_50dma'], $b['pct_above_200dma']);
        $lines[] = sprintf('- **Active Setups (Not Held):** %d Stage-2 Breakouts · %d Pullbacks @ Support · %d Uptrending Leaders', $snap['breakouts']->count(), $snap['pullbacks']->count(), $snap['uptrends']->count());
        $lines[] = '';

        $lines[] = '## 2. Leading & Upcoming Sectors (3M vs 6M RS vs Nifty 500)';
        $lines[] = '| Sector | Phase | 3M RS | 6M RS | >50-DMA | Top Leaders |';
        $lines[] = '|---|---|---:|---:|---:|---|';
        foreach ($snap['sectors']->take(10) as $sec) {
            $leaders = implode(', ', array_column($sec['leaders'], 'symbol'));
            $lines[] = sprintf(
                '| %s | %s | %s | %s | %.0f%% | %s |',
                $sec['sector'],
                ucfirst($sec['quadrant']),
                $sec['avg_rs_3m'] !== null ? sprintf('%+.1f%%', $sec['avg_rs_3m']) : '—',
                $sec['avg_rs_6m'] !== null ? sprintf('%+.1f%%', $sec['avg_rs_6m']) : '—',
                $sec['pct_above_50dma'],
                $leaders,
            );
        }
        $lines[] = '';

        if (in_array($type, ['momentum', 'morning'], true)) {
            $candidates = $snap['breakouts']
                ->merge($snap['pullbacks'])
                ->merge($snap['uptrends'])
                ->unique('id')
                ->sortByDesc('readiness')
                ->take($top);

            $lines[] = "## 3. Top {$candidates->count()} Non-Held Momentum Qualifiers (For Antigravity Deep-Dive)";
            $lines[] = '| Symbol | Sector | Score | Price | 50-DMA Stop | RS Comp (Rating) | RSI | MACD | Setup | Audit /10 | Rev-DCF | Latest News |';
            $lines[] = '|---|---|---:|---:|---:|---|---:|---|---|---:|---:|---|';
            foreach ($candidates as $r) {
                $lines[] = sprintf(
                    '| %s | %s | %.0f | ₹%.1f | %s | %s (RS %s) | %s | %s | %s | %s | %s | %s |',
                    $r['symbol'],
                    $r['sector'],
                    $r['readiness'],
                    (float) $r['price'],
                    $r['dma_50'] ? '₹'.number_format($r['dma_50'], 0) : '—',
                    $r['rs_composite'] !== null ? sprintf('%+.1f%%', $r['rs_composite']) : '—',
                    $r['rs_rating'] !== null ? number_format($r['rs_rating'], 0) : '—',
                    $r['rsi_14'] !== null ? number_format($r['rsi_14'], 1) : '—',
                    $r['macd_curl'] ?: 'neutral',
                    $r['setup_label'],
                    $r['forensic_score'] !== null ? number_format($r['forensic_score'], 1) : 'pending',
                    $r['reverse_dcf_implied_cagr'] !== null ? number_format($r['reverse_dcf_implied_cagr'], 1).'%' : '—',
                    $r['latest_catalyst']['title'] ?? '—',
                );
            }
            $lines[] = '';
        }

        if (config('market_screenr.family.enabled') && in_array($type, ['probation', 'morning'], true)) {
            try {
                $famSnap = $portfolio->snapshot();
                $alerts = $radar->evaluate($famSnap);
                $lines[] = '## 4. Private Family Office Critical & Trigger Alerts';
                foreach (array_slice(array_merge($alerts['critical'], $alerts['opportunity']), 0, 12) as $al) {
                    $lines[] = sprintf('- **[%s · %s]** %s — _%s_', strtoupper($al['severity']), $al['symbol'], $al['message'], $al['action']);
                }
                $lines[] = '';
            } catch (\Throwable) {
            }
        }

        $lines[] = '## 5. Recent Material Share News & Filings';
        foreach ($snap['news_feed']->take(10) as $n) {
            $tag = $n['is_held'] ? ' [HELD]' : '';
            $lines[] = sprintf('- **%s%s** (%s, %s): %s', $n['symbol'], $tag, $n['source'], $n['date'], $n['title']);
        }
        $lines[] = '';
        $lines[] = '> Save Antigravity memos directly back into the dashboard with: `php artisan agy:save-memo SYMBOL --file=/tmp/memo.md --sentiment=positive`';

        $markdown = implode("\n", $lines)."\n";

        if ($out = $this->option('output')) {
            File::ensureDirectoryExists(dirname((string) $out));
            File::put((string) $out, $markdown);
            $this->info("Saved Antigravity research packet to {$out}");
        } else {
            $this->line($markdown);
        }

        return self::SUCCESS;
    }
}
