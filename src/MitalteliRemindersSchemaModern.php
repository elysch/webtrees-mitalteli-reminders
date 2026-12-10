<?php

declare(strict_types=1);

namespace Mitalteli\Webtrees\Util\EventReminders;

use Fisharebest\Database\Schema\MigrationMode;
use Fisharebest\Database\Schema\Schema;
use Fisharebest\Webtrees\DB;

/**
 * The module's tables for webtrees 2.3 (fisharebest/database).
 *
 * !!! COMPATIBILITY WARNING !!!
 * PHP 8 syntax (named arguments): never include this file from code that runs on
 * older webtrees. MitalteliRemindersSchema::verify() loads it with require_once
 * only after MitalteliRemindersDb::modern() said the library is there.
 */
final class MitalteliRemindersSchemaModern
{
    /**
     * Describe the tables and let DB::migrate() create or bring them up to date.
     *
     * The mode is "lax, keep orphans": columns/tables this definition does not
     * mention (ours or anybody else's) are never dropped, and a NOT NULL column
     * is never forced onto existing rows. Only the two tables named here are touched;
     * the old-named table is removed afterwards by migrateLegacyNames(), by name.
     */
    public static function migrate(): void
    {
        DB::migrate(
            target: self::schema(),
            mode: new MigrationMode(
                strict_not_null: false,
                drop_orphan_columns: false,
                drop_orphan_tables: false,
            ),
            execute: true,
        );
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
    private static function schema(): Schema
    {
        return DB::schema(tables: [
            DB::table(
                name: MitalteliRemindersSchema::SUBSCRIPTIONS,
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
                name: MitalteliRemindersSchema::FOLLOWS,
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
}
