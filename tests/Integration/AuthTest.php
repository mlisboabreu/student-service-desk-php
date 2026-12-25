<?php
declare(strict_types=1);

namespace Tests\Integration;

final class AuthTest extends ApiTestCase
{
    public function testLoginReturnsATokenWithExpiry(): void
    {
        $res = $this->call('POST', '/api/auth/login', ['email' => 'staff@example.com', 'password' => self::PASSWORD], null);
        $this->assertSame(200, $res->status);
        $this->assertSame(64, strlen($res->decoded()['token']));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $res->decoded()['expires_at']);
    }

    public function testEmailIsCaseInsensitive(): void
    {
        $res = $this->call('POST', '/api/auth/login', ['email' => ' STAFF@Example.com ', 'password' => self::PASSWORD], null);
        $this->assertSame(200, $res->status);
    }

    public function testWrongPasswordAndUnknownEmailGiveTheSameAnswer(): void
    {
        $wrong = $this->call('POST', '/api/auth/login', ['email' => 'staff@example.com', 'password' => 'nope'], null);
        $unknown = $this->call('POST', '/api/auth/login', ['email' => 'nobody@example.com', 'password' => 'nope'], null);
        $this->assertSame(401, $wrong->status);
        $this->assertSame($wrong->body, $unknown->body);
    }

    public function testLoginWithoutFieldsIs422(): void
    {
        $this->assertSame(422, $this->call('POST', '/api/auth/login', ['email' => 'x@y.co'], null)->status);
        $this->assertSame(422, $this->call('POST', '/api/auth/login', '{bad json', null)->status);
    }

    public function testProtectedRoutesNeedAToken(): void
    {
        foreach ([['GET', '/api/tickets'], ['POST', '/api/tickets'], ['GET', '/api/reports/tickets/summary'], ['POST', '/api/integrations/students/import']] as [$m, $p]) {
            $res = $this->call($m, $p, null, null);
            $this->assertSame(401, $res->status, "$m $p");
            $this->assertSame('Bearer', $res->headers['WWW-Authenticate']);
        }
    }

    public function testGarbageTokenIsRejected(): void
    {
        $this->assertSame(401, $this->call('GET', '/api/tickets', null, 'not-a-real-token')->status);
    }

    public function testExpiredTokenIsRejected(): void
    {
        $this->db->exec("UPDATE api_tokens SET expires_at = DATEADD(MINUTE, -1, SYSUTCDATETIME())");
        $this->assertSame(401, $this->call('GET', '/api/tickets')->status);
    }

    public function testLogoutInvalidatesTheToken(): void
    {
        $this->assertSame(200, $this->call('GET', '/api/tickets')->status);
        $this->assertSame(204, $this->call('POST', '/api/auth/logout')->status);
        $this->assertSame(401, $this->call('GET', '/api/tickets')->status);
    }

    public function testOnlyAHashOfTheTokenIsStored(): void
    {
        $stored = $this->db->query('SELECT token_hash FROM api_tokens')->fetchColumn();
        $this->assertSame(hash('sha256', $this->token), $stored);
        $this->assertNotSame($this->token, $stored);
    }

    public function testPasswordIsStoredHashed(): void
    {
        $hash = $this->db->query("SELECT password_hash FROM staff_users WHERE email = 'staff@example.com'")->fetchColumn();
        $this->assertNotSame(self::PASSWORD, $hash);
        $this->assertTrue(password_verify(self::PASSWORD, $hash));
    }

    public function testHealthNeedsNoToken(): void
    {
        $this->assertSame(200, $this->call('GET', '/api/health', null, null)->status);
    }

    public function testUnknownRouteIs404(): void
    {
        $this->assertSame(404, $this->call('GET', '/api/nothing')->status);
    }
}
