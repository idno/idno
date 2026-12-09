<?php

declare(strict_types=1);

namespace Tests\Unit\Translation;

use Idno\Translation\PoEntry;
use Idno\Translation\PoFile;
use PHPUnit\Framework\TestCase;

final class PoFileTest extends TestCase
{
    private const HEADER = "msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\"Plural-Forms: nplurals=2; plural=(n > 1);\\n\"\n\n";

    /** Catches: a long translation cut at its first line, so a page shows half a sentence. */
    public function testAContinuedStringIsReadWhole(): void
    {
        $file = PoFile::parse(self::HEADER . "msgid \"\"\n\"A long \"\n\"source\"\nmsgstr \"\"\n\"Une longue \"\n\"traduction\"\n");

        $this->assertCount(1, $file->entries);
        $this->assertSame('A long source', $file->entries[0]->msgid);
        $this->assertSame(['Une longue traduction'], $file->entries[0]->translations);
        $this->assertSame('UTF-8', explode('charset=', $file->headers['Content-Type'])[1]);
        $this->assertSame('nplurals=2; plural=(n > 1);', $file->headers['Plural-Forms']);
    }

    /** Catches: a plural string showing only its first form, or the second form of a language with three or more (continued lines, two-digit index). */
    public function testAPluralEntryKeepsEveryForm(): void
    {
        $text = self::HEADER . "msgid \"%d file\"\nmsgid_plural \"%d files\"\nmsgstr[0] \"\"\n\"%d fichier\"\nmsgstr[1] \"\"\n\"%d \"\n\"fichiers\"\n\n"
            . "msgid \"many\"\nmsgid_plural \"manys\"\n";
        for ($i = 0; $i < 6; ++$i) {
            $text .= 'msgstr[' . $i . "] \"f" . $i . "\"\n";
        }
        $file = PoFile::parse($text);

        $this->assertSame('%d files', $file->entries[0]->msgidPlural);
        $this->assertSame(['%d fichier', '%d fichiers'], $file->entries[0]->translations);
        $this->assertSame('f5', $file->entries[1]->translations[5]);
        $this->assertCount(6, $file->entries[1]->translations);
    }

    /** Catches: a quote, a tab or a backslash in a translation printed with its backslash. */
    public function testEscapesAreDecodedAsGettextWritesThem(): void
    {
        $file = PoFile::parse(self::HEADER . "msgid \"Say \\\"hi\\\"\"\nmsgstr \"Dites \\\"salut\\\"\\t\\\\ \\n\"\n");

        $this->assertSame('Say "hi"', $file->entries[0]->msgid);
        $this->assertSame("Dites \"salut\"\t\\ \n", $file->entries[0]->translations[0]);
    }

    /** Catches: a string translators retired (`#~`) coming back into the site. */
    public function testAnObsoleteEntryIsNotRead(): void
    {
        $file = PoFile::parse(self::HEADER . "msgid \"Kept\"\nmsgstr \"Gardé\"\n\n#~ msgid \"Retired\"\n#~ msgstr \"Retiré\"\n");

        $this->assertSame(['Kept'], array_map(static fn ($e) => $e->msgid, $file->entries));
    }

    /** Catches: a translator's flag, context or comment lost when the entry is read (the tools that rewrite catalogues depend on it). */
    public function testContextFlagsAndCommentsAreKept(): void
    {
        $file = PoFile::parse("# Header note\n" . self::HEADER . "#. Shown on the button\n#: Idno/Foo.php:12\n#, fuzzy, php-format\n# translator says\nmsgctxt \"menu\"\nmsgid \"Open\"\nmsgstr \"Ouvrir\"\n");

        $entry = $file->entries[0];
        $this->assertSame('menu', $entry->context);
        $this->assertTrue($entry->isFuzzy());
        $this->assertSame(['fuzzy', 'php-format'], $entry->flags);
        $this->assertSame(['Idno/Foo.php:12'], $entry->references);
        $this->assertSame(['Shown on the button'], $entry->extractedComments);
        $this->assertSame(['translator says'], $entry->translatorComments);
        $this->assertSame(['Header note'], $file->headerComments);
    }

    /** Catches: a catalogue saved by a Windows editor (byte order mark, CRLF) losing its header and its first string. */
    public function testAByteOrderMarkAndWindowsLineEndingsDoNotLoseTheHeaderOrTheFirstEntry(): void
    {
        $file = PoFile::parse("\xEF\xBB\xBF" . str_replace("\n", "\r\n", self::HEADER . "msgid \"First\"\nmsgstr \"Premier\"\n"));

        $this->assertSame('nplurals=2; plural=(n > 1);', $file->headers['Plural-Forms']);
        $this->assertSame('First', $file->entries[0]->msgid);
        $this->assertSame(['Premier'], $file->entries[0]->translations);
    }

    /** Catches: a NUL byte reaching pages and logs from a translation (the escapes that would make one stay as typed), and a sequence that is no escape at all losing its backslash. */
    public function testNoEscapeMakesANulByteAndAnUnknownOneStaysAsTyped(): void
    {
        $file = PoFile::parse(self::HEADER . "msgid \"a\"\nmsgstr \"x\\0y\\00\\000\\x0\\x00\\q\\400\\r\"\n");

        $this->assertSame("x\\0y\\00\\000\\x0\\x00\\q\\400\r", $file->entries[0]->translations[0]);
        $this->assertStringNotContainsString("\0", $file->entries[0]->translations[0]);
    }

    /** Catches: a catalogue saved by `msgcat --escape` (octal bytes for every non-ASCII character) showing `\303\251` on the page instead of the letter. */
    public function testOctalAndHexEscapesAreDecodedToTheirBytes(): void
    {
        $file = PoFile::parse(self::HEADER . "msgid \"a\"\nmsgstr \"\\303\\251t\\xc3\\xA9\\a\\b\\f\\v\\0012\"\n");

        $this->assertSame("\u{e9}t\u{e9}\x07\x08\x0c\x0b\x012", $file->entries[0]->translations[0]);
    }

    /** Catches: `build-lang` changing a translator's text when it rewrites the file (quotes, backslashes, control characters, markup, multi-line strings, plurals, context, comments and flags all come back as they were). */
    public function testRenderingAndParsingGiveTheSameCatalogue(): void
    {
        $text = "# Translation of the site\n#\n" . self::HEADER
            . "# a translator note\n#. an extracted note\n#: Idno/Foo.php:12\n#: templates/a.twig:3\n#, fuzzy, php-format\nmsgid \"Say \\\"hi\\\" to %s\"\nmsgstr \"Dites \\\"salut\\\" \\\\ \\t \\303\\251 %s\"\n\n"
            . "msgid \"\"\n\"First line\\n\"\n\"Second line\\r\\n\"\n\"Third\"\nmsgstr \"\"\n\"Un\\n\"\n\"Deux\\n\"\n\"\\033[0m\\x01 \\\\0 \\\\n\"\n\n"
            . "msgid \"%d file\"\nmsgid_plural \"%d files\"\nmsgstr[0] \"%d fichier\"\nmsgstr[1] \"%d fichiers\"\n\n"
            . "msgctxt \"menu\"\nmsgid \"Open\"\nmsgstr \"\"\n\n"
            . "msgid \"<a href=\\\"%s\\\">日本語 &amp; more</a>\"\nmsgstr \"\"\n";
        $first = PoFile::parse($text);

        $rendered = $first->render();
        $second = PoFile::parse($rendered);

        $this->assertEquals($first, $second);
        $this->assertSame($rendered, $second->render(), 'writing the file again changes nothing');
        $this->assertCount(5, $second->entries);
    }

    /** Catches: a catalogue that renders a multi-line string on one line (a diff of a whole translation for one word) or that starts a continued string wrongly. */
    public function testALongStringIsWrittenOneLinePerLineBreak(): void
    {
        $file = new PoFile(['Language' => 'fr_FR'], [new PoEntry("One\nTwo\n", null, ["Un\nDeux\n"]), new PoEntry('Single', null, ['Seul'])]);

        $text = $file->render();

        $this->assertStringContainsString("msgid \"\"\n\"One\\n\"\n\"Two\\n\"\nmsgstr \"\"\n\"Un\\n\"\n\"Deux\\n\"\n", $text);
        $this->assertStringContainsString("msgid \"Single\"\nmsgstr \"Seul\"\n", $text);
    }

    /** Catches: one catalogue with absurd plural form numbers (`msgstr[255]`) exhausting memory and taking every page down; the entry is lost, nothing else, quickly. */
    public function testAnOutOfRangePluralFormLosesThatEntryAndNothingElse(): void
    {
        $text = self::HEADER . "msgid \"Good\"\nmsgstr \"Bon\"\n\n";
        for ($i = 0; $i < 20000; ++$i) {
            $text .= "msgid \"bad" . $i . "\"\nmsgid_plural \"bads\"\nmsgstr[0] \"x\"\nmsgstr[255] \"y\"\n\n";
        }
        $text .= "msgid \"One\"\nmsgid_plural \"Many\"\nmsgstr[0] \"Un\"\nmsgstr[1] \"Des\"\n";
        $before = memory_get_peak_usage();
        $start = microtime(true);

        $file = PoFile::parse($text);

        $this->assertLessThan(2.0, microtime(true) - $start);
        $this->assertSame(['Good', 'One'], array_map(static fn ($e) => $e->msgid, $file->entries));
        $this->assertSame(['Un', 'Des'], $file->entries[1]->translations);
        $this->assertLessThan(64 * 1024 * 1024, memory_get_peak_usage() - $before);
    }
}
