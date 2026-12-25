# API reference

Base URL (local): `http://localhost:8080`. All bodies are JSON (`Content-Type: application/json`).
All endpoints except `/api/health` and `/api/auth/login` need `Authorization: Bearer <token>`.
The examples below are real responses captured from the running app (dates and tokens will differ).

## Conventions

| Topic | Rule |
|---|---|
| Success | `200` read/update, `201` created, `204` no body |
| Validation error | `422` with `{"errors":[{"field":"...","message":"..."}]}` |
| Not authenticated | `401` + `WWW-Authenticate: Bearer` |
| Not found | `404`, same error format |
| Forbidden status change | `409`, same error format |
| Dates | UTC, ISO 8601 (`2026-12-25T00:03:07Z`) |
| Pagination | `?page=1&per_page=20` (`per_page` 1 to 100), response has `page`, `per_page`, `total` |

## Authentication

```bash
curl -X POST http://localhost:8080/api/auth/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"staff@example.com","password":"<your STAFF_PASSWORD>"}'
```
```json
{"token":"<opaque token>","expires_at":"2026-12-25T08:03:06Z"}
```
The token is random; only its SHA-256 hash is stored in `api_tokens`. It expires after `TOKEN_TTL_MINUTES` (default 480).
`POST /api/auth/logout` revokes it (`204`).

## Tickets

| Method | Path | Notes |
|---|---|---|
| POST | `/api/tickets` | create (status starts as `open`) |
| GET | `/api/tickets` | filters: `status`, `category`, `priority`, `student_registration` |
| GET | `/api/tickets/{id}` | includes `comments` |
| PATCH | `/api/tickets/{id}` | change `status`, `priority` or `assigned_to` |
| POST | `/api/tickets/{id}/comments` | body `{"body":"..."}` |

Allowed values: category `enrollment, grades, financial, access, other`; priority `low, medium, high`;
status `open, in_progress, resolved`.

Create:
```json
{"student_registration":"202300009","category":"financial","subject":"Invoice twice","description":"Charged two times.","priority":"medium"}
```
Response `201`:
```json
{"id":2,"student_registration":"202300009","student_name":"Carla Dias","category":"financial","subject":"Invoice twice","description":"Charged two times.","priority":"medium","status":"open","assigned_to":null,"created_at":"2026-12-25T00:03:07Z","resolved_at":null}
```

List (`GET /api/tickets?status=open&per_page=5`):
```json
{"data":[{"id":2,"student_registration":"202300009","...":"..."}],"page":1,"per_page":5,"total":1}
```

Status flow is enforced (see [requirements](requirements.md)). Trying `open -> resolved` returns:
```json
{"errors":[{"field":"status","message":"cannot change status from open to resolved"}]}
```

Validation error example (`422`):
```json
{"errors":[{"field":"student_registration","message":"must be 6 to 10 digits"},{"field":"category","message":"must be one of: enrollment, grades, financial, access, other"},{"field":"subject","message":"must be text between 3 and 120 characters"},{"field":"description","message":"must be text between 1 and 2000 characters"}]}
```

Get one ticket (with comments):
```json
{"id":1,"student_registration":"202300001","student_name":"Ana Souza","category":"grades","subject":"Grade not shown","description":"My final grade is missing in the portal.","priority":"high","status":"resolved","assigned_to":null,"created_at":"2026-12-24T23:59:33Z","resolved_at":"2026-12-24T23:59:33Z","comments":[{"id":1,"staff_id":1,"staff_name":"Demo Staff","body":"Grade corrected, please check the portal.","created_at":"2026-12-24T23:59:33Z"}]}
```

## Integration: student import

`POST /api/integrations/students/import` simulates the academic system sending its student list.
Rows are inserted or updated by `registration` (idempotent: sending the same file twice is safe).
A bad row is rejected with its position and does not stop the others. Limit: 1 to 500 rows per call.

```json
{"students":[
  {"registration":"202300009","name":"Carla Dias","email":"carla@example.com","course":"Law"},
  {"registration":"12","name":"X","email":"bad","course":""}
]}
```
Response `200`:
```json
{"created":1,"updated":0,"rejected":[{"index":1,"errors":[{"field":"registration","message":"must be 6 to 10 digits"},{"field":"name","message":"must be text between 2 and 120 characters"},{"field":"email","message":"a valid email is required"},{"field":"course","message":"must be text between 2 and 120 characters"}]}]}
```
`GET /api/students/{registration}` returns `registration, name, email, course`.

## Reports

Optional filters `from` and `to` (`YYYY-MM-DD`, based on ticket creation date).

| Path | Output |
|---|---|
| `/api/reports/tickets/summary` | JSON: totals, by category, ticket list |
| `/api/reports/tickets.html` | simple HTML table, printable |
| `/api/reports/tickets.xlsx` | Excel file; the Total row is an `=SUM()` formula; registration stays a text cell so leading zeros are kept |

Summary example:
```json
{"from":null,"to":null,"totals":{"total":1,"open":0,"in_progress":0,"resolved":1},"by_category":[{"category":"grades","total":1,"...":"...","avg_resolution_hours":0}],"tickets":["..."]}
```

## Postman

`postman/service-desk.postman_collection.json` has 20 requests, each with test scripts (status codes,
body fields, error format, a token saved to a collection variable and reused by the next requests).
Import it plus `postman/local.postman_environment.json` into Postman, or run it from the terminal:

```bash
docker compose up -d --build app
docker compose --profile api run --rm newman
```
