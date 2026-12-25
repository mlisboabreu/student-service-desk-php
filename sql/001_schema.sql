-- T-SQL (SQL Server 2022). Run by bin/migrate.php; "GO" separates batches.

CREATE TABLE staff_users (
    id            INT IDENTITY(1,1) PRIMARY KEY,
    name          NVARCHAR(100) NOT NULL,
    email         NVARCHAR(254) NOT NULL UNIQUE,
    password_hash NVARCHAR(255) NOT NULL,
    created_at    DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME()
);
GO

CREATE TABLE api_tokens (
    token_hash CHAR(64) NOT NULL PRIMARY KEY,
    staff_id   INT NOT NULL REFERENCES staff_users(id),
    expires_at DATETIME2 NOT NULL,
    created_at DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME()
);
GO

CREATE TABLE students (
    id           INT IDENTITY(1,1) PRIMARY KEY,
    registration VARCHAR(10) NOT NULL UNIQUE,
    name         NVARCHAR(120) NOT NULL,
    email        NVARCHAR(254) NOT NULL,
    course       NVARCHAR(120) NOT NULL,
    updated_at   DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME()
);
GO

CREATE TABLE tickets (
    id          INT IDENTITY(1,1) PRIMARY KEY,
    student_id  INT NOT NULL REFERENCES students(id),
    category    VARCHAR(20) NOT NULL CHECK (category IN ('enrollment','grades','financial','access','other')),
    subject     NVARCHAR(120) NOT NULL,
    description NVARCHAR(2000) NOT NULL,
    priority    VARCHAR(10) NOT NULL CHECK (priority IN ('low','medium','high')),
    status      VARCHAR(12) NOT NULL CHECK (status IN ('open','in_progress','resolved')),
    assigned_to INT NULL REFERENCES staff_users(id),
    created_at  DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME(),
    resolved_at DATETIME2 NULL
);
GO

CREATE INDEX ix_tickets_status ON tickets (status, created_at);
CREATE INDEX ix_tickets_student ON tickets (student_id);
GO

CREATE TABLE ticket_comments (
    id         INT IDENTITY(1,1) PRIMARY KEY,
    ticket_id  INT NOT NULL REFERENCES tickets(id),
    staff_id   INT NOT NULL REFERENCES staff_users(id),
    body       NVARCHAR(2000) NOT NULL,
    created_at DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME()
);
GO

-- Reusable summary: one row per category and status. Used by the reports and documented in sql/queries.sql.
CREATE VIEW vw_ticket_summary AS
SELECT category,
       status,
       COUNT(*) AS tickets,
       AVG(CASE WHEN resolved_at IS NOT NULL THEN DATEDIFF(MINUTE, created_at, resolved_at) / 60.0 END) AS avg_resolution_hours
FROM tickets
GROUP BY category, status;
GO
