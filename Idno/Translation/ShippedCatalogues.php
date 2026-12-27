<?php

declare(strict_types=1);

namespace Idno\Translation;

use Idno\Exceptions\TechnicalException;

/**
 * The catalogues that ship with Idno: the core and each bundled plugin (the plugins the repository's `.gitignore` excepts, one
 * `!IdnoPlugins/<Name>` line each), less the ones that are not translated. Console plugins, themes and third-party plugins get no locale files from Idno.
 */
final class ShippedCatalogues
{
    /**
     * The catalogue domains of the core and of each bundled plugin.
     *
     * @param string $projectDir The project's root directory
     *
     * @return list<CatalogueDomain> the core first, then the plugins by name
     *
     * @throws TechnicalException when the project's .gitignore names no bundled plugin
     */
    public static function domains(string $projectDir): array
    {
        $root = rtrim($projectDir, '/');
        $domains = [new CatalogueDomain('idno', $root . '/languages/source/idno.pot', $root . '/languages', '')];

        $names = [];
        foreach (@file($root . '/.gitignore', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('~^!IdnoPlugins/([A-Za-z0-9_]+)/?\s*$~', $line, $match) === 1 && is_dir($root . '/IdnoPlugins/' . $match[1])) {
                $names[$match[1]] = true;
            }
        }
        if ($names === []) {
            throw new TechnicalException('The list of bundled plugins is read from the `!IdnoPlugins/<Name>` lines of ' . $root . '/.gitignore, and there are none: the catalogue tools need the repository\'s own .gitignore.');
        }
        $names = array_keys($names);
        sort($names, SORT_STRING);
        foreach ($names as $name) {
            $domains[] = new CatalogueDomain(strtolower($name), $root . '/IdnoPlugins/' . $name . '/languages/' . strtolower($name) . '.pot', $root . '/IdnoPlugins/' . $name . '/languages', 'IdnoPlugins/' . $name . '/');
        }

        return $domains;
    }

    /**
     * The msgids a language may translate as themselves: the lines of `languages/checks/same-as-english.txt` (terms every language keeps) and of
     * `languages/checks/same-as-english.<locale>.txt` (words this language writes like English). One exact msgid to a line; empty lines and lines
     * that start with `#` are ignored.
     *
     * @param string $projectDir The project's root directory
     * @param string $locale     The locale, such as `fr_FR`, whose own list is read after the shared one
     *
     * @return list<string> The msgids that may be left as they are, in the order of the lines read; empty when no list exists
     */
    public static function sameAsEnglish(string $projectDir, string $locale): array
    {
        $root = rtrim($projectDir, '/') . '/languages/checks/';
        $allowed = [];
        foreach (['same-as-english.txt', 'same-as-english.' . $locale . '.txt'] as $name) {
            foreach (is_file($root . $name) ? (file($root . $name, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
                $line = rtrim($line, "\r");
                if ($line !== '' && $line[0] !== '#') {
                    $allowed[] = $line;
                }
            }
        }

        return $allowed;
    }

    /**
     * Every problem the mechanical checks find in the shipped catalogues, for one locale or for all of them. A language of `SiteLanguages::LOCALES`
     * must have a catalogue for every domain; the plugins' catalogues of a locale carry the review state of the core's. With `$complete` every
     * string must be translated (a language that is not finished is allowed to show English for a string added since).
     *
     * @param string      $projectDir The project's root directory
     * @param string|null $locale     The one locale to check, such as `fr_FR`; null checks every locale
     * @param bool        $complete   Whether every string must be translated, not only the ones that are present
     *
     * @return list<string> One line for each problem found, naming the catalogue it is in; empty when all is well
     */
    public static function problems(string $projectDir, ?string $locale = null, bool $complete = false): array
    {
        $root = rtrim($projectDir, '/') . '/';
        $domains = self::domains($projectDir);
        $locales = $locale !== null ? [$locale] : array_keys(SiteLanguages::LOCALES);
        if ($locale === null) {
            foreach ($domains as $domain) {
                $locales = array_merge($locales, $domain->locales());
            }
            $locales = array_values(array_unique($locales));
            sort($locales, SORT_STRING);
        }

        $check = new CatalogueCheck();
        $problems = [];
        if ($locale !== null && !array_filter($domains, static fn (CatalogueDomain $domain): bool => is_file($domain->catalogue($locale)))) {
            return [$locale . ': there is no catalogue for this language (is the locale\'s folder named as the locale, such as fr_FR?)'];
        }
        foreach ($locales as $one) {
            $allowed = self::sameAsEnglish($projectDir, $one);
            $core = null;
            foreach ($domains as $domain) {
                $file = $domain->catalogue($one);
                $label = str_starts_with($file, $root) ? substr($file, strlen($root)) : $file;
                if (!is_file($file)) {
                    if (isset(SiteLanguages::LOCALES[$one])) {
                        $problems[] = $label . ': ' . $one . ': the catalogue is missing; run build-lang to create it';
                    }
                    continue;
                }
                if (!is_file($domain->template)) {
                    $problems[] = $label . ': ' . $one . ': the template ' . basename($domain->template) . ' is missing; run build-lang';
                    continue;
                }
                $catalogue = PoFile::parse((string) file_get_contents($file));
                $problems = array_merge($problems, $check->check(PoFile::parse((string) file_get_contents($domain->template)), $catalogue, $label, $one, $complete, $allowed));
                $review = $catalogue->headers['X-Idno-Review'] ?? '';
                if ($domain->domain === 'idno') {
                    $core = $review;
                } elseif ($core !== null && $review !== $core) {
                    $problems[] = $label . ': ' . $one . ': the review state (X-Idno-Review) is "' . $review . '" but the core catalogue\'s is "' . $core . '"';
                }
            }
        }

        return $problems;
    }
}
