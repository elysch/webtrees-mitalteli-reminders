<?php

declare(strict_types=1);

namespace Mitalteli\Webtrees\Util\EventReminders;

/**
 * The module's input rules, as pure functions (no database, no request, no webtrees class), so
 * that the controllers use them and the self-tests (Tests/) can exercise every edge of them.
 *
 * Every pattern ends in \z, never in "$": in PCRE "$" also matches before a final newline, so
 * "I1\n" would pass a "^[A-Za-z0-9]{1,20}$" check. Must stay PHP 7.4 code.
 */
final class MitalteliRemindersRules
{
    /** Longest XREF the module's tables hold (VARCHAR(20)). */
    public const XREF_MAX_LENGTH = 20;

    /** Days-ahead range (0 = the same day only; at most one week). */
    public const DAYS_MIN = 0;
    public const DAYS_MAX = 7;

    /** Relationship-distance range (0 = no limit, see MitalteliRemindersSchema). */
    public const DISTANCE_MIN = 0;
    public const DISTANCE_MAX = 100;

    /** Most test recipients the administrator may list. */
    public const MAX_RECIPIENTS = 100;

    /** Longest email address (RFC 5321). */
    public const EMAIL_MAX_LENGTH = 254;

    /** Longest line a cron log entry keeps. */
    public const LOG_MAX_LENGTH = 200;

    /** A GEDCOM xref as stored by webtrees and by this module: 1-20 letters or digits. */
    public static function isXref(string $value): bool
    {
        return preg_match('/\A[A-Za-z0-9:_.-]{1,20}\z/', $value) === 1;
    }

    public static function days(int $value): int
    {
        return max(self::DAYS_MIN, min(self::DAYS_MAX, $value));
    }

    public static function distance(int $value): int
    {
        return max(self::DISTANCE_MIN, min(self::DISTANCE_MAX, $value));
    }

    /** Is $value an email address we are willing to send to / from? */
    public static function isEmail(string $value): bool
    {
        // The length is counted in characters, and a control character (CR/LF = header injection)
        // never belongs in an address, whatever filter_var() says about the rest.
        return $value !== ''
            && mb_strlen($value) <= self::EMAIL_MAX_LENGTH
            && preg_match('/[\x00-\x20\x7F]/', $value) !== 1
            && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** The administrator's cron token: 32-128 characters of [A-Za-z0-9_-]. */
    public static function isCronToken(string $value): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]{32,128}\z/', $value) === 1;
    }

    /**
     * A one-line text for a header or a log: control characters (CR/LF would enable header
     * injection or forged log lines) become spaces, the result is trimmed and cut to $max
     * characters (never in the middle of a multibyte character). Invalid UTF-8 gives ''.
     */
    public static function cleanLine(string $value, int $max): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value);

        if ($value === null || $max <= 0) {
            return '';
        }

        return mb_substr(trim($value), 0, $max);
    }

    /** A value that goes into the cron log: a control-character-free single line of at most LOG_MAX_LENGTH characters. */
    public static function cleanLog(string $value): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value);

        return $value === null ? '' : mb_substr($value, 0, self::LOG_MAX_LENGTH);
    }

    /**
     * Split the "test recipients" box (commas, semicolons, spaces and new lines separate).
     *
     * @return array{valid: array<int,string>, invalid: array<int,string>, too_many: bool}
     */
    public static function parseRecipients(string $text): array
    {
        $valid   = [];
        $invalid = [];
        $parts   = preg_split('/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY);

        foreach (array_unique($parts === false ? [] : $parts) as $address) {
            if (self::isEmail($address)) {
                $valid[] = $address;
            } else {
                $invalid[] = $address;
            }
        }

        return ['valid' => $valid, 'invalid' => $invalid, 'too_many' => count($valid) > self::MAX_RECIPIENTS];
    }

    /** Text before "@anonymous" in a class name (an anonymous class is named after its file's path). */
    public static function classWithoutPath(string $class): string
    {
        return explode('@anonymous', $class)[0];
    }
}
