<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Language;
use Idno\Templating\TemplateTranslation;

/**
 * Translates the strings in templates through the legacy language service, fetched when a string is first translated: the Twig environment can be
 * built (by `debug:twig`, for one) where the legacy application is not booted.
 */
final class LegacyTemplateTranslation implements TemplateTranslation
{
    /**
     * @param \Closure(): Language $language Fetches the site's language service; called when a string is first translated
     */
    public function __construct(private readonly \Closure $language)
    {
    }

    /**
     * The text in the site's language, with the substitutions filled in. The text itself when there is no translation.
     */
    public function translate(string $text, array $subs = []): string
    {
        return (string) ($this->language)()->_($text, $subs);
    }

    /**
     * The singular or plural form that fits the count, in the site's language, with the substitutions filled in.
     */
    public function plural(string $singular, string $plural, int $count, array $subs = []): string
    {
        return (string) ($this->language)()->plural($singular, $plural, $count, $subs);
    }

    /**
     * The locale the site is being served in (for example `en_US`).
     */
    public function locale(): string
    {
        return (string) ($this->language)()->servedLocale();
    }
}
