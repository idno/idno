<?php

declare(strict_types=1);

namespace Idno\Translation;

/**
 * One body of translatable strings that ships with Idno: the core, or one bundled plugin. Its template is the `.pot` file, and
 * `<directory>/<locale>/LC_MESSAGES/<domain>.po` is its catalogue for a locale.
 */
final class CatalogueDomain
{
    /**
     * @param string $domain `idno` for the core, the plugin's lower-case name for a plugin
     * @param string $template absolute path of the `.pot` file
     * @param string $directory absolute path of the folder that holds the locale folders
     * @param string $referencePrefix '' for the core (its references are relative to the project), `IdnoPlugins/<Name>/` for a plugin (relative to the plugin)
     */
    public function __construct(
        public readonly string $domain,
        public readonly string $template,
        public readonly string $directory,
        public readonly string $referencePrefix,
    )
    {
    }

    /** The catalogue file of a locale. */
    public function catalogue(string $locale): string
    {
        return $this->directory . '/' . $locale . '/LC_MESSAGES/' . $this->domain . '.po';
    }

    /**
     * The locales that have a catalogue file for this domain, sorted.
     *
     * @return list<string> The locale codes, such as `sw_KE`; empty when the domain has no catalogue
     */
    public function locales(): array
    {
        $locales = [];
        foreach (@scandir($this->directory) ?: [] as $name) {
            if (preg_match(LocaleNegotiator::PATTERN, $name) === 1 && is_file($this->catalogue($name))) {
                $locales[] = $name;
            }
        }
        sort($locales, SORT_STRING);

        return $locales;
    }
}
