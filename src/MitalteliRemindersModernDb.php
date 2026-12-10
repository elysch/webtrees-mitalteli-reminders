<?php

declare(strict_types=1);

namespace Mitalteli\Webtrees\Util\EventReminders;

use Fisharebest\Webtrees\DB;
use stdClass;

/**
 * The part of MitalteliRemindersDb that talks to fisharebest/database, the
 * database library of webtrees 2.3.
 *
 * !!! COMPATIBILITY WARNING !!!
 * This file uses PHP 8 syntax (named arguments), which a PHP 7.x parser rejects
 * with a ParseError. It is therefore NEVER included by anything that runs on
 * older webtrees: MitalteliRemindersDb::modern() loads it with require_once only
 * after it has found out that the library is there (webtrees 2.3 needs PHP 8.3+).
 * Do not require it from any other place.
 */
final class MitalteliRemindersModernDb
{
    /** A query builder for a table. */
    public static function query(string $table): object
    {
        return DB::query(table: $table);
    }

    /**
     * @param list<string> $columns Empty = all columns
     * @param list<string> $order   Ascending, in this order
     *
     * @return list<stdClass>
     */
    public static function rows(object $query, array $columns, array $order): array
    {
        if ($order !== []) {
            $query = $query->orderBy(...array_map(static fn (string $column) => DB::ascending($column), $order));
        }

        // fisharebest/database has no implicit "SELECT *".
        $query = $query->select(...($columns === [] ? ['*'] : $columns));

        return array_values($query->get());
    }

    /**
     * @param list<string> $columns Empty = all columns
     */
    public static function first(object $query, array $columns): ?stdClass
    {
        $query = $query->select(...($columns === [] ? ['*'] : $columns));

        return $query->first();
    }

    /**
     * @param array<string,string|int> $keys
     * @param array<string,mixed>      $values
     */
    public static function upsert(object $query, array $keys, array $values): void
    {
        $query->insertOrUpdate(key_values: $keys, insert_values: $values);
    }

    /**
     * Add a row identified by $keys if there is none yet (see MitalteliRemindersDb::insertIfMissing).
     *
     * @param array<string,string|int> $keys
     */
    public static function insertIfMissing(object $query, array $keys): void
    {
        // "ON DUPLICATE KEY / ON CONFLICT ... DO UPDATE SET created = created" is a no-op update,
        // because the library refuses an empty update list and key columns in it.
        $query->insertOrUpdate(
            key_values: $keys,
            insert_values: ['created' => DB::now()],
            update_values: ['created' => DB::column('created')],
        );
    }

    /**
     * @param list<string> $words
     *
     * @return list<string>
     */
    public static function xrefsByNameWords(int $tree_id, array $words, int $limit): array
    {
        $query = DB::query(table: 'name')->whereEqual('n_file', $tree_id);

        foreach ($words as $word) {
            $like = '%' . addcslashes($word, '\\%_') . '%';

            // One sub-select per word: n_id has a name row containing the word.
            $query = $query->whereInSubquery(
                'n_id',
                static fn ($sub) => $sub
                    ->from('name')
                    ->select('n_id')
                    ->whereEqual('n_file', $tree_id)
                    ->whereILike('n_full', $like)
            );
        }

        $xrefs = $query
            ->groupBy('n_id')
            ->orderBy(DB::ascending(DB::min('n_sort')))
            ->limit($limit)
            ->pluck('n_id');

        return array_map('strval', array_values($xrefs));
    }
}
