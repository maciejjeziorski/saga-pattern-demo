# saga

Three PHP services, each with its own database, that communicate only through a message broker.

This file is the place for key project information: how the system works, which architectural decisions were made and why, and what is still open. Update it in the same change as the thing it describes.

## Current status

**Done**

- `docker-compose.yml` with three application containers, three databases and RabbitMQ
- Network isolation between services
- `orders_service`: fresh Laravel 13 application showing the default welcome page at <http://127.0.0.1:8001>, with migrations run against MySQL
- `payments_service`: fresh Laravel 13 application showing the default welcome page at <http://127.0.0.1:8003>, with migrations run against PostgreSQL
- `warehouse_service`: fresh Symfony 8.1 skeleton showing the default welcome page at <http://127.0.0.1:8002>
- `.env.example` with the development credentials

**Not done**

- `warehouse_service` has no database layer (Doctrine) or Messenger installed. `DATABASE_URL` and `MESSENGER_TRANSPORT_DSN` are set but unused.
- No messaging code, message formats or queue definitions.
- Network isolation is only partly tested: from `payments_service` and `warehouse_service`, the names of other services' containers and databases checked do not resolve; `orders_service` has not been checked. The path through the host (see Known limitations) is untested.

## Services

| Service | Role | Technology | Host access |
|---|---|---|---|
| `orders_service` | Application | Laravel 13 | <http://127.0.0.1:8001> |
| `warehouse_service` | Application | Symfony 8.1 | <http://127.0.0.1:8002> |
| `payments_service` | Application | Laravel 13 | <http://127.0.0.1:8003> |
| `orders_db` | Database of `orders_service` | MySQL 8.4 | none |
| `warehouse_db` | Database of `warehouse_service` | PostgreSQL 18 | none |
| `payments_db` | Database of `payments_service` | PostgreSQL 18 | none |
| `message_broker` | Broker and web UI | RabbitMQ 4 | `127.0.0.1:5672`, UI at <http://127.0.0.1:15672> |

The Symfony welcome page is served with HTTP status 404, as no route is defined for `/`.

## How it works

Each application service is on two networks of its own:

| Service | Database network | Broker network |
|---|---|---|
| `orders_service` | `orders_internal_network` | `orders_broker_network` |
| `warehouse_service` | `warehouse_internal_network` | `warehouse_broker_network` |
| `payments_service` | `payments_internal_network` | `payments_broker_network` |

`message_broker` joins all three broker networks. No two application services share a network.

"Internal" in a network name means private to one service. These networks do not set Docker's `internal: true` option, so outbound access is not blocked.

Application containers wait for their database and the broker to be healthy before starting. Data is kept in a named volume for each database and for RabbitMQ.

## Running it

### First-time setup of the Laravel services

Dependencies and `.env` are not in Git, so after cloning run these once for `orders_service`, then again with `payments_service` in its place:

```bash
docker compose build orders_service
```

```bash
docker compose run --rm --no-deps orders_service composer install
```

```bash
cp -n orders_service/.env.example orders_service/.env
```

```bash
docker compose run --rm --no-deps orders_service php artisan key:generate
```

```bash
docker compose up -d --wait orders_service
```

```bash
docker compose exec orders_service php artisan migrate
```

Run its tests (they use in-memory SQLite, not the service's database):

```bash
docker compose exec orders_service php artisan test
```

If your user or group ID is not 1000, set `APP_UID` and `APP_GID` in the root `.env`.

### First-time setup of `warehouse_service`

```bash
docker compose build warehouse_service
```

```bash
docker compose run --rm --no-deps warehouse_service composer install
```

### The whole stack

Optionally override the default credentials (`.env` is ignored by Git):

```bash
cp .env.example .env
```

Start the stack:

```bash
docker compose up -d --wait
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
| `orders_service`, `payments_service` | `DB_*`, `RABBITMQ_*` |
| `warehouse_service` | `DATABASE_URL`, `MESSENGER_TRANSPORT_DSN` |

Each Laravel service also has its own `.env` for Laravel settings. Variables set in `docker-compose.yml` take precedence over it.

## Architectural decisions

| Decision | Reason |
|---|---|
| Services communicate only through the message broker | Project requirement |
| One database per service, unreachable by the others | Project requirement |
| A separate broker network for each service | A single shared broker network would let services call each other directly |
| Databases publish no host ports | Other containers could reach a published port through the host |
| Application and broker ports bind to `127.0.0.1` | Keeps them off the local network |
| Every service is written out in full, with no YAML anchors or `x-` blocks | Project preference for clear definitions, even with repetition |
| `warehouse_service` has its own Dockerfile (PHP 8.4, Composer, `pdo_pgsql`) and runs the PHP built-in server | Local development only |
| `warehouse_service/.env` and `.env.dev` are committed | Symfony convention: they hold defaults and a development-only `APP_SECRET`. Put real secrets in `.env.local` |
| Each Laravel service has its own Dockerfile (PHP 8.4, Composer, `pdo_mysql` for orders, `pdo_pgsql` for payments) | The official PHP image has neither these drivers nor Composer, and services stay independent |
| Laravel services run `php artisan serve` | Enough for local development; not a production server |
| No Node or Vite files in the Laravel services | Keeps the projects minimal; the welcome page works without them |
| Each `phpunit.xml` forces SQLite over the container's variables | Otherwise tests would run against the development database |

## Known limitations

- **Isolation through the host:** ports 8001–8003 are published, so with Docker Desktop one application could call another through `host.docker.internal`. A strict broker-only rule would need those ports removed or such calls blocked.
- **Shared broker account:** all services use the same RabbitMQ user and virtual host, so any service can read or write any queue.

- **Shared session cookie name:** both Laravel apps use the same cookie name on `127.0.0.1`, so in one browser they overwrite each other's session. Set a different `SESSION_COOKIE` in each once sessions matter.
- **No `intl` extension in the Laravel services:** commands that format numbers, such as `php artisan db:show`, fail partway.

- **Short support window:** Symfony 8.1 reaches end of maintenance in January 2027. Upgrade to a newer 8.x release, or use 7.4 LTS.

## Next steps and open questions

- Add Doctrine and Symfony Messenger (with its AMQP transport and the `amqp` PHP extension) to `warehouse_service`.
- Choose a RabbitMQ integration for Laravel, which needs an additional package.
- Define a message format shared by all services. Laravel queue jobs and Symfony Messenger messages are not compatible by default.
- Decide on exchanges, queues and routing keys.
- Decide how a business process spanning several services is coordinated and how failures are compensated.
