<?php

declare(strict_types=1);

namespace Idno\Translation;

/**
 * The mechanical checks of a catalogue: what would break a page or the markup on it, and what the site would read differently from the
 * translation tools. Wording is for people who read the language; nothing here judges it. Each problem is one plain sentence.
 *
 * (a) the file has no entry twice and the site reads exactly the entries the tools count as translated; (b) the header names the
 * locale, UTF-8, the language's number of plural forms and a review state; (c) every string of the template is there and nothing else
 * (and, for a complete language, every one is translated and none is fuzzy); (d) the `printf` placeholders and percent signs are the
 * source's; (e) the HTML tags, with their attributes, and the entities are the source's; (f) a counted string has the language's
 * number of forms, each filled in, none holding a bar, each carrying the count's placeholder (a form that serves only the count one may drop it);
 * (g) line breaks and the white space at both ends are the source's; (h) a translation is not an untouched copy of the source.
 */
final class CatalogueCheck
{
    private const ENGLISH_ONLY_NOTE = 'unless the string is in the allowed list';

    /** A tag with its attributes (a `>` inside a quoted value does not end it). */
    private const TAG = '/<\/?[A-Za-z][A-Za-z0-9:-]*(?:\s+(?:[^<>"\']|"[^"]*"|\'[^\']*\')*)?\/?>/';

    private const ENTITY = '/&(?:#[0-9]+|#[xX][0-9A-Fa-f]+|[A-Za-z][A-Za-z0-9]*);/';

    /** Conversions of a number: the count of a plural string. */
    private const NUMBERS = ['b', 'd', 'e', 'E', 'f', 'F', 'g', 'G', 'o', 'u', 'x', 'X'];

    /**
     * Every problem in one catalogue file, as plain sentences that each start with the file name and locale.
     * An empty list means the catalogue passes.
     *
     * @param PoFile $template the `.pot` the catalogue is checked against
     * @param string $file the name shown in each sentence, for example `languages/fr_FR/LC_MESSAGES/idno.po`
     * @param bool $complete true to also require that every string is translated and none is fuzzy
     * @param list<string> $sameAsEnglish the msgids that may be translated as themselves
     * @return list<string> the problems found, one sentence each; empty when the catalogue passes
     */
    public function check(PoFile $template, PoFile $catalogue, string $file, string $locale, bool $complete, array $sameAsEnglish): array
    {
        $problems = [];
        $say = static function (string $problem, ?string $msgid = null) use (&$problems, $file, $locale): void {
            $problems[] = $file . ': ' . $locale . ': ' . ($msgid === null ? '' : '"' . self::shorten($msgid) . '": ') . $problem;
        };

        foreach ($this->headerProblems($catalogue, $locale) as $problem) {
            $say($problem);
        }

        $wanted = [];
        foreach ($template->entries as $entry) {
            $wanted[self::key($entry)] = $entry;
        }

        $seen = [];
        foreach ($catalogue->entries as $entry) {
            if ($entry->msgid === '') {
                continue;
            }
            $key = self::key($entry);
            if (!self::isUtf8($entry->msgid . implode('', $entry->translations))) {
                $say('is not valid UTF-8', $entry->msgid);
            }
            if ($entry->context !== null) {
                $say('has a message context, which Idno does not look up', $entry->msgid);
                continue;
            }
            if (isset($seen[$key])) {
                $say('is in the file twice', $entry->msgid);
                continue;
            }
            $seen[$key] = $entry;
            if (!isset($wanted[$key])) {
                $say('is not a string of the site (it is not in the template); run build-lang to drop it', $entry->msgid);
                continue;
            }
            if ($complete && $entry->isFuzzy()) {
                $say('is marked fuzzy, and a complete language has none', $entry->msgid);
            }
            if ($complete && !self::isTranslated($entry)) {
                $say('has no translation', $entry->msgid);
            }
            foreach ($this->checkEntry($wanted[$key], $entry, $locale, $sameAsEnglish) as $problem) {
                $say($problem, $entry->msgid);
            }
        }
        foreach ($wanted as $key => $entry) {
            if (!isset($seen[$key])) {
                $say('is missing from the file; run build-lang to add it', $entry->msgid);
            }
        }

        // The site reads what the tools count: a fuzzy entry or one with a context is "translated" to a translator and ignored by a page
        [$singular, $plural] = CatalogueLoader::fromPo($catalogue);
        foreach ($catalogue->entries as $entry) {
            if ($entry->msgid === '' || !self::isTranslated($entry) || isset($seen[self::key($entry)]) && $seen[self::key($entry)] !== $entry) {
                continue;
            }
            $read = $entry->msgidPlural === null ? isset($singular[$entry->msgid]) : isset($plural[$entry->msgid . "\0" . $entry->msgidPlural]);
            if (!$read && $entry->context === null) {
                $say('looks translated to the tools but the site does not read it (it is marked fuzzy)', $entry->msgid);
            }
        }

        return $problems;
    }

    /**
     * The rules for one entry, (d) to (h): what is wrong with a translation of a source, in plain sentences without the entry's name.
     * An untranslated entry has nothing to check.
     *
     * @param list<string> $sameAsEnglish the msgids that may be translated as themselves
     * @return list<string> the problems of the translation, one sentence each; empty when it is sound or untranslated
     */
    public function checkEntry(PoEntry $source, PoEntry $translation, string $locale, array $sameAsEnglish): array
    {
        $allowed = in_array($source->msgid, $sameAsEnglish, true);
        $problems = [];

        if ($source->msgidPlural === null) {
            $text = $translation->translations[0] ?? '';
            if ($text === '') {
                return [];
            }
            $specs = PrintfFormat::parse($source->msgid)['specs'];

            return $this->textProblems([$source->msgid], $text, [$specs], $allowed);
        }

        $forms = $translation->translations;
        if ($forms === [] || count(array_filter($forms, static fn (string $form): bool => $form !== '')) === 0) {
            return [];
        }
        $expected = PluralRules::count($locale);
        if (count($forms) !== $expected) {
            $problems[] = 'has ' . count($forms) . ' forms but the language has ' . $expected;
        }
        $sources = [$source->msgid, $source->msgidPlural];
        $pluralSpecs = PrintfFormat::parse($source->msgidPlural)['specs'];
        foreach ($forms as $index => $form) {
            if ($form === '') {
                $problems[] = 'form ' . ($index + 1) . ' is empty';
                continue;
            }
            if (str_contains($form, '|')) {
                $problems[] = 'form ' . ($index + 1) . ' has a bar (|)';
            }
            $candidates = [$pluralSpecs];
            if (PluralRules::formIsOnlyForTheCountOne($locale, $index)) {
                foreach ($pluralSpecs as $at => $spec) {
                    if (in_array($spec['conversion'], self::NUMBERS, true)) {
                        $candidates[] = array_values(array_diff_key($pluralSpecs, [$at => true]));
                    }
                }
            }
            foreach ($this->textProblems($sources, $form, $candidates, $allowed) as $problem) {
                $problems[] = $expected > 1 || $index > 0 ? 'form ' . ($index + 1) . ' ' . $problem : $problem;
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * Rules (d), (e), (g) and (h) for one text against the source it translates (one source, or the singular and the plural of a counted string).
     *
     * @param list<string> $sources the source text, or the singular and the plural source of a counted string
     * @param list<list<array{arg: ?int, conversion: string, text: string}>> $acceptedSpecs the placeholders the text may carry (one set is enough)
     * @return list<string> the problems found, one sentence each; empty when the text passes
     */
    private function textProblems(array $sources, string $text, array $acceptedSpecs, bool $allowed): array
    {
        $problems = [];

        // (d) placeholders
        $parsed = PrintfFormat::parse($text);
        $fits = false;
        foreach ($acceptedSpecs as $specs) {
            $fits = $fits || self::placeholdersFit($specs, $parsed['specs']);
        }
        if (!$fits) {
            $problems[] = 'has the placeholders ' . self::listSpecs($parsed['specs']) . ' where the source has ' . self::listSpecs($acceptedSpecs[0]) . ' (the same ones, in the same order, or numbered like %1$s)';
        }
        foreach ($parsed['strays'] as $stray) {
            $problems[] = 'has a percent sign that is no placeholder ("' . $stray . '"): a literal percent is written %%';
        }
        $sourcePercents = max(array_map(static fn (string $source): int => PrintfFormat::parse($source)['percents'], $sources));
        if ($parsed['percents'] > 0 && $sourcePercents === 0) {
            $problems[] = 'has %% where the source has no percent sign';
        }

        // (e) markup: the source's tags and entities, no others
        $sourceMarkup = array_map(static fn (string $source): array => self::markup($source), $sources);
        $markup = self::markup($text);
        $tagsFit = false;
        $leftoverFits = false;
        $entitiesFit = false;
        foreach ($sourceMarkup as $one) {
            $tagsFit = $tagsFit || $one['tags'] === $markup['tags'];
            $leftoverFits = $leftoverFits || ($markup['lt'] <= $one['lt'] && $markup['gt'] <= $one['gt']);
            $entitiesFit = $entitiesFit || self::contained($markup['entities'], $one['entities']);
        }
        if (!$tagsFit) {
            $problems[] = 'has different HTML tags or attributes than the source: ' . self::describeTags($markup['tags']) . ' where the source has ' . self::describeTags($sourceMarkup[0]['tags']);
        }
        if (!$leftoverFits) {
            $problems[] = 'has a < or > that is part of no tag of the source';
        }
        if (!$entitiesFit) {
            $problems[] = 'has an HTML entity the source does not have';
        }

        // (g) line breaks and white space at both ends
        $layoutFits = false;
        foreach ($sources as $source) {
            $layoutFits = $layoutFits || (substr_count($source, "\n") === substr_count($text, "\n") && self::edges($source) === self::edges($text));
        }
        if (!$layoutFits) {
            $problems[] = 'has other line breaks or other white space at its start or end than the source';
        }

        // (h) an untouched copy of the source
        if (!$allowed && in_array($text, $sources, true) && self::hasLetters($text)) {
            $problems[] = 'is the English text unchanged (' . self::ENGLISH_ONLY_NOTE . ')';
        }

        return $problems;
    }

    /**
     * What is wrong with the catalogue's header: the language, the content type, the number of plural forms and the review state.
     *
     * @return list<string> the problems, one sentence each; empty when the header is right
     */
    private function headerProblems(PoFile $catalogue, string $locale): array
    {
        $headers = $catalogue->headers;
        $problems = [];
        if (($headers['Language'] ?? '') !== $locale) {
            $problems[] = 'the header says the language is "' . self::shorten($headers['Language'] ?? '') . '", not ' . $locale;
        }
        if (($headers['Content-Type'] ?? '') !== 'text/plain; charset=UTF-8') {
            $problems[] = 'the header\'s Content-Type is not "text/plain; charset=UTF-8"';
        }
        $forms = preg_match('/nplurals\s*=\s*(\d+)/', $headers['Plural-Forms'] ?? '', $match) === 1 ? (int) $match[1] : null;
        if ($forms !== PluralRules::count($locale)) {
            $problems[] = 'the header\'s Plural-Forms should have nplurals=' . PluralRules::count($locale);
        }
        if (!in_array($headers['X-Idno-Review'] ?? '', ['machine', 'reviewed'], true)) {
            $problems[] = 'the header\'s X-Idno-Review is not "machine" or "reviewed"';
        }

        return $problems;
    }

    /**
     * Whether a translation's placeholders are the source's: the same conversions in the same order, or numbered (`%2$s`), each argument once.
     *
     * @param list<array{arg: ?int, conversion: string, text: string}> $source the placeholders of the source
     * @param list<array{arg: ?int, conversion: string, text: string}> $text the placeholders of the translation
     */
    private static function placeholdersFit(array $source, array $text): bool
    {
        if (count($source) !== count($text)) {
            return false;
        }
        if ($source === []) {
            return true;
        }
        $numbered = static fn (array $specs): int => count(array_filter($specs, static fn (array $spec): bool => $spec['arg'] !== null));
        $sourceNumbered = $numbered($source);
        $textNumbered = $numbered($text);
        if (($textNumbered !== 0 && $textNumbered !== count($text)) || ($sourceNumbered !== 0 && $sourceNumbered !== count($source))) {
            // A mix is read as the source reads it or not at all
            return array_column($source, 'text') === array_column($text, 'text');
        }
        $order = static function (array $specs) {
            // The conversion of each argument, 1 upwards, when every argument is named once; null when not
            $byArg = [];
            foreach ($specs as $spec) {
                if (isset($byArg[$spec['arg']])) {
                    return null;
                }
                $byArg[$spec['arg']] = $spec['conversion'];
            }
            ksort($byArg);

            return array_keys($byArg) === range(1, count($specs)) ? array_values($byArg) : null;
        };
        $conversions = static fn (array $specs): array => array_column($specs, 'conversion');

        if ($sourceNumbered === 0 && $textNumbered === 0) {
            return $conversions($source) === $conversions($text);
        }
        if ($sourceNumbered === 0) {
            return $order($text) === $conversions($source);
        }
        if ($textNumbered === 0) {
            return $order($source) === $conversions($text);
        }
        $pairs = static function (array $specs): array {
            $pairs = array_map(static fn (array $spec): string => $spec['arg'] . ':' . $spec['conversion'], $specs);
            sort($pairs);

            return $pairs;
        };

        return $pairs($source) === $pairs($text);
    }

    /**
     * The placeholders written out for a problem sentence, or `none`.
     *
     * @param list<array{arg: ?int, conversion: string, text: string}> $specs the placeholders to list
     */
    private static function listSpecs(array $specs): string
    {
        return $specs === [] ? 'none' : implode(' ', array_column($specs, 'text'));
    }

    /**
     * The tags (sorted), the entities and the `<` and `>` that belong to no tag, of a text.
     *
     * @return array{tags: list<string>, entities: list<string>, lt: int, gt: int} the sorted tags, the entities, and how many `<` and `>` are left over
     */
    private static function markup(string $text): array
    {
        preg_match_all(self::TAG, $text, $tags);
        $rest = preg_replace(self::TAG, '', $text) ?? $text;
        preg_match_all(self::ENTITY, $rest, $entities);
        $tagList = $tags[0];
        sort($tagList);

        return ['tags' => $tagList, 'entities' => $entities[0], 'lt' => substr_count($rest, '<'), 'gt' => substr_count($rest, '>')];
    }

    /**
     * The tags written out for a problem sentence, shortened, or `none`.
     *
     * @param list<string> $tags the tags to list
     */
    private static function describeTags(array $tags): string
    {
        return $tags === [] ? 'none' : self::shorten(implode(' ', $tags), 120);
    }

    /**
     * Whether every entry of `$inner` (counted) is in `$outer`.
     *
     * @param list<string> $inner the entities of the translation
     * @param list<string> $outer the entities of the source
     */
    private static function contained(array $inner, array $outer): bool
    {
        $available = array_count_values($outer);
        foreach ($inner as $entity) {
            if (($available[$entity] ?? 0) < 1) {
                return false;
            }
            --$available[$entity];
        }

        return true;
    }

    /**
     * The invisible white space a text starts with and ends with.
     *
     * @return array{string, string} the leading white space and the trailing white space
     */
    private static function edges(string $text): array
    {
        // Every white space a person cannot see, in any script: the ideographic space, the no-break spaces, the zero-width ones.
        // A text that is not valid UTF-8 is skipped before this is asked; the byte patterns are the fallback.
        $invisible = ' \t\r\n\f\x0B\x{00A0}\x{0085}\x{2000}-\x{200B}\x{2028}\x{2029}\x{202F}\x{3000}\x{FEFF}';
        if (preg_match('/^[' . $invisible . ']*/u', $text, $start) === 1 && preg_match('/[' . $invisible . ']*$/u', $text, $end) === 1) {
            return [$start[0], $end[0]];
        }
        preg_match('/^[ \t\r\n\f\x0B]*/', $text, $start);
        preg_match('/[ \t\r\n\f\x0B]*$/', $text, $end);

        return [$start[0], $end[0]];
    }

    /** Whether the text has a letter once its placeholders, tags and entities are taken out: a text without one has nothing to translate. */
    private static function hasLetters(string $text): bool
    {
        foreach (PrintfFormat::parse($text)['specs'] as $spec) {
            $text = str_replace($spec['text'], '', $text);
        }
        $text = preg_replace([self::TAG, self::ENTITY], '', $text) ?? $text;

        return preg_match('/\p{L}/u', $text) !== 0;
    }

    /**
     * Whether every form of the entry is filled in.
     */
    private static function isTranslated(PoEntry $entry): bool
    {
        return $entry->translations !== [] && !in_array('', $entry->translations, true);
    }

    /**
     * What identifies an entry: its source text and its plural source text.
     */
    private static function key(PoEntry $entry): string
    {
        return $entry->msgid . "\0" . ($entry->msgidPlural ?? '');
    }

    /**
     * Whether the text is valid UTF-8.
     */
    private static function isUtf8(string $text): bool
    {
        return preg_match('//u', $text) === 1;
    }

    /**
     * The text with control characters turned to spaces and cut to the length, with `...` when it was cut.
     */
    private static function shorten(string $text, int $length = 60): string
    {
        $text = preg_replace('/[\x00-\x1f\x7f]+/', ' ', $text) ?? '';
        if (preg_match('/^.{0,' . $length . '}/su', $text, $match) === 1) {
            return $match[0] . (strlen($match[0]) < strlen($text) ? '...' : '');
        }

        return substr($text, 0, $length);
    }
}
