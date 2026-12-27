<?php

declare(strict_types=1);

namespace Idno\Translation;

/**
 * A language's catalogues as a spreadsheet that someone who is not a developer can read, correct and send back, and the reading back of that
 * sheet. One row for each string (each form of a counted one), the English beside the translation as it stands, a note on where the string
 * appears and what its placeholders stand for, and an empty column for the correction.
 *
 * A row is named by `Row`, `r` and the first ten characters of `sha1(domain, msgid, msgid_plural, form)`, so the same English in two places is two rows
 * and a row survives being sorted, deleted or moved. The import is for a returned sheet, which is untrusted: it takes a correction only for a
 * string the catalogue already has (matched by `Row`, with the English still the same), never adds or changes a source string, runs every
 * correction through `CatalogueCheck::checkEntry()` and reports every row it does not take; the rest are taken. It never changes the review mark.
 */
final class ReviewSheet
{
    /**
     * Where a string appears: the first matching path prefix of its first reference (a plugin's references start with `IdnoPlugins/<Name>/`).
     * The sheet is sorted by these, in this order, so a pass over one area uses one vocabulary.
     *
     * @var array<string, string>
     */
    public const AREAS = [
        'Idno/Install/' => 'The installer',
        'IdnoPlugins/ActivityPub/' => 'Following and being followed from other sites (ActivityPub)',
        'IdnoPlugins/Checkin/' => 'Check-ins',
        'IdnoPlugins/Event/' => 'Events',
        'IdnoPlugins/HomepageTypes/' => 'Home page choices',
        'IdnoPlugins/IndiePub/' => 'Posting from other apps (IndiePub)',
        'IdnoPlugins/Like/' => 'Likes',
        'IdnoPlugins/Media/' => 'Audio and video',
        'IdnoPlugins/Photo/' => 'Photos',
        'IdnoPlugins/StaticPages/' => 'Static pages',
        'IdnoPlugins/Status/' => 'Status updates',
        'IdnoPlugins/Styles/' => 'Site styles',
        'IdnoPlugins/Text/' => 'Articles',
        'IdnoPlugins/Webhooks/' => 'Webhooks',
        'templates/email' => 'Emails',
        'templates/default/forms/input/richtext' => 'The post editor',
        'templates/default/admin/' => 'Site administration',
        'templates/classic/admin/' => 'Site administration',
        'Idno/Http/Controller/Admin/' => 'Site administration',
        'templates/default/account/' => 'Your account and settings',
        'templates/classic/account/' => 'Your account and settings',
        'Idno/Http/Controller/Account/' => 'Your account and settings',
        'templates/default/activitypub/' => 'Following and being followed from other sites (ActivityPub)',
        'templates/classic/activitypub/' => 'Following and being followed from other sites (ActivityPub)',
        'templates/default/webhooks/' => 'Webhooks',
        'templates/classic/webhooks/' => 'Webhooks',
        'templates/default/styles/' => 'Site styles',
        'templates/classic/styles/' => 'Site styles',
        'templates/default/staticpages/' => 'Static pages',
        'templates/classic/staticpages/' => 'Static pages',
        'templates/default/homepagetypes/' => 'Home page choices',
        'templates/classic/homepagetypes/' => 'Home page choices',
        'templates/default/forms/' => 'Forms',
        'templates/classic/forms/' => 'Forms',
        'templates/default/entity/' => 'Posts and comments',
        'templates/classic/entity/' => 'Posts and comments',
        'templates/markdown/' => 'Posts and comments',
        'templates/default/content/' => 'Posts and comments',
        'templates/classic/content/' => 'Posts and comments',
        'templates/default/shell' => 'The frame of every page',
        'templates/classic/shell' => 'The frame of every page',
        'templates/default/pages/' => 'Error pages and small pages',
        'templates/classic/pages/' => 'Error pages and small pages',
        'Idno/Core/Time.php' => 'Dates and times',
        'Idno/Http/Controller/' => 'Messages from the site',
        'Idno/Legacy/' => 'Messages from the site',
    ];

    /** The area a string gets when none of AREAS matches its reference. */
    public const ELSEWHERE = 'Elsewhere on the site';

    /** The largest sheet the import reads, in bytes: a sheet with every string and its context is about one megabyte. */
    public const MAX_BYTES = 8 * 1024 * 1024;

    /** The longest correction the import takes for one string, in characters. */
    private const MAX_CORRECTION = 20000;

    /** In front of every row's number so that no program reads it as a number (`0137664855`, `19179950e1`). */
    private const ID_PREFIX = 'r';

    private const ID_LENGTH = 10;

    /** The most refusals the import lists one by one. */
    private const MAX_REPORTED = 50;

    /**
     * @param CatalogueCheck $check judges each correction on import, so a sheet cannot put a broken string into a catalogue
     */
    public function __construct(private readonly CatalogueCheck $check)
    {
    }

    /**
     * The sheet of a locale as the text of a CSV file. With `$context`, each row also carries the lines of the code around the string.
     *
     * @param list<CatalogueDomain> $domains The bodies of strings (the core and each bundled plugin) whose strings the sheet lists
     * @param string $locale The language the sheet is for, such as `sw_KE`
     * @param bool $context Whether each row also carries the lines of code around the string
     *
     * @return string The CSV text
     */
    public function export(array $domains, string $locale, bool $context = false): string
    {
        $header = ['Row', 'Where it appears', 'English', (SiteLanguages::LOCALES[$locale] ?? $locale) . ' now', 'Your correction', 'Comment', 'Form', 'Notes', 'File'];
        if ($context) {
            $header[] = 'Context';
        }
        $areaOrder = array_flip([...array_values(array_unique(array_values(self::AREAS))), self::ELSEWHERE]);

        $sorted = [];
        $lines = [];
        foreach ($domains as $domain) {
            $current = $this->entries($domain->catalogue($locale));
            foreach ($this->entries($domain->template) as $entry) {
                $now = $current[self::key($entry)] ?? null;
                [$file, $line] = self::reference($domain, $entry);
                $area = self::area($file);
                $forms = $entry->msgidPlural === null ? 1 : PluralRules::count($locale);
                for ($form = 0; $form < $forms; ++$form) {
                    $row = [
                        self::id($domain, $entry, $entry->msgidPlural === null ? null : $form),
                        $area,
                        self::english($entry, $form, $forms),
                        $now?->translations[$form] ?? '',
                        '',
                        '',
                        $entry->msgidPlural === null ? '' : self::formName($locale, $form, $forms),
                        self::notes($entry),
                        $file === '' ? '' : $file . ($line > 0 ? ':' . $line : ''),
                    ];
                    if ($context) {
                        $row[] = $file === '' || $line < 1 ? '' : $this->context($domain, $file, $line, $lines);
                    }
                    $sorted[] = [$areaOrder[$area] ?? PHP_INT_MAX, count($sorted), array_map(SheetCsv::protect(...), $row)];
                }
            }
        }
        usort($sorted, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return SheetCsv::write([array_map(SheetCsv::protect(...), $header), ...array_map(static fn (array $row): array => $row[2], $sorted)]);
    }

    /**
     * Reads a returned sheet and writes the corrections it holds into the catalogues of the locale. This changes the `.po` files:
     * each catalogue that takes at least one correction is rewritten, and a catalogue that does not exist yet is created from its template.
     *
     * @param list<CatalogueDomain> $domains The bodies of strings (the core and each bundled plugin) whose catalogues may take corrections
     * @param string $locale The language the sheet is for, such as `sw_KE`
     * @param string $csv The returned sheet, as CSV text
     * @param list<string> $sameAsEnglish the strings this language may translate as themselves
     * @return array{applied: int, refused: list<string>} the rows taken, and one plain sentence for each row (or counted string) that was not
     * @throws \InvalidArgumentException when the file is not a sheet at all (too large, not UTF-8, no `Row`, `English` and `Your correction` columns)
     */
    public function import(array $domains, string $locale, string $csv, array $sameAsEnglish = []): array
    {
        if (strlen($csv) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('The sheet is too large (more than ' . (self::MAX_BYTES / 1048576) . ' MB): it is not one of ours, or it holds something other than the sheet.');
        }
        $rows = SheetCsv::read($csv);
        $columns = null;
        $first = 0;
        $headerCells = [];
        foreach (array_slice($rows, 0, 10, true) as $at => $row) {
            $names = array_map(static fn (string $name): string => strtolower(trim($name)), $row);
            $found = ['row' => array_search('row', $names, true), 'english' => array_search('english', $names, true), 'correction' => array_search('your correction', $names, true)];
            if (!in_array(false, $found, true)) {
                $columns = $found;
                $first = $at + 1;
                $headerCells = $row;
                break;
            }
        }
        if ($columns === null) {
            throw new \InvalidArgumentException('This does not look like the review sheet: it needs the columns "Row", "English" and "Your correction" in its first rows.');
        }

        $expected = SiteLanguages::LOCALES[$locale] ?? $locale;
        foreach ($headerCells as $cell) {
            if (preg_match('/^(.*\S)\s+now$/iu', trim($cell), $match) === 1 && !in_array(mb_strtolower(trim($match[1])), [mb_strtolower($expected), mb_strtolower($locale)], true)) {
                throw new \InvalidArgumentException('This sheet is for ' . self::clean(trim($match[1])) . ', and you are reading it into ' . self::clean($expected) . ' (' . $locale . '). Nothing was changed: check that the sheet and the language are the same.');
            }
        }

        $index = $this->index($domains, $locale);
        $refused = [];
        $pending = [];
        $seen = [];
        for ($at = $first; $at < count($rows); ++$at) {
            $cells = $rows[$at];
            $number = $at + 1;
            $correction = $this->cleanCorrection($cells[$columns['correction']] ?? '');
            if ($correction === '') {
                continue;
            }
            $label = 'Row ' . $number . ' ("' . self::shorten(SheetCsv::unprotect($cells[$columns['english']] ?? '')) . '")';
            $id = self::cleanId($cells[$columns['row']] ?? '');
            if ($id === '') {
                $refused[] = $label . ': not applied, because the row has no number in its "Row" column.';
                continue;
            }
            $target = $index[$id] ?? null;
            if ($target === null) {
                $refused[] = $label . ': not applied, because the site has no such string (the English may have changed since this sheet was made, or the "Row" cell was altered).';
                continue;
            }
            if ($target === false) {
                $refused[] = $label . ': not applied, because its "Row" number belongs to more than one string.';
                continue;
            }
            if (isset($seen[$id])) {
                $refused[] = $label . ': not applied, because the sheet has this row twice (the first one was used).';
                continue;
            }
            $seen[$id] = true;
            $english = SheetCsv::unprotect($cells[$columns['english']] ?? '');
            if (!in_array(self::same($target['english']), [self::same($english), self::same(self::stripApostrophe($english))], true)) {
                $refused[] = $label . ': not applied, because the English in this row is not the English of the site (do not change the English column).';
                continue;
            }
            if (mb_strlen($correction) > self::MAX_CORRECTION) {
                $refused[] = $label . ': not applied, because the correction is far too long.';
                continue;
            }
            $visible = str_replace(str_contains($target['english'], "\t") ? ["\n", "\t"] : ["\n"], '', $correction);
            if (preg_match('/[\p{Cc}\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $visible) === 1) {
                $refused[] = $label . ': not applied, because the correction holds a character that cannot be seen or typed (a control or text-direction character); retype it.';
                continue;
            }
            $pending[$target['domain']][$target['key']]['entry'] = $target['entry'];
            $pending[$target['domain']][$target['key']]['rows'][$target['form']] = [$number, $this->fitEdges($correction, $target['english']), $label];
        }

        $applied = 0;
        foreach ($pending as $domainAt => $entries) {
            $domain = $domains[$domainAt];
            $file = $domain->catalogue($locale);
            $template = PoFile::parse((string) file_get_contents($domain->template));
            $catalogue = is_file($file) ? PoFile::parse((string) file_get_contents($file)) : (new CatalogueMerge())->merge($template, null, $locale);
            $changed = false;
            $result = [];
            $placed = [];
            foreach ($entries as $key => $found) {
                $entry = $found['entry'];
                $current = null;
                foreach ($catalogue->entries as $position => $one) {
                    if ($one->context === null && self::key($one) === $key) {
                        $current = $position;
                        break;
                    }
                }
                $before = $current === null ? null : $catalogue->entries[$current];
                $forms = $entry->msgidPlural === null ? [''] : array_fill(0, max(PluralRules::count($locale), count($before?->translations ?? [])), '');
                foreach ($before?->translations ?? [] as $form => $text) {
                    $forms[$form] = $text;
                }
                $was = $forms;
                foreach ($found['rows'] as $form => [, $text]) {
                    $forms[$form] = $text;
                }
                $names = array_map(static fn (array $row): int => $row[0], $found['rows']);
                sort($names);
                $label = (count($names) === 1 ? 'Row ' : 'Rows ') . implode(' and ', $names) . ' ("' . self::shorten($entry->msgid) . '")';
                $problems = $this->check->checkEntry($entry, new PoEntry($entry->msgid, $entry->msgidPlural, $forms), $locale, $sameAsEnglish);
                if ($problems !== []) {
                    $refused[] = $label . ': not applied. The correction ' . implode('; ', array_map(static fn (string $problem): string => rtrim($problem, '.'), $problems)) . '.';
                    continue;
                }
                if ($forms === $was && $before !== null && !$before->isFuzzy()) {
                    continue;
                }
                $flags = array_values(array_filter($before?->flags ?? $entry->flags, static fn (string $flag): bool => $flag !== 'fuzzy'));
                $made = new PoEntry($entry->msgid, $entry->msgidPlural, $forms, null, $flags, $before?->references ?? $entry->references, $before?->extractedComments ?? $entry->extractedComments, $before?->translatorComments ?? []);
                if ($current === null) {
                    $placed[] = $made;
                } else {
                    $result[$current] = $made;
                }
                $applied += count($found['rows']);
                $changed = true;
            }
            if ($changed) {
                $all = [];
                foreach ($catalogue->entries as $position => $one) {
                    $all[] = $result[$position] ?? $one;
                }
                $this->write($file, (new PoFile($catalogue->headers, [...$all, ...$placed], $catalogue->headerComments))->render());
            }
        }

        if (count($refused) > self::MAX_REPORTED) {
            $more = count($refused) - self::MAX_REPORTED;
            $refused = [...array_slice($refused, 0, self::MAX_REPORTED), 'and ' . $more . ' more rows were not taken (the list is cut here).'];
        }

        return ['applied' => $applied, 'refused' => $refused];
    }

    /**
     * Every row the sheet of a locale holds, by its `Row`: the string, its form and the English of that row; false for a `Row` two strings share.
     *
     * @param list<CatalogueDomain> $domains The bodies of strings to list
     * @param string $locale The language the sheet is for; it sets how many forms a counted string has
     * @return array<string, array{domain: int, key: string, entry: PoEntry, form: int, english: string}|false> Each `Row` id => the string's position in $domains, its key,
     *         entry, form and English; false for an id that two strings share
     */
    private function index(array $domains, string $locale): array
    {
        $index = [];
        foreach ($domains as $at => $domain) {
            foreach ($this->entries($domain->template) as $entry) {
                $forms = $entry->msgidPlural === null ? 1 : PluralRules::count($locale);
                for ($form = 0; $form < $forms; ++$form) {
                    $id = self::id($domain, $entry, $entry->msgidPlural === null ? null : $form);
                    $index[$id] = isset($index[$id]) ? false : ['domain' => $at, 'key' => self::key($entry), 'entry' => $entry, 'form' => $form, 'english' => self::english($entry, $form, $forms)];
                }
            }
        }

        return $index;
    }

    /**
     * The entries of a `.po` or `.pot` file that the site looks up (no message context), by their key; none when the file is missing.
     *
     * @param string $file The path of the file to read
     *
     * @return array<string, PoEntry> The entries, each under its key (`key()`); empty when the file is missing
     */
    private function entries(string $file): array
    {
        $entries = [];
        if (is_file($file)) {
            foreach (PoFile::parse((string) file_get_contents($file))->entries as $entry) {
                if ($entry->context === null && $entry->msgid !== '') {
                    $entries[self::key($entry)] ??= $entry;
                }
            }
        }

        return $entries;
    }

    /**
     * The key under which a string is looked up: its English text and its plural English text.
     *
     * @param PoEntry $entry The catalogue entry
     */
    private static function key(PoEntry $entry): string
    {
        return $entry->msgid . "\0" . ($entry->msgidPlural ?? '');
    }

    /**
     * The `Row` id of one form of a string: a fixed prefix and a hash of its domain, English text and form number.
     *
     * @param CatalogueDomain $domain The body of strings the entry is in
     * @param PoEntry $entry The catalogue entry
     * @param int|null $form The plural form's number, or null for a string that has no plural
     */
    private static function id(CatalogueDomain $domain, PoEntry $entry, ?int $form): string
    {
        return self::ID_PREFIX . substr(sha1($domain->domain . "\0" . $entry->msgid . "\0" . ($entry->msgidPlural ?? '') . "\0" . ($form === null ? '' : (string) $form)), 0, self::ID_LENGTH);
    }

    /** What a program may have done to a `Row` cell: an apostrophe in front, capitals, spaces. */
    private static function cleanId(string $cell): string
    {
        $trim = static fn (string $text): string => (string) preg_replace('/^[\s\x{00A0}\x{200B}\x{FEFF}]+|[\s\x{00A0}\x{200B}\x{FEFF}]+$/u', '', $text);

        return strtolower($trim(self::stripApostrophe(SheetCsv::unprotect($trim($cell)))));
    }

    /**
     * Removes one apostrophe a spreadsheet program put in front of a cell, if there is one.
     *
     * @param string $text The cell's text
     */
    private static function stripApostrophe(string $text): string
    {
        return str_starts_with($text, "'") ? substr($text, 1) : $text;
    }

    /** The English of a row: a counted string's first form is the singular unless the language has one form only. */
    private static function english(PoEntry $entry, int $form, int $forms): string
    {
        return $entry->msgidPlural === null || ($form === 0 && $forms > 1) ? $entry->msgid : $entry->msgidPlural;
    }

    /**
     * Words that tell a translator which number a form of a counted string is for.
     *
     * @param string $locale The language
     * @param int $form The form's number, from 0
     * @param int $forms How many forms the language has
     */
    private static function formName(string $locale, int $form, int $forms): string
    {
        if ($forms === 1) {
            return 'for any number';
        }
        if ($forms === 2) {
            return $form === 0 ? (PluralRules::index($locale, 0) === 0 ? 'for one (1) or none (0)' : 'for one (1)') : 'for more than one';
        }

        return 'form ' . ($form + 1) . ' of ' . $forms;
    }

    /**
     * The first reference of an entry as the file the developers would open (a plugin's qualified with its folder), and its line.
     *
     * @param CatalogueDomain $domain The body of strings the entry is in; its prefix qualifies a plugin's file
     * @param PoEntry $entry The catalogue entry
     *
     * @return array{string, int} The file (empty when the entry has no reference) and the line (0 when none)
     */
    private static function reference(CatalogueDomain $domain, PoEntry $entry): array
    {
        $first = preg_split('/\s+/', trim($entry->references[0] ?? ''))[0] ?? '';
        if ($first === '') {
            return ['', 0];
        }
        $line = preg_match('/^(.*):(\d+)$/', $first, $match) === 1 ? [$match[1], (int) $match[2]] : [$first, 0];
        $path = preg_replace('~^(?:\./)+~', '', $line[0]) ?? $line[0];

        return [$domain->referencePrefix . $path, $line[1]];
    }

    /**
     * The part of the product a file belongs to, as the sheet names it.
     *
     * @param string $file The reference file, as `reference()` gives it
     *
     * @return string The area's description, or the "elsewhere" label when no area matches
     */
    private static function area(string $file): string
    {
        foreach (self::AREAS as $prefix => $description) {
            if (str_starts_with($file, $prefix)) {
                return $description;
            }
        }

        return self::ELSEWHERE;
    }

    /** What a translator needs to know about a string besides its English: the developers' hint, what each placeholder is, and what must stay. */
    private static function notes(PoEntry $entry): string
    {
        $notes = [];
        foreach ($entry->extractedComments as $comment) {
            $notes[] = trim((string) preg_replace('/^translators:\s*/i', '', $comment));
        }
        $texts = [$entry->msgid, ...($entry->msgidPlural === null ? [] : [$entry->msgidPlural])];
        $seen = [];
        foreach ($texts as $text) {
            foreach (PrintfFormat::parse($text)['specs'] as $spec) {
                if (!isset($seen[$spec['text']])) {
                    $seen[$spec['text']] = true;
                    $stands = match ($spec['conversion']) {
                        's' => 'text, such as a name or an address',
                        'c' => 'a single character',
                        default => $entry->msgidPlural !== null ? 'the number' : 'a number',
                    };
                    $notes[] = $spec['text'] . ' will be replaced by ' . $stands . ': keep it as it is.';
                }
            }
        }
        foreach ($texts as $text) {
            if (preg_match('/<\/?[A-Za-z][^<>]*>/', $text) === 1) {
                $notes[] = 'Keep the tags (the parts between < and >) exactly as they are; translate only the words around them.';
                break;
            }
        }
        foreach ($texts as $text) {
            if (preg_match('/&(?:#[0-9]+|#[xX][0-9A-Fa-f]+|[A-Za-z][A-Za-z0-9]*);/', $text) === 1) {
                $notes[] = 'Keep codes such as &amp; as they are.';
                break;
            }
        }
        if (str_contains($entry->msgid, "\n")) {
            $notes[] = 'Keep the line breaks.';
        }

        return implode("\n", array_filter($notes, static fn (string $note): bool => $note !== ''));
    }

    /**
     * The code around a reference, three lines, so a translator sees the words next to the string. Only files of the project (the folder that holds
     * the `languages` folder) are read, and only small ones.
     *
     * @param array<string, list<string>> $files lines of the files read so far
     */
    private function context(CatalogueDomain $domain, string $file, int $line, array &$files): string
    {
        $base = realpath(dirname($domain->directory));
        $relative = substr($file, strlen($domain->referencePrefix));
        $path = $base === false ? false : realpath($base . '/' . $relative);
        if ($path === false || !str_starts_with($path, $base . '/') || !is_file($path) || filesize($path) > 2 * 1048576) {
            return '';
        }
        $files[$path] ??= preg_split('/\r\n|\n|\r/', (string) file_get_contents($path)) ?: [];
        $shown = [];
        foreach (array_slice($files[$path], max(0, $line - 2), 3) as $text) {
            $shown[] = mb_substr(trim($text), 0, 160);
        }

        return implode("\n", $shown);
    }

    /** A correction as the catalogue keeps it: Windows line ends made plain, a formula's apostrophe taken off, smart quotes inside a tag made straight again. */
    private function cleanCorrection(string $cell): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", SheetCsv::unprotect($cell));
        $text = preg_replace_callback('/<\/?[A-Za-z][^<>]*>/', static fn (array $tag): string => strtr($tag[0], ["\u{201C}" => '"', "\u{201D}" => '"', "\u{201E}" => '"', "\u{2018}" => "'", "\u{2019}" => "'", "\u{201A}" => "'"]), $text) ?? $text;

        return preg_match('/^[\s\x{00A0}\x{200B}\x{FEFF}\0]*$/u', $text) === 1 ? '' : $text;
    }

    /** The correction with the white space at its ends made the English's: a person cannot see a trailing space, and the checks insist on it. */
    private function fitEdges(string $correction, string $english): string
    {
        preg_match('/^[ \t\r\n\f\x0B]*/', $english, $start);
        preg_match('/[ \t\r\n\f\x0B]*$/', $english, $end);

        return $start[0] . preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $correction) . $end[0];
    }

    /** English as a program may have left it (smart quotes, a no-break space, an ellipsis, doubled spaces), for comparing a row's English with the site's. */
    private static function same(string $text): string
    {
        $text = strtr($text, ["\u{201C}" => '"', "\u{201D}" => '"', "\u{201E}" => '"', "\u{2018}" => "'", "\u{2019}" => "'", "\u{201A}" => "'", "\u{2026}" => '...', "\u{00A0}" => ' ']);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** Text from a sheet as it may be shown on a terminal: no control, format or line-separator character. */
    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $text));
    }

    /**
     * Cleans a text and cuts it to 40 characters, adding `...` when it was longer.
     *
     * @param string $text The text from a sheet
     */
    private static function shorten(string $text): string
    {
        $text = self::clean($text);

        return mb_strlen($text) > 40 ? mb_substr($text, 0, 40) . '...' : $text;
    }

    /**
     * Writes a file through a temporary file in the same folder and renames it over the target, making the folder when it is missing.
     *
     * @param string $file The path to write
     * @param string $text The new contents
     *
     * @throws \RuntimeException when the folder cannot be made or the file cannot be written
     */
    private function write(string $file, string $text): void
    {
        $directory = dirname($file);
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create the folder ' . $directory);
        }
        $temporary = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($temporary, $text) === false) {
            throw new \RuntimeException('Cannot write ' . $file);
        }
        chmod($temporary, is_file($file) ? fileperms($file) & 0777 : 0644);
        if (!rename($temporary, $file)) {
            @unlink($temporary);
            throw new \RuntimeException('Cannot write ' . $file);
        }
    }
}
