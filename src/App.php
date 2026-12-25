<?php
declare(strict_types=1);

namespace App;

use PDO;

/** Routing and request handling. Kept in one file on purpose: the API is small. */
final class App
{
    private ?PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo;
    }

    private function db(): PDO
    {
        return $this->pdo ??= Db::connect();
    }

    public function handle(Request $r): Response
    {
        try {
            return $this->route($r);
        } catch (\Throwable $e) {
            error_log($e::class . ': ' . $e->getMessage());
            return Response::error(500, 'server', 'unexpected error');
        }
    }

    private function route(Request $r): Response
    {
        $m = $r->method;
        $p = rtrim($r->path, '/') ?: '/';

        if ($p === '/api/health' && $m === 'GET') {
            $this->db()->query('SELECT 1');
            return Response::json(200, ['status' => 'ok']);
        }
        if ($p === '/api/auth/login' && $m === 'POST') {
            return $this->login($r);
        }

        // Everything below needs a valid bearer token.
        $auth = new Auth($this->db(), (int) Config::env('TOKEN_TTL_MINUTES', '480'));
        $staff = $auth->authenticate($r->bearerToken());
        if ($staff === null) {
            return new Response(401, json_encode(['errors' => [['field' => 'authorization', 'message' => 'missing, invalid or expired token']]]), [
                'Content-Type' => 'application/json',
                'WWW-Authenticate' => 'Bearer',
            ]);
        }

        if ($p === '/api/auth/logout' && $m === 'POST') {
            $auth->logout((string) $r->bearerToken());
            return new Response(204, '', []);
        }
        if ($p === '/api/tickets' && $m === 'POST') {
            return $this->createTicket($r);
        }
        if ($p === '/api/tickets' && $m === 'GET') {
            return $this->listTickets($r);
        }
        if (preg_match('#^/api/tickets/(\d+)$#', $p, $x)) {
            if ($m === 'GET') {
                return $this->getTicket((int) $x[1]);
            }
            if ($m === 'PATCH') {
                return $this->updateTicket((int) $x[1], $r);
            }
        }
        if (preg_match('#^/api/tickets/(\d+)/comments$#', $p, $x) && $m === 'POST') {
            return $this->addComment((int) $x[1], $r, $staff['id']);
        }
        if ($p === '/api/integrations/students/import' && $m === 'POST') {
            return $this->importStudents($r);
        }
        if (preg_match('#^/api/students/(\d+)$#', $p, $x) && $m === 'GET') {
            return $this->getStudent($x[1]);
        }
        if (preg_match('#^/api/reports/tickets(?:/summary|\.html|\.xlsx)$#', $p) && $m === 'GET') {
            return $this->report($p, $r);
        }
        return Response::error(404, 'path', 'not found');
    }

    // ---------- auth ----------

    private function login(Request $r): Response
    {
        $b = $r->json();
        if (!is_array($b) || !is_string($b['email'] ?? null) || !is_string($b['password'] ?? null)) {
            return Response::errors(422, [['field' => 'body', 'message' => 'email and password are required']]);
        }
        $result = (new Auth($this->db(), (int) Config::env('TOKEN_TTL_MINUTES', '480')))->login($b['email'], $b['password']);
        if ($result === null) {
            return Response::error(401, 'credentials', 'invalid email or password');
        }
        return Response::json(200, $result);
    }

    // ---------- tickets ----------

    private const TICKET_SELECT = "SELECT t.id, s.registration AS student_registration, s.name AS student_name, t.category,
            t.subject, t.description, t.priority, t.status, t.assigned_to,
            CONVERT(varchar(19), t.created_at, 126) AS created_at, CONVERT(varchar(19), t.resolved_at, 126) AS resolved_at
        FROM tickets t JOIN students s ON s.id = t.student_id";

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function shapeTicket(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['assigned_to'] = $row['assigned_to'] === null ? null : (int) $row['assigned_to'];
        $row['created_at'] .= 'Z';
        $row['resolved_at'] = $row['resolved_at'] === null ? null : $row['resolved_at'] . 'Z';
        return $row;
    }

    private function createTicket(Request $r): Response
    {
        $b = $r->json();
        if (!is_array($b)) {
            return Response::errors(422, [['field' => 'body', 'message' => 'JSON object expected']]);
        }
        $b['priority'] = $b['priority'] ?? 'medium';
        $checks = [
            'student_registration' => Validator::registration($b['student_registration'] ?? null),
            'category' => Validator::oneOf($b['category'] ?? null, Validator::CATEGORIES),
            'subject' => Validator::text($b['subject'] ?? null, 3, 120),
            'description' => Validator::text($b['description'] ?? null, 1, 2000),
            'priority' => Validator::oneOf($b['priority'], Validator::PRIORITIES),
        ];
        $errors = $this->collect($checks);
        if ($errors) {
            return Response::errors(422, $errors);
        }
        $st = $this->db()->prepare('SELECT id FROM students WHERE registration = ?');
        $st->execute([$b['student_registration']]);
        $studentId = $st->fetchColumn();
        if ($studentId === false) {
            return Response::error(404, 'student_registration', 'student not found');
        }
        $ins = $this->db()->prepare(
            "INSERT INTO tickets (student_id, category, subject, description, priority, status)
             OUTPUT INSERTED.id VALUES (?, ?, ?, ?, ?, 'open')"
        );
        $ins->execute([$studentId, $b['category'], trim($b['subject']), trim($b['description']), $b['priority']]);
        $id = (int) $ins->fetchColumn();
        return Response::json(201, $this->loadTicket($id));
    }

    /** @return array<string,mixed>|null */
    private function loadTicket(int $id): ?array
    {
        $st = $this->db()->prepare(self::TICKET_SELECT . ' WHERE t.id = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        return $row ? $this->shapeTicket($row) : null;
    }

    private function listTickets(Request $r): Response
    {
        $q = $r->query;
        $errors = [];
        $where = [];
        $params = [];
        foreach (['status' => Validator::STATUSES, 'category' => Validator::CATEGORIES, 'priority' => Validator::PRIORITIES] as $f => $allowed) {
            if (isset($q[$f])) {
                if (Validator::oneOf($q[$f], $allowed) !== null) {
                    $errors[] = ['field' => $f, 'message' => 'must be one of: ' . implode(', ', $allowed)];
                } else {
                    $where[] = "t.$f = ?";
                    $params[] = $q[$f];
                }
            }
        }
        if (isset($q['student_registration']) && is_string($q['student_registration'])) {
            $where[] = 's.registration = ?';
            $params[] = $q['student_registration'];
        }
        $page = (int) ($q['page'] ?? 1);
        $perPage = (int) ($q['per_page'] ?? 20);
        if ($page < 1) {
            $errors[] = ['field' => 'page', 'message' => 'must be 1 or more'];
        }
        if ($perPage < 1 || $perPage > 100) {
            $errors[] = ['field' => 'per_page', 'message' => 'must be from 1 to 100'];
        }
        if ($errors) {
            return Response::errors(422, $errors);
        }
        $w = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $count = $this->db()->prepare('SELECT COUNT(*) FROM tickets t JOIN students s ON s.id = t.student_id' . $w);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $offset = ($page - 1) * $perPage; // both are validated integers
        $st = $this->db()->prepare(self::TICKET_SELECT . $w . " ORDER BY t.id DESC OFFSET $offset ROWS FETCH NEXT $perPage ROWS ONLY");
        $st->execute($params);
        return Response::json(200, [
            'data' => array_map(fn ($row) => $this->shapeTicket($row), $st->fetchAll()),
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
        ]);
    }

    private function getTicket(int $id): Response
    {
        $t = $this->loadTicket($id);
        if ($t === null) {
            return Response::error(404, 'id', 'ticket not found');
        }
        $st = $this->db()->prepare(
            "SELECT c.id, c.staff_id, u.name AS staff_name, c.body, CONVERT(varchar(19), c.created_at, 126) AS created_at
             FROM ticket_comments c JOIN staff_users u ON u.id = c.staff_id WHERE c.ticket_id = ? ORDER BY c.id"
        );
        $st->execute([$id]);
        $t['comments'] = array_map(function ($c) {
            $c['id'] = (int) $c['id'];
            $c['staff_id'] = (int) $c['staff_id'];
            $c['created_at'] .= 'Z';
            return $c;
        }, $st->fetchAll());
        return Response::json(200, $t);
    }

    private function updateTicket(int $id, Request $r): Response
    {
        $b = $r->json();
        if (!is_array($b) || array_diff(array_keys($b), ['status', 'priority', 'assigned_to']) || !$b) {
            return Response::errors(422, [['field' => 'body', 'message' => 'send one or more of: status, priority, assigned_to']]);
        }
        $errors = [];
        if (array_key_exists('status', $b) && ($e = Validator::oneOf($b['status'], Validator::STATUSES))) {
            $errors[] = ['field' => 'status', 'message' => $e];
        }
        if (array_key_exists('priority', $b) && ($e = Validator::oneOf($b['priority'], Validator::PRIORITIES))) {
            $errors[] = ['field' => 'priority', 'message' => $e];
        }
        if (array_key_exists('assigned_to', $b) && $b['assigned_to'] !== null && !is_int($b['assigned_to'])) {
            $errors[] = ['field' => 'assigned_to', 'message' => 'must be a staff user id or null'];
        }
        if ($errors) {
            return Response::errors(422, $errors);
        }
        $cur = $this->db()->prepare('SELECT status FROM tickets WHERE id = ?');
        $cur->execute([$id]);
        $current = $cur->fetchColumn();
        if ($current === false) {
            return Response::error(404, 'id', 'ticket not found');
        }
        $sets = [];
        $params = [];
        if (isset($b['status']) && $b['status'] !== $current) {
            if (!Validator::canTransition($current, $b['status'])) {
                return Response::error(409, 'status', "cannot change status from $current to {$b['status']}");
            }
            $sets[] = 'status = ?';
            $params[] = $b['status'];
            $sets[] = $b['status'] === 'resolved' ? 'resolved_at = SYSUTCDATETIME()' : 'resolved_at = NULL';
        }
        if (isset($b['priority'])) {
            $sets[] = 'priority = ?';
            $params[] = $b['priority'];
        }
        if (array_key_exists('assigned_to', $b)) {
            if ($b['assigned_to'] !== null) {
                $s = $this->db()->prepare('SELECT 1 FROM staff_users WHERE id = ?');
                $s->execute([$b['assigned_to']]);
                if ($s->fetchColumn() === false) {
                    return Response::error(404, 'assigned_to', 'staff user not found');
                }
            }
            $sets[] = 'assigned_to = ?';
            $params[] = $b['assigned_to'];
        }
        if ($sets) {
            $params[] = $id;
            $this->db()->prepare('UPDATE tickets SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
        }
        return Response::json(200, $this->loadTicket($id));
    }

    private function addComment(int $ticketId, Request $r, int $staffId): Response
    {
        $b = $r->json();
        $err = is_array($b) ? Validator::text($b['body'] ?? null, 1, 2000) : 'must be text between 1 and 2000 characters';
        if ($err !== null) {
            return Response::error(422, 'body', $err);
        }
        $s = $this->db()->prepare('SELECT 1 FROM tickets WHERE id = ?');
        $s->execute([$ticketId]);
        if ($s->fetchColumn() === false) {
            return Response::error(404, 'id', 'ticket not found');
        }
        $this->db()->prepare('INSERT INTO ticket_comments (ticket_id, staff_id, body) VALUES (?, ?, ?)')
            ->execute([$ticketId, $staffId, trim($b['body'])]);
        return Response::json(201, $this->getTicket($ticketId)->decoded());
    }

    // ---------- students and integration ----------

    private function getStudent(string $registration): Response
    {
        $st = $this->db()->prepare('SELECT registration, name, email, course FROM students WHERE registration = ?');
        $st->execute([$registration]);
        $row = $st->fetch();
        return $row ? Response::json(200, $row) : Response::error(404, 'registration', 'student not found');
    }

    /**
     * Integration endpoint: the academic system sends students as JSON. Valid rows are inserted or updated
     * (matched by registration number). Invalid rows are reported with their position and do not stop the others.
     */
    private function importStudents(Request $r): Response
    {
        $b = $r->json();
        $rows = is_array($b) ? ($b['students'] ?? null) : null;
        if (!is_array($rows) || !array_is_list($rows) || count($rows) === 0 || count($rows) > 500) {
            return Response::errors(422, [['field' => 'students', 'message' => 'send a list of 1 to 500 students']]);
        }
        $created = 0;
        $updated = 0;
        $rejected = [];
        $db = $this->db();
        $db->beginTransaction();
        try {
            $find = $db->prepare('SELECT id FROM students WHERE registration = ?');
            $insert = $db->prepare('INSERT INTO students (registration, name, email, course) VALUES (?, ?, ?, ?)');
            $update = $db->prepare('UPDATE students SET name = ?, email = ?, course = ?, updated_at = SYSUTCDATETIME() WHERE id = ?');
            $seen = [];
            foreach ($rows as $i => $s) {
                $s = is_array($s) ? $s : [];
                $errs = $this->collect([
                    'registration' => Validator::registration($s['registration'] ?? null),
                    'name' => Validator::text($s['name'] ?? null, 2, 120),
                    'email' => Validator::email($s['email'] ?? null),
                    'course' => Validator::text($s['course'] ?? null, 2, 120),
                ]);
                if (!$errs && isset($seen[$s['registration']])) {
                    $errs[] = ['field' => 'registration', 'message' => 'repeated in this file'];
                }
                if ($errs) {
                    $rejected[] = ['index' => $i, 'errors' => $errs];
                    continue;
                }
                $seen[$s['registration']] = true;
                $find->execute([$s['registration']]);
                $id = $find->fetchColumn();
                if ($id === false) {
                    $insert->execute([$s['registration'], trim($s['name']), trim($s['email']), trim($s['course'])]);
                    $created++;
                } else {
                    $update->execute([trim($s['name']), trim($s['email']), trim($s['course']), $id]);
                    $updated++;
                }
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return Response::json(200, ['created' => $created, 'updated' => $updated, 'rejected' => $rejected]);
    }

    // ---------- reports ----------

    private function report(string $path, Request $r): Response
    {
        $errors = [];
        foreach (['from', 'to'] as $f) {
            if (isset($r->query[$f]) && ($e = Validator::date($r->query[$f]))) {
                $errors[] = ['field' => $f, 'message' => $e];
            }
        }
        if (!$errors && isset($r->query['from'], $r->query['to']) && $r->query['from'] > $r->query['to']) {
            $errors[] = ['field' => 'from', 'message' => 'must not be after to'];
        }
        if ($errors) {
            return Response::errors(422, $errors);
        }
        $reports = new Reports($this->db());
        $data = $reports->build($r->query['from'] ?? null, $r->query['to'] ?? null);
        return match (true) {
            str_ends_with($path, '.html') => new Response(200, $reports->html($data), ['Content-Type' => 'text/html; charset=utf-8']),
            str_ends_with($path, '.xlsx') => new Response(200, $reports->xlsx($data), [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="tickets-report.xlsx"',
            ]),
            default => Response::json(200, $data),
        };
    }

    /** @param array<string,?string> $checks @return list<array{field:string,message:string}> */
    private function collect(array $checks): array
    {
        $errors = [];
        foreach ($checks as $field => $msg) {
            if ($msg !== null) {
                $errors[] = ['field' => $field, 'message' => $msg];
            }
        }
        return $errors;
    }
}
