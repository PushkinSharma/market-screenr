<?php

namespace App\Services\MarketData;

use App\Models\Company;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

class ScreenerIngestService
{
    /**
     * Fetch fundamentals from Python sidecar (screener.in scraper).
     *
     * @return array<string, mixed>
     */
    public function fetchCompanyData(Company $company): array
    {
        if (! config('market_screenr.screener_ingest.enabled')) {
            return [];
        }

        $python = config('market_screenr.screener_ingest.python_path');
        $script = config('market_screenr.screener_ingest.script_path');

        if (! file_exists($script)) {
            Log::warning('Screener ingest script missing', ['path' => $script]);

            return [];
        }

        $command = [
            $python,
            $script,
            '--symbol',
            $company->symbol,
            '--format',
            'json',
        ];

        $cacheDir = config('market_screenr.screener_ingest.cache_dir');
        if (is_string($cacheDir) && $cacheDir !== '') {
            $command[] = '--cache-dir';
            $command[] = $cacheDir;
            $command[] = '--max-age-hours';
            $command[] = (string) config('market_screenr.screener_ingest.cache_max_age_hours', 12);
        }

        $result = Process::timeout(config('market_screenr.screener_ingest.timeout'))->run($command);

        if ($result->failed()) {
            Log::warning('Screener ingest failed', [
                'symbol' => $company->symbol,
                'error' => $result->errorOutput(),
            ]);

            return [];
        }

        $data = json_decode($result->output(), true);

        return is_array($data) ? $data : [];
    }

    /**
     * Fetch fundamentals for multiple symbols in a single Python process with shared HTML cache.
     *
     * @param  array<int, string>  $symbols
     * @return array<string, array<string, mixed>> Keyed by uppercase symbol
     */
    public function fetchBatch(array $symbols): array
    {
        if (! config('market_screenr.screener_ingest.enabled') || empty($symbols)) {
            return [];
        }

        $python = config('market_screenr.screener_ingest.python_path');
        $script = config('market_screenr.screener_ingest.script_path');

        if (! file_exists($script)) {
            Log::warning('Screener ingest script missing', ['path' => $script]);

            return [];
        }

        $clean = array_values(array_unique(array_map(fn ($s) => strtoupper(trim((string) $s)), $symbols)));
        $command = array_merge([$python, $script, '--symbol'], $clean, ['--format', 'json']);

        $cacheDir = config('market_screenr.screener_ingest.cache_dir');
        if (is_string($cacheDir) && $cacheDir !== '') {
            $command[] = '--cache-dir';
            $command[] = $cacheDir;
            $command[] = '--max-age-hours';
            $command[] = (string) config('market_screenr.screener_ingest.cache_max_age_hours', 12);
        }

        $timeout = max(30, (int) config('market_screenr.screener_ingest.timeout', 15) * count($clean));
        $result = Process::timeout($timeout)->run($command);

        $decoded = json_decode($result->output(), true);
        if (! is_array($decoded)) {
            return [];
        }

        $rows = count($clean) === 1 ? [$decoded] : $decoded;
        $bySymbol = [];
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['symbol']) && ! isset($row['error'])) {
                $bySymbol[strtoupper((string) $row['symbol'])] = $row;
            }
        }

        return $bySymbol;
    }
}
