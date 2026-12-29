# Antigravity × Market Screenr Research Playbook

Use `market-screenr` as your calm daily desk (`/alerts` for the next 14 days, `/candidates` for plain-English business opinions & sizing, `/family` for portfolio monitoring) — and use your **Antigravity** subscription to write jargon-free business breakdowns, verify catalysts/earnings dates, and keep both pages continuously fresh.

## CLI Bridge Commands

```bash
# 1. Fast 2-stage discovery scan (~220 NSE themes: 2Y Yahoo RS + Stage-2 + Screener forensics + Google News RSS)
php artisan screener:discover --limit=220 --enrich-top=20 --news-top=30

# 2. Sync upcoming NSE board meetings / results into /alerts (Next 14 Days)
php artisan screener:sync-events

# 3. Export a dense Markdown research packet for Antigravity
php artisan agy:research-pack --type=momentum --top=12
php artisan agy:research-pack --type=morning --top=10

# 4. Save plain-English candidate cards straight into /candidates (and auto-sync next event to /alerts)
php artisan agy:save-candidate --json-file=/tmp/candidates.json

# 5. Save an upcoming earnings date or probation checkpoint straight into /alerts
php artisan agy:save-event SYMBOL --date=2027-01-16 --type=earnings --title="Q3 FY27 Results" --watch="Check margins and cash flow."

# 6. Save a full 1-page institutional memo straight into /company/{symbol}
php artisan agy:save-memo SYMBOL --file=/tmp/memo.md --sentiment=positive

# 7. Run daily alert digest (with optional macOS Notification Center ping)
php artisan desk:briefing --notify
```

---

## High-ROI Antigravity Workflows

### 1. Sunday Evening Momentum Hunt → Auto-Populates `/candidates` & `/alerts`
Runs automatically every Sunday at 8:00 PM IST via T3 schedule (or paste anytime):

> Run `php artisan screener:discover --limit=220 --enrich-top=20 --news-top=30 && php artisan screener:sync-events && php artisan agy:research-pack --type=momentum --top=10`.
> Pick the top 5–6 non-held Indian stocks from Leading or Upcoming sectors with clean cash flows. Research each company's real-world business model, customers, 2027 catalysts, upcoming Q3/Q4 result dates, and key risks in **plain English (no jargon)**.
> Save structured decision cards (`enter`, `buy_on_dip`, `watch`, or `avoid`) straight into `/candidates` using `php artisan agy:save-candidate --json-file=/tmp/candidates.json`, save full 1-page memos for the top picks via `php artisan agy:save-memo`, and present Monday's shortlist with rupee sizing and 50-DMA stops.

### 2. Daily 8:45 AM Pre-Market Alert Scan (Mon–Fri)
Runs automatically every weekday morning via T3 schedule:

> Run `php artisan family:sync-prices && php artisan screener:sync-events && php artisan screener:sync-news --family-only && php artisan desk:briefing --notify`. Summarize only what matters over the next 14 days (stop-loss breaches, price triggers, upcoming results, and active buy signals) in under 12 plain-English bullets.

### 3. Plain-English Deep Dive on Any Stock
> Research `SYMBOL` in plain English: explain what the company actually builds/sells, how its operations make money, what is changing in 2027, what could go wrong, whether I should enter or pass, and how much of my momentum budget to allocate. Save the card via `php artisan agy:save-candidate` and full memo via `php artisan agy:save-memo`.
