<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Request;
use PHPUnit\Framework\TestCase;

final class RequestTest extends TestCase
{
    public function testBearerTokenIsExtracted(): void
    {
        $r = new Request('GET', '/', [], ['authorization' => 'Bearer abc123']);
        $this->assertSame('abc123', $r->bearerToken());
    }

    public function testOtherSchemesAndMissingHeaderGiveNull(): void
    {
        $this->assertNull((new Request('GET', '/', [], ['authorization' => 'Basic abc']))->bearerToken());
        $this->assertNull((new Request('GET', '/'))->bearerToken());
        $this->assertNull((new Request('GET', '/', [], ['authorization' => 'Bearer']))->bearerToken());
    }

    public function testHeaderLookupIsCaseInsensitive(): void
    {
        $r = new Request('GET', '/', [], ['content-type' => 'application/json']);
        $this->assertSame('application/json', $r->header('Content-Type'));
    }

    public function testInvalidOrEmptyJsonGivesNull(): void
    {
        $this->assertNull((new Request('POST', '/', [], [], '{bad'))->json());
        $this->assertNull((new Request('POST', '/'))->json());
        $this->assertSame(['a' => 1], (new Request('POST', '/', [], [], '{"a":1}'))->json());
    }
}
