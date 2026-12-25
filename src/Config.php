<?php
declare(strict_types=1);

namespace App;

final class Config
{
    public static function env(string $key, ?string $default = null): string
    {
        $value = getenv($key);
        if ($value === false || $value === '') {
            if ($default === null) {
                throw new \RuntimeException("Missing environment variable $key");
            }
            return $default;
        }
        return $value;
    }
}
