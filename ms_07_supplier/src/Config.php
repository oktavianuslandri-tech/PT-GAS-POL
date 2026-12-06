<?php
declare(strict_types=1);

namespace Supplier;

final class Config
{
    private static array $values = [];

    public static function load(): void
    {
        $file = dirname(__DIR__) . '/.env';

        if (!is_file($file)) {
            return;
        }

        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            self::$values[trim($key)] = trim(trim($value), "\"'");
        }
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $value = getenv($key);

        if ($value !== false) {
            return $value;
        }

        return self::$values[$key] ?? $default;
    }
}
