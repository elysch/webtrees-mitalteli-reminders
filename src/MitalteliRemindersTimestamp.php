<?php

declare(strict_types=1);

namespace Mitalteli\Webtrees\Util\EventReminders;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The few methods of webtrees' Timestamp that the module uses (julianDay(),
 * addDays(), isoFormat()), for webtrees 2.0, which has no Timestamp class.
 * From webtrees 2.1 on, MitalteliRemindersCompat::now() returns the real one.
 */
final class MitalteliRemindersTimestamp
{
    /** @var DateTimeImmutable */
    private $date;

    /** @var string */
    private $locale;

    public function __construct(int $timestamp, string $timezone, string $locale)
    {
        // Native date objects for the arithmetic; Carbon is only used to format.
        $this->date   = (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone($timezone));
        $this->locale = self::knownLocale($locale);
    }

    /**
     * A locale Carbon has translations for: the given one, else its language ("de_XX" -> "de"), else English.
     * (Newer Carbon versions print a literal "L" for the format "LL" in a locale they do not know.)
     */
    public static function knownLocale(string $locale): string
    {
        $available = CarbonImmutable::getAvailableLocales();

        foreach ([$locale, strtok($locale, '_-')] as $candidate) {
            if (is_string($candidate) && in_array($candidate, $available, true)) {
                return $candidate;
            }
        }

        return 'en';
    }

    /** Julian day number of the (local) calendar day. */
    public function julianDay(): int
    {
        return gregoriantojd((int) $this->date->format('n'), (int) $this->date->format('j'), (int) $this->date->format('Y'));
    }

    public function addDays(int $days): self
    {
        return new self(
            $this->date->modify(sprintf('%+d days', $days))->getTimestamp(),
            $this->date->getTimezone()->getName(),
            $this->locale
        );
    }

    public function isoFormat(string $format): string
    {
        return CarbonImmutable::instance($this->date)->locale($this->locale)->isoFormat($format);
    }
}
