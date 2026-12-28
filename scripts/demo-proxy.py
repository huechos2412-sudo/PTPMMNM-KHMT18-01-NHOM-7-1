from __future__ import annotations

import argparse
import http.client
import threading
from email.utils import formatdate
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import urlsplit


class BackendPool:
    def __init__(self, ports: list[int]) -> None:
        self._ports = ports
        self._active = [0 for _ in ports]
        self._lock = threading.Lock()

    def acquire(self, excluded: set[int] | None = None) -> int | None:
        with self._lock:
            available = [
                index
                for index, port in enumerate(self._ports)
                if excluded is None or port not in excluded
            ]
            if not available:
                return None
            index = min(available, key=self._active.__getitem__)
            self._active[index] += 1
            return self._ports[index]

    def release(self, port: int) -> None:
        with self._lock:
            index = self._ports.index(port)
            self._active[index] -= 1


class ProxyHandler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"
    server_version = "LiveGuardDemoProxy"

    def do_GET(self) -> None:
        self._proxy()

    def do_POST(self) -> None:
        self._proxy()

    def do_PATCH(self) -> None:
        self._proxy()

    def do_PUT(self) -> None:
        self._proxy()

    def do_DELETE(self) -> None:
        self._proxy()

    def do_OPTIONS(self) -> None:
        self._proxy()

    def do_HEAD(self) -> None:
        self._proxy()

    def _proxy(self) -> None:
        content_length = int(self.headers.get("Content-Length", "0"))
        body = self.rfile.read(content_length) if content_length else None
        headers = {
            key: value
            for key, value in self.headers.items()
            if key.lower() not in {"connection", "proxy-connection", "transfer-encoding"}
        }
        headers["X-Forwarded-For"] = self.client_address[0]
        headers["X-Forwarded-Proto"] = "http"

        pool: BackendPool = self.server.backend_pool
        request_path = urlsplit(self.path).path
        is_static_asset = request_path.startswith("/js/") or request_path.startswith("/css/")
        public_root = Path(__file__).resolve().parent.parent / "apps" / "web-php" / "public"
        asset_path = (public_root / request_path.lstrip("/")).resolve()
        static_asset_exists = (
            is_static_asset
            and asset_path.is_relative_to(public_root)
            and asset_path.is_file()
        )

        unavailable_ports: set[int] = set()
        while True:
            port = pool.acquire(unavailable_ports)
            if port is None:
                self.send_error(502, "Laravel backend unavailable")
                return

            connection = http.client.HTTPConnection("127.0.0.1", port, timeout=30)
            try:
                connection.request(self.command, self.path, body=body, headers=headers)
                response = connection.getresponse()
            except (OSError, http.client.HTTPException):
                unavailable_ports.add(port)
                connection.close()
                pool.release(port)
                continue

            try:
                self.send_response(response.status, response.reason)
                for key, value in response.getheaders():
                    if key.lower() not in {"connection", "transfer-encoding"} and not (
                        static_asset_exists
                        and key.lower() in {"cache-control", "expires", "last-modified"}
                    ):
                        self.send_header(key, value)
                if static_asset_exists:
                    self.send_header("Cache-Control", "no-cache, must-revalidate")
                    self.send_header("Last-Modified", formatdate(asset_path.stat().st_mtime, usegmt=True))
                self.send_header("Connection", "close")
                self.end_headers()
                if self.command != "HEAD":
                    while True:
                        chunk = response.read(65536)
                        if not chunk:
                            break
                        self.wfile.write(chunk)
                self.close_connection = True
            except (OSError, http.client.HTTPException):
                self.close_connection = True
            finally:
                connection.close()
                pool.release(port)
            return

    def log_message(self, format_string: str, *args: object) -> None:
        return


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("--listen", default="0.0.0.0")
    parser.add_argument("--port", type=int, default=8000)
    parser.add_argument("--backends", default="8010,8011,8012,8013")
    args = parser.parse_args()

    ports = [int(port.strip()) for port in args.backends.split(",") if port.strip()]
    if not ports:
        parser.error("At least one backend port is required.")

    server = ThreadingHTTPServer((args.listen, args.port), ProxyHandler)
    server.daemon_threads = True
    server.backend_pool = BackendPool(ports)
    server.serve_forever()


if __name__ == "__main__":
    main()
