<?php

declare(strict_types=1);

namespace Mitalteli\Webtrees\Util\EventReminders;

use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Site;

require_once __DIR__ . '/../MitalteliRemindersVersionCheck.php';

/**
 * Self-tests of the installation (PHP, extensions, files, folders) and of the translation files.
 * Must stay PHP 7.4 code.
 */
final class MitalteliRemindersTestsEnvironment
{
    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * Every English source string passed to I18N::translate() in the module.
     *
     * @return array<string,string> string => first file it appears in
     */
    private static function sourceStrings(): array
    {
        $found = [];
        $files = array_merge(glob(self::root() . '/src/*.php') ?: [], glob(self::root() . '/resources/views/*.phtml') ?: []);

        foreach ($files as $file) {
            preg_match_all('/I18N::translate\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', (string) file_get_contents($file), $matches);

            foreach ($matches[1] as $raw) {
                $found[str_replace(["\\'", '\\\\'], ["'", '\\'], $raw)] = basename($file);
            }
        }

        return $found;
    }

    /**
     * @return array<string,array<string,string>> language => catalogue
     */
    private static function catalogues(MitalteliRemindersTestContext $t): array
    {
        $out = [];

        foreach (glob(self::root() . '/resources/lang/*.php') ?: [] as $file) {
            $catalogue = include $file;
            $t->true(is_array($catalogue), basename($file) . ' does not return an array');
            $out[basename($file, '.php')] = $catalogue;
        }

        $t->true($out !== [], 'no translation files');

        return $out;
    }

    /** @return list<string> the printf placeholders of a string, sorted */
    private static function placeholders(string $text): array
    {
        preg_match_all('/%(?:\d+\$)?[sdfu]/', $text, $matches);
        $list = $matches[0];
        sort($list);

        return $list;
    }

    /**
     * @return array<string,array{0:string,1:callable}>
     */
    public static function cases(): array
    {
        return [
            'env.php-version' => ['PHP: at least the version the module is written for', static function (MitalteliRemindersTestContext $t): void {
                $t->true(version_compare(PHP_VERSION, MitalteliRemindersVersionCheck::MINIMUM_PHP_VERSION, '>='), 'PHP ' . PHP_VERSION . ' < ' . MitalteliRemindersVersionCheck::MINIMUM_PHP_VERSION);
                throw new MitalteliRemindersTestNote('PHP ' . PHP_VERSION);
            }],
            'env.webtrees-version' => ['webtrees: at least the oldest supported version', static function (MitalteliRemindersTestContext $t): void {
                $version = MitalteliRemindersVersionCheck::installedWebtreesVersion();
                $t->true(version_compare($version, MitalteliRemindersVersionCheck::MINIMUM_WEBTREES_VERSION, '>='), $version . ' < ' . MitalteliRemindersVersionCheck::MINIMUM_WEBTREES_VERSION);
                $t->true(MitalteliRemindersVersionCheck::isWebtreesVersionAcceptable(), 'the version gate agrees');
                throw new MitalteliRemindersTestNote('webtrees ' . $version . ', database layer: ' . (MitalteliRemindersDb::modern() ? 'fisharebest/database' : 'Illuminate') . ' (' . MitalteliRemindersDb::driverName() . ')');
            }],
            'env.php-functions' => ['PHP: the functions and extensions the module relies on are present', static function (MitalteliRemindersTestContext $t): void {
                foreach (['mb_strlen', 'mb_substr', 'preg_match', 'preg_split', 'json_encode', 'hash_equals', 'random_bytes', 'filter_var', 'gregoriantojd', 'strip_tags', 'htmlspecialchars', 'iterator_to_array'] as $function) {
                    $t->true(function_exists($function), $function . '() is missing');
                }

                $t->true(class_exists('DateTimeImmutable') && class_exists('SplDoublyLinkedList') && class_exists('ReflectionMethod'), 'SPL/Date/Reflection classes');
            }],
            'env.files' => ['Module files: code, views, translations, stylesheets, cron script and the module entry are all present and readable', static function (MitalteliRemindersTestContext $t): void {
                $required = ['module.php', 'bin/webtrees-reminders-cron.php', 'latest-version.txt', 'composer.json'];

                foreach (['Compat', 'Cron', 'Db', 'MigrationLog', 'Module', 'Relationships', 'Routes', 'Rules', 'Schema', 'Sender', 'Service', 'Settings', 'Subscriptions', 'Follows', 'Theme', 'Timestamp', 'VersionCheck'] as $name) {
                    $required[] = 'src/MitalteliReminders' . $name . '.php';
                }

                foreach (MitalteliRemindersTheme::STYLES as $style) {
                    $required[] = 'resources/css/icons-' . $style . '.css';
                }

                foreach ($required as $file) {
                    $t->true(is_file(self::root() . '/' . $file) && is_readable(self::root() . '/' . $file), $file . ' is missing or unreadable');
                }
            }],
            'env.timezone' => ['Time zone: the site and PHP time zones are valid identifiers', static function (MitalteliRemindersTestContext $t): void {
                $zones = timezone_identifiers_list();
                $t->true(in_array(date_default_timezone_get(), $zones, true), 'PHP time zone ' . date_default_timezone_get());
                $site = Site::getPreference('TIMEZONE');
                $t->true($site === '' || in_array($site, $zones, true), 'site time zone ' . $site);
            }],
            'env.data-folder-writable' => ['Data folder: a file can be written and deleted (migration backups need it)', static function (MitalteliRemindersTestContext $t): void {
                $data = Registry::filesystem()->data();
                $path = 'mitalteli-selftest-' . bin2hex(random_bytes(6)) . '.tmp';
                $data->write($path, 'self-test');

                try {
                    $exists = method_exists($data, 'fileExists') ? $data->fileExists($path) : $data->has($path);
                    $t->true($exists, 'the file was written');
                    $t->same('self-test', $data->read($path), 'content');
                } finally {
                    $data->delete($path);
                }

                $exists = method_exists($data, 'fileExists') ? $data->fileExists($path) : $data->has($path);
                $t->false($exists, 'the file was deleted');
            }],
            'env.cron-token' => ['Cron: a valid token is configured (information only)', static function (MitalteliRemindersTestContext $t): void {
                $token = $t->module->getPreference('cron_token', '');

                if ($token === '') {
                    $t->skip('no cron token is set yet (it is generated when the preferences are saved)');
                }

                $t->true(MitalteliRemindersRules::isCronToken($token), 'the stored token does not have the expected form');
            }],
            'env.mail' => ['E-mail: the sender address is valid and webtrees can send mail (information only)', static function (MitalteliRemindersTestContext $t): void {
                $from = $t->module->getPreference('email_from', '');

                if ($from === '') {
                    $t->skip('no sender address is set yet');
                }

                $t->true(MitalteliRemindersRules::isEmail($from), 'sender address ' . $from);
                throw new MitalteliRemindersTestNote('webtrees mail transport: ' . (Site::getPreference('SMTP_ACTIVE') ?: 'not set'));
            }],
            'i18n.files.load' => ['Translations: every language file returns a list of text => text', static function (MitalteliRemindersTestContext $t): void {
                foreach (self::catalogues($t) as $language => $catalogue) {
                    foreach ($catalogue as $key => $value) {
                        $t->true(is_string($key) && is_string($value), $language . ': non-text entry ' . $t::show($key));
                    }
                }
            }],
            'i18n.files.complete-values' => ['Translations: no empty translation, no script or event-handler markup', static function (MitalteliRemindersTestContext $t): void {
                foreach (self::catalogues($t) as $language => $catalogue) {
                    foreach ($catalogue as $key => $value) {
                        $t->true(trim($value) !== '', $language . ': empty translation of ' . mb_substr($key, 0, 50));
                        $t->same(0, preg_match('/<\s*script|\son[a-z]+\s*=|javascript:/i', $value), $language . ': markup in the translation of ' . mb_substr($key, 0, 50));
                    }
                }
            }],
            'i18n.files.placeholders' => ['Translations: each one has the same %s/%d placeholders as the English text (a mismatch breaks the page)', static function (MitalteliRemindersTestContext $t): void {
                foreach (self::catalogues($t) as $language => $catalogue) {
                    foreach ($catalogue as $key => $value) {
                        $t->same(self::placeholders($key), self::placeholders($value), $language . ': ' . mb_substr($key, 0, 60));
                    }
                }
            }],
            'i18n.source-strings' => ['Translations: the module source passes at least 100 translatable strings, every one non-empty', static function (MitalteliRemindersTestContext $t): void {
                $strings = self::sourceStrings();
                $t->true(count($strings) >= 100, count($strings) . ' strings found');

                foreach (array_keys($strings) as $string) {
                    $t->true(trim($string) !== '', 'an empty string in ' . $strings[$string]);
                }
            }],
            'i18n.coverage' => ['Translations: how many source strings each language lacks (information only; missing ones show in English)', static function (MitalteliRemindersTestContext $t): void {
                $strings = array_keys(self::sourceStrings());
                $report  = [];

                foreach (self::catalogues($t) as $language => $catalogue) {
                    $report[] = $language . ' ' . count(array_diff($strings, array_keys($catalogue))) . ' missing';
                }

                throw new MitalteliRemindersTestNote(implode(', ', $report));
            }],
        ];
    }
}
