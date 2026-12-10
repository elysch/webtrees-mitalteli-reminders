<?php

declare(strict_types=1);

namespace Mitalteli\Webtrees\Util\EventReminders;

use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Webtrees;
use RuntimeException;
use stdClass;
use Throwable;

require_once __DIR__ . '/MitalteliRemindersVersionCheck.php';

/**
 * Journal ("bitácora") of one table-name migration, plus a full backup of the rows
 * of the table that is about to be dropped.
 *
 * WHERE. One JSON file per migration run, in webtrees' data folder:
 *
 *     data/mitalteli-reminders/migration-<UTC timestamp>-<random>.json
 *
 * The data folder is the one webtrees already keeps outside public access (and an
 * extra .htaccess is written next to the files). The file holds only what the
 * dropped table held — subscriber XREFs and their numeric settings, never e-mail
 * addresses, names, tokens or any other credential.
 *
 * WHAT. Every movement of the run as a timestamped event (table found, rows read,
 * rows copied, rows kept because the new table already had them, table dropped,
 * errors), the module and webtrees versions, and the complete rows of the old
 * table as they were BEFORE anything was changed. That backup is what makes the
 * migration reversible: see the README ("Reverting the table-name migration").
 *
 * SAFETY RULE. save() throws when the file cannot be written, and the caller must
 * not change or drop anything before the first save() has succeeded: no backup, no
 * migration. The file is written again at the end of the run with the final events.
 *
 * Nothing user-controlled reaches the file name: it is built from the clock and
 * from random bytes.
 */
final class MitalteliRemindersMigrationLog
{
    private const DIRECTORY = 'mitalteli-reminders';

    private const HTACCESS = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n";

    private string $id;

    private string $started;

    /** @var list<array{time:string,message:string}> */
    private array $events = [];

    /** @var array<string,mixed>|null */
    private ?array $backup = null;

    /** @var array<string,string> */
    private array $tables = [];

    public function __construct()
    {
        $this->started = gmdate('Y-m-d\TH:i:s\Z');
        $this->id      = gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(4));
    }

    public function id(): string
    {
        return $this->id;
    }

    /** Path of the journal, relative to webtrees' data folder. */
    public function path(): string
    {
        return self::DIRECTORY . '/migration-' . $this->id . '.json';
    }

    /**
     * Names (without the table prefix) of the tables involved, kept in the journal
     * so the revert instructions can be followed without guessing.
     */
    public function tables(string $old, string $new): void
    {
        $this->tables = ['old' => $old, 'new' => $new];
    }

    public function event(string $message): void
    {
        $this->events[] = ['time' => gmdate('Y-m-d\TH:i:s\Z'), 'message' => $message];
    }

    /**
     * Keep a copy of the rows that are about to be dropped.
     *
     * @param list<stdClass> $rows
     */
    public function backup(string $table, array $rows): void
    {
        $plain = array_map(static fn (stdClass $row): array => (array) $row, $rows);

        $this->backup = [
            'table'     => $table,
            'row_count' => count($plain),
            'columns'   => $plain === [] ? [] : array_keys($plain[0]),
            'rows'      => $plain,
        ];
    }

    /**
     * Write (or rewrite) the journal.
     *
     * @throws RuntimeException When it cannot be written
     */
    public function save(): void
    {
        try {
            $document = [
                'format'           => 1,
                'id'               => $this->id,
                'started_utc'      => $this->started,
                'saved_utc'        => gmdate('Y-m-d\TH:i:s\Z'),
                'module_version'   => MitalteliRemindersVersionCheck::CUSTOM_VERSION,
                'webtrees_version' => Webtrees::VERSION,
                'tables'           => $this->tables,
                'revert'           => 'See README.md, section "Reverting the table-name migration". '
                    . 'The rows of the dropped table, as they were before the migration, are in "backup".',
                'events'           => $this->events,
                'backup'           => $this->backup,
            ];

            $json = json_encode($document, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $data = Registry::filesystem()->data();

            // Flysystem 3 (webtrees 2.1+) has fileExists(); Flysystem 1 (webtrees 2.0) has has().
            $exists = method_exists($data, 'fileExists')
                ? $data->fileExists(self::DIRECTORY . '/.htaccess')
                : $data->has(self::DIRECTORY . '/.htaccess');

            if (!$exists) {
                $data->write(self::DIRECTORY . '/.htaccess', self::HTACCESS);
            }

            // Flysystem 3 (webtrees 2.1+) write() overwrites; Flysystem 1 (webtrees 2.0) refuses to
            // overwrite an existing file with write() and offers put() (write or update) for it.
            if (method_exists($data, 'fileExists')) {
                $data->write($this->path(), $json . "\n");
            } else {
                $data->put($this->path(), $json . "\n");
            }
        } catch (Throwable $e) {
            throw new RuntimeException('Cannot write the migration journal ' . $this->path() . ': ' . $e->getMessage(), 0, $e);
        }
    }
}
