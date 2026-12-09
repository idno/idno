<?php

declare(strict_types=1);

namespace Tests\Unit\Translation;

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
        for ($i = 0; $i < 12; ++$i) {
            $text .= 'msgstr[' . $i . "] \"f" . $i . "\"\n";
        }
        $file = PoFile::parse($text);

        $this->assertSame('%d files', $file->entries[0]->msgidPlural);
        $this->assertSame(['%d fichier', '%d fichiers'], $file->entries[0]->translations);
        $this->assertSame('f11', $file->entries[1]->translations[11]);
        $this->assertCount(12, $file->entries[1]->translations);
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
}
