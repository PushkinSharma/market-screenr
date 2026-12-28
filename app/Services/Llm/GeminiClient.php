<?php

namespace App\Services\Llm;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Google Gemini Flash + Google Search grounding (free tier friendly)
 * producing institutional 1-page forensic & reverse-DCF research memos.
 */
class GeminiClient
{
    public function enabled(): bool
    {
        return filled(config('market_screenr.gemini.api_key'));
    }

    /**
     * @param  array<string, mixed>  $context  Structured stock, reverse-DCF, forensic & probation payload
     * @return array{text: string, model: string, grounded: bool, truncated: bool, finish_reason: ?string}
     */
    public function analyzeStock(array $context, string $question): array
    {
        $apiKey = config('market_screenr.gemini.api_key');
        $model = config('market_screenr.gemini.model');
        $maxOutputTokens = (int) config('market_screenr.gemini.max_output_tokens', 8192);

        if (! $apiKey) {
            throw new \RuntimeException('GEMINI_API_KEY is not set.');
        }

        $system = <<<'PROMPT'
You are an institutional Indian equity forensic analyst writing a sharp 1-page investment memo for a private family office.

Hard rules:
- Treat the provided JSON (metrics, deterministic reverse_dcf, forensic_audit flags, quarterly trends, exchange filings, technicals) as ground truth. Never contradict or fabricate financial numbers.
- Use Google Search to verify latest quarterly results, earnings concall commentary, order wins, margin guidance, and promoter/governance red flags.
- Clearly distinguish: (1) deterministic dashboard facts, (2) web/concall facts, (3) your verdict.
- Format cleanly in Markdown with concise bullet points. Target 650–1,000 words — dense, zero fluff.
- Follow this exact 6-section institutional memo structure:
  ## Executive Verdict & Sizing
  (One clear call: High-Conviction Add / Hold / Probation Watch / Trim / Avoid + 2-line thesis.)
  ## Reverse-DCF Reality Check
  (Interpret the deterministic implied FCF CAGR or BFSI implied ROE from JSON against industry TAM, margin runway, and historical 3Y/5Y growth. State whether expectations are cheap, fair, or priced for perfection.)
  ## Forensic Cash-Flow & Quality Audit
  (Audit CFO/EBITDA, CFO/PAT, debtor days, OPM trajectory, debt/interest coverage, and any accounting/governance/concall discrepancies.)
  ## Catalysts & Latest Quarter / Concall Signals
  (Synthesize synced BSE/NSE announcements + fresh web search on recent quarterly results, order book, capex commissioning, and management tone.)
  ## Kill-Switch & Probation Audit
  (If `probation_audit` is present in JSON, grade EVERY listed rule explicitly as PASS / WATCH / TRIGGERED with evidence. If not present, list 3 concrete quantitative kill-switch triggers that would break the thesis.)
  ## Bear Case, Pre-Mortem & Key Price Levels
  (Top 3 ways this loses 30%+, plus exact technical reference levels: 20/50/200-DMA, RSI, trailing stop, and disciplined add/trim zones.)
PROMPT;

        $userPrompt = "Mandate / specific questions:\n{$question}\n\n"
            ."Deterministic single-stock research packet (JSON):\n"
            .json_encode($context, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        $url = sprintf(
            'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent?key=%s',
            urlencode($model),
            urlencode($apiKey),
        );

        $generationConfig = [
            'temperature' => 0.25,
            'maxOutputTokens' => $maxOutputTokens,
        ];

        if (str_contains(strtolower($model), '2.5') || str_contains(strtolower($model), 'flash')) {
            $generationConfig['thinkingConfig'] = [
                'thinkingBudget' => (int) config('market_screenr.gemini.thinking_budget', 1024),
            ];
        }

        $payload = [
            'systemInstruction' => [
                'parts' => [['text' => $system]],
            ],
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [['text' => $userPrompt]],
                ],
            ],
            'tools' => [
                ['google_search' => (object) []],
            ],
            'generationConfig' => $generationConfig,
        ];

        $response = Http::timeout(90)
            ->acceptJson()
            ->post($url, $payload);

        if ($response->failed()) {
            Log::warning('Gemini analyze failed', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            throw new \RuntimeException('Gemini request failed: '.$response->status().' '.$response->json('error.message', $response->body()));
        }

        $json = $response->json();
        $parts = data_get($json, 'candidates.0.content.parts', []);
        $textChunks = [];

        foreach (is_array($parts) ? $parts : [] as $part) {
            if (is_array($part) && isset($part['text']) && is_string($part['text']) && $part['text'] !== '') {
                if (isset($part['thought']) && $part['thought'] === true) {
                    continue;
                }
                $textChunks[] = $part['text'];
            }
        }

        $text = trim(implode("\n\n", $textChunks));
        $finishReason = data_get($json, 'candidates.0.finishReason');
        $truncated = in_array($finishReason, ['MAX_TOKENS', 'LENGTH'], true);
        $grounded = filled(data_get($json, 'candidates.0.groundingMetadata'));

        if ($text === '') {
            $text = 'No response text returned by Gemini.'
                .($finishReason ? " (finishReason={$finishReason})" : '');
        }

        if ($truncated) {
            $text .= "\n\n> ⚠️ Response was truncated by the model token limit. Raise `GEMINI_MAX_OUTPUT_TOKENS` in `.env`.";
        }

        return [
            'text' => $text,
            'model' => $model,
            'grounded' => $grounded,
            'truncated' => $truncated,
            'finish_reason' => is_string($finishReason) ? $finishReason : null,
        ];
    }
}
