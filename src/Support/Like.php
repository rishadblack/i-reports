<?php

namespace Rishadblack\IReports\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;

/**
 * "Contains" conditions that behave the same on every database: case-insensitive on PostgreSQL
 * too, and with % and _ in the search term matched as typed instead of as wildcards.
 */
class Like
{
    public static function contains(Builder $query, string $column, string $term, string $boolean = 'and'): void
    {
        $operator = self::driver($query) === 'pgsql' ? 'ilike' : 'like';
        $pattern = '%'.self::escape($term).'%';

        // MySQL, MariaDB and PostgreSQL escape with a backslash by default; the others must be told.
        if (self::escape($term) === $term || in_array(self::driver($query), ['mysql', 'mariadb', 'pgsql'], true)) {
            $query->where($column, $operator, $pattern, $boolean);

            return;
        }

        $query->whereRaw($query->getQuery()->getGrammar()->wrap($column)." like ? escape '\\'", [$pattern], $boolean);
    }

    public static function escape(string $term): string
    {
        return addcslashes($term, '\\%_');
    }

    public static function driver(Builder $query): string
    {
        $connection = $query->getConnection();

        return $connection instanceof Connection ? $connection->getDriverName() : '';
    }
}
