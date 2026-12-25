<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase
{
    #[DataProvider('validEmails')]
    public function testValidEmails(string $email): void
    {
        $this->assertNull(Validator::email($email));
    }

    public static function validEmails(): array
    {
        return [['a@b.co'], ['first.last+tag@sub.domain.org']];
    }

    #[DataProvider('invalidEmails')]
    public function testInvalidEmails(mixed $email): void
    {
        $this->assertNotNull(Validator::email($email));
    }

    public static function invalidEmails(): array
    {
        return [[''], ['no-at'], ['a@'], ['a b@c.com'], [null], [123], [str_repeat('a', 250) . '@b.co']];
    }

    #[DataProvider('registrations')]
    public function testRegistration(mixed $value, bool $valid): void
    {
        $this->assertSame($valid, Validator::registration($value) === null);
    }

    public static function registrations(): array
    {
        // Boundary values: 5 digits | 6 .. 10 digits | 11 digits
        return [['12345', false], ['123456', true], ['1234567890', true], ['12345678901', false], ['12a456', false], [123456, false], ['', false]];
    }

    #[DataProvider('textLengths')]
    public function testTextLengthBoundaries(mixed $value, bool $valid): void
    {
        $this->assertSame($valid, Validator::text($value, 3, 120) === null);
    }

    public static function textLengths(): array
    {
        return [
            ['ab', false], ['abc', true], [str_repeat('x', 120), true], [str_repeat('x', 121), false],
            ['  ab  ', false], // spaces do not count
            ['áéí', true],      // counted as characters, not bytes
            [null, false], [['abc'], false],
        ];
    }

    public function testOneOf(): void
    {
        $this->assertNull(Validator::oneOf('grades', Validator::CATEGORIES));
        $this->assertNotNull(Validator::oneOf('Grades', Validator::CATEGORIES));
        $this->assertNotNull(Validator::oneOf(null, Validator::CATEGORIES));
    }

    #[DataProvider('dates')]
    public function testDate(mixed $value, bool $valid): void
    {
        $this->assertSame($valid, Validator::date($value) === null);
    }

    public static function dates(): array
    {
        return [['2026-12-24', true], ['2024-02-29', true], ['2026-02-29', false], ['2026-13-01', false], ['24/12/2026', false], ['2026-1-1', false], [20261224, false]];
    }

    #[DataProvider('transitions')]
    public function testStatusTransitions(string $from, string $to, bool $allowed): void
    {
        $this->assertSame($allowed, Validator::canTransition($from, $to));
    }

    public static function transitions(): array
    {
        return [
            ['open', 'in_progress', true], ['in_progress', 'resolved', true], ['resolved', 'open', true],
            ['open', 'resolved', false], ['in_progress', 'open', false], ['resolved', 'in_progress', false],
            ['open', 'open', false],
        ];
    }
}
