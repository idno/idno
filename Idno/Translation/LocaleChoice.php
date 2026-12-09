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

    public static function forRequest(?string $member, ?string $site, ?string $acceptLanguage): string
    {
        foreach ([$member, $site] as $own) {
            $locale = LocaleNegotiator::normalise((string) $own, '');
            if ($locale !== '') {
                return $locale;
            }
        }

        return LocaleNegotiator::fromAcceptLanguage($acceptLanguage, self::DEFAULT);
    }

    /**
     * The locale of a command line: `LANGUAGE` (its first entry), then `LANG`, else English.
     *
     * @param array<string, mixed> $env
     */
    public static function forConsole(array $env): string
    {
        return LocaleNegotiator::fromEnvironment($env, self::DEFAULT);
    }
}
