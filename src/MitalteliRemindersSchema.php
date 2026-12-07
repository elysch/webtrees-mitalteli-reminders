<?php

declare(strict_types=1);

namespace Mitalteli\Webtrees\Util\EventReminders;

use Fisharebest\Database\Schema\MigrationMode;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Log;
use Illuminate\Database\Schema\Blueprint;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use stdClass;
use Throwable;

require_once __DIR__ . '/MitalteliRemindersDb.php';
require_once __DIR__ . '/MitalteliRemindersMigrationLog.php';

/**
 * The module's own tables, created on first use through webtrees' database layer
 * (same connection, credentials and table prefix as webtrees itself — nothing is
 * read from data/config.ini.php and no second connection is opened).
 *
 * COLLATION. On MySQL/MariaDB the tables are created with the same character set
 * and collation as webtrees' own tables, and tables that already exist with a
 * different one are converted to it. The reference is what the core tables
 * ACTUALLY have (individuals, falling back to user_gedcom_setting), not the
 * database's default: webtrees' installer creates the database with
 * utf8mb4_unicode_ci, but a database that already existed, or one restored from a
 * dump, can have a different default than its tables. Left to the default, the
 * module's tables would then differ from the core's, and any comparison between
 * their text columns fails with "Illegal mix of collations". Other databases
 * (PostgreSQL, SQLite, SQL Server) have no per-table collation to align.
 *
 * VERIFIED ONCE. After a successful check a marker is stored in site_setting, so
 * later requests cost a single primary-key lookup. recheck() clears it.
 *
 * TWO DATABASE LAYERS. webtrees 2.2 uses Illuminate (Blueprint); webtrees 2.3 uses
 * fisharebest/database, where a schema is described as data and applied with
 * DB::migrate(). The 2.2 code path below is unchanged; 2.3 has its own (see
 * verifyModern()). Which one runs is decided by MitalteliRemindersDb::modern().
 * On 2.3 the text columns are utf8mb4_bin like the core's, so there is no
 * collation to align; DB::migrate() also converts the tables created by an
 * earlier 2.2 install (tinyint/timestamp/other collation) the first time 2.3 runs.
 *
 * TABLE NAMES. The subscriptions table has ONE name on every webtrees version:
 * SUBSCRIPTIONS ("mitalteli_reminders_subs"). fisharebest/database (webtrees 2.3)
 * refuses names of more than 31 characters, and the name used by earlier releases
 * on 2.2 (SUBSCRIPTIONS_LEGACY, "mitalteli_reminders_subscriptions") has 33.
 * The follows table keeps its name.
 *
 * LEGACY-NAME MIGRATION (migrateLegacyNames()). Whenever the schema is verified —
 * the first request after the module is updated, and again after the module
 * settings are saved — and the old-named table exists:
 *
 *   1. the new tables are created if they are missing;
 *   2. the rows of the old table are read and a backup of them is written to
 *      data/mitalteli-reminders/ (MitalteliRemindersMigrationLog). If the backup
 *      cannot be written nothing is copied or dropped, the old table stays in use
 *      and the problem is logged, so there is never a migration that cannot be
 *      reverted;
 *   3. the rows are copied into the new table, all or none (one transaction).
 *      A subscriber that the new table already has is NOT overwritten (it is
 *      newer than the old table by definition); the old values stay in the backup.
 *      If an earlier release already copied the rows once (flag COPIED), the copy
 *      is skipped, so a subscription removed since then does not come back;
 *   4. every old row is checked to be in the new table;
 *   5. the old table is dropped.
 *
 * Every step is recorded in the journal; the README explains how to revert.
 *
 * WHY THE COMMIT/BEGIN AROUND THE DDL: webtrees wraps every request in a database
 * transaction (UseTransaction middleware). MySQL/MariaDB commit implicitly on
 * CREATE/ALTER/DROP TABLE, so webtrees' own commit at the end of the request would
 * then fail with "There is no active transaction". Closing the transaction before
 * the DDL and reopening it afterwards keeps webtrees' bookkeeping consistent.
 */
final class MitalteliRemindersSchema
{
    /** Subscriptions table, on every webtrees version (33 characters would not fit on 2.3). */
    public const SUBSCRIPTIONS = 'mitalteli_reminders_subs';

    /** Name that releases before the unification used on webtrees 2.2: migrated, then dropped. */
    public const SUBSCRIPTIONS_LEGACY = 'mitalteli_reminders_subscriptions';

    public const FOLLOWS = 'mitalteli_reminders_follows';

    /**
     * site_setting flag: the rows of the old-named table were copied to the new one.
     * Set by an earlier release (2.2 -> 2.3 copy) and by migrateLegacyNames(); removed
     * once the old table is dropped, so a table that reappears (restored dump) is migrated.
     */
    private const COPIED = 'MITALTELI_EVENT_REMINDERS_COPIED';

    /** Core tables whose collation we mirror, in order of preference. */
    private const REFERENCE_TABLES = ['individuals', 'user_gedcom_setting'];

    private const MARKER  = 'MITALTELI_EVENT_REMINDERS_SCHEMA';

    /**
     * Schema version on webtrees 2.2 (Illuminate). It must never equal a value that an
     * earlier release stored ('4' on 2.2, '5' on 2.3), or a site that already has that
     * marker would skip the legacy-name migration.
     */
    private const VERSION = '6';

    /**
     * Schema version on webtrees 2.3. Deliberately different from VERSION: a site
     * that upgrades from 2.2 to 2.3 has the 2.2 marker stored already, and the
     * tables must then be migrated once to the 2.3 definition.
     */
    private const VERSION_MODERN = '7';

    private static bool $ready = false;

    /**
     * True only while the rows of the old-named table are NOT yet safely in the new
     * one (the migration failed before the copy finished): the module then keeps
     * working on the old table instead of on an empty new one.
     */
    private static bool $legacyActive = false;

    /** Name (without prefix) of the subscriptions table in use. */
    public static function subscriptions(): string
    {
        return self::$legacyActive ? self::SUBSCRIPTIONS_LEGACY : self::SUBSCRIPTIONS;
    }

    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }

        $version  = MitalteliRemindersDb::modern() ? self::VERSION_MODERN : self::VERSION;
        $verified = MitalteliRemindersDb::scalar('site_setting', 'setting_value', ['setting_name' => self::MARKER]);

        if ((string) $verified !== $version) {
            if (self::verify()) {
                MitalteliRemindersDb::upsert('site_setting', ['setting_name' => self::MARKER], ['setting_value' => $version]);
            }
        }

        self::$ready = true;
    }

    /** Forget that the schema was verified, so the next request checks it again. */
    public static function recheck(): void
    {
        MitalteliRemindersDb::delete('site_setting', ['setting_name' => self::MARKER]);

        self::$ready = false;
    }

    /**
     * @return bool True if the schema is verified and the marker may be stored
     */
    private static function verify(): bool
    {
        if (MitalteliRemindersDb::modern()) {
            return self::verifyModern();
        }

        return self::verifyLegacy();
    }

    /**
     * webtrees 2.3: describe the tables and let DB::migrate() create or bring them up to date.
     *
     * The mode is "lax, keep orphans": columns/tables this definition does not
     * mention (ours or anybody else's) are never dropped, and a NOT NULL column
     * is never forced onto existing rows. Only the two tables named here are touched;
     * the old-named table is removed afterwards by migrateLegacyNames(), by name.
     */
    private static function verifyModern(): bool
    {
        $clean = true;

        try {
            MitalteliRemindersDb::outsideTransaction(static function () use (&$clean): void {
                DB::migrate(
                    target: self::modernSchema(),
                    mode: new MigrationMode(
                        strict_not_null: false,
                        drop_orphan_columns: false,
                        drop_orphan_tables: false,
                    ),
                    execute: true,
                );

                $clean = self::migrateLegacyNames();
            });

            return $clean;
        } catch (Throwable $e) {
            // A concurrent first request may have created the tables a moment ago, or a
            // restricted database account may be unable to ALTER an existing, usable table.
            if (!DB::hasTable(self::SUBSCRIPTIONS) || !DB::hasTable(self::FOLLOWS)) {
                throw $e;
            }

            try {
                Log::addErrorLog('Reminders: could not migrate the module tables: ' . $e->getMessage());
            } catch (Throwable $ignored) {
                // Logging must never break the page either.
            }

            // The old-named table still holds the only copy of the subscriptions (the
            // copy has not happened): keep working on it rather than on an empty new one.
            try {
                if (self::tableExists(self::SUBSCRIPTIONS_LEGACY)
                    && MitalteliRemindersDb::scalar('site_setting', 'setting_value', ['setting_name' => self::COPIED]) === null) {
                    self::$legacyActive = true;
                }
            } catch (Throwable $ignored) {
                // Best effort.
            }

            // Usable as they are; no marker, so it is tried again later.
            return false;
        }
    }

    /**
     * The module's tables as a webtrees 2.3 schema (names without prefix; the library adds it).
     *
     * Same columns as the 2.2 tables, with names the library accepts (31 characters at
     * most, indexes included). Differences forced by the library: flags are
     * INTEGER (no tinyint/boolean), `days_ahead` of a follow is INTEGER (no unsigned
     * tinyint; the code clamps it to 0-7), and `created` is a nullable DATETIME that
     * the code fills in (no CURRENT_TIMESTAMP default).
     */
    private static function modernSchema(): \Fisharebest\Database\Schema\Schema
    {
        return DB::schema(tables: [
            DB::table(
                name: self::SUBSCRIPTIONS,
                columns: [
                    DB::integer(name: 'id')->autoIncrement()->notNull(),
                    DB::varchar(name: 'gedid', length: 20)->notNull(),
                    // max_distance 0 == no relationship-distance limit (the digest convention).
                    DB::integer(name: 'days_ahead')->notNull()->default(1),
                    DB::integer(name: 'max_distance')->notNull()->default(0),
                    DB::integer(name: 'include_deceased')->notNull()->default(0),
                    DB::integer(name: 'include_marriages')->notNull()->default(0),
                    DB::datetime(name: 'created')->null(),
                ],
                primary_key: DB::primaryKey(columns: ['id']),
                indexes: [
                    DB::unique(name: 'mt_reminders_subs_gedid_ux', columns: ['gedid']),
                ],
            ),
            DB::table(
                name: self::FOLLOWS,
                columns: [
                    DB::integer(name: 'id')->autoIncrement()->notNull(),
                    DB::varchar(name: 'gedid', length: 20)->notNull(),
                    DB::varchar(name: 'target', length: 20)->notNull(),
                    // Days ahead for this followed person; NULL = the subscriber's general setting.
                    DB::integer(name: 'days_ahead')->null(),
                    DB::datetime(name: 'created')->null(),
                ],
                primary_key: DB::primaryKey(columns: ['id']),
                indexes: [
                    // Also serves the lookups by gedid alone; the library rejects a second
                    // index on a left prefix of it (the 2.2 table had one, migrate drops it).
                    DB::unique(name: 'mt_reminders_follows_ux', columns: ['gedid', 'target']),
                ],
            ),
        ]);
    }

    /**
     * Old-named table -> new-named table: backup, copy, check, drop. See the class
     * comment for the five steps. Must run outside webtrees' request transaction
     * (the tables are created/dropped with DDL).
     *
     * Never throws: a failure is written to the journal and to webtrees' error log.
     *
     * @return bool True if the rows are safely in the new table (or there was nothing
     *              to migrate), even when the old table could not be dropped and was
     *              left in place; false if the migration failed before that point and
     *              will be tried again.
     */
    private static function migrateLegacyNames(): bool
    {
        if (!self::tableExists(self::SUBSCRIPTIONS_LEGACY)) {
            return true;
        }

        $log = new MitalteliRemindersMigrationLog();
        $log->tables(self::SUBSCRIPTIONS_LEGACY, self::SUBSCRIPTIONS);
        $log->event(sprintf(
            'Found the table "%s" (name used by earlier releases); it will be replaced by "%s".',
            self::SUBSCRIPTIONS_LEGACY,
            self::SUBSCRIPTIONS
        ));

        // Until the rows are safely in the new table, the old one stays in use.
        self::$legacyActive = true;

        $copied = 0;
        $kept   = 0;

        try {
            $rows = MitalteliRemindersDb::rows(self::SUBSCRIPTIONS_LEGACY, [], [], ['id']);

            $log->event(sprintf('Read %d row(s) from "%s".', count($rows), self::SUBSCRIPTIONS_LEGACY));

            // 2. No backup, no migration: save() throws before anything has been changed.
            $log->backup(self::SUBSCRIPTIONS_LEGACY, $rows);
            $log->save();
            $log->event('Backup of the old table saved in the webtrees data folder: ' . $log->path());

            // 3. Copy (unless an earlier release already did).
            $flag = MitalteliRemindersDb::scalar('site_setting', 'setting_value', ['setting_name' => self::COPIED]);

            if ($flag !== null) {
                $log->event('The rows had already been copied by an earlier release; the new table is the current one and is not touched.');
            } else {
                [$copied, $kept] = self::copyRows($rows, $log);

                MitalteliRemindersDb::upsert('site_setting', ['setting_name' => self::COPIED], ['setting_value' => '1']);
            }

            // The rows are safe in the new table from here on.
            self::$legacyActive = false;
        } catch (Throwable $e) {
            if (!self::tableExists(self::SUBSCRIPTIONS_LEGACY)) {
                // Another request finished the migration while this one was running.
                self::$legacyActive = false;

                return true;
            }

            $log->event('ERROR, nothing was dropped; the old table stays in use and the migration will be tried again: ' . $e->getMessage());

            self::conclude($log, 'Reminders: could not migrate "' . self::SUBSCRIPTIONS_LEGACY . '" to "' . self::SUBSCRIPTIONS . '": ' . $e->getMessage(), true);

            return false;
        }

        // 5. Drop the old table.
        try {
            self::dropTable(self::SUBSCRIPTIONS_LEGACY);

            $log->event(sprintf('Dropped the table "%s".', self::SUBSCRIPTIONS_LEGACY));

            MitalteliRemindersDb::delete('site_setting', ['setting_name' => self::COPIED]);

            $log->event('Removed the site setting ' . self::COPIED . ' (the migration is complete).');

            self::conclude(
                $log,
                sprintf(
                    'Reminders: table "%s" migrated to "%s" (%d row(s) copied, %d kept as they were) and dropped. Journal and backup: data/%s',
                    self::SUBSCRIPTIONS_LEGACY,
                    self::SUBSCRIPTIONS,
                    $copied,
                    $kept,
                    $log->path()
                ),
                false
            );
        } catch (Throwable $e) {
            // The data is safe in the new table, so the module carries on with it.
            $log->event('ERROR dropping the old table; it was left in place, unused (nothing is lost): ' . $e->getMessage());

            self::conclude($log, 'Reminders: rows migrated to "' . self::SUBSCRIPTIONS . '" but the old table "' . self::SUBSCRIPTIONS_LEGACY . '" could not be dropped: ' . $e->getMessage(), true);
        }

        return true;
    }

    /**
     * Copy the old rows into the new table, all or none, and check the result.
     *
     * A subscriber the new table already has is left alone (see the class comment).
     *
     * @param list<stdClass> $rows
     *
     * @return array{0:int,1:int} Rows copied, rows kept as they were
     */
    private static function copyRows(array $rows, MitalteliRemindersMigrationLog $log): array
    {
        $copied = 0;
        $kept   = 0;

        MitalteliRemindersDb::transaction(static function () use ($rows, $log, &$copied, &$kept): void {
            foreach ($rows as $row) {
                $gedid  = (string) $row->gedid;
                $values = [
                    'days_ahead'        => (int) ($row->days_ahead ?? 1),
                    'max_distance'      => (int) ($row->max_distance ?? 0),
                    'include_deceased'  => (int) ($row->include_deceased ?? 0),
                    'include_marriages' => (int) ($row->include_marriages ?? 0),
                ];

                $existing = MitalteliRemindersDb::row(self::SUBSCRIPTIONS, ['gedid' => $gedid]);

                if ($existing !== null) {
                    $kept++;

                    foreach ($values as $column => $value) {
                        if ((int) ($existing->{$column} ?? 0) !== $value) {
                            $log->event(sprintf(
                                'The new table already had "%s" with different values: its row was kept, the old values are in the backup.',
                                $gedid
                            ));

                            break;
                        }
                    }

                    continue;
                }

                if (isset($row->created) && (string) $row->created !== '') {
                    $values['created'] = (string) $row->created;
                } elseif (MitalteliRemindersDb::modern()) {
                    // The 2.3 definition has no CURRENT_TIMESTAMP default; the 2.2 one does.
                    $values['created'] = DB::now();
                }

                MitalteliRemindersDb::upsert(self::SUBSCRIPTIONS, ['gedid' => $gedid], $values);

                $copied++;
            }
        });

        // 4. Every old subscriber must now be in the new table.
        foreach ($rows as $row) {
            if (MitalteliRemindersDb::row(self::SUBSCRIPTIONS, ['gedid' => (string) $row->gedid], ['id']) === null) {
                throw new RuntimeException('Check failed: "' . (string) $row->gedid . '" is not in the new table after the copy.');
            }
        }

        $log->event(sprintf(
            'Copied %d row(s) into "%s"; %d already there and kept as they were; all %d old subscriber(s) checked in the new table.',
            $copied,
            self::SUBSCRIPTIONS,
            $kept,
            count($rows)
        ));

        return [$copied, $kept];
    }

    /**
     * Last journal save plus one line in webtrees' own logs (Control panel > Website
     * logs). Best effort: neither may break the page.
     */
    private static function conclude(MitalteliRemindersMigrationLog $log, string $summary, bool $error): void
    {
        try {
            $log->save();
        } catch (Throwable $e) {
            $summary .= ' (journal file not updated: ' . $e->getMessage() . ')';
        }

        try {
            if ($error) {
                Log::addErrorLog($summary);
            } else {
                Log::addConfigurationLog($summary);
            }
        } catch (Throwable $ignored) {
            // Logging must never break the page.
        }
    }

    /** Does a table (name without prefix) exist? */
    private static function tableExists(string $table): bool
    {
        return MitalteliRemindersDb::modern() ? DB::hasTable($table) : DB::schema()->hasTable($table);
    }

    /**
     * Drop one table of this module, by its exact name, and make sure it is gone.
     * The name is always one of this class's constants, never input.
     */
    private static function dropTable(string $table): void
    {
        if (MitalteliRemindersDb::modern()) {
            // fisharebest/database has no "drop table" for a single table: its migration
            // with drop_orphan_tables would drop webtrees' own tables. Plain DDL instead.
            $pdo = MitalteliRemindersDb::connection()->pdo();

            if ($pdo->exec('DROP TABLE IF EXISTS ' . self::quoteIdentifier($pdo, self::prefixed($table))) === false) {
                throw new RuntimeException('DROP TABLE failed.');
            }
        } else {
            DB::schema()->dropIfExists($table);
        }

        if (self::tableExists($table)) {
            throw new RuntimeException('The table "' . $table . '" is still there after DROP TABLE.');
        }
    }

    /** Table name with webtrees' prefix (webtrees 2.3 path, where the library does not add it to raw SQL). */
    private static function prefixed(string $table): string
    {
        if (!is_callable([DB::class, 'prefix'])) {
            throw new RuntimeException('This webtrees version does not tell the table prefix; drop the table "' . $table . '" by hand.');
        }

        $full = (string) DB::prefix($table);

        // Never drop something that is not the table asked for.
        if (!str_ends_with($full, $table)) {
            throw new RuntimeException('Unexpected prefixed name for the table "' . $table . '"; drop it by hand.');
        }

        return $full;
    }

    private static function quoteIdentifier(PDO $pdo, string $name): string
    {
        // Letters, digits, "_", "$" and "-" only: there is no quote character to escape.
        if (preg_match('/\A[\w$-]{1,128}\z/', $name) !== 1) {
            throw new InvalidArgumentException('Unexpected characters in a table name.');
        }

        return match ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) {
            'mysql'         => '`' . $name . '`',
            'pgsql', 'sqlite' => '"' . $name . '"',
            'sqlsrv'        => '[' . $name . ']',
            default         => throw new RuntimeException('Unsupported database driver for DROP TABLE.'),
        };
    }

    /**
     * @return bool True if the schema is verified and the marker may be stored
     */
    private static function verifyLegacy(): bool
    {
        $schema   = DB::schema();
        $encoding = self::coreEncoding();

        $missing    = [];
        $misaligned = [];

        // Columns added after the first release (table already exists without them).
        $needs_marriages = $schema->hasTable(self::SUBSCRIPTIONS)
            && !$schema->hasColumn(self::SUBSCRIPTIONS, 'include_marriages');
        $needs_follow_days = $schema->hasTable(self::FOLLOWS)
            && !$schema->hasColumn(self::FOLLOWS, 'days_ahead');

        // A table with the name earlier releases used: it is migrated and dropped.
        $has_legacy_name = $schema->hasTable(self::SUBSCRIPTIONS_LEGACY);

        foreach ([self::SUBSCRIPTIONS, self::FOLLOWS] as $table) {
            if (!$schema->hasTable($table)) {
                $missing[] = $table;
            } elseif ($encoding !== null && self::tableCollation($table) !== $encoding['collation']) {
                $misaligned[] = $table;
            }
        }

        if ($missing === [] && $misaligned === [] && !$needs_marriages && !$needs_follow_days && !$has_legacy_name) {
            return true;
        }

        $connection = MitalteliRemindersDb::connection();
        $reopen     = $connection->transactionLevel() === 1;

        if ($reopen) {
            $connection->commit();
        }

        $clean = true;

        try {
            foreach ($missing as $table) {
                self::create($table, $encoding);
            }

            foreach ($misaligned as $table) {
                self::align($table, $encoding ?? ['charset' => '', 'collation' => '']);
            }

            if ($needs_marriages) {
                DB::schema()->table(self::SUBSCRIPTIONS, static function (Blueprint $table): void {
                    $table->boolean('include_marriages')->default(false);
                });
            }

            if ($needs_follow_days) {
                DB::schema()->table(self::FOLLOWS, static function (Blueprint $table): void {
                    $table->unsignedTinyInteger('days_ahead')->nullable();
                });
            }

            $clean = self::migrateLegacyNames();
        } finally {
            if ($reopen) {
                $connection->beginTransaction();
            }
        }

        return $clean;
    }

    /**
     * Character set and collation of the core tables (MySQL/MariaDB only).
     *
     * @return array{charset:string,collation:string}|null
     */
    private static function coreEncoding(): ?array
    {
        if (!in_array(DB::driverName(), ['mysql', 'mariadb'], true)) {
            return null;
        }

        foreach (self::REFERENCE_TABLES as $core) {
            $collation = self::tableCollation($core);

            // It comes from the database, but it ends up in DDL: accept only a plain identifier.
            if (preg_match('/^([a-z0-9]+)_[a-z0-9_]+$/', $collation, $match) === 1) {
                return ['charset' => $match[1], 'collation' => $collation];
            }
        }

        return null;
    }

    /** Default collation of a table (name without prefix), or '' if it cannot be read. */
    private static function tableCollation(string $table): string
    {
        try {
            $row = MitalteliRemindersDb::connection()->selectOne(
                'SELECT TABLE_COLLATION AS collation_name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = LOWER(?)',
                [DB::prefix($table)]
            );

            return $row === null ? '' : strtolower((string) $row->collation_name);
        } catch (Throwable $e) {
            return '';
        }
    }

    /**
     * @param array{charset:string,collation:string}|null $encoding
     */
    private static function create(string $name, ?array $encoding): void
    {
        try {
            if ($name === self::SUBSCRIPTIONS) {
                // max_distance 0 == no relationship-distance limit (the digest convention).
                DB::schema()->create($name, static function (Blueprint $table) use ($name, $encoding): void {
                    if ($encoding !== null) {
                        $table->charset   = $encoding['charset'];
                        $table->collation = $encoding['collation'];
                    }

                    $table->integer('id', true);
                    $table->string('gedid', 20);
                    $table->integer('days_ahead')->default(1);
                    $table->integer('max_distance')->default(0);
                    $table->boolean('include_deceased')->default(false);
                    $table->boolean('include_marriages')->default(false);
                    $table->timestamp('created')->useCurrent();

                    $table->unique('gedid', DB::prefix($name . '_gedid_unique'));
                });
            } else {
                DB::schema()->create($name, static function (Blueprint $table) use ($name, $encoding): void {
                    if ($encoding !== null) {
                        $table->charset   = $encoding['charset'];
                        $table->collation = $encoding['collation'];
                    }

                    $table->integer('id', true);
                    $table->string('gedid', 20);
                    $table->string('target', 20);
                    // Days ahead for this followed person; NULL = the subscriber's general setting.
                    $table->unsignedTinyInteger('days_ahead')->nullable();
                    $table->timestamp('created')->useCurrent();

                    $table->unique(['gedid', 'target'], DB::prefix($name . '_follow_unique'));
                    $table->index('gedid', DB::prefix($name . '_gedid_index'));
                });
            }
        } catch (Throwable $e) {
            // A concurrent first request may have created it a moment ago.
            if (!DB::schema()->hasTable($name)) {
                throw $e;
            }
        }
    }

    /**
     * Convert an existing table to the core's character set/collation. Best effort:
     * nothing in the module compares these columns with the core's any more, so a
     * failure (e.g. missing privilege) is logged and the page carries on.
     *
     * @param array{charset:string,collation:string} $encoding
     */
    private static function align(string $name, array $encoding): void
    {
        try {
            MitalteliRemindersDb::connection()->statement(sprintf(
                'ALTER TABLE `%s` CONVERT TO CHARACTER SET %s COLLATE %s',
                str_replace('`', '``', DB::prefix($name)),
                $encoding['charset'],
                $encoding['collation']
            ));
        } catch (Throwable $e) {
            try {
                Log::addErrorLog('Reminders: could not convert ' . $name . ' to ' . $encoding['collation'] . ': ' . $e->getMessage());
            } catch (Throwable $ignored) {
                // Logging must never break the page either.
            }
        }
    }
}
