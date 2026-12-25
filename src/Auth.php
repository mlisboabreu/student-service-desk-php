<?php
declare(strict_types=1);

namespace App;

use PDO;

final class Auth
{
    public function __construct(private PDO $db, private int $ttlMinutes = 480)
    {
    }

    /** @return array{token:string,expires_at:string}|null */
    public function login(string $email, string $password): ?array
    {
        $st = $this->db->prepare('SELECT id, password_hash FROM staff_users WHERE email = ?');
        $st->execute([strtolower(trim($email))]);
        $user = $st->fetch();
        // Same work and same answer for unknown email and wrong password.
        $hash = $user['password_hash'] ?? password_hash('x', PASSWORD_DEFAULT);
        if (!password_verify($password, $hash) || !$user) {
            return null;
        }
        $token = bin2hex(random_bytes(32));
        $expires = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify("+{$this->ttlMinutes} minutes");
        // Only the hash of the token is stored.
        $this->db->prepare('INSERT INTO api_tokens (token_hash, staff_id, expires_at) VALUES (?, ?, ?)')
            ->execute([hash('sha256', $token), $user['id'], $expires->format('Y-m-d H:i:s')]);
        return ['token' => $token, 'expires_at' => $expires->format('Y-m-d\TH:i:s\Z')];
    }

    /** @return array{id:int,name:string}|null the staff user for a valid, unexpired token */
    public function authenticate(?string $token): ?array
    {
        if ($token === null) {
            return null;
        }
        $st = $this->db->prepare(
            'SELECT s.id, s.name FROM api_tokens t JOIN staff_users s ON s.id = t.staff_id
             WHERE t.token_hash = ? AND t.expires_at > SYSUTCDATETIME()'
        );
        $st->execute([hash('sha256', $token)]);
        $row = $st->fetch();
        return $row ? ['id' => (int) $row['id'], 'name' => $row['name']] : null;
    }

    public function logout(string $token): void
    {
        $this->db->prepare('DELETE FROM api_tokens WHERE token_hash = ?')->execute([hash('sha256', $token)]);
    }
}
