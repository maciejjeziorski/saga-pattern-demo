# Saga

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

A choreographed **saga** across three PHP microservices, each with its own database, that communicate only through RabbitMQ. It includes end-to-end tracing, logs and metrics, and a load test that checks every order reaches the right final state.

**Stack:** Laravel 13 · Laravel Reverb · Symfony 8.1 · PHP 8.4 · RabbitMQ 4 · MySQL 8.4 · PostgreSQL 18 · OpenTelemetry · Grafana, Tempo, Loki, Prometheus · Docker Compose

```mermaid
flowchart LR
    UI[web_ui<br/>pages + load test] -->|HTTP| O & P
    O & P -.->|WebSocket: open orders and payments| UI
    O[orders_service<br/>+ worker] <--> MQ((RabbitMQ))
    W[warehouse_service<br/>+ worker] <--> MQ
    P[payments_service<br/>+ worker] <--> MQ
    O --- ODB[(MySQL)]
    W --- WDB[(PostgreSQL)]
    P --- PDB[(PostgreSQL)]
    O & W & P -.->|OTLP| C[observability_collector] -.-> T[Tempo / Loki / Prometheus] -.-> G[Grafana :8005]
```

## Quick start

You need Docker with Compose. Nothing else has to be installed.

```bash
docker compose up -d --build --wait
```

The first start downloads the images and PHP dependencies, creates the Laravel `.env` files and runs the migrations.

| Open | URL |
|---|---|
| Web UI | <http://localhost:8000> |
| Dashboard | <http://localhost:8000/orders/dashboard> |
| Load test | <http://localhost:8000/orders/high-load> |
| This README | <http://localhost:8000/readme> |
| Monitoring (Grafana) | <http://localhost:8005> |
| RabbitMQ (`saga` / `saga_secret`) | <http://localhost:15672> |

If your user or group ID is not 1000, first copy `.env.example` to `.env` and set `APP_UID` and `APP_GID`.

## Observability

Grafana on port 8005 opens on the **Saga overview** dashboard, without a login. It shows:

- request and event rates, durations and errors, queue depths and dead-lettered messages;
- a list of the latest **requests** and of the latest **events** published and consumed;
- the **logs** of all services.

Enter an order ID at the top to follow one order. Clicking a trace ID shows its path through the services: the request, then every event published and consumed because of it. A payment is a request of its own, so it has its own trace; the order ID links the two.

| Part | Role |
|---|---|
| `observability_collector` (OpenTelemetry Collector) | Receives traces and logs, derives metrics from the spans, scrapes queue depths from RabbitMQ |
| `observability_tempo` | Traces |
| `observability_loki` | Logs |
| `observability_prometheus` | Metrics |
| `observability_grafana` | Dashboard, provisioned from `observability/grafana/` |

Every HTTP request (except the `/up` health checks) of the three services and every event is recorded; nothing is sampled out. The `web_ui` pages themselves are not traced. Traces carry the trace context in the event's `traceparent` field. Telemetry data is not kept in volumes: it is lost when its containers are removed.

## Load testing

Use <http://localhost:8000/orders/high-load>, or a terminal:

```bash
docker compose exec app_web_ui python load_test.py --orders 2000 --concurrency 100
```

Each virtual customer creates an order, waits until it is payable, pays, and waits for `PAID`. A configurable share orders an unknown product or exceeds the payment limit, to exercise compensation. The report lists order outcomes, response codes and latency percentiles. `error`, `timed out` and `wrong state` outcomes mean the saga is broken, and make the command exit with a non-zero status.

The load test orders `load-test-item`, which has practically unlimited stock. Test orders stay in the databases.

Reference run on one 16-core development machine (WSL2), 2000 orders with 100 concurrent customers: all orders ended in the right state, about 240 requests/s and 16 orders/s, median 3.3 s from creation to `PENDING`. The CPU of `orders_service`, which serves the status polling, was the busiest part.

Telemetry is not free. In an 800-order comparison, disabling it raised throughput from 16 to 24 orders/s and lowered the median order read from 30 ms to 11 ms, because PHP serialises and sends the spans after each request. To compare, set `OTEL_EXPORTER_OTLP_ENDPOINT` to an empty value.

## Current status

**Done:** the order saga with idempotent consumers, retries and dead-letter queues; compensation, including refunds; timeouts for unconfirmed and unpaid orders; observability; load testing; live updates of the orders list over WebSockets; a dashboard of order and payment statistics; tests and CI.

**Not done:** authentication; alerting on dead-lettered messages; automated tests for the worker's retry, dead-letter and reconnect paths. The CI workflow has not yet run on GitHub.

## Services

| Service | Role | Technology | Host access |
|---|---|---|---|
| `app_orders` | Application | Laravel 13 | <http://127.0.0.1:8001> |
| `app_warehouse` | Application | Symfony 8.1 | <http://127.0.0.1:8002> |
| `app_payments` | Application | Laravel 13 | <http://127.0.0.1:8003> |
| `websocket_orders` | WebSocket server of `app_orders` | Laravel Reverb | `127.0.0.1:8011` |
| `websocket_payments` | WebSocket server of `app_payments` | Laravel Reverb | `127.0.0.1:8013` |
| `db_orders` | Database of `app_orders` | MySQL 8.4 | `127.0.0.1:3306` |
| `db_warehouse` | Database of `app_warehouse` | PostgreSQL 18 | `127.0.0.1:5433` |
| `db_payments` | Database of `app_payments` | PostgreSQL 18 | `127.0.0.1:5434` |
| `message_broker` | Broker and web UI | RabbitMQ 4 | `127.0.0.1:5672`, UI at <http://127.0.0.1:15672> |
| `app_web_ui` | Order pages, load test and README page | Python standard library | <http://127.0.0.1:8000> |
| `observability_grafana` | Observability dashboard | Grafana 13 | <http://127.0.0.1:8005> |

`/` on each service shows a page with its name, endpoints and events. The pages are static text: update them when the endpoints or events change. They are `resources/views/home.blade.php` in the Laravel services and `templates/home.html.twig` in `warehouse_service`.

## How it works

Each application service is on two networks of its own:

| Service | Database network | Broker network |
|---|---|---|
| `app_orders` | `orders_internal_network` | `orders_broker_network` |
| `app_warehouse` | `warehouse_internal_network` | `warehouse_broker_network` |
| `app_payments` | `payments_internal_network` | `payments_broker_network` |

`message_broker` joins all three broker networks. Each application also has its own network to the `observability_collector`, and `orders_service` and `payments_service` each have one to `app_web_ui`. No two application services share a network.

"Internal" in a network name means private to one service. These networks do not set Docker's `internal: true` option, so outbound access is not blocked.

Each service runs containers from one image: `app_<name>` serves HTTP, and `worker_<name>` runs the migrations, publishes events and consumes them. Orders and payments also have `websocket_<name>`, on their database network, which their other two containers send changes to; it reads their database. Data is kept in a named volume for each database and for RabbitMQ.

## Web UI

<http://localhost:8000> has seven pages, linked in a sidebar menu (on a narrow screen, the menu is above the page): **Introduction**, **README.md**, **Orders** (**Dashboard**, **Create order**, **Orders list** and **High load simulation**), **Microservices** (**Databases**, **Payments service**, **Warehouse service**, **Orders service**, **Message broker** and **Monitoring**). The service links, **Message broker** (RabbitMQ) and **Monitoring** (Grafana) open in a new tab; the message broker asks for the broker's user name and password. **Introduction** (`/`), the home page, explains the purpose of the project and the saga, with diagrams of the services and the event flow. It is static text: update it when the events change. Its diagrams are drawn by Mermaid from the jsDelivr CDN; without internet access their source is shown. **Create order** (`/orders/create`) has four sections: create an order (the form starts with random data, and **Clear & repopulate form** generates a new set), read its details, pay for it, and a note to read the details again to see the result; the order ID, payment ID and amount are filled in from the responses. **Orders list** (`/orders/list`) has two tabs, each with its own address: `/orders/list/in-progress` (shown for `/orders/list`) and `/orders/list/all`. **In progress** is a live preview of the orders and payments in progress, with their full IDs. Its data arrives and updates over WebSockets (see [Live updates](#live-updates)), which connect as soon as the page is displayed, on either tab. A label says **WebSocket connecting…**, **WebSocket connected** or **WebSocket not working** (with the reason as its tooltip). The dot beside it blinks at every WebSocket message received and turns red while not working. Each table shows at most 20 rows by default; a limit selector under it offers 5, 10, 20, 50 or 100. It lists only `CREATED` or `PENDING` work, with the time left before cancellation; finished orders, paid or failed, are not shown. **All orders** is a table of every order, newest first, with filters by part of the order ID, customer name or email, and by status, total and creation date, and an option to exclude load test orders (those of `load@example.com`). **View** on a row opens a pop-up with all details of the order, which are requested only then. The table shows 5, 10, 20 (default), 50 or 100 orders per page. It does not update live: it loads when the page is opened on that tab or the tab is first shown, and on each search or page change. **Dashboard** (`/orders/dashboard`) shows statistics (see [Dashboard](#dashboard)). **High load simulation** (`/orders/high-load`) runs the load test. It requests the status only while a test is running; opening the page later does not show the results of a finished test. **README.md** (`/readme`) shows this file, including its diagrams. **Databases** (`/databases`) lists the three databases with their default ports and credentials, and recommends entering them in an IDE. It is static text: update it when those defaults change. Right after creating an order, the payment ID may not be there yet; get the details again.

On this page the browser calls `orders_service` and `payments_service` directly, which allow its origin through `config/cors.php`. The load test runs inside the `app_web_ui` container and calls them over their `_web_network`s.

The service is `web_ui/app.py` (server), `load_test.py`, the pages `introduction.html`, `index.html`, `open.html`, `dashboard.html`, `load.html`, `databases.html` and `readme.html`, and their shared menu `nav.html`. The server uses only Python's standard library. Restart `app_web_ui` after editing it.

The README page renders the Markdown in the browser with [marked](https://marked.js.org) and [Mermaid](https://mermaid.js.org), loaded from the jsDelivr CDN, so it needs internet access. Without it, the page shows the plain text. A change to `README.md` shows on reload; if it does not (some editors replace the file, which a single-file mount does not follow), recreate the container with `docker compose up -d --force-recreate app_web_ui`. A plain restart can fail to start it after such a replacement.

### Dashboard

<http://localhost:8000/orders/dashboard> shows figures about the orders created in the last hour, 24 hours, 7 days, 30 days or all time (the default):

- numbers of all, completed (`PAID`), failed and unfinished orders, the success rate, revenue, average order value and the value of orders not completed;
- orders over time by their status now, per minute, hour or day (UTC days; all time shows at most the last 90);
- why orders failed;
- median and 95th percentile of the time until an order is payable and until it is paid;
- the most ordered products;
- payments by status, money collected and refunded, and payment attempts by method.

Load test orders can be left out of the order figures, but not of the payment figures: `payments_service` does not know which orders they are. Durations and products come from the newest 1,000 orders of the selection; everything else counts all of it. The figures are computed from the databases on each request. The page loads them when opened, on **Refresh** or a filter change, and every 10 seconds if that is switched on. The browser asks the two services separately, so one that is down does not hide the figures of the other.

### Live updates

The **In progress** tab gets all its data over WebSockets and makes no HTTP API requests. Each of `websocket_orders` (port 8011) and `websocket_payments` (port 8013) runs [Laravel Reverb](https://laravel.com/docs/reverb) and speaks the Pusher protocol on the channel `orders` or `payments`:

| Message | When | `data` |
|---|---|---|
| `snapshot` | Sent to one browser when it subscribes; the server reads the database | `records` (the newest 200 `CREATED` or `PENDING`), `total` |
| `changed` | Sent to all subscribers after a transaction that created a record or changed its status commits | `record`, `total` |
| `snapshot-failed` | The database could not be read; the page subscribes again after 3 s | none |

The page keeps the list itself: it adds and updates records from `changed`, and removes finished ones. It subscribes again, for a new `snapshot`, after reconnecting, or when so many records have finished that it holds fewer than it should show.

The channels are public. The WebSocket servers accept browsers only from the web UI's origins, but other programs can send any origin, so anyone who can reach the ports can read the open records, including customer names. If a server is down, the saga goes on and a warning is logged for each unsent change, but each such change takes about a second longer while the connection attempt times out. A change that could not be sent is missing from open pages until they subscribe again (reload the page).

## HTTP API

Create an order:

```bash
curl -X POST http://127.0.0.1:8001/orders/create -H 'Content-Type: application/json' -d '{"customer_name":"Jane Doe","customer_email":"jane@example.com","products":[{"product":"mouse","count":2,"unit_price":19.99}],"delivery_price":10,"total_price":49.98}'
```

Read it, replacing `ORDER_ID`:

```bash
curl http://127.0.0.1:8001/orders/ORDER_ID
```

Pay it, using `payment.payment_url` from the response above:

```bash
curl -X POST http://127.0.0.1:8003/payments/PAYMENT_ID/pay -H 'Content-Type: application/json' -d '{"amount":49.98,"payment_method":"card"}'
```

| Endpoint | Responses |
|---|---|
| `POST /orders/create` | 201 with the order; 422 for invalid input, including a `total_price` that is not the sum of the lines plus delivery |
| `GET /orders/{id}` | 200; 404 |
| `GET /orders/all` | 200 with one page of all orders, newest first, and `meta` (`current_page`, `last_page`, `per_page`, `total`). Optional: `page`; `per_page` (5, 10, 20 (default), 50 or 100); `order_id`, `customer_name`, `customer_email` (any part); `status`; `total_min`, `total_max`; `created_from`, `created_to` (date and time); `exclude_load_tests` (`1` leaves out the orders of `load@example.com`). Products, payment and other details are not included: read `GET /orders/{id}`; 422 for an invalid value |
| `GET /orders/stats` | 200 with the order figures of the [dashboard](#dashboard). Optional: `period` (`1h`, `24h`, `7d`, `30d`, `all` (default)); `exclude_load_tests` (`1`); 422 for an invalid value |
| `GET /orders?limit=N` | 200 with the newest N (1 to 100, default 100) orders that are `CREATED` or `PENDING`, and their `total` |
| `GET /payments?limit=N` | 200 with the newest N (1 to 100, default 100) payments that are `CREATED` or `PENDING`, and their `total` |
| `GET /payments/stats` | 200 with the payment figures of the [dashboard](#dashboard). Optional: `period`, as above; 422 for an invalid value |
| `POST /payments/{id}/pay` | 200 accepted; 402 declined (can be retried); 404; 409 not payable now; 422 wrong amount or method |

Payment methods: `card`, `blik`, `bank_transfer`. Order statuses: `CREATED`, `PENDING`, `PAID`, `FAILED`.

The warehouse starts with example stock: 10 `laptop`, 20 `monitor`, 50 `keyboard`, 100 `mouse`. Any other product fails the reservation. Orders above `PAYMENT_MAX_AMOUNT` fail the payment. A further product, `load-test-item`, is for load tests.

## Events

Every message is JSON with this envelope:

```json
{
  "event_id": "uuid",
  "event_type": "OrderCreated",
  "version": 1,
  "order_id": "uuid",
  "timestamp": "2026-11-27T12:00:00.000000Z",
  "producer": "orders_service",
  "data": {},
  "traceparent": "00-<trace id>-<span id>-01"
}
```

| Event | From | Consumed by | `data` |
|---|---|---|---|
| `OrderCreated` | orders | warehouse, payments | `customer_name`, `customer_email`, `products`, `delivery_price`, `total_price` |
| `OrderPending` | orders | payments | `payment_id` |
| `OrderFailed` | orders | warehouse, payments (a paid payment is refunded) | `reason` |
| `OrderCompleted` | orders | warehouse, payments (logged) | none |
| `ProductsReservationConfirmed` | warehouse | orders | `products` (quantity by name) |
| `ProductsReservationFailed` | warehouse | orders | `reason` |
| `ProductsReservationCanceled` | warehouse | orders (logged) | `products` |
| `ProductsReservationShipped` | warehouse | orders | `products` |
| `ProductsReservationUnavailable` | warehouse | orders | `products`, `reason` |
| `PaymentCreated` | payments | orders | `payment_id`, `amount`, `payment_url` |
| `PaymentFailed` | payments | orders | `reason` |
| `PaymentCanceled` | payments | orders (logged) | `payment_id` |
| `PaymentAccepted` | payments | orders, warehouse | `payment_id`, `amount`, `payment_method`, `attempted_at` |
| `PaymentRejected` | payments | orders | as above, plus `failure_reason` |
| `PaymentRefunded` | payments | orders (logged) | `payment_id`, `amount`, `reason` |

### Flow

```mermaid
flowchart TD
    START([POST /orders/create]) --> OC

    OC["orders: order CREATED<br/>emits OrderCreated"]
    OC --> W["warehouse: reserve stock"]
    OC --> P["payments: create payment"]

    W -->|enough stock| WOK[ProductsReservationConfirmed]
    W -->|unknown product / no stock| WKO[ProductsReservationFailed]
    P -->|created| POK["PaymentCreated<br/>payment_url"]
    P -->|amount above limit| PKO[PaymentFailed]

    WOK & POK --> OP["orders: both confirmed<br/>order PENDING<br/>emits OrderPending"]
    WKO & PKO --> OF["orders: order FAILED<br/>emits OrderFailed"]

    OP --> PAYABLE["payments: payment is payable"]
    OF --> REL["warehouse: reservation canceled<br/>payments: payment canceled"]
    REL --> RC[ProductsReservationCanceled<br/>PaymentCanceled]

    PAYABLE --> PAY([POST /payments/id/pay])
    PAY -->|accepted| PA[PaymentAccepted]
    PAY -->|declined| PR[PaymentRejected]

    PA --> PAID["orders: order PAID"]
    PA --> SHIP{"warehouse:<br/>products still available?"}
    SHIP -->|yes, about 95%| SH[ProductsReservationShipped]
    PAID & SH --> DONE["orders: paid and shipped<br/>emits OrderCompleted"]
    SHIP -->|no, about 5%| UN[ProductsReservationUnavailable]
    UN --> OF
    OF --> REF["payments: paid payment refunded<br/>emits PaymentRefunded"]

    PR --> RETRY["orders: stays PENDING<br/>payment can be retried"]
    RETRY -.-> PAY

    T1(["timeout: CREATED too long<br/>default 30 s"]) -.-> OF
    T2(["timeout: PENDING unpaid<br/>default 60 s"]) -.-> OF
```

1. `orders_service` stores the order as `CREATED` and emits `OrderCreated`.
2. The warehouse reserves stock and payments creates a payment, independently.
3. With both confirmations, in either order, the order becomes `PENDING` and `OrderPending` makes the payment payable. With either failure it becomes `FAILED`, and `OrderFailed` releases the reservation and cancels the payment.
4. `PaymentAccepted` makes the warehouse ship the reservation, and the order `PAID`. `PaymentRejected` leaves it `PENDING`. When the order is both paid and shipped (`ProductsReservationShipped`, in either order of arrival), the saga has succeeded and `orders_service` emits `OrderCompleted`. The status stays `PAID`. The warehouse and payments only log the event.
5. With a small chance (`PRODUCT_UNAVAILABLE_RATE`, 5% by default) the paid-for products turn out to be lost or broken. The warehouse writes them off and emits `ProductsReservationUnavailable`. The order becomes `FAILED`, and `OrderFailed` makes payments refund the payment (`PaymentRefunded`).
6. Timeouts: the orders worker checks about once a second. An order still `CREATED` after `ORDER_CREATION_TIMEOUT` seconds (30), or still `PENDING` after `PAYMENT_TIMEOUT` seconds (60), becomes `FAILED` and emits `OrderFailed`, so the other services compensate. A late reply does not revive it. A shipped order is not timed out: it was paid, and only the news of the payment is still on its way. Payments cancels an unpaid payment, and refunds one that was paid just before the order was cancelled.

A cancelled order has the status `FAILED`; its `failure_reason` says why.

| Step | Compensation |
|---|---|
| Stock reserved | `OrderFailed` releases it (`ProductsReservationCanceled`) |
| Payment created | `OrderFailed` cancels it (`PaymentCanceled`) |
| Payment accepted | `OrderFailed` refunds it (`PaymentRefunded`) |
| Products shipped | None: shipping is the point of no return |

### Delivery

- Topic exchange `saga.events`; the routing key is the event type. Each service has `<service>.events`, `.events.retry` and `.events.dead` queues.
- Delivery is at least once. Handlers record `event_id` in `processed_events` in the same transaction as their changes.
- Events are written to `outbox_messages` with the state change and published by the worker with broker confirms, so HTTP requests succeed while the broker is down.
- A failed event is tried 5 times, 3 seconds apart, then dead-lettered. An `OrderCreated` that cannot be processed also produces a failure event: `ProductsReservationFailed` from the warehouse, `PaymentFailed` from payments.

Follow the flow in the logs:

```bash
docker compose logs -f worker_orders worker_warehouse worker_payments
```

## Code layout

| Part | `orders_service`, `payments_service` | `warehouse_service` |
|---|---|---|
| Messaging (identical in all three) | `app/Messaging/` | `src/Messaging/` |
| Event handling | `app/Services/SagaEventHandler.php` | `src/Reservation/SagaEventHandler.php` |
| Telemetry (`Telemetry.php` identical in all three) | `app/Telemetry/`, `app/Http/Middleware/` | `src/Telemetry/` |
| Database adapters | `app/Infrastructure/` | `src/Infrastructure/` |
| HTTP | `routes/api.php`, `app/Http/` | `src/Controller/` (home page only) |

## Development

The code is mounted into the containers, so HTTP changes apply immediately. The workers and WebSocket servers do not reload:

```bash
docker compose restart worker_orders worker_payments worker_warehouse websocket_orders websocket_payments
```

Run the tests. The Laravel services use in-memory SQLite:

```bash
docker compose exec app_orders php artisan test
```

```bash
docker compose exec app_payments php artisan test
```

The warehouse tests need PostgreSQL. They create and migrate a separate `warehouse_test` database on `warehouse_db`, and roll back after each test:

```bash
docker compose exec app_warehouse composer test
```

Check the code style of a Laravel service:

```bash
docker compose exec app_orders vendor/bin/pint --test
```

Check PSR-12 with PHP_CodeSniffer, and run static analysis with PHPStan (level 5; Larastan in the Laravel services, the Symfony extension in the warehouse). Replace `app_orders` with `app_payments` or `app_warehouse` for the other services:

```bash
docker compose exec app_orders composer lint
```

```bash
docker compose exec app_orders composer analyse
```

Open a database shell, for example for the warehouse:

```bash
docker compose exec db_warehouse psql -U warehouse
```

Stop the stack and keep the data:

```bash
docker compose down
```

Ports and credentials can be changed in `.env` (see `.env.example`). All credentials here are for local development only, and database credentials apply only when a volume is first created.

GitHub Actions (`.github/workflows/ci.yml`) runs the tests, the code style checks (Pint and PHP_CodeSniffer), PHPStan, and a check that the shared code is identical in all services.

## Configuration

| Service | Variables set in `docker-compose.yml` |
|---|---|
| All services and workers | `RABBITMQ_URL`, `OTEL_SERVICE_NAME`, `OTEL_EXPORTER_OTLP_ENDPOINT` (empty disables telemetry) |
| The three HTTP services | `PHP_CLI_SERVER_WORKERS` |
| `orders_service`, `payments_service` | `DB_*`, `LOG_CHANNEL`, `LOG_STACK` |
| `orders_service`, `payments_service` (HTTP and workers) | `BROADCAST_CONNECTION`, `REVERB_*` |
| `websocket_orders`, `websocket_payments` | `REVERB_APP_*`, `WEB_UI_ORIGINS`, `DB_*` |
| `warehouse_service` | `DATABASE_URL` |
| `payments_service`, `payments_worker` | `PAYMENTS_PUBLIC_URL`, `PAYMENT_MAX_AMOUNT`, `PAYMENT_SUCCESS_RATE` |
| `worker_orders` | `ORDER_CREATION_TIMEOUT`, `PAYMENT_TIMEOUT` (seconds) |
| `worker_warehouse` | `PRODUCT_UNAVAILABLE_RATE` (percent) |

Host ports and the other values you can change are listed in `.env.example`.

Each Laravel service also has its own `.env` for Laravel settings. Variables set in `docker-compose.yml` take precedence over it.

## Architectural decisions

| Decision | Reason |
|---|---|
| Services communicate only through the message broker | Project requirement |
| One database per service, used only by that service | Project requirement |
| A separate broker network for each service | A single shared broker network would let services call each other directly |
| Database ports are published on `127.0.0.1` | Access from local database tools, accepted at the cost of network isolation (see Known limitations) |
| Application and broker ports bind to `127.0.0.1` | Keeps them off the local network |
| `app_web_ui` only serves a page and the browser calls the APIs | The UI needs no network path to the services, which stay isolated from each other |
| Every service is written out in full, with no YAML anchors or `x-` blocks | Project preference for clear definitions, even with repetition |
| The README and Introduction pages render in the browser (Markdown and diagrams), with version-pinned and integrity-checked scripts from a CDN | The web UI server needs no packages, and no third-party code is copied into the repository |
| `php-amqplib` and plain JSON in all three services, not Laravel queues or Symfony Messenger | The two frameworks' message formats do not interoperate |
| OpenTelemetry with a collector in front of Tempo, Loki and Prometheus | Vendor-neutral instrumentation; the storage can be replaced without touching the services |
| A separate telemetry network for each service | A shared one would let the services reach each other |
| Metrics are derived from spans in the collector | Short-lived PHP processes cannot hold counters |
| Hand-placed spans (HTTP, publish, consume) instead of auto-instrumentation | No extra PHP extension, and span names follow the saga |
| Collector service named without an underscore | The PHP exporter rejects underscores in host names |
| A container entrypoint prepares a fresh clone | One command starts the project, while the code stays mounted for development |
| The warehouse worker runs with `--no-debug` | In debug mode Doctrine keeps every query, and the worker ran out of memory under load |
| A worker container per service | Consuming is independent of serving HTTP |
| Transactional outbox and processed-events tables | No lost or doubly applied events |
| Every service declares the whole queue topology | An event published before its consumer first starts is kept |
| A payment can be made only after `OrderPending` | Nobody pays for an order whose reservation may still fail |
| Money is stored as integer cents | No rounding errors |
| The warehouse uses Doctrine DBAL without the ORM | A few explicit, row-locking queries are enough |
| `warehouse_service` has its own Dockerfile (PHP 8.4, Composer, `pdo_pgsql`) and runs the PHP built-in server | Local development only |
| `warehouse_service/.env` and `.env.dev` are committed | Symfony convention: they hold defaults and a development-only `APP_SECRET`. Put real secrets in `.env.local` |
| Each Laravel service has its own Dockerfile (PHP 8.4, Composer, `pdo_mysql` for orders, `pdo_pgsql` for payments) | The official PHP image has neither these drivers nor Composer, and services stay independent |
| PHP built-in servers with `PHP_CLI_SERVER_WORKERS` | Enough for local development and load experiments; not production servers |
| The Laravel skeleton's unused models, migrations and config files were removed | Only code the service uses is kept |
| No Node or Vite files in the Laravel services | Keeps the projects minimal; the home page uses inline CSS |
| Each `phpunit.xml` forces SQLite over the container's variables | Otherwise tests would run against the development database |

## Known limitations

- **WebSocket server down:** requests and events that change an order or a payment are about a second slower, which lowers throughput.
- **One WebSocket server per service:** the changes are not shared between several instances (Reverb needs Redis for that).
- **Isolation through the host:** ports 8001–8003 are published, so with Docker Desktop one application could call another through `host.docker.internal`. A strict broker-only rule would need those ports removed or such calls blocked.
- **Databases are reachable through the host:** with Docker Desktop, a container can connect to another service's database at `host.docker.internal` (confirmed from `orders_service` for ports 5433 and 5434). Only the credentials stop it, and the default ones are in this repository. Remove the `ports` entries of the databases to close this.
- **Shared broker account:** all services use the same RabbitMQ user and virtual host, so any service can read or write any queue.
- **Retries are short:** an outage of a service's database longer than about 15 seconds while an event is being handled sends it to the dead-letter queue.
- **One event at a time:** each worker processes its queue sequentially. Running several workers of one service is not supported yet: they would publish outbox events twice.
- **Grafana has no login:** anyone who can reach port 8005 can view and edit it. It listens on `127.0.0.1` only.
- **Debug settings:** the services run with debugging on, so error responses contain stack traces.
- **Duplicated messaging code:** a change in `Messaging/` must be copied to all three services.
- **Shared session cookie name:** both Laravel apps use the same cookie name on `127.0.0.1`, so in one browser they overwrite each other's session. Set a different `SESSION_COOKIE` in each once sessions matter.
- **No `intl` extension in the Laravel services:** commands that format numbers, such as `php artisan db:show`, fail partway.
- **Short support window:** Symfony 8.1 reaches end of maintenance in January 2027. Upgrade to a newer 8.x release, or use 7.4 LTS.

## Next steps and open questions

- Serve PHP with FrankenPHP or PHP-FPM, and cache the framework configuration.
- Install the `protobuf` PHP extension to reduce the cost of telemetry.
- Claim outbox rows with `SKIP LOCKED`, then run several workers per service.
- Add alerts on dead-lettered messages and growing queues.
- Add tests for the worker: retries, dead-lettering and reconnection.
- Add authentication and rate limiting before exposing any endpoint.
- Decide who watches the dead-letter queues and how messages are replayed.
- Delete old rows from `outbox_messages` and `processed_events`.
