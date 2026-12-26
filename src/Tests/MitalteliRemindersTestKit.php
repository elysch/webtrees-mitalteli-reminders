<?php

declare(strict_types=1);

namespace Mitalteli\Webtrees\Util\EventReminders;

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/../MitalteliRemindersCompat.php';
require_once __DIR__ . '/../MitalteliRemindersDb.php';
require_once __DIR__ . '/../MitalteliRemindersSchema.php';

/** An assertion that did not hold. */
final class MitalteliRemindersTestFailure extends RuntimeException
{
}

/** The test cannot run here (no family tree, an extension is missing...): neither a pass nor a failure. */
final class MitalteliRemindersTestSkipped extends RuntimeException
{
}

/** Thrown inside a database transaction that must be rolled back (webtrees 2.3 library). */
final class MitalteliRemindersRollback extends RuntimeException
{
}

/**
 * What a test case gets: assertions, a database sandbox and read-only access to real data.
 *
 * The self-tests never change the site: every test that writes does it inside sandbox(), which
 * is always rolled back, and uses made-up XREFs that start with "ZZT". Must stay PHP 7.4 code.
 */
final class MitalteliRemindersTestContext
{
    /** @var MitalteliRemindersModule */
    public $module;

    /** @var Tree|null|false false = not looked up yet */
    private $tree = false;

    /** @var Individual|null|false */
    private $person = false;

    public function __construct(MitalteliRemindersModule $module)
    {
        $this->module = $module;
    }

    // ---------------------------------------------------------------- assertions

    /** @param mixed $condition */
    public function true($condition, string $message = 'Expected true'): void
    {
        if ($condition !== true) {
            throw new MitalteliRemindersTestFailure($message);
        }
    }

    /** @param mixed $condition */
    public function false($condition, string $message = 'Expected false'): void
    {
        if ($condition !== false) {
            throw new MitalteliRemindersTestFailure($message);
        }
    }

    /**
     * @param mixed $expected
     * @param mixed $actual
     */
    public function same($expected, $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new MitalteliRemindersTestFailure(
                ($message !== '' ? $message . ': ' : '') . 'expected ' . self::show($expected) . ', got ' . self::show($actual)
            );
        }
    }

    /** @param mixed $actual */
    public function notSame($unexpected, $actual, string $message = ''): void
    {
        if ($unexpected === $actual) {
            throw new MitalteliRemindersTestFailure(($message !== '' ? $message . ': ' : '') . 'unexpected ' . self::show($actual));
        }
    }

    public function contains(string $needle, string $haystack, string $message = ''): void
    {
        if (strpos($haystack, $needle) === false) {
            throw new MitalteliRemindersTestFailure(
                ($message !== '' ? $message . ': ' : '') . 'expected to find ' . self::show($needle) . ' in ' . self::show(mb_substr($haystack, 0, 160))
            );
        }
    }

    public function notContains(string $needle, string $haystack, string $message = ''): void
    {
        if (strpos($haystack, $needle) !== false) {
            throw new MitalteliRemindersTestFailure(
                ($message !== '' ? $message . ': ' : '') . 'did not expect ' . self::show($needle) . ' in ' . self::show(mb_substr($haystack, 0, 160))
            );
        }
    }

    /**
     * The callable must throw (optionally an instance of $class).
     *
     * @param callable $callback
     */
    public function throws(callable $callback, string $class = Throwable::class, string $message = ''): Throwable
    {
        try {
            $callback();
        } catch (Throwable $e) {
            if (!$e instanceof $class) {
                throw new MitalteliRemindersTestFailure(
                    ($message !== '' ? $message . ': ' : '') . 'expected ' . $class . ', got ' . get_class($e) . ': ' . $e->getMessage()
                );
            }

            return $e;
        }

        throw new MitalteliRemindersTestFailure(($message !== '' ? $message . ': ' : '') . 'expected ' . $class . ' to be thrown');
    }

    /** Report "not applicable here". */
    public function skip(string $reason): void
    {
        throw new MitalteliRemindersTestSkipped($reason);
    }

    /** @param mixed $value */
    public static function show($value): string
    {
        if (is_string($value)) {
            $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);

            return $json === false ? '"(binary)"' : mb_substr($json, 0, 120);
        }

        if (is_array($value) || is_object($value)) {
            $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);

            return mb_substr($json === false ? gettype($value) : $json, 0, 160);
        }

        return var_export($value, true);
    }

    // ---------------------------------------------------------------- database sandbox

    /**
     * Run $callback in a transaction that is rolled back afterwards, whatever happens: nothing the
     * callback writes (rows, preferences, log lines) survives. The module's tables are created first
     * (DDL cannot be rolled back on every database, and must not run inside the sandbox).
     *
     * @param callable $callback
     *
     * @return mixed
     */
    public function sandbox(callable $callback)
    {
        MitalteliRemindersSchema::ensure();

        if (MitalteliRemindersDb::modern()) {
            $result = null;

            try {
                MitalteliRemindersDb::transaction(static function () use ($callback, &$result): void {
                    $result = $callback();

                    throw new MitalteliRemindersRollback();
                });
            } catch (MitalteliRemindersRollback $e) {
                // The transaction was rolled back, as intended.
            }

            return $result;
        }

        $connection = MitalteliRemindersDb::connection();
        $connection->beginTransaction();

        try {
            return $callback();
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * Set a module preference for the length of $callback, restoring the cached value afterwards
     * (webtrees caches module settings, and the rollback of the sandbox does not reach the cache).
     *
     * @param callable $callback
     *
     * @return mixed
     */
    public function withPreference(string $name, string $value, callable $callback)
    {
        $old = $this->module->getPreference($name, "\0unset");
        $this->module->setPreference($name, $value);

        try {
            return $callback();
        } finally {
            $this->module->setPreference($name, $old === "\0unset" ? '' : $old);
        }
    }

    // ---------------------------------------------------------------- real data (read only)

    /** The first family tree, or null when there is none. */
    public function tree(): ?Tree
    {
        if ($this->tree === false) {
            $trees      = MitalteliRemindersCompat::service(\Fisharebest\Webtrees\Services\TreeService::class)->all();
            $this->tree = $trees->first();
        }

        return $this->tree;
    }

    public function requireTree(): Tree
    {
        $tree = $this->tree();

        if ($tree === null) {
            $this->skip('there is no family tree');
        }

        return $tree;
    }

    /** The signed-in user's own record in the first tree, else any person of that tree. */
    public function person(): ?Individual
    {
        if ($this->person === false) {
            $this->person = null;
            $tree         = $this->tree();

            if ($tree !== null) {
                $xref = '';

                if (Auth::check()) {
                    $xref = (string) $tree->getUserPreference(Auth::user(), UserInterface::PREF_TREE_ACCOUNT_XREF);
                }

                if (!MitalteliRemindersRules::isXref($xref)) {
                    $xref = (string) MitalteliRemindersDb::scalar('individuals', 'i_id', ['i_file' => $tree->id()]);
                }

                if (MitalteliRemindersRules::isXref($xref)) {
                    $this->person = Registry::individualFactory()->make($xref, $tree);
                }
            }
        }

        return $this->person;
    }

    public function requirePerson(): Individual
    {
        $person = $this->person();

        if ($person === null) {
            $this->skip('there is no person in the family tree');
        }

        return $person;
    }

    /** The PDO connection of webtrees. */
    public function pdo(): \PDO
    {
        if (MitalteliRemindersDb::modern()) {
            return \Fisharebest\Webtrees\DB::pdo(); // @phpstan-ignore staticMethod.notFound
        }

        return MitalteliRemindersDb::connection()->getPdo();
    }

    /** A PSR-7 server request for the controller tests (every webtrees version ships nyholm/psr7). */
    public function request(string $method = 'GET', array $query = [], ?array $body = null): \Psr\Http\Message\ServerRequestInterface
    {
        if (!class_exists('Nyholm\\Psr7\\ServerRequest')) {
            $this->skip('nyholm/psr7 is not available');
        }

        $request = (new \Nyholm\Psr7\ServerRequest($method, 'https://example.org/'))->withQueryParams($query);

        return $body === null ? $request : $request->withParsedBody($body);
    }

    /** Call a private/protected method (the self-tests reach into the module on purpose). */
    public function call(object $object, string $method, array $arguments = [])
    {
        $reflection = new \ReflectionMethod($object, $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs($object, $arguments);
    }

    /** Read a private/protected constant or static of a class. */
    public function constant(string $class, string $name)
    {
        $reflection = new \ReflectionClassConstant($class, $name);

        return $reflection->getValue();
    }
}
