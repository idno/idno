<?php

declare(strict_types=1);

namespace Tests\Unit\Translation;

use Idno\Translation\CatalogueCheck;
use Idno\Translation\CatalogueDomain;
use Idno\Translation\PoEntry;
use Idno\Translation\PoFile;
use Idno\Translation\ReviewSheet;
use Idno\Translation\SheetCsv;
use Idno\Translation\SiteLanguages;
use PHPUnit\Framework\TestCase;

/**
 * The sheet a translation reviewer corrects: what its rows say, which corrections are applied to the catalogues, and which are refused (a changed
 * English, a lost placeholder, a control character, a file that is not a sheet or is for another language).
 */
final class ReviewSheetTest extends TestCase
{
    private string $root;

    /**
     * Writes a small tree of source and German catalogues, a plugin's catalogue and an email template, in a temporary directory.
     */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/idno-sheet-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/languages/source', 0777, true);
        mkdir($this->root . '/languages/de_DE/LC_MESSAGES', 0777, true);
        mkdir($this->root . '/IdnoPlugins/Foo/languages/de_DE/LC_MESSAGES', 0777, true);
        mkdir($this->root . '/templates/email', 0777, true);
        file_put_contents($this->root . '/templates/email/welcome.tpl.php', "<p>one</p>\n<p>two</p>\n<?= t('Welcome %s') ?>\n<p>four</p>\n<p>five</p>\n");

        $header = "msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\n";
        file_put_contents($this->root . '/languages/source/idno.pot', $header
            . "#: ./Idno/Thing.php:3\nmsgid \"Cancel\"\nmsgstr \"\"\n\n"
            . "#: ./templates/default/admin/users.html.twig:2\n#, php-format\nmsgid \"Save %s\"\nmsgstr \"\"\n\n"
            . "#. translators: the visitor's name\n#: ./templates/email/welcome.tpl.php:3\n#, php-format\nmsgid \"Welcome %s\"\nmsgstr \"\"\n\n"
            . "#: ./templates/email/link.tpl.php:1\n#, php-format\nmsgid \"Click <a href=\\\"%s\\\">here</a>\"\nmsgstr \"\"\n\n"
            . "#: ./Idno/Stars.php:9\n#, php-format\nmsgid \"%d star\"\nmsgid_plural \"%d stars\"\nmsgstr[0] \"\"\nmsgstr[1] \"\"\n\n"
            . "#: ./Idno/Mentions.php:9\n#, php-format\nmsgid \"@%s mentioned you\"\nmsgstr \"\"\n\n"
            . "#: ./Idno/Mentions.php:12\n#, php-format\nmsgid \"=%s\"\nmsgstr \"\"\n\n"
            . "#: ./Idno/Mentions.php:14\nmsgid \"Yes\"\nmsgstr \"\"\n\n"
        . "#: ./../../../../../../../etc/hosts:1\nmsgid \"Outside\"\nmsgstr \"\"\n");
        file_put_contents($this->root . '/IdnoPlugins/Foo/languages/foo.pot', $header
        . "#: ./templates/default/admin/x.html.twig:2\nmsgid \"Cancel\"\nmsgstr \"\"\n");

        $catalogue = "msgid \"\"\nmsgstr \"\"\n\"Language: de_DE\\n\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\"Plural-Forms: nplurals=2; plural=(n != 1);\\n\"\n\"X-Idno-Review: machine\\n\"\n\n";
        file_put_contents($this->root . '/languages/de_DE/LC_MESSAGES/idno.po', $catalogue
            . "#: ./Idno/Thing.php:3\nmsgid \"Cancel\"\nmsgstr \"Abbrechen\"\n\n"
        . "#: ./templates/default/admin/users.html.twig:2\n#, fuzzy, php-format\nmsgid \"Save %s\"\nmsgstr \"Sichern %s\"\n");
        file_put_contents($this->root . '/IdnoPlugins/Foo/languages/de_DE/LC_MESSAGES/foo.po', $catalogue
        . "msgid \"Cancel\"\nmsgstr \"Abbruch\"\n");
    }

    /**
     * Removes the temporary directory.
     */
    protected function tearDown(): void
    {
        $remove = static function (string $path) use (&$remove): void {
            if (is_dir($path)) {
                foreach (scandir($path) ?: [] as $entry) {
                    if ($entry !== '.' && $entry !== '..') {
                        $remove($path . '/' . $entry);
                    }
                }
                rmdir($path);
            } else {
                unlink($path);
            }
        };
        $remove($this->root);
    }

    /** @return list<CatalogueDomain> */
    private function domains(): array
    {
        return [
            new CatalogueDomain('idno', $this->root . '/languages/source/idno.pot', $this->root . '/languages', ''),
            new CatalogueDomain('foo', $this->root . '/IdnoPlugins/Foo/languages/foo.pot', $this->root . '/IdnoPlugins/Foo/languages', 'IdnoPlugins/Foo/'),
        ];
    }

    /**
     * The review sheet service, over the catalogue check.
     *
     * @return ReviewSheet The service.
     */
    private function sheet(): ReviewSheet
    {
        return new ReviewSheet(new CatalogueCheck());
    }

    /** @return list<list<string>> */
    /**
     * Reads a sheet's CSV into rows.
     *
     * @param string $csv The CSV text of a sheet.
     * @return list<list<string>> The rows, the header row first.
     */
    private function rows(string $csv): array
    {
        return SheetCsv::read($csv);
    }

    /** The row of a sheet (header row included in `$rows`) whose English is `$english`; `$nth` picks among rows that share it. */
    private function indexOf(array $rows, string $english, int $nth = 0): int
    {
        $column = array_search('English', $rows[0], true);
        $seen = 0;
        foreach ($rows as $index => $row) {
            if ($index > 0 && ltrim($row[$column], "'") === $english) {
                if ($seen++ === $nth) {
                    return $index;
                }
            }
        }
        $this->fail('no row for ' . $english);
    }

    /** A sheet with corrections typed in: the rows named by their English (`English => correction`). */
    private function corrected(string $csv, array $corrections, int $nth = 0): string
    {
        $rows = $this->rows($csv);
        $correction = array_search('Your correction', $rows[0], true);
        foreach ($corrections as $english => $text) {
            $rows[$this->indexOf($rows, (string) $english, $nth)][$correction] = $text;
        }

        return SheetCsv::write($rows);
    }

    /**
     * The translation a catalogue holds for a message.
     *
     * @param string $file The catalogue's path, relative to the temporary directory.
     * @param string $msgid The English text of the message.
     * @param int $form The plural form to read; 0 for the singular.
     * @return string|null The translation, or null when the catalogue has none for it.
     */
    private function translation(string $file, string $msgid, int $form = 0): ?string
    {
        foreach (PoFile::parse((string) file_get_contents($this->root . '/' . $file))->entries as $entry) {
            if ($entry->msgid === $msgid) {
                return $entry->translations[$form] ?? null;
            }
        }

        return null;
    }

    private const CORE = 'languages/de_DE/LC_MESSAGES/idno.po';

    private const PLUGIN = 'IdnoPlugins/Foo/languages/de_DE/LC_MESSAGES/foo.po';

    /**
     * Catches: a reviewer's correction not landing in the catalogue, landing and quietly marking the language as checked by a native speaker,
     * or a corrected entry the site then ignores because it is still flagged as a machine guess (fuzzy).
     */
    public function testACorrectionIsApplied(): void
    {
        $csv = $this->sheet()->export($this->domains(), 'de_DE');
        $before = file_get_contents($this->root . '/' . self::CORE);

        $result = $this->sheet()->import($this->domains(), 'de_DE', $this->corrected($csv, ['Cancel' => 'Abbrechen bitte', 'Save %s' => 'Speichern %s']));

        $this->assertSame(['applied' => 2, 'refused' => []], $result);
        $this->assertSame('Abbrechen bitte', $this->translation(self::CORE, 'Cancel'));
        $this->assertSame('Abbruch', $this->translation(self::PLUGIN, 'Cancel'), 'the other domain\'s Cancel is not touched');
        $this->assertSame('Speichern %s', $this->translation(self::CORE, 'Save %s'));
        $saved = array_values(array_filter(PoFile::parse((string) file_get_contents($this->root . '/' . self::CORE))->entries, static fn ($e) => $e->msgid === 'Save %s'))[0];
        $this->assertFalse($saved->isFuzzy());
        $this->assertContains('php-format', $saved->flags);
        $after = PoFile::parse((string) file_get_contents($this->root . '/' . self::CORE));
        $this->assertSame('machine', $after->headers['X-Idno-Review'], 'importing never marks a language as reviewed');
        $this->assertNotSame($before, file_get_contents($this->root . '/' . self::CORE));
    }

    /** Catches: a correction landing on a sentence that changed since the sheet was sent, or on a row whose English column a reviewer edited. */
    public function testARowWhoseEnglishChangedIsNotApplied(): void
    {
        $csv = $this->sheet()->export($this->domains(), 'de_DE');

        // The reviewer overtyped the English
        $rows = $this->rows($this->corrected($csv, ['Cancel' => 'Abbrechen bitte']));
        $at = $this->indexOf($rows, 'Cancel');
        $rows[$at][array_search('English', $rows[0], true)] = 'Stop';
        $edited = $this->sheet()->import($this->domains(), 'de_DE', SheetCsv::write($rows));
        $this->assertSame(0, $edited['applied']);
        $this->assertCount(1, $edited['refused']);
        $this->assertStringContainsString('Row ' . ($at + 1) . ' ', $edited['refused'][0], 'the reviewer is told which row, as the spreadsheet numbers it');

        // The developers changed the sentence after the sheet went out
        file_put_contents($this->root . '/languages/source/idno.pot', str_replace('msgid "Cancel"', 'msgid "Cancel it"', (string) file_get_contents($this->root . '/languages/source/idno.pot')));
        $stale = $this->sheet()->import($this->domains(), 'de_DE', $this->corrected($csv, ['Cancel' => 'Abbrechen bitte']));

        $this->assertSame(0, $stale['applied']);
        $this->assertCount(1, $stale['refused']);
        $this->assertSame('Abbrechen', $this->translation(self::CORE, 'Cancel'));
    }

    /** Catches: a reviewer's fix (a placeholder or a link dropped) making a page fail; the other rows of the sheet are still taken. */
    public function testACorrectionThatDropsAPlaceholderIsRefused(): void
    {
        $csv = $this->sheet()->export($this->domains(), 'de_DE');

        $result = $this->sheet()->import($this->domains(), 'de_DE', $this->corrected($csv, [
            'Save %s' => 'Speichern',
            'Click <a href="%s">here</a>' => 'Klicken Sie hier',
            'Cancel' => 'Abbrechen bitte',
        ]));

        $this->assertSame(1, $result['applied']);
        $this->assertCount(2, $result['refused']);
        $this->assertSame('Sichern %s', $this->translation(self::CORE, 'Save %s'));
        $this->assertNull($this->translation(self::CORE, 'Click <a href="%s">here</a>'));
        $this->assertSame('Abbrechen bitte', $this->translation(self::CORE, 'Cancel'));
    }

    /** @return array<string, array{string}> */
    public static function savedSheets(): array
    {
        return ['as exported (byte order mark, CRLF)' => ['as-is'], 'LibreOffice with semicolons, no byte order mark, LF' => ['semicolons'], 'a leading apostrophe on the row id' => ['apostrophe'], 'Excel Unicode text (UTF-16, tabs)' => ['utf16'], 'old Mac line ends (CR)' => ['cr'], 'tabs, UTF-8' => ['tabs']];
    }

    /**
     * Catches: a sheet saved by Excel or LibreOffice (another separator, line ends or encoding, an apostrophe a program added) not importing.
     *
     * @dataProvider savedSheets
     */
    public function testASheetSavedBySpreadsheetProgramsIsRead(string $how): void
    {
        $csv = $this->corrected($this->sheet()->export($this->domains(), 'de_DE'), ['Cancel' => 'Abbrechen bitte', 'Welcome %s' => "Willkommen %s"]);
        $rows = $this->rows($csv);
        $saved = match ($how) {
            'as-is' => $csv,
            'semicolons' => implode("\n", array_map(static fn (array $row): string => implode(';', array_map(static fn (string $cell): string => preg_match('/[;"\n]/', $cell) === 1 ? '"' . str_replace('"', '""', $cell) . '"' : $cell, $row)), $rows)) . "\n",
            'apostrophe' => SheetCsv::write(array_map(static fn (array $row): array => $row === $rows[0] ? $row : [...[ "'" . $row[0]], ...array_slice($row, 1)], $rows)),
            'cr' => str_replace("\r\n", "\r", $csv),
            'tabs' => implode("\n", array_map(static fn (array $row): string => implode("\t", array_map(static fn (string $cell): string => '"' . str_replace('"', '""', $cell) . '"', $row)), $rows)) . "\n",
            'utf16' => "\xFF\xFE" . mb_convert_encoding(implode("\r\n", array_map(static fn (array $row): string => implode("\t", array_map(static fn (string $cell): string => '"' . str_replace('"', '""', $cell) . '"', $row)), $rows)) . "\r\n", 'UTF-16LE', 'UTF-8'),
        };

        $result = $this->sheet()->import($this->domains(), 'de_DE', $saved);

        $this->assertSame(['applied' => 2, 'refused' => []], $result);
        $this->assertSame('Abbrechen bitte', $this->translation(self::CORE, 'Cancel'));
        $this->assertSame('Willkommen %s', $this->translation(self::CORE, 'Welcome %s'));
    }

    /** Catches: one correction applied to `Cancel` in a plugin when it was meant for core's (the same English in two domains). */
    public function testTheSameEnglishInTwoDomainsIsTwoRows(): void
    {
        $csv = $this->sheet()->export($this->domains(), 'de_DE');
        $rows = $this->rows($csv);
        $english = array_search('English', $rows[0], true);
        $ids = [];
        foreach ($rows as $index => $row) {
            if ($index > 0 && $row[$english] === 'Cancel') {
                $ids[] = $row[0];
            }
        }
        $this->assertCount(2, $ids);
        $this->assertNotSame($ids[0], $ids[1]);

        $result = $this->sheet()->import($this->domains(), 'de_DE', $this->corrected($csv, ['Cancel' => 'Abbruch jetzt'], 1));

        $this->assertSame(1, $result['applied']);
        $this->assertSame('Abbrechen', $this->translation(self::CORE, 'Cancel'));
        $this->assertSame('Abbruch jetzt', $this->translation(self::PLUGIN, 'Cancel'));
    }

    /**
     * Catches: a counted string shown as one row, so a reviewer cannot tell which form they are correcting, and a counted string left with
     * one form filled and the other empty (the site would print an empty phrase for every other count).
     */
    public function testAPluralRowNamesItsForm(): void
    {
        $csv = $this->sheet()->export($this->domains(), 'de_DE');
        $rows = $this->rows($csv);
        $form = array_search('Form', $rows[0], true);
        $one = $this->indexOf($rows, '%d star');
        $many = $this->indexOf($rows, '%d stars');

        $this->assertNotSame('', $rows[$one][$form]);
        $this->assertNotSame($rows[$one][$form], $rows[$many][$form], 'each form is named differently');
        $this->assertNotSame($rows[$one][0], $rows[$many][0]);
        $this->assertSame('', $rows[$this->indexOf($rows, 'Cancel')][$form], 'an ordinary string names no form');

        $half = $this->sheet()->import($this->domains(), 'de_DE', $this->corrected($csv, ['%d star' => '%d Stern']));
        $this->assertSame(0, $half['applied']);
        $this->assertCount(1, $half['refused']);
        $this->assertNull($this->translation(self::CORE, '%d star', 0), 'the half-finished entry is not written');

        $result = $this->sheet()->import($this->domains(), 'de_DE', $this->corrected($csv, ['%d star' => '%d Stern', '%d stars' => '%d Sterne']));

        $this->assertSame(['applied' => 2, 'refused' => []], $result);
        $this->assertSame('%d Stern', $this->translation(self::CORE, '%d star', 0));
        $this->assertSame('%d Sterne', $this->translation(self::CORE, '%d star', 1));
    }

    /** Catches: an untouched sheet (or one with only blanks) rewriting catalogues, or reporting rows nobody changed as refused. */
    public function testAnEmptyCorrectionChangesNothing(): void
    {
        $csv = $this->sheet()->export($this->domains(), 'de_DE');
        $before = [file_get_contents($this->root . '/' . self::CORE), file_get_contents($this->root . '/' . self::PLUGIN)];
        $blank = $this->corrected($csv, ['Cancel' => "  \u{00A0} ", 'Yes' => '']);

        $this->assertSame(['applied' => 0, 'refused' => []], $this->sheet()->import($this->domains(), 'de_DE', $csv));
        $this->assertSame(['applied' => 0, 'refused' => []], $this->sheet()->import($this->domains(), 'de_DE', $blank));
        $this->assertSame($before, [file_get_contents($this->root . '/' . self::CORE), file_get_contents($this->root . '/' . self::PLUGIN)]);
    }

    /** Catches: a spreadsheet program running a string that starts with =, + or @ as a formula (and the import then keeping the quote that stopped it). */
    public function testAStringThatLooksLikeAFormulaIsExportedAsTextAndComesBackAsItWas(): void
    {
        $csv = $this->sheet()->export($this->domains(), 'de_DE');
        $rows = $this->rows($csv);

        foreach (array_slice($rows, 1) as $row) {
            $this->assertMatchesRegularExpression('/^r[0-9a-f]{10}$/', $row[0], 'a row number no program can read as a number');
        }
        foreach ($rows as $row) {
            foreach ($row as $cell) {
                $this->assertDoesNotMatchRegularExpression('/^[=+\-@\t\r]/', $cell, 'no cell begins with a character a spreadsheet runs');
            }
        }
        $this->assertSame("'@%s mentioned you", $rows[$this->indexOf($rows, '@%s mentioned you')][array_search('English', $rows[0], true)]);

        $result = $this->sheet()->import($this->domains(), 'de_DE', $this->corrected($csv, ['@%s mentioned you' => '@%s alikutaja', '=%s' => "'=%s", 'Yes' => "'Ja"]));

        $this->assertSame(['applied' => 3, 'refused' => []], $result);
        $this->assertSame('@%s alikutaja', $this->translation(self::CORE, '@%s mentioned you'));
        $this->assertSame('=%s', $this->translation(self::CORE, '=%s'), 'an apostrophe that protected a cell is gone');
        $this->assertSame("'Ja", $this->translation(self::CORE, 'Yes'), 'an apostrophe that is part of the translation stays');
    }

    /** Catches: a returned sheet that was sorted, trimmed or given extra columns by the reviewer failing, or matching the wrong rows. */
    public function testAReorderedSheetWithAnExtraColumnAndDeletedRowsStillMatchesByRow(): void
    {
        $csv = $this->corrected($this->sheet()->export($this->domains(), 'de_DE'), ['Cancel' => 'Abbrechen bitte', 'Welcome %s' => 'Willkommen %s', 'Yes' => 'Ja']);
        $rows = $this->rows($csv);
        $header = $rows[0];
        $body = array_reverse(array_slice($rows, 1));
        $body = array_values(array_filter($body, fn (array $row): bool => $row[array_search('English', $header, true)] !== 'Yes'));
        $reordered = array_map(static fn (array $row): array => array_merge([$row[4], 'extra'], array_slice($row, 0, 4), array_slice($row, 5)), array_merge([$header], $body));
        $reordered[0][1] = 'My notes';

        $result = $this->sheet()->import($this->domains(), 'de_DE', SheetCsv::write($reordered));

        $this->assertSame(['applied' => 2, 'refused' => []], $result);
        $this->assertSame('Willkommen %s', $this->translation(self::CORE, 'Welcome %s'));
        $this->assertNull($this->translation(self::CORE, 'Yes'), 'a deleted row is not an instruction');
    }

    /** Catches: a spreadsheet's trailing space, smart quotes or Windows line ends making a good correction fail the checks. */
    public function testSpacesAndSmartQuotesAddedByAProgramDoNotRefuseACorrection(): void
    {
        $csv = $this->sheet()->export($this->domains(), 'de_DE');
        $rows = $this->rows($csv);
        $english = array_search('English', $rows[0], true);
        $link = $this->indexOf($rows, 'Click <a href="%s">here</a>');
        $rows[$link][$english] = 'Click <a href=“%s”>here</a> ';
        $rows[$link][array_search('Your correction', $rows[0], true)] = "Klicken Sie <a href=\u{201C}%s\u{201D}>hier</a> ";
        $rows[$this->indexOf($rows, 'Cancel')][array_search('Your correction', $rows[0], true)] = " Abbrechen bitte\r\n ";

        $result = $this->sheet()->import($this->domains(), 'de_DE', SheetCsv::write($rows));

        $this->assertSame(['applied' => 2, 'refused' => []], $result);
        $this->assertSame('Klicken Sie <a href="%s">hier</a>', $this->translation(self::CORE, 'Click <a href="%s">here</a>'));
        $this->assertSame('Abbrechen bitte', $this->translation(self::CORE, 'Cancel'));
    }

    /** Catches: a row naming a string the site does not have, or garbage in a row, aborting the whole import or adding a new string to the catalogue. */
    public function testRowsItDoesNotUnderstandAreReportedAndTheRestAreTaken(): void
    {
        $csv = $this->corrected($this->sheet()->export($this->domains(), 'de_DE'), ['Cancel' => 'Abbrechen bitte']);
        $rows = $this->rows($csv);
        $rows[] = ['deadbeef00', 'Elsewhere', 'A brand new sentence', '', 'Ein neuer Satz'];
        $rows[] = ['', '', '', '', 'no row id'];
        $rows[] = ['zz'];
        $twice = $rows[$this->indexOf($rows, 'Cancel')];
        $rows[] = $twice;

        $result = $this->sheet()->import($this->domains(), 'de_DE', SheetCsv::write($rows));

        $this->assertSame(1, $result['applied']);
        $this->assertCount(3, $result['refused'], 'the unknown id, the row without an id, and the second copy of a row; a short row with nothing to apply is not an error');
        $this->assertNull($this->translation(self::CORE, 'A brand new sentence'));
        $this->assertSame('Abbrechen bitte', $this->translation(self::CORE, 'Cancel'));
        $this->assertSame(['Cancel', 'Save %s'], array_map(static fn ($e): string => $e->msgid, PoFile::parse((string) file_get_contents($this->root . '/' . self::CORE))->entries));
    }

    /** Catches: a file that is not a sheet (not UTF-8, a workbook, Unicode text without a marker, no Row column, far too big) being half-read, or exhausting memory. */
    public function testAFileThatIsNotASheetIsRefusedWholeAndChangesNothing(): void
    {
        $before = file_get_contents($this->root . '/' . self::CORE);
        $messages = [];
        foreach ([
            "Row,English,Your correction\r\nabc,\xE9t\xE9,x\r\n",
            "Name,Value\r\na,b\r\n",
            "PK\x03\x04" . str_repeat("\0", 20),
            mb_convert_encoding("Row,English,Your correction\r\n", 'UTF-16LE', 'UTF-8'),
            str_repeat('x', ReviewSheet::MAX_BYTES + 1),
        ] as $file) {
            try {
                $this->sheet()->import($this->domains(), 'de_DE', $file);
                $this->fail('a file that is not a sheet was taken');
            } catch (\InvalidArgumentException $e) {
                $messages[] = $e->getMessage();
            }
        }
        $this->assertCount(5, array_unique($messages), 'each kind of file says what is wrong with it');
        $this->assertSame($before, file_get_contents($this->root . '/' . self::CORE));
    }

    /** Catches: a sheet made for one language being read into another (a German correction written into the Swahili catalogue). */
    public function testASheetOfAnotherLanguageIsRefusedAndChangesNothing(): void
    {
        $csv = $this->corrected($this->sheet()->export($this->domains(), 'de_DE'), ['Cancel' => 'Abbrechen bitte']);
        $before = [file_get_contents($this->root . '/' . self::CORE), file_exists($this->root . '/languages/sw_KE')];

        try {
            $this->sheet()->import($this->domains(), 'sw_KE', $csv);
            $this->fail('a sheet of one language was read into another');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString(SiteLanguages::LOCALES['de_DE'], $e->getMessage(), 'the message names the sheet\'s language');
            $this->assertStringContainsString('sw_KE', $e->getMessage());
        }

        $this->assertSame($before, [file_get_contents($this->root . '/' . self::CORE), file_exists($this->root . '/languages/sw_KE')]);

        // A sheet whose header carries the language's code is read for that language (the name may have been added since it was made)
        $rows = $this->rows($csv);
        $rows[0][array_search(SiteLanguages::LOCALES['de_DE'] . ' now', $rows[0], true)] = 'DE_de now';
        $this->assertSame(['applied' => 1, 'refused' => []], $this->sheet()->import($this->domains(), 'de_DE', SheetCsv::write($rows)), 'a sheet of the right language is read');
    }

    /** Catches: a control or text-direction character in a correction (a NUL written raw into the file, an escape sequence or a reversal of text shown on pages and in mail) being stored. */
    public function testACorrectionWithAControlCharacterIsRefusedAndNothingIsWritten(): void
    {
        $csv = $this->sheet()->export($this->domains(), 'de_DE');
        $before = file_get_contents($this->root . '/' . self::CORE);

        foreach (["Futa\0", "Futa\x1B[2J", "Futa \u{202E}ebor", "Fu\x07ta", "Fu\u{85}ta", "Fu\tta"] as $bad) {
            $result = $this->sheet()->import($this->domains(), 'de_DE', $this->corrected($csv, ['Cancel' => $bad]));

            $this->assertSame(0, $result['applied'], bin2hex($bad));
            $this->assertCount(1, $result['refused'], bin2hex($bad));
        }
        $this->assertSame($before, file_get_contents($this->root . '/' . self::CORE));
        $this->assertStringNotContainsString("\0", (new PoFile([], [new PoEntry('a', null, ["x\0y"])]))->render(), 'the catalogue writer never writes a raw NUL');
    }

    /** Catches: a refused row's report carrying a terminal control sequence or a text-direction override that the sheet's English cell held. */
    public function testWhatTheReportShowsOfARowHasNoControlOrFormatCharacters(): void
    {
        $csv = $this->corrected($this->sheet()->export($this->domains(), 'de_DE'), ['Cancel' => 'Abbrechen bitte']);
        $rows = $this->rows($csv);
        $rows[$this->indexOf($rows, 'Cancel')][array_search('English', $rows[0], true)] = "St\u{9B}2J\x1B]0;x\x07op\u{202E}evil";

        $result = $this->sheet()->import($this->domains(), 'de_DE', SheetCsv::write($rows));

        $this->assertCount(1, $result['refused']);
        $this->assertSame(0, preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $result['refused'][0]));
    }

    /** Catches: a reviewer's note in a template (translators: ...) or the place a string appears being missing from the sheet, and the context of a string pointing outside the project. */
    public function testTheSheetSaysWhereAStringAppearsAndAddsContextOnRequest(): void
    {
        $rows = $this->rows($this->sheet()->export($this->domains(), 'de_DE', true));
        $welcome = $rows[$this->indexOf($rows, 'Welcome %s')];
        $at = static fn (string $name): int => (int) array_search($name, $rows[0], true);

        $this->assertSame('templates/email/welcome.tpl.php:3', $welcome[$at('File')]);
        $this->assertStringContainsString("visitor's name", $welcome[$at('Notes')]);
        $this->assertStringContainsString('%s', $welcome[$at('Notes')]);
        $this->assertSame("<p>two</p>\n<?= t('Welcome %s') ?>\n<p>four</p>", $welcome[$at('Context')]);
        $areas = array_map(fn (string $english): string => $rows[$this->indexOf($rows, $english)][$at('Where it appears')], ['Welcome %s', 'Save %s', 'Yes']);
        $this->assertCount(3, array_unique($areas), 'strings of an email, an admin page and no known place are told apart');
        $this->assertSame('', $rows[$this->indexOf($rows, 'Outside')][$at('Context')], 'a reference outside the project shows no file');
        $this->assertSame('IdnoPlugins/Foo/templates/default/admin/x.html.twig:2', $rows[$this->indexOf($rows, 'Cancel', 1)][$at('File')]);
        $this->assertNotContains('Context', $this->rows($this->sheet()->export($this->domains(), 'de_DE'))[0]);
    }
}
