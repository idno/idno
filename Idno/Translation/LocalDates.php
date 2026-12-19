<?php

declare(strict_types=1);

namespace Idno\Translation;

/**
 * A date written for a person to read, in the language of the page. English, a server without PHP's `intl` extension and a format
 * that has no skeleton here are exactly what `DateTimeInterface::format()` writes; any other language is written by ICU, in the
 * order and with the month names of the language.
 *
 * Only for text a reader reads: a `datetime` attribute, a feed, a header or anything another program parses is written with `format()`
 * (`c`, `U`, `Y-m-d`, `DATE_RSS`) and stays the same in every language.
 */
final class LocalDates
{
    /**
     * The date formats templates print for reading (PHP format => ICU skeleton). A format not in this list is not translated.
     */
    public const SKELETONS = [
        'M j, Y' => 'yMMMd',
        'M d Y' => 'yMMMd',
        'M j, Y g:ia' => 'yMMMdjmm',
        'd F Y' => 'yMMMMd',
        'j F Y' => 'yMMMMd',
        'j M Y' => 'yMMMd',
        'j M Y, H:i' => 'yMMMdHHmm',
        'h:i A' => 'jmm',
        'l, jS F Y h:i A' => 'yMMMMEEEEdjmm',
        'l, jS F Y' => 'yMMMMEEEEd',
        'g:i A' => 'jmm',
        'M' => 'MMM',
    ];

    /** @var array<string, \IntlDatePatternGenerator> */
    private array $generators = [];

    /** @var array<string, string> the pattern of a locale and a skeleton */
    private array $patterns = [];

    private readonly bool $intl;

    /**
     * @param bool|null $intl whether to use the `intl` extension; null asks whether it is loaded
     */
    public function __construct(?bool $intl = null)
    {
        $this->intl = $intl ?? \extension_loaded('intl');
    }

    /**
     * Writes $date for a reader: `$dates->format($post->created, 'M j, Y', 'de_DE')` gives "1. Dez. 2026" style text
     * in German. The date keeps its own time zone. When the language is English, `intl` is missing, the format is not in
     * SKELETONS, or ICU fails, the answer is `$date->format($phpFormat)`.
     *
     * @param string $locale one of the site's known locales (`de_DE`), the page's language; anything that is not a locale is English
     */
    public function format(\DateTimeInterface $date, string $phpFormat, string $locale): string
    {
        $skeleton = self::SKELETONS[$phpFormat] ?? null;
        $locale = LocaleNegotiator::normalise($locale, 'en');
        if ($skeleton === null || !$this->intl || $locale === 'en' || str_starts_with($locale, 'en_')) {
            return $date->format($phpFormat);
        }

        try {
            $key = $locale . '|' . $skeleton;
            $this->patterns[$key] ??= ($this->generators[$locale] ??= new \IntlDatePatternGenerator($locale))->getBestPattern($skeleton);
            // The zone is given explicitly: the formatter would otherwise use the server's, and a post of 23:30 on the 1st would be the 2nd.
            $formatter = new \IntlDateFormatter($locale . '@numbers=latn', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $date->getTimezone(), \IntlDateFormatter::GREGORIAN, $this->patterns[$key]);
            $written = $formatter->format($date);
        } catch (\Throwable) {
            return $date->format($phpFormat);
        }

        return $written === false ? $date->format($phpFormat) : $written;
    }
}
