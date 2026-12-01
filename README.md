# Saga

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

**Saga Shop** is an example project, not a real shop, that presents the **Saga pattern (choreography)** with three PHP microservices: **orders**, **warehouse** and **payments**. The payment gateway is simulated and nothing is shipped.

It was created to test:

- the saga process, across services that share no transaction;
- compensation, when a step fails or takes too long;
- observability and monitoring: traces, metrics and logs;
- tracing the flow of events of one order;
- high load simulation: does every order still reach the right final state?

**How a choreographed saga works:** each service commits a local transaction in its own database and publishes an event. Others react on their own; there is no central coordinator and no commands. A failed step is undone by compensating actions. Services never call each other, only RabbitMQ.

**Stack:** Laravel 13 · Laravel Reverb · Symfony 8.1 · PHP 8.4 · RabbitMQ 4 · MySQL 8.4 · PostgreSQL 18 · OpenTelemetry · Grafana, Tempo, Loki, Prometheus · Python (web service) · Docker Compose

```mermaid
flowchart LR
    UI[service_web<br/>pages + load test] -->|HTTP| O & P
    O & P -.->|WebSocket| UI
    O[orders<br/>+ worker] <--> MQ((RabbitMQ))
    W[warehouse<br/>+ worker] <--> MQ
    P[payments<br/>+ worker] <--> MQ
    O --- ODB[(MySQL)]
    W --- WDB[(PostgreSQL)]
    P --- PDB[(PostgreSQL)]
    O & W & P -.->|OTLP| C[monitoring_collector] -.-> T[Tempo / Loki / Prometheus] -.-> G[Grafana]
```

## Quick start

Only Docker with Compose is needed. If your user or group ID is not 1000, first copy `.env.example` to `.env` and set `APP_UID` and `APP_GID`.

```bash
docker compose up -d --build --wait
```

Then open <http://localhost:8000>. The first start downloads images and dependencies, creates the Laravel `.env` files and runs the migrations.

## URLs and credentials

Defaults for local development only. All ports listen on `127.0.0.1`.

| Service | What | Address | Credentials |
|---|---|---|---|
| `service_web` | Web service | <http://localhost:8000> | none |
| `service_orders` | Orders API | <http://localhost:8001> | none |
| `service_warehouse` | Warehouse (info page only) | <http://localhost:8002> | none |
| `service_payments` | Payments API | <http://localhost:8003> | none |
| `monitoring_grafana` | Grafana | <http://localhost:8005> | no login needed; admin: `admin` / `grafana_secret` |
| `message_broker` | RabbitMQ management | <http://localhost:15672> | `saga` / `saga_secret` |
| `message_broker` | AMQP | `127.0.0.1:5672` | `saga` / `saga_secret` |
| `db_orders` | MySQL, database `orders` | `127.0.0.1:3306` | `orders` / `orders_secret`; root: `root` / `root_secret` |
| `db_warehouse` | PostgreSQL, database `warehouse` | `127.0.0.1:5433` | `warehouse` / `warehouse_secret` |
| `db_payments` | PostgreSQL, database `payments` | `127.0.0.1:5434` | `payments` / `payments_secret` |
| `websocket_orders` | WebSocket server | `ws://localhost:8011` | key `orders_ws_key`, secret `orders_ws_secret` |
| `websocket_payments` | WebSocket server | `ws://localhost:8013` | key `payments_ws_key`, secret `payments_ws_secret` |

Change ports and credentials in `.env` (see `.env.example`). Database credentials apply only when a volume is first created.

## Web service

| Page | Path | Contents |
|---|---|---|
| Introduction | `/` | Purpose, services diagram, event flow |
| README.md | `/readme` | This file |
| Dashboard | `/orders/dashboard` | Order and payment statistics |
| Create order | `/orders/create` | Create, read and pay one order. The payment ID may take a moment: read again |
| Orders list | `/orders/list/in-progress` | Live `CREATED` and `PENDING` orders and payments, with time left |
| Orders list | `/orders/list/all` | All orders: filters, paging, details; loads on demand |
| High load simulation | `/orders/high-load` | Runs the load test; results show only while it runs |
| Databases | `/databases` | Connection details for an IDE |

The menu also links to each service, RabbitMQ and Grafana.

- **Dashboard:** period from the last hour to all time. Counts, success rate, revenue, orders over time (UTC days, at most 90), failure causes, time to payable and paid, top products, payments. Load tests can be excluded from order figures only. Durations and products use the newest 1,000 orders. Optional refresh every 10 s.
- **Live updates:** Laravel Reverb (Pusher protocol), channels `orders` and `payments`. Messages: `snapshot` (newest 200 open records and `total`), `changed` (`record`, `total`), `snapshot-failed` (page retries after 3 s). Channels are public: origin checks stop other websites, not other programs, and records include customer names. If a server is down, the saga goes on.
- **Code:** `web_service/app.py` and `load_test.py` (standard library only); pages and menu in `web_service/resources/`. Restart `service_web` after editing.
- **Static pages:** Introduction, Databases and each service's `/` page are hand-written; update them when events, endpoints or defaults change.
- **CDN:** the README and Introduction pages need internet access for [marked](https://marked.js.org) and [Mermaid](https://mermaid.js.org); without it they show source text. If a README change does not show, run `docker compose up -d --force-recreate service_web`.

## Saga flow

```mermaid
flowchart TD
    START([POST /orders/create]) --> OC["orders: CREATED<br/>OrderCreated"]
    OC --> W["warehouse: reserve stock"]
    OC --> P["payments: create payment"]

    W -->|reserved| WOK[ReservationConfirmed]
    W -->|unknown product / no stock| WKO[ReservationFailed]
    P -->|created| POK[PaymentCreated]
    P -->|amount above limit| PKO[PaymentFailed]

    WOK & POK --> OP["orders: PENDING<br/>OrderPending"]
    WKO & PKO --> OF["orders: FAILED<br/>OrderFailed"]

    OP --> PAY([POST /payments/id/pay])
    PAY -->|declined| PR[PaymentRejected]
    PR -.->|stays PENDING, retry| PAY
    PAY -->|accepted| PA[PaymentAccepted]

    PA --> PAID["orders: PAID<br/>OrderPaid"]
    PAID --> SHIP{"warehouse:<br/>still available?"}
    SHIP -->|yes| SH[ReservationShipped]
    SH --> DONE["orders: OrderCompleted"]
    SHIP -->|no, about 5%| UN[ReservationUnavailable]
    UN --> OF

    T(["timeouts: CREATED 30 s,<br/>PENDING 60 s"]) -.-> OF
    OF --> COMP["compensation: release stock,<br/>cancel or refund payment"]
```

| Step | Compensation after `OrderFailed` |
|---|---|
| Stock reserved | Released (`ReservationCanceled`) |
| Payment created | Canceled (`PaymentCanceled`) |
| Payment accepted | Refunded (`PaymentRefunded`) |
| Products shipped | None: point of no return |

- Order statuses: `CREATED`, `PENDING`, `PAID`, `FAILED` (see `failure_reason`).
- Products ship only after `OrderPaid`, not on `PaymentAccepted`: the orders service alone decides between payment and timeout, so a timed-out order is refunded and never shipped.
- `OrderCompleted` is sent once the paid order has shipped; the status stays `PAID`.
- A late reply never revives a failed order.

## Events

JSON envelope: `event_id`, `event_type`, `version`, `order_id`, `timestamp`, `producer`, `data`, `traceparent`.

| Event | From | Consumed by | `data` |
|---|---|---|---|
| `OrderCreated` | orders | warehouse, payments | `customer_name`, `customer_email`, `products`, `delivery_price`, `total_price` |
| `OrderPending` | orders | payments | `payment_id` |
| `OrderFailed` | orders | warehouse, payments | `reason` |
| `OrderPaid` | orders | warehouse | none |
| `OrderCompleted` | orders | warehouse, payments (logged) | none |
| `ReservationConfirmed` | warehouse | orders | `products` |
| `ReservationFailed` | warehouse | orders | `reason` |
| `ReservationCanceled` | warehouse | orders (logged) | `products` |
| `ReservationShipped` | warehouse | orders | `products` |
| `ReservationUnavailable` | warehouse | orders | `products`, `reason` |
| `PaymentCreated` | payments | orders | `payment_id`, `amount`, `payment_url` |
| `PaymentFailed` | payments | orders | `reason` |
| `PaymentCanceled` | payments | orders (logged) | `payment_id` |
| `PaymentAccepted` | payments | orders | `payment_id`, `amount`, `payment_method`, `attempted_at` |
| `PaymentRejected` | payments | orders | as `PaymentAccepted`, plus `failure_reason` |
| `PaymentRefunded` | payments | orders (logged) | `payment_id`, `amount`, `reason` |

**Delivery:**

- Topic exchange `saga.events`, routing key = event type. Queues per service: `<service>.events`, `.events.retry`, `.events.dead`.
- At least once: `processed_events` deduplicates; `outbox_messages` is written with the state change and published with broker confirms.
- 5 attempts, 3 s apart, then dead-lettered. A failing `OrderCreated` also produces `ReservationFailed` or `PaymentFailed`.

## HTTP API

```bash
curl -X POST http://127.0.0.1:8001/orders/create -H 'Content-Type: application/json' -d '{"customer_name":"Jane Doe","customer_email":"jane@example.com","products":[{"product":"mouse","count":2,"unit_price":19.99}],"delivery_price":10,"total_price":49.98}'
```

```bash
curl http://127.0.0.1:8001/orders/ORDER_ID
```

```bash
curl -X POST http://127.0.0.1:8003/payments/PAYMENT_ID/pay -H 'Content-Type: application/json' -d '{"amount":49.98,"payment_method":"card"}'
```

| Endpoint | Responses and parameters |
|---|---|
| `POST /orders/create` | 201; 422 invalid, e.g. `total_price` is not lines plus delivery |
| `GET /orders/{id}` | 200 with `payment.payment_url`; 404 |
| `GET /orders/all` | 200, newest first, with `meta`; 422. Optional: `page`, `per_page` (5, 10, 20, 50, 100), `order_id`, `customer_name`, `customer_email`, `status`, `total_min`, `total_max`, `created_from`, `created_to`, `exclude_load_tests` |
| `GET /orders/stats` | 200; 422. Optional: `period` (`1h`, `24h`, `7d`, `30d`, `all`), `exclude_load_tests` |
| `GET /orders?limit=N` | 200: newest open orders (N 1–100) and `total` |
| `GET /payments?limit=N` | 200: newest open payments (N 1–100) and `total` |
| `GET /payments/stats` | 200; 422. Optional: `period` |
| `POST /payments/{id}/pay` | 200 accepted; 402 declined, retry; 404; 409 not payable now; 422 |

- Payment methods: `card`, `blik`, `bank_transfer`.
- Stock: 10 `laptop`, 20 `monitor`, 50 `keyboard`, 100 `mouse`, practically unlimited `load-test-item`. Other products fail.
- Orders above `PAYMENT_MAX_AMOUNT` (10000) fail; `PAYMENT_SUCCESS_RATE` (95%) of attempts are accepted.

## Monitoring

Grafana opens on the **Saga overview** dashboard: request and event rates, durations, errors, queue depths, dead letters, latest requests and events, and logs.

**Follow one order:** enter its ID at the top, then click a trace ID. One trace covers a request and all events it causes (carried in `traceparent`). Payment is a separate request, so a separate trace; the order ID links them. New traces take a moment to appear.

| Container | Role |
|---|---|
| `monitoring_collector` | OpenTelemetry Collector: receives traces and logs, derives metrics from spans, scrapes queue depths |
| `monitoring_tempo` | Traces |
| `monitoring_loki` | Logs |
| `monitoring_prometheus` | Metrics |
| `monitoring_grafana` | Dashboards (config in `observability/`) |

Every API request (except `/up`) and event is recorded; web service pages are not traced. Telemetry is lost when its containers are removed. An empty `OTEL_EXPORTER_OTLP_ENDPOINT` disables it.

## Load testing

Use the High load simulation page, or:

```bash
docker compose exec service_web python load_test.py --orders 2000 --concurrency 100
```

Virtual customers create, wait, pay and wait for `PAID`; some deliberately fail to exercise compensation. `error`, `timed out` or `wrong state` outcomes mean the saga is broken (non-zero exit). Test orders stay in the databases.

Reference (16 cores, WSL2, 2000 orders, 100 concurrent): all correct, ~240 requests/s, 16 orders/s, median 3.3 s to `PENDING`. Telemetry is costly: in an 800-order test, disabling it raised 16 to 24 orders/s.

## Architecture

Containers per service: `service_<name>` (HTTP), `worker_<name>` (migrations, publishing, consuming) and, for orders and payments, `websocket_<name>`. Databases and RabbitMQ use named volumes.

**Networks:** each service has its own database, broker and telemetry networks (`<name>_internal_network`, `_broker_network`, `_telemetry_network`); orders and payments also share a `_web_network` with `service_web`. No two services share a network. "Internal" does not set Docker's `internal: true`.

| Code | `orders_service`, `payments_service` | `warehouse_service` |
|---|---|---|
| Messaging (identical in all three) | `app/Messaging/` | `src/Messaging/` |
| Event handling | `app/Services/SagaEventHandler.php` | `src/Reservation/SagaEventHandler.php` |
| Telemetry (`Telemetry.php` identical) | `app/Telemetry/`, `app/Http/Middleware/` | `src/Telemetry/` |
| Database adapters | `app/Infrastructure/` | `src/Infrastructure/` |
| HTTP | `routes/api.php`, `app/Http/` | `src/Controller/` |

| Decision | Reason |
|---|---|
| Broker-only communication, one database per service | Project requirement |
| Separate broker and telemetry networks | Shared ones would let services reach each other |
| Ports bound to `127.0.0.1`, databases included | Local tools can connect; costs some isolation |
| Browser calls the APIs (CORS) | The web service stays out of the saga |
| No YAML anchors in Compose | Project preference for explicit definitions |
| `php-amqplib` and plain JSON | Laravel and Symfony queue formats do not interoperate |
| Transactional outbox, processed events | No lost or doubly applied events |
| Every service declares the whole topology | Events published before a consumer starts are kept |
| Pay only after `OrderPending` | Never pay for an order that may fail to reserve |
| Money in integer cents | No rounding errors |
| OpenTelemetry Collector, metrics from spans | Vendor-neutral; short-lived PHP cannot hold counters |
| Hand-placed spans | No extra extension; names follow the saga |
| `monitoring-collector` alias with a hyphen | The PHP exporter rejects underscores in host names |
| PHP built-in servers, own Dockerfiles, container entrypoint | Simple local development, one-command start |
| Warehouse worker runs with `--no-debug` | Debug mode ran out of memory under load |
| Doctrine DBAL without ORM | A few row-locking queries are enough |
| CDN scripts are version-pinned and integrity-checked | No third-party code in the repository |
| `warehouse_service/.env` and `.env.dev` committed | Symfony convention, development values only |
| No Node, Vite or unused Laravel skeleton files | Keep only what is used |
| Tests force SQLite in Laravel `phpunit.xml` | Never run against development data |

## Development

Code is mounted into the containers: HTTP changes apply at once, workers and WebSocket servers need a restart.

```bash
docker compose restart worker_orders worker_payments worker_warehouse websocket_orders websocket_payments
```

Tests (replace `service_orders` with `service_payments`):

```bash
docker compose exec service_orders php artisan test
```

```bash
docker compose exec service_warehouse composer test
```

Code style and static analysis (any service; Pint is Laravel only):

```bash
docker compose exec service_orders vendor/bin/pint --test
```

```bash
docker compose exec service_orders composer lint
```

```bash
docker compose exec service_orders composer analyse
```

Database shell, logs and stop (data is kept):

```bash
docker compose exec db_warehouse psql -U warehouse
```

```bash
docker compose logs -f worker_orders worker_warehouse worker_payments
```

```bash
docker compose down
```

**Configuration:** `docker-compose.yml` sets each container's environment, which overrides the Laravel `.env` files; `.env.example` lists what you can change, including timeouts, payment limits and `PRODUCT_UNAVAILABLE_RATE`.

**CI** (`.github/workflows/ci.yml`): tests, Pint, PHP_CodeSniffer, PHPStan (level 5) and a check that shared code is identical.

## Status

**Done:** saga with compensation, timeouts, retries and dead letters; monitoring; load testing; live updates; dashboard; tests and CI.

**Not done:** authentication, alerting, tests of the worker's retry, dead-letter and reconnect paths. CI has not yet run on GitHub.

**Known limitations:**

- No authentication; Grafana is editable without login; debug mode exposes stack traces.
- With Docker Desktop, containers can reach other services and databases through `host.docker.internal`; only credentials protect the databases.
- All services share one RabbitMQ account and virtual host.
- A database outage over ~15 s during event handling dead-letters the event.
- One worker per service (more would publish events twice); one WebSocket server per service.
- A down WebSocket server slows order and payment changes by about 1 s; open pages miss those changes until reloaded.
- Messaging code is duplicated in three services.
- Both Laravel apps use the same session cookie name.
- No `intl` extension: some `artisan` commands, such as `db:show`, fail.
- Symfony 8.1 maintenance ends in January 2027.

**Next steps:** FrankenPHP or PHP-FPM with config caching; `protobuf` extension; `SKIP LOCKED` outbox and more workers; alerts and a dead-letter replay process; worker tests; authentication and rate limiting; pruning of `outbox_messages` and `processed_events`.
