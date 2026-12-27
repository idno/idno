<?php

declare(strict_types=1);

namespace Tests\Unit\Translation;

use Idno\Translation\CatalogueCheck;
use Idno\Translation\PoFile;
use PHPUnit\Framework\TestCase;

/**
 * The checks of a translation catalogue against its template: placeholders, plural forms and completeness, for each locale.
 */
final class CatalogueCheckTest extends TestCase
{
    /** The header of a catalogue file for the locale, with its plural rule, the machine-review mark and any extra lines. */
    private static function header(string $locale = 'fr_FR', string $extra = ''): string
    {
        $forms = in_array(substr($locale, 0, 2), ['ja', 'ko', 'zh', 'ms'], true) ? 'nplurals=1; plural=0;' : (substr($locale, 0, 2) === 'fr' ? 'nplurals=2; plural=(n > 1);' : 'nplurals=2; plural=(n != 1);');

        return "msgid \"\"\nmsgstr \"\"\n\"Language: " . $locale . "\\n\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\"Plural-Forms: " . $forms . "\\n\"\n\"X-Idno-Review: machine\\n\"\n" . $extra . "\n";
    }

    /**
     * Checks one entry given as its source lines and its translation lines.
     *
     * @param list<string> $allowed the source texts that may stay untranslated
     * @return list<string> the problems found; empty when the entry is fine
     */
    private function problems(string $source, string $translation, string $locale = 'fr_FR', bool $complete = true, array $allowed = []): array
    {
        $template = PoFile::parse(self::header($locale) . $source . "\nmsgstr \"\"\n");
        $catalogue = PoFile::parse(self::header($locale) . $source . "\n" . $translation . "\n");

        return (new CatalogueCheck())->check($template, $catalogue, 'idno.po', $locale, $complete, $allowed);
    }

    /**
     * Checks one plural entry given as its two source texts and the translated forms.
     *
     * @param list<string> $forms the translated text of each plural form, in order
     * @return list<string> the problems found; empty when the entry is fine
     */
    private function plural(string $msgid, string $plural, array $forms, string $locale = 'fr_FR'): array
    {
        $lines = '';
        foreach ($forms as $i => $form) {
            $lines .= 'msgstr[' . $i . '] "' . $form . "\"\n";
        }
        $source = 'msgid "' . $msgid . "\"\nmsgid_plural \"" . $plural . '"';
        $template = PoFile::parse(self::header($locale) . $source . "\nmsgstr[0] \"\"\nmsgstr[1] \"\"\n");

        return (new CatalogueCheck())->check($template, PoFile::parse(self::header($locale) . $source . "\n" . $lines), 'idno.po', $locale, true, []);
    }

    /** Catches: a translation that dropped `%s` (English text and a logged misfit, or a message without the name it is about). */
    public function testAMissingPlaceholderIsAProblem(): void
    {
        $this->assertSame([], $this->problems('msgid "Hello %s"', 'msgstr "Bonjour %s"'));
        $problems = $this->problems('msgid "Hello %s"', 'msgstr "Bonjour"');

        $this->assertNotSame([], $problems);
        $this->assertStringContainsString('Hello %s', $problems[0], 'the entry is named');
        $this->assertStringContainsString('fr_FR', $problems[0]);
        $this->assertNotSame([], $this->problems('msgid "Hello %s"', 'msgstr "Bonjour %s %s"'), 'an extra one is as bad');
    }

    /** Catches: `50 % de %s` printing `50 0e` (French typography puts a space before the percent sign) or sprintf failing on a lone percent sign. */
    public function testAStrayPercentIsAProblem(): void
    {
        $this->assertNotSame([], $this->problems('msgid "Save %s"', 'msgstr "50 % de %s"'));
        $this->assertNotSame([], $this->problems('msgid "Save %s"', 'msgstr "Enregistrer %s à 50 %"'));
        $this->assertNotSame([], $this->problems('msgid "Save %s"', 'msgstr "Enregistrer %s %%"'), 'a literal percent sign the source does not have');
        $this->assertSame([], $this->problems('msgid "Save %s %%"', 'msgstr "Enregistrer %s à 50 %%"'));
        $this->assertSame([], $this->problems('msgid "Save"', 'msgstr "Enregistrer"'));
    }

    /** Catches: `%s liked %d` translated with the two swapped, so the name is printed as a number and the count as a name. */
    public function testReorderedUnnumberedPlaceholdersAreAProblem(): void
    {
        $this->assertSame([], $this->problems('msgid "%s liked %d posts"', 'msgstr "%s a aimé %d messages"'));
        $this->assertNotSame([], $this->problems('msgid "%s liked %d posts"', 'msgstr "%d messages aimés par %s"'));
    }

    /** Catches: a translator who needs another word order being refused when they number the placeholders, or numbering them wrongly. */
    public function testNumberedPlaceholdersMayMove(): void
    {
        $this->assertSame([], $this->problems('msgid "%s liked %d posts"', 'msgstr "%2$d messages aimés par %1$s"'));
        $this->assertNotSame([], $this->problems('msgid "%s liked %d posts"', 'msgstr "%2$s messages aimés par %1$d"'), 'the types follow the arguments');
        $this->assertNotSame([], $this->problems('msgid "%s liked %d posts"', 'msgstr "%1$s a aimé %1$s messages"'), 'every argument once');
        $this->assertNotSame([], $this->problems('msgid "%s liked %d posts"', 'msgstr "%1$s a aimé %d messages"'), 'numbered and not, mixed');
        $this->assertSame([], $this->problems('msgid "%1$s liked %2$d posts"', 'msgstr "%2$d messages aimés par %1$s"'));
    }

    /** Catches: broken markup or an injected script/handler on a page that draws a translation's markup as it is. */
    public function testAChangedOrAddedTagIsAProblem(): void
    {
        $source = 'msgid "Read <a href=\"%s\" class=\"x\">this</a> <b>now</b>"';
        $this->assertSame([], $this->problems($source, 'msgstr "Lisez <b>maintenant</b> <a href=\"%s\" class=\"x\">ceci</a>"'), 'order is free');
        $this->assertNotSame([], $this->problems($source, 'msgstr "Lisez <a href=\"%s\" class=\"x\" onclick=\"x()\">ceci</a> <b>maintenant</b>"'));
        $this->assertNotSame([], $this->problems($source, 'msgstr "Lisez <a href=\"%s\" class=\"x\">ceci</a> <b>maintenant</b><script>x()</script>"'));
        $this->assertNotSame([], $this->problems($source, 'msgstr "Lisez <a href=\"%s\">ceci</a> <b>maintenant</b>"'), 'an attribute left out');
        $this->assertNotSame([], $this->problems($source, 'msgstr "Lisez <a href=\"%s\" class=\"x\">ceci <b>maintenant</b>"'), 'an end tag left out');
        $this->assertNotSame([], $this->problems($source, 'msgstr "Lisez < a href=\"%s\" class=\"x\">ceci</a> <b>maintenant</b>"'), 'a stray bracket');
        $this->assertNotSame([], $this->problems('msgid "Fish"', 'msgstr "Poisson &lt;script&gt;"'), 'an entity the source lacks');
        $this->assertSame([], $this->problems('msgid "Fish &amp; chips"', 'msgstr "Poisson &amp; frites"'));
        $this->assertSame([], $this->problems('msgid "Fish"', "msgstr \"Poisson\u{a0}!\""), 'a no-break space is the character, not an entity');
    }

    /** Catches: a counted string showing a blank, or the wrong form for a language's count (a Japanese catalogue with two forms, a French one with three). */
    public function testTheWrongNumberOfPluralFormsIsAProblem(): void
    {
        $this->assertSame([], $this->plural('%d star', '%d stars', ['%d étoile', '%d étoiles']));
        $this->assertNotSame([], $this->plural('%d star', '%d stars', ['%d étoile']));
        $this->assertNotSame([], $this->plural('%d star', '%d stars', ['%d étoile', '%d étoiles', '%d étoiles!']));
        $this->assertNotSame([], $this->plural('%d star', '%d stars', ['%d étoile', '']), 'a blank form');
        $this->assertNotSame([], $this->plural('%d star', '%d stars', ['%d étoile', '%d | étoiles']), 'a bar, which another reader would split on');
        $this->assertSame([], $this->plural('%d star', '%d stars', ['%d つ'], 'ja_JP'));
        $this->assertNotSame([], $this->plural('%d star', '%d stars', ['%d つ', '%d つ'], 'ja_JP'));
    }

    /** Catches: French "0 étoile" printed without its number (form 0 serves 0 and 1) while a German "Ein Stern" for exactly one is fine. */
    public function testASingularFormMayDropTheCountOnlyWhereItServesOne(): void
    {
        $this->assertSame([], $this->plural('%d star', '%d stars', ['Ein Stern', '%d Sterne'], 'de_DE'));
        $this->assertNotSame([], $this->plural('%d star', '%d stars', ['Ein Stern', 'Sterne'], 'de_DE'), 'the other form keeps the count');
        $this->assertNotSame([], $this->plural('%d star', '%d stars', ['Une étoile', '%d étoiles'], 'fr_FR'));
        $this->assertNotSame([], $this->plural('%d star', '%d stars', ['つ'], 'ja_JP'));
        $this->assertNotSame([], $this->plural('%d star', '%d stars', ['%s Stern', '%d Sterne'], 'de_DE'), 'a different placeholder is not the count dropped');
    }

    /** Catches: English shown on a translated page because a string was copied into the catalogue (a placeholder or a brand name excepted). */
    public function testAnUntranslatedCopyOfEnglishIsAProblemUnlessAllowed(): void
    {
        $this->assertNotSame([], $this->problems('msgid "Save"', 'msgstr "Save"'));
        $this->assertSame([], $this->problems('msgid "Webmention"', 'msgstr "Webmention"', 'fr_FR', true, ['Webmention']));
        $this->assertSame([], $this->problems('msgid "%s"', 'msgstr "%s"'), 'nothing in it to translate');
        $this->assertSame([], $this->problems('msgid "<b>%d</b>"', 'msgstr "<b>%d</b>"'));
        $this->assertSame([], $this->problems('msgid "Save"', 'msgstr "Enregistrer"'));
    }

    /** Catches: a string the code has that a language's file lacks (English on a translated page), and one it no longer has (stale text). */
    public function testAStringMissingFromTheCatalogueIsAProblem(): void
    {
        $template = PoFile::parse(self::header() . "msgid \"One\"\nmsgstr \"\"\n\nmsgid \"Two\"\nmsgstr \"\"\n");
        $check = new CatalogueCheck();

        $missing = $check->check($template, PoFile::parse(self::header() . "msgid \"One\"\nmsgstr \"Un\"\n"), 'idno.po', 'fr_FR', false, []);
        $extra = $check->check($template, PoFile::parse(self::header() . "msgid \"One\"\nmsgstr \"Un\"\n\nmsgid \"Two\"\nmsgstr \"Deux\"\n\nmsgid \"Three\"\nmsgstr \"Trois\"\n"), 'idno.po', 'fr_FR', false, []);
        $untranslated = PoFile::parse(self::header() . "msgid \"One\"\nmsgstr \"Un\"\n\nmsgid \"Two\"\nmsgstr \"\"\n");

        $this->assertNotSame([], $missing);
        $this->assertStringContainsString('Two', $missing[0]);
        $this->assertNotSame([], $extra);
        $this->assertStringContainsString('Three', $extra[0]);
        $this->assertSame([], $check->check($template, $untranslated, 'idno.po', 'fr_FR', false, []), 'not yet translated is allowed until a language is complete');
        $this->assertNotSame([], $check->check($template, $untranslated, 'idno.po', 'fr_FR', true, []));
    }

    /** Catches: a file whose entries the site reads differently from the translation tools (a fuzzy or context entry the tools count as done but the site never shows), and a string twice. */
    public function testAFileTheSiteReadsDifferentlyIsAProblem(): void
    {
        $template = PoFile::parse(self::header() . "msgid \"One\"\nmsgstr \"\"\n\nmsgid \"Two\"\nmsgstr \"\"\n");
        $check = new CatalogueCheck();

        $fuzzy = $check->check($template, PoFile::parse(self::header() . "msgid \"One\"\nmsgstr \"Un\"\n\n#, fuzzy\nmsgid \"Two\"\nmsgstr \"Deux\"\n"), 'idno.po', 'fr_FR', false, []);
        $context = $check->check($template, PoFile::parse(self::header() . "msgid \"One\"\nmsgstr \"Un\"\n\nmsgctxt \"menu\"\nmsgid \"Two\"\nmsgstr \"Deux\"\n"), 'idno.po', 'fr_FR', false, []);
        $twice = $check->check($template, PoFile::parse(self::header() . "msgid \"One\"\nmsgstr \"Un\"\n\nmsgid \"One\"\nmsgstr \"Une\"\n\nmsgid \"Two\"\nmsgstr \"Deux\"\n"), 'idno.po', 'fr_FR', false, []);

        $this->assertNotSame([], $fuzzy);
        $this->assertStringContainsString('Two', $fuzzy[0]);
        $this->assertNotSame([], $context);
        $this->assertNotSame([], $twice);
    }

    /** Catches: a catalogue for the wrong language or in the wrong encoding being shipped (names, plural rule, review state that the site and the language list rely on). */
    public function testAHeaderTheSiteDoesNotExpectIsAProblem(): void
    {
        $template = PoFile::parse(self::header() . "msgid \"One\"\nmsgstr \"\"\n");
        $check = new CatalogueCheck();
        $body = "msgid \"One\"\nmsgstr \"Un\"\n";

        $this->assertSame([], $check->check($template, PoFile::parse(self::header() . $body), 'idno.po', 'fr_FR', true, []));
        $this->assertNotSame([], $check->check($template, PoFile::parse(self::header('de_DE') . $body), 'idno.po', 'fr_FR', true, []), 'the language');
        $this->assertNotSame([], $check->check($template, PoFile::parse(str_replace('UTF-8', 'ISO-8859-1', self::header()) . $body), 'idno.po', 'fr_FR', true, []), 'the encoding');
        $this->assertNotSame([], $check->check($template, PoFile::parse(str_replace('nplurals=2', 'nplurals=3', self::header()) . $body), 'idno.po', 'fr_FR', true, []), 'the number of forms');
        $this->assertNotSame([], $check->check($template, PoFile::parse(str_replace('machine', 'checked', self::header()) . $body), 'idno.po', 'fr_FR', true, []), 'the review state');
        $this->assertNotSame([], $check->check($template, PoFile::parse(str_replace("\"X-Idno-Review: machine\\n\"\n", '', self::header()) . $body), 'idno.po', 'fr_FR', true, []), 'the review state, missing');
    }

    /** Catches: two sentences run together (a lost line break) or a button label that loses its trailing space before an icon. */
    public function testALineBreakOrEdgeWhiteSpaceThatDiffersIsAProblem(): void
    {
        $this->assertSame([], $this->problems('msgid "One\nTwo\n"', 'msgstr "Un\nDeux\n"'));
        $this->assertNotSame([], $this->problems('msgid "One\nTwo"', 'msgstr "Un Deux"'));
        $this->assertNotSame([], $this->problems('msgid "Save "', 'msgstr "Enregistrer"'));
        $this->assertNotSame([], $this->problems('msgid "Save"', 'msgstr " Enregistrer"'));
    }

    /** Catches: a Japanese, Korean, Chinese or Nordic translation refused for "white space at its end" because the last byte of a character such as 者 or Å (0x85) is the byte PCRE's \v counts as a line end. */
    public function testATranslationEndingInACharacterWhoseLastByteIs0x85IsNotRefused(): void
    {
        $this->assertSame([], $this->problems('msgid "Administrator"', 'msgstr "管理者"'));
        $this->assertSame([], $this->problems('msgid "Administrator "', 'msgstr "管理者 "'));
        $this->assertSame([], $this->problems('msgid "Island"', 'msgstr "Å"'));
    }

    /** Catches: a space nobody can see (ideographic, no-break, zero-width) at the edge of a translation that the English does not have, slipping through in any script. */
    public function testWhiteSpaceAtTheEdgeInAnyScriptIsSeen(): void
    {
        foreach (["\u{3000}", "\u{00A0}", "\u{0085}", "\u{200B}", "\u{FEFF}"] as $space) {
            $this->assertNotSame([], $this->problems('msgid "Save"', 'msgstr "保存' . $space . '"'), 'at the end');
            $this->assertNotSame([], $this->problems('msgid "Save"', 'msgstr "' . $space . '保存"'), 'at the start');
        }
        $this->assertSame([], $this->problems("msgid \"Save\u{00A0}\"", "msgstr \"Enregistrer\u{00A0}\""), 'a source with the space asks for it');
        $this->assertSame([], $this->problems('msgid "Save"', "msgstr \"Enregistrer\u{00A0}!\""), 'inside is fine');
    }
}
