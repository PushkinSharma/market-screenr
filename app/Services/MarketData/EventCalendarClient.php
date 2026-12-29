<?php

namespace App\Services\MarketData;

use App\Models\CandidateBrief;
use App\Models\Company;
use App\Models\CorporateEvent;
use App\Support\SqliteDateUpsert;
use Carbon\Carbon;

/**
 * Syncs upcoming board meetings, quarterly earnings, and corporate actions from
 * free NSE event-calendar JSON and shortlisted candidate catalysts into `corporate_events`.
 */
class EventCalendarClient
{
    public function __construct(
        private NseClient $nse,
    ) {}

    /**
     * Sync upcoming NSE events matching any tracked company in `companies` (plus candidate next events).
     *
     * @param  array<int, string>|null  $onlySymbols  Optional uppercase symbol allowlist
     */
    public function syncUpcoming(?array $onlySymbols = null): int
    {
        $stored = 0;

        $companies = Company::query()
            ->where('market', 'IN')
            ->where('is_active', true)
            ->get(['id', 'symbol'])
            ->keyBy(fn (Company $c) => strtoupper($c->symbol));

        $allow = $onlySymbols !== null
            ? array_flip(array_map('strtoupper', $onlySymbols))
            : null;

        // 1. Live free NSE Event Calendar (upcoming Financial Results / Board Meetings / Dividends)
        $rows = $this->nse->fetchEventCalendar();
        foreach ($rows as $row) {
            $sym = strtoupper(trim((string) ($row['symbol'] ?? '')));
            if ($sym === '' || ! $companies->has($sym)) {
                continue;
            }
            if ($allow !== null && ! isset($allow[$sym])) {
                continue;
            }

            $rawDate = trim((string) ($row['date'] ?? ''));
            if ($rawDate === '') {
                continue;
            }

            try {
                $eventDate = Carbon::parse($rawDate)->toDateString();
            } catch (\Throwable) {
                continue;
            }

            // Skip stale historical events older than yesterday
            if ($eventDate < today()->subDay()->toDateString()) {
                continue;
            }

            $purpose = trim((string) ($row['purpose'] ?? 'Board Meeting'));
            $desc = trim((string) ($row['bm_desc'] ?? ''));
            $eventType = $this->classifyType($purpose.' '.$desc);

            $title = $desc !== '' && mb_strlen($desc) <= 180
                ? $desc
                : ($purpose !== '' ? $purpose : 'Upcoming corporate event');

            $existing = CorporateEvent::query()
                ->where('symbol', $sym)
                ->where('event_type', $eventType)
                ->whereDate('event_date', $eventDate)
                ->first();

            if ($existing && in_array($existing->source, ['antigravity', 'manual'], true)) {
                $stored++;

                continue;
            }

            SqliteDateUpsert::updateOrCreate(
                CorporateEvent::class,
                [
                    'symbol' => $sym,
                    'event_type' => $eventType,
                    'event_date' => $eventDate,
                ],
                [
                    'company_id' => $companies->get($sym)?->id,
                    'title' => mb_substr($title, 0, 250),
                    'what_to_watch' => $this->defaultWatchNote($eventType, $purpose),
                    'source' => 'nse_calendar',
                    'metadata' => [
                        'purpose' => $purpose,
                        'company' => $row['company'] ?? null,
                    ],
                ],
                'event_date',
            );
            $stored++;
        }

        // 2. Mirror candidate brief upcoming catalyst dates into corporate_events
        $briefs = CandidateBrief::query()
            ->where('is_active', true)
            ->whereNotNull('next_event_date')
            ->get();

        foreach ($briefs as $brief) {
            if ($brief->next_event_date === null || $brief->next_event_date->lt(today()->subDay())) {
                continue;
            }

            $label = $brief->next_event_label ?: 'Scheduled catalyst / earnings check';
            $eventType = $this->classifyType($label);
            $briefDate = $brief->next_event_date->toDateString();

            $existing = CorporateEvent::query()
                ->where('symbol', strtoupper($brief->symbol))
                ->where('event_type', $eventType)
                ->whereDate('event_date', $briefDate)
                ->first();

            if ($existing && in_array($existing->source, ['antigravity', 'manual'], true)) {
                $stored++;

                continue;
            }

            SqliteDateUpsert::updateOrCreate(
                CorporateEvent::class,
                [
                    'symbol' => strtoupper($brief->symbol),
                    'event_type' => $eventType,
                    'event_date' => $briefDate,
                ],
                [
                    'company_id' => $brief->company_id,
                    'title' => mb_substr($label, 0, 250),
                    'what_to_watch' => $brief->why_now ? mb_substr($brief->why_now, 0, 220) : null,
                    'source' => 'candidate_brief',
                ],
                'event_date',
            );
            $stored++;
        }

        return $stored;
    }

    private function classifyType(string $text): string
    {
        $lower = strtolower($text);

        return match (true) {
            str_contains($lower, 'financial result') || str_contains($lower, 'quarterly') || str_contains($lower, 'earnings') || str_contains($lower, 'q1') || str_contains($lower, 'q2') || str_contains($lower, 'q3') || str_contains($lower, 'q4') => 'earnings',
            str_contains($lower, 'dividend') || str_contains($lower, 'bonus') || str_contains($lower, 'split') || str_contains($lower, 'buyback') => 'dividend',
            str_contains($lower, 'fund') || str_contains($lower, 'capex') || str_contains($lower, 'plant') || str_contains($lower, 'order') => 'capex',
            str_contains($lower, 'probation') || str_contains($lower, 'review') => 'review',
            default => 'board_meeting',
        };
    }

    private function defaultWatchNote(string $eventType, string $purpose): string
    {
        return match ($eventType) {
            'earnings' => 'Check revenue growth, operating margin direction, and management guidance for the next 2 quarters.',
            'dividend' => 'Check record date and payout terms.',
            'capex' => 'Check capital allocation terms and dilution impact.',
            default => $purpose !== '' ? "Board agenda: {$purpose}" : 'Check exchange filing once board meeting concludes.',
        };
    }
}
