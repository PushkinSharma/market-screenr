#!/usr/bin/env python3
"""Unit tests for HTTP 429/5xx retry and backoff in ingest.py."""

from __future__ import annotations

import email.message
import io
import unittest
import urllib.error
from unittest import mock

import ingest


def _http_error(code: int, retry_after: str | None = None) -> urllib.error.HTTPError:
    hdrs = email.message.Message()
    if retry_after is not None:
        hdrs["Retry-After"] = retry_after
    return urllib.error.HTTPError(
        url="https://www.screener.in/company/TCS/consolidated/",
        code=code,
        msg="Too Many Requests" if code == 429 else "Error",
        hdrs=hdrs,
        fp=io.BytesIO(b""),
    )


class _FakeResponse:
    def __init__(self, body: bytes):
        self._body = body

    def read(self) -> bytes:
        return self._body

    def __enter__(self):
        return self

    def __exit__(self, *args):
        return False


class FetchHtmlRetryTest(unittest.TestCase):
    def test_retries_429_honoring_retry_after(self):
        calls = [
            _http_error(429, retry_after="3"),
            _FakeResponse(b"<html>ok</html>"),
        ]
        sleeps = []

        def fake_urlopen(req, timeout=30):
            nxt = calls.pop(0)
            if isinstance(nxt, Exception):
                raise nxt
            return nxt

        with mock.patch("urllib.request.urlopen", side_effect=fake_urlopen), \
             mock.patch("time.sleep", side_effect=sleeps.append), \
             mock.patch("sys.stderr", new_callable=io.StringIO) as err:
            html = ingest.fetch_html("TCS", max_retries=3, max_retry_wait=10.0)

        self.assertEqual(html, "<html>ok</html>")
        self.assertEqual(sleeps, [3.0])
        self.assertIn("HTTP 429", err.getvalue())

    def test_exponential_backoff_without_retry_after(self):
        calls = [
            _http_error(429),
            _http_error(503),
            _FakeResponse(b"<html>ok</html>"),
        ]
        sleeps = []

        def fake_urlopen(req, timeout=30):
            nxt = calls.pop(0)
            if isinstance(nxt, Exception):
                raise nxt
            return nxt

        with mock.patch("urllib.request.urlopen", side_effect=fake_urlopen), \
             mock.patch("time.sleep", side_effect=sleeps.append), \
             mock.patch("random.uniform", return_value=0.0), \
             mock.patch("sys.stderr", new_callable=io.StringIO):
            html = ingest.fetch_html("TCS", max_retries=3, base_backoff=2.0, max_retry_wait=20.0)

        self.assertEqual(html, "<html>ok</html>")
        self.assertEqual(sleeps, [2.0, 4.0])

    def test_does_not_retry_404(self):
        sleeps = []
        with mock.patch("urllib.request.urlopen", side_effect=_http_error(404)) as m_open, \
             mock.patch("time.sleep", side_effect=sleeps.append):
            with self.assertRaises(urllib.error.HTTPError) as ctx:
                ingest.fetch_html("NOPE", max_retries=3, max_retry_wait=10.0)

        self.assertEqual(ctx.exception.code, 404)
        self.assertEqual(m_open.call_count, 1)
        self.assertEqual(sleeps, [])

    def test_respects_max_retry_wait_budget(self):
        # Retry-After: 30 exceeds Laravel's 10s budget -> fail immediately without sleeping
        sleeps = []
        with mock.patch("urllib.request.urlopen", side_effect=_http_error(429, retry_after="30")), \
             mock.patch("time.sleep", side_effect=sleeps.append):
            with self.assertRaises(urllib.error.HTTPError) as ctx:
                ingest.fetch_html("TCS", max_retries=3, max_retry_wait=10.0)

        self.assertEqual(ctx.exception.code, 429)
        self.assertEqual(sleeps, [])


if __name__ == "__main__":
    unittest.main()
