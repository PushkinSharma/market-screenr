# Antigravity × Market Screenr Research Playbook

Use `market-screenr` as your deterministic quant filter, news/filing aggregator, and portfolio ledger — and use your **Antigravity** subscription (Gemini Neon / Carbon + parallel `research` subagents + `/boost` + `/schedule`) as an autonomous buy-side research desk.

## CLI Bridge Commands

```bash
# 1. Fast 2-stage discovery scan (~220 NSE themes: 2Y Yahoo RS + Stage-2 + Screener forensics + Google News RSS)
php artisan screener:discover --limit=220 --enrich-top=20 --news-top=30

# 2. Export a dense Markdown research packet for Antigravity
php artisan agy:research-pack --type=momentum --top=12
php artisan agy:research-pack --type=morning --top=10

# 3. Save an Antigravity-written deep-dive memo straight into /company/{symbol}
php artisan agy:save-memo SYMBOL --file=/tmp/memo.md --sentiment=positive

# 4. Run daily alert digest (with optional macOS Notification Center ping)
php artisan desk:briefing --notify
```

---

## High-ROI Antigravity Workflows

### 1. Sunday Evening Momentum Hunt (Max Token Utilization — Parallel Analysts)
Run `/boost` or paste this prompt into Antigravity every Sunday night:

> Run `php artisan screener:discover --limit=220 --enrich-top=20 --news-top=30` and `php artisan agy:research-pack --type=momentum --top=10`.
> Pick the top 6 non-held Indian stocks from Leading or Upcoming sectors with Audit >= 7.0 (or pending audit). Launch parallel research subagents — one per stock — to investigate:
> 1. Latest quarterly results, margin trajectory, and management concall guidance
> 2. Order book / capex commissioning / sector tailwind catalysts for 2027
> 3. Cash-flow / promoter governance red flags
> 4. Reverse-DCF reality check vs industry growth
> Eliminate weak theses, save full 1-page memos for the surviving Top 3 straight into the dashboard via `php artisan agy:save-memo`, and present a ranked Monday execution plan with exact buy zone, 50-DMA stop-loss, and position sizing.

### 2. Daily 8:45 AM Pre-Market Alert Scan (Automate via `/schedule`)
Set up a weekday `/schedule` job in Antigravity:

> Run `php artisan family:sync-prices && php artisan screener:sync-news --family-only && php artisan desk:briefing --notify`. Summarize any new 50-DMA stop breaches, price trigger hits, fresh breakouts, or material news headlines on held or Alpha Lab stocks in under 12 bullet points.

### 3. Post-Earnings Forensic & Probation Deep Dive
After any earnings release on a watchlist or probation stock:

> Run `php artisan screener:sync SYMBOL && php artisan screener:sync-catalysts SYMBOL && php artisan screener:sync-news SYMBOL`. Search the web for the latest quarterly press release and earnings concall transcript, grade every kill-switch rule honestly, save the updated memo with `php artisan agy:save-memo SYMBOL`, and give a clear Hold / Add / Trim / Exit verdict.
