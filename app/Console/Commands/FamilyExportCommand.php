<?php

namespace App\Console\Commands;

use App\Services\Family\FamilyImportService;
use Illuminate\Console\Command;

class FamilyExportCommand extends Command
{
    protected $signature = 'family:export {--file= : Optional destination JSON path (defaults to private storage)}';

    protected $description = 'Export private family office holdings database back to JSON snapshot';

    public function handle(FamilyImportService $importer): int
    {
        $path = $importer->exportHoldings($this->option('file') ? (string) $this->option('file') : null);
        $this->info("Exported family holdings snapshot to {$path}");

        return self::SUCCESS;
    }
}
