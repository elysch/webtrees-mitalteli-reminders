<?php

declare(strict_types=1);

namespace Mitalteli\Webtrees\Util\EventReminders;

use Closure;
use Fisharebest\Webtrees\DB;
use InvalidArgumentException;
use stdClass;

require_once __DIR__ . '/MitalteliRemindersCompat.php';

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
 * webtrees 2.0 and 2.1 use Illuminate too (2.0: Capsule's Manager directly, 2.1: the
 * webtrees DB class that extends it), so they share the 2.2 code path: manager().
 *
 * This file must stay parseable by PHP 7.4 (webtrees 2.0.x runs on it). Everything
 * written with PHP 8 syntax (named arguments) for fisharebest/database lives in
 * MitalteliRemindersModernDb, which is only loaded on webtrees 2.3.
 *
 * Nothing in this class is evaluated until it is called, so it can be loaded on
 * every generation of webtrees without referencing classes that do not exist.
 */
final class MitalteliRemindersDb
{
    /** @var bool|null */
    private static $modern = null;

    /** Is this webtrees (2.3+) built on fisharebest/database instead of Illuminate? */
    public static function modern(): bool
    {
        if (self::$modern === null) {
            // is_subclass_of() is false, without an error, when the parent class does not exist.
            self::$modern = is_subclass_of(DB::class, 'Fisharebest\\Database\\DB');

            if (self::$modern) {
                require_once __DIR__ . '/MitalteliRemindersModernDb.php';
            }
        }

        return self::$modern;
    }

    /**
     * The Illuminate static facade (webtrees 2.0 - 2.2): the webtrees DB class, which
     * extends Capsule's Manager from 2.1 on, or Capsule's Manager itself on 2.0, where
     * webtrees has no DB class of its own. Never called on webtrees 2.3.
     *
     * @return class-string
     */
    public static function manager(): string
    {
        return class_exists(DB::class) ? DB::class : 'Illuminate\\Database\\Capsule\\Manager';
    }

    /** Table prefix of the webtrees installation (webtrees 2.0 has no DB::prefix()). */
    public static function prefix(string $identifier): string
    {
        $manager = self::manager();

        if (!self::modern() && !method_exists($manager, 'prefix')) {
            return $manager::connection()->getTablePrefix() . $identifier;
        }

        return $manager::prefix($identifier);
    }

    /** "mysql", "pgsql", "sqlite", "sqlsrv" (webtrees 2.0 has no DB::driverName()). */
    public static function driverName(): string
    {
        $manager = self::manager();

        if (!self::modern() && !method_exists($manager, 'driverName')) {
            return (string) $manager::connection()->getDriverName();
        }

        return $manager::driverName();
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

        // 2.0 - 2.2: Illuminate's Capsule Manager (directly on 2.0, through webtrees' DB class
        // from 2.1 on), whose connection() is a real static method.
        $manager = self::manager();

        return $manager::connection();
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
            return MitalteliRemindersModernDb::rows($query, $columns, $order);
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
            return MitalteliRemindersModernDb::first($query, $columns);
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
            MitalteliRemindersModernDb::upsert(self::query($table), $keys, $values);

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

        MitalteliRemindersModernDb::insertIfMissing(self::query($table), $keys);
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
        // A NUL byte is not allowed in a PostgreSQL string: drop it rather than fail the search.
        $words = array_values(array_filter(array_map(static function (string $word): string {
            return str_replace("\0", '', $word);
        }, array_values($words)), static function (string $word): bool {
            return $word !== '';
        }));

        // No words is not "everybody": it finds nobody.
        if ($words === [] || $limit <= 0) {
            return [];
        }

        if (self::modern()) {
            return MitalteliRemindersModernDb::xrefsByNameWords($tree_id, $words, $limit);
        }

        // n_full uses an accent-insensitive collation on 2.2, so ASCII tokens match accented names.
        $manager = self::manager();
        $query   = $manager::table('name')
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
        if (self::modern()) {
            return MitalteliRemindersModernDb::query($table);
        }

        $manager = self::manager();

        return $manager::table($table);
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
