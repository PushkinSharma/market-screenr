<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\CompanyIntel;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class AgySaveMemoCommand extends Command
{
    protected $signature = 'agy:save-memo
        {symbol : NSE stock symbol}
        {--file= : Path to Markdown memo file (reads stdin if omitted)}
        {--title= : Custom memo title}
        {--sentiment=neutral : positive | neutral | negative}
        {--model=antigravity-research : Authoring model label}';

    protected $description = 'Persist an Antigravity-authored institutional research memo directly into company_intels for dashboard display';

    public function handle(): int
    {
        $symbol = strtoupper(trim((string) $this->argument('symbol')));
        $company = Company::query()->where('market', 'IN')->where('symbol', $symbol)->first();

        if (! $company) {
            $this->error("Company {$symbol} not found in database.");

            return self::FAILURE;
        }

        $file = $this->option('file');
        $markdown = $file
            ? (File::exists((string) $file) ? trim((string) File::get((string) $file)) : '')
            : trim((string) stream_get_contents(STDIN));

        if ($markdown === '') {
            $this->error('Memo content is empty. Pass --file=/path/to/memo.md or pipe Markdown via stdin.');

            return self::FAILURE;
        }

        $sentiment = in_array($this->option('sentiment'), ['positive', 'neutral', 'negative'], true)
            ? (string) $this->option('sentiment')
            : 'neutral';

        $intel = CompanyIntel::query()->create([
            'company_id' => $company->id,
            'intel_type' => 'forensic_memo',
            'published_at' => today()->toDateString(),
            'title' => (string) ($this->option('title') ?: "{$symbol} Antigravity Deep-Dive Memo (".today()->format('M j, Y').')'),
            'ai_summary' => $markdown,
            'sentiment' => $sentiment,
            'metadata' => [
                'model' => (string) $this->option('model'),
                'grounded' => true,
                'truncated' => false,
                'author' => 'antigravity',
            ],
        ]);

        $this->info("Saved memo #{$intel->id} for {$symbol}. Open ".route('company', $company).' to read it in the UI.');

        return self::SUCCESS;
    }
}
