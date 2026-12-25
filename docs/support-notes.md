# Support and incident investigation notes

How to investigate a problem reported on this API. Everything below was checked against the running stack.

## 1. Reproduce with the same request

1. Get a token (`/api/auth/login`). A `401` on every call usually means an expired or missing token.
2. Repeat the call with `curl -i` (shows status and headers). The body always has the same error format, so read `errors[].field` first.
3. Run the Postman collection (`docker compose --profile api run --rm newman`). If it passes, the API is fine and the problem is in the request or data.

## 2. Common situations

| Symptom | Likely cause | Check |
|---|---|---|
| `401` right after login | token expired (`TOKEN_TTL_MINUTES`) or header missing `Bearer ` | login again |
| `422` on create ticket | invalid field, see `errors` | `docs/api.md` allowed values |
| `404 student not found` on create ticket | student never imported | `GET /api/students/{registration}`, then import |
| `409` on PATCH | forbidden status jump | status flow in `docs/requirements.md` |
| Import says `rejected` | bad row; others were saved | read `rejected[].index` and `errors` |
| Registration looks like a number in Excel | cell type | the API writes it as a text cell (checked in a test); format as Text if the file is edited |
| App container restarts | database not ready | `docker compose logs app db`; migration retries for about 60 s |

## 3. Look at the data

`sql/queries.sql` has documented T-SQL queries (counts by status, students with several tickets, tickets waiting more than 48 h, average resolution time, orphans). Run:

```bash
docker compose exec -T db /opt/mssql-tools18/bin/sqlcmd -C -S localhost -U sa -P "$SA_PASSWORD" -d service_desk -i /dev/stdin < sql/queries.sql
```

## 4. Logs

```bash
docker compose logs --tail=100 app
```
Note: PHP's built-in server prints one line per request. It is a demo server; production would use PHP-FPM behind a web server, which was not set up here.
