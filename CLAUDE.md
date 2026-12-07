## Project
Choreographed saga: orders (Laravel, MySQL), warehouse (Symfony, PostgreSQL),
payments (Laravel, PostgreSQL), web (Python, standard library only).
README.md holds the events, HTTP API and design decisions.

## Commands
Everything runs in Docker; PHP is not needed on the host.
- Start: `docker compose up -d --build --wait`
- Test: `docker compose exec service_orders php artisan test` (same for `service_payments`)
- Test warehouse: `docker compose exec service_warehouse composer test`
- Check: `docker compose exec service_<name> composer lint` and `composer analyse`
- Check style (Laravel only): `docker compose exec service_<name> vendor/bin/pint --test`
- After changing worker or WebSocket code, restart those containers

## Architecture rules
- Services communicate only through RabbitMQ and never share a database or network
- Write events to the outbox in the same transaction as the state change
- Event handlers must tolerate duplicate, late and out-of-order events
- Only the orders service decides the outcome of an order
- `Messaging/` and `Telemetry.php` must stay identical in all three services
- No YAML anchors in docker-compose.yml

## Changing an event
Update EventType and Topology in all three services, the handlers and tests,
the README events table and diagram, and the hand-written web and service pages.

## Definition of done
- Tests and checks pass for every service touched
- A bug fix comes with a test that fails without it
- README.md matches the behavior
- Say what was not verified

## Safety
- Ask before `docker compose down -v`, deleting data or rewriting git history
- Ask before adding a dependency
- Never edit an applied migration; add a new one
- Never edit CHANGELOG.md by hand: the post-commit hook regenerates it and amends the commit

## Working style
- For changes to the saga flow or across services, propose a plan first
- Commit or push only when asked

## Commits
Follow Conventional Commits: `type(scope): Description`, then a body.
- Types: `feat` (new features), `fix` (bug fixes), `chore` (improvements, refactoring, maintenance, etc.)
- Scopes: `web`, `orders`, `warehouse`, `payments`, `monitoring`
- One service per commit, with its related changes in docker-compose.yml and README.md; the scope is required and matches the service
- Project-wide changes in docker-compose.yml and README.md have no scope
- Never mix two or more services in one commit; split them
- Description: a brief summary that starts with an uppercase letter and has no final period
- Body: always required, a bulleted list of changes
