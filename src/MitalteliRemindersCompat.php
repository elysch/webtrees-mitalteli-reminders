<?php

declare(strict_types=1);

namespace Mitalteli\Webtrees\Util\EventReminders;

use Carbon\Carbon;
use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Date;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Site;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Validator;
use RuntimeException;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

require_once __DIR__ . '/MitalteliRemindersTimestamp.php';

/**
 * Everything that differs between webtrees 2.0, 2.1, 2.2 and 2.3 in the parts of
 * the core API this module touches, in one place.
 *
 * This file (like every file of the module except the two "Modern" ones) must
 * stay parseable by PHP 7.4, the oldest PHP the supported webtrees versions run
 * on (webtrees 2.0.x). No match, no named arguments, no constructor promotion,
 * no union types, no str_contains() and friends.
 *
 *   webtrees 2.0   Registry has only the record factories (no container(), no
 *                  timestampFactory()); services come from the app() helper;
 *                  Validator is a small class without attributes(); no
 *                  RelationshipService; Date::display() takes a "link" flag, not a Tree;
 *                  the database is Illuminate's Capsule manager (no webtrees DB class).
 *   webtrees 2.1   Registry::timestampFactory(), Validator::attributes(),
 *                  RelationshipService and Fisharebest\Webtrees\DB exist;
 *                  Registry::container() does not (app() does).
 *   webtrees 2.2   Registry::container().
 *   webtrees 2.3   Illuminate is replaced by fisharebest/database (see MitalteliRemindersDb).
 *
 * Nothing here is evaluated until it is called, so loading the file is harmless
 * on every generation.
 */
final class MitalteliRemindersCompat
{
    /** Does this webtrees have Registry::container() (2.2 and later)? */
    public static function hasContainer(): bool
    {
        return method_exists(Registry::class, 'container');
    }

    /** Does this webtrees have the Timestamp factory (2.1 and later)? */
    public static function hasTimestampFactory(): bool
    {
        return method_exists(Registry::class, 'timestampFactory');
    }

    /** Does this webtrees have the RelationshipService (2.1 and later)? */
    public static function hasRelationshipService(): bool
    {
        return class_exists('Fisharebest\\Webtrees\\Services\\RelationshipService');
    }

    /**
     * A service from webtrees' dependency-injection container.
     *
     * @param class-string $class
     *
     * @return object
     */
    public static function service(string $class): object
    {
        if (self::hasContainer()) {
            return Registry::container()->get($class);
        }

        // webtrees 2.0 and 2.1: the global app() helper.
        return app($class);
    }

    /**
     * The RelationshipService, or null on webtrees 2.0 (which has none: the
     * relationship names come from the static Functions class there).
     */
    public static function relationshipService(): ?object
    {
        return self::hasRelationshipService()
            ? self::service('Fisharebest\\Webtrees\\Services\\RelationshipService')
            : null;
    }

    /**
     * The tree a module action was requested for.
     *
     * @throws RuntimeException When the request carries no tree
     */
    public static function tree(ServerRequestInterface $request): Tree
    {
        if (method_exists(Validator::class, 'attributes')) {
            return Validator::attributes($request)->tree();
        }

        // webtrees 2.0: the router stores the Tree object as a request attribute.
        $tree = $request->getAttribute('tree');

        if (!$tree instanceof Tree) {
            throw self::notFound('Tree not found');
        }

        return $tree;
    }

    /** A request attribute as a string (e.g. "base_url"). */
    public static function attribute(ServerRequestInterface $request, string $name, string $default = ''): string
    {
        $value = $request->getAttribute($name);

        return is_string($value) ? $value : $default;
    }

    /** A query-string parameter as a string (the same on every webtrees version). */
    public static function queryString(ServerRequestInterface $request, string $name, string $default = ''): string
    {
        $value = $request->getQueryParams()[$name] ?? null;

        return is_string($value) ? $value : $default;
    }

    /**
     * The parsed body (POST fields) as an array.
     *
     * @return array<string,mixed>
     */
    public static function body(ServerRequestInterface $request): array
    {
        $body = $request->getParsedBody();

        return is_array($body) ? $body : [];
    }

    /** "Today" as a Timestamp-like object: julianDay(), addDays(), isoFormat(). */
    public static function now(): object
    {
        if (self::hasTimestampFactory()) {
            return Registry::timestampFactory()->now();
        }

        // webtrees 2.0 has no Timestamp: the same thing on top of Carbon, which it ships.
        $timezone = '';

        try {
            if (Auth::check()) {
                $timezone = Auth::user()->getPreference('TIMEZONE', '');
            }

            if ($timezone === '') {
                $timezone = Site::getPreference('TIMEZONE');
            }
        } catch (Throwable $e) {
            $timezone = '';
        }

        if ($timezone === '' || !in_array($timezone, timezone_identifiers_list(), true)) {
            $timezone = 'UTC';
        }

        return new MitalteliRemindersTimestamp(time(), $timezone, self::locale());
    }

    /** Language of the active translator, in the form Carbon expects ("de", "pt_BR"...). */
    public static function locale(): string
    {
        $tag = str_replace('-', '_', I18N::languageTag());

        return $tag !== '' ? $tag : 'en';
    }

    /**
     * A date as plain text, with the tree's calendar conversions. The first
     * argument of Date::display() is a Tree from webtrees 2.1 on, a "link" flag
     * on webtrees 2.0 (it reads the tree from the container itself).
     */
    public static function displayDate(Date $date, Tree $tree): string
    {
        if (self::hasTimestampFactory()) {
            return $date->display($tree, null, true);
        }

        return $date->display(false, null, true);
    }

    /** Set the locale Carbon uses for month and weekday names. */
    public static function setCarbonLocale(string $primary): void
    {
        Carbon::setLocale($primary);
    }

    /** The "access denied" exception class lives in a different namespace on 2.0. */
    public static function accessDenied(string $message = ''): Throwable
    {
        $class = 'Fisharebest\\Webtrees\\Http\\Exceptions\\HttpAccessDeniedException';

        if (!class_exists($class)) {
            $class = 'Fisharebest\\Webtrees\\Exceptions\\HttpAccessDeniedException';
        }

        return new $class($message);
    }

    /** The "not found" exception, same story. */
    public static function notFound(string $message = ''): Throwable
    {
        $class = 'Fisharebest\\Webtrees\\Http\\Exceptions\\HttpNotFoundException';

        if (!class_exists($class)) {
            $class = 'Fisharebest\\Webtrees\\Exceptions\\HttpNotFoundException';
        }

        return new $class($message);
    }

    /** PHP 8's str_contains(), for PHP 7.4. */
    public static function contains(string $haystack, string $needle): bool
    {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }

    /** PHP 8's str_starts_with(), for PHP 7.4. */
    public static function startsWith(string $haystack, string $needle): bool
    {
        return $needle === '' || strncmp($haystack, $needle, strlen($needle)) === 0;
    }

    /** PHP 8's str_ends_with(), for PHP 7.4. */
    public static function endsWith(string $haystack, string $needle): bool
    {
        return $needle === '' || substr($haystack, -strlen($needle)) === $needle;
    }
}
