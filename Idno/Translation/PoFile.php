<?php

declare(strict_types=1);

namespace Idno\Translation;

/**
 * A gettext `.po` catalogue read into its header and its entries. The reader the site uses at run time and the one
 * the translation tools use, so they cannot disagree about what a file says.
 *
 * What it reads: `msgctxt`, `msgid`, `msgid_plural`, `msgstr` and `msgstr[n]` (any number of digits) with continued
 * lines, escapes decoded with `stripcslashes()` as gettext writes them, and the comments of each entry (translator `# `,
 * extracted `#.`, references `#:`, flags `#,`). An obsolete entry (`#~`) is not an entry. The entry with an empty `msgid`
 * is the header. Reading never throws: a line it does not understand is skipped.
 */
final class PoFile
{
    /** A form number beyond this is not read (a hostile file asking for a list of a million forms). */
    private const MAX_FORM = 255;

    /**
     * @param array<string, string> $headers
     * @param list<PoEntry> $entries
     * @param list<string> $headerComments
     */
    public function __construct(
        public readonly array $headers,
        public readonly array $entries,
        public readonly array $headerComments = [],
    )
    {
    }

    public static function parse(string $text): self
    {
        $entries = [];
        $headers = [];
        $headerComments = [];
        $headerSeen = false;
        $entry = self::blank();
        $field = null;
        $flush = static function () use (&$entry, &$field, &$entries, &$headers, &$headerComments, &$headerSeen): void {
            if ($entry['id'] !== null) {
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
     * @return array{context: ?string, id: ?string, plural: ?string, strings: array<int, string>, flags: list<string>, references: list<string>, extracted: list<string>, translator: list<string>, hasString: bool}
     */
    private static function blank(): array
    {
        return ['context' => null, 'id' => null, 'plural' => null, 'strings' => [], 'flags' => [], 'references' => [], 'extracted' => [], 'translator' => [], 'hasString' => false];
    }

    /**
     * @param array<string, mixed> $entry
     * @param array{string, int} $field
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

        return stripcslashes(substr($line, 1, -1));
    }

    /**
     * @return array<string, string>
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
