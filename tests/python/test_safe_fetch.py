"""scripts/safe_fetch.py: the crawlers cannot be pointed at the server itself or the LAN (SSRF)."""

import http.server
import sys
import threading
import unittest
from pathlib import Path
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "scripts"))

import requests  # noqa: E402

import safe_fetch  # noqa: E402


def serve(host, handler):
    srv = http.server.HTTPServer((host, 0), handler)
    threading.Thread(target=srv.serve_forever, daemon=True).start()
    return srv


class Hello(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        self.send_response(200)
        self.end_headers()
        self.wfile.write(b"secret")

    def log_message(self, *args):
        pass


class SafeFetchTest(unittest.TestCase):
    def test_public_addresses(self):
        for a in ["8.8.8.8", "104.16.1.1", "2606:4700::1111"]:
            self.assertTrue(safe_fetch.is_public_address(a), a)
        for a in ["127.0.0.1", "10.0.0.1", "172.16.0.1", "192.168.1.1", "169.254.169.254", "100.64.0.1",
                  "0.0.0.0", "224.0.0.1", "::1", "fe80::1", "fc00::1", "::ffff:127.0.0.1", "2002:7f00:1::1", "nonsense"]:
            self.assertFalse(safe_fetch.is_public_address(a), a)

    def test_loopback_is_refused_by_any_spelling(self):
        srv = serve("127.0.0.1", Hello)
        port = srv.server_port
        for url in [f"http://127.0.0.1:{port}/", f"http://localhost:{port}/", f"http://127.1:{port}/", f"http://0x7f000001:{port}/"]:
            with self.assertRaises(requests.ConnectionError, msg=url) as ctx:
                safe_fetch.get(url, timeout=5)
            self.assertIn("not a public address", str(ctx.exception))
        srv.shutdown()

    def test_other_schemes_are_refused(self):
        for url in ["file:///etc/passwd", "gopher://127.0.0.1/", "ftp://example.com/"]:
            with self.assertRaises(requests.exceptions.InvalidURL, msg=url):
                safe_fetch.get(url, timeout=5)

    def test_redirect_to_an_internal_address_is_refused(self):
        inside = serve("127.0.0.1", Hello)

        class Redirect(Hello):
            def do_GET(self):
                self.send_response(302)
                self.send_header("Location", f"http://127.0.0.1:{inside.server_port}/")
                self.end_headers()

        outside = serve("127.0.0.2", Redirect)
        # Pretend 127.0.0.2 is a public web server; 127.0.0.1 stays internal.
        with mock.patch.object(safe_fetch, "is_public_address", lambda a: a == "127.0.0.2"):
            # The outside server is reachable, and answers with a redirect...
            self.assertEqual(302, safe_fetch.get(f"http://127.0.0.2:{outside.server_port}/", timeout=5, allow_redirects=False).status_code)
            # ...which is not followed to the inside one.
            with self.assertRaises(requests.ConnectionError) as ctx:
                safe_fetch.get(f"http://127.0.0.2:{outside.server_port}/", timeout=5)
            self.assertIn("not a public address", str(ctx.exception))
        inside.shutdown()
        outside.shutdown()

    def test_environment_proxies_are_ignored(self):
        self.assertFalse(safe_fetch._session.trust_env)


if __name__ == "__main__":
    unittest.main()
