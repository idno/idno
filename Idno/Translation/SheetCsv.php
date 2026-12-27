<?php

declare(strict_types=1);

namespace Idno\Translation;

/**
 * The comma-separated file of the review sheet: written the way Excel, LibreOffice and Google Sheets open without asking (UTF-8 with a byte
 * order mark, every field quoted, CRLF), and read the way those programs save it again (a byte order mark or none, UTF-16 "Unicode text", CRLF, LF or CR,
 * a comma, a semicolon or a tab between fields, quotes or none, line breaks inside a quoted field). Pure: it knows nothing of catalogues.
 */
final class SheetCsv
{
    /** The characters a spreadsheet program starts a formula with (and a tab or a carriage return, which some read as one). */
    private const FORMULA_START = '/^\'*[=+\-@\t\r]/';

    /**
     * The text of a sheet file for $rows: every cell quoted, a byte order mark first, CRLF after each row.
     * Pass a cell that may hold user text through protect() first so a spreadsheet does not run it as a formula.
     *
     * @param list<list<string>> $rows the rows to write, each a list of cell texts; the first is normally the header
     */
    public static function write(array $rows): string
    {
        $out = "\xEF\xBB\xBF";
        foreach ($rows as $row) {
            $out .= implode(',', array_map(static fn (string $cell): string => '"' . str_replace('"', '""', $cell) . '"', $row)) . "\r\n";
        }

        return $out;
    }

    /**
     * The rows of a sheet as a person's program saved it; blank lines are dropped.
     *
     * @return list<list<string>> the rows, each a list of cell texts, in file order
     * @throws \InvalidArgumentException when the text is not valid UTF-8 (or UTF-16)
     */
    public static function read(string $text): array
    {
        if (str_starts_with($text, "\xFF\xFE") || str_starts_with($text, "\xFE\xFF")) {
            $text = mb_convert_encoding(substr($text, 2), 'UTF-8', str_starts_with($text, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
        } elseif (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }
        if (str_starts_with($text, "PK\x03\x04")) {
            throw new \InvalidArgumentException('This is a spreadsheet workbook (an Excel or LibreOffice file), not a CSV file. Open it and save it again as "CSV UTF-8".');
        }
        if (substr_count($text, "\0") * 10 > strlen($text)) {
            throw new \InvalidArgumentException('This looks like Unicode text saved without its marker, or not a text file at all. Save the sheet again as "CSV UTF-8".');
        }
        if (preg_match('//u', $text) !== 1) {
            throw new \InvalidArgumentException('The file is not UTF-8 text. Save the sheet again as "CSV UTF-8" (or as "Unicode text") and try again.');
        }

        $separator = self::separator($text);
        $rows = [];
        $row = [];
        $cell = '';
        $quoted = false;
        $wasQuoted = false;
        $length = strlen($text);
        for ($i = 0; $i < $length; ++$i) {
            $char = $text[$i];
            if ($quoted) {
                if ($char === '"') {
                    if (($text[$i + 1] ?? '') === '"') {
                        $cell .= '"';
                        ++$i;
                    } else {
                        $quoted = false;
                    }
                } else {
                    $cell .= $char;
                }
                continue;
            }
            if ($char === '"' && $cell === '' && !$wasQuoted) {
                $quoted = true;
                $wasQuoted = true;
            } elseif ($char === $separator) {
                $row[] = $cell;
                $cell = '';
                $wasQuoted = false;
            } elseif ($char === "\r" || $char === "\n") {
                if ($char === "\r" && ($text[$i + 1] ?? '') === "\n") {
                    ++$i;
                }
                $row[] = $cell;
                if ($row !== [''] && array_filter($row, static fn (string $value): bool => $value !== '') !== []) {
                    $rows[] = $row;
                }
                $row = [];
                $cell = '';
                $wasQuoted = false;
            } else {
                $cell .= $char;
            }
        }
        $row[] = $cell;
        if (array_filter($row, static fn (string $value): bool => $value !== '') !== []) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Writes a cell so that a spreadsheet program shows it as text and does not run it: one apostrophe in front of anything that starts
     * (after any apostrophes) with `=`, `+`, `-`, `@`, a tab or a carriage return.
     */
    public static function protect(string $cell): string
    {
        return preg_match(self::FORMULA_START, $cell) === 1 ? "'" . $cell : $cell;
    }

    /** Undoes `protect()` and nothing else: one apostrophe off a cell that has one in front of a formula start. */
    public static function unprotect(string $cell): string
    {
        return preg_match(self::FORMULA_START, $cell) === 1 && $cell[0] === "'" ? substr($cell, 1) : $cell;
    }

    /** The separator of the first line (outside quotes): a comma unless a semicolon or a tab is more common there. */
    private static function separator(string $text): string
    {
        $counts = [',' => 0, ';' => 0, "\t" => 0];
        $quoted = false;
        $length = strlen($text);
        for ($i = 0; $i < $length; ++$i) {
            $char = $text[$i];
            if ($char === '"') {
                $quoted = !$quoted;
            } elseif (!$quoted && ($char === "\n" || $char === "\r")) {
                break;
            } elseif (!$quoted && isset($counts[$char])) {
                ++$counts[$char];
            }
        }
        arsort($counts);

        return $counts[array_key_first($counts)] > 0 ? (string) array_key_first($counts) : ',';
    }
}
