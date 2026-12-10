<?php

declare(strict_types=1);

namespace Mitalteli\Webtrees\Util\EventReminders;

use Psr\Http\Message\ServerRequestInterface;
use Throwable;

require_once __DIR__ . '/MitalteliRemindersCompat.php';

/**
 * URLs of webtrees' own pages (control panel, module list, login, module
 * actions), resilient to webtrees renaming or moving its route handlers.
 *
 * webtrees names a route after the class that handles it, and those classes
 * have been renamed/moved between versions (e.g. RequestHandlers\ControlPanel
 * became Controllers\ControlPanel, ModulesAllPage became ModulesAll, LoginPage
 * became Login). Instead of hard-coding one class, callers pass every known
 * name (newest first): classes that do not exist are skipped, names the router
 * rejects are skipped, and if none works a hand-built URL is returned, so a
 * future rename can never break a page — at worst the link is built by hand.
 */
final class MitalteliRemindersRoutes
{
    private const NS_HANDLERS    = 'Fisharebest\\Webtrees\\Http\\RequestHandlers\\';
    private const NS_CONTROLLERS = 'Fisharebest\\Webtrees\\Http\\Controllers\\';

    /** @var array<string,string> first route name that worked, per candidate list */
    private static $working = [];

    public static function moduleAction(string $module, string $action, array $parameters = []): string
    {
        return self::url(
            [self::NS_CONTROLLERS . 'ModuleAction', self::NS_HANDLERS . 'ModuleAction', 'module'],
            ['module' => $module, 'action' => $action] + $parameters,
            '/module/{module}/{action}{/tree}'
        );
    }

    public static function controlPanel(): string
    {
        return self::url(
            [self::NS_CONTROLLERS . 'ControlPanel', self::NS_HANDLERS . 'ControlPanel', 'control-panel'],
            [],
            '/admin'
        );
    }

    public static function modulesAll(): string
    {
        return self::url(
            [self::NS_CONTROLLERS . 'ModulesAll', self::NS_HANDLERS . 'ModulesAllPage', 'modules'],
            [],
            '/admin/modules'
        );
    }

    /** @param array<string,string> $parameters tree, url */
    public static function login(array $parameters = []): string
    {
        return self::url(
            [self::NS_CONTROLLERS . 'Login', self::NS_HANDLERS . 'LoginPage', 'login'],
            $parameters,
            '/login{/tree}'
        );
    }

    /**
     * @param list<string>          $names         route names, preferred first
     * @param array<string,mixed>   $parameters
     * @param string                $fallback_path path template used when no name works
     */
    public static function url(array $names, array $parameters, string $fallback_path): string
    {
        $key        = implode('|', $names);
        $candidates = isset(self::$working[$key]) ? [self::$working[$key]] : $names;

        foreach ($candidates as $name) {
            // A class-like name that does not exist in this webtrees: skip it.
            if (MitalteliRemindersCompat::contains($name, '\\') && !class_exists($name)) {
                continue;
            }

            try {
                $url = route($name, $parameters);

                self::$working[$key] = $name;

                return $url;
            } catch (Throwable $e) {
                // "Route ... not found": try the next name.
            }
        }

        return self::handBuilt($fallback_path, $parameters);
    }

    /** Last resort: the "ugly URL" form, which works whatever the rewrite setting. */
    private static function handBuilt(string $template, array $parameters): string
    {
        try {
            $request  = MitalteliRemindersCompat::service(ServerRequestInterface::class);
            $base_url = MitalteliRemindersCompat::attribute($request, 'base_url');

            $path = preg_replace_callback(
                '/\{(\/?)(\w+)\}/',
                static function (array $m) use (&$parameters): string {
                    $value = $parameters[$m[2]] ?? null;
                    unset($parameters[$m[2]]);

                    return $value === null ? '' : $m[1] . rawurlencode((string) $value);
                },
                $template
            );

            return $base_url . '/index.php?' . http_build_query(['route' => $path] + $parameters);
        } catch (Throwable $e) {
            return '#';
        }
    }
}
