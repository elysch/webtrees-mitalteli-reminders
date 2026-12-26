<?php

declare(strict_types=1);

namespace Mitalteli\Webtrees\Util\EventReminders;

use Throwable;

require_once __DIR__ . '/MitalteliRemindersTestKit.php';
require_once __DIR__ . '/MitalteliRemindersTestsRules.php';
require_once __DIR__ . '/MitalteliRemindersTestsCompat.php';
require_once __DIR__ . '/MitalteliRemindersTestsThemes.php';
require_once __DIR__ . '/MitalteliRemindersTestsDatabase.php';
require_once __DIR__ . '/MitalteliRemindersTestsDomain.php';
require_once __DIR__ . '/MitalteliRemindersTestsEnvironment.php';

/**
 * The module's self-tests: lists them and runs one at a time (the settings page asks for them one by
 * one, so a slow or crashing test cannot take the others with it).
 *
 * A test is identified by "<group>.<name>" and is one of: pass, fail, skip (cannot run here) or a
 * pass with a note. Nothing a test does survives: writes run in a rolled-back transaction.
 * Must stay PHP 7.4 code.
 */
final class MitalteliRemindersTestRunner
{
    /** Group key => title (English; the settings page translates it), in display order. */
    public const GROUPS = [
        'env'      => 'Installation',
        'rules'    => 'Input rules',
        'compat'   => 'Compatibility and dates',
        'themes'   => 'Themes and icons',
        'db'       => 'Database layer',
        'subs'     => 'Subscriptions',
        'follows'  => 'Followed people',
        'settings' => 'Settings',
        'cron'     => 'Cron endpoint',
        'routes'   => 'URLs',
        'rel'      => 'Relatives and relationship names',
        'service'  => 'Digest and upcoming events',
        'views'    => 'Views',
        'i18n'     => 'Translations',
    ];

    /** @var array<string,array{0:string,1:callable}>|null */
    private static $cases = null;

    /**
     * @return array<string,array{0:string,1:callable}> id => [title, test]
     */
    private static function cases(): array
    {
        if (self::$cases === null) {
            self::$cases = array_merge(
                MitalteliRemindersTestsEnvironment::cases(),
                MitalteliRemindersTestsRules::cases(),
                MitalteliRemindersTestsCompat::cases(),
                MitalteliRemindersTestsThemes::cases(),
                MitalteliRemindersTestsDatabase::cases(),
                MitalteliRemindersTestsDomain::cases()
            );
        }

        return self::$cases;
    }

    /** The group of a test id ("rules.xref.valid" => "rules"). */
    public static function groupOf(string $id): string
    {
        return explode('.', $id)[0];
    }

    /**
     * Every test, grouped in display order.
     *
     * @return list<array{id:string,group:string,title:string}>
     */
    public static function catalog(): array
    {
        $order = array_flip(array_keys(self::GROUPS));
        $list  = [];
        $n     = 0;

        foreach (self::cases() as $id => $case) {
            $group  = self::groupOf($id);
            $list[] = ['id' => $id, 'group' => $group, 'title' => $case[0], 'sort' => [$order[$group] ?? 99, $n++]];
        }

        usort($list, static function (array $a, array $b): int {
            return $a['sort'] <=> $b['sort'];
        });

        return array_map(static function (array $row): array {
            unset($row['sort']);

            return $row;
        }, $list);
    }

    /**
     * Run one test.
     *
     * @return array{id:string,status:string,message:string,ms:int}
     */
    public static function run(MitalteliRemindersModule $module, string $id): array
    {
        $cases = self::cases();

        if (!isset($cases[$id])) {
            return ['id' => $id, 'status' => 'fail', 'message' => 'Unknown test', 'ms' => 0];
        }

        // A slow site should not cut a test short (a family tree walk can take a while).
        @set_time_limit(120);

        $start  = microtime(true);
        $status = 'pass';
        $note   = '';
        $level  = ob_get_level();

        ob_start();

        try {
            $cases[$id][1](new MitalteliRemindersTestContext($module));
        } catch (MitalteliRemindersTestNote $e) {
            $note = $e->getMessage();
        } catch (MitalteliRemindersTestSkipped $e) {
            $status = 'skip';
            $note   = $e->getMessage();
        } catch (MitalteliRemindersTestFailure $e) {
            $status = 'fail';
            $note   = $e->getMessage();
        } catch (Throwable $e) {
            $status = 'fail';
            $note   = get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
        }

        // Whatever a test printed is a defect of its own (it would corrupt the JSON answer).
        $output = '';

        while (ob_get_level() > $level) {
            $output .= (string) ob_get_clean();
        }

        if ($output !== '' && $status === 'pass') {
            $status = 'fail';
            $note   = 'The test printed output: ' . mb_substr(trim($output), 0, 120);
        }

        return [
            'id'      => $id,
            'status'  => $status,
            'message' => mb_substr($note, 0, 600),
            'ms'      => (int) round((microtime(true) - $start) * 1000),
        ];
    }
}
