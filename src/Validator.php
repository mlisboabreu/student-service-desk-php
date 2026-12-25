<?php
declare(strict_types=1);

namespace App;

/** Small, explicit validation helpers. Every method returns an error message or null. */
final class Validator
{
    public const CATEGORIES = ['enrollment', 'grades', 'financial', 'access', 'other'];
    public const PRIORITIES = ['low', 'medium', 'high'];
    public const STATUSES = ['open', 'in_progress', 'resolved'];

    /** Allowed status changes. Anything else is a 409. */
    public const TRANSITIONS = [
        'open' => ['in_progress'],
        'in_progress' => ['resolved'],
        'resolved' => ['open'],
    ];

    public static function email(mixed $v): ?string
    {
        return is_string($v) && strlen($v) <= 254 && filter_var($v, FILTER_VALIDATE_EMAIL) !== false
            ? null : 'a valid email is required';
    }

    public static function text(mixed $v, int $min, int $max): ?string
    {
        if (!is_string($v)) {
            return "must be text between $min and $max characters";
        }
        $len = mb_strlen(trim($v));
        return ($len >= $min && $len <= $max) ? null : "must be text between $min and $max characters";
    }

    /** @param list<string> $allowed */
    public static function oneOf(mixed $v, array $allowed): ?string
    {
        return is_string($v) && in_array($v, $allowed, true) ? null : 'must be one of: ' . implode(', ', $allowed);
    }

    public static function registration(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^\d{6,10}$/', $v) === 1 ? null : 'must be 6 to 10 digits';
    }

    public static function date(mixed $v): ?string
    {
        if (!is_string($v)) {
            return 'must be a date as YYYY-MM-DD';
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        return ($d !== false && $d->format('Y-m-d') === $v) ? null : 'must be a date as YYYY-MM-DD';
    }

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }
}
