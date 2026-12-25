#!/usr/bin/env python3
"""
Screener.in fundamentals ingest sidecar for market-screenr.
Outputs structured JSON for Laravel to consume.

Usage:
  python ingest.py --symbol RELIANCE --format json
  python ingest.py --symbol RELIANCE TCS INFY --cache-dir /tmp/screener-cache
  python ingest.py --symbols-file todo.txt --cache-dir /tmp/screener-cache

One symbol prints one JSON object (what Laravel reads). Several print a JSON
array, with {"symbol", "error"} for any that failed. With --cache-dir, pages
fetched within --max-age-hours are reused, so re-running after a parser fix
costs no requests.
"""

from __future__ import annotations

import argparse
import json
import os
import random
import re
import sys
import time
import urllib.error
import urllib.request
from typing import Any

from bs4 import BeautifulSoup

BASE_URL = "https://www.screener.in/company"
USER_AGENT = (
    "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) "
    "AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36"
)
REQUEST_DELAY = 1.0
RETRYABLE_HTTP_CODES = {429, 502, 503, 504}
DEFAULT_BASE_BACKOFF = 2.0

TOP_RATIO_ALIASES = {
    "market_cap": ("market cap",),
    "current_price": ("current price",),
    "pe": ("stock p/e", "stock pe"),
    "pb": ("price to book", "price to book value"),
    "book_value": ("book value",),
    "roe": ("roe",),
    "roce": ("roce",),
    "debt_to_equity": ("debt to equity", "debt to equity ratio"),
    "dividend_yield": ("dividend yield",),
}


def _parse_retry_after(header_value: str | None) -> float | None:
    if not header_value:
        return None
    try:
        seconds = float(header_value.strip())
        return seconds if seconds > 0 else None
    except ValueError:
        return None


def fetch_html(
    symbol: str,
    max_retries: int = 3,
    base_backoff: float = DEFAULT_BASE_BACKOFF,
    max_retry_wait: float = 10.0,
) -> str:
    """Network fetch with retry/backoff on HTTP 429 and transient 5xx.

    Callers go through load_html() so the polite delay and cache apply.
    Total retry sleep is capped by max_retry_wait so single-symbol calls from
    Laravel stay inside its 15s process timeout.
    """
    url = f"{BASE_URL}/{symbol}/consolidated/"
    req = urllib.request.Request(
        url,
        headers={
            "User-Agent": USER_AGENT,
            "Accept": "text/html,application/xhtml+xml",
            "Accept-Language": "en-US,en;q=0.9",
        },
    )

    waited = 0.0
    for attempt in range(max_retries + 1):
        try:
            with urllib.request.urlopen(req, timeout=30) as resp:
                return resp.read().decode("utf-8", errors="replace")
        except urllib.error.HTTPError as exc:
            if exc.code not in RETRYABLE_HTTP_CODES or attempt >= max_retries:
                raise
            retry_after = _parse_retry_after(
                exc.headers.get("Retry-After") if exc.headers else None
            )
            delay = retry_after if retry_after is not None else (
                base_backoff * (2 ** attempt) + random.uniform(0.0, 0.5)
            )
            remaining = max_retry_wait - waited
            if remaining <= 0 or delay > remaining:
                raise
            print(
                f"screener-ingest: {symbol} got HTTP {exc.code}, retrying in {delay:.1f}s "
                f"(attempt {attempt + 1}/{max_retries})",
                file=sys.stderr,
            )
            time.sleep(delay)
            waited += delay

    raise RuntimeError(f"Unreachable retry state for {symbol}")


def parse_float(value: str | None) -> float | None:
    if value is None:
        return None

    text = value.strip()
    if not text or text in {"-", "—", "NA", "N/A"}:
        return None

    # Indian grouping: 17,45,968 / percentages: 10.3%
    cleaned = (
        text.replace("₹", "")
        .replace("Cr.", "")
        .replace("Cr", "")
        .replace("%", "")
        .replace(",", "")
        .strip()
    )
    cleaned = re.sub(r"[^\d.\-]", "", cleaned)
    if cleaned in {"", "-", ".", "-."}:
        return None

    try:
        return float(cleaned)
    except ValueError:
        return None


def normalize_label(label: str) -> str:
    return re.sub(r"\s+", " ", label.replace("+", " ").strip().lower())


def extract_top_ratios(soup: BeautifulSoup) -> dict[str, Any]:
    ratios: dict[str, Any] = {}
    ul = soup.select_one("#top-ratios")
    if not ul:
        return ratios

    for li in ul.select("li"):
        name_el = li.select_one(".name")
        if not name_el:
            continue

        label = normalize_label(name_el.get_text(" ", strip=True))
        number_el = li.select_one(".number")
        value_el = li.select_one(".value")
        raw = number_el.get_text(" ", strip=True) if number_el else (
            value_el.get_text(" ", strip=True) if value_el else None
        )
        parsed = parse_float(raw)

        for key, aliases in TOP_RATIO_ALIASES.items():
            if any(alias == label or alias in label for alias in aliases):
                ratios[key] = parsed
                break

    return ratios


def extract_table_series(soup: BeautifulSoup, section_id: str, metric_row: str) -> list[dict]:
    section = soup.select_one(f"#{section_id}")
    if not section:
        return []

    table = section.select_one("table")
    if not table:
        return []

    rows = table.select("tr")
    if not rows:
        return []

    header_cells = [c.get_text(" ", strip=True) for c in rows[0].select("th, td")]
    headers = header_cells[1:]
    target = normalize_label(metric_row)

    values: list[float | None] = []
    for row in rows[1:]:
        cells = [c.get_text(" ", strip=True) for c in row.select("td")]
        if not cells:
            continue

        label = normalize_label(cells[0])
        if label == target or label.startswith(target) or target in label:
            values = [parse_float(c) for c in cells[1:]]
            break

    series: list[dict] = []
    for header, val in zip(headers, values):
        if val is None:
            continue

        date_match = re.search(r"(\w{3})\s+(\d{4})", header)
        if date_match:
            month_map = {"Mar": "03", "Jun": "06", "Sep": "09", "Dec": "12"}
            month = month_map.get(date_match.group(1), "03")
            date_str = f"{date_match.group(2)}-{month}-01"
            period_type = "annual" if date_match.group(1) == "Mar" else "quarterly"
        else:
            date_str = header
            period_type = "annual"

        series.append({"date": date_str, "value": val, "type": period_type})

    return series


def extract_sector(soup: BeautifulSoup) -> dict[str, str | None]:
    """Screener peer breadcrumb: Energy → Oil, Gas & Consumable Fuels → …"""
    links = soup.select('a[href^="/market/"]')
    texts = [a.get_text(" ", strip=True) for a in links if a.get_text(" ", strip=True)]
    return {
        "sector": texts[0] if texts else None,
        "industry": texts[1] if len(texts) > 1 else (texts[0] if texts else None),
    }


def extract_shareholding(soup: BeautifulSoup) -> dict[str, Any]:
    series_promoter = extract_table_series(soup, "shareholding", "Promoters")
    series_fii = extract_table_series(soup, "shareholding", "FIIs")
    series_dii = extract_table_series(soup, "shareholding", "DIIs")

    def latest_and_change(series: list[dict]) -> tuple[float | None, float | None]:
        if not series:
            return None, None
        latest = series[-1]["value"]
        prev = series[-2]["value"] if len(series) >= 2 else None
        change = round(latest - prev, 2) if latest is not None and prev is not None else None
        return latest, change

    promoter, _ = latest_and_change(series_promoter)
    fii, fii_change = latest_and_change(series_fii)
    dii, dii_change = latest_and_change(series_dii)

    return {
        "promoter_pct": promoter,
        "fii_pct": fii,
        "dii_pct": dii,
        "fii_change_qoq": fii_change,
        "dii_change_qoq": dii_change,
    }


def compute_cagr(values: list[float], years: int) -> float | None:
    if len(values) < 2 or years <= 0:
        return None
    start, end = values[0], values[-1]
    if start <= 0 or end <= 0:
        return None
    return round(((end / start) ** (1 / years) - 1) * 100, 2)


# Start the clock at launch so a one-symbol process (how Laravel calls this) still waits
# REQUEST_DELAY before its fetch, as it always has.
_last_fetch = time.monotonic()


def load_html(
    symbol: str,
    cache_dir: str | None = None,
    max_age_hours: float = 12.0,
    max_retries: int = 3,
    max_retry_wait: float = 10.0,
) -> str:
    """Return the company page from cache if fresh, else fetch it at most once per REQUEST_DELAY."""
    global _last_fetch
    path = os.path.join(cache_dir, f"{symbol}.html") if cache_dir else None
    if path and os.path.exists(path) and time.time() - os.path.getmtime(path) < max_age_hours * 3600:
        with open(path, encoding="utf-8") as f:
            return f.read()

    wait = REQUEST_DELAY - (time.monotonic() - _last_fetch)
    if wait > 0:
        time.sleep(wait)
    try:
        html = fetch_html(symbol, max_retries=max_retries, max_retry_wait=max_retry_wait)
    finally:
        _last_fetch = time.monotonic()

    # Only cache real company pages; a rate-limit or login page would poison reruns.
    if path and 'id="profit-loss"' in html:
        os.makedirs(cache_dir, exist_ok=True)
        tmp = path + ".tmp"
        with open(tmp, "w", encoding="utf-8") as f:
            f.write(html)
        os.replace(tmp, path)
    return html


def build_payload(symbol: str, html: str | None = None) -> dict[str, Any]:
    if html is None:
        html = load_html(symbol)
    soup = BeautifulSoup(html, "html.parser")
    key_metrics = extract_top_ratios(soup)

    # Screener ratios table has ROCE/ROE history; P/E history is not on this page.
    roce_series = extract_table_series(soup, "ratios", "ROCE")
    roe_series = extract_table_series(soup, "ratios", "ROE")
    revenue_series = extract_table_series(soup, "profit-loss", "Sales")
    profit_series = extract_table_series(soup, "profit-loss", "Net Profit")
    shareholding = extract_shareholding(soup)
    taxonomy = extract_sector(soup)

    revenue_values = [p["value"] for p in revenue_series if p["value"] is not None]
    profit_values = [p["value"] for p in profit_series if p["value"] is not None]

    return {
        "symbol": symbol,
        "sector": taxonomy.get("sector"),
        "industry": taxonomy.get("industry"),
        "key_metrics": {
            "market_cap": key_metrics.get("market_cap"),
            "pe": key_metrics.get("pe"),
            "pb": key_metrics.get("pb"),
            "roe": key_metrics.get("roe"),
            "roce": key_metrics.get("roce"),
            "debt_to_equity": key_metrics.get("debt_to_equity"),
            "current_price": key_metrics.get("current_price"),
        },
        "revenue_cagr_3y": compute_cagr(revenue_values[-4:], 3) if len(revenue_values) >= 4 else None,
        "profit_cagr_3y": compute_cagr(profit_values[-4:], 3) if len(profit_values) >= 4 else None,
        # True multi-year PE averages need a PE history series Screener no longer
        # exposes on this page — leave null rather than faking with today's PE.
        "pe_avg_5y": None,
        "pe_avg_10y": None,
        "ratios": {
            "roce": key_metrics.get("roce"),
            "roe": key_metrics.get("roe"),
        },
        "shareholding": shareholding,
        "history": {
            "pe": [],
            "roce": roce_series,
            "roe": roe_series,
        },
    }


def main() -> int:
    parser = argparse.ArgumentParser(description="Fetch screener.in fundamentals")
    parser.add_argument("--symbol", nargs="+", default=[], help="NSE symbol(s) e.g. RELIANCE TCS")
    parser.add_argument("--symbols-file", help="file of whitespace-separated symbols")
    parser.add_argument("--format", default="json", choices=["json"])
    parser.add_argument("--cache-dir", default=os.environ.get("SCREENER_CACHE_DIR"),
                        help="reuse fetched pages from here (env SCREENER_CACHE_DIR)")
    parser.add_argument("--max-age-hours", type=float, default=12.0)
    parser.add_argument("--max-retries", type=int, default=None,
                        help="retries on HTTP 429/5xx (default: 2 for single symbol, 4 for batch)")
    parser.add_argument("--max-retry-wait", type=float, default=None,
                        help="max total retry sleep seconds per symbol (default: 10s single, 60s batch)")
    args = parser.parse_args()

    symbols = [s.upper() for s in args.symbol]
    if args.symbols_file:
        with open(args.symbols_file, encoding="utf-8") as f:
            symbols += [s.upper() for s in f.read().split()]
    symbols = list(dict.fromkeys(symbols))
    if not symbols:
        parser.error("give --symbol or --symbols-file")

    is_batch = len(symbols) > 1 or bool(args.symbols_file)
    max_retries = args.max_retries if args.max_retries is not None else (4 if is_batch else 2)
    max_retry_wait = args.max_retry_wait if args.max_retry_wait is not None else (60.0 if is_batch else 10.0)

    results = []
    for symbol in symbols:
        try:
            html = load_html(
                symbol,
                args.cache_dir,
                args.max_age_hours,
                max_retries=max_retries,
                max_retry_wait=max_retry_wait,
            )
            results.append(build_payload(symbol, html))
        except urllib.error.HTTPError as e:
            results.append({"error": f"HTTP {e.code}", "symbol": symbol})
        except Exception as e:
            results.append({"error": str(e), "symbol": symbol})

    if len(symbols) == 1:
        if "error" in results[0]:
            print(json.dumps(results[0]), file=sys.stderr)
            return 1
        print(json.dumps(results[0], indent=2))
        return 0

    print(json.dumps(results, indent=2))
    return 0 if any("error" not in r for r in results) else 1


if __name__ == "__main__":
    sys.exit(main())
