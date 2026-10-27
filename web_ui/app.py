"""A one-page UI for the order flow. It only serves HTML: the browser calls the services itself."""
import json
import os
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

CONFIG = {
    "orders": os.environ.get("ORDERS_URL", "http://localhost:8001"),
    "payments": os.environ.get("PAYMENTS_URL", "http://localhost:8003"),
}

# Read once at startup: restart the container after editing the page.
PAGE = Path(__file__).with_name("index.html").read_text(encoding="utf-8").replace("__CONFIG__", json.dumps(CONFIG)).encode()


class Handler(BaseHTTPRequestHandler):
    def do_GET(self):
        if self.path.split("?")[0] != "/":
            self.send_error(404)
            return
        self.send_response(200)
        self.send_header("Content-Type", "text/html; charset=utf-8")
        self.send_header("Content-Length", str(len(PAGE)))
        self.end_headers()
        self.wfile.write(PAGE)


if __name__ == "__main__":
    print("Web UI listening on port 8000", flush=True)
    ThreadingHTTPServer(("0.0.0.0", 8000), Handler).serve_forever()
