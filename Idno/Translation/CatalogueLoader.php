<?php

declare(strict_types=1);

namespace Idno\Translation;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Translation\Loader\MoFileLoader;

/**
 * Reads a message catalogue (a gettext `.po` file, else its compiled `.mo`) in the layout the gettext
 * tools use, `<directory>/<locale>/LC_MESSAGES/<domain>.po`, into an array of source string to translation.
 * No extension is needed: a `.po` is read by `PoFile`, a `.mo` by symfony/translation's `MoFileLoader`.
 *
 * Which locale directory is read, in order: the exact locale (`fr_CA`), the bare language (`fr`), then the
 * first directory of that catalogue named `<language>_*` in sorted order (`fr_FR`), so a visitor asking for
 * `fr` or `fr_CA` gets `fr_FR` when that is all there is. (gettext itself would not.) A reader of Traditional Chinese
 * (`zh_TW`, `zh_HK`, `zh_MO`, `zh_Hant`, `zh_Hant_*`) is the exception: only the exact locale serves them, so they never get `zh_CN`. The directory names
 * come from the catalogue's own directory and each must be a locale identifier; the listing is made once
 * per catalogue directory and language (not per domain) for the process.
 *
 * Two maps come out of a file: `load()` holds the singular entries (source => translation) and `loadPlurals()` the
 * plural ones (`singular . "\0" . plural` => one string for each form). An entry is read only when it is not fuzzy, not
 * obsolete and has no context (Idno has no context lookup), and its translation is not empty (a plural entry: every form).
 * A `.mo` gives singular entries only: a plural row of a compiled catalogue is left out.
 *
 * A catalogue is read the first time it is asked for and kept (keyed by the file, its size and its modification
 * time) while its locale is one of the two most recently used: the locale being served and one other, so a mail
 * in another locale and back does not read the file again, and a process that reads many locales in turn holds
 * the parsed catalogues of two. A file is trusted input from a plugin's own directory, but a
 * file that cannot be read never throws: it is an empty catalogue and one warning that names the file.
 * The locale and the domain are validated before they build a path.
 */
final class CatalogueLoader
{
    /** @var array<string, array{array<string, string>, array<string, list<string>>}> the singular and the plural entries of each file */
    private static array $loaded = [];

    /** @var array<string, string> the locale each loaded file was asked for */
    private static array $owner = [];

    /** @var list<string> the locales read most recently first, at most two */
    private static array $recent = [];

    /** @var array<string, list<string>> the locale directories `<language>_*` of a catalogue, sorted */
    private static array $regions = [];

    /** A catalogue file larger than this is not a catalogue. */
    private const MAX_BYTES = 16777216;

    /**
     * @param LoggerInterface $logger told once about a catalogue file that cannot be read; the default says nothing
     */
    public function __construct(private readonly LoggerInterface $logger = new NullLogger())
    {
    }

    /**
     * Forget every catalogue read so far (for tests).
     */
    public static function forget(): void
    {
        self::$loaded = [];
        self::$owner = [];
        self::$recent = [];
        self::$regions = [];
    }

    /**
     * Drop every parsed catalogue but those of one locale (what a lookup that read other locales leaves behind).
     */
    public static function keepOnly(string $locale): void
    {
        foreach (self::$owner as $key => $owner) {
            if ($owner !== $locale) {
                unset(self::$loaded[$key], self::$owner[$key]);
            }
        }
        self::$recent = in_array($locale, self::$recent, true) ? [$locale] : [];
    }

    /**
     * How many catalogue files are held parsed.
     */
    public static function retained(): int
    {
        return count(self::$loaded);
    }

    /**
     * Marks the locale as the most recently used and drops the parsed catalogues of every locale but the two latest.
     */
    private static function touch(string $locale): void
    {
        $recent = array_values(array_diff(self::$recent, [$locale]));
        array_unshift($recent, $locale);
        foreach (array_slice($recent, 2) as $old) {
            foreach (self::$owner as $key => $owner) {
                if ($owner === $old) {
                    unset(self::$loaded[$key], self::$owner[$key]);
                }
            }
        }
        self::$recent = array_slice($recent, 0, 2);
    }

    /**
     * Whether a catalogue file exists for the locale (or for its language, `fr` for `fr_CA`). Reads nothing.
     */
    public function has(string $directory, string $domain, string $locale): bool
    {
        return $this->locate($directory, $domain, $locale) !== null;
    }

    /**
     * The singular translations for a locale: `$loader->load($languagesDirectory, 'idno', 'fr_FR')['Save']` is the French for "Save".
     * A locale with no catalogue, or a file that cannot be read, gives an empty array.
     *
     * @return array<string, string> source string => translation; empty translations are left out
     */
    public function load(string $directory, string $domain, string $locale): array
    {
        return $this->catalogue($directory, $domain, $locale)[0];
    }

    /**
     * The plural translations for a locale, with the same lookup as load().
     *
     * @return array<string, list<string>> `singular . "\0" . plural` => the forms, in the order of the language's rule
     */
    public function loadPlurals(string $directory, string $domain, string $locale): array
    {
        return $this->catalogue($directory, $domain, $locale)[1];
    }

    /**
     * The review state a catalogue's header carries (`X-Idno-Review`: `machine` or `reviewed`), null when it has none or there is no
     * `.po` file. Reads the header block only, not the whole file.
     */
    public function reviewState(string $directory, string $domain, string $locale): ?string
    {
        $file = $this->locate($directory, $domain, $locale);
        if ($file === null || !str_ends_with($file, '.po')) {
            return null;
        }
        $head = @file_get_contents($file, false, null, 0, 16384);
        if ($head === false) {
            return null;
        }
        $end = strpos($head, 'msgstr');
        $blank = $end === false ? false : preg_match('/\r?\n\r?\n/', $head, $match, PREG_OFFSET_CAPTURE, $end);
        $block = $blank === 1 ? substr($head, 0, (int) $match[0][1]) : $head;
        $state = PoFile::parse($block)->headers['X-Idno-Review'] ?? null;

        return in_array($state, ['machine', 'reviewed'], true) ? $state : null;
    }

    /**
     * The locale directories of the catalogue that hold the domain, sorted.
     *
     * @return list<string> the locale names, such as `fr_FR`; empty when the domain or directory is not usable
     */
    public function locales(string $directory, string $domain): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}\z/', $domain) !== 1 || $directory === '') {
            return [];
        }
        $base = rtrim($directory, '/');
        $locales = [];
        foreach (@scandir($base) ?: [] as $name) {
            if (strlen($name) <= 35 && preg_match(LocaleNegotiator::PATTERN, $name) === 1 && $this->inLocaleDirectory($base, $domain, [$name]) !== null) {
                $locales[] = $name;
            }
        }
        sort($locales, SORT_STRING);

        return $locales;
    }

    /**
     * A digest of the catalogue files of a domain (each locale's file, its size and its modification time): it changes when a catalogue is added, removed or edited.
     * Reads no file, only their stat.
     */
    public function fingerprint(string $directory, string $domain): string
    {
        $parts = [];
        foreach ($this->locales($directory, $domain) as $locale) {
            $file = $this->locate($directory, $domain, $locale);
            $stat = $file === null ? false : @stat($file);
            $parts[] = $locale . '|' . ($stat === false ? '' : $stat['size'] . '|' . $stat['mtime']);
        }

        return sha1(implode("\n", $parts));
    }

    /**
     * The parsed catalogue for the locale, read once for each version of its file.
     *
     * @return array{array<string, string>, array<string, list<string>>} the singular translations and the plural ones, as `fromPo()` returns them; both empty when there is no readable catalogue
     */
    private function catalogue(string $directory, string $domain, string $locale): array
    {
        $file = $this->locate($directory, $domain, $locale);
        if ($file === null) {
            return [[], []];
        }
        $stat = @stat($file);
        $key = $file . '|' . ($stat['size'] ?? 0) . '|' . ($stat['mtime'] ?? 0);
        self::touch($locale);
        if (isset(self::$loaded[$key])) {
            return self::$loaded[$key];
        }
        self::$owner[$key] = $locale;

        return self::$loaded[$key] = $this->read($file, $domain);
    }

    /**
     * Parses a `.po` or `.mo` file; one that is too large, malformed or unreadable is logged and gives an empty catalogue.
     *
     * @return array{array<string, string>, array<string, list<string>>} the singular translations and the plural ones (a `.mo` file gives no plurals)
     */
    private function read(string $file, string $domain): array
    {
        try {
            $size = filesize($file);
            if ($size === false || $size > self::MAX_BYTES) {
                throw new \UnexpectedValueException('not a catalogue');
            }
            if (str_ends_with($file, '.po')) {
                return self::fromPo(PoFile::parse((string) file_get_contents($file)));
            }
            if (!self::moHeaderIsSane($file, $size)) {
                throw new \UnexpectedValueException('bad header');
            }
            $messages = (new MoFileLoader())->load($file, 'en', $domain)->all($domain);
            foreach (self::moPluralKeys($file) as $plural) {
                unset($messages[$plural]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Could not read the translation file ' . $this->describe($file) . ': ' . get_class($e));

            return [[], []];
        }
        $strings = [];
        foreach ($messages as $source => $translation) {
            if (is_string($translation) && $translation !== '' && $source !== '') {
                $strings[(string) $source] = $translation;
            }
        }

        return [$strings, []];
    }

    /**
     * What the site reads of a catalogue: the singular entries and the plural ones (see the class comment for what is left out). The
     * translation tools use it to see what the site sees.
     *
     * @return array{array<string, string>, array<string, list<string>>} the singular translations by source string, and the plural forms by `singular . "\0" . plural`
     */
    public static function fromPo(PoFile $po): array
    {
        $strings = [];
        $plurals = [];
        foreach ($po->entries as $entry) {
            if ($entry->isFuzzy() || $entry->context !== null || $entry->msgid === '') {
                continue;
            }
            if ($entry->msgidPlural === null) {
                if (($entry->translations[0] ?? '') !== '') {
                    $strings[$entry->msgid] = $entry->translations[0];
                }
            } elseif ($entry->translations !== [] && !in_array('', $entry->translations, true)) {
                $plurals[$entry->msgid . "\0" . $entry->msgidPlural] = $entry->translations;
            }
        }

        return [$strings, $plurals];
    }

    /**
     * The keys Symfony's `.mo` loader gives a plural row (`singular|plural`), found by the NUL between the two source
     * strings. Reads the id table of a file whose header was checked.
     *
     * @return list<string> the keys of the plural rows, as `singular|plural`
     */
    private static function moPluralKeys(string $file): array
    {
        $bytes = (string) file_get_contents($file);
        $magic = unpack('V', substr($bytes, 0, 4))[1] ?? 0;
        $format = $magic === 0x950412de ? 'V' : 'N';
        $head = array_values(unpack($format . '5', substr($bytes, 0, 20)) ?: []);
        $count = (int) ($head[2] ?? 0);
        $table = (int) ($head[3] ?? 0);
        $keys = [];
        for ($i = 0; $i < $count; ++$i) {
            $entry = substr($bytes, $table + $i * 8, 8);
            if (strlen($entry) < 8) {
                break;
            }
            [$length, $offset] = array_values(unpack($format . '2', $entry) ?: [0, 0]) + [0, 0];
            $id = substr($bytes, (int) $offset, (int) $length);
            if (str_contains($id, "\0")) {
                $keys[] = implode('|', explode("\0", $id, 2));
            }
        }

        return $keys;
    }

    /**
     * Symfony's `.mo` loader trusts the header: a count or an offset that points outside the file makes it
     * allocate memory by a length it read from the file, which is a fatal error, not an exception. So the header
     * (magic, entry count, the two table offsets) is checked against the file's size first. Nothing else is parsed here.
     */
    private static function moHeaderIsSane(string $file, int $size): bool
    {
        $head = @file_get_contents($file, false, null, 0, 20);
        if ($head === false || strlen($head) < 20) {
            return false;
        }
        $magic = unpack('V', $head)[1];
        $format = $magic === 0x950412de ? 'V' : ($magic === 0xde120495 ? 'N' : null);
        if ($format === null) {
            return false;
        }
        [, , $count, $ids, $translations] = array_values(unpack($format . '5', $head));

        return $count <= intdiv($size, 16) && $ids + 8 * $count <= $size && $translations + 8 * $count <= $size;
    }

    /**
     * The file for the locale: the exact locale, then its language, then the first `<language>_*` directory
     * of the catalogue (sorted) that has the domain; in each, a `.po` before a `.mo`. A locale that asks for Traditional Chinese
     * (`LocaleNegotiator::isTraditionalChinese()`) is found only by its exact name, never by its language or another region.
     */
    private function locate(string $directory, string $domain, string $locale): ?string
    {
        if (preg_match(LocaleNegotiator::PATTERN, $locale) !== 1 || strlen($locale) > 35 || preg_match('/^[A-Za-z0-9_-]{1,64}\z/', $domain) !== 1 || $directory === '') {
            return null;
        }
        $base = rtrim($directory, '/');
        $language = explode('_', $locale, 2)[0];
        if (LocaleNegotiator::isTraditionalChinese($locale)) {
            // Only a catalogue made for the locale itself: the Simplified one is not a stand-in for it.
            return $this->inLocaleDirectory($base, $domain, [$locale]);
        }
        $candidates = array_values(array_unique([$locale, $language]));
        $found = $this->inLocaleDirectory($base, $domain, $candidates);
        if ($found !== null) {
            return $found;
        }

        return $this->inLocaleDirectory($base, $domain, $this->regions($base, $language));
    }

    /**
     * The first catalogue file of the domain found in the given locale directories, a `.po` before a `.mo`; null when there is none.
     *
     * @param list<string> $locales the locale directory names to try, in order
     */
    private function inLocaleDirectory(string $base, string $domain, array $locales): ?string
    {
        foreach ($locales as $locale) {
            foreach (['po', 'mo'] as $extension) {
                $file = $base . '/' . $locale . '/LC_MESSAGES/' . $domain . '.' . $extension;
                if (is_file($file)) {
                    return $file;
                }
            }
        }

        return null;
    }

    /**
     * The directories of the catalogue named `<language>_*` that are locale identifiers, sorted. Listed once
     * per directory and language for the process.
     *
     * @return list<string> the directory names, such as `fr_CA`
     */
    private function regions(string $base, string $language): array
    {
        $key = $base . '|' . $language;
        if (isset(self::$regions[$key])) {
            return self::$regions[$key];
        }
        $names = [];
        foreach (@scandir($base) ?: [] as $name) {
            if (str_starts_with($name, $language . '_') && strlen($name) <= 35 && preg_match(LocaleNegotiator::PATTERN, $name) === 1) {
                $names[] = $name;
            }
        }
        sort($names, SORT_STRING);

        return self::$regions[$key] = $names;
    }

    /** The file as a message may name it: the domain and locale directory, never the server's path. */
    private function describe(string $file): string
    {
        $parts = explode('/', $file);

        return implode('/', array_slice($parts, -3));
    }
}
