<?php

declare(strict_types=1);

namespace Mitalteli\Webtrees\Util\EventReminders;

use Fisharebest\Webtrees\Date;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Webtrees;

require_once __DIR__ . '/../MitalteliRemindersCompat.php';
require_once __DIR__ . '/../MitalteliRemindersTimestamp.php';

/**
 * Self-tests of the webtrees-version compatibility layer and of the date arithmetic.
 * Must stay PHP 7.4 code.
 */
final class MitalteliRemindersTestsCompat
{
    /**
     * A timestamp stand-in for a UTC instant, in a time zone.
     */
    private static function stamp(string $utc, string $zone = 'UTC', string $locale = 'en'): MitalteliRemindersTimestamp
    {
        return new MitalteliRemindersTimestamp((int) (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->format('U'), $zone, $locale);
    }

    private static function needCalendar(MitalteliRemindersTestContext $t): void
    {
        if (!function_exists('gregoriantojd')) {
            $t->skip('gregoriantojd() is not available (ext-calendar)');
        }
    }

    /**
     * @return array<string,array{0:string,1:callable}>
     */
    public static function cases(): array
    {
        $C = MitalteliRemindersCompat::class;

        return [
            'compat.string.contains' => ['String helpers: contains() with empty, equal, longer, multibyte and case-sensitive needles', static function (MitalteliRemindersTestContext $t) use ($C): void {
                $t->true($C::contains('abc', ''), 'empty needle');
                $t->true($C::contains('', ''), 'both empty');
                $t->false($C::contains('', 'a'), 'empty haystack');
                $t->true($C::contains('abc', 'abc'), 'equal');
                $t->false($C::contains('abc', 'abcd'), 'needle longer');
                $t->true($C::contains("caf\u{E9} au lait", "\u{E9}"), 'multibyte');
                $t->false($C::contains('ABC', 'abc'), 'case sensitive');
                $t->true($C::contains('a\\b', '\\'), 'backslash');
            }],
            'compat.string.starts-ends' => ['String helpers: startsWith()/endsWith() at the edges', static function (MitalteliRemindersTestContext $t) use ($C): void {
                $t->true($C::startsWith('abc', ''), 'starts: empty needle');
                $t->true($C::startsWith('abc', 'abc'), 'starts: equal');
                $t->false($C::startsWith('abc', 'abcd'), 'starts: longer');
                $t->false($C::startsWith('abc', 'b'), 'starts: middle');
                $t->true($C::startsWith("\u{E9}t\u{E9}", "\u{E9}"), 'starts: multibyte');
                $t->true($C::endsWith('abc', ''), 'ends: empty needle');
                $t->true($C::endsWith('abc', 'abc'), 'ends: equal');
                $t->false($C::endsWith('abc', 'xabc'), 'ends: longer');
                $t->false($C::endsWith('abc', 'b'), 'ends: middle');
                $t->true($C::endsWith('a.php', '.php'), 'ends: suffix');
                $t->false($C::endsWith('', 'a'), 'ends: empty haystack');
            }],
            'compat.request.values' => ['Request values: non-string, missing and array parameters fall back to the default', static function (MitalteliRemindersTestContext $t) use ($C): void {
                $request = $t->request('GET', ['a' => 'x', 'b' => ['y'], 'c' => '', 'd' => '0'])->withAttribute('s', 'str')->withAttribute('n', 5)->withAttribute('z', null);
                $t->same('x', $C::queryString($request, 'a'));
                $t->same('', $C::queryString($request, 'b'), 'array value');
                $t->same('dflt', $C::queryString($request, 'b', 'dflt'), 'array value, custom default');
                $t->same('', $C::queryString($request, 'missing'));
                $t->same('', $C::queryString($request, 'c'), 'empty string stays empty');
                $t->same('0', $C::queryString($request, 'd'), '"0" is a string, not empty');
                $t->same('str', $C::attribute($request, 's'));
                $t->same('dflt', $C::attribute($request, 'n', 'dflt'), 'integer attribute');
                $t->same('', $C::attribute($request, 'z'), 'null attribute');
            }],
            'compat.request.body' => ['Request body: null, object and array bodies', static function (MitalteliRemindersTestContext $t) use ($C): void {
                $t->same([], $C::body($t->request('POST')), 'no body');
                $t->same([], $C::body($t->request('POST')->withParsedBody((object) ['a' => 1])), 'object body');
                $t->same(['a' => '1'], $C::body($t->request('POST', [], ['a' => '1'])), 'array body');
                $t->same([], $C::body($t->request('POST', [], [])), 'empty array body');
            }],
            'compat.timestamp.leap-day' => ['Dates: 28 Feb 2024 + 1 day is 29 Feb (leap day), + 2 is 1 Mar', static function (MitalteliRemindersTestContext $t): void {
                self::needCalendar($t);
                $base = self::stamp('2024-02-28 12:00:00');
                $t->same(gregoriantojd(2, 29, 2024), $base->addDays(1)->julianDay(), '+1');
                $t->same(gregoriantojd(3, 1, 2024), $base->addDays(2)->julianDay(), '+2');
                $t->same(gregoriantojd(2, 28, 2025) + 1, self::stamp('2025-02-28 12:00:00')->addDays(1)->julianDay(), '2025 is not a leap year: 28 Feb + 1 = 1 Mar');
            }],
            'compat.timestamp.year-end' => ['Dates: 31 Dec + 1 day is 1 Jan; a full year later is the same day', static function (MitalteliRemindersTestContext $t): void {
                self::needCalendar($t);
                $base = self::stamp('2026-12-31 23:59:59');
                $t->same(gregoriantojd(1, 1, 2027), $base->addDays(1)->julianDay(), '+1');
                $t->same(gregoriantojd(12, 31, 2027), $base->addDays(365)->julianDay(), '+365');
                $t->same(gregoriantojd(12, 31, 2027) + 366, self::stamp('2026-12-31 00:00:00')->addDays(365 + 366)->julianDay() , '+731 days from 31 Dec 2026');
            }],
            'compat.timestamp.zero-and-negative' => ['Dates: addDays(0) is the same day; negative values go back', static function (MitalteliRemindersTestContext $t): void {
                self::needCalendar($t);
                $base = self::stamp('2024-03-01 08:00:00');
                $t->same($base->julianDay(), $base->addDays(0)->julianDay(), '0');
                $t->same(gregoriantojd(2, 29, 2024), $base->addDays(-1)->julianDay(), '-1');
                $t->same($base->julianDay() - 366, $base->addDays(-366)->julianDay(), '-366');
            }],
            'compat.timestamp.zone-changes-the-day' => ['Dates: the same instant is a different calendar day in different time zones', static function (MitalteliRemindersTestContext $t): void {
                self::needCalendar($t);
                $utc = self::stamp('2024-03-10 23:30:00', 'UTC')->julianDay();
                $t->same(gregoriantojd(3, 10, 2024), $utc, 'UTC');
                $t->same($utc + 1, self::stamp('2024-03-10 23:30:00', 'Pacific/Kiritimati')->julianDay(), 'UTC+14 is already the next day');
                $t->same($utc, self::stamp('2024-03-10 23:30:00', 'Pacific/Pago_Pago')->julianDay(), 'UTC-11 is still the same day');
                $t->same($utc, self::stamp('2024-03-10 00:30:00', 'America/Mexico_City')->julianDay() + 1, 'Mexico City is still on the 9th at 00:30 UTC');
            }],
            'compat.timestamp.dst-day' => ['Dates: a 23-hour daylight-saving day still counts as one day', static function (MitalteliRemindersTestContext $t): void {
                self::needCalendar($t);
                $base = self::stamp('2024-03-30 11:00:00', 'Europe/Berlin');
                $t->same($base->julianDay() + 1, $base->addDays(1)->julianDay(), '+1 (30 -> 31 March, clocks go forward)');
                $t->same($base->julianDay() + 2, $base->addDays(2)->julianDay(), '+2');
                $fall = self::stamp('2024-10-26 11:00:00', 'Europe/Berlin');
                $t->same($fall->julianDay() + 2, $fall->addDays(2)->julianDay(), 'clocks go back: 26 -> 28 October');
            }],
            'compat.timestamp.iso-format' => ['Dates: isoFormat() works for English, German, Spanish, Chinese and an unknown locale', static function (MitalteliRemindersTestContext $t): void {
                foreach (['en', 'de', 'es', 'zh_CN', 'xx_YY'] as $locale) {
                    $text = self::stamp('2024-03-10 12:00:00', 'UTC', $locale)->isoFormat('dddd, LL');
                    $t->true($text !== '' && strpos($text, '2024') !== false, 'locale ' . $locale . ': ' . $text);
                }
            }],
            'compat.timestamp.locale-fallback' => ['Dates: an unknown locale falls back to its language, then to English (never a literal "L")', static function (MitalteliRemindersTestContext $t): void {
                $t->same('de', MitalteliRemindersTimestamp::knownLocale('de_XX'), 'unknown region');
                $t->same('de', MitalteliRemindersTimestamp::knownLocale('de'), 'known language');
                $t->same('zh_CN', MitalteliRemindersTimestamp::knownLocale('zh_CN'), 'known with region');
                $t->same('en', MitalteliRemindersTimestamp::knownLocale('xx_YY'), 'unknown language');
                $t->same('en', MitalteliRemindersTimestamp::knownLocale(''), 'empty');
                $t->same('en', MitalteliRemindersTimestamp::knownLocale("../../etc"), 'junk');
            }],
            'compat.now.api' => ['now(): has julianDay(), addDays() and isoFormat() that agree with each other', static function (MitalteliRemindersTestContext $t) use ($C): void {
                $now = $C::now();
                $t->true(is_int($now->julianDay()) && $now->julianDay() > 2460000, 'julian day of today');
                $t->same($now->julianDay() + 1, $now->addDays(1)->julianDay(), '+1');
                $t->same($now->julianDay() - 1, $now->addDays(-1)->julianDay(), '-1');
                $t->true(strlen($now->addDays(3)->isoFormat('D MMM')) >= 3, 'isoFormat');
            }],
            'compat.service.unknown' => ['service(): an unknown class throws instead of returning null', static function (MitalteliRemindersTestContext $t) use ($C): void {
                $t->throws(static function () use ($C): void {
                    $C::service('No\\Such\\Service\\Anywhere');
                });
            }],
            'compat.flags.consistent' => ['Feature flags agree with the webtrees version and with each other', static function (MitalteliRemindersTestContext $t) use ($C): void {
                $version = Webtrees::VERSION;
                $t->same(version_compare($version, '2.2.0-dev', '>='), $C::hasContainer(), 'container (2.2+) on ' . $version);
                $t->same(version_compare($version, '2.1.0-dev', '>='), $C::hasTimestampFactory(), 'timestamp factory (2.1+) on ' . $version);
                $t->same(version_compare($version, '2.1.0-dev', '>='), $C::hasRelationshipService(), 'relationship service (2.1+) on ' . $version);
                $t->same($C::hasRelationshipService(), $C::relationshipService() !== null, 'relationshipService() follows the flag');
            }],
            'compat.exceptions' => ['Exceptions: accessDenied()/notFound() give throwable HTTP exceptions that keep their message', static function (MitalteliRemindersTestContext $t) use ($C): void {
                $denied = $C::accessDenied('nope');
                $t->true($denied instanceof \Throwable && class_exists(get_class($denied)), 'access denied');
                $t->same('nope', $denied->getMessage());
                $missing = $C::notFound('gone');
                $t->true($missing instanceof \Throwable, 'not found');
                $t->notSame(get_class($denied), get_class($missing), 'two different classes');
            }],
            'compat.tree.missing' => ['tree(): a request without a tree is an error, not a null tree', static function (MitalteliRemindersTestContext $t) use ($C): void {
                $t->throws(static function () use ($t, $C): void {
                    $C::tree($t->request());
                });
            }],
            'compat.date.display' => ['Date display: leap day, "about" dates, empty and invalid dates never throw', static function (MitalteliRemindersTestContext $t) use ($C): void {
                $tree = $t->requireTree();
                $t->contains('2024', $C::displayDate(new Date('29 FEB 2024'), $tree), 'leap day');
                $t->contains('1850', $C::displayDate(new Date('ABT 1850'), $tree), 'about');
                $t->contains('1850', $C::displayDate(new Date('BET 1850 AND 1860'), $tree), 'between');
                $t->true(is_string($C::displayDate(new Date(''), $tree)), 'empty');
                $t->true(is_string($C::displayDate(new Date('not a date'), $tree)), 'invalid');
            }],
        ];
    }
}
