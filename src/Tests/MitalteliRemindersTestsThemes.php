<?php

declare(strict_types=1);

namespace Mitalteli\Webtrees\Util\EventReminders;

require_once __DIR__ . '/../MitalteliRemindersTheme.php';

/**
 * Self-tests of the theme detection and of the icon stylesheets. Must stay PHP 7.4 code.
 */
final class MitalteliRemindersTestsThemes
{
    private const NS    = 'Fisharebest\\Webtrees\\Module\\';
    private const ICONS = ['birthday', 'wedding', 'bell', 'bell-off', 'settings'];

    /** A theme module object without running its constructor, named like an installed theme. */
    private static function theme(MitalteliRemindersTestContext $t, string $class, string $name): object
    {
        if (!class_exists($class)) {
            $t->skip($class . ' does not exist in this webtrees version');
        }

        $theme = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $theme->setName($name);

        return $theme;
    }

    private static function css(MitalteliRemindersTestContext $t, string $style): string
    {
        $file = dirname(__DIR__, 2) . '/resources/css/icons-' . $style . '.css';

        if (!is_file($file)) {
            throw new MitalteliRemindersTestFailure('missing ' . $file);
        }

        return (string) file_get_contents($file);
    }

    /**
     * @return array<string,array{0:string,1:callable}>
     */
    public static function cases(): array
    {
        $T = MitalteliRemindersTheme::class;

        return [
            'themes.detect.core' => ['Detection: each core theme gets its own style', static function (MitalteliRemindersTestContext $t) use ($T): void {
                $expected = ['WebtreesTheme' => 'webtrees', 'CloudsTheme' => 'clouds', 'ColorsTheme' => 'colors', 'XeneaTheme' => 'xenea', 'FabTheme' => 'plain', 'MinimalTheme' => 'plain'];

                foreach ($expected as $class => $style) {
                    $t->same($style, $T::detect(self::theme($t, self::NS . $class, strtolower(substr($class, 0, -5)))), $class);
                }
            }],
            'themes.detect.third-party-by-name' => ['Detection: third-party themes are recognised by their module name, whatever the folder is called', static function (MitalteliRemindersTestContext $t) use ($T): void {
                $names = ['_myartjaub_ruraltheme_' => 'rural', '_rural_' => 'rural', '_primer_' => 'primer', '_webtrees-primer-theme-main_' => 'primer',
                    '_Argon-Light_' => 'argon', '_webtrees-argonlight_' => 'argon', '_webtrees-theme-farbwelten_' => 'farbwelten', '_farbwelten_' => 'farbwelten',
                    '_beginner_friendly_theme_' => 'easytree', '_EasyTree-webtrees-theme_' => 'easytree', '_k-theme-main_' => 'ktheme', '_k-theme_' => 'ktheme',
                    '_k_theme_' => 'ktheme', '_ktheme_' => 'ktheme'];

                foreach ($names as $name => $style) {
                    $t->same($style, $T::detect(self::theme($t, self::NS . 'MinimalTheme', $name)), $name);
                }
            }],
            'themes.detect.keyword-beats-class' => ['Detection: a keyword in the name wins over the core class the theme extends', static function (MitalteliRemindersTestContext $t) use ($T): void {
                $t->same('primer', $T::detect(self::theme($t, self::NS . 'MinimalTheme', '_primer_')), 'Minimal-based');
                $t->same('rural', $T::detect(self::theme($t, self::NS . 'WebtreesTheme', '_rural_')), 'Webtrees-based');
                $t->same('farbwelten', $T::detect(self::theme($t, self::NS . 'ColorsTheme', '_farbwelten_')), 'Colors-based');
            }],
            'themes.detect.derived-from-core' => ['Detection: a theme built on a core theme (jp-theme-colors on Colors) gets that style', static function (MitalteliRemindersTestContext $t) use ($T): void {
                $t->same('colors', $T::detect(self::theme($t, self::NS . 'ColorsTheme', '_jp-theme-colors_')));
                $t->same('clouds', $T::detect(self::theme($t, self::NS . 'CloudsTheme', '_my-clouds-variant_')));
                $t->same('webtrees', $T::detect(self::theme($t, self::NS . 'WebtreesTheme', '_whatever_')));
            }],
            'themes.detect.unknown' => ['Detection: no theme, or an unknown one, gives the safe "plain" style', static function (MitalteliRemindersTestContext $t) use ($T): void {
                $t->same('plain', $T::detect(null), 'null');
                $t->same('plain', $T::detect(self::theme($t, self::NS . 'MinimalTheme', '_some_other_theme_')), 'unknown');
                $t->same('plain', $T::detect(self::theme($t, self::NS . 'MinimalTheme', '')), 'empty name');
                $t->same('plain', $T::detect(new \stdClass()), 'not a theme at all');
            }],
            'themes.detect.svajana' => ['Detection: "Svajana" uses the svajana style', static function (MitalteliRemindersTestContext $t) use ($T): void {
                $t->same('svajana', $T::detect(self::theme($t, self::NS . 'MinimalTheme', '_svajana_')), 'Svajana');
            }],
            'themes.styles.consistent' => ['Styles: every detectable style has a stylesheet; no duplicates; the fallback is listed', static function (MitalteliRemindersTestContext $t) use ($T): void {
                $styles = $T::STYLES;
                $t->same(count($styles), count(array_unique($styles)), 'no duplicates');
                $t->true(in_array($T::FALLBACK, $styles, true), 'fallback is a style');

                foreach (['CORE', 'KEYWORDS'] as $constant) {
                    foreach ($t->constant($T, $constant) as $key => $style) {
                        $t->true(in_array($style, $styles, true), $constant . ' ' . $key . ' => ' . $style . ' is not in STYLES');
                    }
                }

                foreach ($styles as $style) {
                    self::css($t, $style);
                }
            }],
            'themes.css.selectors' => ['Stylesheets: each defines the in-page icons, and the menu icon unless the style has none', static function (MitalteliRemindersTestContext $t) use ($T): void {
                foreach ($T::STYLES as $style) {
                    $css = self::css($t, $style);
                    $t->contains('.mt-rem-i{', $css, $style . ': base rule');

                    foreach (self::ICONS as $icon) {
                        $t->contains('.mt-rem-i-' . $icon . '{', $css, $style . ': ' . $icon);
                    }

                    // These styles deliberately draw no icon in the menu
                    if (in_array($style, ['plain', 'easytree'], true)) {
                        $t->true(strpos($css, 'menu-reminders') === false, $style . ': unexpected menu icon');
                    } else {
                        $t->contains('menu-reminders', $css, $style . ': menu entry');
                    }
                }
            }],
            'themes.css.well-formed' => ['Stylesheets: braces balance, no NUL bytes, small, end with a newline', static function (MitalteliRemindersTestContext $t) use ($T): void {
                foreach ($T::STYLES as $style) {
                    $css = self::css($t, $style);
                    $t->same(substr_count($css, '{'), substr_count($css, '}'), $style . ': braces');
                    $t->same(0, substr_count($css, "\0"), $style . ': NUL');
                    $t->true(strlen($css) < 100000, $style . ': size ' . strlen($css));
                    $t->same("\n", substr($css, -1), $style . ': final newline');
                }
            }],
            'themes.css.no-network' => ['Stylesheets: only data: URIs are loaded (no request to another site)', static function (MitalteliRemindersTestContext $t) use ($T): void {
                foreach ($T::STYLES as $style) {
                    $css = self::css($t, $style);
                    preg_match_all('/url\(\s*(["\']?)(.*?)\1\s*\)/', $css, $matches);

                    foreach ($matches[2] as $url) {
                        $t->same('data:', substr($url, 0, 5), $style . ': ' . mb_substr($url, 0, 60));
                    }

                    $t->notContains('@import', $css, $style);
                }
            }],
            'themes.css.valid-svg' => ['Stylesheets: every embedded SVG is well-formed XML with a size', static function (MitalteliRemindersTestContext $t) use ($T): void {
                if (!class_exists('DOMDocument')) {
                    $t->skip('the DOM extension is not available');
                }

                $count = 0;

                foreach ($T::STYLES as $style) {
                    preg_match_all('/url\("data:image\/svg\+xml,([^"]+)"\)/', self::css($t, $style), $matches);

                    foreach ($matches[1] as $encoded) {
                        $svg = rawurldecode($encoded);
                        $dom = new \DOMDocument();
                        $previous = libxml_use_internal_errors(true);
                        $loaded   = $dom->loadXML($svg);
                        libxml_clear_errors();
                        libxml_use_internal_errors($previous);

                        $t->true($loaded, $style . ': not well-formed: ' . mb_substr($svg, 0, 80));
                        $root = $dom->documentElement;
                        $t->same('svg', $root->localName, $style . ': root element');
                        $t->true($root->hasAttribute('viewBox') || $root->hasAttribute('width'), $style . ': no size');
                        $count++;
                    }
                }

                $t->true($count >= 40, 'only ' . $count . ' embedded SVGs found');
            }],
            'themes.icon.fallback-text' => ['icon(): the fallback text is escaped; an empty one is allowed', static function (MitalteliRemindersTestContext $t) use ($T): void {
                $html = $T::icon('bell', '<b>"&');
                $t->contains('&lt;b&gt;&quot;&amp;', $html);
                $t->notContains('<b>', $html);
                $t->same('<span class="mt-rem-i mt-rem-i-bell" aria-hidden="true"></span>', $T::icon('bell', ''));
            }],
            'themes.icon.name-injection' => ['icon(): a name that is not lowercase letters and "-" cannot break out of the class attribute', static function (MitalteliRemindersTestContext $t) use ($T): void {
                foreach (['Bell', 'bell"><script>', "bell\n", 'bell x', '', 'bell1', '../x'] as $name) {
                    $html = $T::icon($name, 'x');
                    $t->contains('mt-rem-i-bell"', $html, 'name ' . $t::show($name));
                    $t->notContains('<script', $html, 'name ' . $t::show($name));
                }

                $t->contains('mt-rem-i-bell-off"', $T::icon('bell-off', 'x'), 'a valid name is kept');
            }],
            'themes.style.active' => ['Active theme: the style is one of the known ones and the stylesheet path matches it', static function (MitalteliRemindersTestContext $t) use ($T): void {
                $T::reset();
                $style = $T::style();
                $t->true(in_array($style, $T::STYLES, true), 'style ' . $style);
                $t->same('css/icons-' . $style . '.css', $T::stylesheet());
                $t->true(is_file(dirname(__DIR__, 2) . '/resources/' . $T::stylesheet()), 'file exists');
            }],
            'themes.head.content' => ['Page head: the module adds one stylesheet link for the active theme', static function (MitalteliRemindersTestContext $t) use ($T): void {
                if (!\Fisharebest\Webtrees\Auth::check()) {
                    $t->skip('no signed-in user');
                }

                $html = $t->module->headContent();
                $t->same(1, preg_match('/\A<link rel="stylesheet" href="[^"]+icons-' . preg_quote($T::style(), '/') . '\.css[^"]*">\z/', $html), $html);
            }],
        ];
    }
}
