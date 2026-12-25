<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\App;
use App\Db;
use App\Request;
use App\Response;
use PDO;
use PHPUnit\Framework\TestCase;

/** Runs the real application code against a real SQL Server database (DB_NAME, default service_desk_test). */
abstract class ApiTestCase extends TestCase
{
    protected const PASSWORD = 'correct-horse-battery';

    protected PDO $db;
    protected App $app;
    protected string $token = '';
    protected int $staffId = 0;

    protected function setUp(): void
    {
        putenv('DB_NAME=' . (getenv('DB_NAME') ?: 'service_desk_test'));
        $this->db = Db::connect();
        // Children first, because of the foreign keys.
        foreach (['ticket_comments', 'tickets', 'students', 'api_tokens', 'staff_users'] as $table) {
            $this->db->exec("DELETE FROM $table");
        }
        $this->db->prepare('INSERT INTO staff_users (name, email, password_hash) VALUES (?, ?, ?)')
            ->execute(['Test Staff', 'staff@example.com', password_hash(self::PASSWORD, PASSWORD_DEFAULT)]);
        $this->staffId = (int) $this->db->query("SELECT id FROM staff_users WHERE email = 'staff@example.com'")->fetchColumn();
        $this->app = new App($this->db);
        $this->token = $this->call('POST', '/api/auth/login', ['email' => 'staff@example.com', 'password' => self::PASSWORD], null)->decoded()['token'];
    }

    /** @param array<string,string> $query */
    protected function call(string $method, string $path, mixed $body = null, ?string $token = '', array $query = []): Response
    {
        $token = $token === '' ? $this->token : $token;
        $headers = $token !== null ? ['authorization' => "Bearer $token"] : [];
        $raw = $body === null ? '' : (is_string($body) ? $body : json_encode($body));
        return $this->app->handle(new Request($method, $path, $query, $headers, $raw));
    }

    protected function addStudent(string $registration = '202300001', string $name = 'Ana Souza'): void
    {
        $this->db->prepare('INSERT INTO students (registration, name, email, course) VALUES (?, ?, ?, ?)')
            ->execute([$registration, $name, 'ana@example.com', 'Computer Science']);
    }

    /** @return array<string,mixed> */
    protected function createTicket(string $registration = '202300001', array $override = []): array
    {
        $res = $this->call('POST', '/api/tickets', $override + [
            'student_registration' => $registration, 'category' => 'grades', 'subject' => 'Grade missing', 'description' => 'My grade is not shown.',
        ]);
        $this->assertSame(201, $res->status, $res->body);
        return $res->decoded();
    }
}
