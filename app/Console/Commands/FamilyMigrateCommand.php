<?php

namespace App\Console\Commands;

use App\Services\Family\FamilyDatabaseManager;
use Illuminate\Console\Command;

class FamilyMigrateCommand extends Command
{
    protected $signature = 'family:migrate';

    protected $description = 'Run migrations for the isolated private family office SQLite database';

    public function handle(FamilyDatabaseManager $db): int
    {
        $db->migrate();
        $this->info('Family office private database migrated: '.config('database.connections.family.database'));

        return self::SUCCESS;
    }
}
