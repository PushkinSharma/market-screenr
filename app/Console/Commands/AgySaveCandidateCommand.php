<?php

namespace App\Console\Commands;

use App\Models\CandidateBrief;
use App\Models\Company;
use App\Models\CorporateEvent;
use App\Support\SqliteDateUpsert;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class AgySaveCandidateCommand extends Command
{
    protected $signature = 'agy:save-candidate
        {symbol? : NSE symbol (optional if --json-file contains an array of candidates)}
        {--json-file= : Path to JSON file (single object or array of candidate objects)}
        {--verdict=watch : enter | buy_on_dip | watch | avoid}
        {--conviction=medium : high | medium | low}
        {--opinion= : 1-line bottom-line plain-English opinion}
        {--business= : Plain-English explanation of what the business does & how it earns money}
        {--why-now= : Concrete 2026-2027 catalyst}
        {--risk= : Honest plain-English key risk}
        {--sector-story= : 1-line sector context}
        {--buy-low= : Lower bound of ideal buy zone (INR)}
        {--buy-high= : Upper bound of ideal buy zone (INR)}
        {--stop= : Exit / stop-loss price (INR)}
        {--target= : Optional target price (INR)}
        {--alloc-pct= : Suggested allocation % of tactical budget}
        {--amount= : Explicit rupee investment override}
        {--horizon= : Suggested holding horizon}
        {--event-date= : Next upcoming event/earnings date (YYYY-MM-DD)}
        {--event-label= : Label for next event (e.g. Q3 FY27 Results)}';

    protected $description = 'Save plain-English Antigravity candidate research cards directly into /candidates and sync upcoming events to /alerts';

    public function handle(): int
    {
        $items = [];

        if ($jsonFile = $this->option('json-file')) {
            if (! File::exists((string) $jsonFile)) {
                $this->error("JSON file not found: {$jsonFile}");

                return self::FAILURE;
            }

            $decoded = json_decode((string) File::get((string) $jsonFile), true);
            if (! is_array($decoded)) {
                $this->error('Invalid JSON payload.');

                return self::FAILURE;
            }

            // Support either a list of candidates or a single candidate object
            $items = array_is_list($decoded) ? $decoded : [$decoded];
        } else {
            $sym = strtoupper(trim((string) $this->argument('symbol')));
            if ($sym === '') {
                $this->error('Provide a SYMBOL argument or --json-file=path.json.');

                return self::FAILURE;
            }

            $items[] = [
                'symbol' => $sym,
                'verdict' => $this->option('verdict'),
                'conviction' => $this->option('conviction'),
                'opinion_summary' => $this->option('opinion'),
                'business_summary' => $this->option('business'),
                'why_now' => $this->option('why-now'),
                'key_risk' => $this->option('risk'),
                'sector_story' => $this->option('sector-story'),
                'buy_zone_low' => $this->option('buy-low'),
                'buy_zone_high' => $this->option('buy-high'),
                'stop_loss' => $this->option('stop'),
                'target_price' => $this->option('target'),
                'suggested_allocation_pct' => $this->option('alloc-pct'),
                'suggested_amount_inr' => $this->option('amount'),
                'horizon' => $this->option('horizon'),
                'next_event_date' => $this->option('event-date'),
                'next_event_label' => $this->option('event-label'),
            ];
        }

        $saved = 0;

        foreach ($items as $item) {
            $sym = strtoupper(trim((string) ($item['symbol'] ?? $this->argument('symbol') ?? '')));
            if ($sym === '') {
                continue;
            }

            $company = Company::query()
                ->where('market', 'IN')
                ->where('symbol', $sym)
                ->first();

            if (! $company) {
                $company = Company::query()->create([
                    'symbol' => $sym,
                    'exchange' => 'NSE',
                    'market' => 'IN',
                    'name' => (string) ($item['name'] ?? $sym),
                    'sector' => $item['sector'] ?? null,
                    'yahoo_symbol' => "{$sym}.NS",
                    'is_active' => true,
                ]);
            } elseif (! empty($item['name']) && strtoupper((string) $company->name) === $sym) {
                $company->update(['name' => (string) $item['name']]);
            }

            $verdict = in_array($item['verdict'] ?? 'watch', ['enter', 'buy_on_dip', 'watch', 'avoid'], true)
                ? (string) $item['verdict']
                : 'watch';

            $conviction = in_array($item['conviction'] ?? 'medium', ['high', 'medium', 'low'], true)
                ? (string) $item['conviction']
                : 'medium';

            $eventDate = null;
            if (! empty($item['next_event_date'])) {
                try {
                    $eventDate = Carbon::parse((string) $item['next_event_date'])->toDateString();
                } catch (\Throwable) {
                }
            }

            $brief = CandidateBrief::query()->updateOrCreate(
                ['symbol' => $sym],
                [
                    'company_id' => $company->id,
                    'verdict' => $verdict,
                    'conviction' => $conviction,
                    'opinion_summary' => mb_substr(trim((string) ($item['opinion_summary'] ?? 'Pending plain-English opinion.')), 0, 395),
                    'business_summary' => trim((string) ($item['business_summary'] ?? 'Pending business summary.')),
                    'why_now' => trim((string) ($item['why_now'] ?? 'Pending catalyst notes.')),
                    'key_risk' => trim((string) ($item['key_risk'] ?? 'Pending risk review.')),
                    'sector_story' => isset($item['sector_story']) && $item['sector_story'] !== '' ? mb_substr(trim((string) $item['sector_story']), 0, 295) : null,
                    'buy_zone_low' => is_numeric($item['buy_zone_low'] ?? null) ? (float) $item['buy_zone_low'] : null,
                    'buy_zone_high' => is_numeric($item['buy_zone_high'] ?? null) ? (float) $item['buy_zone_high'] : null,
                    'stop_loss' => is_numeric($item['stop_loss'] ?? null) ? (float) $item['stop_loss'] : null,
                    'target_price' => is_numeric($item['target_price'] ?? null) ? (float) $item['target_price'] : null,
                    'suggested_allocation_pct' => is_numeric($item['suggested_allocation_pct'] ?? null) ? (float) $item['suggested_allocation_pct'] : null,
                    'suggested_amount_inr' => is_numeric($item['suggested_amount_inr'] ?? null) ? (float) $item['suggested_amount_inr'] : null,
                    'horizon' => isset($item['horizon']) && $item['horizon'] !== '' ? mb_substr((string) $item['horizon'], 0, 78) : null,
                    'next_event_date' => $eventDate,
                    'next_event_label' => isset($item['next_event_label']) && $item['next_event_label'] !== '' ? mb_substr((string) $item['next_event_label'], 0, 155) : null,
                    'authored_by' => (string) ($item['authored_by'] ?? 'antigravity'),
                    'reviewed_at' => now(),
                    'is_active' => true,
                ],
            );

            if ($eventDate !== null && $eventDate >= today()->subDay()->toDateString()) {
                $label = (string) ($brief->next_event_label ?: 'Upcoming Results / Catalyst');
                SqliteDateUpsert::updateOrCreate(
                    CorporateEvent::class,
                    [
                        'symbol' => $sym,
                        'event_type' => str_contains(strtolower($label), 'result') || str_contains(strtolower($label), 'earning') ? 'earnings' : 'capex',
                        'event_date' => $eventDate,
                    ],
                    [
                        'company_id' => $company->id,
                        'title' => mb_substr($label, 0, 250),
                        'what_to_watch' => (string) ($item['event_watch'] ?? mb_substr($brief->why_now, 0, 220)),
                        'source' => 'antigravity',
                    ],
                    'event_date',
                );
            }

            $this->info("Saved candidate card for {$sym} [{$brief->verdictLabel()}]");
            $saved++;
        }

        $this->line("Total candidate cards saved: {$saved}. Open /candidates to review.");

        return self::SUCCESS;
    }
}
