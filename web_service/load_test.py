"""Load test: many virtual customers drive complete orders through the saga.

Each customer creates an order, waits until it can be paid, pays, and waits until
it is PAID (or FAILED and refunded, when the paid goods are unavailable). Some orders are made
to fail on purpose, to exercise compensation.
Every order is checked against the final state it should reach.

Used by the web page /load, or from a terminal:

    docker compose exec service_web python load_test.py --orders 500 --concurrency 20
"""
import argparse
import json
import os
import random
import threading
import time
import urllib.error
import urllib.request
from collections import Counter
from dataclasses import asdict, dataclass, fields

ORDERS_API = os.environ.get("ORDERS_INTERNAL_URL", "http://localhost:8001")
PAYMENTS_API = os.environ.get("PAYMENTS_INTERNAL_URL", "http://localhost:8003")

REQUEST_TIMEOUT = 30
POLL_INTERVAL = 0.5
PAYMENT_ATTEMPTS = 3


@dataclass
class Settings:
    orders: int = 100
    concurrency: int = 10
    out_of_stock_percent: int = 5  # ordering an unknown product
    over_limit_percent: int = 5  # an amount the payment service refuses
    pay: bool = True
    saga_timeout: int = 15  # seconds to wait for each step of an order

    LIMITS = {
        "orders": (1, 100_000),
        "concurrency": (1, 200),
        "out_of_stock_percent": (0, 100),
        "over_limit_percent": (0, 100),
        "saga_timeout": (1, 600),
    }

    @classmethod
    def from_dict(cls, data):
        """Raises ValueError for unknown or out-of-range settings."""
        if not isinstance(data, dict) or set(data) - {f.name for f in fields(cls)}:
            raise ValueError("Unknown setting.")
        settings = cls(**data)
        for name, (low, high) in cls.LIMITS.items():
            value = getattr(settings, name)
            if type(value) is not int or not low <= value <= high:
                raise ValueError(f"{name} must be a whole number from {low} to {high}.")
        if type(settings.pay) is not bool:
            raise ValueError("pay must be true or false.")
        if settings.out_of_stock_percent + settings.over_limit_percent > 100:
            raise ValueError("The two failure percentages add up to more than 100.")
        return settings


def percentile(ordered, share):
    return ordered[min(len(ordered) - 1, int(share * len(ordered)))]


class LoadTest:
    """One run. start() returns at once; report() can be called at any time."""

    def __init__(self, settings):
        self.settings = settings
        self._lock = threading.Lock()
        self._stop = threading.Event()
        self._remaining = settings.orders
        self._latencies = {}  # operation -> milliseconds
        self._statuses = Counter()
        self._outcomes = Counter()
        self._problems = []
        self._started = time.monotonic()
        self._finished = None
        self._threads = []

    def start(self):
        count = min(self.settings.concurrency, self.settings.orders)
        self._threads = [threading.Thread(target=self._customer, daemon=True) for _ in range(count)]
        for thread in self._threads:
            thread.start()
        threading.Thread(target=self._wait, daemon=True).start()

    def stop(self):
        self._stop.set()

    @property
    def running(self):
        return self._finished is None

    def _wait(self):
        for thread in self._threads:
            thread.join()
        self._finished = time.monotonic()

    def _customer(self):
        while not self._stop.is_set():
            with self._lock:
                if self._remaining == 0:
                    return
                self._remaining -= 1
            try:
                outcome, problem = self._order()
            except Exception as error:  # one broken order must not end the run
                outcome, problem = "error", f"{type(error).__name__}: {error}"
            with self._lock:
                self._outcomes[outcome] += 1
                if problem and len(self._problems) < 20:
                    self._problems.append(problem)

    def _order(self):
        """Runs one order. Returns (outcome, problem or None)."""
        scenario = random.choices(
            ["success", "out_of_stock", "over_limit"],
            weights=[
                100 - self.settings.out_of_stock_percent - self.settings.over_limit_percent,
                self.settings.out_of_stock_percent,
                self.settings.over_limit_percent,
            ],
        )[0]
        product = "no-such-product" if scenario == "out_of_stock" else "load-test-item"
        price_cents = 2_000_000 if scenario == "over_limit" else random.randint(100, 5000)
        count = random.randint(1, 3)
        total = (count * price_cents + 1000) / 100

        status, order = self._request("create order", f"{ORDERS_API}/orders/create", {
            "customer_name": "Load Test",
            "customer_email": "load@example.com",
            "products": [{"product": product, "count": count, "unit_price": price_cents / 100}],
            "delivery_price": 10,
            "total_price": total,
        })
        if status != 201:
            return "error", f"create order: HTTP {status}"
        order_id = order["order_id"]
        created = time.monotonic()

        order = self._wait_for(order_id, {"PENDING", "FAILED"})
        if order is None:
            return self._unfinished(order_id, "PENDING or FAILED")
        self._record("saga: created to decided", created)

        expected = "PENDING" if scenario == "success" else "FAILED"
        if order["status"] != expected:
            return "wrong state", f"{order_id}: {scenario} order is {order['status']}, expected {expected}"
        if expected == "FAILED":
            return "failed as intended", None
        if not self.settings.pay:
            return "left unpaid", None

        url = f"{PAYMENTS_API}/payments/{order['payment']['payment_id']}/pay"
        for _ in range(PAYMENT_ATTEMPTS):
            # OrderPending may not have reached the payments service yet: 409, so try again.
            deadline = time.monotonic() + self.settings.saga_timeout
            while True:
                status, _body = self._request("pay", url, {"amount": total, "payment_method": "card"})
                if status != 409 or time.monotonic() > deadline or self._stop.is_set():
                    break
                self._stop.wait(POLL_INTERVAL)
            if status != 402:
                break
        if status == 402:
            return "declined every time", None
        if status != 200:
            return "error", f"{order_id}: pay: HTTP {status}"

        paid = time.monotonic()
        final = self._wait_for(order_id, {"PAID", "FAILED"})
        if final is None:
            return self._unfinished(order_id, "PAID or FAILED")
        self._record("saga: payment to final state", paid)
        if final["status"] == "FAILED":
            # Paid goods can turn out to be unavailable: the order is cancelled and the payment refunded.
            return "failed after payment", None
        return "paid", None

    def _unfinished(self, order_id, expected):
        if self._stop.is_set():
            return "stopped", None
        return "timed out", f"{order_id}: not {expected} after {self.settings.saga_timeout}s"

    def _wait_for(self, order_id, states):
        deadline = time.monotonic() + self.settings.saga_timeout
        while time.monotonic() < deadline and not self._stop.is_set():
            status, order = self._request("get order", f"{ORDERS_API}/orders/{order_id}")
            if status == 200 and order["status"] in states:
                return order
            self._stop.wait(POLL_INTERVAL)
        return None

    def _request(self, operation, url, body=None):
        """Returns (HTTP status, decoded body); status 0 means no response."""
        request = urllib.request.Request(
            url,
            data=None if body is None else json.dumps(body).encode(),
            headers={"Accept": "application/json", "Content-Type": "application/json"},
        )
        started = time.monotonic()
        try:
            with urllib.request.urlopen(request, timeout=REQUEST_TIMEOUT) as response:
                status, payload = response.status, json.load(response)
        except urllib.error.HTTPError as error:
            status, payload = error.code, None
        except (OSError, ValueError):
            status, payload = 0, None
        self._record(operation, started)
        with self._lock:
            self._statuses[f"{operation}: {status or 'no response'}"] += 1
        return status, payload

    def _record(self, operation, started):
        with self._lock:
            self._latencies.setdefault(operation, []).append((time.monotonic() - started) * 1000)

    def report(self):
        with self._lock:
            elapsed = (self._finished or time.monotonic()) - self._started
            latencies = {name: sorted(values) for name, values in self._latencies.items()}
            outcomes = dict(self._outcomes)
            statuses = dict(sorted(self._statuses.items()))
            problems = list(self._problems)
        done = sum(outcomes.values())
        requests = sum(statuses.values())
        return {
            "running": self.running,
            "settings": asdict(self.settings),
            "seconds": round(elapsed, 1),
            "orders_finished": done,
            "orders_per_second": round(done / elapsed, 1) if elapsed else 0,
            "requests": requests,
            "requests_per_second": round(requests / elapsed, 1) if elapsed else 0,
            "outcomes": outcomes,
            "statuses": statuses,
            "latency_ms": {
                name: {
                    "count": len(values),
                    "p50": round(percentile(values, 0.50)),
                    "p95": round(percentile(values, 0.95)),
                    "p99": round(percentile(values, 0.99)),
                    "max": round(values[-1]),
                }
                for name, values in sorted(latencies.items())
            },
            "problems": problems,
        }


def main():
    defaults = Settings()
    parser = argparse.ArgumentParser(description="Load test the order saga.")
    parser.add_argument("--orders", type=int, default=defaults.orders)
    parser.add_argument("--concurrency", type=int, default=defaults.concurrency)
    parser.add_argument("--out-of-stock-percent", type=int, default=defaults.out_of_stock_percent)
    parser.add_argument("--over-limit-percent", type=int, default=defaults.over_limit_percent)
    parser.add_argument("--no-pay", dest="pay", action="store_false")
    parser.add_argument("--saga-timeout", type=int, default=defaults.saga_timeout)

    test = LoadTest(Settings.from_dict(vars(parser.parse_args())))
    test.start()
    try:
        while test.running:
            time.sleep(1)
            report = test.report()
            print(f"{report['orders_finished']}/{test.settings.orders} orders, "
                  f"{report['requests_per_second']} requests/s", flush=True)
    except KeyboardInterrupt:
        test.stop()
    report = test.report()
    print(json.dumps(report, indent=2))
    # A non-zero exit lets scripts and CI notice a broken saga.
    raise SystemExit(any(report["outcomes"].get(bad) for bad in ("error", "timed out", "wrong state")))


if __name__ == "__main__":
    main()
