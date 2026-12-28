<?php

namespace App\Services\MarketData;

use App\Models\Company;
use App\Models\CompanyIntel;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CorporateCatalystClient
{
    public function __construct(
        private NseClient $nse,
    ) {}

    /**
     * Sync free BSE (primary when bse_code present) + NSE (fallback) corporate filings into company_intels.
     */
    public function syncForCompany(Company $company, int $days = 30): int
    {
        if ($company->market !== 'IN') {
            return 0;
        }

        $items = [];

        if (filled($company->bse_code)) {
            $items = $this->fetchBseAnnouncements((string) $company->bse_code, $days);
        }

        if (empty($items)) {
            $items = $this->fetchNseAnnouncements($company->symbol, $days);
        }

        $stored = 0;
        foreach ($items as $item) {
            $title = trim((string) ($item['title'] ?? ''));
            if ($title === '') {
                continue;
            }

            $publishedAt = $item['published_at'] ?? today()->toDateString();
            $classification = $this->classify($title.' '.($item['raw_content'] ?? ''));

            $exists = CompanyIntel::query()
                ->where('company_id', $company->id)
                ->where('intel_type', 'announcement')
                ->whereDate('published_at', $publishedAt)
                ->where('title', mb_substr($title, 0, 250))
                ->exists();

            if ($exists) {
                continue;
            }

            CompanyIntel::query()->create([
                'company_id' => $company->id,
                'intel_type' => 'announcement',
                'published_at' => $publishedAt,
                'title' => mb_substr($title, 0, 250),
                'raw_content' => $item['raw_content'] ?? null,
                'sentiment' => $classification['sentiment'],
                'metadata' => [
                    'category' => $classification['category'],
                    'exchange' => $item['exchange'] ?? 'BSE',
                    'pdf_url' => $item['pdf_url'] ?? null,
                    'external_id' => $item['external_id'] ?? null,
                ],
            ]);
            $stored++;
        }

        return $stored;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fetchBseAnnouncements(string $bseCode, int $days = 30): array
    {
        try {
            $response = Http::withHeaders([
                'User-Agent' => config('market_screenr.nse.user_agent'),
                'Accept' => 'application/json',
                'Referer' => 'https://www.bseindia.com/',
                'Origin' => 'https://www.bseindia.com',
            ])
                ->connectTimeout(config('market_screenr.http.connect_timeout'))
                ->timeout(config('market_screenr.http.timeout'))
                ->get(config('market_screenr.catalysts.bse_url'), [
                    'pageno' => 1,
                    'strCat' => -1,
                    'strPrevDate' => now()->subDays($days)->format('Ymd'),
                    'strScrip' => $bseCode,
                    'strSearch' => 'P',
                    'strToDate' => now()->format('Ymd'),
                    'strType' => 'C',
                ]);

            if ($response->failed()) {
                Log::info('BSE announcements failed', ['bse_code' => $bseCode, 'status' => $response->status()]);

                return [];
            }

            $rows = $response->json('Table', []);
            if (! is_array($rows)) {
                return [];
            }

            $out = [];
            foreach (array_slice($rows, 0, 15) as $row) {
                $headline = trim((string) ($row['NEWSSUB'] ?? $row['HEADLINE'] ?? ''));
                if ($headline === '') {
                    continue;
                }

                $attachment = $row['ATTACHMENTNAME'] ?? null;
                $pdfUrl = $attachment
                    ? 'https://www.bseindia.com/xml-data/corpfiling/AttachLive/'.ltrim((string) $attachment, '/')
                    : null;

                $rawDate = $row['NEWS_DT'] ?? $row['DT_TM'] ?? null;
                $date = today()->toDateString();
                if ($rawDate) {
                    try {
                        $date = Carbon::parse((string) $rawDate)->toDateString();
                    } catch (\Throwable) {
                    }
                }

                $out[] = [
                    'title' => $headline,
                    'raw_content' => trim((string) ($row['MORE'] ?? $row['HEADLINE'] ?? '')),
                    'published_at' => $date,
                    'exchange' => 'BSE',
                    'pdf_url' => $pdfUrl,
                    'external_id' => isset($row['NEWSID']) ? (string) $row['NEWSID'] : null,
                ];
            }

            return $out;
        } catch (\Throwable $e) {
            Log::info('BSE announcements exception', ['bse_code' => $bseCode, 'error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fetchNseAnnouncements(string $symbol, int $days = 30): array
    {
        $rows = $this->nse->fetchCorporateAnnouncements($symbol, $days);
        $out = [];

        foreach (array_slice($rows, 0, 15) as $row) {
            $title = trim((string) ($row['desc'] ?? $row['subject'] ?? ''));
            if ($title === '') {
                continue;
            }

            $rawDate = $row['an_dt'] ?? $row['sort_date'] ?? null;
            $date = today()->toDateString();
            if ($rawDate) {
                try {
                    $date = Carbon::parse((string) $rawDate)->toDateString();
                } catch (\Throwable) {
                }
            }

            $out[] = [
                'title' => $title,
                'raw_content' => trim((string) ($row['attchmntText'] ?? '')),
                'published_at' => $date,
                'exchange' => 'NSE',
                'pdf_url' => $row['attchmntFile'] ?? null,
                'external_id' => isset($row['seq_id']) ? (string) $row['seq_id'] : null,
            ];
        }

        return $out;
    }

    /**
     * Deterministic keyword classification for Indian corporate announcements.
     *
     * @return array{category: string, sentiment: string}
     */
    public function classify(string $text): array
    {
        $lower = strtolower($text);

        return match (true) {
            str_contains($lower, 'trading window') || str_contains($lower, 'loss of share') || str_contains($lower, 'duplicate share') || str_contains($lower, 'newspaper') || str_contains($lower, 'demateriali') || str_contains($lower, 'regulation 74') => ['category' => 'compliance_noise', 'sentiment' => 'neutral'],
            str_contains($lower, 'pledge') || str_contains($lower, 'resignation') || str_contains($lower, 'penalty') || str_contains($lower, 'show cause') || str_contains($lower, 'litigation') || str_contains($lower, 'sebi') || str_contains($lower, 'insolvency') || str_contains($lower, 'action(s) initiated') => ['category' => 'legal_regulatory', 'sentiment' => 'negative'],
            str_contains($lower, 'order') || str_contains($lower, 'contract') || str_contains($lower, 'loa') || str_contains($lower, 'awarded') || str_contains($lower, 'bagged') => ['category' => 'order_win', 'sentiment' => 'positive'],
            str_contains($lower, 'capex') || str_contains($lower, 'expansion') || str_contains($lower, 'commissioning') || str_contains($lower, 'new plant') || str_contains($lower, 'capacity') => ['category' => 'capex_expansion', 'sentiment' => 'positive'],
            str_contains($lower, 'financial result') || str_contains($lower, 'quarterly') || str_contains($lower, 'outcome of board meeting') => ['category' => 'results', 'sentiment' => 'neutral'],
            str_contains($lower, 'concall') || str_contains($lower, 'earnings call') || str_contains($lower, 'investor presentation') || str_contains($lower, 'analyst') || str_contains($lower, 'transcript') => ['category' => 'concall_ppt', 'sentiment' => 'neutral'],
            str_contains($lower, 'acquisition') || str_contains($lower, 'merger') || str_contains($lower, 'stake') || str_contains($lower, 'private equity') || str_contains($lower, 'buyback') => ['category' => 'mna_pe', 'sentiment' => 'positive'],
            default => ['category' => 'routine', 'sentiment' => 'neutral'],
        };
    }
}
