<?php

declare(strict_types=1);

namespace Idno\Translation;

use Idno\Config\BootConfig;
use Idno\Templating\TemplateTranslation;
use Symfony\Component\HttpFoundation\Request;

/**
 * The translation of a page that is drawn while the legacy application is not running (the web installer): the core catalogue
 * (`<languages directory>/<locale>/LC_MESSAGES/idno.po`) read from the file alone, with no database, no site settings, no plugin and no
 * logger. A catalogue is found only for a locale identifier (`CatalogueLoader` validates it before it builds a path) and only among the
 * directories of the languages directory; for any other locale, or none, the page is in English. A translation that does not fit the values
 * it is given is the English text, as for the site's own translation.
 */
final class StandaloneTranslator implements TemplateTranslation
{
    private const DOMAIN = 'idno';

    /** @var array<string, string>|null */
    private ?array $strings = null;

    /** @var array<string, list<string>>|null */
    private ?array $plurals = null;

    private ?bool $served = null;

    /**
     * @param string $locale            the locale to translate into, for example `fr_FR`; one that is not a locale identifier gives English
     * @param string $languagesDirectory the project's `languages/` folder
     */
    public function __construct(private readonly string $locale, private readonly string $languagesDirectory)
    {
    }

    /**
     * The translation for a request to an uninstalled site: the language the boot configuration names, else the browser's (nobody is
     * signed in and the site has no settings yet).
     */
    public static function forRequest(Request $request, string $projectDir, ?string $bootLanguage): self
    {
        $languages = rtrim($projectDir, '/') . '/languages';
        $locale = LocaleChoice::forRequest(null, $bootLanguage, $request->headers->get('Accept-Language'), LocaleChoice::servedBy($languages));

        return new self($locale, $languages);
    }

    /**
     * The same, with the language read from the boot configuration (`language` in `config.ini`, or `IDNO_LANGUAGE`), when there is one.
     */
    public static function forBootConfig(Request $request, string $projectDir, ?BootConfig $config): self
    {
        $language = $config?->get('language');

        return self::forRequest($request, $projectDir, is_string($language) && $language !== '' ? $language : null);
    }

    /**
     * The text in the page's language, with $subs filled into its `sprintf` placeholders.
     * A text with no translation is returned in English.
     */
    public function translate(string $text, array $subs = []): string
    {
        $translated = $this->served() ? ($this->strings()[$text] ?? $text) : $text;
        if ($translated === $text) {
            return vsprintf($text, $subs);
        }
        try {
            return vsprintf($translated, $subs);
        } catch (\ValueError | \ArgumentCountError) {
            return vsprintf($text, $subs);
        }
    }

    /**
     * The singular or plural form that fits $count in the page's language. With no $subs, the count itself fills the placeholder.
     * A phrase with no translation uses the English rule: $singular for 1 and -1, $plural for any other count.
     */
    public function plural(string $singular, string $plural, int $count, array $subs = []): string
    {
        $subs = $subs === [] ? [$count] : $subs;
        $english = $count === 1 || $count === -1 ? $singular : $plural;
        $form = $this->served() ? ($this->plurals()[$singular . "\0" . $plural][PluralRules::index($this->locale, $count)] ?? '') : '';
        if ($form === '') {
            return vsprintf($english, $subs);
        }
        try {
            return vsprintf($form, $subs);
        } catch (\ValueError | \ArgumentCountError) {
            return vsprintf($english, $subs);
        }
    }

    /**
     * The locale whose core catalogue serves the page (the one asked for, even when a sibling region's file provides it), `en_US` when none does or when the catalogue holds nothing.
     */
    public function locale(): string
    {
        return $this->served() ? $this->locale : 'en_US';
    }

    /**
     * Whether a catalogue serves the locale: a file is there and it holds at least one translation (a file that cannot be read, or that has
     * nothing in it, leaves the page in English, and the page says so).
     */
    private function served(): bool
    {
        return $this->served ??= (new CatalogueLoader())->has($this->languagesDirectory, self::DOMAIN, $this->locale)
            && ($this->strings() !== [] || $this->plurals() !== []);
    }

    /**
     * The translations of the locale, loaded once.
     *
     * @return array<string, string> each English sentence with its translation
     */
    private function strings(): array
    {
        return $this->strings ??= (new CatalogueLoader())->load($this->languagesDirectory, self::DOMAIN, $this->locale);
    }

    /**
     * The plural translations of the locale, loaded once.
     *
     * @return array<string, list<string>> each English plural sentence with its translated forms
     */
    private function plurals(): array
    {
        return $this->plurals ??= (new CatalogueLoader())->loadPlurals($this->languagesDirectory, self::DOMAIN, $this->locale);
    }
}
