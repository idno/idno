<?php

declare(strict_types=1);

namespace Idno\Translation;

/**
 * Which locale a request or a console run is answered in. For a request: the member's own language, then the site's, then the browser's
 * (`Accept-Language`), then English. Each is used only when it is a locale identifier (`LocaleNegotiator::normalise()`), because the winner
 * builds a catalogue path; one that is not (`../x` in a configuration file) is skipped as if it were not set. Pure: nothing is read from a
 * superglobal, a session or a file.
 */
final class LocaleChoice
{
    private const DEFAULT = 'en_US';

    /**
     * The locale to answer a web request in: the member's setting, else the site's, else what the browser asked for, else `en_US`.
     * The member's and the site's values are used as they are once they are valid locales; only the browser's list is matched against what the site can serve.
     *
     * @param \Closure(string): bool|null $serves Whether a catalogue serves a locale (`servedBy()`). With it, the browser's choice is the first language in its list that a
     *                                           catalogue serves, `en` anywhere before one meaning English; with none served, the first language asked for (a catalogue a
     *                                           plugin adds is found later). Without it, the browser's first language.
     */
    public static function forRequest(?string $member, ?string $site, ?string $acceptLanguage, ?\Closure $serves = null): string
    {
        foreach ([$member, $site] as $own) {
            $locale = LocaleNegotiator::normalise((string) $own, '');
            if ($locale !== '') {
                return $locale;
            }
        }

        $asked = LocaleNegotiator::acceptedLocales($acceptLanguage);
        if ($serves === null) {
            return $asked[0] ?? self::DEFAULT;
        }
        $refusedTraditional = false;
        foreach ($asked as $locale) {
            if ($refusedTraditional && $locale === 'zh') {
                // a reader who asked for Traditional Chinese is not given Simplified because a later entry says only "Chinese"
                continue;
            }
            if (explode('_', $locale, 2)[0] === 'en' || $serves($locale)) {
                return $locale;
            }
            $refusedTraditional = $refusedTraditional || LocaleNegotiator::isTraditionalChinese($locale);
        }

        return $asked[0] ?? self::DEFAULT;
    }

    /**
     * Whether the core catalogue in a languages directory serves a locale (the loader's rule: the locale, its language, or a sibling region; never Simplified for Traditional Chinese).
     *
     * @return \Closure(string): bool
     */
    public static function servedBy(string $languagesDirectory): \Closure
    {
        $loader = new CatalogueLoader();

        return static fn (string $locale): bool => $loader->has($languagesDirectory, 'idno', $locale);
    }

    /**
     * The locale of a command line: `LANGUAGE` (its first entry), then `LANG`, else English.
     *
     * @param array<string, mixed> $env the process environment (`LANGUAGE`, `LANG`) by name
     */
    public static function forConsole(array $env): string
    {
        return LocaleNegotiator::fromEnvironment($env, self::DEFAULT);
    }
}
