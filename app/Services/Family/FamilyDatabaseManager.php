<?php

namespace App\Services\Family;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

class FamilyDatabaseManager
{
    public function ensureReady(): void
    {
        $dbPath = (string) config('database.connections.family.database');

        if ($dbPath !== ':memory:' && $dbPath !== '') {
            $dir = dirname($dbPath);
            if (! File::isDirectory($dir)) {
                File::makeDirectory($dir, 0755, true);
            }

            if (! File::exists($dbPath)) {
                File::put($dbPath, '');
            }
        }

        if (! Schema::connection('family')->hasTable('family_members')) {
            $this->migrate();
        }
    }

    public function migrate(): void
    {
        $dbPath = (string) config('database.connections.family.database');
        if ($dbPath !== ':memory:' && $dbPath !== '') {
            $dir = dirname($dbPath);
            if (! File::isDirectory($dir)) {
                File::makeDirectory($dir, 0755, true);
            }
            if (! File::exists($dbPath)) {
                File::put($dbPath, '');
            }
        }

        Artisan::call('migrate', [
            '--database' => 'family',
            '--path' => 'database/migrations/family',
            '--force' => true,
        ]);
    }

    public function privateDirectory(): string
    {
        return (string) config('market_screenr.family.data_dir', storage_path('app/private/family'));
    }

    public function privateHoldingsPath(): string
    {
        return rtrim($this->privateDirectory(), '/').'/family_holdings.json';
    }

    public function privateRulesPath(): string
    {
        return rtrim($this->privateDirectory(), '/').'/family_rules.json';
    }

    public function demoHoldingsPath(): string
    {
        return database_path('fixtures/family_demo_holdings.json');
    }

    public function demoRulesPath(): string
    {
        return database_path('fixtures/family_demo_rules.json');
    }

    public function hasPrivateHoldingsFile(): bool
    {
        return File::exists($this->privateHoldingsPath());
    }

    public function isUsingDemoData(): bool
    {
        if (config('market_screenr.family.demo_mode')) {
            return true;
        }

        if (! Schema::connection('family')->hasTable('family_members')) {
            return ! $this->hasPrivateHoldingsFile();
        }

        $hasAny = DB::connection('family')->table('family_members')->exists();
        if (! $hasAny) {
            return ! $this->hasPrivateHoldingsFile();
        }

        return (bool) DB::connection('family')->table('family_members')->where('is_demo', true)->exists()
            && ! DB::connection('family')->table('family_members')->where('is_demo', false)->exists();
    }
}
