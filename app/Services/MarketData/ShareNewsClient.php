<?php

namespace App\Services\MarketData;

use App\Models\Company;
use App\Models\CompanyIntel;
use Carbon\Carbon;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Free, zero-API-key share news fetcher using Google News India RSS.
 * Stores deduplicated stock headlines into company_intels (intel_type = 'news').
 */
class ShareNewsClient
{
    public function syncForCompany(Company $company, int $days = 14, int $maxItems = 6): int
    {
        $items = $this->fetchGoogleNewsRss($company, $days, $maxItems);

        return $this->storeItems($company, $items);
    }

    /**
     * Concurrently fetch Google News RSS for multiple companies via Http::pool().
     *
     * @param  Collection<int, Company>  $companies
     */
    public function syncForCompanies(Collection $companies, int $days = 14, int $maxItems = 6, int $concurrency = 6): int
    {
        if ($companies->isEmpty()) {
            return 0;
        }

        $userAgent = config('market_screenr.nse.user_agent');
        $connectTimeout = config('market_screenr.http.connect_timeout', 3);
        $timeout = config('market_screenr.http.timeout', 8);
        $stored = 0;

        foreach ($companies->chunk(max(1, $concurrency)) as $chunk) {
            $responses = Http::pool(function (Pool $pool) use ($chunk, $days, $userAgent, $connectTimeout, $timeout) {
                foreach ($chunk as $company) {
                    $pool->as((string) $company->id)
                        ->withHeaders([
                            'User-Agent' => $userAgent,
                            'Accept' => 'application/rss+xml, application/xml, text/xml',
                        ])
                        ->connectTimeout($connectTimeout)
                        ->timeout($timeout)
                        ->get($this->buildRssUrl($company, $days));
                }
            });

            foreach ($chunk as $company) {
                $resp = $responses[(string) $company->id] ?? null;
                if (! $resp instanceof Response || $resp->failed()) {
                    continue;
                }

                $items = $this->parseRssXml($resp->body(), $maxItems);
                $stored += $this->storeItems($company, $items);
            }
        }

        return $stored;
    }

    /**
     * @param  array<int, array{title: string, published_at: string, source: string, url: ?string}>  $items
     */
    private function storeItems(Company $company, array $items): int
    {
        if (empty($items)) {
            return 0;
        }

        $candidates = [];
        foreach ($items as $item) {
            $title = trim((string) ($item['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $truncated = mb_substr($title, 0, 250);
            $candidates[$truncated] = $item;
        }

        if (empty($candidates)) {
            return 0;
        }

        $existingTitles = CompanyIntel::query()
            ->where('company_id', $company->id)
            ->where('intel_type', 'news')
            ->whereIn('title', array_keys($candidates))
            ->pluck('title')
            ->flip()
            ->all();

        $stored = 0;
        foreach ($candidates as $truncatedTitle => $item) {
            if (isset($existingTitles[$truncatedTitle])) {
                continue;
            }

            $classified = $this->classifyHeadline($truncatedTitle);

            CompanyIntel::query()->create([
                'company_id' => $company->id,
                'intel_type' => 'news',
                'published_at' => $item['published_at'] ?? today()->toDateString(),
                'title' => $truncatedTitle,
                'sentiment' => $classified['sentiment'],
                'metadata' => [
                    'category' => $classified['category'],
                    'source' => $item['source'] ?? 'News',
                    'url' => $item['url'] ?? null,
                ],
            ]);
            $stored++;
        }

        return $stored;
    }

    private function buildRssUrl(Company $company, int $days): string
    {
        // Use full company name when available (prevents short ticker collisions like CAMS/BSE/IDEA)
        $hasProperName = $company->name && strtoupper(trim($company->name)) !== strtoupper(trim($company->symbol));
        $term = $hasProperName
            ? "\"{$company->name}\""
            : "\"{$company->symbol}\" India stock";

        $query = "({$term}) (earnings OR results OR order OR contract OR expansion OR capex OR guidance OR brokerage OR profit OR acquisition) -\"share price\" -\"stock price\" -\"market cap\" -\"option chain\" -\"seasonal returns\" when:{$days}d";

        return 'https://news.google.com/rss/search?'.http_build_query([
            'q' => $query,
            'hl' => 'en-IN',
            'gl' => 'IN',
            'ceid' => 'IN:en',
        ]);
    }

    /**
     * @return array<int, array{title: string, published_at: string, source: string, url: ?string}>
     */
    public function fetchGoogleNewsRss(Company $company, int $days = 14, int $maxItems = 6): array
    {
        $url = $this->buildRssUrl($company, $days);

        try {
            $response = Http::withHeaders([
                'User-Agent' => config('market_screenr.nse.user_agent'),
                'Accept' => 'application/rss+xml, application/xml, text/xml',
            ])
                ->connectTimeout(config('market_screenr.http.connect_timeout', 3))
                ->timeout(config('market_screenr.http.timeout', 8))
                ->get($url);

            if ($response->failed()) {
                return [];
            }

            return $this->parseRssXml($response->body(), $maxItems);
        } catch (\Throwable $e) {
            Log::info('Google News RSS failed', ['symbol' => $company->symbol, 'error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * @return array<int, array{title: string, published_at: string, source: string, url: ?string}>
     */
    public function parseRssXml(string $xml, int $maxItems = 6): array
    {
        if (trim($xml) === '') {
            return [];
        }

        $prev = libxml_use_internal_errors(true);
        $feed = simplexml_load_string($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (! $feed || ! isset($feed->channel->item)) {
            return [];
        }

        $out = [];
        foreach ($feed->channel->item as $entry) {
            if (count($out) >= $maxItems) {
                break;
            }

            $rawTitle = html_entity_decode((string) $entry->title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $source = (string) ($entry->source ?? '');

            // Strip trailing " - Source Name" from Google News titles
            if ($source !== '' && str_ends_with($rawTitle, ' - '.$source)) {
                $rawTitle = substr($rawTitle, 0, -strlen(' - '.$source));
            }

            $pubDate = (string) ($entry->pubDate ?? '');
            $date = today()->toDateString();
            if ($pubDate !== '') {
                try {
                    $date = Carbon::parse($pubDate)->toDateString();
                } catch (\Throwable) {
                }
            }

            $titleClean = trim($rawTitle);
            $lowerTitle = strtolower($titleClean);

            // Drop SEO price-quote / option-chain / chart pages that carry zero news signal
            if ($titleClean === ''
                || str_contains($lowerTitle, 'share price')
                || str_contains($lowerTitle, 'stock price')
                || str_contains($lowerTitle, 'market cap')
                || str_contains($lowerTitle, 'option chain')
                || str_contains($lowerTitle, 'seasonal returns')
                || str_contains($lowerTitle, 'price to earnings forward')
                || str_contains($lowerTitle, 'cyril amarchand')
                || str_contains($lowerTitle, 'live nse:')
                || str_contains($lowerTitle, 'live bse:')) {
                continue;
            }

            $out[] = [
                'title' => $titleClean,
                'published_at' => $date,
                'source' => trim($source) ?: 'Market News',
                'url' => trim((string) ($entry->link ?? '')) ?: null,
            ];
        }

        return $out;
    }

    /**
     * @return array{category: string, sentiment: string}
     */
    public function classifyHeadline(string $headline): array
    {
        $lower = strtolower($headline);

        return match (true) {
            str_contains($lower, 'downgrade') || str_contains($lower, 'sell rating') || str_contains($lower, 'slumps') || str_contains($lower, 'plunges') || str_contains($lower, 'falls') || str_contains($lower, 'penalty') || str_contains($lower, 'sebi') || str_contains($lower, 'probe') || str_contains($lower, 'loss') || str_contains($lower, 'miss') => ['category' => 'risk_alert', 'sentiment' => 'negative'],
            str_contains($lower, 'order') || str_contains($lower, 'contract') || str_contains($lower, 'deal') || str_contains($lower, 'wins') || str_contains($lower, 'bags') => ['category' => 'order_win', 'sentiment' => 'positive'],
            str_contains($lower, 'upgrade') || str_contains($lower, 'buy rating') || str_contains($lower, 'target raised') || str_contains($lower, 'rally') || str_contains($lower, 'surges') || str_contains($lower, 'jumps') || str_contains($lower, 'record high') || str_contains($lower, 'profit jumps') || str_contains($lower, 'beats') => ['category' => 'bullish_catalyst', 'sentiment' => 'positive'],
            str_contains($lower, 'q1') || str_contains($lower, 'q2') || str_contains($lower, 'q3') || str_contains($lower, 'q4') || str_contains($lower, 'earnings') || str_contains($lower, 'results') => ['category' => 'earnings', 'sentiment' => 'neutral'],
            str_contains($lower, 'capex') || str_contains($lower, 'expansion') || str_contains($lower, 'plant') || str_contains($lower, 'acquires') || str_contains($lower, 'fta') || str_contains($lower, 'tariff') => ['category' => 'expansion_macro', 'sentiment' => 'positive'],
            default => ['category' => 'market_news', 'sentiment' => 'neutral'],
        };
    }
}
