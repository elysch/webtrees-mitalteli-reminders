<?php

declare(strict_types=1);

namespace Mitalteli\Webtrees\Util\EventReminders;

require_once __DIR__ . '/../MitalteliRemindersRules.php';

/**
 * Self-tests of the input rules (MitalteliRemindersRules): pure functions, no database.
 * Must stay PHP 7.4 code.
 */
final class MitalteliRemindersTestsRules
{
    /**
     * @return array<string,array{0:string,1:callable}> id => [title, test]
     */
    public static function cases(): array
    {
        $R = MitalteliRemindersRules::class;

        return [
            'rules.xref.accepts-valid' => ['XREF: accepts 1-20 letters/digits', static function (MitalteliRemindersTestContext $t) use ($R): void {
                foreach (['I1', 'F123', 'X0001', 'a', 'Z9', str_repeat('A', 20)] as $value) {
                    $t->true($R::isXref($value), 'should accept ' . $t::show($value));
                }
            }],
            'rules.xref.rejects-invalid' => ['XREF: rejects empty, too long, newline, spaces, symbols, Unicode, NUL', static function (MitalteliRemindersTestContext $t) use ($R): void {
                $bad = ['', str_repeat('A', 21), "I1\n", "\nI1", "I1\r\n", 'I 1', 'I/1', 'I1;', "I1\0", ' I1', 'I1 ', "\u{FF29}1", "\u{0130}1", "\u{E9}1", "I1'--", 'I1"'];

                foreach ($bad as $value) {
                    $t->false($R::isXref($value), 'should reject ' . $t::show($value));
                }
            }],
            'rules.xref.trailing-newline' => ['XREF: "I1\\n" is not an XREF (PCRE "$" would let it through)', static function (MitalteliRemindersTestContext $t) use ($R): void {
                $t->same(1, preg_match('/^[A-Za-z0-9]{1,20}$/', "I1\n"), 'the classic pattern accepts the newline (why \\z is used)');
                $t->false($R::isXref("I1\n"));
            }],
            'rules.days.clamp' => ['Days ahead: clamped to 0-7', static function (MitalteliRemindersTestContext $t) use ($R): void {
                foreach ([[-1, 0], [0, 0], [1, 1], [7, 7], [8, 7], [PHP_INT_MAX, 7], [PHP_INT_MIN, 0]] as [$in, $out]) {
                    $t->same($out, $R::days($in), 'days(' . $in . ')');
                }
            }],
            'rules.distance.clamp' => ['Relationship distance: clamped to 0-100', static function (MitalteliRemindersTestContext $t) use ($R): void {
                foreach ([[-5, 0], [0, 0], [1, 1], [100, 100], [101, 100], [PHP_INT_MAX, 100], [PHP_INT_MIN, 0]] as [$in, $out]) {
                    $t->same($out, $R::distance($in), 'distance(' . $in . ')');
                }
            }],
            'rules.email.accepts-valid' => ['Email: accepts ordinary, plus-tagged, sub-domain and 64-character local parts', static function (MitalteliRemindersTestContext $t) use ($R): void {
                foreach (['a@example.org', 'a+tag@example.org', 'first.last@sub.example.org', str_repeat('a', 64) . '@example.org'] as $value) {
                    $t->true($R::isEmail($value), 'should accept ' . $t::show($value));
                }
            }],
            'rules.email.rejects-invalid' => ['Email: rejects malformed, spaces, header injection, NUL, Unicode, bad dots/hyphens', static function (MitalteliRemindersTestContext $t) use ($R): void {
                $bad = ['', 'a', 'a@', '@b.org', 'a@b', "a@b.org\r\nBcc: x@y.z", "a@b.org\n", ' a@b.org', 'a@b.org ', 'a b@c.org', "\u{FC}@example.org",
                    str_repeat('a', 65) . '@example.org', "a@b.org\0", 'a@exa_mple.org', 'a@.org', 'a@b..org', 'a..b@c.org', '.a@b.org', 'a.@b.org', 'a@-b.org', 'a@b-.org'];

                foreach ($bad as $value) {
                    $t->false($R::isEmail($value), 'should reject ' . $t::show($value));
                }
            }],
            'rules.email.length-boundary' => ['Email: 254 characters is the longest accepted, 255 is rejected', static function (MitalteliRemindersTestContext $t) use ($R): void {
                $make = static function (int $last) : string {
                    return str_repeat('a', 64) . '@' . str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.' . str_repeat('d', $last) . '.org';
                };
                $t->same(254, strlen($make(57)));
                $t->true($R::isEmail($make(57)), '254 characters');
                $t->same(255, strlen($make(58)));
                $t->false($R::isEmail($make(58)), '255 characters');
            }],
            'rules.token.accepts-valid' => ['Cron token: accepts 32 to 128 characters of [A-Za-z0-9_-]', static function (MitalteliRemindersTestContext $t) use ($R): void {
                foreach ([str_repeat('A', 32), str_repeat('a', 128), str_repeat('aZ09_-', 10), bin2hex(random_bytes(32))] as $value) {
                    $t->true($R::isCronToken($value), 'should accept a ' . strlen($value) . '-character token');
                }
            }],
            'rules.token.rejects-invalid' => ['Cron token: rejects 31/129 characters, spaces, "+", "/", newline, Unicode, empty', static function (MitalteliRemindersTestContext $t) use ($R): void {
                $bad = [str_repeat('A', 31), str_repeat('A', 129), str_repeat('A', 31) . ' ', str_repeat('A', 31) . '+', str_repeat('A', 31) . '/',
                    str_repeat('A', 32) . "\n", str_repeat('A', 31) . "\u{E9}", '', str_repeat('A', 31) . "\0"];

                foreach ($bad as $value) {
                    $t->false($R::isCronToken($value), 'should reject ' . $t::show($value));
                }
            }],
            'rules.line.strips-control-characters' => ['Clean line: CR/LF/tab become spaces (no header injection), result trimmed', static function (MitalteliRemindersTestContext $t) use ($R): void {
                $out = $R::cleanLine("From\r\nBcc: evil@example.org\tx  ", 100);
                $t->same('From Bcc: evil@example.org x', $out);
                $t->same('', $R::cleanLine("  \n\t ", 10), 'whitespace only');
                $t->same('', $R::cleanLine('', 10), 'empty');
            }],
            'rules.line.truncates-by-characters' => ['Clean line: cut at N characters, never inside a multibyte character', static function (MitalteliRemindersTestContext $t) use ($R): void {
                $out = $R::cleanLine(str_repeat("\u{F1}", 300), 100);
                $t->same(100, mb_strlen($out));
                $t->same(1, preg_match('//u', $out), 'valid UTF-8');
                $t->same('', $R::cleanLine('abc', 0), 'max 0');
                $t->same('', $R::cleanLine('abc', -3), 'negative max');
                $t->same('abc', $R::cleanLine('abc', 3), 'exact length');
            }],
            'rules.line.invalid-utf8' => ['Clean line: invalid UTF-8 gives an empty string (never a broken header)', static function (MitalteliRemindersTestContext $t) use ($R): void {
                $t->same('', $R::cleanLine("\xff\xfe", 10));
                $t->same('', $R::cleanLog("\xff"));
            }],
            'rules.log.single-line' => ['Cron log: a forged second log line becomes one line; at most 200 characters', static function (MitalteliRemindersTestContext $t) use ($R): void {
                $t->same('ok 2026-01-01 ERR forged', $R::cleanLog("ok\n2026-01-01 ERR forged"));
                $t->same(200, mb_strlen($R::cleanLog(str_repeat('x', 500))));
                $t->same(200, mb_strlen($R::cleanLog(str_repeat("\u{F1}", 500))), 'counted in characters');
            }],
            'rules.recipients.parse' => ['Test recipients: commas, semicolons, spaces and new lines separate; duplicates dropped; invalid reported', static function (MitalteliRemindersTestContext $t) use ($R): void {
                $r = $R::parseRecipients("a@b.org, c@d.org;a@b.org\ne@f bad  x@y.example");
                $t->same(['a@b.org', 'c@d.org', 'x@y.example'], $r['valid']);
                $t->same(['e@f', 'bad'], $r['invalid']);
                $t->false($r['too_many']);
                $empty = $R::parseRecipients('');
                $t->same([], $empty['valid']);
                $t->same([], $empty['invalid']);
                $t->same([], $R::parseRecipients(" \n ,;; ")['valid'], 'separators only');
            }],
            'rules.recipients.limit' => ['Test recipients: 100 addresses are fine, 101 are too many', static function (MitalteliRemindersTestContext $t) use ($R): void {
                $make = static function (int $n): string {
                    $list = [];

                    for ($i = 1; $i <= $n; $i++) {
                        $list[] = 'user' . $i . '@example.org';
                    }

                    return implode(',', $list);
                };
                $t->false($R::parseRecipients($make(100))['too_many'], '100');
                $t->true($R::parseRecipients($make(101))['too_many'], '101');
                $t->false($R::parseRecipients($make(100) . ',' . $make(100))['too_many'], 'the same 100 twice are still 100');
            }],
            'rules.class.anonymous-path' => ['Theme class names: the file path of an anonymous class is ignored', static function (MitalteliRemindersTestContext $t) use ($R): void {
                $t->same('Fisharebest\\Webtrees\\Module\\MinimalTheme', $R::classWithoutPath("Fisharebest\\Webtrees\\Module\\MinimalTheme@anonymous\0/srv/argon-site/modules_v4/x/module.php:32$0"));
                $t->same('Plain\\Name', $R::classWithoutPath('Plain\\Name'));
                $t->same('', $R::classWithoutPath('@anonymous'));
            }],
        ];
    }
}
