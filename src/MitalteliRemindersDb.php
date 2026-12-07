<?php

declare(strict_types=1);

namespace Mitalteli\Webtrees\Util\EventReminders;

use Closure;
use Fisharebest\Webtrees\DB;
use InvalidArgumentException;
use stdClass;

/**
 * Database access that works on webtrees 2.2.x AND 2.3.
 *
 * webtrees 2.2 sits on Laravel's Illuminate database component: DB::table('x')
 * returns a query builder, ->where('a', '=', $v), ->get(), ->pluck() ... and
 * Collections come back.
 *
 * webtrees 2.3 replaced Illuminate with fisharebest/database, a different and
 * incompatible API: DB::table() now *defines a table for a schema* (it has no
 * where()), queries start at DB::query(table: 'x'), conditions are
 * ->whereEqual('a', $v), ordering takes DB::ascending(), and results are plain
 * arrays of stdClass.
 *
 * Instead of sprinkling version checks over the module, every query it needs is
 * expressed here once, as a small set of operations that take plain PHP arrays:
 *
 *   $equal     ['column' => value, ...]         column = value  (AND-ed)
 *   $in        ['column' => [v1, v2, ...], ...] column IN (...)
 *   $different ['column' => value, ...]         column <> value
 *
 * Column names and table names passed here are always constants of this module,
 * never user input. Every VALUE is sent as a bound parameter by both libraries.
 *
 * Nothing in this class is evaluated until it is called, so it can be loaded on
 * both generations of webtrees without referencing classes that do not exist.
 */
final class MitalteliRemindersDb
{
    private static ?bool $modern = null;

    /** Is this webtrees (2.3+) built on fisharebest/database instead of Illuminate? */
    public static function modern(): bool
    {
        // is_subclass_of() is false, without an error, when the parent class does not exist.
        return self::$modern ??= is_subclass_of(DB::class, 'Fisharebest\\Database\\DB');
    }

    /**
     * The database connection object of the running webtrees (its class differs
     * between the two generations; only the methods used below are relied upon).
     */
    public static function connection(): object
    {
        if (self::modern()) {
            return DB::connection(); // @phpstan-ignore staticMethod.notFound
        }

        // 2.2: DB extends Illuminate's Capsule Manager. Older releases exposed
        // DB::connection(); if a release drops it, ask the capsule directly.
        if (method_exists(DB::class, 'connection')) {
            return DB::connection(); // @phpstan-ignore staticMethod.notFound
        }

        return \Illuminate\Database\Capsule\Manager::connection();
    }

    /**
     * Run schema changes (DDL) outside webtrees' request transaction.
     *
     * webtrees wraps every request in a database transaction. MySQL/MariaDB
     * commit implicitly on CREATE/ALTER TABLE, so webtrees' own COMMIT at the end
     * of the request would then fail with "There is no active transaction".
     * Closing the transaction before the DDL and reopening it afterwards keeps
     * webtrees' bookkeeping consistent. Outside a transaction (cron) nothing
     * is closed or reopened.
     *
     * @param Closure():void $ddl
     */
    public static function outsideTransaction(Closure $ddl): void
    {
        $connection = self::connection();

        if (self::modern()) {
            $reopen = $connection->pdo()->inTransaction();
        } else {
            $reopen = $connection->transactionLevel() === 1;
        }

        if ($reopen) {
            $connection->commit();
        }

        try {
            $ddl();
        } finally {
            if ($reopen) {
                $connection->beginTransaction();
            }
        }
    }

    /**
     * Run several writes as one unit: all of them are kept or none is.
     *
     * Called after outsideTransaction() has closed webtrees' own request
     * transaction, so this one is a fresh, top-level transaction.
     *
     * @param Closure():void $callback
     */
    public static function transaction(Closure $callback): void
    {
        if (self::modern()) {
            DB::transaction($callback); // @phpstan-ignore staticMethod.notFound

            return;
        }

        self::connection()->transaction($callback);
    }

    /**
     * Matching rows.
     *
     * @param array<string,mixed>             $equal
     * @param list<string>                    $columns Empty = all columns
     * @param list<string>                    $order   Ascending, in this order
     * @param array<string,array<int,mixed>>  $in
     * @param array<string,mixed>             $different
     *
     * @return list<stdClass>
     */
    public static function rows(
        string $table,
        array $equal = [],
        array $columns = [],
        array $order = [],
        array $in = [],
        array $different = []
    ): array {
        foreach ($in as $values) {
            if ($values === []) {
                return []; // "IN ()" matches nothing (and is invalid SQL).
            }
        }

        $query = self::filter(self::query($table), $equal, $in, $different);

        if (self::modern()) {
            if ($order !== []) {
                $query = $query->orderBy(...array_map(static fn (string $column) => DB::ascending($column), $order));
            }

            // fisharebest/database has no implicit "SELECT *".
            $query = $query->select(...($columns === [] ? ['*'] : $columns));

            return array_values($query->get());
        }

        foreach ($order as $column) {
            $query = $query->orderBy($column);
        }

        return array_values($query->get($columns === [] ? ['*'] : $columns)->all());
    }

    /**
     * First matching row, or null.
     *
     * @param array<string,mixed> $equal
     * @param list<string>        $columns Empty = all columns
     */
    public static function row(string $table, array $equal, array $columns = []): ?stdClass
    {
        $query = self::filter(self::query($table), $equal);

        if (self::modern()) {
            $query = $query->select(...($columns === [] ? ['*'] : $columns));

            return $query->first();
        }

        return $query->first($columns === [] ? ['*'] : $columns);
    }

    /**
     * One column of the matching rows, as strings.
     *
     * @param array<string,mixed> $equal
     * @param list<string>        $order
     *
     * @return list<string>
     */
    public static function column(string $table, string $column, array $equal, array $order = []): array
    {
        return array_map(
            static fn (stdClass $row): string => (string) $row->{$column},
            self::rows($table, $equal, [$column], $order)
        );
    }

    /**
     * A single value (first row), or null if there is no row or the value is NULL.
     *
     * @param array<string,mixed> $equal
     */
    public static function scalar(string $table, string $column, array $equal): ?string
    {
        $row = self::row($table, $equal, [$column]);

        return $row === null || $row->{$column} === null ? null : (string) $row->{$column};
    }

    /**
     * @param array<string,mixed> $equal Must not be empty: this never deletes a whole table.
     */
    public static function delete(string $table, array $equal): void
    {
        if ($equal === []) {
            throw new InvalidArgumentException('Refusing to delete without a condition.');
        }

        self::filter(self::query($table), $equal)->delete();
    }

    /**
     * @param array<string,mixed> $equal  Must not be empty: this never updates a whole table.
     * @param array<string,mixed> $values
     */
    public static function update(string $table, array $equal, array $values): void
    {
        if ($equal === []) {
            throw new InvalidArgumentException('Refusing to update without a condition.');
        }

        self::filter(self::query($table), $equal)->update($values);
    }

    /**
     * Insert-or-update a row identified by $keys.
     *
     * @param array<string,string|int> $keys
     * @param array<string,mixed>      $values
     */
    public static function upsert(string $table, array $keys, array $values): void
    {
        if (self::modern()) {
            self::query($table)->insertOrUpdate(key_values: $keys, insert_values: $values);

            return;
        }

        self::query($table)->updateOrInsert($keys, $values);
    }

    /**
     * Add a row identified by $keys if there is none yet (the table has a UNIQUE
     * key on those columns); an existing row is left untouched. Atomic, so two
     * simultaneous requests cannot make a duplicate or fail on the unique key.
     *
     * The tables have a "created" column. Illuminate-era tables fill it with a
     * column default; the 2.3 definition has none (fisharebest/database does not
     * support CURRENT_TIMESTAMP defaults), so it is set here.
     *
     * @param array<string,string|int> $keys
     */
    public static function insertIfMissing(string $table, array $keys): void
    {
        if (!self::modern()) {
            self::query($table)->updateOrInsert($keys, []);

            return;
        }

        // "ON DUPLICATE KEY / ON CONFLICT ... DO UPDATE SET created = created" is a no-op update,
        // because the library refuses an empty update list and key columns in it.
        self::query($table)->insertOrUpdate(
            key_values: $keys,
            insert_values: ['created' => DB::now()],
            update_values: ['created' => DB::column('created')],
        );
    }

    /**
     * Run a raw SELECT and return the first row as an array (null if none).
     * Used for a table owned by another module, whose name is therefore literal.
     *
     * @param array<int,mixed> $bindings
     *
     * @return array<string,mixed>|null
     */
    public static function selectRow(string $sql, array $bindings = []): ?array
    {
        $connection = self::connection();

        // Illuminate's selectOne() returns the first ROW; fisharebest's returns the first
        // COLUMN of the first row, and selectRow() is the equivalent of Illuminate's.
        $row = self::modern() ? $connection->selectRow($sql, $bindings) : $connection->selectOne($sql, $bindings);

        return $row === null ? null : (array) $row;
    }

    /**
     * XREFs of individuals whose name rows (birth name AND married names)
     * together contain every word, best (alphabetical) first.
     *
     * Each word must appear in at least one of the individual's name rows, so
     * "johanna wolff" finds Johanna Freiin von Weichs (married name Wolff),
     * where the given name and the married surname live in different rows.
     *
     * @param list<string> $words
     *
     * @return list<string>
     */
    public static function xrefsByNameWords(int $tree_id, array $words, int $limit): array
    {
        if (self::modern()) {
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

        // n_full uses an accent-insensitive collation on 2.2, so ASCII tokens match accented names.
        $query = DB::table('name')
            ->where('n_file', '=', $tree_id)
            ->groupBy('n_id')
            ->select('n_id')
            ->orderByRaw('MIN(n_sort)')
            ->limit($limit);

        foreach ($words as $word) {
            $like = '%' . addcslashes($word, '\\%_') . '%';
            $query->havingRaw('SUM(n_full LIKE ?) > 0', [$like]);
        }

        return array_map('strval', array_values($query->pluck('n_id')->all()));
    }

    /** A query builder for a table (type differs per generation; used only in this class). */
    private static function query(string $table): object
    {
        return self::modern()
            ? DB::query(table: $table)  // @phpstan-ignore staticMethod.notFound
            : DB::table($table);
    }

    /**
     * @param array<string,mixed>            $equal
     * @param array<string,array<int,mixed>> $in
     * @param array<string,mixed>            $different
     */
    private static function filter(object $query, array $equal, array $in = [], array $different = []): object
    {
        $modern = self::modern();

        foreach ($equal as $column => $value) {
            $query = $modern ? $query->whereEqual($column, $value) : $query->where($column, '=', $value);
        }

        foreach ($different as $column => $value) {
            $query = $modern ? $query->whereNotEqual($column, $value) : $query->where($column, '<>', $value);
        }

        foreach ($in as $column => $values) {
            $query = $query->whereIn($column, array_values($values));
        }

        return $query;
    }
}
