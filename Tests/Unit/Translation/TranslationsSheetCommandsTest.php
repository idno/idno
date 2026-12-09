<?php

declare(strict_types=1);

namespace Tests\Unit\Translation;

use Idno\Console\TranslationsSheetExportCommand;
use Idno\Console\TranslationsSheetImportCommand;
use Idno\Translation\PoFile;
use Idno\Translation\ReviewSheet;
use Idno\Translation\SheetCsv;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class TranslationsSheetCommandsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/idno-sheet-cmd-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/languages/source', 0777, true);
        mkdir($this->root . '/IdnoPlugins/Foo/languages', 0777, true);
        file_put_contents($this->root . '/.gitignore', "IdnoPlugins/*\n!IdnoPlugins/Foo\n");
        $header = "msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\n";
        file_put_contents($this->root . '/languages/source/idno.pot', $header . "#: ./Idno/A.php:1\n#, php-format\nmsgid \"Save %s\"\nmsgstr \"\"\n\n#: ./Idno/A.php:2\nmsgid \"Cancel\"\nmsgstr \"\"\n");
        file_put_contents($this->root . '/IdnoPlugins/Foo/languages/foo.pot', $header . "#: ./Foo.php:1\nmsgid \"Cancel\"\nmsgstr \"\"\n");
    }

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

    /** Catches: a re-export wiping out a sheet someone has been filling in, and a first export for a language with no catalogue yet (the way a new language starts) failing. */
    public function testTheExportWritesTheSheetAndKeepsAnExistingFileUnlessAskedToReplaceIt(): void
    {
        $tester = new CommandTester(new TranslationsSheetExportCommand($this->root));
        $file = $this->root . '/sw_KE.csv';

        $this->assertSame(0, $tester->execute(['locale' => 'sw_KE', 'file' => $file, '--context' => true]));
        $this->assertCount(4, SheetCsv::read((string) file_get_contents($file)), 'a header and three strings');
        $this->assertStringContainsString('3 rows', $tester->getDisplay());

        file_put_contents($file, 'someone\'s work');
        $this->assertSame(1, $tester->execute(['locale' => 'sw_KE', 'file' => $file]));
        $this->assertSame('someone\'s work', file_get_contents($file));
        $this->assertSame(0, $tester->execute(['locale' => 'sw_KE', 'file' => $file, '--force' => true]));
        $this->assertSame(1, $tester->execute(['locale' => '../x', 'file' => $file . '2']));
    }

    /** Catches: a sheet written through the command not coming back through it (a new catalogue is created), refusals going unreported or not failing the command, and the language being marked reviewed. */
    public function testImportTakesWhatPassesReportsWhatDoesNotAndNeverMarksTheLanguageReviewed(): void
    {
        (new CommandTester(new TranslationsSheetExportCommand($this->root)))->execute(['locale' => 'sw_KE', 'file' => $this->root . '/sheet.csv']);
        $rows = SheetCsv::read((string) file_get_contents($this->root . '/sheet.csv'));
        $cancelled = false;
        foreach ($rows as $index => $row) {
            if ($row[2] === 'Save %s') {
                $rows[$index][4] = 'Hifadhi';
            } elseif ($row[2] === 'Cancel' && !$cancelled) {
                $rows[$index][4] = 'Ghairi';
                $cancelled = true;
            }
        }
        file_put_contents($this->root . '/back.csv', SheetCsv::write($rows));
        $tester = new CommandTester(new TranslationsSheetImportCommand($this->root));

        $this->assertSame(1, $tester->execute(['locale' => 'sw_KE', 'file' => $this->root . '/back.csv']));

        $this->assertStringContainsString('"Save %s"', $tester->getDisplay(), 'the refused row is named');
        $this->assertStringContainsString('1 correction taken', $tester->getDisplay());
        $catalogue = PoFile::parse((string) file_get_contents($this->root . '/languages/sw_KE/LC_MESSAGES/idno.po'));
        $this->assertSame('machine', $catalogue->headers['X-Idno-Review']);
        $this->assertSame(['Save %s', 'Cancel'], array_map(static fn ($e): string => $e->msgid, $catalogue->entries));
        $this->assertSame('', $catalogue->entries[0]->translations[0]);
        $this->assertSame('Ghairi', $catalogue->entries[1]->translations[0]);
    }

    /** Catches: a file that is not a sheet (or far too large, or missing) being read half-way, or crashing with a stack trace instead of a sentence. */
    public function testImportRefusesAFileThatIsNotASheetInPlainWords(): void
    {
        $tester = new CommandTester(new TranslationsSheetImportCommand($this->root));
        file_put_contents($this->root . '/other.csv', "Name,Value\r\na,b\r\n");
        file_put_contents($this->root . '/big.csv', str_repeat('x', ReviewSheet::MAX_BYTES + 1));

        $this->assertSame(1, $tester->execute(['locale' => 'sw_KE', 'file' => $this->root . '/other.csv']));
        $this->assertStringContainsString('Row', $tester->getDisplay());
        $this->assertSame(1, $tester->execute(['locale' => 'sw_KE', 'file' => $this->root . '/big.csv']));
        $this->assertStringContainsString('too large', $tester->getDisplay());
        $this->assertSame(1, $tester->execute(['locale' => 'sw_KE', 'file' => $this->root . '/missing.csv']));
        $this->assertFileDoesNotExist($this->root . '/languages/sw_KE/LC_MESSAGES/idno.po');
    }
}
