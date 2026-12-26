<?php

declare(strict_types=1);

namespace Mitalteli\Webtrees\Util\EventReminders;

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Services\CalendarService;
use Fisharebest\Webtrees\Tree;

require_once __DIR__ . '/../MitalteliRemindersRelationships.php';
require_once __DIR__ . '/../MitalteliRemindersRoutes.php';
require_once __DIR__ . '/../MitalteliRemindersSender.php';
require_once __DIR__ . '/../MitalteliRemindersService.php';

/**
 * Self-tests of the settings, the cron endpoint, the URLs, the relationship search, the digest and
 * the views. Everything that writes is sandboxed; everything else reads real data and skips when
 * the site has none. Must stay PHP 7.4 code.
 */
final class MitalteliRemindersTestsDomain
{
    private const TOKEN = 'ZZTselftestZZTselftestZZTselftest0123456789';

    private static function relationships(): MitalteliRemindersRelationships
    {
        return new MitalteliRemindersRelationships(MitalteliRemindersCompat::relationshipService());
    }

    private static function service(MitalteliRemindersTestContext $t): MitalteliRemindersService
    {
        return new MitalteliRemindersService(
            MitalteliRemindersCompat::service(CalendarService::class),
            MitalteliRemindersCompat::relationshipService(),
            $t->module->name(),
            static function (Tree $tree): string {
                return 'https://example.org/manage';
            }
        );
    }

    /** A cron request with the self-test token configured; returns [status, body]. */
    private static function cron(MitalteliRemindersTestContext $t, array $body, string $configured = self::TOKEN): array
    {
        return $t->sandbox(static function () use ($t, $body, $configured): array {
            return $t->withPreference('cron_token', $configured, static function () use ($t, $body): array {
                $response = $t->module->postCronAction($t->request('POST', [], $body));

                return [$response->getStatusCode(), (string) $response->getBody()];
            });
        });
    }

    /** A viewer whose own sidebar mode is $mode (the Sender class is a minimal UserInterface). */
    private static function viewer(string $mode): MitalteliRemindersSender
    {
        return new class ($mode) extends MitalteliRemindersSender {
            /** @var string */
            private $mode;

            public function __construct(string $mode)
            {
                parent::__construct('viewer@example.org', 'Viewer');
                $this->mode = $mode;
            }

            public function getPreference(string $setting_name, string $default = ''): string
            {
                return $setting_name === 'reminders_sidebar_mode' ? $this->mode : $default;
            }
        };
    }

    /**
     * @return array<string,array{0:string,1:callable}>
     */
    public static function cases(): array
    {
        return array_merge(self::settingsCases(), self::cronCases(), self::routeCases(), self::relationshipCases(), self::serviceCases(), self::viewCases());
    }

    /** @return array<string,array{0:string,1:callable}> */
    private static function settingsCases(): array
    {
        return [
            'settings.sidebar.modes' => ['Sidebar: the four display modes, in order', static function (MitalteliRemindersTestContext $t): void {
                $t->same(['full', 'compact', 'collapsed', 'hidden'], $t->module->sidebarModes());
            }],
            'settings.sidebar.stored-value' => ['Sidebar: an unknown, empty, differently-cased or padded stored mode falls back to "full"', static function (MitalteliRemindersTestContext $t): void {
                $t->sandbox(static function () use ($t): void {
                    foreach (['full', 'compact', 'collapsed', 'hidden'] as $mode) {
                        $t->same($mode, $t->withPreference('sidebar_mode', $mode, static function () use ($t): string {
                            return $t->module->sidebarMode();
                        }), 'valid ' . $mode);
                    }

                    foreach (['zzz', '', 'FULL', 'compact ', "compact\n", '0', 'null'] as $bad) {
                        $t->same('full', $t->withPreference('sidebar_mode', $bad, static function () use ($t): string {
                            return $t->module->sidebarMode();
                        }), 'invalid ' . $t::show($bad));
                    }
                });
            }],
            'settings.sidebar.user-choice' => ['Sidebar: a member\'s own mode wins only when the administrator allows it and the value is valid', static function (MitalteliRemindersTestContext $t): void {
                $t->sandbox(static function () use ($t): void {
                    $t->withPreference('sidebar_mode', 'compact', static function () use ($t): void {
                        $t->withPreference('sidebar_user_choice', '1', static function () use ($t): void {
                            $t->same('collapsed', $t->module->sidebarModeFor(self::viewer('collapsed')), 'valid own choice');
                            $t->same('compact', $t->module->sidebarModeFor(self::viewer('bogus')), 'invalid own choice');
                            $t->same('compact', $t->module->sidebarModeFor(self::viewer('')), 'no own choice');
                            $t->same('compact', $t->module->sidebarModeFor(self::viewer('HIDDEN')), 'wrong case');
                        });
                        $t->withPreference('sidebar_user_choice', '0', static function () use ($t): void {
                            $t->same('compact', $t->module->sidebarModeFor(self::viewer('collapsed')), 'choice disabled');
                            $t->false($t->module->userMayChooseSidebarMode());
                        });
                        $t->withPreference('sidebar_user_choice', 'yes', static function () use ($t): void {
                            $t->false($t->module->userMayChooseSidebarMode(), 'only "1" enables it');
                        });
                    });
                });
            }],
            'settings.cron-url' => ['Settings: the cron endpoint URL names the Cron action', static function (MitalteliRemindersTestContext $t): void {
                $url = $t->call($t->module, 'reminderCronUrl');
                $t->true($url !== '', 'not empty');
                $t->contains('Cron', $url);
            }],
        ];
    }

    /** @return array<string,array{0:string,1:callable}> */
    private static function cronCases(): array
    {
        return [
            'cron.token.not-configured' => ['Cron: with no token configured every request is refused, even one with an empty token', static function (MitalteliRemindersTestContext $t): void {
                $t->same([403, 'Forbidden'], self::cron($t, ['token' => '', 'action' => 'list'], ''), 'empty = empty');
                $t->same(403, self::cron($t, ['action' => 'list'], '')[0], 'no token field');
            }],
            'cron.token.wrong' => ['Cron: a wrong, empty, partial, padded or non-string token is refused', static function (MitalteliRemindersTestContext $t): void {
                foreach (['wrong', '', substr(self::TOKEN, 0, -1), self::TOKEN . ' ', ' ' . self::TOKEN, strtoupper(self::TOKEN), self::TOKEN . "\n", ['array']] as $supplied) {
                    $t->same(403, self::cron($t, ['token' => $supplied, 'action' => 'list'])[0], 'token ' . $t::show($supplied));
                }
            }],
            'cron.action.unknown' => ['Cron: an unknown, empty or non-string action is a bad request', static function (MitalteliRemindersTestContext $t): void {
                foreach (['bogus', '', 'RUN', 'run ', ['run']] as $action) {
                    $t->same(400, self::cron($t, ['token' => self::TOKEN, 'action' => $action, 'xref' => 'I1'])[0], 'action ' . $t::show($action));
                }
            }],
            'cron.xref.invalid' => ['Cron: an invalid XREF (newline, too long, spaces, SQL, empty, array) is a bad request', static function (MitalteliRemindersTestContext $t): void {
                foreach (["I1\n", str_repeat('A', 21), 'I 1', "I1';--", '', ['I1'], "I1\0"] as $xref) {
                    $t->same(400, self::cron($t, ['token' => self::TOKEN, 'action' => 'preview', 'xref' => $xref])[0], 'xref ' . $t::show($xref));
                }
            }],
            'cron.preview.unknown-subscriber' => ['Cron: previewing someone who is not subscribed answers "not subscribed" and sends nothing', static function (MitalteliRemindersTestContext $t): void {
                [$status, $body] = self::cron($t, ['token' => self::TOKEN, 'action' => 'preview', 'xref' => 'ZZTNOPE']);
                $t->same(200, $status);
                $t->contains('not subscribed', $body);
                $t->same(1, preg_match('/\AERR /', $body), 'starts with ERR');
            }],
            'cron.list' => ['Cron: the subscriber list is one valid XREF per line', static function (MitalteliRemindersTestContext $t): void {
                [$status, $body] = self::cron($t, ['token' => self::TOKEN, 'action' => 'list']);
                $t->true(in_array($status, [200, 204], true), 'status ' . $status);

                foreach (array_filter(explode("\n", $body), static function (string $line): bool {
                    return $line !== '';
                }) as $line) {
                    $t->true(MitalteliRemindersRules::isXref($line), 'line ' . $t::show($line));
                }
            }],
            'cron.get-token' => ['Cron: GET hands out a CSRF token as plain text, never cached', static function (MitalteliRemindersTestContext $t): void {
                $response = $t->module->getCronAction($t->request());
                $t->same(200, $response->getStatusCode());
                $t->true(strlen((string) $response->getBody()) >= 10, 'token length');
                $t->contains('no-store', $response->getHeaderLine('cache-control'));
                $t->contains('text/plain', $response->getHeaderLine('content-type'));
            }],
            'cron.log-line' => ['Cron: an error message cannot forge a second log line or exceed 200 characters', static function (MitalteliRemindersTestContext $t): void {
                $t->same('boom ERR   I1 - forged', $t->call($t->module, 'cronClean', ["boom\nERR   I1 - forged"]));
                $t->same(200, mb_strlen($t->call($t->module, 'cronClean', [str_repeat('x', 1000)])));
            }],
            'cron.field' => ['Cron: a missing, array or object field reads as an empty string', static function (MitalteliRemindersTestContext $t): void {
                $body = ['a' => 'x', 'b' => ['y'], 'c' => null, 'd' => 5];
                $t->same('x', $t->call($t->module, 'cronField', [$body, 'a']));

                foreach (['b', 'c', 'd', 'missing'] as $name) {
                    $t->same('', $t->call($t->module, 'cronField', [$body, $name]), $name);
                }
            }],
        ];
    }

    /** @return array<string,array{0:string,1:callable}> */
    private static function routeCases(): array
    {
        $R = MitalteliRemindersRoutes::class;

        return [
            'routes.module-action' => ['URLs: a module action URL names the module and the action', static function (MitalteliRemindersTestContext $t) use ($R): void {
                $url = $R::moduleAction($t->module->name(), 'Edit', ['tree' => 'my-tree']);
                $t->contains('Edit', $url);
                $t->contains($t->module->name(), $url);
            }],
            'routes.special-characters' => ['URLs: spaces, "&", "=", "/" and quotes in a parameter are encoded, never raw', static function (MitalteliRemindersTestContext $t) use ($R): void {
                $url = $R::moduleAction($t->module->name(), 'Edit', ['tree' => 'a b&c=d/e"f<g>']);
                $t->notContains(' ', $url, 'space');
                $t->notContains('"', $url, 'quote');
                $t->notContains('<', $url, 'angle bracket');
                $t->notContains('&c=d', $url, 'a raw "&c=d" would add a parameter');
            }],
            'routes.hand-built' => ['URLs: the hand-built fallback fills {placeholders}, encodes them and keeps extra parameters', static function (MitalteliRemindersTestContext $t) use ($R): void {
                $url = $R::url(['No\\Such\\Route\\Name'], ['y' => 'a/b', 'x' => '1'], '/fallback/{y}/z');
                $t->contains('index.php?', $url);
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                $t->same('/fallback/a%2Fb/z', $query['route'] ?? null, 'route');
                $t->same('1', $query['x'] ?? null, 'extra parameter');
                $t->true(!isset($query['y']), 'a placeholder parameter is not repeated');
            }],
            'routes.hand-built.edge-cases' => ['URLs: a missing placeholder value is dropped; a parameter called "route" cannot replace the route', static function (MitalteliRemindersTestContext $t) use ($R): void {
                parse_str((string) parse_url($R::url(['No\\Such\\Route\\Name'], [], '/a/{missing}/b'), PHP_URL_QUERY), $missing);
                $t->same('/a//b', $missing['route'] ?? null, 'missing placeholder');
                parse_str((string) parse_url($R::url(['No\\Such\\Route\\Name'], ['route' => '/evil'], '/safe'), PHP_URL_QUERY), $override);
                $t->same('/safe', $override['route'] ?? null, 'route override');
            }],
            'routes.admin-links' => ['URLs: control panel, modules page and login links are not empty', static function (MitalteliRemindersTestContext $t) use ($R): void {
                foreach ([$R::controlPanel(), $R::modulesAll(), $R::login(['url' => 'https://example.org/'])] as $url) {
                    $t->true($url !== '' && $url !== '#', 'link ' . $t::show($url));
                }
            }],
        ];
    }

    /** @return array<string,array{0:string,1:callable}> */
    private static function relationshipCases(): array
    {
        return [
            'rel.distances.negative-and-zero' => ['Relatives: limit -1 reaches only the person; limit 0 reaches the person and spouses (all at distance 0)', static function (MitalteliRemindersTestContext $t): void {
                $person = $t->requirePerson();
                $t->same([$person->xref() => 0], self::relationships()->distancesFrom($person, -1), 'limit -1');
                $zero = self::relationships()->distancesFrom($person, 0);
                $t->same(0, $zero[$person->xref()] ?? null, 'self');
                $t->same([0], array_values(array_unique($zero)), 'all at distance 0');
            }],
            'rel.distances.bounded-and-nested' => ['Relatives: no distance exceeds the limit; a smaller limit gives the same distances as a larger one', static function (MitalteliRemindersTestContext $t): void {
                $person = $t->requirePerson();
                $two    = self::relationships()->distancesFrom($person, 2);
                $five   = self::relationships()->distancesFrom($person, 5);

                foreach ($two as $xref => $distance) {
                    $t->true(MitalteliRemindersRules::isXref((string) $xref), 'key ' . $xref);
                    $t->true(is_int($distance) && $distance >= 0 && $distance <= 2, $xref . ' at ' . $distance);
                    $t->same($distance, $five[$xref] ?? null, 'distance of ' . $xref . ' with a larger limit');
                }

                $t->true(count($five) >= count($two), 'a larger limit reaches at least as many people');
            }],
            'rel.distances.deterministic' => ['Relatives: asking twice gives the same answer', static function (MitalteliRemindersTestContext $t): void {
                $person = $t->requirePerson();
                $t->same(self::relationships()->distancesFrom($person, 4), self::relationships()->distancesFrom($person, 4));
            }],
            'rel.distances.symmetric' => ['Relatives: if B is a close relative of A, then A is one of B (checked on up to 5 people)', static function (MitalteliRemindersTestContext $t): void {
                $person = $t->requirePerson();
                $near   = array_keys(array_filter(self::relationships()->distancesFrom($person, 1), static function (int $d): bool {
                    return $d === 1;
                }));

                if ($near === []) {
                    $t->skip('this person has no relatives at distance 1');
                }

                foreach (array_slice($near, 0, 5) as $xref) {
                    $other = \Fisharebest\Webtrees\Registry::individualFactory()->make((string) $xref, $person->tree());

                    if ($other === null) {
                        continue;
                    }

                    $back = self::relationships()->distancesFrom($other, 1);
                    $t->true(isset($back[$person->xref()]) && $back[$person->xref()] <= 1, $xref . ' does not reach ' . $person->xref() . ' back');
                }
            }],
            'rel.label.self' => ['Relationship label: a person compared with themselves is "You"', static function (MitalteliRemindersTestContext $t): void {
                $person = $t->requirePerson();
                $t->same('You', self::relationships()->label($person, $person));
                $t->same(['label' => 'You', 'ancestors' => null], self::relationships()->resolveForCard($person, $person));
            }],
            'rel.label.no-markup' => ['Relationship labels: plain one-line text (no tags, no line breaks) for up to 8 relatives', static function (MitalteliRemindersTestContext $t): void {
                $person = $t->requirePerson();
                $others = array_slice(array_keys(self::relationships()->distancesFrom($person, 3)), 0, 9);
                $checked = 0;

                foreach ($others as $xref) {
                    if ($xref === $person->xref()) {
                        continue;
                    }

                    $other = \Fisharebest\Webtrees\Registry::individualFactory()->make((string) $xref, $person->tree());

                    if ($other === null) {
                        continue;
                    }

                    $label = self::relationships()->label($person, $other);
                    $t->same($label, strip_tags($label), 'tags in the label of ' . $xref);
                    $t->same(1, preg_match('/\A[^\r\n]{0,200}\z/u', $label), 'line breaks or length in the label of ' . $xref);
                    $checked++;
                }

                if ($checked === 0) {
                    $t->skip('this person has no relatives to compare with');
                }
            }],
            'rel.card.shape' => ['Relationship card: exactly "label" (string) and "ancestors" (null or bool)', static function (MitalteliRemindersTestContext $t): void {
                $person = $t->requirePerson();

                foreach (array_slice(array_keys(self::relationships()->distancesFrom($person, 3)), 0, 6) as $xref) {
                    $other = \Fisharebest\Webtrees\Registry::individualFactory()->make((string) $xref, $person->tree());

                    if ($other === null) {
                        continue;
                    }

                    $card = self::relationships()->resolveForCard($person, $other);
                    $t->same(['label', 'ancestors'], array_keys($card), 'keys for ' . $xref);
                    $t->true(is_string($card['label']) && ($card['ancestors'] === null || is_bool($card['ancestors'])), 'types for ' . $xref);
                }
            }],
            'rel.performance' => ['Relatives: the full walk (limit 100) over the whole family finishes within 30 seconds', static function (MitalteliRemindersTestContext $t): void {
                $person = $t->requirePerson();
                $start  = microtime(true);
                $all    = self::relationships()->distancesFrom($person, 100);
                $ms     = (int) round((microtime(true) - $start) * 1000);
                $t->true($ms < 30000, count($all) . ' people took ' . $ms . ' ms');
                throw new MitalteliRemindersTestNote(count($all) . ' people reached in ' . $ms . ' ms');
            }],
        ];
    }

    /** @return array<string,array{0:string,1:callable}> */
    private static function serviceCases(): array
    {
        return [
            'service.unknown-subscriber' => ['Digest: an XREF that is not in the tree gives an empty digest and no events', static function (MitalteliRemindersTestContext $t): void {
                $tree = $t->requireTree();
                $t->same('', self::service($t)->digestHtml($tree, 'ZZTNOPE', 3, 0));
                $t->same([], self::service($t)->upcomingEvents($tree, 'ZZTNOPE', 0, false, false, 31));
            }],
            'service.digest.days-range' => ['Digest: days ahead of -1, 0, 7, 8 and a huge number never fail, and a huge number is capped (fast)', static function (MitalteliRemindersTestContext $t): void {
                $person = $t->requirePerson();

                foreach ([-1, 0, 7, 8] as $days) {
                    $t->true(is_string(self::service($t)->digestHtml($person->tree(), $person->xref(), $days, 0)), 'days ' . $days);
                }

                $start = microtime(true);
                $t->true(is_string(self::service($t)->digestHtml($person->tree(), $person->xref(), PHP_INT_MAX, PHP_INT_MIN)), 'huge values');
                $t->true(microtime(true) - $start < 20, 'a huge days value must be clamped to a week, not looped over');
            }],
            'service.upcoming.horizon' => ['Upcoming events: horizons of 0, -5, 1, 366 and 100000 days give day-ordered rows within 0-366 days', static function (MitalteliRemindersTestContext $t): void {
                $person = $t->requirePerson();

                // One instance for all horizons, so its caches are reused as in a real request
                $service = self::service($t);

                foreach ([0, -5, 1, 366, 100000] as $horizon) {
                    $rows = $service->upcomingEvents($person->tree(), $person->xref(), 0, false, true, $horizon);
                    $last = -1;

                    foreach ($rows as $row) {
                        $t->true($row['days'] >= 0 && $row['days'] <= 366, 'horizon ' . $horizon . ': day ' . $row['days']);
                        $t->true($row['days'] >= $last, 'horizon ' . $horizon . ': not in day order');
                        $last = $row['days'];
                    }
                }
            }],
            'service.upcoming.row-shape' => ['Upcoming events: every row carries the fields the settings page reads, with the right types', static function (MitalteliRemindersTestContext $t): void {
                $person = $t->requirePerson();
                $rows   = self::service($t)->upcomingEvents($person->tree(), $person->xref(), 0, true, true, 366);

                if ($rows === []) {
                    $t->skip('no birthday or wedding anniversary in the next year');
                }

                $keys = ['type', 'xref', 'name', 'relationship', 'distance', 'followed', 'deceased', 'days', 'date_label', 'original_date', 'age', 'url'];

                foreach (array_slice($rows, 0, 20) as $row) {
                    $t->same($keys, array_keys($row), 'keys');
                    $t->true(in_array($row['type'], [MitalteliRemindersService::TYPE_BIRTHDAY, MitalteliRemindersService::TYPE_MARRIAGE], true), 'type');
                    $t->true(MitalteliRemindersRules::isXref((string) $row['xref']), 'xref');
                    $t->true(is_int($row['days']) && is_int($row['distance']) && is_bool($row['followed']) && is_bool($row['deceased']), 'int/bool fields');
                    $t->true($row['age'] === null || (is_int($row['age']) && $row['age'] > 0), 'age');
                    $t->same($row['name'], strip_tags($row['name']), 'tags in the name');
                }
            }],
            'service.display-name' => ['Display name: plain text (no markup) and not empty', static function (MitalteliRemindersTestContext $t): void {
                $name = MitalteliRemindersService::displayName($t->requirePerson());
                $t->true($name !== '', 'not empty');
                $t->same($name, strip_tags($name), 'no tags');
            }],
            'service.section-title' => ['Digest headings: "Today", "Tomorrow", then the weekday and date', static function (MitalteliRemindersTestContext $t): void {
                $service = self::service($t);
                $t->same(I18N::translate('Today'), $t->call($service, 'sectionTitle', [0]));
                $t->same(I18N::translate('Tomorrow'), $t->call($service, 'sectionTitle', [1]));
                $t->true(strlen((string) $t->call($service, 'sectionTitle', [5])) > 4, 'day 5');
                $t->true(strlen((string) $t->call($service, 'sectionTitle', [-1])) > 4, 'day -1');
            }],
        ];
    }

    /** @return array<string,array{0:string,1:callable}> */
    private static function viewCases(): array
    {
        return [
            'views.files' => ['Views: every template the code renders exists', static function (MitalteliRemindersTestContext $t): void {
                foreach (['admin-config', 'edit', 'email-digest', 'sidebar', 'sidebar-compact'] as $view) {
                    $t->true(is_file(dirname(__DIR__, 2) . '/resources/views/' . $view . '.phtml'), $view . '.phtml');
                }
            }],
            'views.sidebar.modes' => ['Sidebar panel: renders without notices in the full, compact and collapsed modes; "hidden" hides it', static function (MitalteliRemindersTestContext $t): void {
                $person = $t->requirePerson();

                if (!Auth::check() || $person->tree()->getUserPreference(Auth::user(), \Fisharebest\Webtrees\Contracts\UserInterface::PREF_TREE_ACCOUNT_XREF) === '') {
                    $t->skip('the signed-in user has no individual record in the tree');
                }

                $t->sandbox(static function () use ($t, $person): void {
                    foreach (['full', 'compact', 'collapsed'] as $mode) {
                        $html = $t->withPreference('sidebar_mode', $mode, static function () use ($t, $person): string {
                            return $t->module->getSidebarContent($person);
                        });
                        $t->true(strlen($html) > 50, $mode . ': ' . strlen($html) . ' characters');
                        $t->same(0, preg_match('/(?:Notice|Warning|Fatal error|Undefined (?:variable|index|array key)|Stack trace)/', $html), $mode . ': PHP message in the output');
                    }

                    $t->withPreference('sidebar_user_choice', '0', static function () use ($t, $person): void {
                        $t->withPreference('sidebar_mode', 'hidden', static function () use ($t, $person): void {
                            $t->false($t->module->hasSidebarContent($person), 'hidden');
                        });
                    });
                });
            }],
            'views.email.escaping' => ['E-mail digest: a name with HTML and a manage link with a quote are escaped', static function (MitalteliRemindersTestContext $t): void {
                $person = $t->requirePerson();
                $tree   = $person->tree();
                $jd     = MitalteliRemindersCompat::now()->julianDay();
                $fact   = null;

                foreach (MitalteliRemindersCompat::service(CalendarService::class)->getEventsList($jd, $jd + 366, 'BIRT', false, 'anniv', $tree) as $candidate) {
                    $fact = $candidate;
                    break;
                }

                if (!$fact instanceof Fact) {
                    $t->skip('no birthday in the next year to build the sample digest from');
                }

                $html = view($t->module->name() . '::email-digest', [
                    'tree'              => $tree,
                    'sections'          => [['title' => '<b>Today</b>', 'is_today' => false, 'events' => [[
                        'type' => 'BIRT', 'name' => '<img src=x onerror=alert(1)>', 'record' => $fact->record(), 'fact' => $fact, 'distance' => 1, 'relationship' => '', 'followed' => true, 'deceased' => true,
                    ]]]],
                    'days_ahead'        => 3,
                    'max_distance'      => 0,
                    'include_deceased'  => true,
                    'include_marriages' => true,
                    'user_emails'       => [],
                    'manage_url'        => 'https://example.org/"><script>alert(1)</script>',
                ]);
                $t->contains('&lt;img src=x onerror=alert(1)&gt;', $html, 'name escaped');
                $t->notContains('<img src=x', $html, 'raw image tag');
                $t->contains('&lt;b&gt;Today&lt;/b&gt;', $html, 'heading escaped');
                $t->notContains('<script>alert(1)', $html, 'script in the manage link');
            }],
            'views.email.no-events' => ['E-mail digest: a digest with no sections still renders its settings footer', static function (MitalteliRemindersTestContext $t): void {
                $tree = $t->requireTree();
                $html = view($t->module->name() . '::email-digest', [
                    'tree' => $tree, 'sections' => [], 'days_ahead' => 0, 'max_distance' => 0, 'include_deceased' => false,
                    'include_marriages' => false, 'user_emails' => [], 'manage_url' => 'https://example.org/',
                ]);
                $t->contains(I18N::translate('Your current settings'), $html);
                $t->same(0, preg_match('/(?:Notice|Warning|Fatal error|Undefined (?:variable|index|array key))/', $html), 'PHP message');
            }],
        ];
    }
}

/** Thrown by a test that passes but has something to report (shown as the message of a pass). */
final class MitalteliRemindersTestNote extends \RuntimeException
{
}
