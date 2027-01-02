#!/usr/bin/env python3
"""Unit test for services/screener-ingest/ingest.py forensic HTML parser."""

import email.message
import io
import sys
import tempfile
import urllib.error
from pathlib import Path
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "services" / "screener-ingest"))
import ingest  # noqa: E402

SAMPLE_HTML = """
<html><body>
  <a href="https://www.bseindia.com/stock-share-price/demo/demo/532540/">BSE: 532540</a>
  <a href="/market/IN02/">Capital Goods</a>
  <a href="/market/IN02/IN0201/">Cables</a>
  <ul id="top-ratios">
    <li><span class="name">Market Cap</span><span class="number">50,000</span></li>
    <li><span class="name">Current Price</span><span class="number">1,000</span></li>
    <li><span class="name">Stock P/E</span><span class="number">25.0</span></li>
    <li><span class="name">Book Value</span><span class="number">200</span></li>
    <li><span class="name">ROCE</span><span class="number">24.5%</span></li>
    <li><span class="name">ROE</span><span class="number">19.2%</span></li>
  </ul>
  <section id="profit-loss"><table>
    <tr><th></th><th>Mar 2023</th><th>Mar 2024</th><th>Mar 2025</th><th>Mar 2026</th></tr>
    <tr><td>Sales +</td><td>1,000</td><td>1,200</td><td>1,500</td><td>1,800</td></tr>
    <tr><td>Operating Profit</td><td>200</td><td>240</td><td>300</td><td>360</td></tr>
    <tr><td>OPM %</td><td>20%</td><td>20%</td><td>20%</td><td>20%</td></tr>
    <tr><td>Interest</td><td>10</td><td>10</td><td>10</td><td>10</td></tr>
    <tr><td>Depreciation</td><td>40</td><td>40</td><td>50</td><td>60</td></tr>
    <tr><td>Net Profit +</td><td>110</td><td>140</td><td>180</td><td>220</td></tr>
  </table></section>
  <section id="quarters"><table>
    <tr><th></th><th>Dec 2024</th><th>Mar 2025</th><th>Jun 2025</th><th>Sep 2025</th><th>Dec 2025</th></tr>
    <tr><td>Sales +</td><td>360</td><td>390</td><td>420</td><td>450</td><td>480</td></tr>
    <tr><td>OPM %</td><td>18%</td><td>19%</td><td>20%</td><td>21%</td><td>22%</td></tr>
    <tr><td>Net Profit +</td><td>45</td><td>50</td><td>55</td><td>60</td><td>65</td></tr>
  </table></section>
  <section id="cash-flow"><table>
    <tr><th></th><th>Mar 2024</th><th>Mar 2025</th><th>Mar 2026</th></tr>
    <tr><td>Cash from Operating Activity +</td><td>220</td><td>270</td><td>320</td></tr>
    <tr><td>Cash from Investing Activity +</td><td>-80</td><td>-100</td><td>-120</td></tr>
  </table></section>
  <section id="balance-sheet"><table>
    <tr><th></th><th>Mar 2025</th><th>Mar 2026</th></tr>
    <tr><td>Borrowings +</td><td>200</td><td>150</td></tr>
    <tr><td>Investments</td><td>100</td><td>350</td></tr>
    <tr><td>Equity Capital</td><td>100</td><td>100</td></tr>
    <tr><td>Reserves</td><td>900</td><td>1,100</td></tr>
  </table></section>
  <section id="ratios"><table>
    <tr><th></th><th>Mar 2025</th><th>Mar 2026</th></tr>
    <tr><td>ROCE %</td><td>22%</td><td>24.5%</td></tr>
    <tr><td>Debtor Days</td><td>55</td><td>48</td></tr>
    <tr><td>Working Capital Days</td><td>35</td><td>30</td></tr>
  </table></section>
</body></html>
"""


def main() -> None:
    payload = ingest.parse_html(SAMPLE_HTML, "DEMO")
    assert payload["bse_code"] == "532540", payload
    assert payload["key_metrics"]["fcf"] == 200.0, payload["key_metrics"]
    assert payload["key_metrics"]["interest_coverage"] == 30.0, payload["key_metrics"]
    assert payload["forensics"]["cfo_to_ebitda_3y"] == 90.0, payload["forensics"]  # (220+270+320)/(240+300+360)=810/900=90%
    assert payload["forensics"]["net_debt"] == -200.0, payload["forensics"]  # 150 - 350
    assert payload["forensics"]["opm_latest_pct"] == 22.0, payload["forensics"]
    assert payload["forensics"]["opm_yoy_bps"] == 400.0, payload["forensics"]  # 22% vs 18% = +400 bps
    assert payload["forensics"]["debtor_days"] == 48.0, payload["forensics"]
    assert len(payload["history"]["opm_q"]) == 5

    # Cache hit skips network & only caches pages with id="profit-loss"
    with tempfile.TemporaryDirectory() as tmp:
        with mock.patch.object(ingest, "fetch_html", return_value=SAMPLE_HTML) as m_fetch, \
             mock.patch.object(ingest.time, "sleep") as m_sleep:
            html1 = ingest.load_html("DEMO", cache_dir=tmp, max_age_hours=12.0)
            html2 = ingest.load_html("DEMO", cache_dir=tmp, max_age_hours=12.0)
            assert html1 == SAMPLE_HTML and html2 == SAMPLE_HTML
            assert m_fetch.call_count == 1, f"expected 1 fetch, got {m_fetch.call_count}"
            assert m_sleep.call_count <= 1

    # HTTP 429 retry honors Retry-After and succeeds on retry
    hdrs = email.message.Message()
    hdrs["Retry-After"] = "1.5"
    err_429 = urllib.error.HTTPError("https://www.screener.in/company/DEMO/consolidated/", 429, "Too Many Requests", hdrs, io.BytesIO(b""))

    class _FakeResp:
        def __enter__(self): return self
        def __exit__(self, *a): return False
        def read(self): return SAMPLE_HTML.encode("utf-8")

    with mock.patch.object(ingest.urllib.request, "urlopen", side_effect=[err_429, _FakeResp()]), \
         mock.patch.object(ingest.time, "sleep") as m_sleep:
        out = ingest.fetch_html("DEMO", max_retries=2, max_retry_wait=5.0)
        assert out == SAMPLE_HTML
        m_sleep.assert_called_once_with(1.5)

    # Non-retryable 404 fails immediately without sleeping
    err_404 = urllib.error.HTTPError("https://www.screener.in/company/BAD/consolidated/", 404, "Not Found", email.message.Message(), io.BytesIO(b""))
    with mock.patch.object(ingest.urllib.request, "urlopen", side_effect=err_404), \
         mock.patch.object(ingest.time, "sleep") as m_sleep:
        try:
            ingest.fetch_html("BAD", max_retries=2, max_retry_wait=5.0)
            raise AssertionError("expected 404 to raise")
        except urllib.error.HTTPError as exc:
            assert exc.code == 404
        assert m_sleep.call_count == 0

    print("OK: ingest.py forensic parser, cache, and 429 retry assertions passed.")


if __name__ == "__main__":
    main()
