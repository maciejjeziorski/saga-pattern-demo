"""The web UI: the order pages, and the control of the load test.

The order page (/) calls the services from the browser. The load test (/load)
runs here, in this container, and calls the services itself.
"""
import json
import os
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

from load_test import LoadTest, Settings

CONFIG = {
    "orders": os.environ.get("ORDERS_URL", "http://localhost:8001"),
    "payments": os.environ.get("PAYMENTS_URL", "http://localhost:8003"),
    "grafana": os.environ.get("GRAFANA_URL", "http://localhost:8005"),
}


def page(name):
    html = Path(__file__).with_name(name).read_text(encoding="utf-8")
    return html.replace("__CONFIG__", json.dumps(CONFIG)).encode()


# Read once at startup: restart the container after editing a page.
PAGES = {"/": page("index.html"), "/open": page("open.html"), "/load": page("load.html")}

current = None  # the latest load test; only one runs at a time
lock = threading.Lock()


class Handler(BaseHTTPRequestHandler):
    def do_GET(self):
        path = self.path.split("?")[0]
        if path in PAGES:
            self.reply(200, PAGES[path], "text/html; charset=utf-8")
        elif path == "/load/status":
            self.json(200, current.report() if current else None)
        else:
            self.send_error(404)

    def do_POST(self):
        global current
        # Requiring JSON stops other websites from starting a test through the
        # visitor's browser: such a request needs a CORS preflight, which fails.
        if self.headers.get("Content-Type") != "application/json":
            self.send_error(415)
            return
        if self.path == "/load/start":
            try:
                length = min(int(self.headers.get("Content-Length", 0)), 10_000)
                settings = Settings.from_dict(json.loads(self.rfile.read(length)))
            except (ValueError, TypeError) as error:
                self.json(422, {"error": str(error)})
                return
            with lock:
                if current and current.running:
                    self.json(409, {"error": "A load test is already running."})
                    return
                current = LoadTest(settings)
                current.start()
            self.json(202, current.report())
        elif self.path == "/load/stop":
            if current:
                current.stop()
            self.json(202, current.report() if current else None)
        else:
            self.send_error(404)

    def json(self, status, data):
        self.reply(status, json.dumps(data).encode(), "application/json")

    def reply(self, status, body, content_type):
        self.send_response(status)
        self.send_header("Content-Type", content_type)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, format, *args):
        # The page polls the status every second; that would drown the log.
        if "/load/status" not in self.path:
            super().log_message(format, *args)


if __name__ == "__main__":
    print("Web UI listening on port 8000", flush=True)
    ThreadingHTTPServer(("0.0.0.0", 8000), Handler).serve_forever()
