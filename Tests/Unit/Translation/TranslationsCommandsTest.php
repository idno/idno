<?php

declare(strict_types=1);

namespace Tests\Unit\Translation;

use Idno\Console\TranslationsCheckCommand;
use Idno\Console\TranslationsMarkReviewedCommand;
use Idno\Translation\PluralRules;
use Idno\Translation\PoFile;
use Idno\Translation\SiteLanguages;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The commands that check the translations and that mark a language reviewed, run over a small project of the test's own with a core and a
 * plugin catalogue.
 */
final class TranslationsCommandsTest extends TestCase
{
    private string $root;

    /**
     * Makes a project folder with a template and a German catalogue for the core and for a plugin, and a copy of the catalogue for every
     * language the site offers.
     */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/idno-translations-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/languages/source', 0777, true);
        mkdir($this->root . '/languages/de_DE/LC_MESSAGES', 0777, true);
        mkdir($this->root . '/IdnoPlugins/Foo/languages/de_DE/LC_MESSAGES', 0777, true);
        file_put_contents($this->root . '/.gitignore', "IdnoPlugins/*\n!IdnoPlugins/Foo\n");
        $template = "msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\nmsgid \"Save %s\"\nmsgstr \"\"\n";
        $catalogue = "# Note\nmsgid \"\"\nmsgstr \"\"\n\"Language: de_DE\\n\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\"Plural-Forms: nplurals=2; plural=(n != 1);\\n\"\n\"X-Idno-Review: machine\\n\"\n\n# keep\nmsgid \"Save %s\"\nmsgstr \"Speichern %s\"\n";
        file_put_contents($this->root . '/languages/source/idno.pot', $template);
        file_put_contents($this->root . '/languages/de_DE/LC_MESSAGES/idno.po', $catalogue);
        file_put_contents($this->root . '/IdnoPlugins/Foo/languages/foo.pot', $template);
        file_put_contents($this->root . '/IdnoPlugins/Foo/languages/de_DE/LC_MESSAGES/foo.po', $catalogue);
        // The check requires every site language to have its catalogues, so the project has them for each.
        foreach (array_keys(SiteLanguages::LOCALES) as $locale) {
            foreach (['/languages/' . $locale . '/LC_MESSAGES/idno.po', '/IdnoPlugins/Foo/languages/' . $locale . '/LC_MESSAGES/foo.po'] as $file) {
                if (!is_dir(dirname($this->root . $file))) {
                    mkdir(dirname($this->root . $file), 0777, true);
                }
                file_put_contents($this->root . $file, str_replace(
                    ['Language: de_DE', 'Plural-Forms: nplurals=2; plural=(n != 1);'],
                    ['Language: ' . $locale, 'Plural-Forms: ' . PluralRules::header($locale)],
                    $catalogue
                ));
            }
        }
    }

    /** Deletes the project folder. */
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

    /**
     * The review mark in the header of a catalogue, or an empty string when it has none.
     *
     * @param string $file the path of the catalogue, relative to the project folder
     */
    private function mark(string $file): string
    {
        return PoFile::parse((string) file_get_contents($this->root . '/' . $file))->headers['X-Idno-Review'] ?? '';
    }

    /**
     * Catches: marking a language reviewed leaving its plugins' catalogues machine translated (so the site says both), changing a translator's
     * words, or `--machine` not undoing it.
     */
    public function testMarkingReviewedSetsTheMarkOfEveryCatalogueOfTheLanguageAndNothingElse(): void
    {
        $tester = new CommandTester(new TranslationsMarkReviewedCommand($this->root));
        $before = PoFile::parse((string) file_get_contents($this->root . '/languages/de_DE/LC_MESSAGES/idno.po'));

        $this->assertSame(0, $tester->execute(['locale' => 'de_DE']));
        $this->assertSame('reviewed', $this->mark('languages/de_DE/LC_MESSAGES/idno.po'));
        $this->assertSame('reviewed', $this->mark('IdnoPlugins/Foo/languages/de_DE/LC_MESSAGES/foo.po'));
        $after = PoFile::parse((string) file_get_contents($this->root . '/languages/de_DE/LC_MESSAGES/idno.po'));
        $this->assertEquals($before->entries, $after->entries);
        $this->assertSame(['Note'], $after->headerComments);

        $this->assertSame(0, $tester->execute(['locale' => 'de_DE', '--machine' => true]));
        $this->assertSame('machine', $this->mark('languages/de_DE/LC_MESSAGES/idno.po'));
        $this->assertSame(1, $tester->execute(['locale' => 'xh_ZA']), 'a language that has no catalogue');
        $this->assertSame(1, $tester->execute(['locale' => '../etc']), 'not a locale');
    }

    /**
     * Catches: continuous integration passing with a catalogue that would break a page, a mistyped locale passing because nothing was checked,
     * and a problem that is not printed.
     */
    public function testTheCheckExitsOneAndNamesEachProblem(): void
    {
        $tester = new CommandTester(new TranslationsCheckCommand($this->root));

        $this->assertSame(0, $tester->execute([]));

        file_put_contents($this->root . '/IdnoPlugins/Foo/languages/de_DE/LC_MESSAGES/foo.po', str_replace('Speichern %s', 'Speichern', (string) file_get_contents($this->root . '/IdnoPlugins/Foo/languages/de_DE/LC_MESSAGES/foo.po')));

        $this->assertSame(1, $tester->execute(['locale' => 'de_DE']));
        $this->assertStringContainsString('foo.po', $tester->getDisplay());
        $this->assertStringNotContainsString('languages/de_DE/LC_MESSAGES/idno.po', $tester->getDisplay(), 'only the catalogue with the problem');
        $this->assertSame(1, $tester->execute(['locale' => 'xh_ZA']), 'a named language with no catalogue (a mistyped one) must not pass');
        $this->assertStringContainsString('xh_ZA', $tester->getDisplay());
        $this->assertSame(1, $tester->execute(['locale' => 'not a locale']));
    }
}
