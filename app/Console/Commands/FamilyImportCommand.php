<?php

namespace App\Console\Commands;

use App\Services\Family\FamilyDatabaseManager;
use App\Services\Family\FamilyImportService;
use Illuminate\Console\Command;

class FamilyImportCommand extends Command
{
    protected $signature = 'family:import
        {--file= : Path to family_holdings.json (defaults to private storage or demo fixture)}
        {--rules= : Optional path to family_rules.json}
        {--demo : Import the public generic demo fixture instead of private data}
        {--seed-alpha-cohort : Seed recent GARP/satellite picks into the 2027 Alpha Lab ledger}';

    protected $description = 'Import 3-PAN family holdings & rules JSON into gitignored private storage';

    public function handle(FamilyDatabaseManager $db, FamilyImportService $importer): int
    {
        $isDemo = (bool) $this->option('demo');
        $file = $this->option('file')
            ?: ($isDemo ? $db->demoHoldingsPath() : ($db->hasPrivateHoldingsFile() ? $db->privateHoldingsPath() : $db->demoHoldingsPath()));
        $rules = $this->option('rules') ?: ($isDemo ? $db->demoRulesPath() : null);

        $stats = $importer->import(
            holdingsPath: (string) $file,
            rulesPath: $rules ? (string) $rules : null,
            copyToPrivate: ! $isDemo,
            seedAlphaCohort: (bool) $this->option('seed-alpha-cohort'),
        );

        $mode = $stats['is_demo'] ? 'DEMO' : 'PRIVATE (gitignored)';
        $this->info("Imported Family Office data [{$mode}] from {$file}");
        $this->table(
            ['Entity', 'Count'],
            [
                ['Members', $stats['members']],
                ['Direct Holdings', $stats['holdings']],
                ['Mutual Funds', $stats['mutual_funds']],
                ['Rules & Guardrails', $stats['rules']],
                ['Auto-derived Tranches', $stats['tranches']],
                ['New Companies Added to Screener', $stats['companies_ensured']],
            ],
        );

        return self::SUCCESS;
    }
}
