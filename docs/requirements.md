# Requirements and flows

Small, realistic scope for a university service desk. The API is what an integration partner or a front end would call.

## Requirements

| # | Requirement | Where |
|---|---|---|
| R1 | Staff log in and receive an expiring token | `Auth.php`, `POST /api/auth/login` |
| R2 | Register a ticket for a known student | `POST /api/tickets` |
| R3 | Follow a ticket through a fixed status flow | `PATCH /api/tickets/{id}` |
| R4 | Staff comment on tickets | `POST /api/tickets/{id}/comments` |
| R5 | The academic system sends the student list (integration) | `POST /api/integrations/students/import` |
| R6 | Management gets a report in screen/print and Excel form | `/api/reports/tickets.*` |
| R7 | Every input is validated and errors are readable | `Validator.php`, `422` format |
| R8 | Data lives in SQL Server with constraints | `sql/001_schema.sql` |

## Ticket status flow

```mermaid
stateDiagram-v2
    [*] --> open
    open --> in_progress
    in_progress --> resolved
    resolved --> open: reopened
```
`resolved_at` is set when entering `resolved` and cleared when the ticket is reopened.

## Integration flow (student import)

```mermaid
sequenceDiagram
    participant A as Academic system
    participant S as Service desk API
    participant D as SQL Server
    A->>S: POST /api/integrations/students/import (Bearer token)
    S->>S: validate each row
    S->>D: insert or update by registration (one transaction)
    S-->>A: created / updated / rejected rows with index
```

## Data model

```mermaid
erDiagram
    students ||--o{ tickets : opens
    staff_users ||--o{ ticket_comments : writes
    tickets ||--o{ ticket_comments : has
    staff_users ||--o{ api_tokens : owns
```

## Decisions

- Plain PHP + PDO (no framework): the point is to show the basics (routing, validation, prepared statements).
- All SQL uses prepared statements; filters are never concatenated (tested with injection strings).
- SQL Server is used because the vaga asks for it; the schema uses `CHECK` constraints and a reporting view.
- Crystal Reports / SSRS are not used (paid licence / Windows only). The report is built from SQL and exported as HTML and Excel.
