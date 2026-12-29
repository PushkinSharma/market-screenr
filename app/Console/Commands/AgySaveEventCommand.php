<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\CorporateEvent;
use App\Support\SqliteDateUpsert;
use Carbon\Carbon;
use Illuminate\Console\Command;

class AgySaveEventCommand extends Command
{
    protected $signature = 'agy:save-event
        {symbol : NSE stock symbol}
        {--date= : Event date (YYYY-MM-DD)}
        {--title= : Short plain-English headline}
        {--type=earnings : earnings | board_meeting | dividend | capex | review | custom}
        {--watch= : Plain-English note on what to look for}
        {--source=antigravity : Source tag}';

    protected $description = 'Save an upcoming earnings date, probation checkpoint, or corporate catalyst into /alerts';

    public function handle(): int
    {
        $sym = strtoupper(trim((string) $this->argument('symbol')));
        $rawDate = trim((string) $this->option('date'));
        $title = trim((string) $this->option('title'));

        if ($sym === '' || $rawDate === '' || $title === '') {
            $this->error('Required: SYMBOL, --date=YYYY-MM-DD, and --title="..."');

            return self::FAILURE;
        }

        try {
            $date = Carbon::parse($rawDate)->toDateString();
        } catch (\Throwable) {
            $this->error("Invalid date: {$rawDate}");

            return self::FAILURE;
        }

        $type = in_array($this->option('type'), ['earnings', 'board_meeting', 'dividend', 'capex', 'review', 'custom'], true)
            ? (string) $this->option('type')
            : 'earnings';

        $company = Company::query()->where('market', 'IN')->where('symbol', $sym)->first();

        SqliteDateUpsert::updateOrCreate(
            CorporateEvent::class,
            [
                'symbol' => $sym,
                'event_type' => $type,
                'event_date' => $date,
            ],
            [
                'company_id' => $company?->id,
                'title' => mb_substr($title, 0, 250),
                'what_to_watch' => trim((string) $this->option('watch')) ?: null,
                'source' => (string) $this->option('source'),
            ],
            'event_date',
        );

        $this->info("Saved {$type} event for {$sym} on {$date}: {$title}");

        return self::SUCCESS;
    }
}
