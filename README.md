# Student Service Desk API (PHP + SQL Server)

A small REST API for a university service desk: students' requests become **tickets**, staff follow them
through a status flow, an **integration endpoint** receives the student list from another system, and management
gets a **report** as JSON, HTML and Excel. Built as a learning/portfolio project for a junior PHP + SQL Server role
with integrations and support duties.

## What it shows

- **PHP 8.3** (plain, no framework) with **PDO + prepared statements** against **SQL Server 2022**
- **REST + JSON** with token authentication, validation (`422`), pagination and filters
- **Integration endpoint** (idempotent student import with per-row errors)
- **SQL**: schema with constraints, a reporting view, documented queries (`sql/queries.sql`)
- **Excel and HTML reports** generated from SQL (PhpSpreadsheet; total row is an `=SUM()` formula)
- **Postman collection** with test scripts, also run from the terminal with newman
- **Documentation** of requirements, flows, API examples and a support/incident checklist
- **Git + CI** (GitHub Actions workflow running the tests in containers)

## Run it

You need Docker. No PHP or SQL Server install is required.

```bash
cp .env.example .env
# edit .env: set SA_PASSWORD (strong: 8+ chars, upper, lower, digit, symbol) and STAFF_PASSWORD
docker compose up -d --build app      # API on http://localhost:8080 (database + migrations run automatically)
curl http://localhost:8080/api/health
```

Log in with `STAFF_EMAIL` / `STAFF_PASSWORD` from your `.env` (see [docs/api.md](docs/api.md)).

```bash
docker compose --profile test run --build --rm tests   # PHPUnit against a real SQL Server (separate database)
docker compose --profile api run --rm newman           # Postman collection against the running API
docker compose down -v                                 # stop and delete the data
```

## Endpoints

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/health` | liveness + database check |
| POST | `/api/auth/login`, `/api/auth/logout` | token auth |
| POST / GET | `/api/tickets` | create / list with filters and pagination |
| GET / PATCH | `/api/tickets/{id}` | read (with comments) / change status, priority, assignee |
| POST | `/api/tickets/{id}/comments` | staff comment |
| POST | `/api/integrations/students/import` | import 1 to 500 students |
| GET | `/api/students/{registration}` | student lookup |
| GET | `/api/reports/tickets/summary`, `.html`, `.xlsx` | report, optional `from` / `to` |

Details and real request/response examples: [docs/api.md](docs/api.md).

## Documentation

- [docs/api.md](docs/api.md): endpoints, errors, examples, Postman
- [docs/requirements.md](docs/requirements.md): requirements, status flow, sequence and data diagrams, decisions
- [docs/support-notes.md](docs/support-notes.md): how to investigate a reported problem
- [sql/001_schema.sql](sql/001_schema.sql) and [sql/queries.sql](sql/queries.sql): schema and documented queries

## Project layout

```
public/index.php     entry point
src/                 App (routes), Auth, Validator, Reports, Db, Request/Response
sql/                 schema migration + documented queries
bin/                 migrate.php, create-staff.php
tests/               Unit + Integration (PHPUnit)
postman/             collection + environment
docker-compose.yml   db, app, tests, newman
```

## What was actually tested

- **PHPUnit: 83 tests, 194 assertions passed** inside Docker against a real SQL Server 2022 (including SQL-injection strings in filters, status flow, import errors, report totals and the xlsx `=SUM()` result).
- **Newman: 20 requests, 20 test scripts, 0 failed** against the running API.
- The queries in `sql/queries.sql` were run against the database (they work; the demo data is tiny, so most results are small).

## Honest limits

- **No Crystal Reports / SSRS.** They need a paid licence and Windows. The report is SQL-based and exported to HTML and Excel instead.
- **No framework** (no Laravel) and **no front end**: it is an API only, on purpose, to keep the scope small.
- PHP's built-in server (`php -S`) is used for the demo. A real deployment would use PHP-FPM behind a web server; that was not set up.
- The `.xlsx` formulas were verified through PhpSpreadsheet's calculated value in a test, not by opening the file in Excel.
- The GitHub Actions workflow was written but not yet observed running on GitHub.
- No load, penetration or browser testing. Authentication is a simple staff token, with no roles or password reset.
- Passwords come from `.env` (git-ignored). The `.env.example` contains no secrets.

## Ticket status flow

`open -> in_progress -> resolved -> open` (reopen). Other jumps return `409`.
