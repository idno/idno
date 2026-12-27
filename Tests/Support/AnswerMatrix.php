<?php

declare(strict_types=1);

namespace Tests\Support;

use Tests\Characterisation\SiteResponse;
use Tests\Templating\PageNormaliser;

/**
 * An access table: who is let into a set of addresses, asked by every kind of caller in every form of request, one line a cell in a text file
 * (`<key>: status=<status> type=<Content-Type> location=<redirect>`), compared on every run.
 *
 * The using class gives the cells (`matrixCells()`: each an array with its `key` and whatever the class needs to ask it), asks one
 * (`matrixAnswer()`, which builds its line with `matrixLine()`), and names its table and the table's first line. An answer that holds one of the
 * secrets the class seeded (`matrixNoteLeaks()`) fails the test.
 *
 * When a route is added: `IDNO_TEST_CAPTURE_GOLDENS=1 composer test -- <the test's file>` writes the table and fails naming it (refused when `CI` is
 * set). Review `git diff` of the table, then run the test again without it.
 */
trait AnswerMatrix
{
    /** @var array<string, true> the seeded secrets found in an answer, by cell and what */
    private array $matrixLeaks = [];

    /**
     * The cells, each with its `key` (`<form> <path> as <caller>`).
     *
     * @return list<array<string, string>> The cells to ask, each with its `key` and whatever the class needs to ask it.
     */
    abstract protected function matrixCells(): array;

    /**
     * Asks one cell and gives its line.
     *
     * @param array<string, string> $cell One of the cells matrixCells() gave.
     *
     * @return string The line for the table, as matrixLine() builds it.
     */
    abstract protected function matrixAnswer(array $cell): string;

    /** The path of the text file that holds the table. */
    abstract protected static function matrixFixture(): string;

    /** The first line of the table, a comment that names the test. */
    abstract protected static function matrixHeading(): string;

    /** Asks every cell and compares it with the table, or writes the table (with `IDNO_TEST_CAPTURE_GOLDENS`). */
    protected function runAnswerMatrix(): void
    {
        $capture = getenv('IDNO_TEST_CAPTURE_GOLDENS') === '1';
        if ($capture && !in_array((string) getenv('CI'), ['', '0'], true)) {
            $this->fail('IDNO_TEST_CAPTURE_GOLDENS is refused when CI is set: a table is captured by a person, on purpose.');
        }
        $answers = [];
        foreach ($this->matrixCells() as $cell) {
            $answers[$cell['key']] = $this->matrixAnswer($cell);
        }
        $this->assertSame([], array_keys($this->matrixLeaks), 'an answer holds a seeded secret');
        if ($capture) {
            $rows = array_map(static fn (string $key, string $line): string => $key . ': ' . $line, array_keys($answers), $answers);
            file_put_contents(static::matrixFixture(), static::matrixHeading() . "\n" . implode("\n", $rows) . "\n");
            $this->fail('IDNO_TEST_CAPTURE_GOLDENS: ' . count($answers) . ' cells were WRITTEN to ' . static::matrixFixture() . ', not compared. Review git diff, then run again without it.');
        }
        $this->assertSame([], self::matrixDifferences(self::matrixTable(), $answers), 'the answers differ from ' . basename(static::matrixFixture()));
    }

    /**
     * The line of one answer. The site's address in the redirect is `{site}`, and a `fwd` address (base64, the page to go to) is decoded.
     */
    protected function matrixLine(SiteResponse $r, string $base): string
    {
        $type = (string) ($r->lines('content-type')[0] ?? '');
        $location = (string) ($r->lines('location')[0] ?? '');
        if ($location !== '') {
            $location = PageNormaliser::normalise($location, $base);
            $location = (string) preg_replace_callback('/(\bfwd=)([A-Za-z0-9_,%-]+)/', static fn (array $m): string => $m[1] . '<' . PageNormaliser::normalise(\Idno\Core\Webservice::base64UrlDecode(urldecode($m[2])), $base) . '>', $location);
        }

        return 'status=' . $r->status . ' type=' . ($type === '' ? '-' : PageNormaliser::normalise($type, $base)) . ' location=' . ($location === '' ? '-' : $location);
    }

    /** Records the seeded secrets an answer holds (the using class finds them); the run fails when there is any. @param list<string> $found */
    protected function matrixNoteLeaks(string $key, array $found): void
    {
        foreach ($found as $what) {
            $this->matrixLeaks[$key . ': ' . $what] = true;
        }
    }

    /** @return array<string, string> the table's lines by key */
    private static function matrixTable(): array
    {
        $table = [];
        foreach (is_file(static::matrixFixture()) ? file(static::matrixFixture(), FILE_IGNORE_NEW_LINES) ?: [] : [] as $row) {
            if ($row !== '' && $row[0] !== '#') {
                [$key, $line] = explode(': ', $row, 2) + [1 => ''];
                $table[$key] = $line;
            }
        }

        return $table;
    }

    /**
     * Each field a cell answers differently from its line, each cell with no line and each line no cell uses.
     *
     * @param array<string, string> $table The lines of the stored table, by key.
     * @param array<string, string> $answers The lines the cells answered now, by key.
     *
     * @return list<string> One sentence for each difference; empty when the answers match the table.
     */
    private static function matrixDifferences(array $table, array $answers): array
    {
        $differences = [];
        foreach ($answers as $key => $line) {
            if (!isset($table[$key])) {
                $differences[] = $key . ': has no line in the table; answered ' . $line;
                continue;
            }
            $was = self::matrixFields($table[$key]);
            $now = self::matrixFields($line);
            foreach (array_unique([...array_keys($was), ...array_keys($now)]) as $field) {
                if (($was[$field] ?? null) !== ($now[$field] ?? null)) {
                    $differences[] = $key . ': ' . $field . ' is ' . ($was[$field] ?? '(none)') . ' in the table, ' . ($now[$field] ?? '(none)') . ' now';
                }
            }
        }
        foreach (array_keys(array_diff_key($table, $answers)) as $key) {
            $differences[] = $key . ': is in the table and no cell asks it (delete the line)';
        }

        return $differences;
    }

    /**
     * Splits a line of the table into its `status`, `type` and `location` fields, by name.
     *
     * @return array<string, string> The value of each field, by field name.
     */
    private static function matrixFields(string $line): array
    {
        $fields = [];
        foreach (preg_split('/ (?=(?:status|type|location)=)/', $line) ?: [] as $part) {
            [$name, $value] = explode('=', $part, 2) + [1 => ''];
            $fields[$name] = $value;
        }

        return $fields;
    }
}
