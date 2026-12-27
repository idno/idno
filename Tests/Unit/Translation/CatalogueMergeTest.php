<?php

declare(strict_types=1);

namespace Tests\Unit\Translation;

use Idno\Translation\CatalogueMerge;
use Idno\Translation\PoEntry;
use Idno\Translation\PoFile;
use PHPUnit\Framework\TestCase;

/**
 * How `build-lang` merges a regenerated template into a catalogue: translations and review marks are kept, new strings arrive empty, and strings the code no longer has are dropped.
 */
final class CatalogueMergeTest extends TestCase
{
    private const TEMPLATE_HEADER = "msgid \"\"\nmsgstr \"\"\n\"Project-Id-Version: idno\\n\"\n\"POT-Creation-Date: 2026-01-01 00:00+0000\\n\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\n";

    /** A template file made of the standard header and the given entries. */
    private function template(string $entries): PoFile
    {
        return PoFile::parse(self::TEMPLATE_HEADER . $entries);
    }

    /**
     * The entries of a catalogue file, keyed by their message text.
     *
     * @return array<string, PoEntry> by msgid
     */
    private function byId(PoFile $file): array
    {
        $entries = [];
        foreach ($file->entries as $entry) {
            $entries[$entry->msgid] = $entry;
        }

        return $entries;
    }

    /** Catches: `build-lang` throwing away the work of a translator (and of the reviewers whose notes sit on the entry) every time the code changes. */
    public function testATranslationSurvivesRegeneration(): void
    {
        $existing = PoFile::parse("# note\nmsgid \"\"\nmsgstr \"\"\n\"Language: fr_FR\\n\"\n\"Last-Translator: Someone\\n\"\n\"X-Idno-Review: reviewed\\n\"\n\n# keep this note\n#: old/Place.php:1\nmsgid \"Save\"\nmsgstr \"Enregistrer\"\n\nmsgid \"%d file\"\nmsgid_plural \"%d files\"\nmsgstr[0] \"%d fichier\"\nmsgstr[1] \"%d fichiers\"\n");
        $template = $this->template("#. a note for translators\n#: Idno/New.php:9\n#, php-format\nmsgid \"%d file\"\nmsgid_plural \"%d files\"\nmsgstr[0] \"\"\nmsgstr[1] \"\"\n\n#: Idno/Save.php:3\nmsgid \"Save\"\nmsgstr \"\"\n");

        $merged = (new CatalogueMerge())->merge($template, $existing, 'fr_FR');
        $entries = $this->byId($merged);

        $this->assertSame(['Enregistrer'], $entries['Save']->translations);
        $this->assertSame(['keep this note'], $entries['Save']->translatorComments);
        $this->assertSame(['Idno/Save.php:3'], $entries['Save']->references, 'references come from the template');
        $this->assertSame(['%d fichier', '%d fichiers'], $entries['%d file']->translations);
        $this->assertSame(['a note for translators'], $entries['%d file']->extractedComments);
        $this->assertSame(['php-format'], $entries['%d file']->flags);
        $this->assertSame('Someone', $merged->headers['Last-Translator']);
        $this->assertSame(['note'], $merged->headerComments);
        $this->assertSame('fr_FR', $merged->headers['Language']);
        $this->assertSame('text/plain; charset=UTF-8', $merged->headers['Content-Type']);
        $this->assertSame('nplurals=2; plural=(n > 1);', $merged->headers['Plural-Forms']);
        $this->assertSame('2026-01-01 00:00+0000', $merged->headers['POT-Creation-Date']);
        $this->assertEquals($merged, PoFile::parse($merged->render()));
        $this->assertEquals($merged, (new CatalogueMerge())->merge($template, $merged, 'fr_FR'), 'merging again changes nothing');
    }

    /** Catches: a string added to the code staying invisible to a language (or arriving half-filled, with a counted string showing one form only). */
    public function testANewStringArrivesEmpty(): void
    {
        $template = $this->template("msgid \"New\"\nmsgstr \"\"\n\nmsgid \"%d star\"\nmsgid_plural \"%d stars\"\nmsgstr[0] \"\"\nmsgstr[1] \"\"\n");

        $fresh = (new CatalogueMerge())->merge($template, null, 'ja_JP');
        $entries = $this->byId($fresh);

        $this->assertSame([''], $entries['New']->translations);
        $this->assertSame([''], $entries['%d star']->translations, 'a language with one form has one form to fill in');
        $this->assertSame('nplurals=1; plural=0;', $fresh->headers['Plural-Forms']);
        $this->assertSame('ja_JP', $fresh->headers['Language']);

        $german = $this->byId((new CatalogueMerge())->merge($template, null, 'de_DE'));
        $this->assertSame(['', ''], $german['%d star']->translations);
    }

    /** Catches: a string the code no longer has staying in a catalogue for ever (the checks then refuse the file), and a changed counted string keeping the wrong translation. */
    public function testAStringTheCodeNoLongerHasIsDropped(): void
    {
        $existing = PoFile::parse("msgid \"\"\nmsgstr \"\"\n\"Language: fr_FR\\n\"\n\nmsgid \"Gone\"\nmsgstr \"Parti\"\n\nmsgid \"Kept\"\nmsgstr \"Gardé\"\n\nmsgid \"%d one\"\nmsgstr \"%d un\"\n\n#~ msgid \"Obsolete\"\n#~ msgstr \"Obsolète\"\n");
        $template = $this->template("msgid \"Kept\"\nmsgstr \"\"\n\nmsgid \"%d one\"\nmsgid_plural \"%d ones\"\nmsgstr[0] \"\"\nmsgstr[1] \"\"\n");

        $merged = (new CatalogueMerge())->merge($template, $existing, 'fr_FR');

        $this->assertSame(['Kept', '%d one'], array_map(static fn (PoEntry $e) => $e->msgid, $merged->entries));
        $this->assertSame(['Gardé'], $merged->entries[0]->translations);
        $this->assertSame(['', ''], $merged->entries[1]->translations);
    }

    /** Catches: regenerating flipping a language's review state (a reviewed language shown as machine translated, or the reverse). */
    public function testTheReviewMarkIsKept(): void
    {
        $template = $this->template("msgid \"A\"\nmsgstr \"\"\n");

        $kept = (new CatalogueMerge())->merge($template, PoFile::parse("msgid \"\"\nmsgstr \"\"\n\"X-Idno-Review: reviewed\\n\"\n"), 'sw_KE');
        $new = (new CatalogueMerge())->merge($template, null, 'sw_KE');
        $unknown = (new CatalogueMerge())->merge($template, PoFile::parse("msgid \"\"\nmsgstr \"\"\n\"X-Idno-Review: whatever\\n\"\n"), 'sw_KE');

        $this->assertSame('reviewed', $kept->headers['X-Idno-Review']);
        $this->assertSame('machine', $new->headers['X-Idno-Review']);
        $this->assertSame('machine', $unknown->headers['X-Idno-Review']);
    }
}
