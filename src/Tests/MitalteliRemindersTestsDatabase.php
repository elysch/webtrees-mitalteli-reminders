<?php

declare(strict_types=1);

namespace Mitalteli\Webtrees\Util\EventReminders;

require_once __DIR__ . '/../MitalteliRemindersDb.php';
require_once __DIR__ . '/../MitalteliRemindersSchema.php';
require_once __DIR__ . '/../MitalteliRemindersSubscriptions.php';
require_once __DIR__ . '/../MitalteliRemindersFollows.php';

/**
 * Self-tests of the database layer, the schema, the subscriptions and the follows.
 *
 * Everything that writes runs in MitalteliRemindersTestContext::sandbox() (rolled back) with
 * made-up XREFs "ZZT...": the real subscriptions are never touched. Must stay PHP 7.4 code.
 */
final class MitalteliRemindersTestsDatabase
{
    private const SUBS    = MitalteliRemindersSchema::SUBSCRIPTIONS;
    private const FOLLOWS = MitalteliRemindersSchema::FOLLOWS;

    private static function count(string $table, array $equal): int
    {
        return count(MitalteliRemindersDb::rows($table, $equal));
    }

    /**
     * @return array<string,array{0:string,1:callable}>
     */
    public static function cases(): array
    {
        $D = MitalteliRemindersDb::class;

        return [
            'db.driver' => ['Database: a supported driver, and prefix() puts the site prefix in front of a table', static function (MitalteliRemindersTestContext $t) use ($D): void {
                $driver = $D::driverName();
                $t->true(in_array($driver, ['mysql', 'mariadb', 'pgsql', 'sqlite', 'sqlsrv'], true), 'driver ' . $driver);
                $t->same('x', substr($D::prefix('x'), -1), 'ends with the table name');
                $t->true(strlen($D::prefix('individuals')) >= strlen('individuals'));
            }],
            'db.sandbox.rolls-back' => ['Sandbox: what a test writes is gone afterwards (and the exception of a failing test still rolls back)', static function (MitalteliRemindersTestContext $t) use ($D): void {
                $t->sandbox(static function () use ($D): void {
                    $D::insertIfMissing(self::FOLLOWS, ['gedid' => 'ZZTROLL', 'target' => 'ZZTROLL2']);
                });
                $t->same(0, self::count(self::FOLLOWS, ['gedid' => 'ZZTROLL']), 'after a normal run');

                $t->throws(static function () use ($t, $D): void {
                    $t->sandbox(static function () use ($D): void {
                        $D::insertIfMissing(self::FOLLOWS, ['gedid' => 'ZZTROLL', 'target' => 'ZZTROLL3']);

                        throw new \RuntimeException('boom');
                    });
                }, \RuntimeException::class);
                $t->same(0, self::count(self::FOLLOWS, ['gedid' => 'ZZTROLL']), 'after an exception');
            }],
            'db.sandbox.writes-are-visible-inside' => ['Sandbox: a write is visible to a read in the same sandbox', static function (MitalteliRemindersTestContext $t) use ($D): void {
                $t->sandbox(static function () use ($t, $D): void {
                    $D::insertIfMissing(self::SUBS, ['gedid' => 'ZZTIN']);
                    $t->same(1, self::count(self::SUBS, ['gedid' => 'ZZTIN']));
                });
            }],
            'db.schema.tables-and-columns' => ['Schema: both tables exist with every column the code reads', static function (MitalteliRemindersTestContext $t) use ($D): void {
                MitalteliRemindersSchema::ensure();
                $D::rows(self::SUBS, ['gedid' => 'ZZTNONE'], ['id', 'gedid', 'days_ahead', 'max_distance', 'include_deceased', 'include_marriages', 'created']);
                $D::rows(self::FOLLOWS, ['gedid' => 'ZZTNONE'], ['id', 'gedid', 'target', 'days_ahead', 'created']);
                $t->same(MitalteliRemindersSchema::SUBSCRIPTIONS, MitalteliRemindersSchema::subscriptions(), 'the active subscriptions table is the new one');
            }],
            'db.schema.ensure-idempotent' => ['Schema: ensure() and recheck() can run any number of times', static function (MitalteliRemindersTestContext $t): void {
                MitalteliRemindersSchema::ensure();
                MitalteliRemindersSchema::ensure();
                MitalteliRemindersSchema::recheck();
                MitalteliRemindersSchema::ensure();
                $t->true(true);
            }],
            'db.schema.quote-identifier' => ['Schema: table names with quotes, spaces, dots or semicolons are refused; plain ones are quoted for the driver', static function (MitalteliRemindersTestContext $t): void {
                $pdo = $t->pdo();

                foreach (['a`b', 'a"b', 'a b', 'a.b', 'a;b', '', str_repeat('a', 129), "a\nb", 'a]b', "a'b"] as $name) {
                    $t->throws(function () use ($t, $pdo, $name): void {
                        $t->call(new MitalteliRemindersSchemaProbe(), 'quote', [$pdo, $name]);
                    }, \InvalidArgumentException::class, 'name ' . $t::show($name));
                }

                $quoted = $t->call(new MitalteliRemindersSchemaProbe(), 'quote', [$pdo, 'wt_ok-name$1']);
                $t->contains('wt_ok-name$1', $quoted);
                $t->true($quoted !== 'wt_ok-name$1', 'quoted for the driver');
            }],
            'db.insert-if-missing' => ['insertIfMissing(): twice is one row; a different key is a second row', static function (MitalteliRemindersTestContext $t) use ($D): void {
                $t->sandbox(static function () use ($t, $D): void {
                    $D::insertIfMissing(self::SUBS, ['gedid' => 'ZZT1']);
                    $D::insertIfMissing(self::SUBS, ['gedid' => 'ZZT1']);
                    $t->same(1, self::count(self::SUBS, ['gedid' => 'ZZT1']), 'same key twice');
                    $D::insertIfMissing(self::SUBS, ['gedid' => 'ZZT2']);
                    $t->same(2, count($D::rows(self::SUBS, [], ['gedid'], [], ['gedid' => ['ZZT1', 'ZZT2']])), 'two keys');
                });
            }],
            'db.insert-if-missing.keeps-values' => ['insertIfMissing(): an existing row keeps its settings', static function (MitalteliRemindersTestContext $t) use ($D): void {
                $t->sandbox(static function () use ($t, $D): void {
                    $D::insertIfMissing(self::SUBS, ['gedid' => 'ZZT1']);
                    $D::update(self::SUBS, ['gedid' => 'ZZT1'], ['days_ahead' => 5]);
                    $D::insertIfMissing(self::SUBS, ['gedid' => 'ZZT1']);
                    $t->same('5', $D::scalar(self::SUBS, 'days_ahead', ['gedid' => 'ZZT1']));
                });
            }],
            'db.rows.filters' => ['rows(): equal, IN (including the empty list), "different" and ordering', static function (MitalteliRemindersTestContext $t) use ($D): void {
                $t->sandbox(static function () use ($t, $D): void {
                    foreach (['ZZT3', 'ZZT1', 'ZZT2'] as $xref) {
                        $D::insertIfMissing(self::SUBS, ['gedid' => $xref]);
                    }

                    $in = ['gedid' => ['ZZT1', 'ZZT2', 'ZZT3']];
                    $t->same(['ZZT1', 'ZZT2', 'ZZT3'], array_map(static function ($row) { return $row->gedid; }, $D::rows(self::SUBS, [], ['gedid'], ['gedid'], $in)), 'ordered');
                    $t->same([], $D::rows(self::SUBS, [], [], [], ['gedid' => []]), 'IN () matches nothing (and is not invalid SQL)');
                    $t->same(2, count($D::rows(self::SUBS, [], ['gedid'], [], $in, ['gedid' => 'ZZT2'])), 'different');
                    $t->same(1, count($D::rows(self::SUBS, ['gedid' => 'ZZT2'], ['gedid'])), 'equal');
                    $t->same([], $D::rows(self::SUBS, ['gedid' => 'ZZTNOPE']), 'no match');
                    $t->same(null, $D::row(self::SUBS, ['gedid' => 'ZZTNOPE']), 'row() without a match');
                    $t->same(null, $D::scalar(self::SUBS, 'days_ahead', ['gedid' => 'ZZTNOPE']), 'scalar() without a match');
                });
            }],
            'db.upsert' => ['upsert(): inserts a new row, updates an existing one, never duplicates', static function (MitalteliRemindersTestContext $t) use ($D): void {
                $t->sandbox(static function () use ($t, $D): void {
                    $D::upsert(self::SUBS, ['gedid' => 'ZZT1'], ['days_ahead' => 2]);
                    $D::upsert(self::SUBS, ['gedid' => 'ZZT1'], ['days_ahead' => 6]);
                    $t->same(1, self::count(self::SUBS, ['gedid' => 'ZZT1']));
                    $t->same('6', $D::scalar(self::SUBS, 'days_ahead', ['gedid' => 'ZZT1']));
                });
            }],
            'db.update-delete.no-match' => ['update()/delete(): matching nothing is not an error and changes nothing', static function (MitalteliRemindersTestContext $t) use ($D): void {
                $t->sandbox(static function () use ($t, $D): void {
                    $D::insertIfMissing(self::SUBS, ['gedid' => 'ZZT1']);
                    $D::update(self::SUBS, ['gedid' => 'ZZTNOPE'], ['days_ahead' => 7]);
                    $D::delete(self::SUBS, ['gedid' => 'ZZTNOPE']);
                    $t->same('1', $D::scalar(self::SUBS, 'days_ahead', ['gedid' => 'ZZT1']), 'untouched');
                    $t->same(1, self::count(self::SUBS, ['gedid' => 'ZZT1']));
                });
            }],
            'db.values.special-characters' => ['Values: quotes, SQL, LIKE wildcards and a backslash are stored and found literally', static function (MitalteliRemindersTestContext $t) use ($D): void {
                $t->sandbox(static function () use ($t, $D): void {
                    $values = ["ZZ'\"%_\\", "ZZ'; DROP TABLE x;--", 'ZZ%', 'ZZ_', "ZZ\u{E9}\u{4E2D}"];

                    foreach ($values as $value) {
                        $D::insertIfMissing(self::SUBS, ['gedid' => $value]);
                    }

                    foreach ($values as $value) {
                        $t->same(1, self::count(self::SUBS, ['gedid' => $value]), 'exact ' . $t::show($value));
                    }

                    $t->same(0, self::count(self::SUBS, ['gedid' => 'ZZZ']), '"ZZ%" is not a pattern');
                    $t->same(1, self::count(self::SUBS, ['gedid' => 'ZZ%']), 'literal percent only matches itself');
                });
            }],
            'db.names.empty-and-zero' => ['Name search: no words (or only empty ones) finds nobody; limit 0 or below finds nobody', static function (MitalteliRemindersTestContext $t) use ($D): void {
                $tree = $t->requireTree();
                $t->same([], $D::xrefsByNameWords($tree->id(), [], 3), 'no words');
                $t->same([], $D::xrefsByNameWords($tree->id(), [''], 3), 'one empty word');
                $t->same([], $D::xrefsByNameWords($tree->id(), ["\0"], 3), 'a word that is only a NUL byte');
                $t->same([], $D::xrefsByNameWords($tree->id(), ['a'], 0), 'limit 0');
                $t->same([], $D::xrefsByNameWords($tree->id(), ['a'], -1), 'limit -1');
            }],
            'db.names.like-wildcards' => ['Name search: %, _ and \\ in a word are literal, not wildcards', static function (MitalteliRemindersTestContext $t) use ($D): void {
                $tree = $t->requireTree();

                foreach (['%%%', '%_%_%', '\\', '_\\%', '%'] as $word) {
                    $found = $D::xrefsByNameWords($tree->id(), [$word], 50);

                    foreach ($found as $xref) {
                        // A person is only allowed to match when a name really contains the character.
                        $person = \Fisharebest\Webtrees\Registry::individualFactory()->make($xref, $tree);
                        $names  = $person === null ? '' : implode(' ', array_column($person->getAllNames(), 'full'));
                        $t->true(strpos($names, $word) !== false, 'word ' . $t::show($word) . ' matched ' . $xref . ' whose names do not contain it');
                    }
                }
            }],
            'db.names.injection' => ['Name search: SQL in a word is just text; the name table survives', static function (MitalteliRemindersTestContext $t) use ($D): void {
                $tree  = $t->requireTree();
                $words = ["x' OR '1'='1", 'x"; DROP TABLE name; --', "x\\' OR 1=1 --", "x%' UNION SELECT 1 --", str_repeat('z', 5000)];

                foreach ($words as $word) {
                    $t->same([], $D::xrefsByNameWords($tree->id(), [$word], 10), 'word ' . $t::show($word));
                }

                $t->true(is_array($D::xrefsByNameWords($tree->id(), ["x\0y"], 5)), 'a NUL byte in a word (PostgreSQL rejects it in a string) does not fail');
                $t->true(is_array($D::xrefsByNameWords($tree->id(), ['a'], 1)), 'table still readable');
            }],
            'db.names.many-and-unicode' => ['Name search: 40 words at once and accented words do not fail', static function (MitalteliRemindersTestContext $t) use ($D): void {
                $tree = $t->requireTree();
                $t->same([], $D::xrefsByNameWords($tree->id(), array_fill(0, 40, 'qzxjkw'), 10), '40 words');
                $t->true(is_array($D::xrefsByNameWords($tree->id(), ["\u{C4}\u{D6}\u{DC}", "\u{4E2D}\u{6587}", "\u{1F600}"], 10)), 'accents, CJK, emoji');
                $t->true(is_array($D::xrefsByNameWords(-1, ['a'], 10)) && $D::xrefsByNameWords(-1, ['a'], 10) === [], 'an unknown tree id');
            }],
            'subs.subscribe' => ['Subscriptions: subscribe is idempotent; a row without a webtrees account is not listed or found', static function (MitalteliRemindersTestContext $t): void {
                $t->sandbox(static function () use ($t): void {
                    $subs = new MitalteliRemindersSubscriptions();
                    $subs->subscribe('ZZT1');
                    $subs->subscribe('ZZT1');
                    $t->same(1, self::count(self::SUBS, ['gedid' => 'ZZT1']));
                    $t->same(null, $subs->find('ZZT1'), 'find() needs the linked account');

                    foreach ($subs->all() as $row) {
                        $t->notSame('ZZT1', $row['gedid'] ?? null, 'all() lists only rows that have an account');
                    }
                });
            }],
            'subs.update-prefs' => ['Subscriptions: updatePrefs() stores the numbers and 0/1 flags; unknown XREFs create nothing', static function (MitalteliRemindersTestContext $t) use ($D): void {
                $t->sandbox(static function () use ($t, $D): void {
                    $subs = new MitalteliRemindersSubscriptions();
                    $subs->subscribe('ZZT1');
                    $subs->updatePrefs('ZZT1', 3, 5, true, false);
                    $row = $D::row(self::SUBS, ['gedid' => 'ZZT1']);
                    $t->same([3, 5, 1, 0], [(int) $row->days_ahead, (int) $row->max_distance, (int) $row->include_deceased, (int) $row->include_marriages], 'first values');
                    $subs->updatePrefs('ZZT1', 7, 100, false, true);
                    $row = $D::row(self::SUBS, ['gedid' => 'ZZT1']);
                    $t->same([7, 100, 0, 1], [(int) $row->days_ahead, (int) $row->max_distance, (int) $row->include_deceased, (int) $row->include_marriages], 'limits');
                    $subs->updatePrefs('ZZTNOPE', 1, 1);
                    $t->same(0, self::count(self::SUBS, ['gedid' => 'ZZTNOPE']), 'unknown xref');
                });
            }],
            'subs.unsubscribe' => ['Subscriptions: unsubscribe removes the row; unsubscribing a stranger is not an error', static function (MitalteliRemindersTestContext $t): void {
                $t->sandbox(static function () use ($t): void {
                    $subs = new MitalteliRemindersSubscriptions();
                    $subs->subscribe('ZZT1');
                    $subs->unsubscribe('ZZT1');
                    $subs->unsubscribe('ZZT1');
                    $subs->unsubscribe('ZZTNOPE');
                    $t->same(0, self::count(self::SUBS, ['gedid' => 'ZZT1']));
                });
            }],
            'follows.follow' => ['Follows: following twice is one row; order is the order they were added', static function (MitalteliRemindersTestContext $t): void {
                $t->sandbox(static function () use ($t): void {
                    $follows = new MitalteliRemindersFollows();
                    $follows->follow('ZZT1', 'ZZTB');
                    $follows->follow('ZZT1', 'ZZTA');
                    $follows->follow('ZZT1', 'ZZTB');
                    $t->same(['ZZTB', 'ZZTA'], $follows->targets('ZZT1'));
                    $t->same([], $follows->targets('ZZTNOBODY'), 'nobody');
                });
            }],
            'follows.days-clamp' => ['Follows: days ahead are clamped to 0-7 and can be cleared (null)', static function (MitalteliRemindersTestContext $t): void {
                $t->sandbox(static function () use ($t): void {
                    $follows = new MitalteliRemindersFollows();
                    $follows->follow('ZZT1', 'ZZTA');

                    foreach ([[-5, 0], [0, 0], [3, 3], [7, 7], [8, 7], [PHP_INT_MAX, 7]] as [$in, $out]) {
                        $follows->setDays('ZZT1', 'ZZTA', $in);
                        $t->same((string) $out, MitalteliRemindersDb::scalar(self::FOLLOWS, 'days_ahead', ['gedid' => 'ZZT1', 'target' => 'ZZTA']), 'stored value after setDays(' . $in . ')');
                        $t->same($out, $follows->daysByTarget('ZZT1')['ZZTA'], 'setDays(' . $in . ')');
                    }

                    $follows->setDays('ZZT1', 'ZZTA', null);
                    $t->same(null, $follows->daysByTarget('ZZT1')['ZZTA'], 'cleared');
                    $follows->setDays('ZZT1', 'ZZTNOTFOLLOWED', 4);
                    $t->same(['ZZTA'], array_keys($follows->daysByTarget('ZZT1')), 'setting days of a person nobody follows adds nothing');
                });
            }],
            'follows.days-clamp-on-read' => ['Follows: an out-of-range value already stored (written by something else) is still read as 0-7', static function (MitalteliRemindersTestContext $t): void {
                $t->sandbox(static function () use ($t): void {
                    $follows = new MitalteliRemindersFollows();
                    $follows->follow('ZZT1', 'ZZTA');
                    $follows->follow('ZZT1', 'ZZTB');
                    MitalteliRemindersDb::update(self::FOLLOWS, ['gedid' => 'ZZT1', 'target' => 'ZZTA'], ['days_ahead' => 99]);
                    MitalteliRemindersDb::update(self::FOLLOWS, ['gedid' => 'ZZT1', 'target' => 'ZZTB'], ['days_ahead' => -4]);
                    $t->same(['ZZTA' => 7, 'ZZTB' => 0], $follows->daysByTarget('ZZT1'));
                });
            }],
            'follows.unfollow' => ['Follows: unfollow removes only that target; unfollowing a stranger is not an error', static function (MitalteliRemindersTestContext $t): void {
                $t->sandbox(static function () use ($t): void {
                    $follows = new MitalteliRemindersFollows();
                    $follows->follow('ZZT1', 'ZZTA');
                    $follows->follow('ZZT1', 'ZZTB');
                    $follows->follow('ZZT2', 'ZZTA');
                    $follows->unfollow('ZZT1', 'ZZTA');
                    $follows->unfollow('ZZT1', 'ZZTNOPE');
                    $t->same(['ZZTB'], $follows->targets('ZZT1'));
                    $t->same(['ZZTA'], $follows->targets('ZZT2'), 'another subscriber is untouched');
                });
            }],
            'follows.long-xref' => ['Follows: 20-character XREFs (the column size) are stored whole', static function (MitalteliRemindersTestContext $t): void {
                $t->sandbox(static function () use ($t): void {
                    $follows = new MitalteliRemindersFollows();
                    $subscriber = 'ZZT' . str_repeat('A', 17);
                    $target     = 'ZZT' . str_repeat('B', 17);
                    $follows->follow($subscriber, $target);
                    $t->same([$target], $follows->targets($subscriber));
                });
            }],
        ];
    }
}

/** Reaches the private quoteIdentifier() of the schema class without changing its visibility. */
final class MitalteliRemindersSchemaProbe
{
    public function quote(\PDO $pdo, string $name): string
    {
        $method = new \ReflectionMethod(MitalteliRemindersSchema::class, 'quoteIdentifier');
        $method->setAccessible(true);

        return $method->invoke(null, $pdo, $name);
    }
}
