# saga

Three PHP services, each with its own database, that communicate only through a message broker.

This file is the place for key project information: how the system works, which architectural decisions were made and why, and what is still open. Update it in the same change as the thing it describes.

## Current status

**Done**

- Order saga across the three services: HTTP endpoints, events, idempotent consumers, retries and dead-letter queues
- Laravel 13 (`orders_service`, `payments_service`) and Symfony 8.1 (`warehouse_service`), each with its own database
- Tests for the event handling of all three services, and for the order and payment endpoints

**Not done**

- The messaging layer (`Messaging/`) has no automated tests; it was only checked against the running broker.
- No authentication on any endpoint.
- Nothing monitors the dead-letter queues, and there are no refunds.
- The first-time setup below has not been tried on a clean clone.

## Services

| Service | Role | Technology | Host access |
|---|---|---|---|
| `orders_service` | Application | Laravel 13 | <http://127.0.0.1:8001> |
| `warehouse_service` | Application | Symfony 8.1 | <http://127.0.0.1:8002> |
| `payments_service` | Application | Laravel 13 | <http://127.0.0.1:8003> |
| `orders_db` | Database of `orders_service` | MySQL 8.4 | `127.0.0.1:3306` |
| `warehouse_db` | Database of `warehouse_service` | PostgreSQL 18 | `127.0.0.1:5433` |
| `payments_db` | Database of `payments_service` | PostgreSQL 18 | `127.0.0.1:5434` |
| `message_broker` | Broker and web UI | RabbitMQ 4 | `127.0.0.1:5672`, UI at <http://127.0.0.1:15672> |

`/` on each service shows a page with its name, endpoints and events. The pages are static text: update them when the endpoints or events change. They are `resources/views/home.blade.php` in the Laravel services and `templates/home.html.twig` in `warehouse_service`.

## How it works

Each application service is on two networks of its own:

| Service | Database network | Broker network |
|---|---|---|
| `orders_service` | `orders_internal_network` | `orders_broker_network` |
| `warehouse_service` | `warehouse_internal_network` | `warehouse_broker_network` |
| `payments_service` | `payments_internal_network` | `payments_broker_network` |

`message_broker` joins all three broker networks. No two application services share a network.

"Internal" in a network name means private to one service. These networks do not set Docker's `internal: true` option, so outbound access is not blocked.

Each service runs two containers from one image: `<name>_service` serves HTTP, and `<name>_worker` runs the migrations, publishes events and consumes them. Data is kept in a named volume for each database and for RabbitMQ.

## Web UI

<http://localhost:8000> has three sections: create an order, read its details and pay for it. The order ID, payment ID and amount are filled in from the responses. Right after creating an order, the payment ID may not be there yet; get the details again.

The service is two files: `web_ui/index.html` holds the page (markup, styles and script), and `web_ui/app.py` serves it using only Python's standard library. Restart `web_ui` after editing either one. The browser calls `orders_service` and `payments_service` directly, which allow its origin through `config/cors.php`.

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
| `POST /payments/{id}/pay` | 200 accepted; 402 declined (can be retried); 404; 409 not payable now; 422 wrong amount or method |

Payment methods: `card`, `blik`, `bank_transfer`. Order statuses: `CREATED`, `PENDING`, `PAID`, `FAILED`.

The warehouse starts with example stock: 10 `laptop`, 20 `monitor`, 50 `keyboard`, 100 `mouse`. Any other product fails the reservation. Orders above `PAYMENT_MAX_AMOUNT` fail the payment.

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
  "data": {}
}
```

| Event | From | Consumed by | `data` |
|---|---|---|---|
| `OrderCreated` | orders | warehouse, payments | `customer_name`, `customer_email`, `products`, `delivery_price`, `total_price` |
| `OrderPending` | orders | payments | `payment_id` |
| `OrderFailed` | orders | warehouse, payments | `reason` |
| `ProductsReservationConfirmed` | warehouse | orders | `products` (quantity by name) |
| `ProductsReservationFailed` | warehouse | orders | `reason` |
| `ProductsReservationCanceled` | warehouse | orders (logged) | `products` |
| `ProductsReservationShipped` | warehouse | orders (logged) | `products` |
| `PaymentCreated` | payments | orders | `payment_id`, `amount`, `payment_url` |
| `PaymentFailed` | payments | orders | `reason` |
| `PaymentCanceled` | payments | orders (logged) | `payment_id` |
| `PaymentAccepted` | payments | orders, warehouse | `payment_id`, `amount`, `payment_method`, `attempted_at` |
| `PaymentRejected` | payments | orders | as above, plus `failure_reason` |

### Flow

1. `orders_service` stores the order as `CREATED` and emits `OrderCreated`.
2. The warehouse reserves stock and payments creates a payment, independently.
3. With both confirmations, in either order, the order becomes `PENDING` and `OrderPending` makes the payment payable. With either failure it becomes `FAILED`, and `OrderFailed` releases the reservation and cancels the payment.
4. `PaymentAccepted` makes the order `PAID` and the reservation shipped. `PaymentRejected` leaves it `PENDING`.

### Delivery

- Topic exchange `saga.events`; the routing key is the event type. Each service has `<service>.events`, `.events.retry` and `.events.dead` queues.
- Delivery is at least once. Handlers record `event_id` in `processed_events` in the same transaction as their changes.
- Events are written to `outbox_messages` with the state change and published by the worker with broker confirms, so HTTP requests succeed while the broker is down.
- A failed event is tried 5 times, 3 seconds apart, then dead-lettered. An `OrderCreated` that cannot be processed also produces the matching `...Failed` event.

Follow the flow in the logs:

```bash
docker compose logs -f orders_worker warehouse_worker payments_worker
```

## Code layout

| Part | `orders_service`, `payments_service` | `warehouse_service` |
|---|---|---|
| Messaging (identical in all three) | `app/Messaging/` | `src/Messaging/` |
| Event handling | `app/Services/SagaEventHandler.php` | `src/Reservation/SagaEventHandler.php` |
| Database adapters | `app/Infrastructure/` | `src/Infrastructure/` |
| HTTP | `routes/api.php`, `app/Http/` | `src/Controller/` (home page only) |

## Running it

### First-time setup

Dependencies and the Laravel `.env` files are not in Git. After cloning:

```bash
docker compose build
```

```bash
docker compose run --rm --no-deps orders_service composer install
```

```bash
docker compose run --rm --no-deps payments_service composer install
```

```bash
docker compose run --rm --no-deps warehouse_service composer install
```

```bash
cp -n orders_service/.env.example orders_service/.env
```

```bash
cp -n payments_service/.env.example payments_service/.env
```

```bash
docker compose run --rm --no-deps orders_service php artisan key:generate
```

```bash
docker compose run --rm --no-deps payments_service php artisan key:generate
```

If your user or group ID is not 1000, set `APP_UID` and `APP_GID` in the root `.env`.

### The whole stack

Optionally override the defaults (`.env` is ignored by Git):

```bash
cp .env.example .env
```

Start the stack. The workers run the migrations:

```bash
docker compose up -d --build --wait
```

After changing code that a worker runs, restart the workers, which do not reload on their own:

```bash
docker compose restart orders_worker payments_worker warehouse_worker
```

Run the tests. The Laravel services use in-memory SQLite:

```bash
docker compose exec orders_service php artisan test
```

```bash
docker compose exec payments_service php artisan test
```

The warehouse tests need PostgreSQL. They create and migrate a separate `warehouse_test` database on `warehouse_db`, and roll back after each test:

```bash
docker compose exec warehouse_service composer test
```

Open a database shell, for example for the warehouse:

```bash
docker compose exec warehouse_db psql -U warehouse
```

Stop the stack and keep the data:

```bash
docker compose down
```

The default RabbitMQ login is `saga` / `saga_secret`. All credentials here are for local development only. Database credentials apply only when a volume is first created.

## Configuration

| Service | Variables set in `docker-compose.yml` |
|---|---|
| All services and workers | `RABBITMQ_URL` |
| `orders_service`, `payments_service` | `DB_*`, `LOG_CHANNEL` |
| `warehouse_service` | `DATABASE_URL` |
| `payments_service`, `payments_worker` | `PAYMENTS_PUBLIC_URL`, `PAYMENT_MAX_AMOUNT`, `PAYMENT_SUCCESS_RATE` |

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
| `web_ui` only serves a page and the browser calls the APIs | The UI needs no network path to the services, which stay isolated from each other |
| Every service is written out in full, with no YAML anchors or `x-` blocks | Project preference for clear definitions, even with repetition |
| `php-amqplib` and plain JSON in all three services, not Laravel queues or Symfony Messenger | The two frameworks' message formats do not interoperate |
| A worker container per service | Consuming is independent of serving HTTP |
| Transactional outbox and processed-events tables | No lost or doubly applied events |
| Every service declares the whole queue topology | An event published before its consumer first starts is kept |
| A payment can be made only after `OrderPending` | Nobody pays for an order whose reservation may still fail |
| Money is stored as integer cents | No rounding errors |
| The warehouse uses Doctrine DBAL without the ORM | A few explicit, row-locking queries are enough |
| `warehouse_service` has its own Dockerfile (PHP 8.4, Composer, `pdo_pgsql`) and runs the PHP built-in server | Local development only |
| `warehouse_service/.env` and `.env.dev` are committed | Symfony convention: they hold defaults and a development-only `APP_SECRET`. Put real secrets in `.env.local` |
| Each Laravel service has its own Dockerfile (PHP 8.4, Composer, `pdo_mysql` for orders, `pdo_pgsql` for payments) | The official PHP image has neither these drivers nor Composer, and services stay independent |
| Laravel services run `php artisan serve` | Enough for local development; not a production server |
| No Node or Vite files in the Laravel services | Keeps the projects minimal; the home page uses inline CSS |
| Each `phpunit.xml` forces SQLite over the container's variables | Otherwise tests would run against the development database |

## Known limitations

- **Isolation through the host:** ports 8001–8003 are published, so with Docker Desktop one application could call another through `host.docker.internal`. A strict broker-only rule would need those ports removed or such calls blocked.
- **Databases are reachable through the host:** with Docker Desktop, a container can connect to another service's database at `host.docker.internal` (confirmed from `orders_service` for ports 5433 and 5434). Only the credentials stop it, and the default ones are in this repository. Remove the `ports` entries of the databases to close this.
- **Shared broker account:** all services use the same RabbitMQ user and virtual host, so any service can read or write any queue.
- **Retries are short:** an outage of a service's database longer than about 15 seconds while an event is being handled sends it to the dead-letter queue.
- **One event at a time:** each worker processes its queue sequentially.
- **Duplicated messaging code:** a change in `Messaging/` must be copied to all three services.
- **Shared session cookie name:** both Laravel apps use the same cookie name on `127.0.0.1`, so in one browser they overwrite each other's session. Set a different `SESSION_COOKIE` in each once sessions matter.
- **No `intl` extension in the Laravel services:** commands that format numbers, such as `php artisan db:show`, fail partway.
- **Short support window:** Symfony 8.1 reaches end of maintenance in January 2027. Upgrade to a newer 8.x release, or use 7.4 LTS.

## Next steps and open questions

- Add tests for the messaging layer: retries, dead-lettering and reconnection.
- Add authentication and rate limiting before exposing any endpoint.
- Decide who watches the dead-letter queues and how messages are replayed.
- Delete old rows from `outbox_messages` and `processed_events`.
- Decide whether orders that stay in `CREATED` or `PENDING` should expire and release their stock.
