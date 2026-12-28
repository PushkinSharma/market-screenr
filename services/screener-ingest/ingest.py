#!/usr/bin/env python3
"""
Screener.in fundamentals & forensic cash-flow ingest sidecar for market-screenr.
Outputs structured JSON for Laravel to consume (1 HTTP request per company).

Usage:
  python ingest.py --symbol RELIANCE --format json
"""

from __future__ import annotations

import argparse
import json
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


def fetch_html(symbol: str) -> str:
    url = f"{BASE_URL}/{symbol}/consolidated/"
    req = urllib.request.Request(
        url,
        headers={
            "User-Agent": USER_AGENT,
            "Accept": "text/html,application/xhtml+xml",
            "Accept-Language": "en-US,en;q=0.9",
        },
    )
    with urllib.request.urlopen(req, timeout=30) as resp:
        return resp.read().decode("utf-8", errors="replace")


def parse_float(value: str | None) -> float | None:
    if value is None:
        return None

    text = value.strip()
    if not text or text in {"-", "—", "NA", "N/A"}:
        return None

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


def extract_bse_code(soup: BeautifulSoup) -> str | None:
    for a in soup.select('a[href*="bseindia.com"]'):
        href = a.get("href") or ""
        text = a.get_text(" ", strip=True)
        match = re.search(r"/(\d{6})/?", href) or re.search(r"\b(\d{6})\b", text)
        if match:
            return match.group(1)
    return None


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


def extract_table_series(
    soup: BeautifulSoup,
    section_id: str,
    metric_row: str,
    default_period_type: str = "annual",
    exclude_ttm: bool = False,
) -> list[dict[str, Any]]:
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

    series: list[dict[str, Any]] = []
    month_map = {
        "Jan": "01", "Feb": "02", "Mar": "03", "Apr": "04",
        "May": "05", "Jun": "06", "Jul": "07", "Aug": "08",
        "Sep": "09", "Oct": "10", "Nov": "11", "Dec": "12",
    }

    for header, val in zip(headers, values):
        if val is None:
            continue
        if exclude_ttm and "ttm" in header.lower():
            continue

        date_match = re.search(r"(\w{3})\s+(\d{4})", header)
        if date_match:
            month = month_map.get(date_match.group(1), "03")
            date_str = f"{date_match.group(2)}-{month}-01"
            period_type = (
                "quarterly"
                if default_period_type == "quarterly"
                else ("annual" if date_match.group(1) == "Mar" else "quarterly")
            )
        else:
            if "ttm" in header.lower():
                continue
            date_str = header
            period_type = default_period_type

        series.append({"date": date_str, "value": val, "type": period_type})

    return series


def extract_sector(soup: BeautifulSoup) -> dict[str, str | None]:
    links = soup.select('a[href^="/market/"]')
    texts = [a.get_text(" ", strip=True) for a in links if a.get_text(" ", strip=True)]
    return {
        "sector": texts[0] if texts else None,
        "industry": texts[1] if len(texts) > 1 else (texts[0] if texts else None),
    }


def extract_shareholding(soup: BeautifulSoup) -> dict[str, Any]:
    series_promoter = extract_table_series(soup, "shareholding", "Promoters", "quarterly")
    series_fii = extract_table_series(soup, "shareholding", "FIIs", "quarterly")
    series_dii = extract_table_series(soup, "shareholding", "DIIs", "quarterly")

    def latest_and_change(series: list[dict[str, Any]]) -> tuple[float | None, float | None]:
        if not series:
            return None, None
        latest = series[-1]["value"]
        prev = series[-2]["value"] if len(series) >= 2 else None
        change = round(latest - prev, 2) if latest is not None and prev is not None else None
        return latest, change

    promoter, promoter_change = latest_and_change(series_promoter)
    fii, fii_change = latest_and_change(series_fii)
    dii, dii_change = latest_and_change(series_dii)

    return {
        "promoter_pct": promoter,
        "promoter_change_qoq": promoter_change,
        "fii_pct": fii,
        "fii_change_qoq": fii_change,
        "dii_pct": dii,
        "dii_change_qoq": dii_change,
    }


def compute_cagr(values: list[float], years: int) -> float | None:
    if len(values) < 2 or years <= 0:
        return None
    start, end = values[0], values[-1]
    if start <= 0 or end <= 0:
        return None
    return round(((end / start) ** (1 / years) - 1) * 100, 2)


def sum_last(series: list[dict[str, Any]], n: int = 3) -> float | None:
    vals = [p["value"] for p in series[-n:] if p.get("value") is not None]
    return round(sum(vals), 2) if vals else None


def last_val(series: list[dict[str, Any]]) -> float | None:
    return series[-1]["value"] if series else None


def parse_html(html: str, symbol: str) -> dict[str, Any]:
    soup = BeautifulSoup(html, "html.parser")
    key_metrics = extract_top_ratios(soup)
    bse_code = extract_bse_code(soup)

    # Ratios & working capital
    roce_series = extract_table_series(soup, "ratios", "ROCE")
    roe_series = extract_table_series(soup, "ratios", "ROE")
    debtor_days_series = extract_table_series(soup, "ratios", "Debtor Days")
    wc_days_series = extract_table_series(soup, "ratios", "Working Capital Days")

    # Annual Profit & Loss (exclude TTM when aligning multi-year ratios)
    revenue_series = extract_table_series(soup, "profit-loss", "Sales", exclude_ttm=True)
    if not revenue_series:
        revenue_series = extract_table_series(soup, "profit-loss", "Revenue", exclude_ttm=True)
    op_profit_series = extract_table_series(soup, "profit-loss", "Operating Profit", exclude_ttm=True)
    if not op_profit_series:
        op_profit_series = extract_table_series(soup, "profit-loss", "Financing Profit", exclude_ttm=True)
    opm_series = extract_table_series(soup, "profit-loss", "OPM", exclude_ttm=True)
    interest_series = extract_table_series(soup, "profit-loss", "Interest", exclude_ttm=True)
    depreciation_series = extract_table_series(soup, "profit-loss", "Depreciation", exclude_ttm=True)
    profit_series = extract_table_series(soup, "profit-loss", "Net Profit", exclude_ttm=True)

    # Quarterly series (last 8 quarters for margin trajectory & probation checks)
    q_sales = extract_table_series(soup, "quarters", "Sales", "quarterly")[-8:]
    if not q_sales:
        q_sales = extract_table_series(soup, "quarters", "Revenue", "quarterly")[-8:]
    q_opm = extract_table_series(soup, "quarters", "OPM", "quarterly")[-8:]
    q_net_profit = extract_table_series(soup, "quarters", "Net Profit", "quarterly")[-8:]

    # Cash Flow
    cfo_series = extract_table_series(soup, "cash-flow", "Cash from Operating Activity")
    cfi_series = extract_table_series(soup, "cash-flow", "Cash from Investing Activity")

    # Balance Sheet
    borrowings_series = extract_table_series(soup, "balance-sheet", "Borrowings")
    investments_series = extract_table_series(soup, "balance-sheet", "Investments")
    equity_cap_series = extract_table_series(soup, "balance-sheet", "Equity Capital")
    reserves_series = extract_table_series(soup, "balance-sheet", "Reserves")

    shareholding = extract_shareholding(soup)
    taxonomy = extract_sector(soup)

    revenue_values = [p["value"] for p in revenue_series if p["value"] is not None]
    profit_values = [p["value"] for p in profit_series if p["value"] is not None]

    # Derived forensic & cash-flow ratios
    cfo_latest = last_val(cfo_series)
    cfi_latest = last_val(cfi_series)
    ebitda_latest = last_val(op_profit_series)
    interest_latest = last_val(interest_series)
    dep_latest = last_val(depreciation_series) or 0.0

    # Conservative FCF proxy: CFO + Investing Cash Flow when investing is outflow (negative)
    fcf_series: list[dict[str, Any]] = []
    cfi_by_date = {p["date"]: p["value"] for p in cfi_series}
    for pt in cfo_series:
        cfi_val = cfi_by_date.get(pt["date"])
        if cfi_val is not None:
            fcf_val = round(pt["value"] + min(0.0, cfi_val), 2)
            fcf_series.append({"date": pt["date"], "value": fcf_val, "type": pt["type"]})
    fcf_latest = last_val(fcf_series)

    cfo_3y = sum_last(cfo_series, 3)
    ebitda_3y = sum_last(op_profit_series, 3)
    pat_3y = sum_last(profit_series, 3)

    cfo_to_ebitda_3y = (
        round((cfo_3y / ebitda_3y) * 100.0, 2)
        if cfo_3y is not None and ebitda_3y is not None and ebitda_3y > 0
        else None
    )
    cfo_to_pat_3y = (
        round((cfo_3y / pat_3y) * 100.0, 2)
        if cfo_3y is not None and pat_3y is not None and pat_3y > 0
        else None
    )

    ebit_latest = (ebitda_latest - dep_latest) if ebitda_latest is not None else None
    interest_coverage = (
        round(ebit_latest / interest_latest, 2)
        if ebit_latest is not None and interest_latest is not None and interest_latest > 0
        else None
    )

    borrowings = last_val(borrowings_series)
    investments = last_val(investments_series) or 0.0
    net_debt = round(borrowings - investments, 2) if borrowings is not None else None

    debt_to_equity = key_metrics.get("debt_to_equity")
    if debt_to_equity is None and borrowings is not None:
        eq = (last_val(equity_cap_series) or 0.0) + (last_val(reserves_series) or 0.0)
        if eq > 0:
            debt_to_equity = round(borrowings / eq, 2)

    market_cap = key_metrics.get("market_cap")
    ev_ebitda = None
    if market_cap is not None and ebitda_latest is not None and ebitda_latest > 0:
        ev = market_cap + (net_debt or 0.0)
        if ev > 0:
            ev_ebitda = round(ev / ebitda_latest, 2)

    opm_latest = last_val(q_opm) if q_opm else last_val(opm_series)
    opm_yoy_bps = None
    if len(q_opm) >= 5 and q_opm[-1]["value"] is not None and q_opm[-5]["value"] is not None:
        opm_yoy_bps = round((q_opm[-1]["value"] - q_opm[-5]["value"]) * 100.0, 0)
    elif len(opm_series) >= 2 and opm_series[-1]["value"] is not None and opm_series[-2]["value"] is not None:
        opm_yoy_bps = round((opm_series[-1]["value"] - opm_series[-2]["value"]) * 100.0, 0)

    return {
        "symbol": symbol,
        "bse_code": bse_code,
        "sector": taxonomy.get("sector"),
        "industry": taxonomy.get("industry"),
        "key_metrics": {
            "market_cap": market_cap,
            "pe": key_metrics.get("pe"),
            "pb": key_metrics.get("pb"),
            "book_value": key_metrics.get("book_value"),
            "roe": key_metrics.get("roe"),
            "roce": key_metrics.get("roce"),
            "debt_to_equity": debt_to_equity,
            "current_price": key_metrics.get("current_price"),
            "interest_coverage": interest_coverage,
            "ev_ebitda": ev_ebitda,
            "fcf": fcf_latest,
        },
        "forensics": {
            "cfo_ttm": cfo_latest,
            "ebitda_ttm": ebitda_latest,
            "cfo_to_ebitda_3y": cfo_to_ebitda_3y,
            "cfo_to_pat_3y": cfo_to_pat_3y,
            "net_debt": net_debt,
            "opm_latest_pct": opm_latest,
            "opm_yoy_bps": opm_yoy_bps,
            "debtor_days": last_val(debtor_days_series),
            "working_capital_days": last_val(wc_days_series),
        },
        "revenue_cagr_3y": compute_cagr(revenue_values[-4:], 3) if len(revenue_values) >= 4 else None,
        "revenue_cagr_5y": compute_cagr(revenue_values[-6:], 5) if len(revenue_values) >= 6 else None,
        "profit_cagr_3y": compute_cagr(profit_values[-4:], 3) if len(profit_values) >= 4 else None,
        "profit_cagr_5y": compute_cagr(profit_values[-6:], 5) if len(profit_values) >= 6 else None,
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
            "cfo": cfo_series[-6:],
            "ebitda": op_profit_series[-6:],
            "fcf": fcf_series[-6:],
            "opm_q": q_opm,
            "sales_q": q_sales,
            "pat_q": q_net_profit,
            "debtor_days": debtor_days_series[-6:],
        },
    }


def build_payload(symbol: str) -> dict[str, Any]:
    html = fetch_html(symbol)
    return parse_html(html, symbol)


def main() -> int:
    parser = argparse.ArgumentParser(description="Fetch screener.in fundamentals")
    parser.add_argument("--symbol", required=True, help="NSE symbol e.g. RELIANCE")
    parser.add_argument("--format", default="json", choices=["json"])
    args = parser.parse_args()

    time.sleep(REQUEST_DELAY)

    try:
        payload = build_payload(args.symbol.upper())
        print(json.dumps(payload, indent=2))
        return 0
    except urllib.error.HTTPError as e:
        print(json.dumps({"error": f"HTTP {e.code}", "symbol": args.symbol}), file=sys.stderr)
        return 1
    except Exception as e:
        print(json.dumps({"error": str(e), "symbol": args.symbol}), file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
