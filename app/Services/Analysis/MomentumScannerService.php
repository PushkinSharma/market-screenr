<?php

namespace App\Services\Analysis;

use App\Models\Company;
use App\Models\CompanyIntel;
use App\Models\Family\FamilyHolding;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Surfaces actionable 2027 momentum setups, non-held new ideas, live share news,
 * and unified market/portfolio alert triggers.
 */
class MomentumScannerService
{
    public function __construct(
        private SectorRotationService $sectorRotation,
    ) {}

    /**
     * @return array<int, string>
     */
    public function heldSymbols(): array
    {
        if (! config('market_screenr.family.enabled')) {
            return [];
        }

        try {
            if (! Schema::connection('family')->hasTable('family_holdings')) {
                return [];
            }

            return FamilyHolding::query()->distinct()->pluck('symbol')->map(fn ($s) => strtoupper((string) $s))->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Build complete Momentum & Sector Desk snapshot.
     *
     * @return array<string, mixed>
     */
    public function snapshot(bool $excludeHeld = true, ?string $sectorFilter = null): array
    {
        $held = array_flip($this->heldSymbols());
        $rotation = $this->sectorRotation->analyze();

        $companies = Company::query()
            ->with([
                'latestMetric',
                'intel' => fn ($q) => $q->whereIn('intel_type', ['news', 'announcement'])
                    ->latest('published_at')
                    ->limit(3),
            ])
            ->where('market', 'IN')
            ->where('is_active', true)
            ->whereHas('latestMetric', fn ($q) => $q->whereNotNull('current_price'))
            ->get();

        $allRows = $companies->map(function (Company $c) use ($held) {
            $m = $c->latestMetric;
            $isHeld = isset($held[strtoupper($c->symbol)]);

            $latestMaterial = $c->intel->first(fn (CompanyIntel $i) => ! $this->isNoiseIntel($i));

            // Momentum Readiness Score (0-100) for fast ranking
            $rsScore = $m?->rs_rating !== null ? (float) $m->rs_rating : 50.0;
            $setupBonus = match ($m?->setup_stage) {
                'stage2_breakout' => 22.0,
                'pullback_at_support' => 18.0,
                'stage2_uptrend' => 10.0,
                'base_building' => 5.0,
                default => -15.0,
            };
            $macdBonus = $m?->macd_curl === 'bullish_curl' ? 8.0 : ($m?->macd_curl === 'bearish_curl' ? -6.0 : 0.0);
            $forensicAdj = $m?->forensic_score !== null
                ? (((float) $m->forensic_score >= 7.0) ? 8.0 : (((float) $m->forensic_score < 5.0) ? -18.0 : 0.0))
                : 0.0;
            $readiness = round(max(0, min(100, ($rsScore * 0.65) + $setupBonus + $macdBonus + $forensicAdj)), 1);

            return [
                'company' => $c,
                'id' => $c->id,
                'symbol' => $c->symbol,
                'name' => $c->name,
                'sector' => $c->sector ?: 'Unclassified',
                'is_held' => $isHeld,
                'price' => $m?->current_price !== null ? (float) $m->current_price : null,
                'dma_50' => $m?->dma_50 !== null ? (float) $m->dma_50 : null,
                'distance_from_dma_50_pct' => $m?->distance_from_dma_50_pct !== null ? (float) $m->distance_from_dma_50_pct : null,
                'distance_from_dma_200_pct' => $m?->distance_from_dma_200_pct !== null ? (float) $m->distance_from_dma_200_pct : null,
                'rsi_14' => $m?->rsi_14 !== null ? (float) $m->rsi_14 : null,
                'macd_curl' => $m?->macd_curl,
                'volume_spike_ratio' => $m?->volume_spike_ratio !== null ? (float) $m->volume_spike_ratio : null,
                'volume_dryup_ratio' => $m?->volume_dryup_ratio !== null ? (float) $m->volume_dryup_ratio : null,
                'rs_3m' => $m?->rs_nifty500_3m !== null ? (float) $m->rs_nifty500_3m : null,
                'rs_6m' => $m?->rs_nifty500_6m !== null ? (float) $m->rs_nifty500_6m : null,
                'rs_composite' => $m?->rs_composite_score !== null ? (float) $m->rs_composite_score : null,
                'rs_rating' => $m?->rs_rating !== null ? (float) $m->rs_rating : null,
                'setup_stage' => $m?->setup_stage,
                'setup_label' => $m?->setupLabel() ?? '—',
                'setup_notes' => $m?->setup_notes,
                'pe' => $m?->current_pe !== null ? (float) $m->current_pe : null,
                'roce' => $m?->roce !== null ? (float) $m->roce : null,
                'forensic_score' => $m?->forensic_score !== null ? (float) $m->forensic_score : null,
                'reverse_dcf_implied_cagr' => $m?->reverse_dcf_implied_cagr !== null ? (float) $m->reverse_dcf_implied_cagr : null,
                'readiness' => $readiness,
                'latest_catalyst' => $latestMaterial ? [
                    'type' => $latestMaterial->intel_type,
                    'category' => $latestMaterial->metadata['category'] ?? 'news',
                    'title' => $latestMaterial->title,
                    'date' => $latestMaterial->published_at?->format('M j'),
                    'url' => $latestMaterial->metadata['url'] ?? $latestMaterial->metadata['pdf_url'] ?? null,
                    'source' => $latestMaterial->metadata['source'] ?? $latestMaterial->metadata['exchange'] ?? null,
                ] : null,
            ];
        });

        $scoped = $allRows
            ->when($excludeHeld, fn (Collection $c) => $c->where('is_held', false))
            ->when($sectorFilter, fn (Collection $c) => $c->filter(fn ($r) => stripos($r['sector'], $sectorFilter) !== false))
            ->values();

        $breakouts = $scoped->where('setup_stage', 'stage2_breakout')->sortByDesc('readiness')->values();
        $pullbacks = $scoped->where('setup_stage', 'pullback_at_support')->sortByDesc('readiness')->values();
        $uptrends = $scoped
            ->whereIn('setup_stage', ['stage2_breakout', 'pullback_at_support', 'stage2_uptrend'])
            ->filter(fn ($r) => ($r['rs_3m'] ?? $r['rs_composite'] ?? -1) > 0)
            ->sortByDesc('readiness')
            ->values();
        $macdCurls = $scoped
            ->where('macd_curl', 'bullish_curl')
            ->filter(fn ($r) => ($r['distance_from_dma_200_pct'] ?? -99) > -5)
            ->sortByDesc('readiness')
            ->values();

        // Live unified news & material catalysts feed (filters out routine trading-window noise)
        $newsFeed = CompanyIntel::query()
            ->with('company')
            ->whereIn('intel_type', ['news', 'announcement'])
            ->where('published_at', '>=', now()->subDays(21)->toDateString())
            ->latest('published_at')
            ->latest('id')
            ->limit(60)
            ->get()
            ->filter(fn (CompanyIntel $i) => ! $this->isNoiseIntel($i))
            ->take(25)
            ->map(function (CompanyIntel $i) use ($held) {
                $sym = strtoupper((string) ($i->company?->symbol ?? ''));

                return [
                    'company_id' => $i->company_id,
                    'symbol' => $sym,
                    'is_held' => isset($held[$sym]),
                    'type' => $i->intel_type,
                    'category' => $i->metadata['category'] ?? 'market_news',
                    'sentiment' => $i->sentiment ?? 'neutral',
                    'title' => $i->title,
                    'date' => $i->published_at?->format('M j, Y'),
                    'source' => $i->metadata['source'] ?? $i->metadata['exchange'] ?? 'Exchange',
                    'url' => $i->metadata['url'] ?? $i->metadata['pdf_url'] ?? null,
                ];
            })
            ->values();

        // Actionable Momentum Alerts Stream
        $alerts = $this->buildActionAlerts($breakouts, $pullbacks, $rotation['sectors'], $newsFeed);

        return [
            'breadth' => $rotation['market_breadth'],
            'sectors' => $rotation['sectors'],
            'upcoming_sectors' => $rotation['sectors']->where('quadrant', 'upcoming')->values(),
            'leading_sectors' => $rotation['sectors']->where('quadrant', 'leading')->values(),
            'breakouts' => $breakouts,
            'pullbacks' => $pullbacks,
            'uptrends' => $uptrends,
            'macd_curls' => $macdCurls,
            'all_candidates' => $scoped->sortByDesc('readiness')->values(),
            'news_feed' => $newsFeed,
            'alerts' => $alerts,
            'held_count' => count($held),
            'new_ideas_count' => $allRows->where('is_held', false)->count(),
        ];
    }

    private function isNoiseIntel(CompanyIntel $i): bool
    {
        if (($i->metadata['category'] ?? '') === 'compliance_noise') {
            return true;
        }

        $lower = strtolower((string) $i->title);

        foreach (['trading window', 'esop', 'loss of share', 'duplicate share', 'newspaper', 'general updates', 'share price', 'stock price', 'market cap', 'option chain', 'seasonal returns', 'price to earnings forward', 'cyril amarchand', 'live nse:'] as $noise) {
            if (str_contains($lower, $noise)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $breakouts
     * @param  Collection<int, array<string, mixed>>  $pullbacks
     * @param  Collection<int, array<string, mixed>>  $sectors
     * @param  Collection<int, array<string, mixed>>  $news
     * @return array<int, array<string, mixed>>
     */
    private function buildActionAlerts(Collection $breakouts, Collection $pullbacks, Collection $sectors, Collection $news): array
    {
        $alerts = [];

        foreach ($sectors->where('quadrant', 'upcoming')->take(3) as $sec) {
            $leaderList = implode(', ', array_column($sec['leaders'], 'symbol'));
            $alerts[] = [
                'severity' => 'opportunity',
                'type' => 'Upcoming sector',
                'symbol' => $sec['sector'],
                'company_id' => $sec['leaders'][0]['id'] ?? null,
                'headline' => sprintf('%s accelerating (+%.1f%% 3M RS vs N500, %.0f%% > 50-DMA)', $sec['sector'], (float) $sec['avg_rs_3m'], (float) $sec['pct_above_50dma']),
                'detail' => "Leaders: {$leaderList}",
            ];
        }

        foreach ($breakouts->take(4) as $b) {
            $alerts[] = [
                'severity' => 'breakout',
                'type' => 'Stage-2 breakout',
                'symbol' => $b['symbol'],
                'company_id' => $b['id'],
                'headline' => sprintf('%s breaking out @ ₹%.1f (RS %+.1f%% · Rating %.0f)', $b['symbol'], (float) $b['price'], (float) ($b['rs_composite'] ?? 0), (float) ($b['rs_rating'] ?? 0)),
                'detail' => $b['setup_notes'] ?: $b['sector'],
            ];
        }

        foreach ($pullbacks->filter(fn ($p) => ($p['rs_composite'] ?? 0) > 5)->take(4) as $p) {
            $alerts[] = [
                'severity' => 'setup',
                'type' => 'Pullback @ support',
                'symbol' => $p['symbol'],
                'company_id' => $p['id'],
                'headline' => sprintf('%s resting near support @ ₹%.1f (RS %+.1f%% · RSI %.0f)', $p['symbol'], (float) $p['price'], (float) ($p['rs_composite'] ?? 0), (float) ($p['rsi_14'] ?? 0)),
                'detail' => $p['setup_notes'] ?: $p['sector'],
            ];
        }

        foreach ($news->whereIn('category', ['order_win', 'bullish_catalyst', 'risk_alert'])->take(4) as $n) {
            $alerts[] = [
                'severity' => $n['sentiment'] === 'negative' ? 'risk' : 'catalyst',
                'type' => $n['is_held'] ? 'Held share news' : 'Catalyst news',
                'symbol' => $n['symbol'],
                'company_id' => $n['company_id'],
                'headline' => $n['title'],
                'detail' => "{$n['source']} · {$n['date']}",
            ];
        }

        return $alerts;
    }
}
