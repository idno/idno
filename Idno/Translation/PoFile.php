<?php

declare(strict_types=1);

namespace Idno\Translation;

/**
 * A gettext `.po` catalogue read into its header and its entries. The reader the site uses at run time and the one
 * the translation tools use, so they cannot disagree about what a file says.
 *
 * What it reads: `msgctxt`, `msgid`, `msgid_plural`, `msgstr` and `msgstr[n]` (an entry with a form number above 5 is ignored) with continued
 * lines, the escapes gettext writes decoded (`\n`, `\t`, `\r`, `\a`, `\b`, `\f`, `\v`, `\"`, `\\`, octal `\303` and hex `\xC3` bytes; any other
 * backslash sequence stays literal, and so does one that would make a NUL byte), a leading UTF-8 byte order mark ignored, and the comments of each entry (translator `# `,
 * extracted `#.`, references `#:`, flags `#,`). An obsolete entry (`#~`) is not an entry. The entry with an empty `msgid`
 * is the header. Reading never throws: a line it does not understand is skipped.
 */
final class PoFile
{
    /** The largest form number an entry may have: more than any language in `PluralRules` has forms. An entry that names a larger one is ignored. */
    private const MAX_FORM = 5;

    /**
     * @param array<string, string> $headers        The header fields by name, such as `Language`
     * @param list<PoEntry>         $entries        The catalogue's entries, in file order
     * @param list<string>          $headerComments The comment lines above the header, without their `# `
     */
    public function __construct(
        public readonly array $headers,
        public readonly array $entries,
        public readonly array $headerComments = [],
    )
    {
    }

    /**
     * Reads the text of a `.po` file: `PoFile::parse(file_get_contents($path))`. A text that is empty or not a catalogue gives a file with no
     * headers and no entries.
     */
    public static function parse(string $text): self
    {
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }
        $entries = [];
        $headers = [];
        $headerComments = [];
        $headerSeen = false;
        $entry = self::blank();
        $field = null;
        $flush = static function () use (&$entry, &$field, &$entries, &$headers, &$headerComments, &$headerSeen): void {
            if ($entry['id'] !== null && !$entry['bad']) {
                $forms = [];
                if ($entry['strings'] !== []) {
                    for ($i = 0; $i <= max(array_keys($entry['strings'])); ++$i) {
                        $forms[] = $entry['strings'][$i] ?? '';
                    }
                }
                if ($entry['id'] === '' && $entry['context'] === null && $entry['plural'] === null && !$headerSeen) {
                    $headerSeen = true;
                    $headerComments = $entry['translator'];
                    $headers = self::headers($forms[0] ?? '');
                } else {
                    $entries[] = new PoEntry($entry['id'], $entry['plural'], $forms === [] ? [''] : $forms, $entry['context'], $entry['flags'], $entry['references'], $entry['extracted'], $entry['translator']);
                }
            }
            $entry = self::blank();
            $field = null;
        };

        foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                $flush();
                continue;
            }
            if (str_starts_with($line, '#~')) {
                $flush();
                continue;
            }
            if ($line[0] === '#') {
                if ($entry['hasString']) {
                    $flush();
                }
                $marker = $line[1] ?? '';
                $rest = substr($line, 2);
                if ($marker === ',') {
                    foreach (explode(',', $rest) as $flag) {
                        if (trim($flag) !== '') {
                            $entry['flags'][] = trim($flag);
                        }
                    }
                } elseif ($marker === ':') {
                    $entry['references'][] = trim($rest);
                } elseif ($marker === '.') {
                    $entry['extracted'][] = trim($rest);
                } elseif ($marker === ' ' || $marker === '') {
                    $entry['translator'][] = trim($rest);
                }
                continue;
            }
            if ($line[0] === '"') {
                $piece = self::quoted($line);
                if ($piece !== null && $field !== null) {
                    self::append($entry, $field, $piece);
                }
                continue;
            }
            if (preg_match('/^(msgctxt|msgid_plural|msgid|msgstr)(?:\[(\d{1,4})\])?\s*(".*")$/s', $line, $match) !== 1) {
                $field = null;
                continue;
            }
            $piece = self::quoted($match[3]);
            if ($piece === null) {
                $field = null;
                continue;
            }
            $keyword = $match[1];
            $index = isset($match[2]) && $match[2] !== '' ? (int) $match[2] : 0;
            if ($keyword === 'msgstr' && $index > self::MAX_FORM) {
                // A form no language has: the whole entry is ignored, as any malformed entry is
                $entry['bad'] = true;
                $field = null;
                continue;
            }
            if (($keyword === 'msgctxt' || $keyword === 'msgid') && $entry['hasString']) {
                $flush();
            }
            $field = $keyword === 'msgstr' ? ['msgstr', $index] : [$keyword, 0];
            if ($keyword === 'msgstr') {
                $entry['hasString'] = true;
            }
            self::append($entry, $field, $piece, true);
        }
        $flush();

        return new self($headers, $entries, $headerComments);
    }

    /**
     * An entry with nothing read into it yet.
     *
     * @return array{context: ?string, id: ?string, plural: ?string, strings: array<int, string>, flags: list<string>, references: list<string>, extracted: list<string>, translator: list<string>, hasString: bool, bad: bool} The working state of the entry being read, with each field empty
     */
    private static function blank(): array
    {
        return ['context' => null, 'id' => null, 'plural' => null, 'strings' => [], 'flags' => [], 'references' => [], 'extracted' => [], 'translator' => [], 'hasString' => false, 'bad' => false];
    }

    /**
     * Adds a piece of a quoted line to the field of the entry being read, or starts that field with it.
     *
     * @param array<string, mixed> $entry And what it has read so far (see blank()); changed in place
     * @param array{string, int}   $field The field the piece belongs to: its keyword (`msgctxt`, `msgid`, `msgid_plural` or `msgstr`) and the form number of a `msgstr`
     * @param string               $piece The decoded text of the line
     * @param bool                 $start True when the line begins the field and replaces what it had; false when it continues it
     */
    private static function append(array &$entry, array $field, string $piece, bool $start = false): void
    {
        [$keyword, $index] = $field;
        switch ($keyword) {
            case 'msgctxt':
                $entry['context'] = $start ? $piece : (string) $entry['context'] . $piece;
                break;
            case 'msgid':
                $entry['id'] = $start ? $piece : (string) $entry['id'] . $piece;
                break;
            case 'msgid_plural':
                $entry['plural'] = $start ? $piece : (string) $entry['plural'] . $piece;
                break;
            default:
                $entry['strings'][$index] = $start ? $piece : ($entry['strings'][$index] ?? '') . $piece;
        }
    }

    /** The text of a `"..."` line, its escapes decoded; null for a line that is not a quoted string. */
    private static function quoted(string $line): ?string
    {
        if (strlen($line) < 2 || $line[0] !== '"' || !str_ends_with($line, '"')) {
            return null;
        }

        // The escapes gettext writes (`msgcat --escape` writes non-ASCII bytes as octal); any other sequence stays as it is, and so does
        // one that would make a NUL byte (`\0` must never put a NUL into a page)
        return preg_replace_callback('/\\\\(?:([0-7]{1,3})|x([0-9A-Fa-f]{1,2})|(.))/s', static function (array $m): string {
            if (($m[1] ?? '') !== '') {
                $byte = octdec($m[1]);

                return $byte > 0 && $byte < 256 ? chr((int) $byte) : $m[0];
            }
            if (($m[2] ?? '') !== '') {
                $byte = hexdec($m[2]);

                return $byte > 0 ? chr((int) $byte) : $m[0];
            }

            return match ($m[3] ?? '') {
                'n' => "\n",
                't' => "\t",
                'r' => "\r",
                'a' => "\x07",
                'b' => "\x08",
                'f' => "\x0c",
                'v' => "\x0b",
                '"' => '"',
                '\\' => '\\',
                default => $m[0],
            };
        }, substr($line, 1, -1)) ?? '';
    }

    /**
     * The catalogue as a `.po` file: the header comments and header first, then the entries in order, each with its translator comments, extracted
     * comments, references and flags. A string is written on one line for each line break it holds, so a diff shows what changed. Reading the
     * result gives the catalogue back (obsolete entries and lines the reader skips are not part of it).
     */
    public function render(): string
    {
        $out = '';
        foreach ($this->headerComments as $comment) {
            $out .= $comment === '' ? "#\n" : '# ' . $comment . "\n";
        }
        $header = '';
        foreach ($this->headers as $name => $value) {
            $header .= $name . ': ' . $value . "\n";
        }
        $out .= self::field('msgid', '') . self::field('msgstr', $header) . "\n";
        foreach ($this->entries as $entry) {
            foreach ($entry->translatorComments as $comment) {
                $out .= $comment === '' ? "#\n" : '# ' . $comment . "\n";
            }
            foreach ($entry->extractedComments as $comment) {
                $out .= '#. ' . $comment . "\n";
            }
            foreach ($entry->references as $reference) {
                $out .= '#: ' . $reference . "\n";
            }
            if ($entry->flags !== []) {
                $out .= '#, ' . implode(', ', $entry->flags) . "\n";
            }
            if ($entry->context !== null) {
                $out .= self::field('msgctxt', $entry->context);
            }
            $out .= self::field('msgid', $entry->msgid);
            if ($entry->msgidPlural !== null) {
                $out .= self::field('msgid_plural', $entry->msgidPlural);
                foreach ($entry->translations === [] ? [''] : $entry->translations as $index => $translation) {
                    $out .= self::field('msgstr[' . $index . ']', $translation);
                }
            } else {
                $out .= self::field('msgstr', $entry->translations[0] ?? '');
            }
            $out .= "\n";
        }

        return $out;
    }

    /** A keyword and its string, one quoted line for each line break (the keyword's own line is empty when there is more than one). */
    private static function field(string $keyword, string $text): string
    {
        $lines = preg_split('/(?<=\n)/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($lines) <= 1) {
            return $keyword . ' "' . self::escape($text) . "\"\n";
        }
        $out = $keyword . " \"\"\n";
        foreach ($lines as $line) {
            $out .= '"' . self::escape($line) . "\"\n";
        }

        return $out;
    }

    /** The text as it goes between quotes: what `quoted()` reads back is the text as it was. */
    private static function escape(string $text): string
    {
        return preg_replace_callback('/[\\\\"\x00-\x1f]/', static fn (array $m): string => match ($m[0]) {
            '\\' => '\\\\',
            '"' => '\\"',
            "\n" => '\\n',
            "\t" => '\\t',
            "\r" => '\\r',
            "\x07" => '\\a',
            "\x08" => '\\b',
            "\x0c" => '\\f',
            "\x0b" => '\\v',
            default => sprintf('\\%03o', ord($m[0])),
        }, $text) ?? '';
    }

    /**
     * The fields of the header entry's text, one `Name: value` per line.
     *
     * @param  string $text The header's `msgstr`
     * @return array<string, string> The values by field name; the first of a repeated name wins
     */
    private static function headers(string $text): array
    {
        $headers = [];
        foreach (explode("\n", $text) as $line) {
            $colon = strpos($line, ':');
            if ($colon !== false && $colon > 0) {
                $name = trim(substr($line, 0, $colon));
                if ($name !== '' && !isset($headers[$name])) {
                    $headers[$name] = trim(substr($line, $colon + 1));
                }
            }
        }

        return $headers;
    }
}
