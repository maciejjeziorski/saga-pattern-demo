# Changelog

## 2026-12-07

### chore: Expand the agent instructions in CLAUDE.md

- Add the project overview and the commands for starting, testing and checking
- Add architecture rules and the steps for changing an event
- Add a definition of done, safety rules and a working style
- Restructure the commit policies in the same style

## 2026-12-01

### chore: Describe the OrderPaid event in the README

- Update the saga flowchart so that shipping follows OrderPaid
- Add OrderPaid to the events table and remove the warehouse from PaymentAccepted consumers
- Explain why products ship only after OrderPaid

### chore(web): Show OrderPaid in the introduction diagrams

- Add OrderPaid to the events sent by the orders service
- Replace PaymentAccepted with OrderPaid among the events received by the warehouse

### fix(warehouse): Ship products on OrderPaid instead of PaymentAccepted

- Ship the reservation when OrderPaid arrives
- Subscribe to OrderPaid instead of PaymentAccepted
- List OrderPaid on the service home page
- Update the tests

### chore(payments): Add OrderPaid to the shared messaging code

- Add the OrderPaid event name
- Route OrderPaid instead of PaymentAccepted to the warehouse

### fix(orders): Announce OrderPaid before products are shipped

- Emit OrderPaid when an order becomes PAID
- Time out orders regardless of a shipment and accept shipments only for paid orders
- Route OrderPaid instead of PaymentAccepted to the warehouse in the shared messaging code
- List OrderPaid on the service home page
- Update the tests

## 2026-11-28

### chore: Condense the README

- Add the purpose of the project and the ideas being tested
- List all addresses and credentials in one table, including Grafana
- Replace long paragraphs with tables and short lists
- Use the new event, container, directory and setting names

### chore(monitoring): Rename the observability containers

- Rename the observability containers and network to the monitoring prefix
- Rename the collector alias to monitoring-collector and point the services to it
- Update the collector and Grafana data source addresses

### feat(web): Rename the web UI to Web Service and extend the introduction

- Rename the web_ui directory to web_service and the app_web_ui container to service_web
- Rename WEB_UI_PORT to WEB_SERVICE_PORT and the network to web_service_network
- Move the pages to resources and name them after their titles
- Describe the ideas being tested on the introduction page
- Place the orders database above its service in the first diagram
- Use the new reservation event names in the diagrams

### chore(warehouse): Rename the reservation events and the container

- Rename the ProductsReservation events to Reservation events
- Rename the app_warehouse container to service_warehouse

### chore(payments): Rename the reservation events, the container and the origins setting

- Rename the ProductsReservation events to Reservation events in the shared messaging code
- Rename the app_payments container to service_payments
- Rename WEB_UI_ORIGINS to WEB_SERVICE_ORIGINS

### chore(orders): Rename the reservation events, the container and the origins setting

- Rename the ProductsReservation events to Reservation events
- Keep recognising the old names in stored failure reasons
- Rename the app_orders container to service_orders
- Rename WEB_UI_ORIGINS to WEB_SERVICE_ORIGINS
- Add a test

## 2026-11-27

### feat(web): Fill the introduction page

- Explain the purpose of the project and the choreography saga
- Add a diagram of the services and their events and two sequence diagrams of the event flow
- Write all event names in full and include OrderCompleted
- Update the README

### feat(warehouse): Receive OrderCompleted

- Subscribe to OrderCompleted and log it
- Add the event name and subscriptions to the shared messaging code
- Write the event names in full on the service home page and list ProductsReservationUnavailable

### feat(payments): Receive OrderCompleted

- Subscribe to OrderCompleted and log it
- Add the event name and subscriptions to the shared messaging code
- Write the event names in full on the service home page and list PaymentRefunded

### feat(orders): Emit OrderCompleted at the end of a successful saga

- Emit OrderCompleted once an order is both paid and shipped, whichever is reported first
- Add shipped_at to orders
- Do not time out a shipped order whose payment event is still on its way
- Measure the time to paid from the payment attempt, no longer from the last update
- Add the event name and the subscriptions of the other services to the shared messaging code
- Write the event names in full on the service home page
- Update the README
- Add tests

## 2026-11-26

### chore: Correct the saga flow and an event name in the README

- Show the order becoming PAID when the payment is accepted, not when the products ship
- Name both failure events instead of the shortened form

### feat(web): Add a dashboard and a home page and reorganise the menu

- Add a Dashboard page with order and payment statistics
- Add an Introduction placeholder as the home page and first menu entry
- Move the order pages under /orders and give each tab of the orders list its own address
- Put Dashboard first in the Orders section of the menu
- Rename Order creation wizard to Create order, Orders overview to Orders list and Readme to README.md
- Remove the outdated "press play" hint from the high load page
- Update the README

## 2026-11-24

### feat(payments): Add statistics of the payments

- Add GET /payments/stats with payments by status, collected and refunded amounts and attempts by method
- Filter by period
- List the endpoint on the service home page and in the README
- Add tests

## 2026-11-23

### feat(orders): Add statistics of the orders

- Add GET /orders/stats with counts, success rate, amounts, durations, failure causes, top products and a timeline
- Filter by period and allow load test orders to be excluded
- List the endpoint on the service home page and in the README
- Add tests

## 2026-11-21

### chore: Document the live updates over WebSockets

- Add Laravel Reverb to the stack and the live updates to the diagram and status
- Describe the messages, the public channels and the behaviour when a server is down
- Update the container, development, configuration and limitation notes

### feat(web): Feed the In progress tab through WebSockets

- Replace the polling of the order and payment APIs with data received over WebSockets
- Connect as soon as the page is displayed and reconnect after a lost connection
- Replace the play button and the refresh interval with a connection status label
- Blink the dot at every message received
- Pass the WebSocket addresses to the page
- Update the README

## 2026-11-20

### feat(payments): Send the open payments to browsers over WebSockets

- Add Laravel Reverb and a websocket_payments server on port 8013
- Send all open payments to a browser when it subscribes to the payments channel
- Broadcast each new payment and status change after its transaction commits
- Keep the saga running when the WebSocket server is unreachable
- Accept browsers only from the origins of the web UI
- Install the pcntl extension
- Add the port and credentials to .env.example and the server to the README
- Add tests

## 2026-11-19

### feat(orders): Send the open orders to browsers over WebSockets

- Add Laravel Reverb and a websocket_orders server on port 8011
- Send all open orders to a browser when it subscribes to the orders channel
- Broadcast each new order and status change after its transaction commits
- Keep the saga running when the WebSocket server is unreachable
- Accept browsers only from the origins of the web UI
- Give app_orders the timeout settings, so the time left matches the worker
- Install the pcntl extension
- Add the port and credentials to .env.example and the server to the README
- Add tests

## 2026-11-17

### feat(web): Turn the Browse page into an Orders overview with two tabs

- Rename Browse to Orders overview
- Keep the live preview on the In progress tab and show full IDs
- Add an All orders tab with filters, an option to exclude load tests and pagination
- Show all details of an order in a pop-up, loaded only on request
- Align the fields below the tables
- Update the link on the load page and the README

## 2026-11-16

### feat(orders): Add a list of all orders with filters and pagination

- Add GET /orders/all, newest first, with 5 to 100 orders per page
- Filter by order ID, customer name, email, status, total and creation date
- Allow load test orders to be excluded
- Return only summary fields, leaving the details to GET /orders/{id}
- List the endpoint on the service home page and in the README
- Add tests

## 2026-11-14

### feat(web): Improve the high load simulation page

- Add a short introduction with links to Monitoring and Browse that open in a new tab
- Request the status only while a test is running
- Stop showing the results of a finished test when the page is opened again
- Show the normal cursor over disabled buttons
- Add the ms unit to the duration values
- Lower the default wait for each step from 60 to 15 seconds
- Describe the status requests in the README

### fix: Change docker containers restart policy

- Remove 'restart: unless-stopped' from the workers and observability services

### chore(web): Update README for the sidebar menu and Databases page

- Describe the sidebar menu and the five pages
- List the Databases page among the web UI files
- Rename Observability to Monitoring in the links table

### feat(web): Add sidebar menu and Databases page

- Replace the top navigation bar with a grouped sidebar
- Link the services, the message broker and Grafana from the menu
- Add a page with the database connection details
- Rename the page headings to match the menu
- Describe the steps of the order creation wizard
- Pass the warehouse and RabbitMQ UI addresses to the web UI

### feat(web): Add README page and shared navigation bar

- Add a page that renders the project README
- Move the navigation bar into a shared file

## 2026-11-13

### chore(web): Update README and Compose for the README page

- Mount README.md into the web UI container
- Document the README page

### chore(warehouse): Add PHPStan and PHP_CodeSniffer

- Add PHPStan with the Symfony extension and PSR-12 checks
- Add the lint and analyse Composer scripts
- Update the code to pass the checks

### chore(payments): Add PHPStan and PHP_CodeSniffer

- Add PHPStan with Larastan and PSR-12 checks
- Add the lint and analyse Composer scripts
- Update the code to pass the checks

## 2026-11-12

### chore(orders): Add PHPStan and PHP_CodeSniffer

- Add PHPStan with Larastan and PSR-12 checks
- Add the lint and analyse Composer scripts
- Update the code to pass the checks

## 2026-11-10

### chore: Add code checks and replace artisan serve

- Run PHP_CodeSniffer and PHPStan in CI
- Serve the Laravel services with the PHP built-in server
- Document the code checks

### feat(web): Add open orders page

- Add a page listing open orders and payments
- Link it from the navigation bar
- Adjust the order page and the load test

## 2026-11-07

### feat(warehouse): Handle unavailable products

- Write off reserved products that turn out to be unavailable
- Emit ProductsReservationUnavailable
- Support periodic tasks in the worker
- Add tests

### feat(payments): Add refunds and open payment listing

- Refund paid payments when the order fails
- Add an endpoint listing open payments
- Add the new event types
- Support periodic tasks in the worker
- Add tests

### feat(orders): Add order timeouts and open order listing

- Cancel orders that exceed the creation or payment timeout
- Add an endpoint listing open orders
- Handle unavailable products
- Run periodic tasks in the worker
- Add tests

## 2026-11-06

### chore: Configure and document saga timeouts and compensation

- Add settings for order timeouts and the product unavailability rate
- Use a hyphenated host alias for the telemetry collector
- Document the compensation steps, timeouts, refunds and new events
- Add a saga flow diagram

### feat(web): Add load testing page

- Add the load test runner
- Add a page to start, stop and follow a load test
- Link the pages with a navigation bar

## 2026-11-04

### feat(warehouse): Add telemetry and refactor service

- Trace HTTP requests and published and consumed events
- Send logs to OpenTelemetry
- Add an entrypoint that prepares a fresh clone
- Add a load test product with practically unlimited stock

## 2026-11-03

### feat(payments): Add telemetry and refactor service

- Trace HTTP requests and published and consumed events
- Send logs to OpenTelemetry
- Add an entrypoint that prepares a fresh clone
- Remove unused Laravel models, migrations and configuration files
- Update tests

## 2026-10-31

### feat(orders): Add telemetry and refactor service

- Trace HTTP requests and published and consumed events
- Send logs to OpenTelemetry
- Add an entrypoint that prepares a fresh clone
- Remove unused Laravel models, migrations and configuration files
- Update tests

## 2026-10-30

### feat(monitoring): Add collector, Prometheus, Tempo and Grafana

- Add the OpenTelemetry Collector configuration
- Add the Prometheus and Tempo configurations
- Provision Grafana data sources and the Saga overview dashboard

## 2026-10-29

### chore: Add CI, license and telemetry configuration

- Add a GitHub Actions workflow and the MIT license
- Keep LF line endings through .gitattributes
- Add the observability containers and telemetry networks
- Rename the application, database and worker containers
- Add health checks and configurable PHP server workers
- Rewrite the README with quick start, observability and load testing

## 2026-10-27

### feat(web): Add web app for testing

- Add a page to create, read and pay for orders
- Add a Python server for the page

## 2026-10-26

### feat(payments): Allow web UI requests through CORS

- Add a CORS configuration for the payment endpoints

### feat(orders): Allow web UI requests through CORS

- Add a CORS configuration for the order endpoints

### chore: Configure web UI in Docker Compose and docs

- Add the web_ui container and its network
- Allow the web UI origins in the orders and payments services
- Publish the database ports on 127.0.0.1
- Document the web UI and the database access trade-off

### feat(warehouse): Add stock reservation and saga events

- Add stock reservations with example stock
- Add messaging with an outbox, idempotent consumers, retries and dead-lettering
- Add a worker command that handles saga events
- Add Doctrine DBAL, migrations and logging
- Add a service home page
- Add tests for the home page and event handling

## 2026-10-22

### feat(payments): Add payment endpoints and saga events

- Add payment endpoints with a simulated payment gateway
- Add messaging with an outbox, idempotent consumers, retries and dead-lettering
- Add a worker command that handles saga events
- Add the payments and messaging migrations
- Replace the welcome page with a service home page
- Add saga tests

## 2026-10-17

### feat(orders): Add order endpoints and saga events

- Add endpoints to create and read orders
- Add messaging with an outbox, idempotent consumers, retries and dead-lettering
- Add a worker command that handles saga events
- Add the orders and messaging migrations
- Replace the welcome page with a service home page
- Add saga tests

## 2026-10-13

### chore: Configure saga services and update README

- Add a worker container for each service
- Make host ports and payment simulation settings configurable
- Pass the broker address as RABBITMQ_URL
- Document the HTTP API, events, saga flow and code layout

## 2026-10-12

### chore(warehouse): Scaffold service

- Add a Symfony 8.1 skeleton
- Add a Dockerfile with Composer and pdo_pgsql

### chore(payments): Scaffold service

- Add a Laravel 13 application
- Add a Dockerfile with Composer and pdo_pgsql

## 2026-10-10

### chore(orders): Scaffold service

- Add a Laravel 13 application
- Add a Dockerfile with Composer and pdo_mysql

### chore: Configure environment and Docker Compose for services

- Build each service from its own directory and serve it over HTTP
- Run the application containers as the host user
- Add APP_UID and APP_GID to .env.example
- Ignore .env, except the Symfony defaults in warehouse_service
- Add the README

### chore(warehouse): Add gitignore

- Add an empty warehouse_service/.gitignore

### chore(payments): Add gitignore

- Add an empty payments_service/.gitignore

### chore(orders): Add gitignore

- Add an empty orders_service/.gitignore

### chore: Initialize repository

- Add Docker Compose with the three services, their databases and RabbitMQ
- Isolate each service on its own database and broker networks
- Add .env.example with development credentials
- Add .gitignore
- Add CLAUDE.md with the commit policies
- Add generate-changelog.sh and the generated CHANGELOG.md
- Add a post-commit hook that keeps CHANGELOG.md up to date
