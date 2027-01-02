<?php

namespace App\Services\Analysis;

use App\Models\AlertState;
use App\Models\CandidateBrief;
use App\Models\Company;
use App\Models\CompanyIntel;
use App\Models\CorporateEvent;
use App\Models\Family\FamilyRule;
use App\Services\Family\AlphaLedgerService;
use App\Services\Family\FamilyPortfolioService;
use App\Services\Family\TaxPlannerService;
use App\Services\MarketData\BenchmarkSyncService;
use App\Services\MarketData\EventCalendarClient;
use App\Services\MarketData\ShareNewsClient;
use App\Services\MarketData\YahooFinanceClient;
use App\Services\MetricCalculator;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Time-boxed 14-day (or 30-day) Plain-English Action & Alerts Engine.
 * Filters out permanent background noise and surfaces ONLY what needs a decision,
 * preparation, or entry inside the upcoming window.
 */
class ActionAlertsService
{
    public function __construct(
        private CandidateShortlistService $candidates,
        private MomentumScannerService $scanner,
        private FamilyPortfolioService $familyPortfolio,
        private AlphaLedgerService $alphaLedger,
        private TaxPlannerService $taxPlanner,
        private YahooFinanceClient $yahoo,
        private BenchmarkSyncService $benchmarkSync,
        private EventCalendarClient $eventCalendar,
        private ShareNewsClient $newsClient,
        private MetricCalculator $calculator,
    ) {}

    private const CACHE_VERSION_KEY = 'action_alerts:version';

    private const CACHE_TTL_SECONDS = 60;

    /**
     * Build the focused upcoming-window alert board (cached for 60s; invalidated on snooze/refresh).
     *
     * @return array<string, mixed>
     */
    public function forWindow(int $windowDays = 14, bool $includeSnoozed = false, float $tacticalBudgetInr = 1000000.0): array
    {
        $days = max(7, min(45, $windowDays));
        $version = (int) Cache::get(self::CACHE_VERSION_KEY, 1);
        $cacheKey = sprintf(
            'action_alerts:v%d:d%s:w%d:s%d:b%d:f%d',
            $version,
            today()->toDateString(),
            $days,
            $includeSnoozed ? 1 : 0,
            (int) round($tacticalBudgetInr),
            (int) config('market_screenr.family.enabled'),
        );

        $cached = Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, function () use ($days, $includeSnoozed, $tacticalBudgetInr) {
            $data = $this->buildWindow($days, $includeSnoozed, $tacticalBudgetInr);
            // Store only plain arrays/scalars so Laravel 13's hardened cache unserializer never sees Collection objects
            $data['upcoming_events'] = $data['upcoming_events'] instanceof \Illuminate\Support\Collection
                ? $data['upcoming_events']->all()
                : $data['upcoming_events'];
            $data['recent_news'] = $data['recent_news'] instanceof \Illuminate\Support\Collection
                ? $data['recent_news']->all()
                : $data['recent_news'];

            return $data;
        });

        $cached['upcoming_events'] = collect($cached['upcoming_events'] ?? []);
        $cached['recent_news'] = collect($cached['recent_news'] ?? []);

        return $cached;
    }

    public function invalidateCache(): void
    {
        Cache::forever(self::CACHE_VERSION_KEY, ((int) Cache::get(self::CACHE_VERSION_KEY, 1)) + 1);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildWindow(int $days, bool $includeSnoozed, float $tacticalBudgetInr): array
    {
        $start = today();
        $end = today()->addDays($days);

        $snoozedKeys = $includeSnoozed
            ? []
            : AlertState::query()
                ->whereNotNull('snoozed_until')
                ->whereDate('snoozed_until', '>=', $start->toDateString())
                ->pluck('alert_key')
                ->flip()
                ->all();

        $familyEnabled = (bool) config('market_screenr.family.enabled');
        $heldMap = [];
        $probationMap = [];
        $alphaOpenMap = [];
        $hasActiveFyLock = false;
        $fyLockUntil = null;

        $trimsAndStops = [];
        $taxAndCheckpoints = [];

        // 1. Private Family Office + Alpha Lab actions (if enabled)
        if ($familyEnabled) {
            try {
                $famSnap = $this->familyPortfolio->snapshot();
                foreach ($famSnap['all_holdings'] ?? [] as $h) {
                    $sym = strtoupper((string) $h['symbol']);
                    $heldMap[$sym] = $h;
                    if (str_contains(strtolower((string) $h['status']), 'probation')) {
                        $probationMap[$sym] = true;
                    }
                }

                $taxDash = $this->taxPlanner->dashboard('FY27-28');
                if (! empty($taxDash['fy26_locks'])) {
                    $firstLock = $taxDash['fy26_locks'][0];
                    $fyLockUntil = (string) ($firstLock['lock_until'] ?? '2027-03-31');
                    $hasActiveFyLock = $start->lte(Carbon::parse($fyLockUntil));

                    // Only show FY lock expiry countdown inside window when lock ends within $days
                    $lockDaysLeft = (int) $firstLock['days_remaining'];
                    if ($lockDaysLeft >= 0 && $lockDaysLeft <= $days) {
                        $taxAndCheckpoints[] = [
                            'key' => "tax-lock-end-{$fyLockUntil}",
                            'category' => 'Tax Lock Unlock',
                            'symbol' => '3-PAN TAX',
                            'company_id' => null,
                            'date_label' => Carbon::parse($fyLockUntil)->format('M j, Y'),
                            'days_away' => $lockDaysLeft,
                            'urgency' => 'high',
                            'headline' => sprintf('Realized-gain tax lock ends in %d days (%s)', $lockDaysLeft, Carbon::parse($fyLockUntil)->format('M j')),
                            'action' => 'Prepare post-lock staggered trims and ₹1.25L/PAN Sec 112A tax-free LTCG harvest batches on Tax Planner.',
                            'link' => route('family.tax-planner'),
                            'link_label' => 'Open Tax Planner',
                        ];
                    }
                }

                // A. Alpha Lab open positions near/below trailing stop (highest priority!)
                $alphaDash = $this->alphaLedger->dashboard();
                foreach ($alphaDash['rows'] ?? [] as $row) {
                    if ($row['is_closed'] || in_array($row['status'], ['watchlist', 'paper'], true)) {
                        continue;
                    }
                    $sym = strtoupper((string) $row['symbol']);
                    $alphaOpenMap[$sym] = $row;

                    if (in_array($row['stop_alert'], ['breached', 'near'], true)) {
                        $isBreached = $row['stop_alert'] === 'breached';
                        $trimsAndStops[] = [
                            'key' => "alpha-stop-{$sym}-{$row['stop_alert']}",
                            'urgency' => $isBreached ? 'high' : 'medium',
                            'badge' => $isBreached ? 'Alpha Stop Hit' : 'Near Alpha Stop',
                            'symbol' => $sym,
                            'company_id' => $row['company_id'],
                            'headline' => $isBreached
                                ? sprintf('%s fell below your Alpha Lab stop-loss (₹%.1f vs stop ₹%.1f)', $sym, (float) $row['effective_price'], (float) $row['effective_stop_price'])
                                : sprintf('%s is only %.1f%% above your Alpha Lab stop (₹%.1f vs ₹%.1f)', $sym, (float) $row['stop_distance_pct'], (float) $row['effective_price'], (float) $row['effective_stop_price']),
                            'action' => $isBreached
                                ? 'Exit or trim per your momentum rule to protect capital and log the close in Alpha Lab.'
                                : 'Watch today\'s closing price closely — do not widen your stop-loss.',
                            'tax_note' => null,
                            'link' => route('family.alpha-lab'),
                            'link_label' => 'Manage in Alpha Lab',
                        ];
                    }
                }

                // B. Custom Price Triggers (hit OR within 3.5% of firing!)
                $triggers = FamilyRule::query()->where('rule_type', 'price_trigger')->where('is_active', true)->get();
                foreach ($triggers as $rule) {
                    $cfg = $rule->config ?? [];
                    $sym = strtoupper((string) ($cfg['symbol'] ?? $rule->target));
                    $target = isset($cfg['price']) ? (float) $cfg['price'] : null;
                    $dir = (string) ($cfg['direction'] ?? 'above');
                    $holding = $heldMap[$sym] ?? null;
                    $live = $holding['live_price'] ?? null;

                    if ($target === null || $live === null || $target <= 0) {
                        continue;
                    }

                    $hit = $dir === 'below' ? $live <= $target : $live >= $target;
                    $gapPct = abs(($live - $target) / $target) * 100.0;

                    if ($hit || $gapPct <= 3.5) {
                        $trimsAndStops[] = [
                            'key' => "price-trigger-{$sym}-{$dir}-{$target}",
                            'urgency' => $hit ? 'high' : 'medium',
                            'badge' => $hit ? 'Price Trigger Hit' : 'Trigger Approaching',
                            'symbol' => $sym,
                            'company_id' => $holding['company_id'] ?? null,
                            'headline' => $hit
                                ? sprintf('%s hit your target price: ₹%.1f (%s ₹%.1f)', $sym, $live, $dir, $target)
                                : sprintf('%s is %.1f%% away from your %s ₹%.1f trigger (now ₹%.1f)', $sym, $gapPct, $dir, $target, $live),
                            'action' => (string) ($cfg['action'] ?? $rule->title),
                            'tax_note' => ($dir === 'above' && $hasActiveFyLock)
                                ? "Tax lock active until {$fyLockUntil}: check Tax Planner before booking equity gains."
                                : null,
                            'link' => isset($holding['company_id']) ? route('company', $holding['company_id']) : route('family.dashboard'),
                            'link_label' => 'Open stock',
                        ];
                    }
                }

                // C. Held Probation stocks below 50-DMA & Significant Fresh Core Breakdowns
                // Keep the 14-day board high-signal: ignore tiny 0.1–4.9% wobbles on core holdings/ETFs.
                foreach ($heldMap as $sym => $h) {
                    if ($h['trailing_stop_signal'] !== 'breached') {
                        continue;
                    }

                    $isProbation = isset($probationMap[$sym]);
                    $daysBelow = (int) ($h['consecutive_closes_below_dma_50'] ?? 1);
                    $belowPct = abs((float) ($h['distance_from_dma_50_pct'] ?? 0));
                    $isFrozenOrEtf = str_contains(strtolower((string) $h['status']), 'frozen')
                        || str_contains(strtolower((string) ($h['asset_type'] ?? '')), 'etf')
                        || str_ends_with($sym, 'BEES')
                        || str_ends_with($sym, 'ETF');

                    if (! $isProbation) {
                        if ($isFrozenOrEtf || $belowPct < 5.0 || $daysBelow < 3 || $daysBelow > 12) {
                            continue;
                        }
                    } elseif ($belowPct < 2.0) {
                        continue;
                    }

                    $trimsAndStops[] = [
                        'key' => "held-stop-{$sym}",
                        'urgency' => $isProbation ? 'high' : 'medium',
                        'badge' => $isProbation ? 'Probation Guardrail' : 'Core Freeze (Do Not Add)',
                        'symbol' => $sym,
                        'company_id' => $h['company_id'] ?? null,
                        'headline' => sprintf(
                            '%s is %.1f%% below its 50-day trend line (₹%.1f vs ₹%.1f · %dd below)',
                            $sym,
                            $belowPct,
                            (float) $h['live_price'],
                            (float) $h['dma_50'],
                            $daysBelow,
                        ),
                        'action' => $isProbation
                            ? 'Probation rule: do NOT buy the dip. Wait for the upcoming quarterly result and check margins/cash flow before deciding trim or exit.'
                            : 'Core Bucket A rule: do NOT auto-sell for tax reasons, and pause fresh adds until the trend stabilizes and quarterly earnings confirm the business is intact.',
                        'tax_note' => ($hasActiveFyLock && ($h['pnl_inr'] ?? 0) > 0)
                            ? "Wait until after {$fyLockUntil} to sell profitable equity lots (tax lock active)."
                            : null,
                        'link' => isset($h['company_id']) ? route('company', $h['company_id']) : route('family.dashboard'),
                        'link_label' => 'Review thesis',
                    ];
                }

                // D. Upcoming ST -> LT Vesting Lots inside window
                foreach ($taxDash['upcoming_lots'] ?? [] as $lot) {
                    $d = (int) ($lot['days_to_lt'] ?? 999);
                    if ($d >= 0 && $d <= $days) {
                        $taxAndCheckpoints[] = [
                            'key' => "lot-vest-{$lot['id']}",
                            'category' => 'Tax Vesting (LT)',
                            'symbol' => strtoupper((string) $lot['symbol']),
                            'company_id' => $heldMap[strtoupper((string) $lot['symbol'])]['company_id'] ?? null,
                            'date_label' => Carbon::parse($lot['vests_lt_on'])->format('M j, Y'),
                            'days_away' => $d,
                            'urgency' => 'low',
                            'headline' => sprintf('%s (%s) turns Long-Term on %s (%s shares)', $lot['symbol'], $lot['member_name'], Carbon::parse($lot['vests_lt_on'])->format('M j'), number_format((float) $lot['qty'], 0)),
                            'action' => 'After this date, gains qualify for lower 12.5% LTCG / ₹1.25L tax-free annual harvest instead of 20% STCG.',
                            'link' => route('family.tax-planner'),
                            'link_label' => 'View in Tax Planner',
                        ];
                    }
                }

                // E. Planned Rotation Tranches due inside window
                foreach ($taxDash['tranches'] ?? [] as $tr) {
                    if (! in_array($tr->status, ['planned', 'ready'], true) || ! $tr->planned_date) {
                        continue;
                    }
                    if ($tr->planned_date->between($start, $end)) {
                        $d = (int) $start->diffInDays($tr->planned_date, false);
                        $taxAndCheckpoints[] = [
                            'key' => "tranche-{$tr->id}",
                            'category' => 'Scheduled Rotation',
                            'symbol' => strtoupper((string) $tr->source_name),
                            'company_id' => null,
                            'date_label' => $tr->planned_date->format('M j, Y'),
                            'days_away' => $d,
                            'urgency' => 'medium',
                            'headline' => sprintf('%s: %s (~₹%.2f L)', $tr->member?->name ?? 'Family', $tr->source_name, ((float) $tr->planned_amount_inr) / 100000),
                            'action' => $tr->destination_name ? "Rotate proceeds into {$tr->destination_name}." : 'Execute planned rotation tranche and log on Tax Planner.',
                            'link' => route('family.tax-planner'),
                            'link_label' => 'Open Tax Planner',
                        ];
                    }
                }
            } catch (\Throwable) {
                // Keep public alerts board resilient if private DB is not active
            }
        }

        // 2. Upcoming Earnings, Board Meetings & Review Events (strictly inside Next $days Days!)
        $candidateMap = CandidateBrief::query()
            ->where('is_active', true)
            ->get()
            ->keyBy(fn (CandidateBrief $b) => strtoupper($b->symbol));

        $upcomingEvents = CorporateEvent::query()
            ->with('company')
            ->whereDate('event_date', '>=', $start->toDateString())
            ->whereDate('event_date', '<=', $end->toDateString())
            ->orderBy('event_date')
            ->orderBy('symbol')
            ->get()
            ->map(function (CorporateEvent $ev) use ($start, $heldMap, $probationMap, $alphaOpenMap, $candidateMap) {
                $sym = strtoupper($ev->symbol);
                $daysAway = max(0, (int) $start->diffInDays($ev->event_date, false));

                $relation = match (true) {
                    isset($probationMap[$sym]) => 'Probation',
                    isset($alphaOpenMap[$sym]) => 'Alpha Lab',
                    isset($heldMap[$sym]) => 'Held',
                    $candidateMap->has($sym) => 'Candidate',
                    in_array($ev->source, ['manual', 'antigravity'], true) && $ev->company_id === null => 'Desk Plan',
                    default => 'Market',
                };

                $whenLabel = match ($daysAway) {
                    0 => 'Today',
                    1 => 'Tomorrow',
                    default => "In {$daysAway} days",
                };

                return [
                    'id' => $ev->id,
                    'key' => "event-{$ev->id}",
                    'symbol' => $sym,
                    'company_id' => $ev->company_id,
                    'company_name' => $ev->company?->name ?: $sym,
                    'event_type' => $ev->event_type,
                    'type_label' => $ev->typeLabel(),
                    'event_date' => $ev->event_date->format('D, M j'),
                    'event_iso' => $ev->event_date->toDateString(),
                    'days_away' => $daysAway,
                    'when_label' => $whenLabel,
                    'relation' => $relation,
                    'priority' => in_array($relation, ['Probation', 'Alpha Lab', 'Held', 'Candidate', 'Desk Plan'], true) ? 1 : 2,
                    'title' => $ev->title,
                    'what_to_watch' => $ev->what_to_watch ?: 'Check revenue growth, operating margins, and management commentary for the next 2 quarters.',
                    'source' => $ev->source,
                    'link' => $ev->company_id ? route('company', $ev->company_id) : route('candidates'),
                    'link_label' => $ev->company_id ? 'Open stock' : 'Open shortlist',
                ];
            })
            // Keep the 14-day board focused on held, probation, Alpha Lab, shortlisted candidates, and custom reminders
            ->filter(fn ($ev) => $ev['priority'] === 1 || in_array($ev['source'], ['manual', 'antigravity'], true))
            ->sortBy([['priority', 'asc'], ['days_away', 'asc'], ['symbol', 'asc']])
            ->values();

        // 3. Momentum Buy Signals (Next 2 Weeks) — strictly gated by the 5-point Discipline Rulebook
        $candSnap = $this->candidates->snapshot(tacticalBudgetInr: $tacticalBudgetInr, excludeHeld: false);
        $momentumBuys = [];

        foreach ($candSnap['all_items'] as $item) {
            if (! in_array($item['verdict'], ['enter', 'buy_on_dip'], true) || $item['in_alpha_lab']) {
                continue;
            }

            $live = $item['live_price'];
            $entryMax = $item['disciplined_entry_max'];
            $nearDisciplinedEntry = ! $item['is_actionable_now']
                && $item['gate']['gate_status'] === 'wait_pullback'
                && $live !== null
                && $entryMax !== null
                && $live > 0
                && (($live - $entryMax) / $live) * 100.0 <= 2.0;

            if ($item['is_actionable_now'] || $nearDisciplinedEntry) {
                $momentumBuys[] = [
                    'key' => "buy-cand-{$item['symbol']}",
                    'symbol' => $item['symbol'],
                    'name' => $item['name'],
                    'sector' => $item['sector'],
                    'company_id' => $item['company_id'],
                    'verdict_label' => $item['is_actionable_now'] ? 'Passes All 5 Rules' : 'Near Limit Entry',
                    'zone_label' => $item['is_actionable_now']
                        ? sprintf('R:R %.1f:1 · %s', (float) ($item['rr_ratio'] ?? 0), $item['zone_label'])
                        : sprintf('Set limit order ≤ ₹%s', number_format((float) $entryMax, 0)),
                    'live_price' => $item['live_price'],
                    'buy_zone_low' => $item['buy_zone_low'],
                    'buy_zone_high' => $entryMax ?? $item['buy_zone_high'],
                    'stop_loss' => $item['stop_loss'],
                    'suggested_amount_inr' => $item['suggested_amount_inr'],
                    'suggested_qty' => $item['suggested_qty'],
                    'opinion' => $item['opinion_summary'],
                    'is_researched' => true,
                    'link' => route('candidates').'#cand-'.$item['symbol'],
                ];
            }
        }

        // Also surface top unreviewed breakout if any (max 2) so new leaders are never missed
        foreach ($candSnap['unreviewed_leads']->where('setup_stage', 'stage2_breakout')->take(2) as $lead) {
            $momentumBuys[] = [
                'key' => "buy-lead-{$lead['symbol']}",
                'symbol' => $lead['symbol'],
                'name' => $lead['name'],
                'sector' => $lead['sector'],
                'company_id' => $lead['id'],
                'verdict_label' => 'New Breakout (Needs Review)',
                'zone_label' => 'Fresh breakout on scanner',
                'live_price' => $lead['price'],
                'buy_zone_low' => null,
                'buy_zone_high' => null,
                'stop_loss' => $lead['dma_50'],
                'suggested_amount_inr' => null,
                'suggested_qty' => null,
                'opinion' => sprintf('Strong momentum leader (%s). Ask Antigravity for a plain-English business review before buying.', $lead['sector']),
                'is_researched' => false,
                'link' => route('company', $lead['id']),
            ];
        }

        // 4. Fresh Material News (last 7 days ONLY, strictly held + candidate + alpha lab symbols!)
        $watchSymbols = array_values(array_unique(array_merge(
            array_keys($heldMap),
            array_keys($alphaOpenMap),
            $candidateMap->keys()->all(),
        )));

        $recentNews = collect();
        if (! empty($watchSymbols)) {
            $recentNews = CompanyIntel::query()
                ->with('company')
                ->whereIn('intel_type', ['news', 'announcement'])
                ->where('published_at', '>=', now()->subDays(7)->toDateString())
                ->whereHas('company', fn ($q) => $q->whereIn('symbol', $watchSymbols))
                ->latest('published_at')
                ->latest('id')
                ->limit(40)
                ->get()
                ->filter(function (CompanyIntel $i) {
                    if (($i->metadata['category'] ?? '') === 'compliance_noise') {
                        return false;
                    }
                    $lower = strtolower((string) $i->title);
                    foreach (['trading window', 'esop', 'loss of share', 'duplicate share', 'newspaper', 'general updates', 'share price', 'stock price', 'market cap', 'option chain', 'seasonal returns', 'price to earnings forward', 'cyril amarchand', 'live nse:'] as $noise) {
                        if (str_contains($lower, $noise)) {
                            return false;
                        }
                    }

                    return true;
                })
                ->take(8)
                ->map(function (CompanyIntel $i) use ($heldMap, $candidateMap) {
                    $sym = strtoupper((string) ($i->company?->symbol ?? ''));

                    return [
                        'key' => "news-{$i->id}",
                        'symbol' => $sym,
                        'company_id' => $i->company_id,
                        'relation' => isset($heldMap[$sym]) ? 'Held' : ($candidateMap->has($sym) ? 'Candidate' : 'Watch'),
                        'sentiment' => $i->sentiment ?? 'neutral',
                        'title' => $i->title,
                        'date' => $i->published_at?->format('M j'),
                        'source' => $i->metadata['source'] ?? $i->metadata['exchange'] ?? 'News',
                        'url' => $i->metadata['url'] ?? $i->metadata['pdf_url'] ?? null,
                    ];
                })
                ->values();
        }

        // Apply snooze filtering
        $filterSnoozed = fn (array $items) => array_values(array_filter(
            $items,
            fn ($item) => ! isset($snoozedKeys[$item['key'] ?? '']),
        ));

        $trimsAndStops = $filterSnoozed($trimsAndStops);
        $upcomingEvents = collect($filterSnoozed($upcomingEvents->all()));
        $momentumBuys = $filterSnoozed($momentumBuys);
        $taxAndCheckpoints = $filterSnoozed($taxAndCheckpoints);

        $totalActionable = count($trimsAndStops) + $upcomingEvents->count() + count($momentumBuys) + count($taxAndCheckpoints);

        return [
            'window_days' => $days,
            'window_start' => $start->format('M j'),
            'window_end' => $end->format('M j, Y'),
            'has_fy_lock' => $hasActiveFyLock,
            'fy_lock_until' => $fyLockUntil,
            'snoozed_count' => count($snoozedKeys),
            'counts' => [
                'total' => $totalActionable,
                'trims_and_stops' => count($trimsAndStops),
                'upcoming_events' => $upcomingEvents->count(),
                'momentum_buys' => count($momentumBuys),
                'tax_and_checkpoints' => count($taxAndCheckpoints),
                'recent_news' => $recentNews->count(),
            ],
            'trims_and_stops' => $trimsAndStops,
            'upcoming_events' => $upcomingEvents,
            'momentum_buys' => $momentumBuys,
            'tax_and_checkpoints' => $taxAndCheckpoints,
            'recent_news' => $recentNews,
            'breadth' => $candSnap['breadth'],
        ];
    }

    /**
     * Quick count for the sidebar badge (lightweight).
     */
    public function sidebarBadgeCount(): int
    {
        try {
            $snap = $this->forWindow(14, false);

            return (int) ($snap['counts']['trims_and_stops'] + $snap['counts']['upcoming_events'] + $snap['counts']['momentum_buys']);
        } catch (\Throwable) {
            return 0;
        }
    }

    public function snoozeAlert(string $alertKey, int $days = 7): void
    {
        AlertState::query()->updateOrCreate(
            ['alert_key' => $alertKey],
            [
                'status' => 'snoozed',
                'snoozed_until' => today()->addDays(max(1, $days))->toDateString(),
            ],
        );

        $this->invalidateCache();
    }

    public function clearSnoozes(): void
    {
        AlertState::query()->delete();
        $this->invalidateCache();
    }

    /**
     * One-click local refresh for the Next 14 Days board:
     * updates live prices for candidates + held stocks, syncs NSE upcoming events, and refreshes recent news.
     *
     * @return array{prices_updated: int, events_synced: int, news_stored: int}
     */
    public function refreshLocalData(): array
    {
        $this->benchmarkSync->sync();

        $symbols = collect($this->scanner->heldSymbols())
            ->merge(CandidateBrief::query()->where('is_active', true)->pluck('symbol'))
            ->map(fn ($s) => strtoupper((string) $s))
            ->unique()
            ->values();

        $companies = Company::query()
            ->where('market', 'IN')
            ->whereIn('symbol', $symbols)
            ->get();

        $pricesUpdated = 0;

        $barsByCompany = $this->yahoo->syncPriceHistoryBatch($companies, 2);
        $benchmarkPrices = $this->benchmarkSync->series();

        foreach ($companies as $company) {
            if (($barsByCompany[$company->id] ?? 0) > 0) {
                $this->calculator->recomputeFromStoredPrices($company, $benchmarkPrices);
                $pricesUpdated++;
            }
        }

        // Sync live NSE upcoming board meetings / earnings calendar + candidate dates
        $eventsSynced = $this->eventCalendar->syncUpcoming();

        // Sync fresh 7-day news for candidate + probation stocks (pooled so UI button stays fast)
        $newsTargets = CandidateBrief::query()->where('is_active', true)->pluck('symbol')
            ->merge($this->probationSymbols())
            ->map(fn ($s) => strtoupper((string) $s))
            ->unique()
            ->take(12);

        $newsCompanies = Company::query()->where('market', 'IN')->whereIn('symbol', $newsTargets)->get();
        $newsStored = $this->newsClient->syncForCompanies($newsCompanies, 7, 4);

        $this->invalidateCache();

        return [
            'prices_updated' => $pricesUpdated,
            'events_synced' => $eventsSynced,
            'news_stored' => $newsStored,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function probationSymbols(): array
    {
        if (! config('market_screenr.family.enabled')) {
            return [];
        }

        try {
            if (! Schema::connection('family')->hasTable('family_rules')) {
                return [];
            }

            return FamilyRule::query()
                ->where('rule_type', 'probation')
                ->where('is_active', true)
                ->pluck('target')
                ->map(fn ($s) => strtoupper((string) $s))
                ->unique()
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }
}
