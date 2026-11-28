"""The Web Service: the order pages, the control of the load test and the README.

The order pages (/orders/create and /orders/list) and the dashboard
(/orders/dashboard) call the services from the browser. The load test
(/orders/high-load) runs here, in this container, and calls the services itself.
The introduction (/) is the home page. The README page (/readme) renders the project's README.md in the browser. The
databases page (/databases) is static text: how to connect to the databases.
"""
import json
import os
import threading
from html import escape
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

from load_test import LoadTest, Settings

CONFIG = {
    "orders": os.environ.get("ORDERS_URL", "http://localhost:8001"),
    "payments": os.environ.get("PAYMENTS_URL", "http://localhost:8003"),
    "ordersSocket": os.environ.get("ORDERS_WS_URL", "ws://localhost:8011/app/orders_ws_key"),
    "paymentsSocket": os.environ.get("PAYMENTS_WS_URL", "ws://localhost:8013/app/payments_ws_key"),
    "warehouse": os.environ.get("WAREHOUSE_URL", "http://localhost:8002"),
    "grafana": os.environ.get("GRAFANA_URL", "http://localhost:8005"),
    "rabbitmq": os.environ.get("RABBITMQ_UI_URL", "http://localhost:15672"),
}


# The pages and their shared menu.
RESOURCES = Path(__file__).with_name("resources")


def read(name):
    return (RESOURCES / name).read_text(encoding="utf-8")


def page(name, path):
    """A page with the shared menu, in which the link to its own path is marked."""
    nav = read("nav.html")
    for key, url in CONFIG.items():
        nav = nav.replace(f"__{key.upper()}__", escape(url))
    nav = nav.replace(f'href="{path}"', f'href="{path}" aria-current="page"')
    html = read(name).replace("__NAV__", nav)
    return html.replace("__CONFIG__", json.dumps(CONFIG)).encode()


# Mounted by docker-compose.yml; the default suits running outside a container.
README = Path(os.environ.get("README_PATH", Path(__file__).parent.parent / "README.md"))

# Read once at startup: restart the container after editing a page.
FILES = {"/": "introduction.html", "/orders/dashboard": "dashboard.html", "/orders/create": "create-order.html",
         "/orders/list": "orders-list.html", "/orders/high-load": "high-load-simulation.html", "/databases": "databases.html", "/readme": "readme.html"}
PAGES = {path: page(name, path) for path, name in FILES.items()}
# Each tab of the orders list has an address of its own; the page shows the tab named by it.
PAGES.update(dict.fromkeys(("/orders/list/in-progress", "/orders/list/all"), PAGES["/orders/list"]))

current = None  # the latest load test; only one runs at a time
lock = threading.Lock()


class Handler(BaseHTTPRequestHandler):
    def do_GET(self):
        path = self.path.split("?")[0]
        if path in PAGES:
            self.reply(200, PAGES[path], "text/html; charset=utf-8")
        elif path == "/readme.md":
            # Read on every request, so edits show without a restart.
            try:
                self.reply(200, README.read_bytes(), "text/markdown; charset=utf-8")
            except OSError:
                self.send_error(404)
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
    print("Web Service listening on port 8000", flush=True)
    ThreadingHTTPServer(("0.0.0.0", 8000), Handler).serve_forever()
