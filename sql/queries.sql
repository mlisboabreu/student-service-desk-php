-- Support queries for the service desk (T-SQL). Each one starts with the question it answers.
-- Run with:  docker compose exec -T db /opt/mssql-tools18/bin/sqlcmd -C -S localhost -U sa -P "$SA_PASSWORD" -d service_desk -i /dev/stdin < sql/queries.sql

-- 1. How many tickets are in each status? (GROUP BY)
SELECT status, COUNT(*) AS tickets
FROM tickets
GROUP BY status
ORDER BY tickets DESC;

-- 2. Which students opened more than one ticket? (JOIN + GROUP BY + HAVING)
SELECT s.registration, s.name, COUNT(*) AS tickets
FROM tickets t
JOIN students s ON s.id = t.student_id
GROUP BY s.registration, s.name
HAVING COUNT(*) > 1
ORDER BY tickets DESC;

-- 3. Open tickets older than 48 hours, oldest first (date arithmetic with DATEDIFF)
SELECT t.id, s.registration, t.category, t.priority,
       DATEDIFF(HOUR, t.created_at, SYSUTCDATETIME()) AS hours_waiting
FROM tickets t
JOIN students s ON s.id = t.student_id
WHERE t.status <> 'resolved'
  AND t.created_at < DATEADD(HOUR, -48, SYSUTCDATETIME())
ORDER BY t.created_at;

-- 4. Average hours to resolve, per category (only resolved tickets; AVG ignores NULL)
SELECT category,
       COUNT(resolved_at) AS resolved_tickets,
       AVG(DATEDIFF(MINUTE, created_at, resolved_at) / 60.0) AS avg_hours
FROM tickets
GROUP BY category;

-- 5. Students that have never opened a ticket (LEFT JOIN + IS NULL)
SELECT s.registration, s.name
FROM students s
LEFT JOIN tickets t ON t.student_id = s.id
WHERE t.id IS NULL;

-- 6. Tickets without any comment from staff (NOT EXISTS)
SELECT t.id, t.subject, t.status
FROM tickets t
WHERE NOT EXISTS (SELECT 1 FROM ticket_comments c WHERE c.ticket_id = t.id);

-- 7. The report view used by the API: one row per category and status
SELECT * FROM vw_ticket_summary ORDER BY category, status;
