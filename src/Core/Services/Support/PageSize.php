<?php

namespace Ronu\RestGenericClass\Core\Services\Support;

/**
 * The page size a client asked for. One below 1, or that is not a number, is the default one: `-5` was an
 * SQL error on SQLite and answered every row on PostgreSQL. `filtering.max_page_size` caps it.
 */
final class PageSize
{
    public static function resolve(mixed $requested, int $default): int
    {
        $size = is_numeric($requested) && (int) $requested >= 1 ? (int) $requested : $default;
        try {
            $max = config('rest-generic-class.filtering.max_page_size');
        } catch (\Throwable) {
            $max = null; // outside an application
        }

        return is_numeric($max) && (int) $max >= 1 ? min($size, (int) $max) : $size;
    }

    /** `pageSize`, however it is written. */
    public static function from(array $pagination, int $default): int
    {
        return self::resolve(array_change_key_case($pagination)['pagesize'] ?? null, $default);
    }

    public static function page(mixed $requested): int
    {
        return is_numeric($requested) && (int) $requested >= 1 ? (int) $requested : 1;
    }
}
